<?php

namespace App\Services\CintExchange;

/**
 * Verifica dell'header X-Lucid-Signature (Feed Webhook Security).
 *
 * Formato: t:<unix>,v1:<id chiave>:<firma>[,v1:<id chiave>:<firma>...]
 * Testo firmato: <timestamp> . "." . <body grezzo>, SHA-256 + ECDSA (KMS ECDSA_SHA_256).
 * Hash UNICO: la doc dice "SHA256 sum -> message digest -> ECDSA verify"; con KMS (MessageType
 * DIGEST o RAW) la firma ECDSA copre SHA256(testo) una sola volta, che e' esattamente cio' che
 * openssl_verify(testo, ..., SHA256) verifica. Passare a openssl_verify il digest gia' calcolato
 * sarebbe un doppio hash: non viene MAI accettato, solo riconosciuto nel motivo del rifiuto
 * (invalid_signature_double_hash) per diagnosticare il primo messaggio reale.
 * Firma: DER in base64url (accettato anche base64 standard).
 * Basta una firma v1 valida con una qualunque chiave in cache (rotazione: vecchia + nuova chiave).
 * L'ID chiave dell'header non serve a selezionare la chiave (il campo ID della risposta Cint
 * non e' documentato): viene solo registrato nei log.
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
        $this->tolerance = $tolerance !== null ? $tolerance : (int) config('cint_exchange.webhook.timestamp_tolerance', 90000);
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

        $v1 = [];
        foreach ($signatures as $sig) {
            if ($sig['version'] === self::SUPPORTED_VERSION) {
                $der = base64_decode(strtr($sig['signature'], '-_', '+/'), true);
                $v1[] = $sig + ['der' => ($der === false ? '' : $der)];
            }
        }
        if (!$v1) {
            return $this->fail('unsupported_version', $timestamp, count($signatures));
        }

        $signed = $timestamp . '.' . $body;
        $result = $this->check($signed, $v1, $timestamp, count($signatures));

        // Chiave mancante o diversa (prima consegna, rotazione, cache svuotata): rilegge le chiavi
        // da Cint, al massimo una volta per intervallo, e riprova.
        if (in_array($result['reason'], ['no_public_keys', 'invalid_signature'], true)
            && $this->keys->refresh()['status'] === WebhookKeyRing::REFRESHED) {
            $result = $this->check($signed, $v1, $timestamp, count($signatures));
        }

        return $result;
    }

    private function check(string $signed, array $v1, int $timestamp, int $count): array
    {
        $keys = $this->keys->keys();
        if (!$keys) {
            return $this->fail('no_public_keys', $timestamp, $count);
        }

        $tried = [];
        foreach ($v1 as $sig) {
            if ($sig['der'] === '') {
                continue;
            }
            foreach ($keys as $key) {
                if (openssl_verify($signed, $sig['der'], $key['key'], OPENSSL_ALGO_SHA256) === 1) {
                    self::clearOpensslErrors();

                    return [
                        'ok'              => true,
                        'reason'          => 'verified',
                        'timestamp'       => $timestamp,
                        'key_id'          => $sig['key_id'],
                        'key_fingerprint' => substr($key['fingerprint'], 0, 16),
                        'version'         => $sig['version'],
                        'signature_count' => $count,
                    ];
                }
                $tried[] = [$sig['der'], $key['key']];
            }
        }

        $reason = 'invalid_signature';
        if ($tried && $this->matchesDoubleHash($signed, $tried)) {
            $reason = 'invalid_signature_double_hash'; // solo diagnostica: resta un rifiuto
        }
        self::clearOpensslErrors();

        return $this->fail($reason, $timestamp, $count);
    }

    private static function clearOpensslErrors()
    {
        while (openssl_error_string() !== false) {
            // svuota la coda errori OpenSSL per non sporcare altre operazioni
        }
    }

    /** True se la firma copre SHA256(SHA256(testo)): schema NON conforme, mai accettato. */
    private function matchesDoubleHash(string $signed, array $tried): bool
    {
        $digest = hash('sha256', $signed, true);
        foreach ($tried as $pair) {
            if (openssl_verify($digest, $pair[0], $pair[1], OPENSSL_ALGO_SHA256) === 1) {
                return true;
            }
        }

        return false;
    }

    private function fail(string $reason, int $timestamp = null, int $count = 0): array
    {
        return [
            'ok'              => false,
            'reason'          => $reason,
            'timestamp'       => $timestamp,
            'key_id'          => null,
            'key_fingerprint' => null,
            'version'         => null,
            'signature_count' => $count,
        ];
    }
}
