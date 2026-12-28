<?php

namespace App\Services\CintExchange;

use App\Services\CintExchange\CintRespondentOutcomeService as Outcomes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * "Autorizza accredito": accredito manuale di una completa comunicata da Cint, solo per i casi da verificare
 * - complete_review: completa senza redirect, oppure con la completa gia' registrata dal redirect ma mai accreditata;
 * - credit_review:   riconciliazione positiva (l'esito originale dell'invito, se c'e', resta com'e').
 *
 * Saldo, storico e credit_status li scrive solo CintRewardService, che acquisisce l'invito una volta sola (0 -> 1):
 * un altro operatore o un redirect contemporaneo non possono accreditare di nuovo. Questo servizio non scrive mai
 * outcome, messaggi o riconciliazione. Il caso si chiude solo dopo un accredito riuscito.
 *
 * Verifiche e accredito stanno sotto il lock del caso (CintRespondentOutcomeStore::withReviewLock), lo stesso di
 * "Chiudi verifica": un caso non puo' essere chiuso come non dovuto mentre lo si accredita.
 * Operatore, data e nota si registrano sul caso prima dell'accredito e ci restano qualunque cosa accada dopo; si tolgono
 * solo quando e' certo che l'autorizzazione non ha accreditato nulla.
 * L'autorizzazione dell'operatore spetta al chiamante (CintReviewPermission).
 *
 * BLOCCO: finche' ENABLED e' false nessun accredito manuale parte, da qualunque chiamante. Come per la firma dei redirect
 * non esistono interruttori da configurazione, .env o richiesta: va cambiata la costante, solo dopo il collaudo e con
 * l'autorizzazione esplicita di Millebytes. Nei test lo apre una sottoclasse.
 */
class CintManualCreditService
{
    const ENABLED = false;

    const TYPES = [Outcomes::D_COMPLETE_REVIEW, Outcomes::D_CREDIT_REVIEW];

    const CREDITED = 'credited';
    const CREDITED_NOT_CLOSED = 'credited_not_closed';   // Bytes accreditati, chiusura del caso fallita
    const REFUSED = 'refused';                           // condizioni non rispettate: nessuna scrittura
    const NOT_CREDITED = 'not_credited';                 // CintRewardService non ha accreditato
    const BUSY = 'busy';
    const FAILED = 'failed';                             // errore imprevisto: stato da rileggere

    const REASONS = [
        'disabled'            => 'L\'accredito manuale non è ancora abilitato.',
        'not_found'           => 'Caso di verifica non trovato.',
        'type_not_allowed'    => 'Questa tipologia di anomalia non consente l\'accredito.',
        'review_not_open'     => 'Il caso non è più da verificare.',
        'invite_uncertain'    => 'L\'invito non è identificato con certezza.',
        'complete_not_valid'  => 'L\'ultimo esito comunicato da Cint non è una completa valida.',
        'order_uncertain'     => 'L\'ultimo messaggio Cint è fuori ordine: l\'esito attuale non è certo.',
        'redirect_present'    => 'Il redirect ha registrato un esito diverso da completa.',
        'credit_processing'   => 'Un accredito per questo invito è già in elaborazione.',
        'already_credited'    => 'I Bytes di questo invito risultano già accreditati.',
        'credit_to_check'     => 'Un accredito precedente è da verificare: nessun nuovo tentativo.',
        'credit_inconsistent' => 'I dati di accredito dell\'invito sono incoerenti.',
        'incentive_missing'   => 'Nel campione non è memorizzato un incentivo valido per questa survey.',
        'user_not_found'      => 'L\'iscritto non esiste più.',
        'user_banned'         => 'L\'iscritto è bannato: accredito non consentito.',
    ];

    /** @var CintRespondentOutcomeStore */
    private $store;
    /** @var CintRewardService */
    private $reward;

    public function __construct(CintRespondentOutcomeStore $store = null, CintRewardService $reward = null)
    {
        $this->store = $store ?: new CintRespondentOutcomeStore();
        $this->reward = $reward ?: new CintRewardService();
    }

    public function enabled(): bool
    {
        return self::ENABLED === true;
    }

    /**
     * Condizioni per l'accredito, in sola lettura.
     *
     * @return array ok, reason (chiave di REASONS o null), invite_id, user_id, survey_id, outcome (attuale dell'invito), bytes,
     *               respondent_id, last_event_id (ultimo messaggio della sessione verificata)
     */
    public function check(int $eventId): array
    {
        $out = ['ok' => false, 'reason' => null, 'invite_id' => null, 'user_id' => null, 'survey_id' => null, 'outcome' => null, 'bytes' => null,
            'respondent_id' => null, 'last_event_id' => null];
        $refuse = function (string $reason) use (&$out) {
            return ['reason' => $reason] + $out;
        };
        if (!$this->enabled()) {
            return $refuse('disabled');
        }
        $e = DB::table('cint_exchange_outcome_events')->where('id', $eventId)
            ->first(['respondent_id', 'identity_status', 'invite_id', 'survey_id', 'category', 'is_final', 'review_type', 'review_status']);
        if (!$e || (int) $e->review_status === Outcomes::REVIEW_NONE) {
            return $refuse('not_found');
        }
        if (!in_array($e->review_type, self::TYPES, true)) {
            return $refuse('type_not_allowed');
        }
        if ((int) $e->review_status !== Outcomes::REVIEW_OPEN) {
            return $refuse('review_not_open');
        }

        // identita' certa sia nel messaggio del caso sia nell'ultimo della sessione, sullo stesso invito inviato
        $s = DB::table('cint_exchange_sessions')->where('respondent_id', $e->respondent_id)->first();
        $invite = $e->invite_id !== null ? DB::table('cint_exchange_invites')->where('id', $e->invite_id)->first() : null;
        if (!$s || !$invite || $invite->sent_at === null || $e->identity_status !== Outcomes::ID_MATCHED || $s->identity_status !== Outcomes::ID_MATCHED
            || (string) $s->invite_id !== (string) $invite->id || (string) $e->survey_id !== (string) $invite->survey_id) {
            return $refuse('invite_uncertain');
        }
        $out['invite_id'] = (int) $invite->id;
        $out['user_id'] = (string) $invite->user_id;
        $out['survey_id'] = (int) $invite->survey_id;
        $out['outcome'] = $invite->outcome !== null ? (int) $invite->outcome : null;
        $out['respondent_id'] = (string) $s->respondent_id;
        $out['last_event_id'] = (int) $s->last_event_id;

        // completa ancora valida: lo e' il messaggio del caso e anche l'ultimo ricevuto
        foreach ([$e, $s] as $m) {
            if ($m->category !== CintOutcomeClassifier::COMPLETE || !(int) $m->is_final) {
                return $refuse('complete_not_valid');
            }
        }
        if ($s->max_last_date !== null && ($s->last_date === null || strcmp($s->last_date, $s->max_last_date) < 0)) {
            return $refuse('order_uncertain');
        }

        // accredito mai iniziato
        $states = [CintRewardService::STATUS_PROCESSING => 'credit_processing', CintRewardService::STATUS_CREDITED => 'already_credited',
            CintRewardService::STATUS_REVIEW => 'credit_to_check'];
        $status = (int) $invite->credit_status;
        if ($status !== CintRewardService::STATUS_NONE) {
            return $refuse($states[$status] ?? 'credit_inconsistent');
        }
        if ($invite->history_id !== null || $invite->credited_at !== null) {
            return $refuse('credit_inconsistent');
        }
        if ($e->review_type === Outcomes::D_COMPLETE_REVIEW && $invite->outcome !== null && $out['outcome'] !== CintRewardService::OUTCOME_COMPLETE) {
            return $refuse('redirect_present');
        }

        $bytes = DB::table('cint_sample_batch_surveys')->where('batch_id', $invite->batch_id)->where('survey_id', $invite->survey_id)->value('incentive_bytes');
        if ($bytes === null || (int) $bytes <= 0) {
            return $refuse('incentive_missing');
        }
        $out['bytes'] = (int) $bytes;
        $user = DB::table('t_user_info')->where('user_id', $invite->user_id)->first(['active']);
        if (!$user || (int) $user->active === CintRewardService::USER_BANNED) {
            return $refuse($user ? 'user_banned' : 'user_not_found');
        }
        $out['ok'] = true;

        return $out;
    }

    /**
     * Accredita e poi chiude il caso (review_resolution = credit_authorized) con operatore, data e nota.
     * Nessun nuovo tentativo automatico: con credit_status diverso da 0 si rifiuta sempre.
     *
     * @return array status (costanti), message, bytes, user_id
     * @throws \InvalidArgumentException nota od operatore non validi
     * @throws \LogicException dentro una transazione aperta
     */
    public function authorize(int $eventId, int $operatorId, string $note, int $now = null): array
    {
        if ($operatorId < 1 || !CintRespondentOutcomeStore::validNote($note, CintRespondentOutcomeStore::NOTE_MAX_AUTHORIZATION)) {
            throw new \InvalidArgumentException('Autorizzazione dell\'accredito: dati non validi.');
        }
        $result = $this->store->withReviewLock($eventId, function () use ($eventId, $operatorId, $note, $now) {
            return $this->creditAndClose($eventId, $operatorId, $note, $now);
        });

        return $result !== null ? $result : self::result(self::BUSY, 'Un altro operatore sta lavorando su questo caso: riprova tra qualche secondo.');
    }

    private function creditAndClose(int $eventId, int $operatorId, string $note, int $now = null): array
    {
        $c = $this->check($eventId);
        if (!$c['ok']) {
            return self::result(self::REFUSED, self::REASONS[$c['reason']], $c);
        }
        $context = ['event_id' => $eventId, 'invite_id' => $c['invite_id'], 'operator_id' => $operatorId, 'bytes' => $c['bytes']];
        // chi autorizza si salva prima dell'accredito: senza questa traccia non si accredita
        try {
            $recorded = $this->store->recordAuthorization($eventId, $operatorId, $note, $now);
        } catch (\Throwable $e) {
            self::log('error', 'Cint Exchange: autorizzazione dell\'accredito non registrata', $context + ['error' => get_class($e)]);

            return self::result(self::NOT_CREDITED, 'Autorizzazione non registrata: nessun accredito eseguito. Riprova tra poco.', $c);
        }
        if (!$recorded) {
            return self::result(self::REFUSED, self::REASONS['review_not_open'], ['reason' => 'review_not_open'] + $c);
        }
        self::log('info', 'Cint Exchange: accredito manuale autorizzato', $context);

        try {
            $credit = $this->reward->creditAuthorized($c['invite_id'], $c['outcome'], $c['respondent_id'], $c['last_event_id']);
        } catch (\Throwable $e) {
            self::log('error', 'Cint Exchange: accredito manuale interrotto da un errore', $context + ['error' => get_class($e)]);

            return self::result(self::FAILED, 'Esito dell\'accredito non confermato: ricarica il caso e controlla lo stato dei Bytes.', $c);
        }
        // already_credited (es. un redirect arrivato nel frattempo) non e' un accredito di questa autorizzazione
        if ($credit['result'] !== CintRewardService::RESULT_CREDITED) {
            self::log('warning', 'Cint Exchange: accredito manuale non eseguito', $context + ['result' => $credit['result'], 'reason' => $credit['reason']]);
            if ($credit['result'] !== CintRewardService::RESULT_NEEDS_REVIEW) {
                // nessun Byte da questa autorizzazione; da verificare (3), invece, il saldo potrebbe essere cambiato: la traccia resta
                try {
                    $this->store->discardAuthorization($eventId);
                } catch (\Throwable $e) {
                    self::log('warning', 'Cint Exchange: autorizzazione senza accredito non rimossa dal caso', $context + ['error' => get_class($e)]);
                }
            }
            $messages = [
                CintRewardService::RESULT_ALREADY_CREDITED => self::REASONS['already_credited'],
                CintRewardService::RESULT_IN_PROGRESS      => self::REASONS['credit_processing'],
                CintRewardService::RESULT_NEEDS_REVIEW     => 'Accredito non completato: l\'invito è ora da verificare e non verrà ritentato. Il caso resta aperto.',
            ];

            return self::result(self::NOT_CREDITED, $messages[$credit['result']] ?? 'Nel frattempo sono cambiati l\'invito o l\'esito comunicato da Cint: nessun accredito eseguito. Ricontrolla il caso.', $c);
        }

        $closed = $this->store->closeCredited($eventId, $operatorId, $note, $now);
        self::log($closed === 'closed' ? 'info' : 'error', 'Cint Exchange: accredito manuale eseguito', $context + ['history_id' => $credit['history_id'], 'review' => $closed]);
        $done = number_format($credit['bytes'], 0, ',', '.') . ' Bytes accreditati a ' . $credit['user_id'];

        return $closed === 'closed'
            ? self::result(self::CREDITED, $done . '. Verifica #' . $eventId . ' chiusa.', $c)
            : self::result(self::CREDITED_NOT_CLOSED, $done . ', ma il caso è rimasto aperto: chiudilo con «Accredito già effettuato». La tua autorizzazione è registrata.', $c);
    }

    private static function result(string $status, string $message, array $check = []): array
    {
        return ['status' => $status, 'message' => $message, 'reason' => $check['reason'] ?? null,
            'bytes' => $check['bytes'] ?? null, 'user_id' => $check['user_id'] ?? null];
    }

    /** Mai user_id o nota; un errore di log non cambia l'esito. */
    private static function log(string $level, string $message, array $context): void
    {
        try {
            Log::channel('cint_exchange')->{$level}($message, $context);
        } catch (\Throwable $e) {
            // ignorato di proposito
        }
    }
}
