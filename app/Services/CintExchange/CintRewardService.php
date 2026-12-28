<?php

namespace App\Services\CintExchange;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Accredito dei Bytes per le interviste complete Cint Exchange: unico punto di scrittura.
 *
 * Regole:
 * - credit(): si accredita solo un invito inviato (sent_at valorizzato) con esito completa gia' registrato
 *   (outcome = 2): la verifica della completa (redirect firmato o Respondent Outcomes) spetta a chi
 *   registra l'esito, non a questo servizio;
 * - creditAuthorized(): autorizzazione manuale di una completa Cint (CintManualCreditService), con l'esito
 *   dell'invito letto durante le verifiche: resta invariato e deve essere ancora quello al momento dell'acquisizione;
 * - i Bytes sono quelli concordati in cint_sample_batch_surveys.incentive_bytes per (batch, survey);
 * - utente bannato (t_user_info.active = 8) o incentivo non configurato per (batch, survey): nessun Byte,
 *   l'invito passa direttamente a 3 (da verificare);
 * - non si usano t_respint ne' le tabelle della vecchia integrazione Cint.
 *
 * t_user_info e t_user_history sono MyISAM: nessuna transazione le annulla. Per questo:
 * 1. l'invito si acquisisce PRIMA con un UPDATE condizionale su cint_exchange_invites (InnoDB, in
 *    autocommit): credit_status 0 -> 1. Solo un processo puo' riuscirci; l'acquisizione e' gia'
 *    salvata quando iniziano le scritture MyISAM. Dentro una transazione aperta il servizio si rifiuta
 *    di partire, perche' l'acquisizione non sarebbe persistente;
 * 2. t_user_info.points si incrementa con un solo UPDATE atomico che legge il saldo precedente nella
 *    stessa istruzione (variabile di sessione MySQL): saldo prima e dopo sono esatti anche con altri
 *    scrittori concorrenti;
 * 3. riga in t_user_history (interview_complete_cint, prev_level/new_level, codice2 = chiave invito);
 * 4. credit_status 1 -> 2 con credited_at e history_id.
 * Qualsiasi errore dopo il punto 1 porta l'invito a 3 (da verificare) e scrive un log di errore con i
 * dati necessari a ricostruire a mano: un invito a 3 non viene mai riaccreditato in automatico.
 * Un processo interrotto lascia l'invito a 1: markStaleAsReview() lo porta a 3 dopo un tempo minimo.
 */
class CintRewardService
{
    const STATUS_NONE = 0;
    const STATUS_PROCESSING = 1;
    const STATUS_CREDITED = 2;
    const STATUS_REVIEW = 3;

    /** cint_exchange_invites.outcome della completa (come InviteHistoryLoader) */
    const OUTCOME_COMPLETE = 2;

    /** t_user_info.active degli utenti bannati: completa registrata, accredito a verifica manuale */
    const USER_BANNED = 8;

    const EVENT_TYPE = 'interview_complete_cint';
    const EVENT_INFO = 'Interview Complete Cint Exchange';
    const HISTORY_KEY_PREFIX = 'CINTX_INVITE_';
    const HISTORY_SURVEY_PREFIX = 'CINTX_SURVEY_';

    /** Minuti dopo i quali un invito ancora "in elaborazione" si considera interrotto. */
    const STALE_MINUTES = 15;

    // esiti di credit()
    const RESULT_CREDITED = 'credited';
    const RESULT_ALREADY_CREDITED = 'already_credited';
    const RESULT_IN_PROGRESS = 'in_progress';
    const RESULT_NEEDS_REVIEW = 'needs_review';
    const RESULT_REFUSED = 'refused';

    /** @var string|null */
    private $connectionName;

    public function __construct(string $connection = null)
    {
        $this->connectionName = $connection;
    }

    /** Chiave univoca dell'invito in t_user_history.codice2. */
    public static function historyKey(int $inviteId): string
    {
        return self::HISTORY_KEY_PREFIX . $inviteId;
    }

    /**
     * Accredita la completa di un invito. Chiamate ripetute o concorrenti accreditano al massimo una volta.
     *
     * @return array ok, result (RESULT_*), reason (codice del rifiuto o dell'anomalia), invite_id, user_id,
     *               survey_id, bytes, prev_level, new_level, history_id
     * @throws \LogicException se chiamato dentro una transazione aperta
     */
    public function credit(int $inviteId): array
    {
        return $this->process($inviteId, self::OUTCOME_COMPLETE, 'not_a_complete');
    }

    /**
     * Accredito autorizzato a mano: stesse protezioni e scritture di credit(), ma l'invito puo' non avere esito o averne
     * uno diverso da completa. Solo per CintManualCreditService, che verifica il caso prima di chiamarlo.
     *
     * L'acquisizione riesce solo se la sessione Cint e' ancora una completa e il suo ultimo messaggio e' quello verificato:
     * una rettifica gia' registrata (o in corso di registrazione: la lettura attende il lock della sessione) la impedisce.
     *
     * @param int|null $outcome      esito attuale dell'invito secondo le verifiche; se nel frattempo e' cambiato si rifiuta
     * @param string   $respondentId sessione Cint verificata
     * @param int      $lastEventId  ultimo messaggio della sessione al momento delle verifiche
     * @return array come credit()
     * @throws \LogicException se chiamato dentro una transazione aperta
     */
    public function creditAuthorized(int $inviteId, ?int $outcome, string $respondentId, int $lastEventId): array
    {
        return $this->process($inviteId, $outcome, 'invite_changed',
            ' AND EXISTS (SELECT 1 FROM cint_exchange_sessions s WHERE s.respondent_id = ? AND s.last_event_id = ?
                AND s.invite_id = cint_exchange_invites.id AND s.category = ? AND s.is_final = 1)',
            [$respondentId, $lastEventId, CintOutcomeClassifier::COMPLETE]);
    }

    /**
     * @param int|null $outcome        esito che l'invito deve avere, verificato di nuovo nell'acquisizione
     * @param string   $claimCondition condizione SQL in piu' per l'acquisizione, nella stessa istruzione
     */
    private function process(int $inviteId, ?int $outcome, string $mismatch, string $claimCondition = '', array $claimBindings = []): array
    {
        $db = $this->db();
        if ($db->transactionLevel() > 0) {
            throw new \LogicException('CintRewardService::credit non va chiamato dentro una transazione: '
                . 'l\'acquisizione dell\'invito deve essere salvata prima delle scritture MyISAM.');
        }

        $out = ['ok' => false, 'result' => self::RESULT_REFUSED, 'reason' => null, 'invite_id' => $inviteId, 'user_id' => null,
            'survey_id' => null, 'bytes' => null, 'prev_level' => null, 'new_level' => null, 'history_id' => null];

        // ---- verifiche, nessuna scrittura
        $invite = $db->table('cint_exchange_invites')->where('id', $inviteId)->first();
        if (!$invite) {
            return $this->refuse($out, 'invite_not_found');
        }
        $out['user_id'] = (string) $invite->user_id;
        $out['survey_id'] = (int) $invite->survey_id;

        $state = $this->stateResult($invite, $out);
        if ($state !== null) {
            return $state;
        }
        if ($invite->sent_at === null) {
            return $this->refuse($out, 'invite_not_sent');
        }
        if (($invite->outcome !== null ? (int) $invite->outcome : null) !== $outcome) {
            return $this->refuse($out, $mismatch);
        }

        $bytes = $db->table('cint_sample_batch_surveys')
            ->where('batch_id', $invite->batch_id)->where('survey_id', $invite->survey_id)
            ->value('incentive_bytes');
        if ($bytes === null) {
            // completa valida senza incentivo configurato per (batch, survey): nessun Byte, verifica manuale
            return $this->markForReview($out, $outcome, 'incentive_not_found', 'Cint Exchange: completa senza incentivo configurato destinata a verifica manuale');
        }
        $bytes = (int) $bytes;
        $out['bytes'] = $bytes;
        if ($bytes <= 0) {
            return $this->refuse($out, 'incentive_zero');
        }
        $user = $db->table('t_user_info')->where('user_id', $invite->user_id)->first(['active']);
        if (!$user) {
            return $this->refuse($out, 'user_not_found');
        }
        if ((int) $user->active === self::USER_BANNED) {
            // completa valida, ma utente bannato: nessun Byte, verifica manuale
            return $this->markForReview($out, $outcome, 'user_banned', 'Cint Exchange: completa di utente bannato destinata a verifica manuale');
        }

        // ---- 1. acquisizione esclusiva e persistente (InnoDB, autocommit)
        $claimed = $db->update(
            'UPDATE cint_exchange_invites SET credit_status = ?, credit_started_at = ?
              WHERE id = ? AND credit_status = ? AND history_id IS NULL AND credited_at IS NULL
                AND sent_at IS NOT NULL AND outcome <=> ?' . $claimCondition,
            array_merge([self::STATUS_PROCESSING, CintClock::sql(), $inviteId, self::STATUS_NONE, $outcome], $claimBindings)
        );
        if ($claimed !== 1) {
            // un altro processo ha vinto, oppure l'invito e' cambiato dopo le verifiche
            $now = $db->table('cint_exchange_invites')->where('id', $inviteId)->first();
            $state = $now ? $this->stateResult($now, $out) : null;

            return $state !== null ? $state : $this->refuse($out, 'invite_changed');
        }

        // ---- 2. incremento atomico del saldo (MyISAM): saldo precedente letto nella stessa istruzione
        try {
            $db->statement('SET @cx_prev_points := NULL');
            $affected = $db->update(
                'UPDATE t_user_info SET points = (@cx_prev_points := COALESCE(points, 0)) + ? WHERE user_id = ?',
                [$bytes, $invite->user_id]
            );
            $prev = $db->selectOne('SELECT @cx_prev_points AS prev')->prev;
        } catch (\Throwable $e) {
            // esito ignoto: l'UPDATE puo' essere stato eseguito o no
            return $this->review($out, 'points_update_uncertain', $e);
        }
        if ($affected !== 1 || $prev === null) {
            // nessun saldo modificato (utente sparito dopo le verifiche): certo, ma comunque anomalo
            return $this->review($out, 'points_not_updated');
        }
        $out['prev_level'] = (int) $prev;
        $out['new_level'] = (int) $prev + $bytes;

        // ---- 3. storico (MyISAM)
        try {
            $historyId = (int) $db->table('t_user_history')->insertGetId([
                'user_id'    => $invite->user_id,
                'event_date' => CintClock::sql(),
                'event_type' => self::EVENT_TYPE,
                'event_info' => self::EVENT_INFO,
                'prev_level' => $out['prev_level'],
                'new_level'  => $out['new_level'],
                'pagato'     => 0,
                'codice'     => self::HISTORY_SURVEY_PREFIX . $invite->survey_id,
                'codice2'    => self::historyKey($inviteId),
            ]);
        } catch (\Throwable $e) {
            // saldo gia' incrementato, storico forse no
            return $this->review($out, 'history_insert_failed', $e);
        }
        if ($historyId <= 0) {
            return $this->review($out, 'history_insert_failed');
        }
        $out['history_id'] = $historyId;

        // ---- 4. chiusura (InnoDB)
        try {
            $done = $db->update(
                'UPDATE cint_exchange_invites SET credit_status = ?, credited_at = ?, history_id = ? WHERE id = ? AND credit_status = ?',
                [self::STATUS_CREDITED, CintClock::sql(), $historyId, $inviteId, self::STATUS_PROCESSING]
            );
        } catch (\Throwable $e) {
            return $this->review($out, 'finalize_failed', $e);
        }
        if ($done !== 1) {
            // es. portato a "da verificare" da markStaleAsReview mentre si lavorava
            return $this->review($out, 'finalize_state_changed');
        }

        $out['ok'] = true;
        $out['result'] = self::RESULT_CREDITED;

        return $out;
    }

    /**
     * Porta a "da verificare" gli inviti rimasti in elaborazione da almeno $minutes minuti
     * (processo interrotto tra acquisizione e chiusura). Restituisce quanti.
     */
    public function markStaleAsReview(int $minutes = self::STALE_MINUTES): int
    {
        $limit = CintClock::sql(time() - max(1, $minutes) * 60);
        $db = $this->db();
        $ids = $db->table('cint_exchange_invites')
            ->where('credit_status', self::STATUS_PROCESSING)->where('credit_started_at', '<=', $limit)
            ->pluck('id')->all();
        if (!$ids) {
            return 0;
        }

        $count = $db->update(
            'UPDATE cint_exchange_invites SET credit_status = ? WHERE credit_status = ? AND credit_started_at <= ? AND id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')',
            array_merge([self::STATUS_REVIEW, self::STATUS_PROCESSING, $limit], $ids)
        );
        if ($count > 0) {
            Log::error('Cint Exchange: accrediti interrotti portati a "da verificare"', ['invite_ids' => $ids, 'minutes' => $minutes]);
        }

        return $count;
    }

    /** Inviti da verificare a mano, piu' vecchi prima. */
    public function pendingReview(int $limit = 200): array
    {
        return $this->db()->table('cint_exchange_invites')
            ->where('credit_status', self::STATUS_REVIEW)
            ->orderBy('credit_started_at')->orderBy('id')->limit($limit)
            ->get(['id', 'batch_id', 'survey_id', 'user_id', 'outcome', 'outcome_at', 'credit_started_at', 'history_id'])
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Interni
    |--------------------------------------------------------------------------
    */

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connectionName);
    }

    /**
     * Completa valida che non va accreditata in automatico: credit_status 0 -> 3 con un UPDATE condizionale,
     * senza toccare saldo e storico. Se l'invito non e' piu' a 0 restituisce il suo stato attuale.
     */
    private function markForReview(array $out, ?int $outcome, string $reason, string $message): array
    {
        $db = $this->db();
        $inviteId = $out['invite_id'];
        $marked = $db->update(
            'UPDATE cint_exchange_invites SET credit_status = ?, credit_started_at = ?
              WHERE id = ? AND credit_status = ? AND history_id IS NULL AND credited_at IS NULL
                AND sent_at IS NOT NULL AND outcome <=> ?',
            [self::STATUS_REVIEW, CintClock::sql(), $inviteId, self::STATUS_NONE, $outcome]
        );
        if ($marked !== 1) {
            $now = $db->table('cint_exchange_invites')->where('id', $inviteId)->first();
            $state = $now ? $this->stateResult($now, $out) : null;

            return $state !== null ? $state : $this->refuse($out, 'invite_changed');
        }
        $out['result'] = self::RESULT_NEEDS_REVIEW;
        $out['reason'] = $reason;
        Log::warning($message, ['invite_id' => $inviteId, 'survey_id' => $out['survey_id'], 'bytes' => $out['bytes']]);

        return $out;
    }

    /** Esito per un invito gia' accreditato, in elaborazione o da verificare; null se e' ancora da accreditare. */
    private function stateResult($invite, array $out)
    {
        $status = (int) $invite->credit_status;
        if ($status === self::STATUS_NONE && $invite->history_id === null && $invite->credited_at === null) {
            return null;
        }
        $out['history_id'] = $invite->history_id !== null ? (int) $invite->history_id : null;
        if ($status === self::STATUS_CREDITED) {
            $out['ok'] = true;
            $out['result'] = self::RESULT_ALREADY_CREDITED;

            return $out;
        }
        if ($status === self::STATUS_PROCESSING) {
            $out['result'] = self::RESULT_IN_PROGRESS;

            return $out;
        }
        // 3, valori sconosciuti o stato 0 incoerente (history_id / credited_at gia' valorizzati)
        $out['result'] = self::RESULT_NEEDS_REVIEW;
        $out['reason'] = $status === self::STATUS_REVIEW ? 'marked_for_review' : 'inconsistent_state';

        return $out;
    }

    private function refuse(array $out, string $reason): array
    {
        $out['ok'] = false;
        $out['result'] = self::RESULT_REFUSED;
        $out['reason'] = $reason;

        return $out;
    }

    /**
     * Invito a "da verificare" + log di errore con tutto il necessario per ricostruire a mano.
     * Se anche questo UPDATE fallisce l'invito resta "in elaborazione": markStaleAsReview lo recupera.
     */
    private function review(array $out, string $reason, \Throwable $e = null): array
    {
        $out['ok'] = false;
        $out['result'] = self::RESULT_NEEDS_REVIEW;
        $out['reason'] = $reason;

        $marked = false;
        try {
            $sets = 'credit_status = ?';
            $bind = [self::STATUS_REVIEW];
            if ($out['history_id'] !== null) {
                $sets .= ', history_id = COALESCE(history_id, ?)';
                $bind[] = $out['history_id'];
            }
            $marked = $this->db()->update(
                'UPDATE cint_exchange_invites SET ' . $sets . ' WHERE id = ? AND credit_status IN (?, ?)',
                array_merge($bind, [$out['invite_id'], self::STATUS_PROCESSING, self::STATUS_REVIEW])
            ) === 1;
        } catch (\Throwable $ignored) {
            $marked = false;
        }

        Log::error('Cint Exchange: accredito Bytes da verificare', [
            'reason'      => $reason,
            'invite_id'   => $out['invite_id'],
            'user_id'     => $out['user_id'],
            'survey_id'   => $out['survey_id'],
            'bytes'       => $out['bytes'],
            'prev_level'  => $out['prev_level'],
            'new_level'   => $out['new_level'],
            'history_id'  => $out['history_id'],
            'history_key' => self::historyKey($out['invite_id']),
            'marked'      => $marked,
            'exception'   => $e ? get_class($e) : null,
            'error'       => $e ? substr($e->getMessage(), 0, 500) : null,
        ]);

        return $out;
    }
}
