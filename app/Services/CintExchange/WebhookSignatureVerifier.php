<?php

namespace App\Services\CintExchange;

/**
 * Verifica dell'header X-Lucid-Signature (Feed Webhook Security).
 *
 * Formato: t:<unix>,v1:<id chiave>:<firma>[,v1:<id chiave>:<firma>...]
 * Testo firmato: <timestamp> . "." . <body grezzo>, SHA-256 + ECDSA (KMS ECDSA_SHA_256).
 * Firma: DER in base64url (accettato anche base64 standard).
 * Basta una firma v1 valida con una chiave nota (rotazione: vecchia + nuova chiave).
 */
class WebhookSignatureVerifier
{
    const HEADER = 'X-Lucid-Signature';
    const SUPPORTED_VERSION = 'v1';

    /** @var WebhookKeyRing */
    private $keys;

    /** @var int */
    private $tolerance;

    /** @var int */
    private $futureSkew;

    public function __construct(WebhookKeyRing $keys, int $tolerance = null, int $futureSkew = null)
    {
        $this->keys = $keys;
        $this->tolerance = $tolerance !== null ? $tolerance : (int) config('cint_exchange.webhook.timestamp_tolerance', 900);
        $this->futureSkew = $futureSkew !== null ? $futureSkew : (int) config('cint_exchange.webhook.future_skew', 60);
    }

    /**
     * @param string|null $header valore di X-Lucid-Signature
     * @param string      $body   body ORIGINALE della richiesta (mai ricodificato)
     * @return array ok, reason, timestamp, key_id, version, signature_count
     */
    public function verify($header, string $body, int $now = null): array
    {
        $now = $now !== null ? $now : time();

        if (!is_string($header) || trim($header) === '') {
            return $this->fail('missing_signature');
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $element) {
            $parts = explode(':', trim($element), 3);
            if (count($parts) === 2 && $parts[0] === 't') {
                if ($timestamp !== null || !ctype_digit($parts[1])) {
                    return $this->fail('malformed_signature');
                }
                $timestamp = (int) $parts[1];
            } elseif (count($parts) === 3 && $parts[1] !== '' && $parts[2] !== '') {
                $signatures[] = ['version' => $parts[0], 'key_id' => $parts[1], 'signature' => $parts[2]];
            } else {
                return $this->fail('malformed_signature');
            }
        }

        if ($timestamp === null || !$signatures) {
            return $this->fail('malformed_signature', $timestamp, count($signatures));
        }

        if ($timestamp < $now - $this->tolerance) {
            return $this->fail('timestamp_expired', $timestamp, count($signatures));
        }
        if ($timestamp > $now + $this->futureSkew) {
            return $this->fail('timestamp_in_future', $timestamp, count($signatures));
        }

        if ($this->keys->isEmpty()) {
            return $this->fail('no_public_keys', $timestamp, count($signatures));
        }

        $signed = $timestamp . '.' . $body;
        $knownKey = false;

        foreach ($signatures as $sig) {
            if ($sig['version'] !== self::SUPPORTED_VERSION) {
                continue;
            }

            $key = $this->keys->find($sig['key_id']);
            if ($key === null) {
                continue;
            }
            $knownKey = true;

            $der = base64_decode(strtr($sig['signature'], '-_', '+/'), true);
            if ($der !== false && $der !== '' && openssl_verify($signed, $der, $key['key'], OPENSSL_ALGO_SHA256) === 1) {
                return [
                    'ok'              => true,
                    'reason'          => 'verified',
                    'timestamp'       => $timestamp,
                    'key_id'          => $key['id'],
                    'version'         => $sig['version'],
                    'signature_count' => count($signatures),
                ];
            }
        }

        while (openssl_error_string() !== false) {
            // svuota la coda errori OpenSSL per non sporcare altre operazioni
        }

        return $this->fail($knownKey ? 'invalid_signature' : 'unknown_key', $timestamp, count($signatures));
    }

    private function fail(string $reason, int $timestamp = null, int $count = 0): array
    {
        return [
            'ok'              => false,
            'reason'          => $reason,
            'timestamp'       => $timestamp,
            'key_id'          => null,
            'version'         => null,
            'signature_count' => $count,
        ];
    }
}
