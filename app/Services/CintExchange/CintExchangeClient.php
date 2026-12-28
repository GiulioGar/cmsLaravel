<?php

namespace App\Services\CintExchange;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Client riutilizzabile per le API Cint Exchange (Lucid / samplicio.us).
 *
 * - Autenticazione: header Authorization = API Key (nessun prefisso Bearer).
 * - Verifica SSL sempre attiva.
 * - Le chiavi non compaiono mai in log, eccezioni restituite o risposte.
 */
class CintExchangeClient
{
    /** @var array */
    private $config;

    public function __construct(array $config = null)
    {
        $this->config = $config !== null ? $config : (array) config('cint_exchange');
    }

    /** Variabili .env obbligatorie per chiamare le API ancora mancanti. */
    public function missingSettings(): array
    {
        $missing = [];
        if ($this->blank('api_url')) {
            $missing[] = 'CINT_EXCHANGE_API_URL';
        }
        if ($this->blank('api_key')) {
            $missing[] = 'CINT_EXCHANGE_API_KEY';
        }

        return $missing;
    }

    public function isConfigured(): bool
    {
        return count($this->missingSettings()) === 0;
    }

    /** Riepilogo sicuro da mostrare in pagina: nessun valore delle chiavi. */
    public function summary(): array
    {
        $cl = (int) ($this->config['country_language_id'] ?? 0);
        $markets = $this->config['markets'] ?? [];

        return [
            'api_url'             => $this->blank('api_url') ? null : (string) $this->config['api_url'],
            'supplier_code'       => $this->blank('supplier_code') ? null : (string) $this->config['supplier_code'],
            'country_language_id' => $cl ?: null,
            'market'              => isset($markets[$cl]) ? $markets[$cl] : null,
            'api_key_set'         => !$this->blank('api_key'),
            'hash_key_set'        => !$this->blank('hash_key'),
        ];
    }

    /**
     * Richiesta generica verso le API. Il path e' relativo all'API URL.
     *
     * @throws ConnectionException timeout o rete
     */
    public function request(string $method, string $path, array $query = [], array $json = null): Response
    {
        $url = rtrim((string) $this->config['api_url'], '/') . '/' . ltrim($path, '/');
        $options = $query ? ['query' => $query] : [];
        if ($json !== null) {
            $options['json'] = $json;
        }

        return $this->http()->send(strtoupper($method), $url, $options);
    }

    /*
    |--------------------------------------------------------------------------
    | Sottoscrizione Feed Opportunities (una per supplier code; POST crea o sostituisce)
    |--------------------------------------------------------------------------
    */

    public function getOpportunitiesSubscription(bool $withSurveys = false): Response
    {
        return $this->request('GET', $this->subscriptionPath(), $withSurveys ? ['surveys' => 'true'] : []);
    }

    public function createOpportunitiesSubscription(array $body): Response
    {
        return $this->request('POST', $this->subscriptionPath(), [], $body);
    }

    public function deleteOpportunitiesSubscription(): Response
    {
        return $this->request('DELETE', $this->subscriptionPath());
    }

    /** Body della sottoscrizione: solo mercato configurato, quote e qualificazioni incluse. */
    public function opportunitiesSubscriptionBody(string $callbackUrl): array
    {
        $sub = isset($this->config['subscription']) ? (array) $this->config['subscription'] : [];

        return [
            'callback'                 => $callbackUrl,
            'include_quotas'           => true,
            'payload_max_size_mb'      => (int) ($sub['payload_max_size_mb'] ?? 5),
            'payload_max_survey_count' => (int) ($sub['payload_max_survey_count'] ?? 1000),
            'send_interval_seconds'    => (int) ($sub['send_interval_seconds'] ?? 25),
            'opportunities'            => [
                ['country_language' => ['eq' => (string) ($sub['country_language'] ?? 'ita_it')]],
            ],
        ];
    }

    /** Sottoscrizione Respondent Outcomes v2 (separata da Opportunities): sola lettura, per le chiavi del suo webhook. */
    public function getRespondentOutcomesSubscription(): Response
    {
        return $this->request('GET', $this->subscriptionPath('respondent-outcomes/v2'));
    }

    /** POST: Cint SOSTITUISCE senza avvisare una sottoscrizione esistente. Chi chiama deve prima leggerla. */
    public function createRespondentOutcomesSubscription(array $body): Response
    {
        return $this->request('POST', $this->subscriptionPath('respondent-outcomes/v2'), [], $body);
    }

    /** Tutti gli esiti, riconciliazioni comprese: filtro [{}] (oggetto vuoto) indicato dalle FAQ di Cint. */
    public function respondentOutcomesSubscriptionBody(string $callbackUrl): array
    {
        return ['callback' => $callbackUrl, 'outcomes' => [new \stdClass()]];
    }

    private function subscriptionPath(string $feed = 'opportunities/v1'): string
    {
        if ($this->blank('supplier_code')) {
            throw new \RuntimeException('CINT_EXCHANGE_SUPPLIER_CODE non configurato.');
        }

        return 'supply/' . $feed . '/subscriptions/' . rawurlencode(trim((string) $this->config['supplier_code']));
    }

    /**
     * Test connessione: HTTP 2xx + JSON valido + ApiResult = 0 e ApiResultCode = 0.
     *
     * @return array ok, status (codice interno), message, http_status, duration_ms, checked_at
     */
    public function testConnection(): array
    {
        $missing = $this->missingSettings();
        if ($missing) {
            return $this->result(false, 'not_configured', 'Configurazione incompleta: nel file .env manca ' . implode(', ', $missing) . '.');
        }

        $path = str_replace('{cl}', (string) (int) ($this->config['country_language_id'] ?? 13), (string) $this->config['test_path']);
        $start = microtime(true);

        try {
            $response = $this->request('GET', $path);
        } catch (ConnectionException $e) {
            return $this->connectionFailure($e, $start);
        } catch (\Exception $e) {
            // es. eccezioni Guzzle di trasferimento: mai restituire il messaggio grezzo
            Log::warning('Cint Exchange: test connessione fallito', ['error' => get_class($e)]);

            return $this->result(false, 'error', 'Errore imprevisto durante la chiamata alle API Cint.', null, $start);
        }

        $http = $response->status();

        if (!$response->successful()) {
            Log::warning('Cint Exchange: test connessione, risposta HTTP non valida', ['http_status' => $http]);

            return $this->result(false, 'http_error', $this->httpMessage($http), $http, $start);
        }

        $json = $response->json();
        if (!is_array($json) || !array_key_exists('ApiResult', $json) || !array_key_exists('ApiResultCode', $json)) {
            Log::warning('Cint Exchange: test connessione, risposta non riconosciuta', ['http_status' => $http]);

            return $this->result(false, 'invalid_response', 'Le API hanno risposto, ma in un formato non riconosciuto: verificare che l\'API URL punti alle API Cint Exchange.', $http, $start);
        }

        if (!$this->isZero($json['ApiResult']) || !$this->isZero($json['ApiResultCode'])) {
            Log::warning('Cint Exchange: test connessione, errore applicativo', [
                'http_status'   => $http,
                'ApiResult'     => is_scalar($json['ApiResult']) ? $json['ApiResult'] : null,
                'ApiResultCode' => is_scalar($json['ApiResultCode']) ? $json['ApiResultCode'] : null,
            ]);

            return $this->result(false, 'api_error', sprintf(
                'Le API Cint hanno rifiutato la richiesta (ApiResult %s, ApiResultCode %s): verificare API Key e mercato.',
                is_scalar($json['ApiResult']) ? $json['ApiResult'] : '?',
                is_scalar($json['ApiResultCode']) ? $json['ApiResultCode'] : '?'
            ), $http, $start);
        }

        return $this->result(true, 'ok', 'Connessione riuscita: le API Cint hanno accettato la chiave e risposto correttamente.', $http, $start);
    }

    private function http(): PendingRequest
    {
        return Http::withHeaders(['Authorization' => (string) $this->config['api_key']])
            ->acceptJson()
            ->timeout((int) ($this->config['timeout'] ?? 15))
            ->withOptions([
                'connect_timeout' => (int) ($this->config['connect_timeout'] ?? 5),
                'verify'          => true,
            ]);
    }

    private function connectionFailure(ConnectionException $e, float $start): array
    {
        $raw = $e->getMessage();

        if (stripos($raw, 'cURL error 28') !== false || stripos($raw, 'timed out') !== false) {
            $status = 'timeout';
            $message = 'Le API Cint non hanno risposto entro il tempo massimo: riprovare tra qualche minuto.';
        } elseif (stripos($raw, 'cURL error 60') !== false || stripos($raw, 'SSL') !== false) {
            $status = 'ssl_error';
            $message = 'Impossibile verificare il certificato SSL delle API Cint: controllare il bundle dei certificati (CA) del server.';
        } else {
            $status = 'connection_error';
            $message = 'Impossibile raggiungere le API Cint: verificare l\'API URL e la connessione di rete del server.';
        }

        // solo il codice interno: il messaggio cURL non serve nei log e non va al browser
        Log::warning('Cint Exchange: test connessione, errore di rete', ['status' => $status]);

        return $this->result(false, $status, $message, null, $start);
    }

    private function httpMessage(int $http): string
    {
        if ($http === 401 || $http === 403) {
            return "Chiave API non accettata (HTTP $http): verificare CINT_EXCHANGE_API_KEY.";
        }
        if ($http === 404) {
            return 'Indirizzo non trovato (HTTP 404): verificare CINT_EXCHANGE_API_URL.';
        }
        if ($http === 429) {
            return 'Troppe richieste verso le API Cint (HTTP 429): riprovare tra qualche minuto.';
        }
        if ($http >= 500) {
            return "Le API Cint non sono al momento disponibili (HTTP $http): riprovare più tardi.";
        }

        return "Le API Cint hanno risposto con un errore (HTTP $http).";
    }

    private function result(bool $ok, string $status, string $message, int $http = null, float $start = null): array
    {
        return [
            'ok'          => $ok,
            'status'      => $status,
            'message'     => $message,
            'http_status' => $http,
            'duration_ms' => $start !== null ? (int) round((microtime(true) - $start) * 1000) : null,
            'checked_at'  => CintClock::display(time(), 'd/m/Y H:i:s'),
        ];
    }

    private function isZero($value): bool
    {
        return is_numeric($value) && (float) $value === 0.0;
    }

    private function blank(string $key): bool
    {
        return !isset($this->config[$key]) || trim((string) $this->config[$key]) === '';
    }
}
