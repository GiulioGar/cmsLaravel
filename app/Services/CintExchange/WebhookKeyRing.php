<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Chiavi pubbliche ECDSA per verificare i webhook Feed di Cint Exchange.
 *
 * - Unica fonte: la GET autenticata (HTTPS + API key) della sottoscrizione Opportunities.
 *   La doc dice che la risposta contiene i "Webhook Security fields" ma non ne documenta i nomi:
 *   qui NON si assume alcuna struttura. Si accetta qualunque stringa della risposta che sia una
 *   chiave pubblica EC valida (PEM o DER base64), riconosciuta dalla sua validita' crittografica.
 * - Senza ID chiave documentato, la verifica prova tutte le chiavi in cache (1-2, al massimo 3
 *   durante una rotazione): basta una firma valida con una chiave fornita da Cint.
 * - Cache Laravel, senza scadenza: [fingerprint => ['pem' => ..., 'last_seen' => unix]].
 * - Aggiornamento: al massimo uno ogni key_refresh_interval quando la verifica fallisce.
 *   Una GET fallita o senza chiavi non svuota mai la cache.
 * - Rotazione: una chiave non piu' restituita resta valida per key_retention (retry fino a 24 ore).
 */
class WebhookKeyRing
{
    const CACHE_KEY = 'cint_exchange.webhook_keys';
    const LOCK_KEY = 'cint_exchange.webhook_keys_refresh';

    const REFRESHED = 'refreshed';
    const THROTTLED = 'throttled';
    const FETCH_FAILED = 'fetch_failed';
    const NO_KEYS = 'no_keys';

    /** @var callable restituisce la risposta JSON decodificata della sottoscrizione, o null */
    private $fetcher;

    /** @var int */
    private $refreshInterval;

    /** @var int */
    private $retention;

    /** @var array|null chiavi OpenSSL gia' caricate */
    private $loaded;

    public function __construct(callable $fetcher = null, int $refreshInterval = null, int $retention = null)
    {
        $this->fetcher = $fetcher;
        $this->refreshInterval = $refreshInterval !== null ? $refreshInterval : (int) config('cint_exchange.webhook.key_refresh_interval', 300);
        $this->retention = $retention !== null ? $retention : (int) config('cint_exchange.webhook.key_retention', 90000);
    }

    public function isEmpty(): bool
    {
        return count($this->keys()) === 0;
    }

    /** @return array [['fingerprint' => string, 'key' => resource|OpenSSLAsymmetricKey], ...] */
    public function keys(): array
    {
        if ($this->loaded === null) {
            $this->loaded = [];
            foreach ($this->cached() as $fingerprint => $entry) {
                $key = isset($entry['pem']) ? @openssl_pkey_get_public($entry['pem']) : false;
                if ($key !== false) {
                    $this->loaded[] = ['fingerprint' => $fingerprint, 'key' => $key];
                }
            }
            self::clearOpensslErrors();
        }

        return $this->loaded;
    }

    /** Chiavi in cache per diagnostica: [fingerprint breve => last_seen unix]. Mai il materiale. */
    public function summary(): array
    {
        $out = [];
        foreach ($this->cached() as $fingerprint => $entry) {
            $out[substr($fingerprint, 0, 16)] = isset($entry['last_seen']) ? (int) $entry['last_seen'] : null;
        }

        return $out;
    }

    /**
     * Aggiorna le chiavi dalla GET della sottoscrizione.
     *
     * @param bool $force ignora l'intervallo minimo (solo comando manuale)
     * @return array status (refreshed|throttled|fetch_failed|no_keys), found, count
     */
    public function refresh(bool $force = false): array
    {
        if ($force) {
            Cache::put(static::LOCK_KEY, 1, $this->refreshInterval);
        } elseif (!Cache::add(static::LOCK_KEY, 1, $this->refreshInterval)) {
            return $this->status(self::THROTTLED);
        }

        try {
            $json = $this->fetcher !== null ? call_user_func($this->fetcher) : $this->fetchFromCint();
        } catch (\Throwable $e) {
            self::log('warning', 'Chiavi webhook: GET sottoscrizione non riuscita', ['error' => get_class($e)]);
            $json = null;
        }

        if (!is_array($json)) {
            return $this->status(self::FETCH_FAILED);
        }

        $found = self::extractKeys($json);
        if (!$found) {
            self::log('warning', 'Chiavi webhook: nessuna chiave EC nella risposta della sottoscrizione', [
                'keys' => array_slice(array_map('strval', array_keys($json)), 0, 20),
            ]);

            return $this->status(self::NO_KEYS);
        }

        $now = now()->getTimestamp();
        $entries = [];
        foreach ($this->cached() as $fingerprint => $entry) {
            // chiave non piu' restituita: resta valida per la finestra di rotazione/retry
            if (isset($entry['last_seen']) && $now - (int) $entry['last_seen'] < $this->retention) {
                $entries[$fingerprint] = $entry;
            }
        }
        foreach ($found as $fingerprint => $pem) {
            $entries[$fingerprint] = ['pem' => $pem, 'last_seen' => $now];
        }

        Cache::forever(static::CACHE_KEY, $entries);
        $this->loaded = null;

        self::log('info', 'Chiavi webhook aggiornate', [
            'found'        => count($found),
            'cached'       => count($entries),
            'fingerprints' => array_map(function ($fp) {
                return substr($fp, 0, 16);
            }, array_keys($entries)),
        ]);

        return $this->status(self::REFRESHED, count($found));
    }

    /**
     * Chiavi pubbliche EC presenti in qualunque punto della risposta.
     *
     * @return array [fingerprint sha256 del DER => PEM normalizzato]
     */
    public static function extractKeys(array $json): array
    {
        $found = [];
        array_walk_recursive($json, function ($value) use (&$found) {
            if (!is_string($value) || strlen($value) < 80 || strlen($value) > 8192) {
                return;
            }
            $pem = self::toEcPem($value);
            if ($pem !== null) {
                $found[self::fingerprint($pem)] = $pem;
            }
        });
        self::clearOpensslErrors();

        return $found;
    }

    private static function toEcPem(string $value)
    {
        $value = trim($value);
        if (strpos($value, '-----BEGIN') === false) {
            if (!preg_match('/^[A-Za-z0-9+\/=_\-\s]+$/', $value)) {
                return null;
            }
            $der = base64_decode(strtr(preg_replace('/\s+/', '', $value), '-_', '+/'), true);
            if ($der === false || $der === '') {
                return null;
            }
            $value = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        }

        $key = @openssl_pkey_get_public($value);
        if ($key === false) {
            return null;
        }
        $details = openssl_pkey_get_details($key);

        return $details && $details['type'] === OPENSSL_KEYTYPE_EC ? $details['key'] : null;
    }

    private static function fingerprint(string $pem): string
    {
        return hash('sha256', base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem)));
    }

    private function fetchFromCint()
    {
        $response = app(CintExchangeClient::class)->getOpportunitiesSubscription();
        if (!$response->successful()) {
            self::log('warning', 'Chiavi webhook: GET sottoscrizione non riuscita', ['http_status' => $response->status()]);

            return null;
        }

        return $response->json();
    }

    private function cached(): array
    {
        $entries = Cache::get(static::CACHE_KEY);

        return is_array($entries) ? $entries : [];
    }

    private function status(string $status, int $found = 0): array
    {
        return ['status' => $status, 'found' => $found, 'count' => count($this->cached())];
    }

    private static function clearOpensslErrors()
    {
        while (openssl_error_string() !== false) {
            // svuota la coda errori OpenSSL
        }
    }

    /** Un errore di log non deve mai interrompere la verifica di un webhook. */
    private static function log(string $level, string $message, array $context)
    {
        try {
            Log::channel('cint_exchange')->{$level}($message, $context);
        } catch (\Throwable $e) {
            // ignorato di proposito
        }
    }
}
