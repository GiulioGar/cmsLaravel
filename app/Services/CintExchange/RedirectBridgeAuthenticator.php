<?php

namespace App\Services\CintExchange;

/**
 * Autenticazione delle richieste del ponte dei redirect (script pubblici su cint.millebytes.com -> CMS).
 *
 * Protocollo v1 (POST HTTPS, body = URL originale del redirect, byte per byte, Content-Type text/plain):
 *   X-Cint-Bridge-Timestamp: secondi Unix (solo cifre)
 *   X-Cint-Bridge-Signature: v1=<hex minuscolo di HMAC-SHA256(chiave, "v1\n" . timestamp . "\n" . body)>
 * La firma copre timestamp e body interi: qualunque alterazione dell'URL (ordine, codifica, un byte) la invalida.
 * Una richiesta e' accettata solo entro max_skew secondi dall'ora del CMS. Un replay entro la finestra
 * ripresenta lo stesso redirect, che CintOutcomeService tratta come duplicato (nessun doppio accredito).
 *
 * Operazioni con firme distinte (stessa chiave, prefisso diverso: una firma valida per un'operazione non vale per l'altra):
 *   redirect: "v1\n" . timestamp . "\n" . body           (POST /api/cint-exchange/redirect)
 *   start:    "v1-start\n" . timestamp . "\n" . body     (POST /api/cint-exchange/start, accesso da start.php)
 *
 * Chiave: CINT_EXCHANGE_REDIRECT_BRIDGE_KEY, mai in log, eccezioni o risposte.
 */
class RedirectBridgeAuthenticator
{
    const VERSION = 'v1';
    const HEADER_TIMESTAMP = 'X-Cint-Bridge-Timestamp';
    const HEADER_SIGNATURE = 'X-Cint-Bridge-Signature';
    const MIN_KEY_LENGTH = 32;
    const DEFAULT_MAX_SKEW = 300;

    const OP_REDIRECT = 'redirect';
    const OP_START = 'start';
    const DOMAINS = [self::OP_REDIRECT => 'v1', self::OP_START => 'v1-start'];

    // motivi di rifiuto
    const R_TIMESTAMP_MISSING = 'timestamp_missing';
    const R_TIMESTAMP_INVALID = 'timestamp_invalid';
    const R_EXPIRED = 'timestamp_expired';
    const R_SIGNATURE_MISSING = 'signature_missing';
    const R_SIGNATURE_MALFORMED = 'signature_malformed';
    const R_SIGNATURE_INVALID = 'signature_invalid';

    /** @var string|null */
    private $key;
    /** @var int */
    private $maxSkew;

    /**
     * @param string|null $key     null = config('cint_exchange.redirect_bridge.key')
     * @param int|null    $maxSkew null = config('cint_exchange.redirect_bridge.max_skew')
     */
    public function __construct(string $key = null, int $maxSkew = null)
    {
        $key = $key !== null ? $key : config('cint_exchange.redirect_bridge.key');
        $this->key = is_string($key) ? $key : null;
        $skew = $maxSkew !== null ? $maxSkew : (int) config('cint_exchange.redirect_bridge.max_skew', self::DEFAULT_MAX_SKEW);
        $this->maxSkew = $skew > 0 ? $skew : self::DEFAULT_MAX_SKEW;
    }

    /**
     * Chiave presente, lunga abbastanza e diversa dalle altre chiavi Cint? Senza, l'endpoint resta disattivato.
     */
    public function enabled(): bool
    {
        if ($this->key === null || strlen($this->key) < self::MIN_KEY_LENGTH || trim($this->key) !== $this->key) {
            return false;
        }
        foreach (['cint_exchange.hash_key', 'cint_exchange.pid_key', 'cint_exchange.api_key'] as $other) {
            $value = config($other);
            if (is_string($value) && $value !== '' && hash_equals($value, $this->key)) {
                return false;
            }
        }

        return true;
    }

    /** Firma di riferimento del protocollo (la usa anche il client). */
    public static function signature(string $key, string $timestamp, string $body, string $operation = self::OP_REDIRECT): string
    {
        if (!isset(self::DOMAINS[$operation])) {
            throw new \InvalidArgumentException('Operazione del ponte non prevista.');
        }

        return self::VERSION . '=' . hash_hmac('sha256', self::DOMAINS[$operation] . "\n" . $timestamp . "\n" . $body, $key);
    }

    /**
     * @param string|null $timestamp valore dell'header X-Cint-Bridge-Timestamp
     * @param string|null $signature valore dell'header X-Cint-Bridge-Signature
     * @param string      $body      body grezzo della richiesta
     * @return array ok, reason
     */
    public function verify($timestamp, $signature, string $body, int $now = null, string $operation = self::OP_REDIRECT): array
    {
        if (!$this->enabled()) {
            return ['ok' => false, 'reason' => 'disabled'];
        }
        if (!is_string($timestamp) || $timestamp === '') {
            return ['ok' => false, 'reason' => self::R_TIMESTAMP_MISSING];
        }
        if (!preg_match('/^[1-9][0-9]{8,10}\z/', $timestamp)) {
            return ['ok' => false, 'reason' => self::R_TIMESTAMP_INVALID];
        }
        $now = $now !== null ? $now : time();
        if (abs($now - (int) $timestamp) > $this->maxSkew) {
            return ['ok' => false, 'reason' => self::R_EXPIRED];
        }
        if (!is_string($signature) || $signature === '') {
            return ['ok' => false, 'reason' => self::R_SIGNATURE_MISSING];
        }
        if (!preg_match('/^v1=[0-9a-f]{64}\z/', $signature)) {
            return ['ok' => false, 'reason' => self::R_SIGNATURE_MALFORMED];
        }
        if (!hash_equals(self::signature($this->key, $timestamp, $body, $operation), $signature)) {
            return ['ok' => false, 'reason' => self::R_SIGNATURE_INVALID];
        }

        return ['ok' => true, 'reason' => null];
    }

    /** Nasconde la chiave a var_dump(), dump() e dd(). */
    public function __debugInfo()
    {
        return ['key' => $this->key === null ? null : '***', 'max_skew' => $this->maxSkew];
    }
}
