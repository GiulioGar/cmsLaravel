<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\DB;

/**
 * Feed Respondent Outcomes v2 (https://developer.lucidhq.com/, sezione "Feed Respondent Outcomes v2"; FAQ
 * https://help.cint.com/docs/ce-feed-faq). Prima fase: validazione, normalizzazione, identificazione e
 * classificazione dei messaggi, piu' una DECISIONE PROPOSTA. Nessuna scrittura, nessun accredito o storno,
 * nessuna modifica degli esiti gia' registrati, nessuna sottoscrizione.
 *
 * Cosa dice la documentazione (letta il 18/12/2026):
 * - un oggetto Respondent per sessione: respondent_id, parent_session_id, panelist_id (PID), session_id (MID),
 *   marketplace_status, client_status, entry_date, last_date, survey_id, revenue_per_interview {value, currency_code},
 *   study_type, buyer_id, proof_cost_per_interview, reconciliation_reason_description. Nessuna busta documentata:
 *   si accettano un oggetto o una lista di oggetti;
 * - piu' messaggi per la stessa sessione: "store the last message received as the final outcome". Nessun ID di
 *   messaggio, numero di sequenza o garanzia di ordine; retry fino a 24 ore (at-least-once): duplicati attesi;
 * - PID e MID vuoti con marketplace_status 236 (consenso negato) e 237, o se non passati nell'Entry Link;
 *   survey_id, study_type, buyer_id e RPI assenti se la terminazione avviene prima dell'assegnazione di una survey;
 * - riconciliazioni: reconciliation_reason_description e client_status 26 / 28 / 38 (FAQ); 11 = Adjusted to complete.
 *
 * Regole definitive (confermate il 18/12/2026):
 * - si conservano lo storico dei messaggi e lo stato piu' recente comunicato da Cint (ultimo ricevuto);
 * - duplicato = stesso respondent_id e stessa impronta di un messaggio gia' ricevuto (non solo l'ultimo): non si
 *   registra due volte, se ne conta la ricezione;
 * - fuori ordine = last_date anteriore al massimo gia' ricevuto per la sessione: conservato, applicato come ultimo
 *   ricevuto e segnalato in verifica manuale; mai scartato in automatico in base a last_date;
 * - riconciliazioni positive e negative SEMPRE in verifica manuale: negativa = completa -> esito finale diverso o
 *   codice di riconciliazione non completo (26 / 28 / 38 o motivo presente); positiva = esito finale non completo ->
 *   completa o client 11. Il passaggio da "in corso" a completa e' una normale progressione;
 * - completa ricevuta solo dal webhook: verifica manuale programmata dopo 10 minuti, da aprire solo se nel frattempo
 *   l'accredito tramite redirect non e' avvenuto (deferredCompleteStatus);
 * - esiti senza identificazione certa: solo statistiche, nessuna associazione forzata (invite_id solo se certo;
 *   claimed_invite_id = invito indicato dal MID, a solo scopo di indagine);
 * - nessun accredito o storno automatico tramite Respondent Outcomes;
 * - identificazione dal MID (CintInviteIdentity) con verifica di PID, survey e invio; senza MID ma con PID e survey,
 *   ricerca tra gli inviti inviati di quella survey (UNIQUE survey + utente: risultato univoco). Mai dal solo respondent_id.
 *
 * Dati sensibili: nei risultati il PID non compare (solo pid_present); user_id solo nella riga dell'invito letta
 * dal chiamante. La chiave PID non entra mai nei risultati.
 */
class CintRespondentOutcomeService
{
    const MAX_BODY_BYTES = 10485760;
    const MAX_MESSAGES = 5000;
    const MAX_ID_LENGTH = 128;
    const MAX_REASON_LENGTH = 500;
    const MAX_PID_SCAN = 5000;

    /** marketplace_status con PID/MID vuoti documentati (consenso / eta' minima). */
    const ANONYMOUS_MARKETPLACE_CODES = [236, 237];

    // identificazione
    const ID_MATCHED = 'matched';
    const ID_MATCHED_BY_PID = 'matched_by_pid';
    const ID_ANONYMOUS_DOCUMENTED = 'anonymous_documented';
    const ID_ANONYMOUS_UNEXPECTED = 'anonymous_unexpected';
    const ID_FOREIGN = 'foreign';                 // PID/MID non generati da Millebytes Cint Exchange (es. vecchia integrazione)
    const ID_INVITE_NOT_FOUND = 'invite_not_found';
    const ID_INVITE_NOT_SENT = 'invite_not_sent';
    const ID_SURVEY_MISMATCH = 'survey_mismatch';
    const ID_PID_MISSING = 'pid_missing';
    const ID_PID_MISMATCH = 'pid_mismatch';
    const ID_NO_MATCH = 'no_match';

    // evento rispetto all'ultimo messaggio applicato della stessa sessione
    const EV_NEW = 'new';
    const EV_UPDATE = 'update';
    const EV_DUPLICATE = 'duplicate';
    const EV_OUT_OF_ORDER = 'out_of_order';

    // riconciliazione
    const REC_NONE = null;
    const REC_POSITIVE = 'positive';
    const REC_NEGATIVE = 'negative';

    // decisioni proposte (nessuna eseguita qui)
    const D_IGNORE = 'ignore';                         // duplicato: si conta solo la ricezione
    const D_INVALID = 'invalid';                       // messaggio non valido: solo log
    const D_STATS_ONLY = 'stats_only';                 // invito non identificato con certezza: solo statistiche
    const D_PENDING = 'pending';                       // sessione in corso: nessun esito
    const D_RECORD = 'record_outcome';                 // esito non completo, invito senza esito: registrabile
    const D_CONFIRMED = 'confirmed';                   // stesso esito gia' registrato (completa: gia' accreditata)
    const D_COMPLETE_REVIEW = 'complete_review';       // completa dal solo webhook: verifica dopo 10 minuti
    const D_CREDIT_REVIEW = 'credit_review';           // riconciliazione positiva
    const D_REVERSAL_REVIEW = 'reversal_review';       // riconciliazione negativa o esito non completo su completa
    const D_CONFLICT = 'outcome_conflict';             // esito diverso da quello registrato, senza riconciliazione
    const D_ORDER_REVIEW = 'order_review';             // aggiornamento fuori ordine

    /** Decisioni che aprono un caso di verifica manuale => secondi di attesa prima dell'apertura. */
    const REVIEW_DECISIONS = [
        self::D_COMPLETE_REVIEW => self::COMPLETE_REVIEW_DELAY_SECONDS,
        self::D_CREDIT_REVIEW   => 0,
        self::D_REVERSAL_REVIEW => 0,
        self::D_CONFLICT        => 0,
        self::D_ORDER_REVIEW    => 0,
    ];
    const COMPLETE_REVIEW_DELAY_SECONDS = 600;

    // stato dei casi di verifica (cint_exchange_outcome_events.review_status)
    const REVIEW_NONE = 0;
    const REVIEW_SCHEDULED = 1;      // in attesa di review_due_at (completa: attesa del redirect)
    const REVIEW_OPEN = 2;           // da verificare
    const REVIEW_RESOLVED = 3;       // verificata da un operatore
    const REVIEW_AUTO_CLOSED = 4;    // completa gia' accreditata tramite redirect allo scadere dell'attesa
    const REVIEW_SUPERSEDED = 5;     // sostituita da un caso piu' recente della stessa sessione

    const FIELDS = ['respondent_id', 'parent_session_id', 'panelist_id', 'session_id', 'marketplace_status', 'client_status',
        'entry_date', 'last_date', 'survey_id', 'revenue_per_interview', 'study_type', 'buyer_id', 'proof_cost_per_interview',
        'reconciliation_reason_description'];

    /** @var CintOutcomeClassifier */
    private $classifier;
    /** @var CintInviteIdentity */
    private $identity;

    public function __construct(CintOutcomeClassifier $classifier = null, CintInviteIdentity $identity = null)
    {
        $this->classifier = $classifier ?: new CintOutcomeClassifier();
        $this->identity = $identity ?: new CintInviteIdentity();
    }

    /*
    |--------------------------------------------------------------------------
    | Corpo della richiesta
    |--------------------------------------------------------------------------
    */

    /**
     * @return array ok, reason, messages (lista di array grezzi)
     */
    public function parse(string $body): array
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            return ['ok' => false, 'reason' => 'body_size', 'messages' => []];
        }
        $data = json_decode($body, true, 32);
        if (!is_array($data)) {
            return ['ok' => false, 'reason' => 'json_invalid', 'messages' => []];
        }
        // lista = chiavi 0..n-1 (attenzione: range(0, -1) vale [0, -1], quindi [] va trattato a parte)
        $list = $data === [] ? [] : (array_keys($data) === range(0, count($data) - 1) ? $data : [$data]);
        if (!$list || count($list) > self::MAX_MESSAGES) {
            return ['ok' => false, 'reason' => 'message_count', 'messages' => []];
        }

        return ['ok' => true, 'reason' => null, 'messages' => array_values($list)];
    }

    /**
     * Elabora tutti i messaggi di un corpo, nell'ordine ricevuto. $session(respondent_id) restituisce lo stato della
     * sessione (in futuro da cint_exchange_sessions + impronte di cint_exchange_outcome_events) o null; i messaggi
     * dello stesso corpo si vedono tra loro (un duplicato nello stesso invio e' riconosciuto).
     *
     * @param callable|null $session function (string $respondentId): ?array (vedi advance())
     * @return array ok, reason, results
     */
    public function processBody(string $body, callable $session = null, int $now = null): array
    {
        $parsed = $this->parse($body);
        if (!$parsed['ok']) {
            return ['ok' => false, 'reason' => $parsed['reason'], 'results' => []];
        }
        $sessions = [];
        $results = [];
        foreach ($parsed['messages'] as $raw) {
            $rid = is_array($raw) && isset($raw['respondent_id']) && is_string($raw['respondent_id']) ? $raw['respondent_id'] : null;
            if ($rid !== null && !array_key_exists($rid, $sessions)) {
                $sessions[$rid] = $session ? $session($rid) : null;
            }
            $r = $this->process(is_array($raw) ? $raw : [], $rid !== null ? $sessions[$rid] : null, $now);
            if ($rid !== null && $r['ok']) {
                $sessions[$rid] = self::advance($sessions[$rid], $r);
            }
            $results[] = $r;
        }

        return ['ok' => true, 'reason' => null, 'results' => $results];
    }

    /**
     * Stato di sessione dopo un risultato di process(): last = ultimo messaggio ricevuto (non duplicato),
     * max_last_date = last_date piu' recente ricevuto, fingerprints = impronte gia' ricevute.
     *
     * @param array|null $session last, max_last_date, fingerprints
     */
    public static function advance($session, array $result): array
    {
        $s = $session ?: ['last' => null, 'max_last_date' => null, 'fingerprints' => []];
        if (empty($result['ok']) || $result['event'] === self::EV_DUPLICATE) {
            return $s;
        }
        $s['last'] = $result;
        $s['fingerprints'][] = $result['fingerprint'];
        $date = $result['data']['last_date'];
        if ($date !== null && ($s['max_last_date'] === null || strcmp($date, $s['max_last_date']) > 0)) {
            $s['max_last_date'] = $date;
        }

        return $s;
    }

    /**
     * Un messaggio: normalizzazione, classificazione, identificazione, confronto con la sessione, decisione proposta.
     *
     * @param array|null $session stato della sessione (advance()); null = primo messaggio
     * @param int|null   $now     ricezione (timestamp UTC) per la scadenza della verifica
     */
    public function process(array $raw, array $session = null, int $now = null): array
    {
        $n = $this->normalize($raw);
        if (!$n['ok']) {
            return ['ok' => false, 'errors' => $n['errors'], 'warnings' => $n['warnings'], 'data' => null, 'fingerprint' => null,
                'classification' => null, 'identity' => null, 'event' => null, 'out_of_order' => false, 'reconciliation' => null,
                'decision' => self::D_INVALID, 'proposed_outcome' => null, 'review' => null, 'applied' => false];
        }
        $data = $n['data'];
        $classification = $this->classifier->classifyStatus($data['marketplace_status'], $data['client_status']);
        $compare = self::compare($data, $n['fingerprint'], $classification, $session);
        $identity = $compare['event'] === self::EV_DUPLICATE && isset($session['last']['identity'])
            ? $session['last']['identity'] : $this->identify($data);
        $decision = self::decide($classification, $identity, $compare);

        return [
            'ok'               => true,
            'errors'           => [],
            'warnings'         => $n['warnings'],
            'data'             => self::publicData($data),
            'fingerprint'      => $n['fingerprint'],
            'classification'   => $classification,
            'identity'         => $identity,
            'event'            => $compare['event'],
            'out_of_order'     => $compare['event'] === self::EV_OUT_OF_ORDER,
            'reconciliation'   => $compare['reconciliation'],
            'decision'         => $decision['decision'],
            'proposed_outcome' => $decision['outcome'],
            'review'           => self::review($decision['decision'], $now !== null ? $now : time()),
            'applied'          => $compare['event'] !== self::EV_DUPLICATE,
        ];
    }

    /**
     * Caso di verifica manuale aperto da una decisione, o null.
     *
     * @return array|null type (= decisione), status (REVIEW_SCHEDULED | REVIEW_OPEN), due_at (UTC)
     */
    public static function review(string $decision, int $now): ?array
    {
        if (!array_key_exists($decision, self::REVIEW_DECISIONS)) {
            return null;
        }
        $delay = self::REVIEW_DECISIONS[$decision];

        return ['type' => $decision, 'status' => $delay > 0 ? self::REVIEW_SCHEDULED : self::REVIEW_OPEN,
            'due_at' => CintClock::sql($now + $delay)];
    }

    /**
     * Allo scadere dell'attesa di una completa ricevuta dal solo webhook: chiusura automatica se nel frattempo
     * l'invito e' stato accreditato tramite redirect (outcome 2 + credit_status 2), altrimenti caso da verificare.
     * Nessun accredito in nessun caso.
     *
     * @param object|null $invite riga attuale di cint_exchange_invites
     */
    public static function deferredCompleteStatus($invite): int
    {
        $credited = $invite && $invite->outcome !== null && (int) $invite->outcome === CintOutcomeClassifier::OUTCOME_COMPLETE
            && (int) ($invite->credit_status ?? 0) === CintRewardService::STATUS_CREDITED;

        return $credited ? self::REVIEW_AUTO_CLOSED : self::REVIEW_OPEN;
    }

    /*
    |--------------------------------------------------------------------------
    | Normalizzazione
    |--------------------------------------------------------------------------
    */

    /**
     * @return array ok, errors, warnings, data (campi normalizzati), fingerprint
     */
    public function normalize(array $raw): array
    {
        $errors = [];
        $warnings = [];
        $d = [];

        $d['respondent_id'] = self::id($raw['respondent_id'] ?? null);
        if ($d['respondent_id'] === null) {
            $errors[] = 'respondent_id';
        }
        $d['parent_session_id'] = self::id($raw['parent_session_id'] ?? null);
        foreach (['panelist_id', 'session_id'] as $k) {
            $v = $raw[$k] ?? null;
            $d[$k] = is_string($v) && trim($v) === '' ? null : self::id($v);
            if ($v !== null && !(is_string($v) && trim($v) === '') && $d[$k] === null) {
                $errors[] = $k;
            }
        }
        foreach (['marketplace_status', 'client_status'] as $k) {
            $d[$k] = self::int($raw[$k] ?? null, -1);
            if ($d[$k] === null) {
                $errors[] = $k;
            }
        }
        foreach (['entry_date', 'last_date'] as $k) {
            $d[$k] = null;
            if (isset($raw[$k])) {
                $d[$k] = self::date($raw[$k]);
                if ($d[$k] === null) {
                    $errors[] = $k;
                }
            }
        }
        if ($d['last_date'] === null && !in_array('last_date', $errors, true)) {
            $warnings[] = 'last_date_missing';
        }
        $d['survey_id'] = isset($raw['survey_id']) ? self::int($raw['survey_id'], 1) : null;
        if (isset($raw['survey_id']) && $d['survey_id'] === null) {
            $errors[] = 'survey_id';
        }
        $d['buyer_id'] = isset($raw['buyer_id']) ? self::int($raw['buyer_id'], 0) : null;
        if (isset($raw['buyer_id']) && $d['buyer_id'] === null) {
            $warnings[] = 'buyer_id_invalid';
        }
        $d['study_type'] = isset($raw['study_type']) && is_string($raw['study_type']) && preg_match('/^[a-z_]{1,32}\z/', $raw['study_type'])
            ? $raw['study_type'] : null;
        $d['revenue_per_interview'] = null;
        if (isset($raw['revenue_per_interview'])) {
            $d['revenue_per_interview'] = self::money($raw['revenue_per_interview']);
            if ($d['revenue_per_interview'] === null) {
                $errors[] = 'revenue_per_interview';
            }
        }
        $d['proof_cost_per_interview'] = isset($raw['proof_cost_per_interview']) ? self::decimal($raw['proof_cost_per_interview']) : null;
        $reason = $raw['reconciliation_reason_description'] ?? null;
        $d['reconciliation_reason_description'] = is_string($reason) && trim($reason) !== ''
            ? mb_substr(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim($reason)) ?? '', 0, self::MAX_REASON_LENGTH) : null;

        $unknown = array_diff(array_keys($raw), self::FIELDS);
        if ($unknown) {
            $warnings[] = 'unknown_fields:' . implode(',', array_slice(array_map(function ($k) {
                return preg_replace('/[^A-Za-z0-9_]/', '', (string) $k);
            }, $unknown), 0, 10));
        }

        if ($errors) {
            return ['ok' => false, 'errors' => $errors, 'warnings' => $warnings, 'data' => null, 'fingerprint' => null];
        }
        $canonical = $d;
        ksort($canonical);

        return ['ok' => true, 'errors' => [], 'warnings' => $warnings, 'data' => $d,
            'fingerprint' => hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))];
    }

    /*
    |--------------------------------------------------------------------------
    | Identificazione (sola lettura)
    |--------------------------------------------------------------------------
    */

    /**
     * @return array status (ID_*), invite_id (solo se identificato con certezza), claimed_invite_id (dal MID), survey_id, pid_present, mid_present, invite (riga o null)
     */
    public function identify(array $data): array
    {
        $pid = $data['panelist_id'];
        $mid = $data['session_id'];
        $out = ['status' => self::ID_NO_MATCH, 'invite_id' => null, 'claimed_invite_id' => null, 'survey_id' => $data['survey_id'],
            'pid_present' => $pid !== null, 'mid_present' => $mid !== null, 'invite' => null];

        if ($pid === null && $mid === null) {
            $out['status'] = in_array($data['marketplace_status'], self::ANONYMOUS_MARKETPLACE_CODES, true)
                ? self::ID_ANONYMOUS_DOCUMENTED : self::ID_ANONYMOUS_UNEXPECTED;

            return $out;
        }
        if (($pid !== null && !CintInviteIdentity::isValidPid($pid)) || ($mid !== null && !CintInviteIdentity::isValidMid($mid))) {
            $out['status'] = self::ID_FOREIGN;

            return $out;
        }

        if ($mid !== null) {
            $inviteId = CintInviteIdentity::inviteIdFromMid($mid);
            $out['claimed_invite_id'] = $inviteId;
            $invite = DB::table('cint_exchange_invites')->where('id', $inviteId)->first();
            if (!$invite) {
                $out['status'] = self::ID_INVITE_NOT_FOUND;

                return $out;
            }
            if ($data['survey_id'] !== null && (string) $data['survey_id'] !== (string) $invite->survey_id) {
                $out['status'] = self::ID_SURVEY_MISMATCH;

                return $out;
            }
            if ($pid === null) {
                $out['status'] = self::ID_PID_MISSING;

                return $out;
            }
            if (!$this->identity->verifyPid($invite->user_id, $pid)) {
                $out['status'] = self::ID_PID_MISMATCH;

                return $out;
            }
            if ($invite->sent_at === null) {
                $out['status'] = self::ID_INVITE_NOT_SENT;

                return $out;
            }
            $out['status'] = self::ID_MATCHED;
            $out['invite_id'] = (string) $invite->id;
            $out['survey_id'] = (int) $invite->survey_id;
            $out['invite'] = $invite;

            return $out;
        }

        // solo PID: serve la survey; ricerca tra gli inviti inviati di quella survey (UNIQUE survey, utente)
        if ($data['survey_id'] === null) {
            return $out;
        }
        $candidates = DB::table('cint_exchange_invites')->where('survey_id', $data['survey_id'])->whereNotNull('sent_at')
            ->orderBy('id')->limit(self::MAX_PID_SCAN)->get();
        foreach ($candidates as $invite) {
            if ($this->identity->verifyPid($invite->user_id, $pid)) {
                $out['status'] = self::ID_MATCHED_BY_PID;
                $out['invite_id'] = (string) $invite->id;
                $out['invite'] = $invite;

                return $out;
            }
        }

        return $out;
    }

    /*
    |--------------------------------------------------------------------------
    | Confronto e decisione (funzioni pure)
    |--------------------------------------------------------------------------
    */

    /**
     * @param array|null $session stato della sessione (advance())
     * @return array event, reconciliation
     */
    public static function compare(array $data, string $fingerprint, array $classification, array $session = null): array
    {
        $last = $session['last'] ?? null;
        $known = $session['fingerprints'] ?? [];
        if (in_array($fingerprint, $known, true) || ($last['fingerprint'] ?? null) === $fingerprint) {
            return ['event' => self::EV_DUPLICATE, 'reconciliation' => self::REC_NONE];
        }

        $isComplete = $classification['category'] === CintOutcomeClassifier::COMPLETE;
        $rec = self::REC_NONE;
        // dai codici: 11 / 26 / 28 / 38 o motivo di riconciliazione, con o senza storico locale
        if ($classification['final'] && ($classification['reconciliation_code'] || $data['reconciliation_reason_description'] !== null)) {
            $rec = $isComplete ? self::REC_POSITIVE : self::REC_NEGATIVE;
        }
        if ($last === null) {
            return ['event' => self::EV_NEW, 'reconciliation' => $rec];
        }

        // dal cambio di esito rispetto all'ultimo ricevuto
        $prev = $last['classification'] ?? [];
        $wasComplete = ($prev['category'] ?? null) === CintOutcomeClassifier::COMPLETE;
        $wasFinal = !empty($prev['final']);
        if ($wasComplete && $classification['final'] && !$isComplete) {
            $rec = self::REC_NEGATIVE;
        } elseif ($isComplete && $wasFinal && !$wasComplete) {
            $rec = self::REC_POSITIVE;
        }

        $max = $session['max_last_date'] ?? ($last['data']['last_date'] ?? null);
        $late = $max !== null && $data['last_date'] !== null && strcmp($data['last_date'], $max) < 0;

        return ['event' => $late ? self::EV_OUT_OF_ORDER : self::EV_UPDATE, 'reconciliation' => $rec];
    }

    /**
     * Decisione PROPOSTA rispetto all'invito (outcome, credit_status): nulla viene eseguito, nessun accredito o storno.
     *
     * @return array decision, outcome (esito proposto o null)
     */
    public static function decide(array $classification, $identity, array $compare): array
    {
        if ($compare['event'] === self::EV_DUPLICATE) {
            return ['decision' => self::D_IGNORE, 'outcome' => null];
        }
        $outcome = $classification['outcome'];
        $matched = is_array($identity) && in_array($identity['status'], [self::ID_MATCHED, self::ID_MATCHED_BY_PID], true);
        if (!$matched) {
            return ['decision' => self::D_STATS_ONLY, 'outcome' => $outcome];
        }
        if ($compare['event'] === self::EV_OUT_OF_ORDER) {
            return ['decision' => self::D_ORDER_REVIEW, 'outcome' => $outcome];
        }
        if ($compare['reconciliation'] === self::REC_POSITIVE) {
            return ['decision' => self::D_CREDIT_REVIEW, 'outcome' => $outcome];
        }
        if ($compare['reconciliation'] === self::REC_NEGATIVE) {
            return ['decision' => self::D_REVERSAL_REVIEW, 'outcome' => $outcome];
        }
        if (!$classification['final']) {
            return ['decision' => self::D_PENDING, 'outcome' => null];
        }
        $invite = $identity['invite'];
        $current = $invite->outcome !== null ? (int) $invite->outcome : null;
        $credited = (int) ($invite->credit_status ?? 0) === CintRewardService::STATUS_CREDITED;

        if ($outcome === CintOutcomeClassifier::OUTCOME_COMPLETE) {
            if ($current === CintOutcomeClassifier::OUTCOME_COMPLETE && $credited) {
                return ['decision' => self::D_CONFIRMED, 'outcome' => $outcome];
            }
            if ($current !== null && $current !== CintOutcomeClassifier::OUTCOME_COMPLETE) {
                return ['decision' => self::D_CONFLICT, 'outcome' => $outcome];
            }

            // completa nota solo dal webhook (o completa non ancora accreditata): verifica dopo l'attesa del redirect
            return ['decision' => self::D_COMPLETE_REVIEW, 'outcome' => $outcome];
        }
        if ($credited || $current === CintOutcomeClassifier::OUTCOME_COMPLETE) {
            return ['decision' => self::D_REVERSAL_REVIEW, 'outcome' => $outcome];
        }
        if ($current === null) {
            return ['decision' => self::D_RECORD, 'outcome' => $outcome];
        }

        return ['decision' => $current === $outcome ? self::D_CONFIRMED : self::D_CONFLICT, 'outcome' => $outcome];
    }

    /*
    |--------------------------------------------------------------------------
    | Interni
    |--------------------------------------------------------------------------
    */

    /** Dati normalizzati senza il PID (solo l'informazione che c'era). */
    private static function publicData(array $d): array
    {
        $d['panelist_id'] = $d['panelist_id'] !== null ? '***' : null;

        return $d;
    }

    private static function id($v)
    {
        if (is_int($v)) {
            $v = (string) $v;
        }

        return is_string($v) && $v !== '' && strlen($v) <= self::MAX_ID_LENGTH && preg_match('/^[\x21-\x7E]+\z/', $v) ? $v : null;
    }

    private static function int($v, int $min)
    {
        if (is_string($v) && preg_match('/^-?[0-9]{1,18}\z/', $v)) {
            $v = (int) $v;
        }
        if (is_float($v) && floor($v) === $v && abs($v) < 1e15) {
            $v = (int) $v;
        }

        return is_int($v) && $v >= $min ? $v : null;
    }

    /** ISO-8601 -> DATETIME UTC (CintClock::SQL); null se non valido. */
    private static function date($v)
    {
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:?\d{2})?\z/', $v)) {
            return null;
        }
        try {
            $dt = new \DateTime($v, new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            return null;
        }

        return gmdate(CintClock::SQL, $dt->getTimestamp());
    }

    /** Importo come stringa decimale (fino a 9 decimali), senza passare da float se arriva come stringa. */
    private static function decimal($v)
    {
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v) && is_finite($v) && $v >= 0) {
            return rtrim(rtrim(sprintf('%.9F', $v), '0'), '.');
        }
        if (is_string($v) && preg_match('/^(0|[1-9][0-9]{0,6})(\.[0-9]{1,9})?\z/', $v)) {
            return strpos($v, '.') !== false ? rtrim(rtrim($v, '0'), '.') : $v;
        }

        return null;
    }

    private static function money($v)
    {
        if (!is_array($v) || !array_key_exists('value', $v)) {
            return null;
        }
        $value = self::decimal($v['value']);
        $currency = isset($v['currency_code']) && is_string($v['currency_code']) && preg_match('/^[A-Z]{3}\z/', $v['currency_code'])
            ? $v['currency_code'] : null;

        return $value !== null && $currency !== null ? ['value' => $value, 'currency_code' => $currency] : null;
    }
}
