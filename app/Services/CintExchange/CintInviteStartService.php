<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\DB;

/**
 * Accesso al sondaggio da start.php (link pubblico individuale dell'invito, CintInviteAccessLink).
 *
 * check(): sola lettura, nessuna chiamata a Cint. Verifica nell'ordine:
 *   1. token valido (firma, invito esistente)                                  -> invalid
 *   2. invito inviato (sent_at e campione in stato "inviato")                  -> invalid
 *   3. nessun esito registrato e nessun accredito iniziato (anche manuale)     -> used
 *   4. entro la validita' dall'invio (cint_exchange.start.invite_valid_hours)  -> expired
 *   5. iscritto idoneo: attivo, confermato, maggiorenne, email utilizzabile    -> unavailable
 *   6. survey disponibile nel Feed (cint_exchange_surveys): live, campionabile
 *      con SurveyMatcher::analyze() e profilo ancora compatibile (qualifies)   -> unavailable
 *   tutto superato                                                             -> ready
 * start(): rifa' check(); poi, solo se l'accesso reale e' abilitato, LEGGE il Supplier Link esistente
 *   (CintEntryLinkService::getLink, mai createLink/ensureLink: nessun link creato in automatico) e compone
 *   l'Entry Link individuale firmato (CintEntryLinkBuilder)                    -> redirect (+ url)
 *   Supplier Link assente                                                      -> unavailable
 *   errore API, chiavi mancanti, eccezioni                                     -> error
 *
 * Blocco: finche' la firma dei redirect Cint non e' confermata (CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED)
 * start() si ferma con "blocked" PRIMA di qualsiasi chiamata a Cint: nessun Entry Link reale esce dal CMS.
 * Il blocco si apre solo sovrascrivendo accessEnabled() in una sottoclasse (test).
 *
 * Nessuna scrittura: lo stato di invio, l'esito e l'accredito dell'invito non cambiano; l'iscritto non viene
 * mai riassegnato ad altre survey. Nel risultato mai user_id, email, PID o token; l'URL solo con "redirect".
 */
class CintInviteStartService
{
    const READY = 'ready';
    const REDIRECT = 'redirect';
    const BLOCKED = 'blocked';
    const INVALID = 'invalid';
    const EXPIRED = 'expired';
    const USED = 'used';
    const UNAVAILABLE = 'unavailable';
    const ERROR = 'error';

    const DEFAULT_VALID_HOURS = 168;
    const MAX_VALID_HOURS = 2160;   // 90 giorni

    /** @var CintInviteAccessLink */
    private $links;
    /** @var SurveyMatcher */
    private $matcher;
    /** @var CintEntryLinkService|null */
    private $entryLinks;
    /** @var CintEntryLinkBuilder|null */
    private $builder;
    /** @var int */
    private $validHours;

    /**
     * Dipendenze null = predefinite; Entry Link service e builder creati solo da start() (leggono le chiavi Cint).
     */
    public function __construct(CintInviteAccessLink $links = null, SurveyMatcher $matcher = null,
        CintEntryLinkService $entryLinks = null, CintEntryLinkBuilder $builder = null, int $validHours = null)
    {
        $this->links = $links ?: new CintInviteAccessLink();
        $this->matcher = $matcher ?: new SurveyMatcher();
        $this->entryLinks = $entryLinks;
        $this->builder = $builder;
        $hours = $validHours !== null ? $validHours : (int) config('cint_exchange.start.invite_valid_hours', self::DEFAULT_VALID_HOURS);
        $this->validHours = $hours >= 1 && $hours <= self::MAX_VALID_HOURS ? $hours : self::DEFAULT_VALID_HOURS;
    }

    /**
     * Verifica in sola lettura (pagina con il pulsante): nessuna chiamata a Cint.
     *
     * @param mixed $token
     * @return array status, reason, invite_id, survey_id
     */
    public function check($token, int $now = null): array
    {
        try {
            return self::visible($this->evaluate($token, $now !== null ? $now : time()));
        } catch (\Throwable $e) {
            return self::result(self::ERROR, 'exception:' . get_class($e));
        }
    }

    /**
     * Accesso dopo il click: Entry Link individuale firmato, se tutto e' in regola e l'accesso e' abilitato.
     *
     * @param mixed $token
     * @return array status, reason, invite_id, survey_id, url (solo con status redirect)
     */
    public function start($token, int $now = null): array
    {
        try {
            $r = $this->evaluate($token, $now !== null ? $now : time());
            if ($r['status'] !== self::READY) {
                return self::visible($r);
            }
            if (!$this->accessEnabled()) {
                return self::visible(['status' => self::BLOCKED, 'reason' => 'signature_unconfirmed'] + $r);
            }

            $link = $this->entryLinks()->getLink($r['survey_id']);
            if ($link['status'] === CintEntryLinkService::STATUS_ABSENT) {
                return self::visible(['status' => self::UNAVAILABLE, 'reason' => 'supplier_link_missing'] + $r);
            }
            if ($link['status'] !== CintEntryLinkService::STATUS_FOUND || !$link['ok']) {
                return self::visible(['status' => self::ERROR, 'reason' => 'supplier_link_' . $link['status']] + $r);
            }

            try {
                $url = $this->builder()->buildFromLinkResult($link, $r['ctx']['user_id'], $r['invite_id'], $r['ctx']['email'],
                    $this->qualifications($r['ctx']['data'], $r['ctx']['values']));
            } catch (\InvalidArgumentException $e) {
                return self::visible(['status' => self::ERROR, 'reason' => 'entry_link_invalid'] + $r);
            }

            return self::visible(['status' => self::REDIRECT, 'reason' => null] + $r) + ['url' => $url];
        } catch (\Throwable $e) {
            return self::result(self::ERROR, 'exception:' . get_class($e));
        }
    }

    public function validHours(): int
    {
        return $this->validHours;
    }

    /**
     * Accesso reale aperto solo con la firma dei redirect confermata. Costante del codice, nessuna
     * configurazione o richiesta puo' aprirlo; nei test lo sovrascrive una sottoclasse.
     */
    protected function accessEnabled(): bool
    {
        return CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED === true;
    }

    /*
    |--------------------------------------------------------------------------
    | Verifiche
    |--------------------------------------------------------------------------
    */

    private function evaluate($token, int $now): array
    {
        $v = $this->links->validate($token);
        if (!$v['ok']) {
            return self::result(self::INVALID, $v['reason']);
        }
        $invite = $v['invite'];
        $id = (string) $invite->id;
        $surveyId = (string) $invite->survey_id;
        $res = function ($status, $reason) use ($id, $surveyId) {
            return self::result($status, $reason, $id, $surveyId);
        };

        // 2. inviato
        $sentAt = $invite->sent_at !== null ? CintClock::timestamp($invite->sent_at) : null;
        $batchStatus = DB::table('cint_sample_batches')->where('id', $invite->batch_id)->value('status');
        if ($sentAt === null || (int) $batchStatus !== CintSampleBatchService::SENT) {
            return $res(self::INVALID, 'not_sent');
        }
        // 3. gia' utilizzato
        if ($invite->outcome !== null) {
            return $res(self::USED, 'outcome_recorded');
        }
        // accreditato a mano senza redirect: l'esito resta NULL, ma l'invito non e' piu' utilizzabile
        if ((int) $invite->credit_status !== CintRewardService::STATUS_NONE || $invite->history_id !== null || $invite->credited_at !== null) {
            return $res(self::USED, 'credit_recorded');
        }
        // 4. scaduto
        if ($now - $sentAt > $this->validHours * 3600) {
            return $res(self::EXPIRED, 'invite_expired');
        }

        // 5. iscritto
        $user = DB::table('t_user_info')->where('user_id', $invite->user_id)
            ->selectRaw("user_id, active, confirm, email, gender, province_id,
                IF(birth_date REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}',
                   TIMESTAMPDIFF(YEAR, STR_TO_DATE(LEFT(birth_date, 10), '%Y-%m-%d'), CURDATE()), NULL) AS age")
            ->first();
        if (!$user || (int) $user->active !== 1 || (int) $user->confirm !== 1) {
            return $res(self::UNAVAILABLE, 'user_not_eligible');
        }
        $values = $this->matcher->profileValues(['age' => $user->age, 'gender' => $user->gender, 'province_id' => $user->province_id]);
        if ($values === null) {
            return $res(self::UNAVAILABLE, 'user_not_eligible');
        }
        try {
            CintEntryLinkBuilder::normalizeEmail((string) $user->email);
        } catch (\InvalidArgumentException $e) {
            return $res(self::UNAVAILABLE, 'user_email_invalid');
        }

        // 6. survey nel Feed
        $row = DB::table(OpportunityStore::TABLE)->where('survey_id', $surveyId)->first(['is_live', 'data']);
        if (!$row) {
            return $res(self::UNAVAILABLE, 'survey_missing');
        }
        $data = json_decode((string) $row->data, true);
        if (!is_array($data)) {
            return $res(self::UNAVAILABLE, 'survey_invalid');
        }
        if (!(bool) $row->is_live) {
            return $res(self::UNAVAILABLE, 'survey_closed');
        }
        $analysis = $this->matcher->analyze($data);
        if (!$analysis['sampleable']) {
            return $res(self::UNAVAILABLE, 'survey_not_sampleable');
        }
        if (!$this->matcher->qualifies($analysis, $values)) {
            return $res(self::UNAVAILABLE, 'profile_mismatch');
        }

        $out = $res(self::READY, null);
        $out['ctx'] = ['user_id' => (string) $user->user_id, 'email' => (string) $user->email, 'values' => $values, 'data' => $data];

        return $out;
    }

    /**
     * Qualificazioni da passare nell'Entry Link: solo le domande mappate che la survey usa (qualificazioni
     * o quote) e per cui l'iscritto ha un valore. Nessun altro dato del profilo esce dal CMS.
     */
    private function qualifications(array $data, array $values): array
    {
        $used = [];
        foreach ((array) ($data['survey_qualifications'] ?? []) as $q) {
            if (is_array($q) && isset($q['question_id'])) {
                $used[(int) $q['question_id']] = true;
            }
        }
        foreach ((array) ($data['survey_quotas'] ?? []) as $quota) {
            foreach ((array) (is_array($quota) ? ($quota['questions'] ?? []) : []) as $q) {
                if (is_array($q) && isset($q['question_id'])) {
                    $used[(int) $q['question_id']] = true;
                }
            }
        }
        $out = [];
        foreach ($values as $qid => $value) {
            if (isset($used[(int) $qid]) && array_key_exists((int) $qid, SurveyMatcher::SUPPORTED) && $value !== null && $value !== '') {
                $out[(int) $qid] = $value;
            }
        }

        return $out;
    }

    private function entryLinks(): CintEntryLinkService
    {
        if ($this->entryLinks === null) {
            $this->entryLinks = new CintEntryLinkService();
        }

        return $this->entryLinks;
    }

    private function builder(): CintEntryLinkBuilder
    {
        if ($this->builder === null) {
            $this->builder = new CintEntryLinkBuilder();
        }

        return $this->builder;
    }

    private static function result(string $status, $reason, $inviteId = null, $surveyId = null): array
    {
        return ['status' => $status, 'reason' => $reason, 'invite_id' => $inviteId, 'survey_id' => $surveyId];
    }

    /** Risultato senza il contesto interno (dati dell'iscritto e del Feed). */
    private static function visible(array $r): array
    {
        return ['status' => $r['status'], 'reason' => $r['reason'], 'invite_id' => $r['invite_id'], 'survey_id' => $r['survey_id']];
    }
}
