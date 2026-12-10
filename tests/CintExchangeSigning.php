<?php

namespace Tests;

/**
 * Helper di test: chiavi ECDSA P-256 generate al volo e firme X-Lucid-Signature.
 * Nessuna chiave reale: tutto esiste solo durante i test.
 */
trait CintExchangeSigning
{
    /** @return array ['private' => resource, 'public_pem' => string, 'public_der_b64' => string] */
    protected function makeEcKey(): array
    {
        $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $key = @openssl_pkey_new($options);

        if ($key === false) {
            // Windows/XAMPP: OpenSSL richiede il percorso di openssl.cnf
            $candidates = [
                getenv('OPENSSL_CONF'),
                dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf',
                'C:/xampp/apache/conf/openssl.cnf',
                'C:/xampp/php/extras/openssl/openssl.cnf',
            ];
            foreach ($candidates as $cnf) {
                if ($cnf && is_file($cnf)) {
                    $key = @openssl_pkey_new($options + ['config' => $cnf]);
                    if ($key !== false) {
                        break;
                    }
                }
            }
        }
        while (openssl_error_string() !== false) {
        }

        if ($key === false) {
            $this->markTestSkipped('OpenSSL non riesce a generare chiavi EC in questo ambiente.');
        }

        $pem = openssl_pkey_get_details($key)['key'];
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem));

        return ['private' => $key, 'public_pem' => $pem, 'public_der_b64' => base64_encode($der)];
    }

    /** Firma DER in base64url senza padding, come nell'esempio della documentazione. */
    protected function signLucid(string $body, int $timestamp, $privateKey): string
    {
        openssl_sign($timestamp . '.' . $body, $der, $privateKey, OPENSSL_ALGO_SHA256);

        return rtrim(strtr(base64_encode($der), '+/', '-_'), '=');
    }

    protected function lucidHeader(int $timestamp, array $signatures): string
    {
        $parts = ['t:' . $timestamp];
        foreach ($signatures as $keyId => $signature) {
            $parts[] = 'v1:' . $keyId . ':' . $signature;
        }

        return implode(',', $parts);
    }
}
