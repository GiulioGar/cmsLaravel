<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Campioni Cint persistenti: preparazione, elenco, dettaglio, annullamento e conferma d'invio.
 * Nessuna email e nessun accredito (CSV / Copia in CintSampleExportService): confirmSent() rende
 * riconoscibili gli inviti immediatamente prima che l'operatore li invii con il mailer.
 *
 * Preparazione (sotto GET_LOCK, quindi mai due preparazioni contemporanee):
 *  1. pulizia lazy delle prenotazioni scadute (libera anche i vincoli UNIQUE);
 *  2. nuova simulazione lato server (SimulationService::compute), mai i conteggi del browser;
 *  3. se l'impronta e' diversa da quella vista dall'operatore: nessun salvataggio, riepilogo aggiornato;
 *  4. una transazione: campione (status 1, scadenza), snapshot economico per sondaggio, survey group
 *     (INSERT IGNORE: storico solo in aggiunta), inviti con INSERT normali (un duplicato annulla tutto).
 */
class CintSampleBatchService
{
    const TABLES = ['cint_sample_batches', 'cint_sample_batch_surveys', 'cint_exchange_invites', 'cint_survey_groups'];
    const LOCK = 'cint_exchange_prepare';
    const LOCK_WAIT = 5;
    const CHUNK = 1000;

    const PREPARED = 1;
    const EXPORTED = 2;
    const SENT = 3;
    const CANCELLED = 8;
    const EXPIRED = 9;

    const STATUS_LABELS = [
        self::PREPARED  => 'Preparato',
        self::EXPORTED  => 'Esportato',
        self::SENT      => 'Inviato',
        self::CANCELLED => 'Annullato',
        self::EXPIRED   => 'Scaduto',
    ];

    /** @var SimulationService */
    private $simulation;

    public function __construct(SimulationService $simulation = null)
    {
        $this->simulation = $simulation ?: new SimulationService();
    }

    public static function tablesExist(): bool
    {
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    public static function reservationMinutes(): int
    {
        return max(1, (int) config('cint_exchange.sampling.reservation_minutes', 60));
    }

    /**
     * @return array status: created (batch), stale (summary aggiornato), busy, error (message)
     */
    public function prepare(string $mode, array $ids, string $fingerprint, $userId = null): array
    {
        if (!self::tablesExist()) {
            return ['status' => 'error', 'message' => 'Le tabelle dei campioni non esistono: eseguire prima lo SQL cint_sample_tables.'];
        }
        $lock = DB::selectOne('SELECT GET_LOCK(?, ?) AS l', [self::LOCK, self::LOCK_WAIT]);
        if (!$lock || (int) $lock->l !== 1) {
            return ['status' => 'busy', 'message' => 'Un altro campione è in preparazione: riprova tra qualche secondo.'];
        }
        try {
            $this->cleanupExpired();

            $computed = $this->simulation->compute($mode, $ids);
            if (isset($computed['error'])) {
                return ['status' => 'error', 'message' => $computed['error']];
            }
            $current = SimulationService::fingerprint($computed['out']);
            if (!hash_equals($current, $fingerprint)) {
                return ['status' => 'stale', 'summary' => $this->simulation->summary($computed),
                    'message' => 'Disponibilità, impostazioni o risultato sono cambiati dalla simulazione: verifica il riepilogo aggiornato e conferma di nuovo.'];
            }
            if (!$computed['out']['assignments']) {
                return ['status' => 'error', 'message' => 'Nessuna assegnazione valida: nessun campione da preparare.'];
            }

            return ['status' => 'created', 'batch' => $this->store($computed, $userId)];
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS l', [self::LOCK]);
        }
    }

    /** Salvataggio in una sola transazione; qualunque errore (anche un duplicato) annulla tutto. */
    private function store(array $computed, $userId): array
    {
        $out = $computed['out'];
        $now = CintClock::sql();
        $incentives = new IncentiveCalculator();
        $perSurvey = [];
        foreach ($out['assignments'] as $uid => $sid) {
            $perSurvey[$sid] = ($perSurvey[$sid] ?? 0) + 1;
        }

        return DB::transaction(function () use ($computed, $out, $now, $incentives, $perSurvey, $userId) {
            $batchId = (int) DB::table('cint_sample_batches')->insertGetId([
                'status'          => self::PREPARED,
                'interval_hours'  => SurveyMatcher::defaultIntervalHours(),
                'max_invites_24h' => SurveyMatcher::defaultMaxInvites24h(),
                'expires_at'      => CintClock::sql(time() + self::reservationMinutes() * 60),
                'invites_count'   => count($out['assignments']),
                'surveys_count'   => count($perSurvey),
                'created_by'      => $userId,
                'export_count'    => 0,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);

            // snapshot economico concordato per sondaggio
            $snapshots = [];
            $groups = [];
            foreach (array_keys($perSurvey) as $sid) {
                $data = $computed['surveys'][$sid];
                $inc = $incentives->forOpportunity($data);
                if (!$inc['eligible'] || $inc['rpi'] === null) {
                    throw new \RuntimeException('Incentivo non valido per il sondaggio ' . $sid . ': preparazione annullata.');
                }
                $snapshots[] = [
                    'batch_id'              => $batchId,
                    'survey_id'             => $sid,
                    'revenue_per_interview' => $inc['rpi'],
                    'revenue_per_click'     => is_numeric($data['revenue_per_click'] ?? null) ? number_format((float) $data['revenue_per_click'], 9, '.', '') : null,
                    'currency_code'         => $inc['currency'],
                    'length_of_interview'   => is_numeric($data['bid_length_of_interview'] ?? null) ? round((float) $data['bid_length_of_interview'], 2) : null,
                    'conversion'            => is_numeric($data['conversion'] ?? null) ? round((float) $data['conversion'], 6) : null,
                    'eur_exchange_rate'     => $inc['rate'],
                    'incentive_percent'     => $inc['percent'],
                    'incentive_bytes'       => $inc['bytes'],
                ];
                foreach ((array) ($data['survey_group_ids'] ?? []) as $g) {
                    if (is_numeric($g)) {
                        $groups[] = ['survey_group_id' => (int) $g, 'survey_id' => $sid];
                    }
                }
            }
            DB::table('cint_sample_batch_surveys')->insert($snapshots);
            foreach (array_chunk($groups, self::CHUNK) as $chunk) {
                DB::table('cint_survey_groups')->insertOrIgnore($chunk);   // storico: solo aggiunte
            }

            // inviti: INSERT normali, i vincoli UNIQUE (survey, utente) e (campione, utente) restano l'ultima difesa
            $rows = [];
            foreach ($out['assignments'] as $uid => $sid) {
                $rows[] = ['batch_id' => $batchId, 'survey_id' => $sid, 'user_id' => (string) $uid, 'created_at' => $now];
                if (count($rows) === self::CHUNK) {
                    DB::table('cint_exchange_invites')->insert($rows);
                    $rows = [];
                }
            }
            if ($rows) {
                DB::table('cint_exchange_invites')->insert($rows);
            }

            return $this->find($batchId);
        });
    }

    /**
     * Prenotazioni scadute: campioni preparati oltre expires_at -> status 9, prenotazioni (sent_at NULL) cancellate.
     * Lazy, nelle operazioni pertinenti; nessun cron. Ogni campione in una propria transazione breve.
     *
     * @return int campioni scaduti
     */
    public function cleanupExpired(): int
    {
        if (!self::tablesExist()) {
            return 0;
        }
        $now = CintClock::sql();
        $expired = DB::table('cint_sample_batches')->where('status', self::PREPARED)->where('expires_at', '<=', $now)->pluck('id');
        $count = 0;
        foreach ($expired as $id) {
            DB::transaction(function () use ($id, $now, &$count) {
                $changed = DB::table('cint_sample_batches')->where('id', $id)->where('status', self::PREPARED)->where('expires_at', '<=', $now)
                    ->update(['status' => self::EXPIRED, 'closed_at' => $now, 'updated_at' => $now]);
                if ($changed) {
                    DB::table('cint_exchange_invites')->where('batch_id', $id)->whereNull('sent_at')->delete();
                    $count++;
                }
            });
        }

        return $count;
    }

    /** Annulla un campione preparato (o esportato): prenotazioni liberate, storico del campione conservato. */
    public function cancel(int $batchId): array
    {
        if (!self::tablesExist()) {
            return ['status' => 'error', 'message' => 'Le tabelle dei campioni non esistono.'];
        }
        $this->cleanupExpired();

        return DB::transaction(function () use ($batchId) {
            $batch = DB::table('cint_sample_batches')->where('id', $batchId)->lockForUpdate()->first();
            if (!$batch) {
                return ['status' => 'not_found', 'message' => 'Campione non trovato.'];
            }
            if (!in_array((int) $batch->status, [self::PREPARED, self::EXPORTED], true)) {
                return ['status' => 'error', 'message' => 'Il campione è ' . mb_strtolower(self::STATUS_LABELS[(int) $batch->status] ?? 'chiuso') . ': non può essere annullato.'];
            }
            $now = CintClock::sql();
            DB::table('cint_sample_batches')->where('id', $batchId)->whereIn('status', [self::PREPARED, self::EXPORTED])
                ->update(['status' => self::CANCELLED, 'closed_at' => $now, 'updated_at' => $now]);
            $released = DB::table('cint_exchange_invites')->where('batch_id', $batchId)->whereNull('sent_at')->delete();

            return ['status' => 'cancelled', 'released' => $released, 'batch' => $this->find($batchId)];
        });
    }

    /**
     * Conferma d'invio di un campione esportato (stato 2 -> 3), una sola volta e per l'intero campione.
     * Nessuna email: scrive la stessa data UTC in sent_at del campione e di tutti i suoi inviti, nella stessa
     * transazione. Il campione resta bloccato (FOR UPDATE) fino alla fine, quindi doppie conferme, annullamenti ed
     * esportazioni concorrenti vengono valutati uno alla volta. Qualsiasi incoerenza lascia tutto com'era.
     *
     * Va confermato immediatamente prima dell'invio, cosi' i link funzionano dal primo clic. Survey chiuse o iscritti
     * non piu' attivi non impediscono la conferma (l'operatore e' avvisato): li rifiuta start.php all'accesso.
     *
     * @return array status: sent (invites, batch) | already | not_found | error (message)
     */
    public function confirmSent(int $batchId): array
    {
        if (!self::tablesExist()) {
            return ['status' => 'error', 'message' => 'Le tabelle dei campioni non esistono.'];
        }
        $this->cleanupExpired();

        return DB::transaction(function () use ($batchId) {
            $batch = DB::table('cint_sample_batches')->where('id', $batchId)->lockForUpdate()->first();
            if (!$batch) {
                return ['status' => 'not_found', 'message' => 'Campione non trovato.'];
            }
            $status = (int) $batch->status;
            if ($status === self::SENT) {
                return ['status' => 'already', 'message' => 'L\'invio del campione #' . $batchId . ' è già stato confermato'
                    . ($batch->sent_at !== null ? ' il ' . CintClock::display($batch->sent_at, 'd/m/Y H:i') : '') . ': nessuna modifica.'];
            }
            if ($status === self::PREPARED) {
                return ['status' => 'error', 'message' => 'Il campione non è ancora stato esportato: l\'invio non può essere confermato.'];
            }
            if ($status !== self::EXPORTED) {
                return ['status' => 'error', 'message' => 'Il campione è ' . mb_strtolower(self::STATUS_LABELS[$status] ?? 'chiuso') . ': l\'invio non può essere confermato.'];
            }
            $problem = $this->sendProblem($batch);
            if ($problem !== null) {
                return ['status' => 'error', 'message' => $problem . ' Invio non confermato, nessuna modifica.'];
            }

            $now = CintClock::sql();
            $batches = DB::table('cint_sample_batches')->where('id', $batchId)->where('status', self::EXPORTED)->whereNull('sent_at')
                ->update(['status' => self::SENT, 'sent_at' => $now, 'updated_at' => $now]);
            $invites = DB::table('cint_exchange_invites')->where('batch_id', $batchId)->whereNull('sent_at')->update(['sent_at' => $now]);
            if ($batches !== 1 || $invites !== (int) $batch->invites_count) {
                throw new \RuntimeException('conferma d\'invio incoerente: campioni ' . $batches . ', inviti ' . $invites); // rollback
            }

            return ['status' => 'sent', 'invites' => $invites, 'batch' => $this->find($batchId)];
        });
    }

    /** Incoerenze di un campione esportato (gia' bloccato) che impediscono la conferma; null se e' valido. */
    private function sendProblem($batch)
    {
        if ($batch->exported_at === null || (int) $batch->export_count < 1) {
            return 'Il campione non risulta esportato correttamente.';
        }
        $invites = DB::table('cint_exchange_invites')->where('batch_id', $batch->id)->lockForUpdate()
            ->get(['survey_id', 'sent_at', 'outcome', 'credit_status', 'history_id']);
        if ($invites->isEmpty()) {
            return 'Il campione non contiene inviti.';
        }
        if ($invites->count() !== (int) $batch->invites_count) {
            return 'Gli inviti presenti (' . $invites->count() . ') non corrispondono a quelli preparati (' . (int) $batch->invites_count . ').';
        }
        $used = $invites->filter(function ($i) {
            return $i->sent_at !== null || $i->outcome !== null || (int) $i->credit_status !== CintRewardService::STATUS_NONE || $i->history_id !== null;
        })->count();
        if ($batch->sent_at !== null || $used > 0) {
            return 'Il campione contiene già date d\'invio, esiti o accrediti: va verificato.';
        }
        $valid = array_map('strval', DB::table('cint_sample_batch_surveys')->where('batch_id', $batch->id)->where('incentive_bytes', '>', 0)->pluck('survey_id')->all());
        $missing = array_diff(array_map('strval', $invites->pluck('survey_id')->unique()->all()), $valid);
        if ($missing) {
            return 'Incentivo non disponibile per la survey ' . reset($missing) . '.';
        }

        return null;
    }

    /** Ultimi campioni (piu' recenti per primi). */
    public function recent(int $limit = 20): array
    {
        if (!self::tablesExist()) {
            return [];
        }
        $this->cleanupExpired();

        return DB::table('cint_sample_batches')->orderByDesc('id')->limit($limit)->get()->map(function ($b) {
            return $this->present($b);
        })->all();
    }

    public function find(int $batchId)
    {
        $b = DB::table('cint_sample_batches')->where('id', $batchId)->first();

        return $b ? $this->present($b) : null;
    }

    /** Dettaglio aggregato per sondaggio: snapshot economico, prenotazioni attuali e stime (nessun UID). */
    public function detail(int $batchId)
    {
        if (!self::tablesExist()) {
            return null;
        }
        $this->cleanupExpired();
        $batch = $this->find($batchId);
        if (!$batch) {
            return null;
        }
        $counts = DB::table('cint_exchange_invites')->where('batch_id', $batchId)->groupBy('survey_id')
            ->selectRaw('survey_id, COUNT(*) AS n')->pluck('n', 'survey_id');
        $names = DB::table(OpportunityStore::TABLE)->whereIn('survey_id', DB::table('cint_sample_batch_surveys')->where('batch_id', $batchId)->select('survey_id'))
            ->get(['survey_id', 'survey_name', 'account_name', 'is_live'])->keyBy('survey_id');
        $p = (array) config('cint_exchange.demand', []);
        $entry = (float) ($p['click_rate'] ?? 0.075) * (float) ($p['prescreener_pass_rate'] ?? 0.80);

        $rows = [];
        foreach (DB::table('cint_sample_batch_surveys')->where('batch_id', $batchId)->get() as $s) {
            $invites = (int) ($counts[$s->survey_id] ?? 0);
            $rpiEur = (float) $s->revenue_per_interview * (float) $s->eur_exchange_rate;
            $cost = (int) $s->incentive_bytes / 1000;
            $completes = $s->conversion !== null ? $invites * $entry * (float) $s->conversion : null;
            $n = $names[$s->survey_id] ?? null;
            $rows[] = [
                'survey_id'   => (int) $s->survey_id,
                'name'        => $n->survey_name ?? null,
                'account'     => $n->account_name ?? null,
                'live'        => $n ? (bool) $n->is_live : null,
                'invites'     => $invites,
                'rpi'         => $s->revenue_per_interview,
                'currency'    => $s->currency_code,
                'rate'        => $s->eur_exchange_rate,
                'percent'     => $s->incentive_percent,
                'bytes'       => (int) $s->incentive_bytes,
                'conversion'  => $s->conversion !== null ? (float) $s->conversion : null,
                'loi'         => $s->length_of_interview !== null ? (float) $s->length_of_interview : null,
                'completes'   => $completes !== null ? round($completes, 1) : null,
                'margin'      => $completes !== null ? round($completes * ($rpiEur - $cost), 2) : null,
            ];
        }
        usort($rows, function ($a, $b) {
            return [$b['invites'], $a['survey_id']] <=> [$a['invites'], $b['survey_id']];
        });

        return ['batch' => $batch, 'surveys' => $rows];
    }

    private function closedSurveys(int $batchId): int
    {
        return (int) DB::table('cint_sample_batch_surveys as bs')
            ->leftJoin(OpportunityStore::TABLE . ' as s', 's.survey_id', '=', 'bs.survey_id')
            ->where('bs.batch_id', $batchId)
            ->where(function ($q) {
                $q->whereNull('s.survey_id')->orWhere('s.is_live', 0);
            })->count();
    }

    private function present($b): array
    {
        $status = (int) $b->status;

        return [
            'id'            => (int) $b->id,
            'status'        => $status,
            'status_label'  => self::STATUS_LABELS[$status] ?? (string) $status,
            'open'          => in_array($status, [self::PREPARED, self::EXPORTED], true),
            'created_at'    => $b->created_at,
            'expires_at'    => $status === self::PREPARED ? $b->expires_at : null,
            'closed_at'     => $b->closed_at,
            'surveys_count' => (int) $b->surveys_count,
            'invites_count' => (int) $b->invites_count,
            'reserved'      => in_array($status, [self::PREPARED, self::EXPORTED], true)
                ? (int) DB::table('cint_exchange_invites')->where('batch_id', $b->id)->whereNull('sent_at')->count() : 0,
            'exported_at'   => $b->exported_at,
            'sent_at'       => $b->sent_at,
            // solo per i campioni da confermare: sondaggi non piu' aperti nel Feed (avviso, non blocco)
            'surveys_closed' => $status === self::EXPORTED ? $this->closedSurveys((int) $b->id) : 0,
            'export_count'  => (int) $b->export_count,
            'interval_hours'  => (int) $b->interval_hours,
            'max_invites_24h' => (int) $b->max_invites_24h,
        ];
    }
}
