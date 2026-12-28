<?php

namespace App\Services\CintExchange;

use App\Services\CintExchange\CintRespondentOutcomeService as Outcomes;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Lettura di sessioni e casi di verifica Respondent Outcomes per la pagina "Esiti e verifiche": filtri, paginazione e
 * contatori. Sola lettura. L'UID compare solo per le sessioni identificate con certezza (invite_id valorizzato);
 * l'invito soltanto dichiarato dal MID (claimed_invite_id) non viene mai mostrato come iscritto. Nel dettaglio di una
 * rettifica non identificata l'associazione precedente della sessione e' un dato separato (history), mai quello del messaggio.
 */
class CintOutcomeBrowser
{
    const PER_PAGE_OPTIONS = [25, 50, 100];
    const PER_PAGE_DEFAULT = 25;
    const MAX_DETAIL_EVENTS = 200;

    const CATEGORIES = [
        'complete'            => 'Completa',
        'screenout'           => 'Screenout',
        'quota_full'          => 'Quota piena',
        'quality_termination' => 'Esclusa per qualità',
        'other'               => 'Altro',
        'unknown'             => 'In corso o non definitivo',
    ];

    /** cint_exchange_invites.outcome */
    const LOCAL_OUTCOMES = [1 => 'Screenout', 2 => 'Completa', 3 => 'Quota piena', 4 => 'Esclusa per qualità', 5 => 'Altro'];

    const CREDITS = ['accreditati' => 'Accreditati', 'non_accreditati' => 'Non accreditati', 'da_verificare' => 'Accredito da verificare'];
    const IDENTIFICATIONS = ['certa' => 'Iscritto identificato', 'incerta' => 'Non identificato'];

    const REVIEW_TYPES = [
        Outcomes::D_COMPLETE_REVIEW => ['Completa non accreditata', 'Cint comunica una completa, ma il redirect non ha accreditato i Bytes'],
        Outcomes::D_CREDIT_REVIEW   => ['Riconciliazione positiva', 'Cint ha rettificato l\'esito in completa'],
        Outcomes::D_REVERSAL_REVIEW => ['Riconciliazione negativa', 'Cint comunica un esito non completo su un\'intervista completa, o una rettifica negativa'],
        Outcomes::D_CONFLICT        => ['Esiti discordanti', 'L\'esito Cint è diverso da quello registrato da Millebytes'],
        Outcomes::D_ORDER_REVIEW    => ['Comunicazione fuori ordine', 'Il messaggio ha una data precedente a uno già ricevuto'],
    ];

    const REVIEW_STATES = [
        'pendenti'      => ['Tutti i pendenti', [Outcomes::REVIEW_SCHEDULED, Outcomes::REVIEW_OPEN]],
        'da_verificare' => ['Da verificare', [Outcomes::REVIEW_OPEN]],
        'in_attesa'     => ['In attesa del redirect', [Outcomes::REVIEW_SCHEDULED]],
        'chiusi'        => ['Chiusi', [Outcomes::REVIEW_RESOLVED, Outcomes::REVIEW_AUTO_CLOSED]],
    ];
    const REVIEW_STATUS_LABELS = [
        Outcomes::REVIEW_SCHEDULED   => ['In attesa del redirect', 'todo'],
        Outcomes::REVIEW_OPEN        => ['Da verificare', 'ko'],
        Outcomes::REVIEW_RESOLVED    => ['Chiuso dall\'operatore', 'ok'],
        Outcomes::REVIEW_AUTO_CLOSED => ['Chiuso: accreditato dal redirect', 'ok'],
    ];

    const IDENTITY_LABELS = [
        Outcomes::ID_MATCHED              => 'Identificato con certezza',
        Outcomes::ID_PID_ONLY             => 'Solo PID, senza invito indicato',
        Outcomes::ID_ANONYMOUS_DOCUMENTED => 'Anonimo (consenso negato o età minima)',
        Outcomes::ID_ANONYMOUS_UNEXPECTED => 'Anonimo, senza PID né MID',
        Outcomes::ID_FOREIGN              => 'Identificativi non generati da Millebytes',
        Outcomes::ID_INVITE_NOT_FOUND     => 'Invito non trovato',
        Outcomes::ID_INVITE_NOT_SENT      => 'Invito non risultante come inviato',
        Outcomes::ID_SURVEY_MISMATCH      => 'Sondaggio diverso da quello dell\'invito',
        Outcomes::ID_PID_MISSING          => 'PID mancante',
        Outcomes::ID_PID_MISMATCH         => 'PID non corrispondente all\'invito',
        Outcomes::ID_NO_MATCH             => 'Nessuna corrispondenza',
    ];

    /** @return array filtri della scheda Esiti, valori fuori dominio scartati */
    public function outcomeFilters(array $in): array
    {
        return $this->commonFilters($in) + [
            'esito_cint'      => $this->choice($in, 'esito_cint', self::CATEGORIES),
            'esito_mb'        => $this->choice($in, 'esito_mb', self::LOCAL_OUTCOMES + ['nessuno' => 1]),
            'accredito'       => $this->choice($in, 'accredito', self::CREDITS),
            'identificazione' => $this->choice($in, 'identificazione', self::IDENTIFICATIONS),
        ];
    }

    /** @return array filtri della scheda Verifiche manuali */
    public function reviewFilters(array $in): array
    {
        return $this->commonFilters($in) + [
            'tipo'  => $this->choice($in, 'tipo', self::REVIEW_TYPES),
            'stato' => $this->choice($in, 'stato', self::REVIEW_STATES) ?: 'pendenti',
        ];
    }

    public function sessions(array $f): LengthAwarePaginator
    {
        $query = DB::table('cint_exchange_sessions as s')->leftJoin('cint_exchange_invites as i', 'i.id', '=', 's.invite_id');
        $this->applyCommon($query, $f, 's', 's.updated_at');
        if ($f['esito_cint'] !== '') {
            $query->where('s.category', $f['esito_cint']);
        }
        if ($f['esito_mb'] === 'nessuno') {
            $query->whereNotNull('i.id')->whereNull('i.outcome');
        } elseif ($f['esito_mb'] !== '') {
            $query->where('i.outcome', (int) $f['esito_mb']);
        }
        if ($f['accredito'] === 'accreditati') {
            $query->where('i.credit_status', CintRewardService::STATUS_CREDITED);
        } elseif ($f['accredito'] === 'non_accreditati') {
            $query->where('i.credit_status', '<>', CintRewardService::STATUS_CREDITED);
        } elseif ($f['accredito'] === 'da_verificare') {
            $query->where('i.credit_status', CintRewardService::STATUS_REVIEW);
        }
        if ($f['identificazione'] !== '') {
            $query->whereNull('s.invite_id', 'and', $f['identificazione'] === 'certa');
        }

        return $this->page($query, $f, 's.updated_at', 's.respondent_id', function ($q) {
            return $this->withSurveyAndBytes($q, 's')->select([
                's.respondent_id', 's.survey_id', 's.identity_status', 's.category', 's.is_final', 's.marketplace_status', 's.client_status',
                's.reconciliation', 's.last_date', 's.updated_at', 's.last_event_id', 's.event_count', 's.unresolved_review_count',
                'i.user_id', 'i.outcome as local_outcome', 'i.credit_status', 'bs.incentive_bytes', 'sv.survey_name', 'sv.account_name',
            ]);
        });
    }

    public function reviews(array $f): LengthAwarePaginator
    {
        $query = DB::table('cint_exchange_outcome_events as e')->leftJoin('cint_exchange_invites as i', 'i.id', '=', 'e.invite_id')
            ->whereIn('e.review_status', self::REVIEW_STATES[$f['stato']][1]);
        $this->applyCommon($query, $f, 'e', 'e.received_at');
        if ($f['tipo'] !== '') {
            $query->where('e.review_type', $f['tipo']);
        }

        return $this->page($query, $f, 'e.received_at', 'e.id', function ($q) {
            return $this->withSurveyAndBytes($q, 'e')->leftJoin('t_users as u', 'u.id', '=', 'e.reviewed_by')->select([
                'e.reviewed_by', 'e.review_resolution', 'u.name as operator_name',
                'e.id', 'e.respondent_id', 'e.survey_id', 'e.identity_status', 'e.category', 'e.marketplace_status', 'e.client_status',
                'e.reconciliation_reason', 'e.received_at', 'e.review_type', 'e.review_status', 'e.review_due_at', 'e.reviewed_at',
                'i.user_id', 'i.outcome as local_outcome', 'i.credit_status', 'bs.incentive_bytes', 'sv.survey_name', 'sv.account_name',
            ]);
        });
    }

    /** Contatori generali, indipendenti dai filtri. */
    public function counters(): array
    {
        $s = DB::table('cint_exchange_sessions')
            ->selectRaw("COUNT(*) AS n, COUNT(invite_id) AS identified, COALESCE(SUM(category = 'complete'), 0) AS completes")->first();
        // per invito, non per sessione: piu' sessioni dello stesso invito non contano due volte i Bytes
        $c = DB::table('cint_exchange_invites as i')
            ->leftJoin('cint_sample_batch_surveys as bs', function ($j) {
                $j->on('bs.batch_id', '=', 'i.batch_id')->on('bs.survey_id', '=', 'i.survey_id');
            })
            ->where('i.credit_status', CintRewardService::STATUS_CREDITED)
            ->whereExists(function ($q) {
                $q->selectRaw('1')->from('cint_exchange_sessions as s')->whereColumn('s.invite_id', 'i.id');
            })
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(bs.incentive_bytes), 0) AS bytes')->first();
        $types = array_fill_keys(array_keys(self::REVIEW_TYPES), 0);
        $open = 0;
        $scheduled = 0;
        $rows = DB::table('cint_exchange_outcome_events')
            ->whereIn('review_status', [Outcomes::REVIEW_SCHEDULED, Outcomes::REVIEW_OPEN])
            ->groupBy('review_type', 'review_status')->selectRaw('review_type, review_status, COUNT(*) AS n')->get();
        foreach ($rows as $r) {
            $types[$r->review_type] = ($types[$r->review_type] ?? 0) + (int) $r->n;
            (int) $r->review_status === Outcomes::REVIEW_OPEN ? $open += (int) $r->n : $scheduled += (int) $r->n;
        }

        return ['sessions' => (int) $s->n, 'identified' => (int) $s->identified, 'completes' => (int) $s->completes,
            'credited' => (int) $c->n, 'bytes' => (int) $c->bytes, 'open' => $open, 'scheduled' => $scheduled, 'types' => $types];
    }

    /**
     * Sessione di un evento con tutte le comunicazioni ricevute, dalla piu' recente.
     *
     * @return array|null session, events, total, case_id (null se l'evento non apre un caso), history (vedi creditedHistory(),
     *                    solo se la sessione ha una rettifica non identificata in verifica o verificata)
     */
    public function detail(int $eventId): ?array
    {
        $event = DB::table('cint_exchange_outcome_events')->where('id', $eventId)->first(['id', 'respondent_id', 'review_status']);
        if (!$event) {
            return null;
        }
        $session = $this->withSurveyAndBytes(DB::table('cint_exchange_sessions as s')
            ->leftJoin('cint_exchange_invites as i', 'i.id', '=', 's.invite_id'), 's')
            ->where('s.respondent_id', $event->respondent_id)
            ->first(['s.*', 'i.user_id', 'i.sent_at', 'i.outcome as local_outcome', 'i.outcome_at', 'i.credit_status', 'i.credited_at',
                'bs.incentive_bytes', 'sv.survey_name', 'sv.account_name']);
        if (!$session) {
            return null;
        }
        $events = DB::table('cint_exchange_outcome_events as e')->where('e.respondent_id', $event->respondent_id);
        $unidentified = (clone $events)->where('e.review_type', Outcomes::D_REVERSAL_REVIEW)->whereNull('e.invite_id')->exists();

        return [
            'session' => $session,
            'history' => $unidentified ? (new Outcomes())->creditedHistory($event->respondent_id) : null,
            'total'   => (clone $events)->count(),
            'events'  => $events->leftJoin('t_users as u', 'u.id', '=', 'e.reviewed_by')
                ->leftJoin('cint_exchange_invites as i', 'i.id', '=', 'e.invite_id')->orderByDesc('e.id')->limit(self::MAX_DETAIL_EVENTS)->get([
                'e.id', 'i.credit_status', 'reviewed_by', 'review_resolution', 'review_note', 'u.name as operator_name', 'received_at', 'last_received_at', 'receive_count', 'identity_status', 'marketplace_status', 'client_status', 'category',
                'last_date', 'revenue_value', 'revenue_currency', 'event', 'out_of_order', 'reconciliation', 'reconciliation_reason',
                'review_type', 'review_status', 'review_due_at', 'reviewed_at',
            ])->all(),
            'case_id' => (int) $event->review_status !== Outcomes::REVIEW_NONE ? (int) $event->id : null,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Interni
    |--------------------------------------------------------------------------
    */

    private function commonFilters(array $in): array
    {
        $q = isset($in['q']) && is_scalar($in['q']) ? trim((string) $in['q']) : '';
        $perPage = is_scalar($in['per_pagina'] ?? null) ? (int) $in['per_pagina'] : 0;

        return [
            'q'          => mb_substr($q, 0, 128),
            'dal'        => $this->day($in['dal'] ?? null) ? $in['dal'] : '',
            'al'         => $this->day($in['al'] ?? null) ? $in['al'] : '',
            'dir'        => ($in['dir'] ?? '') === 'asc' ? 'asc' : 'desc',
            'per_pagina' => in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : self::PER_PAGE_DEFAULT,
            'page'       => max(1, is_scalar($in['page'] ?? 1) ? (int) ($in['page'] ?? 1) : 1),
        ];
    }

    private function choice(array $in, string $key, array $allowed): string
    {
        $v = $in[$key] ?? '';

        return is_scalar($v) && array_key_exists((string) $v, $allowed) ? (string) $v : '';
    }

    private function applyCommon($query, array $f, string $alias, string $dateColumn): void
    {
        if ($f['q'] !== '') {
            // colonne ASCII/latin1: un testo con altri caratteri non puo' corrispondere (e darebbe un errore di collation)
            if (!preg_match('/^[\x21-\x7E]+\z/', $f['q'])) {
                $query->whereRaw('0 = 1');
            } else {
                $query->where(function ($w) use ($f, $alias) {
                    $w->where($alias . '.respondent_id', 'like', addcslashes($f['q'], '\\%_') . '%')->orWhere('i.user_id', $f['q']);
                    if (preg_match('/^[0-9]{1,18}\z/', $f['q'])) {
                        $w->orWhere($alias . '.survey_id', (int) $f['q']);
                    }
                });
            }
        }
        if ($f['dal'] !== '') {
            $query->where($dateColumn, '>=', $this->day($f['dal']));
        }
        if ($f['al'] !== '') {
            $query->where($dateColumn, '<', $this->day($f['al'], true));
        }
    }

    /** Inizio (o fine esclusa) di un giorno italiano in UTC, null se la data non e' valida. */
    private function day($value, bool $end = false): ?string
    {
        if (!is_string($value) || !preg_match('/^[12]\d{3}-\d{2}-\d{2}\z/', $value)) {
            return null;
        }
        $d = \DateTime::createFromFormat('!Y-m-d', $value, new \DateTimeZone(CintClock::DISPLAY_TZ));
        if (!$d || $d->format('Y-m-d') !== $value) {
            return null;
        }
        if ($end) {
            $d->modify('+1 day');
        }

        return CintClock::sql($d->getTimestamp());
    }

    private function withSurveyAndBytes($query, string $alias)
    {
        return $query
            ->leftJoin('cint_sample_batch_surveys as bs', function ($j) {
                $j->on('bs.batch_id', '=', 'i.batch_id')->on('bs.survey_id', '=', 'i.survey_id');
            })
            ->leftJoin('cint_exchange_surveys as sv', 'sv.survey_id', '=', $alias . '.survey_id');
    }

    private function page($query, array $f, string $sort, string $tie, callable $select): LengthAwarePaginator
    {
        $total = (clone $query)->count();
        $page = min($f['page'], max(1, (int) ceil($total / $f['per_pagina'])));
        $rows = $select($query)->orderBy($sort, $f['dir'])->orderBy($tie, $f['dir'])->forPage($page, $f['per_pagina'])->get();

        return new LengthAwarePaginator($rows, $total, $f['per_pagina'], $page);
    }
}
