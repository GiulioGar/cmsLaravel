<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Salvataggio transazionale dei messaggi Respondent Outcomes v2 (docs/sql/cint_exchange_respondent_outcomes.sql).
 * Scrive SOLO in cint_exchange_outcome_events e cint_exchange_sessions: nessun esito registrato sugli inviti, nessun
 * accredito o storno. Le decisioni di CintRespondentOutcomeService si conservano come proposte.
 *
 * - Una transazione per sessione (respondent_id), con i suoi messaggi nell'ordine ricevuto. Ogni transazione blocca una
 *   sola riga di cint_exchange_sessions: messaggi concorrenti della stessa sessione in fila, sessioni diverse indipendenti.
 * - La riga di una sessione nuova si crea PRIMA della lettura FOR UPDATE: su una riga assente FOR UPDATE prende solo
 *   gap lock e due primi messaggi concorrenti andrebbero in deadlock. Il segnaposto (last_event_id = 0) non viene mai
 *   confermato: nella stessa transazione riceve il primo evento, oppure si annulla tutto.
 * - Duplicati decisi dal vincolo UNIQUE (respondent_id, fingerprint): si conta la ricezione, sessione e casi invariati.
 * - Una sessione in errore non blocca le altre; il chiamante vede ok = false e puo' chiedere un nuovo invio: quanto gia'
 *   salvato risultera' duplicato.
 *
 * Log: mai payload, PID, MID o testo delle eccezioni SQL (contiene i valori dei parametri).
 */
class CintRespondentOutcomeStore
{
    const EVENTS = 'cint_exchange_outcome_events';
    const SESSIONS = 'cint_exchange_sessions';

    /** Tentativi per transazione (deadlock o attesa del lock scaduta). */
    const ATTEMPTS = 3;
    /** Sessioni in errore dopo le quali si interrompe il corpo (es. database non raggiungibile). */
    const MAX_FAILURES = 5;

    const MAX_LOGGED = 20;

    const INT_MAX = 2147483647;
    const UINT_MAX = 4294967295;
    const REVENUE_INT_DIGITS = 7;            // DECIMAL(16,9)
    const RESOLUTION_REDIRECT = 'redirect_credited';
    /** review_resolution delle chiusure manuali (closeReview). */
    const RESOLUTIONS = [
        'outcome_confirmed'   => 'Esito Cint confermato',
        'credit_not_due'      => 'Accredito non dovuto',
        'credit_already_done' => 'Accredito già effettuato',
        'unresolvable'        => 'Anomalia non risolvibile',
        'other'               => 'Altro',
    ];
    /** Motivazione ammessa solo se l'invito del caso risulta accreditato (credit_status = 2). */
    const RESOLUTION_ALREADY_CREDITED = 'credit_already_done';
    /**
     * "Autorizza accredito": non selezionabile a mano. Su un caso ancora da verificare indica un'autorizzazione registrata
     * (operatore, data, nota) di cui l'accredito o la chiusura non sono andati a buon fine.
     */
    const RESOLUTION_AUTHORIZED = 'credit_authorized';
    const NOTE_MAX = 1000;
    /** Limiti che permettono di conservare in review_note sia l'autorizzazione sia la chiusura successiva. */
    const NOTE_MAX_AUTHORIZATION = 500;
    const NOTE_MAX_AFTER_AUTHORIZATION = 400;
    /** Secondi di attesa del lock di un caso (due operatori sullo stesso caso). */
    const REVIEW_LOCK_WAIT = 3;

    /** @var CintRespondentOutcomeService */
    private $service;

    public function __construct(CintRespondentOutcomeService $service = null)
    {
        $this->service = $service ?: new CintRespondentOutcomeService();
    }

    /**
     * @param int|null $now ricezione (timestamp UTC); default: adesso, con i microsecondi
     * @return array ok, reason, received, stored, duplicates, invalid, failed (messaggi non salvati), reviews (casi aperti),
     *               keys (solo se il corpo e' rifiutato), messages (per posizione nel corpo: status stored|duplicate|invalid|failed, event_id, event, decision)
     * @throws \LogicException dentro una transazione aperta (il commit non sarebbe garantito al ritorno)
     */
    public function storeBody(string $body, int $now = null): array
    {
        $this->assertNoTransaction();
        $out = ['ok' => false, 'reason' => null, 'received' => 0, 'stored' => 0, 'duplicates' => 0, 'invalid' => 0,
            'failed' => 0, 'reviews' => 0, 'messages' => []];
        $parsed = $this->service->parse($body);
        if (!$parsed['ok']) {
            $out['reason'] = $parsed['reason'];
            $out['keys'] = $parsed['keys'] ?? [];

            return $out;
        }
        $micro = $now === null ? microtime(true) : (float) $now;
        $time = (int) floor($micro);
        $receivedAt = CintClock::sql($time) . sprintf('.%06d', (int) (($micro - $time) * 1000000));

        $out['received'] = count($parsed['messages']);
        $groups = [];
        $invalid = [];
        foreach ($parsed['messages'] as $i => $raw) {
            $n = $this->service->normalize(is_array($raw) ? $raw : []);
            $errors = $n['ok'] ? self::outOfRange($n['data']) : $n['errors'];
            if ($errors) {
                $out['messages'][$i] = self::message('invalid');
                $invalid[$i] = implode(',', $errors);
                continue;
            }
            // prefisso: un respondent_id numerico come chiave diventerebbe un intero
            $groups['r:' . $n['data']['respondent_id']][$i] = $raw;
        }

        if ($invalid) {
            self::log('warning', 'Respondent Outcomes: messaggi non validi', ['count' => count($invalid),
                'fields_by_position' => array_slice($invalid, 0, self::MAX_LOGGED, true)]);
        }

        $failures = 0;
        foreach ($groups as $key => $messages) {
            $saved = null;
            if ($failures < self::MAX_FAILURES) {
                try {
                    $saved = DB::transaction(function () use ($key, $messages, $time, $receivedAt) {
                        return $this->storeSession(substr($key, 2), $messages, $time, $receivedAt);
                    }, self::ATTEMPTS);
                } catch (\Throwable $e) {
                    $failures++;
                    self::log('error', 'Respondent Outcomes: sessione non salvata', [
                        'respondent_id' => substr($key, 2), 'messages' => count($messages)] + self::errorContext($e));
                }
            }
            $out['messages'] += $saved !== null ? $saved : array_fill_keys(array_keys($messages), self::message('failed'));
        }

        ksort($out['messages']);
        $counters = ['stored' => 'stored', 'duplicate' => 'duplicates', 'invalid' => 'invalid', 'failed' => 'failed'];
        foreach ($out['messages'] as $m) {
            $out[$counters[$m['status']]]++;
            $out['reviews'] += (int) $m['review'];
        }
        $out['ok'] = $out['failed'] === 0;
        $out['reason'] = $out['ok'] ? null : 'storage';

        return $out;
    }

    /**
     * Complete programmate scadute: chiuse se il redirect ha accreditato nel frattempo, altrimenti da verificare.
     * Ripetibile e concorrente: ogni caso cambia stato una sola volta.
     *
     * @return array checked, opened, closed, failed
     * @throws \LogicException dentro una transazione aperta
     */
    public function processDueReviews(int $limit = 500, int $now = null): array
    {
        $this->assertNoTransaction();
        $now = $now !== null ? $now : time();
        $out = ['checked' => 0, 'opened' => 0, 'closed' => 0, 'failed' => 0];
        $due = DB::table(self::EVENTS)
            ->where('review_status', CintRespondentOutcomeService::REVIEW_SCHEDULED)
            ->where('review_due_at', '<=', CintRespondentOutcomeService::micro(CintClock::sql($now)))
            ->orderBy('review_due_at')->orderBy('id')->limit(max(1, $limit))
            ->get(['id', 'respondent_id']);

        foreach ($due as $row) {
            $out['checked']++;
            try {
                $to = DB::transaction(function () use ($row, $now) {
                    return $this->processDueReview((int) $row->id, $row->respondent_id, $now);
                }, self::ATTEMPTS);
            } catch (\Throwable $e) {
                $out['failed']++;
                self::log('error', 'Respondent Outcomes: verifica programmata non elaborata', ['event_id' => (int) $row->id] + self::errorContext($e));
                if ($out['failed'] >= self::MAX_FAILURES) {
                    break;
                }
                continue;
            }
            $out['opened'] += (int) ($to === CintRespondentOutcomeService::REVIEW_OPEN);
            $out['closed'] += (int) ($to === CintRespondentOutcomeService::REVIEW_AUTO_CLOSED);
        }

        return $out;
    }

    /**
     * Chiusura manuale di un caso "da verificare" (2 -> 3) con operatore, data, motivazione e nota. Una sola volta: il
     * secondo operatore, o un doppio invio, trova il caso gia' chiuso e non sovrascrive nulla. I casi programmati non si
     * chiudono a mano (il redirect puo' ancora accreditare). Nessuna modifica a messaggi, inviti, Bytes o altri casi.
     *
     * L'autorizzazione spetta al chiamante (CintReviewPermission).
     *
     * @return string closed | not_found | scheduled | already_closed | not_credited | note_too_long | busy | failed
     * @throws \InvalidArgumentException motivazione, nota od operatore non validi
     * @throws \LogicException dentro una transazione aperta
     */
    public function closeReview(int $eventId, int $operatorId, string $resolution, string $note, int $now = null): string
    {
        if ($operatorId < 1 || !array_key_exists($resolution, self::RESOLUTIONS) || !self::validNote($note)) {
            throw new \InvalidArgumentException('Chiusura della verifica: dati non validi.');
        }
        $result = $this->withReviewLock($eventId, function () use ($eventId, $operatorId, $resolution, $note, $now) {
            return $this->close($eventId, $operatorId, $resolution, $note, $now);
        });

        return $result !== null ? $result : 'busy';
    }

    /**
     * Registra chi autorizza l'accredito PRIMA che parta, sul caso ancora da verificare: se il processo si interrompe o la
     * chiusura fallisce, operatore, data e nota restano. Da chiamare solo dentro withReviewLock() (CintManualCreditService).
     *
     * @return bool false se il caso non e' piu' da verificare: l'accredito non deve partire
     */
    public function recordAuthorization(int $eventId, int $operatorId, string $note, int $now = null): bool
    {
        return $this->updateOpenReview($eventId, ['reviewed_at' => CintRespondentOutcomeService::micro(CintClock::sql($now !== null ? $now : time())),
            'reviewed_by' => $operatorId, 'review_resolution' => self::RESOLUTION_AUTHORIZED, 'review_note' => trim($note)]);
    }

    /** Annulla recordAuthorization() quando e' certo che l'autorizzazione non ha prodotto alcun accredito. */
    public function discardAuthorization(int $eventId): bool
    {
        return $this->updateOpenReview($eventId, ['reviewed_at' => null, 'reviewed_by' => null, 'review_resolution' => null, 'review_note' => null]);
    }

    private function updateOpenReview(int $eventId, array $set): bool
    {
        $this->assertNoTransaction();

        return DB::transaction(function () use ($eventId, $set) {
            $event = DB::table(self::EVENTS)->where('id', $eventId)->lockForUpdate()->first(['review_status']);
            if (!$event || (int) $event->review_status !== CintRespondentOutcomeService::REVIEW_OPEN) {
                return false;
            }
            DB::table(self::EVENTS)->where('id', $eventId)->update($set);

            return true;
        }, self::ATTEMPTS);
    }

    /**
     * Chiusura del caso dopo un accredito manuale riuscito, con i dati di recordAuthorization().
     * Da chiamare solo dentro withReviewLock() (CintManualCreditService).
     *
     * @return string come closeReview(); not_credited se l'invito non risulta accreditato
     */
    public function closeCredited(int $eventId, int $operatorId, string $note, int $now = null): string
    {
        return $this->close($eventId, $operatorId, self::RESOLUTION_AUTHORIZED, $note, $now);
    }

    /**
     * Esegue $action con il caso riservato a questa connessione: chiusura e accredito manuale dello stesso caso mai insieme.
     * GET_LOCK e non un lock di riga, perche' l'accredito non puo' stare in una transazione (tabelle MyISAM).
     *
     * @return mixed risultato di $action, null se il caso e' occupato
     * @throws \LogicException dentro una transazione aperta
     */
    public function withReviewLock(int $eventId, callable $action)
    {
        $this->assertNoTransaction();
        // i lock di MySQL valgono per tutto il server: il nome comprende il database (massimo 64 caratteri)
        $name = 'cxreview_' . md5(DB::connection()->getDatabaseName() . ':' . $eventId);
        if ((int) DB::selectOne('SELECT GET_LOCK(?, ?) AS l', [$name, self::REVIEW_LOCK_WAIT])->l !== 1) {
            return null;
        }
        try {
            return $action();
        } finally {
            try {
                DB::selectOne('SELECT RELEASE_LOCK(?) AS l', [$name]);
            } catch (\Throwable $e) {
                // connessione persa: MySQL ha gia' liberato il lock
            }
        }
    }

    public static function resolutionLabel($resolution): string
    {
        return (self::RESOLUTIONS + [self::RESOLUTION_AUTHORIZED => 'Accredito autorizzato'])[$resolution] ?? (string) $resolution;
    }

    private function close(int $eventId, int $operatorId, string $resolution, string $note, int $now = null): string
    {
        $note = trim($note);
        $respondentId = DB::table(self::EVENTS)->where('id', $eventId)->value('respondent_id');
        if ($respondentId === null) {
            return 'not_found';
        }
        $set = ['reviewed_at' => CintRespondentOutcomeService::micro(CintClock::sql($now !== null ? $now : time())),
            'reviewed_by' => $operatorId, 'review_resolution' => $resolution, 'review_note' => $note];
        try {
            return DB::transaction(function () use ($eventId, $respondentId, $set) {
                $event = $this->lockReview($eventId, $respondentId);
                $from = $event ? (int) $event->review_status : CintRespondentOutcomeService::REVIEW_NONE;
                if ($from === CintRespondentOutcomeService::REVIEW_NONE) {
                    return 'not_found';
                }
                if ($from !== CintRespondentOutcomeService::REVIEW_OPEN) {
                    return $from === CintRespondentOutcomeService::REVIEW_SCHEDULED ? 'scheduled' : 'already_closed';
                }
                if (in_array($set['review_resolution'], [self::RESOLUTION_ALREADY_CREDITED, self::RESOLUTION_AUTHORIZED], true) && ($event->invite_id === null
                    || (int) DB::table('cint_exchange_invites')->where('id', $event->invite_id)->value('credit_status') !== CintRewardService::STATUS_CREDITED)) {
                    return 'not_credited';
                }
                // autorizzazione rimasta senza chiusura: chi l'ha data, quando e perche' restano nella nota
                if ($set['review_resolution'] !== self::RESOLUTION_AUTHORIZED && $event->review_resolution === self::RESOLUTION_AUTHORIZED) {
                    if (mb_strlen($set['review_note']) > self::NOTE_MAX_AFTER_AUTHORIZATION) {
                        return 'note_too_long';
                    }
                    $set['review_note'] = 'Accredito autorizzato dall\'operatore ' . $event->reviewed_by . ' il ' . CintClock::display($event->reviewed_at)
                        . ': ' . $event->review_note . "\nChiusura: " . $set['review_note'];
                }

                return $this->changeReview($eventId, $respondentId, $from, CintRespondentOutcomeService::REVIEW_RESOLVED, $set['reviewed_at'], $set)
                    ? 'closed' : 'already_closed';
            }, self::ATTEMPTS);
        } catch (\Throwable $e) {
            self::log('error', 'Respondent Outcomes: verifica non chiusa', ['event_id' => $eventId] + self::errorContext($e));

            return 'failed';
        }
    }

    /** Nota della chiusura: almeno un carattere visibile, UTF-8 valido, entro la colonna. */
    public static function validNote(string $note, int $max = self::NOTE_MAX): bool
    {
        return preg_match('/[^\s\p{Z}\p{C}]/u', $note) === 1 && mb_strlen(trim($note)) <= $max;
    }

    /*
    |--------------------------------------------------------------------------
    | Dentro la transazione
    |--------------------------------------------------------------------------
    */

    private function storeSession(string $respondentId, array $messages, int $time, string $receivedAt): array
    {
        DB::insert('INSERT INTO ' . self::SESSIONS . ' (respondent_id, identity_status, marketplace_status, client_status, category,
                first_event_id, last_event_id, event_count, created_at, updated_at)
            VALUES (?, ?, 0, 0, ?, 0, 0, 0, ?, ?) ON DUPLICATE KEY UPDATE respondent_id = VALUES(respondent_id)',
            [$respondentId, CintRespondentOutcomeService::ID_NO_MATCH, CintOutcomeClassifier::UNKNOWN, $receivedAt, $receivedAt]);
        $session = (array) $this->lockSession($respondentId);

        $results = [];
        $changed = false;
        foreach ($messages as $i => $raw) {
            $r = $this->service->process($raw, self::state($session), $time);
            if (!$r['ok']) {
                throw new \RuntimeException('messaggio non piu\' valido');
            }
            $r = $this->service->withCreditedHistory($r, $time);
            $eventId = $this->insertEvent($r, $receivedAt);
            if ($eventId === null) {
                $results[$i] = self::message('duplicate', null, CintRespondentOutcomeService::EV_DUPLICATE, CintRespondentOutcomeService::D_IGNORE);
                continue;
            }
            $session = self::nextSession($session, $r, $eventId, $receivedAt);
            $changed = true;
            $results[$i] = self::message('stored', $eventId, $r['event'], $r['decision'], $r['review'] !== null);
        }
        if ((int) $session['last_event_id'] === 0) {
            throw new \RuntimeException('eventi presenti senza la riga della sessione');
        }
        if ($changed) {
            DB::table(self::SESSIONS)->where('respondent_id', $respondentId)
                ->update(array_diff_key($session, ['respondent_id' => 1, 'created_at' => 1]));
        }

        return $results;
    }

    /** @return int|null id dell'evento, null se il contenuto era gia' ricevuto (contata la ricezione) */
    private function insertEvent(array $r, string $receivedAt)
    {
        $d = $r['data'];
        $c = $r['classification'];
        $id = $r['identity'];
        $warnings = $r['warnings'];

        // valori accessori oltre i limiti della colonna: restano nel payload, senza perdere il messaggio
        $revenue = $d['revenue_per_interview'];
        if ($revenue !== null && strlen(explode('.', $revenue['value'])[0]) > self::REVENUE_INT_DIGITS) {
            $revenue = null;
            $warnings[] = 'revenue_out_of_range';
        }
        $buyerId = $d['buyer_id'];
        if ($buyerId !== null && $buyerId > self::UINT_MAX) {
            $buyerId = null;
            $warnings[] = 'buyer_id_out_of_range';
        }

        $row = [
            'respondent_id'         => $d['respondent_id'],
            'fingerprint'           => $r['fingerprint'],
            'received_at'           => $receivedAt,
            'last_received_at'      => $receivedAt,
            'identity_status'       => $id['status'],
            'invite_id'             => $id['invite_id'],
            'claimed_invite_id'     => $id['claimed_invite_id'],
            'survey_id'             => $id['survey_id'],
            'parent_session_id'     => $d['parent_session_id'],
            'marketplace_status'    => $d['marketplace_status'],
            'client_status'         => $d['client_status'],
            'category'              => $c['category'],
            'outcome'               => $c['outcome'],
            'is_final'              => (int) $c['final'],
            'entry_date'            => $d['entry_date'],
            'last_date'             => $d['last_date'],
            'revenue_value'         => $revenue['value'] ?? null,
            'revenue_currency'      => $revenue['currency_code'] ?? null,
            'buyer_id'              => $buyerId,
            'study_type'            => $d['study_type'],
            'event'                 => $r['event'],
            'out_of_order'          => (int) $r['out_of_order'],
            'reconciliation'        => $r['reconciliation'],
            'reconciliation_reason' => $d['reconciliation_reason_description'],
            'decision'              => $r['decision'],
            'review_type'           => $r['review']['type'] ?? null,
            'review_status'         => $r['review']['status'] ?? CintRespondentOutcomeService::REVIEW_NONE,
            'review_due_at'         => $r['review']['due_at'] ?? null,
            'warnings'              => $warnings ? mb_substr(implode(';', $warnings), 0, 500) : null,
            'payload'               => CintRespondentOutcomeService::payload($r),
        ];
        // righe toccate: 1 = inserita, 2 = gia' presente e aggiornata
        $affected = DB::affectingStatement(
            'INSERT INTO ' . self::EVENTS . ' (' . implode(', ', array_keys($row)) . ')
             VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')
             ON DUPLICATE KEY UPDATE receive_count = receive_count + 1,
                last_received_at = GREATEST(last_received_at, VALUES(last_received_at))',
            array_values($row)
        );

        return $affected === 1 ? (int) DB::getPdo()->lastInsertId() : null;
    }

    private function processDueReview(int $eventId, string $respondentId, int $now)
    {
        $event = $this->lockReview($eventId, $respondentId);
        if (!$event) {
            return null;
        }
        $from = (int) $event->review_status;
        $invite = $event->invite_id !== null
            ? DB::table('cint_exchange_invites')->where('id', $event->invite_id)->first() : null;
        $to = CintRespondentOutcomeService::dueReviewStatus($from, $event->review_type, $event->review_due_at, $invite, $now);
        if ($to === $from) {
            return null;
        }
        $at = CintRespondentOutcomeService::micro(CintClock::sql($now));
        $set = $to === CintRespondentOutcomeService::REVIEW_AUTO_CLOSED
            ? ['reviewed_at' => $at, 'review_resolution' => self::RESOLUTION_REDIRECT] : [];

        return $this->changeReview($eventId, $respondentId, $from, $to, $at, $set) ? $to : null;
    }

    /** Stesso ordine di lock del salvataggio: prima la sessione, poi l'evento. */
    private function lockReview(int $eventId, string $respondentId)
    {
        if (!$this->lockSession($respondentId)) {
            throw new \RuntimeException('evento senza la riga della sessione');
        }

        return DB::table(self::EVENTS)->where('id', $eventId)->lockForUpdate()
            ->first(['invite_id', 'review_type', 'review_status', 'review_due_at', 'reviewed_at', 'reviewed_by', 'review_resolution', 'review_note']);
    }

    /** Cambio di stato condizionato a quello letto, con il contatore degli irrisolti. @return bool false se gia' cambiato */
    private function changeReview(int $eventId, string $respondentId, int $from, int $to, string $at, array $set): bool
    {
        if (DB::table(self::EVENTS)->where('id', $eventId)->where('review_status', $from)->update(['review_status' => $to] + $set) !== 1) {
            return false;
        }
        $delta = CintRespondentOutcomeService::unresolvedDelta($from, $to);
        if ($delta !== 0) {
            // colonna UNSIGNED: un contatore incoerente fa fallire e annullare la transazione, non diventa negativo
            DB::update('UPDATE ' . self::SESSIONS . ' SET unresolved_review_count = unresolved_review_count ' . sprintf('%+d', $delta)
                . ', updated_at = GREATEST(updated_at, ?) WHERE respondent_id = ?', [$at, $respondentId]);
        }

        return true;
    }

    private function lockSession(string $respondentId)
    {
        return DB::table(self::SESSIONS)->where('respondent_id', $respondentId)->lockForUpdate()->first();
    }

    /*
    |--------------------------------------------------------------------------
    | Funzioni pure
    |--------------------------------------------------------------------------
    */

    /** Riga della sessione -> stato per process(). Le impronte non servono: i duplicati li decide il vincolo UNIQUE. */
    private static function state(array $s): ?array
    {
        if ((int) $s['last_event_id'] === 0) {
            return null;
        }

        return [
            'last' => ['classification' => ['category' => $s['category'], 'final' => (bool) $s['is_final']],
                'data' => ['last_date' => $s['last_date']]],
            'max_last_date' => $s['max_last_date'],
            'fingerprints' => [],
        ];
    }

    /**
     * Sessione dopo un messaggio nuovo: sempre l'ultimo ricevuto, identificazione compresa (invite_id e identity_status
     * restano coerenti tra loro; le associazioni precedenti sono nel registro).
     */
    private static function nextSession(array $s, array $r, int $eventId, string $receivedAt): array
    {
        $d = $r['data'];
        $max = $s['max_last_date'];
        if ($d['last_date'] !== null && ($max === null || strcmp($d['last_date'], $max) > 0)) {
            $max = $d['last_date'];
        }
        $review = $r['review'];

        return array_merge($s, [
            'parent_session_id'  => $d['parent_session_id'],
            'identity_status'    => $r['identity']['status'],
            'invite_id'          => $r['identity']['invite_id'],
            'survey_id'          => $r['identity']['survey_id'],
            'marketplace_status' => $d['marketplace_status'],
            'client_status'      => $d['client_status'],
            'category'           => $r['classification']['category'],
            'outcome'            => $r['classification']['outcome'],
            'is_final'           => (int) $r['classification']['final'],
            'entry_date'         => $d['entry_date'],
            'last_date'          => $d['last_date'],
            'max_last_date'      => $max,
            'reconciliation'     => $r['reconciliation'] !== null ? $r['reconciliation'] : $s['reconciliation'],
            'first_event_id'     => (int) $s['first_event_id'] ?: $eventId,
            'last_event_id'      => $eventId,
            'event_count'        => (int) $s['event_count'] + 1,
            'out_of_order_count' => (int) $s['out_of_order_count'] + (int) $r['out_of_order'],
            'unresolved_review_count' => (int) $s['unresolved_review_count'] + ($review === null ? 0
                : CintRespondentOutcomeService::unresolvedDelta(CintRespondentOutcomeService::REVIEW_NONE, $review['status'])),
            'last_review_event_id' => $review !== null ? $eventId : $s['last_review_event_id'],
            'updated_at'         => max($s['updated_at'], $receivedAt),
        ]);
    }

    /** Campi essenziali che la colonna rifiuterebbe: il messaggio e' non valido, un nuovo invio non lo salverebbe comunque. */
    private static function outOfRange(array $d): array
    {
        $bad = [];
        foreach (['marketplace_status', 'client_status'] as $k) {
            if ($d[$k] > self::INT_MAX) {
                $bad[] = $k;
            }
        }
        foreach (['entry_date', 'last_date'] as $k) {
            if ($d[$k] !== null && !preg_match('/^[1-9]\d{3}-/', $d[$k])) {
                $bad[] = $k;
            }
        }

        return $bad;
    }

    private static function message(string $status, int $eventId = null, string $event = null, string $decision = null, bool $review = false): array
    {
        return ['status' => $status, 'event_id' => $eventId, 'event' => $event, 'decision' => $decision, 'review' => $review];
    }

    private static function errorContext(\Throwable $e): array
    {
        return ['error' => get_class($e), 'code' => $e instanceof \PDOException ? ($e->errorInfo[1] ?? null) : null];
    }

    /** Un errore di log non deve mai cambiare l'esito del salvataggio. */
    private static function log(string $level, string $message, array $context): void
    {
        try {
            Log::channel('cint_exchange')->{$level}($message, $context);
        } catch (\Throwable $e) {
            // ignorato di proposito
        }
    }

    private function assertNoTransaction(): void
    {
        if (DB::transactionLevel() > 0) {
            throw new \LogicException('CintRespondentOutcomeStore non va chiamato dentro una transazione.');
        }
    }
}
