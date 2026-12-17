<?php

namespace App\Services\CintExchange;

/**
 * Entry Link individuale di un invito Cint Exchange (https://help.cint.com/v1/docs/generating-api-entry-links).
 *
 * Dal LiveLink della survey (https://www.samplicio.us/s/default.aspx?SID=...&PID=) compone:
 *   ...?SID=<sid>&PID=<pid>&MID=<mid>&cint_email=<sha256>[&<question_id>=<precode>...]&hash=<firma>
 * - PID e MID da CintInviteIdentity (MB1_..., CX1_<id invito>);
 * - cint_email: email pulita (trim, minuscolo; per gmail.com/googlemail.com niente punti e niente +suffisso
 *   nella parte locale), UTF-8, SHA-256 in esadecimale minuscolo. L'email in chiaro non entra mai nel link;
 * - qualificazioni facoltative: solo quelle gia' mappate (SurveyMatcher::SUPPORTED: eta', sesso, macroarea,
 *   regione, provincia), con i valori di SurveyMatcher::profileValues(); i valori mancanti si omettono,
 *   mai sostituiti con valori inventati. Una risposta multipla = un parametro per opzione;
 * - firma finale con CintEntryLinkSigner (hash ultimo parametro).
 * Il link firmato non supera 1999 caratteri (limite Cint: oltre, la sessione viene terminata).
 *
 * Nessuna chiamata API: il LiveLink arriva da CintEntryLinkService (getLink/ensureLink) o e' passato dal chiamante.
 * I messaggi delle eccezioni non contengono email, user_id o URL.
 */
class CintEntryLinkBuilder
{
    const MAX_LENGTH = 1999;
    const EMAIL_PARAM = 'cint_email';
    const GMAIL_DOMAINS = ['gmail.com', 'googlemail.com'];
    const MAX_VALUES_PER_QUESTION = 50;

    /** Parametri che il builder aggiunge: non devono gia' trovarsi nel LiveLink. */
    const RESERVED = ['pid', 'mid', 'cint_email', 'hash', 'maid'];

    /** @var CintInviteIdentity */
    private $identity;

    /** @var CintEntryLinkSigner|null */
    private $signer;

    /**
     * @param CintEntryLinkSigner|null $signer null = Hash Key dalla configurazione, creato al primo build()
     */
    public function __construct(CintInviteIdentity $identity = null, CintEntryLinkSigner $signer = null)
    {
        $this->identity = $identity ?: new CintInviteIdentity();
        $this->signer = $signer;
    }

    /**
     * @param string     $liveLink       LiveLink della survey restituito da Cint
     * @param string     $userId         t_user_info.user_id
     * @param int|string $inviteId       cint_exchange_invites.id
     * @param string     $email          email dell'iscritto (solo per l'hash)
     * @param array      $qualifications question_id => precode | precode[] | null (gia' mappati)
     * @return string link firmato
     * @throws \InvalidArgumentException parametri non validi o link oltre 1999 caratteri
     * @throws \RuntimeException chiavi PID o Hash mancanti
     */
    public function build(string $liveLink, $userId, $inviteId, string $email, array $qualifications = []): string
    {
        $base = $this->baseFromLiveLink($liveLink);
        $params = [
            'PID=' . $this->identity->pid($userId),
            'MID=' . CintInviteIdentity::mid($inviteId),
            self::EMAIL_PARAM . '=' . self::hashEmail($email),
        ];
        foreach (self::qualificationParams($qualifications) as $p) {
            $params[] = $p;
        }

        $url = $base . '&' . implode('&', $params);
        // margine sulla firma: "&hash=" + 27 caratteri
        if (strlen($url) + 6 + CintEntryLinkSigner::HASH_LENGTH > self::MAX_LENGTH) {
            throw new \InvalidArgumentException('Entry Link troppo lungo: oltre ' . self::MAX_LENGTH . ' caratteri.');
        }

        $signed = $this->signer()->sign($url);
        if (strlen($signed) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException('Entry Link troppo lungo: oltre ' . self::MAX_LENGTH . ' caratteri.');
        }

        return $signed;
    }

    /**
     * Come build(), con il risultato di CintEntryLinkService::getLink()/ensureLink() (link.live_link).
     *
     * @throws \InvalidArgumentException risultato senza un link valido
     */
    public function buildFromLinkResult(array $linkResult, $userId, $inviteId, string $email, array $qualifications = []): string
    {
        $live = isset($linkResult['ok'], $linkResult['link']['live_link']) && $linkResult['ok'] === true
            ? $linkResult['link']['live_link'] : null;
        if (!is_string($live)) {
            throw new \InvalidArgumentException('Risultato senza LiveLink valido.');
        }

        return $this->build($live, $userId, $inviteId, $email, $qualifications);
    }

    /*
    |--------------------------------------------------------------------------
    | cint_email
    |--------------------------------------------------------------------------
    */

    /**
     * Pulizia Cint: trim, minuscolo; per gmail.com e googlemail.com tolti i punti e il +suffisso della parte locale.
     *
     * @throws \InvalidArgumentException email non utilizzabile
     */
    public static function normalizeEmail(string $email): string
    {
        // solo spazi bianchi: il trim() predefinito toglierebbe anche NUL, che va invece rifiutato
        $email = trim($email, " \t\n\r\x0B");
        if ($email === '' || !preg_match('//u', $email)) {
            throw new \InvalidArgumentException('Email non valida per cint_email.');
        }
        $email = mb_strtolower($email, 'UTF-8');

        // una sola @, parti non vuote, niente spazi o caratteri di controllo, dominio con almeno un punto
        if (preg_match('/[\s\p{C}]/u', $email) || substr_count($email, '@') !== 1) {
            throw new \InvalidArgumentException('Email non valida per cint_email.');
        }
        list($local, $domain) = explode('@', $email);
        if ($local === '' || $domain === '' || strpos($domain, '.') === false
            || substr($domain, 0, 1) === '.' || substr($domain, -1) === '.' || strpos($domain, '..') !== false) {
            throw new \InvalidArgumentException('Email non valida per cint_email.');
        }

        if (in_array($domain, self::GMAIL_DOMAINS, true)) {
            $plus = strpos($local, '+');
            if ($plus !== false) {
                $local = substr($local, 0, $plus);
            }
            $local = str_replace('.', '', $local);
            if ($local === '') {
                throw new \InvalidArgumentException('Email non valida per cint_email.');
            }
        }

        return $local . '@' . $domain;
    }

    /** SHA-256 dell'email pulita, UTF-8, esadecimale minuscolo (64 caratteri). */
    public static function hashEmail(string $email): string
    {
        return hash('sha256', self::normalizeEmail($email));
    }

    /*
    |--------------------------------------------------------------------------
    | Qualificazioni
    |--------------------------------------------------------------------------
    */

    /**
     * Parametri "question_id=precode" ordinati per question_id; null e '' omessi; duplicati rimossi.
     *
     * @throws \InvalidArgumentException question_id non mappato o precode non valido
     */
    public static function qualificationParams(array $qualifications): array
    {
        $byQuestion = [];
        foreach ($qualifications as $qid => $values) {
            $qid = is_int($qid) ? $qid : (is_string($qid) && preg_match('/^[1-9][0-9]{0,9}\z/', $qid) ? (int) $qid : null);
            if ($qid === null || !array_key_exists($qid, SurveyMatcher::SUPPORTED)) {
                throw new \InvalidArgumentException('Qualificazione non mappata: sono ammesse solo ' . implode(', ', array_keys(SurveyMatcher::SUPPORTED)) . '.');
            }
            $list = is_array($values) ? array_values($values) : [$values];
            if (count($list) > self::MAX_VALUES_PER_QUESTION) {
                throw new \InvalidArgumentException("Troppi valori per la qualificazione $qid.");
            }
            foreach ($list as $v) {
                if ($v === null || $v === '') {
                    continue;   // dato assente: si omette, non si inventa
                }
                if (is_int($v) && $v >= 0) {
                    $v = (string) $v;
                }
                if (!is_string($v) || !preg_match('/^[0-9]{1,10}\z/', $v)) {
                    throw new \InvalidArgumentException("Precode non valido per la qualificazione $qid.");
                }
                $byQuestion[$qid][$v] = true;
            }
        }
        ksort($byQuestion, SORT_NUMERIC);

        $params = [];
        foreach ($byQuestion as $qid => $values) {
            foreach (array_keys($values) as $v) {
                $params[] = $qid . '=' . $v;
            }
        }

        return $params;
    }

    /*
    |--------------------------------------------------------------------------
    | Interni
    |--------------------------------------------------------------------------
    */

    /**
     * LiveLink validato senza il PID vuoto: host Cint, un SID GUID, nessun parametro che aggiungiamo noi.
     *
     * @throws \InvalidArgumentException
     */
    private function baseFromLiveLink(string $liveLink): string
    {
        if (CintEntryLinkService::parseEntryLink($liveLink) === null) {
            throw new \InvalidArgumentException('LiveLink non valido: serve il link Cint con un SID.');
        }

        list($path, $query) = explode('?', $liveLink, 2);
        $keep = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            $kv = explode('=', $pair, 2);
            $name = strtolower(rawurldecode($kv[0]));
            $value = isset($kv[1]) ? $kv[1] : '';
            if ($name === 'pid' && $value === '') {
                continue;   // segnaposto vuoto del LiveLink: lo sostituisce il nostro PID
            }
            if (in_array($name, self::RESERVED, true) || preg_match('/^[0-9]+\z/', $name)) {
                throw new \InvalidArgumentException('LiveLink non valido: contiene gia\' PID, MID, cint_email, MAID, hash o qualificazioni.');
            }
            $keep[] = $pair;
        }

        return $path . '?' . implode('&', $keep);
    }

    private function signer(): CintEntryLinkSigner
    {
        if ($this->signer === null) {
            $this->signer = new CintEntryLinkSigner();
        }

        return $this->signer;
    }
}
