<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\Log;

/**
 * Verifica dei redirect di ritorno Cint Exchange verso cint.millebytes.com.
 *
 * ATTENZIONE - SCHEMA DI FIRMA NON CONFERMATO (17/12/2026)
 * Documentato (help.cint.com/v1/docs/collecting-data-from-redirects): "All redirects returned to our Supplier
 * Partners will include a hash signature appended to the URL, generated using the Suppliers secret key";
 * l'esempio ufficiale lo mostra come ultimo parametro "hash" di 27 caratteri Base64url. Per questo i redirect
 * configurati sull'account non lo contengono: lo aggiunge Cint.
 * NON documentato pubblicamente: la stringa esatta firmata e l'algoritmo (rimandati alla Partner Security
 * Guide / articolo SHA-1 Hashing del Supplier Portal, con login).
 * Questo servizio applica uno schema PRESUNTO, simmetrico a quello degli Entry Link (CintEntryLinkSigner):
 *   hash = Base64url(HMAC-SHA1(Hash Key, URL ricevuto fino al "&" che precede hash= compreso)),
 *   hash ultimo parametro. Finche' SIGNATURE_SCHEME_CONFIRMED e' false ogni risultato riporta
 *   signature_scheme_confirmed = false e il chiamante NON deve usarlo per accreditare.
 *   Per confermarlo servono la specifica ufficiale e almeno un redirect reale firmato da Cint come test.
 *
 * Regole:
 * - l'URL si verifica cosi' come e' stato ricevuto: nessuna decodifica, nessun riordino dei parametri;
 * - solo https://cint.millebytes.com/{complete_it.php|screenout_it.php|quotafull_it.php};
 * - firma mancante, duplicata, non in ultima posizione o diversa: rifiuto;
 * - pid, mid, survey_id, marketplace_status, client_status: esattamente una volta ciascuno (nomi senza
 *   distinzione di maiuscole), valori senza codifica percentuale, formati verificati; i valori si
 *   restituiscono solo dopo una verifica positiva;
 * - il PID non e' reversibile: verifyPidForUser() lo confronta con lo user_id dell'invito letto dal chiamante.
 * Log: solo il motivo del rifiuto, l'endpoint e la lunghezza dell'URL; mai URL, PID, MID o firma.
 */
class CintRedirectVerifier
{
    /** Da portare a true solo con la specifica ufficiale e un test su un redirect reale. */
    const SIGNATURE_SCHEME_CONFIRMED = false;

    const SCHEME = 'https';
    const HOST = 'cint.millebytes.com';

    /** Endpoint gia' configurati sull'account Cint (redirect predefiniti, 17/12/2026). */
    const ENDPOINTS = [
        '/complete_it.php'  => 'complete',
        '/screenout_it.php' => 'screenout',
        '/quotafull_it.php' => 'quotafull',
    ];

    const HASH_PARAM = 'hash';
    const IDENTITY_PARAMS = ['pid', 'mid', 'survey_id', 'marketplace_status', 'client_status'];

    /** Limite prudenziale: la guida di profilazione Cint indica 2999 caratteri per i redirect. */
    const MAX_URL_LENGTH = 4096;

    // motivi di rifiuto
    const R_INVALID_URL = 'invalid_url';
    const R_TOO_LONG = 'url_too_long';
    const R_ENDPOINT = 'endpoint_not_allowed';
    const R_SIGNATURE_MISSING = 'signature_missing';
    const R_SIGNATURE_DUPLICATE = 'signature_duplicate';
    const R_SIGNATURE_NOT_LAST = 'signature_not_last';
    const R_SIGNATURE_MALFORMED = 'signature_malformed';
    const R_SIGNATURE_INVALID = 'signature_invalid';
    const R_PARAM_MISSING = 'param_missing';
    const R_PARAM_DUPLICATE = 'param_duplicate';
    const R_PARAM_INVALID = 'param_invalid';

    /** @var CintEntryLinkSigner|null */
    private $signer;

    /**
     * @param CintEntryLinkSigner|null $signer null = Hash Key dalla configurazione, creato alla prima verifica
     */
    public function __construct(CintEntryLinkSigner $signer = null)
    {
        $this->signer = $signer;
    }

    /**
     * @param string $url URL completo cosi' come ricevuto (schema, host, path e query originali)
     * @return array ok, reason, endpoint, signature_scheme_confirmed, data (solo se ok: pid, mid, invite_id,
     *               survey_id, marketplace_status, client_status)
     * @throws \RuntimeException Hash Key mancante
     */
    public function verify(string $url): array
    {
        $endpoint = null;

        // ---- URL e endpoint
        if (strlen($url) > self::MAX_URL_LENGTH) {
            return $this->reject(self::R_TOO_LONG, null, $url);
        }
        if ($url === '' || !preg_match('/^[\x21-\x7E]+\z/', $url)) {
            return $this->reject(self::R_INVALID_URL, null, $url);
        }
        $qmark = strpos($url, '?');
        if ($qmark === false || strpos($url, '#') !== false) {
            return $this->reject(self::R_INVALID_URL, null, $url);
        }
        $prefix = substr($url, 0, $qmark);
        $query = substr($url, $qmark + 1);

        $endpoint = $this->endpoint($prefix);
        if ($endpoint === null) {
            return $this->reject(self::R_ENDPOINT, null, $url);
        }

        // ---- coppie grezze, nell'ordine originale
        $pairs = [];
        foreach (explode('&', $query) as $raw) {
            $kv = explode('=', $raw, 2);
            $pairs[] = ['raw' => $raw, 'name' => strtolower(rawurldecode($kv[0])), 'value' => isset($kv[1]) ? $kv[1] : null];
        }

        // ---- firma
        $hashIdx = [];
        foreach ($pairs as $i => $p) {
            if ($p['name'] === self::HASH_PARAM) {
                $hashIdx[] = $i;
            }
        }
        if (!$hashIdx) {
            return $this->reject(self::R_SIGNATURE_MISSING, $endpoint, $url);
        }
        if (count($hashIdx) > 1) {
            return $this->reject(self::R_SIGNATURE_DUPLICATE, $endpoint, $url);
        }
        $last = count($pairs) - 1;
        if ($hashIdx[0] !== $last || $last === 0) {
            // anche "?hash=..." da solo: nessun parametro firmato
            return $this->reject(self::R_SIGNATURE_NOT_LAST, $endpoint, $url);
        }
        $hashPair = $pairs[$last];
        if (strncmp($hashPair['raw'], self::HASH_PARAM . '=', strlen(self::HASH_PARAM) + 1) !== 0
            || !preg_match('/^[A-Za-z0-9_-]{' . CintEntryLinkSigner::HASH_LENGTH . '}\z/', (string) $hashPair['value'])) {
            return $this->reject(self::R_SIGNATURE_MALFORMED, $endpoint, $url);
        }

        // messaggio firmato: URL originale fino al "&" prima di hash= compreso (nessuna modifica)
        $message = substr($url, 0, strlen($url) - strlen($hashPair['raw']));
        if (!hash_equals($this->signer()->hash($message), $hashPair['value'])) {
            return $this->reject(self::R_SIGNATURE_INVALID, $endpoint, $url);
        }

        // ---- parametri identificativi, solo dopo la firma
        $found = [];
        foreach (array_slice($pairs, 0, $last) as $p) {
            if (!in_array($p['name'], self::IDENTITY_PARAMS, true)) {
                continue;
            }
            if (isset($found[$p['name']])) {
                return $this->reject(self::R_PARAM_DUPLICATE, $endpoint, $url, $p['name']);
            }
            $found[$p['name']] = $p['value'];
        }
        foreach (self::IDENTITY_PARAMS as $name) {
            if (!array_key_exists($name, $found) || $found[$name] === null) {
                return $this->reject(self::R_PARAM_MISSING, $endpoint, $url, $name);
            }
        }

        $inviteId = CintInviteIdentity::inviteIdFromMid($found['mid']);
        $checks = [
            'pid'                => CintInviteIdentity::isValidPid($found['pid']),
            'mid'                => $inviteId !== null,
            'survey_id'          => preg_match('/^[1-9][0-9]{0,19}\z/', $found['survey_id']) === 1,
            // codici di stato Cint: numeri non negativi oppure esattamente -1 (documentato)
            'marketplace_status' => preg_match('/^(-1|[0-9]{1,6})\z/', $found['marketplace_status']) === 1,
            'client_status'      => preg_match('/^(-1|[0-9]{1,6})\z/', $found['client_status']) === 1,
        ];
        foreach ($checks as $name => $valid) {
            if (!$valid) {
                return $this->reject(self::R_PARAM_INVALID, $endpoint, $url, $name);
            }
        }

        return [
            'ok'                         => true,
            'reason'                     => null,
            'endpoint'                   => $endpoint,
            'signature_scheme_confirmed' => self::SIGNATURE_SCHEME_CONFIRMED,
            'data'                       => [
                'pid'                => $found['pid'],
                'mid'                => $found['mid'],
                'invite_id'          => $inviteId,
                'survey_id'          => $found['survey_id'],
                'marketplace_status' => $found['marketplace_status'],
                'client_status'      => $found['client_status'],
            ],
        ];
    }

    /**
     * Dopo verify() positivo: il PID del redirect corrisponde allo user_id dell'invito (letto dal chiamante)?
     */
    public static function verifyPidForUser(array $verified, CintInviteIdentity $identity, $userId): bool
    {
        if (empty($verified['ok']) || !isset($verified['data']['pid'])) {
            return false;
        }

        return $identity->verifyPid($userId, $verified['data']['pid']);
    }

    /*
    |--------------------------------------------------------------------------
    | Interni
    |--------------------------------------------------------------------------
    */

    /** Nome dell'endpoint se schema, host e path sono esattamente quelli ammessi; null altrimenti. */
    private function endpoint(string $prefix)
    {
        $base = self::SCHEME . '://' . self::HOST;
        if (strncmp($prefix, $base . '/', strlen($base) + 1) !== 0) {
            return null;    // anche porte, credenziali, maiuscole nell'host o host simili
        }
        $path = substr($prefix, strlen($base));

        return isset(self::ENDPOINTS[$path]) ? self::ENDPOINTS[$path] : null;
    }

    private function reject(string $reason, $endpoint, string $url, string $param = null): array
    {
        Log::warning('Cint Exchange: redirect rifiutato', array_filter([
            'reason'     => $reason,
            'endpoint'   => $endpoint,
            'param'      => $param,
            'url_length' => strlen($url),
        ], function ($v) {
            return $v !== null;
        }));

        return [
            'ok'                         => false,
            'reason'                     => $reason,
            'endpoint'                   => $endpoint,
            'signature_scheme_confirmed' => self::SIGNATURE_SCHEME_CONFIRMED,
            'param'                      => $param,
            'data'                       => null,
        ];
    }

    private function signer(): CintEntryLinkSigner
    {
        if ($this->signer === null) {
            $this->signer = new CintEntryLinkSigner();
        }

        return $this->signer;
    }
}
