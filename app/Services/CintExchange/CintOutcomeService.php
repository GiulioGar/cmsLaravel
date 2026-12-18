<?php

namespace App\Services\CintExchange;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Registrazione centrale degli esiti Cint Exchange da redirect: unico punto che scrive
 * cint_exchange_invites.outcome / outcome_at e che chiede l'accredito a CintRewardService.
 *
 * Flusso di handleRedirect():
 * 1. CintRedirectVerifier: endpoint ammesso, firma, parametri di identita';
 * 2. invito dal MID (CintInviteIdentity): deve esistere, essere inviato (sent_at), avere la stessa survey del
 *    redirect, e il PID deve essere quello dello user_id dell'invito;
 * 3. CintOutcomeClassifier: solo esiti riconosciuti e coerenti si registrano, mai "sconosciuto";
 * 4. BLOCCO: finche' lo schema di firma dei redirect non e' confermato (CintRedirectVerifier::
 *    SIGNATURE_SCHEME_CONFIRMED = false) il servizio si ferma qui con stato "blocked": nessuna scrittura,
 *    nessun accredito. Non esistono interruttori da configurazione, .env o richiesta: per sbloccare va
 *    cambiata la costante nel codice (dopo la conferma di Cint e un test su un redirect reale);
 * 5. registrazione con un UPDATE condizionale (outcome IS NULL): tra richieste duplicate o concorrenti una sola
 *    scrive; le altre trovano lo stesso esito (duplicate) oppure uno diverso (conflict);
 * 6. per una completa registrata, o gia' registrata con lo stesso esito, CintRewardService::credit()
 *    (idempotente: accredita al massimo una volta e permette di riprendere un accredito interrotto).
 *
 * Esiti contrastanti: mai sovrascritti, mai storni di Bytes; restano a log (warning) e nel risultato. Lo schema
 * non ha una colonna per segnalarli in modo persistente.
 * Log: solo invite_id, survey_id, esiti e motivo; mai URL, PID, user_id o chiavi.
 */
class CintOutcomeService
{
    const STATUS_RECORDED = 'recorded';          // esito scritto da questa richiesta
    const STATUS_DUPLICATE = 'duplicate';        // stesso esito gia' registrato
    const STATUS_CONFLICT = 'conflict';          // esito diverso gia' registrato: non sovrascritto
    const STATUS_BLOCKED = 'blocked';            // valido e riconosciuto, ma registrazione da redirect bloccata
    const STATUS_UNRECOGNIZED = 'unrecognized';  // esito sconosciuto o incoerente (CintOutcomeClassifier)
    const STATUS_REJECTED = 'rejected';          // redirect non verificato o invito non corrispondente
    const STATUS_ERROR = 'error';                // configurazione mancante o invito cambiato durante la scrittura

    /** @var CintRedirectVerifier */
    private $verifier;
    /** @var CintOutcomeClassifier */
    private $classifier;
    /** @var CintInviteIdentity */
    private $identity;
    /** @var CintRewardService */
    private $reward;
    /** @var string|null */
    private $connectionName;

    public function __construct(
        CintRedirectVerifier $verifier = null,
        CintOutcomeClassifier $classifier = null,
        CintInviteIdentity $identity = null,
        CintRewardService $reward = null,
        string $connection = null
    ) {
        $this->verifier = $verifier ?: new CintRedirectVerifier();
        $this->classifier = $classifier ?: new CintOutcomeClassifier();
        $this->identity = $identity ?: new CintInviteIdentity();
        $this->reward = $reward ?: new CintRewardService($connection);
        $this->connectionName = $connection;
    }

    /**
     * @param string $url URL del redirect cosi' come ricevuto
     * @return array ok, status (STATUS_*), reason, invite_id, survey_id, category, outcome, existing_outcome, credit
     * @throws \LogicException se deve scrivere dentro una transazione aperta (l'accredito non sarebbe sicuro)
     */
    public function handleRedirect(string $url): array
    {
        $out = ['ok' => false, 'status' => self::STATUS_REJECTED, 'reason' => null, 'invite_id' => null, 'survey_id' => null,
            'category' => null, 'outcome' => null, 'existing_outcome' => null, 'credit' => null];

        // ---- 1. redirect
        try {
            $verified = $this->verifier->verify($url);
        } catch (\RuntimeException $e) {
            return $this->error($out, 'hash_key_unavailable');
        }
        if (empty($verified['ok'])) {
            return $this->reject($out, 'redirect_' . $verified['reason'], false);   // gia' a log nel verificatore
        }
        $d = $verified['data'];
        $out['invite_id'] = $d['invite_id'];
        $out['survey_id'] = $d['survey_id'];

        // ---- 2. invito
        $invite = $this->db()->table('cint_exchange_invites')->where('id', $d['invite_id'])->first();
        if (!$invite) {
            return $this->reject($out, 'invite_not_found');
        }
        if ($invite->sent_at === null) {
            return $this->reject($out, 'invite_not_sent');
        }
        if ((string) $invite->survey_id !== (string) $d['survey_id']) {
            return $this->reject($out, 'survey_mismatch');
        }
        try {
            $pidOk = CintRedirectVerifier::verifyPidForUser($verified, $this->identity, $invite->user_id);
        } catch (\RuntimeException $e) {
            return $this->error($out, 'pid_key_unavailable');
        }
        if (!$pidOk) {
            return $this->reject($out, 'pid_mismatch');
        }

        // ---- 3. classificazione
        $class = $this->classifier->classifyVerified($verified, $invite->survey_id);
        $out['category'] = $class['category'];
        if ($class['category'] === CintOutcomeClassifier::UNKNOWN || $class['outcome'] === null) {
            $out['status'] = self::STATUS_UNRECOGNIZED;
            $out['reason'] = $class['reason'];
            Log::notice('Cint Exchange: esito da redirect non riconosciuto', $this->context($out));

            return $out;
        }
        $out['outcome'] = (int) $class['outcome'];
        $out['existing_outcome'] = $invite->outcome === null ? null : (int) $invite->outcome;

        // ---- 4. blocco finche' la firma non e' confermata
        if (!$this->redirectRecordingEnabled()) {
            $out['status'] = self::STATUS_BLOCKED;
            $out['reason'] = CintOutcomeClassifier::W_SIGNATURE_UNCONFIRMED;

            return $out;
        }

        // ---- 5. registrazione
        $db = $this->db();
        if ($db->transactionLevel() > 0) {
            throw new \LogicException('CintOutcomeService non va chiamato dentro una transazione: '
                . 'l\'esito deve essere salvato prima dell\'accredito.');
        }
        $written = $db->update(
            'UPDATE cint_exchange_invites SET outcome = ?, outcome_at = ?
              WHERE id = ? AND outcome IS NULL AND sent_at IS NOT NULL AND survey_id = ? AND user_id = ?',
            [$out['outcome'], CintClock::sql(), $d['invite_id'], $invite->survey_id, $invite->user_id]
        );
        if ($written === 1) {
            $out['status'] = self::STATUS_RECORDED;
            $out['existing_outcome'] = null;
        } else {
            $now = $db->table('cint_exchange_invites')->where('id', $d['invite_id'])->first();
            if (!$now || $now->outcome === null || $now->sent_at === null) {
                return $this->error($out, 'invite_changed');
            }
            $out['existing_outcome'] = (int) $now->outcome;
            if ($out['existing_outcome'] !== $out['outcome']) {
                $out['status'] = self::STATUS_CONFLICT;
                $out['reason'] = 'outcome_already_recorded';
                Log::warning('Cint Exchange: esito contrastante non registrato', $this->context($out));

                return $out;
            }
            $out['status'] = self::STATUS_DUPLICATE;
        }
        $out['ok'] = true;

        // ---- 6. accredito, solo per una completa autorizzata
        $authorized = $class['category'] === CintOutcomeClassifier::COMPLETE
            && $out['outcome'] === CintRewardService::OUTCOME_COMPLETE
            && !empty($class['credit_eligible'])
            && $this->redirectRecordingEnabled();
        if ($authorized) {
            $out['credit'] = $this->reward->credit((int) $d['invite_id']);
            $r = $out['credit']['result'];
            if ($r === CintRewardService::RESULT_REFUSED || $r === CintRewardService::RESULT_NEEDS_REVIEW) {
                Log::warning('Cint Exchange: completa registrata senza accredito', $this->context($out)
                    + ['credit_result' => $r, 'credit_reason' => $out['credit']['reason']]);
            }
        }

        return $out;
    }

    /**
     * Registrazione ed accredito da redirect abilitati? Solo con lo schema di firma confermato nel codice.
     * Nessuna lettura di configurazione, ambiente o richiesta.
     */
    protected function redirectRecordingEnabled(): bool
    {
        return CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED === true;
    }

    /*
    |--------------------------------------------------------------------------
    | Interni
    |--------------------------------------------------------------------------
    */

    private function reject(array $out, string $reason, bool $log = true): array
    {
        $out['status'] = self::STATUS_REJECTED;
        $out['reason'] = $reason;
        if ($log) {
            Log::warning('Cint Exchange: redirect rifiutato', $this->context($out));
        }

        return $out;
    }

    private function error(array $out, string $reason): array
    {
        $out['status'] = self::STATUS_ERROR;
        $out['reason'] = $reason;
        Log::error('Cint Exchange: esito da redirect non elaborato', $this->context($out));

        return $out;
    }

    private function context(array $out): array
    {
        return [
            'status'           => $out['status'],
            'reason'           => $out['reason'],
            'invite_id'        => $out['invite_id'],
            'survey_id'        => $out['survey_id'],
            'category'         => $out['category'],
            'outcome'          => $out['outcome'],
            'existing_outcome' => $out['existing_outcome'],
        ];
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connectionName);
    }
}
