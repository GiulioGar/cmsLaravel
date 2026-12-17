<?php

namespace App\Services\CintExchange;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Entry Link di una survey Cint Exchange (Supply API SupplierLinks).
 *
 * - GET  Supply/v1/SupplierLinks/BySurveyNumber/{survey}/{supplier}: legge il link esistente
 * - POST Supply/v1/SupplierLinks/Create/{survey}/{supplier}: crea il link (OWS, tracking NONE)
 * - PUT  Supply/v1/SupplierLinks/Update/{survey}/{supplier}: aggiorna i redirect
 *
 * Redirect: il servizio non ne inventa e non ne copia. Se non vengono passati, Cint applica
 * quelli predefiniti dell'account (oggi gli script della vecchia integrazione su cint.millebytes.com):
 * il risultato lo segnala con link.redirect_hosts, cosi' il chiamante puo' rifiutarli.
 *
 * Ogni metodo restituisce un array con:
 *   ok, status, survey_number, http_status, api_result, api_result_code, messages, link
 * dove status e' una delle costanti STATUS_* e link e' null oppure l'Entry Link gia' validato.
 * Nessuna credenziale compare nel risultato o nei log; il supplier code nei messaggi e' mascherato.
 */
class CintEntryLinkService
{
    const STATUS_FOUND = 'found';
    const STATUS_ABSENT = 'absent';
    const STATUS_CREATED = 'created';
    const STATUS_UPDATED = 'updated';
    const STATUS_HTTP_ERROR = 'http_error';
    const STATUS_API_ERROR = 'api_error';
    const STATUS_INVALID_RESPONSE = 'invalid_response';
    const STATUS_CONNECTION_ERROR = 'connection_error';

    const LINK_TYPE_CODE = 'OWS';
    const TRACKING_TYPE_CODE = 'NONE';

    /** I cinque redirect di un SupplierLink, tutti obbligatori quando se ne specificano. */
    const REDIRECT_KEYS = ['SuccessLink', 'OverQuotaLink', 'FailureLink', 'QualityTerminationLink', 'DefaultLink'];

    /** Host e path degli Entry Link restituiti da Cint (verificati sulla survey 86470326 il 17/12/2026). */
    const ENTRY_HOSTS = ['www.samplicio.us', 'samplicio.us'];
    const ENTRY_PATH = '/s/default.aspx';

    const GUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    const MAX_REDIRECT_LENGTH = 2000;

    /** @var CintExchangeClient */
    private $client;

    /** @var string */
    private $supplierCode;

    public function __construct(CintExchangeClient $client = null, string $supplierCode = null)
    {
        $this->client = $client ?: new CintExchangeClient();
        $this->supplierCode = trim($supplierCode !== null ? $supplierCode : (string) config('cint_exchange.supplier_code'));
    }

    /** Legge l'Entry Link esistente: found, absent oppure un errore. */
    public function getLink($surveyNumber): array
    {
        $survey = $this->surveyNumber($surveyNumber);

        return $this->call('GET', 'BySurveyNumber', $survey, self::STATUS_FOUND);
    }

    /**
     * Crea l'Entry Link. Senza redirect Cint applica quelli predefiniti dell'account.
     * Non verifica prima l'esistenza: per questo c'e' ensureLink().
     */
    public function createLink($surveyNumber, array $redirects = null): array
    {
        $survey = $this->surveyNumber($surveyNumber);
        $body = ['SupplierLinkTypeCode' => self::LINK_TYPE_CODE, 'TrackingTypeCode' => self::TRACKING_TYPE_CODE];
        if ($redirects !== null) {
            $body = array_merge($body, self::normalizeRedirects($redirects));
        }

        return $this->call('POST', 'Create', $survey, self::STATUS_CREATED, $body);
    }

    /**
     * Restituisce il link esistente o lo crea se assente. Un link esistente non viene modificato,
     * nemmeno nei redirect: per cambiarli c'e' updateRedirects().
     * Con un errore nella lettura non tenta la creazione.
     */
    public function ensureLink($surveyNumber, array $redirects = null): array
    {
        $survey = $this->surveyNumber($surveyNumber);
        if ($redirects !== null) {
            self::normalizeRedirects($redirects); // redirect sbagliati: eccezione prima di qualsiasi chiamata
        }

        $current = $this->getLink($survey);
        if ($current['status'] !== self::STATUS_ABSENT) {
            return $current;
        }

        return $this->createLink($survey, $redirects);
    }

    /**
     * Sostituisce i cinque redirect di un link esistente. Legge prima il link per conservarne
     * tipo e tracking; se il link e' assente o la lettura fallisce non esegue il PUT.
     * redirects_match nel risultato dice se Cint ha restituito esattamente i redirect inviati.
     */
    public function updateRedirects($surveyNumber, array $redirects): array
    {
        $survey = $this->surveyNumber($surveyNumber);
        $redirects = self::normalizeRedirects($redirects);

        $current = $this->getLink($survey);
        if ($current['status'] !== self::STATUS_FOUND) {
            return $current;
        }

        $body = array_merge([
            'SupplierLinkTypeCode' => $current['link']['link_type_code'],
            'TrackingTypeCode'     => $current['link']['tracking_type_code'],
        ], $redirects);

        $result = $this->call('PUT', 'Update', $survey, self::STATUS_UPDATED, $body);
        if ($result['ok']) {
            $result['redirects_match'] = $result['link']['redirects'] === $redirects;
        }

        return $result;
    }

    /**
     * Valida i redirect personalizzati: tutti e cinque, URL https assoluti, nessuna chiave estranea.
     * Restituisce l'array nell'ordine di REDIRECT_KEYS.
     *
     * @throws \InvalidArgumentException
     */
    public static function normalizeRedirects(array $redirects): array
    {
        $unknown = array_diff(array_keys($redirects), self::REDIRECT_KEYS);
        if ($unknown) {
            throw new \InvalidArgumentException('Redirect non previsti: ' . implode(', ', $unknown) . '.');
        }

        $out = [];
        foreach (self::REDIRECT_KEYS as $key) {
            if (!array_key_exists($key, $redirects)) {
                throw new \InvalidArgumentException("Redirect mancante: $key (vanno indicati tutti e cinque).");
            }
            $url = $redirects[$key];
            if (!is_string($url) || !self::isHttpsUrl($url) || strlen($url) > self::MAX_REDIRECT_LENGTH) {
                throw new \InvalidArgumentException("Redirect $key non valido: serve un URL https assoluto.");
            }
            $out[$key] = $url;
        }

        return $out;
    }

    /**
     * Scompone un Entry Link Cint: null se non e' https://www.samplicio.us/s/default.aspx con un SID GUID.
     *
     * @return array|null sid, params (nome => valore, nell'ordine dell'URL)
     */
    public static function parseEntryLink($url)
    {
        if (!is_string($url) || !self::isHttpsUrl($url)) {
            return null;
        }
        $parts = parse_url($url);
        if (!in_array(strtolower($parts['host']), self::ENTRY_HOSTS, true)
            || strcasecmp(isset($parts['path']) ? $parts['path'] : '', self::ENTRY_PATH) !== 0
            || empty($parts['query'])) {
            return null;
        }

        $params = [];
        foreach (explode('&', $parts['query']) as $pair) {
            if ($pair === '') {
                continue;
            }
            $kv = explode('=', $pair, 2);
            $params[urldecode($kv[0])] = isset($kv[1]) ? urldecode($kv[1]) : '';
        }

        $sid = null;
        $sidCount = 0;
        foreach ($params as $name => $value) {
            if (strcasecmp($name, 'SID') === 0) {
                $sid = $value;
                $sidCount++;
            }
        }
        if ($sidCount !== 1 || !preg_match(self::GUID_PATTERN, (string) $sid)) {
            return null;
        }

        return ['sid' => $sid, 'params' => $params];
    }

    /*
    |--------------------------------------------------------------------------
    | Interni
    |--------------------------------------------------------------------------
    */

    private function call(string $method, string $action, string $survey, string $successStatus, array $body = null): array
    {
        if ($this->supplierCode === '') {
            throw new \RuntimeException('CINT_EXCHANGE_SUPPLIER_CODE non configurato.');
        }
        $path = 'Supply/v1/SupplierLinks/' . $action . '/' . $survey . '/' . rawurlencode($this->supplierCode);

        try {
            $response = $this->client->request($method, $path, [], $body);
        } catch (ConnectionException $e) {
            return $this->failure($survey, $method, self::STATUS_CONNECTION_ERROR, null, null);
        } catch (\Exception $e) {
            // eccezioni di trasferimento non convertite da Laravel: mai il messaggio grezzo
            return $this->failure($survey, $method, self::STATUS_CONNECTION_ERROR, null, null, [], get_class($e));
        }

        return $this->interpret($response, $survey, $method, $successStatus);
    }

    private function interpret(Response $response, string $survey, string $method, string $successStatus): array
    {
        $http = $response->status();
        $json = $response->json();
        $envelope = is_array($json) && array_key_exists('ApiResult', $json) && array_key_exists('ApiResultCode', $json);
        $messages = $envelope ? $this->messages($json) : [];

        // link assente: solo con la risposta Cint esplicita, non con un 404 qualsiasi (es. path sbagliato)
        if ($method === 'GET' && $http === 404 && $envelope && !$this->isZero($json['ApiResult'])
            && stripos(implode(' ', $messages), 'does not exist') !== false) {
            return $this->result(true, self::STATUS_ABSENT, $survey, $http, $json, $messages);
        }

        if (!$response->successful()) {
            return $this->failure($survey, $method, self::STATUS_HTTP_ERROR, $http, $envelope ? $json : null, $messages);
        }
        if (!$envelope) {
            return $this->failure($survey, $method, self::STATUS_INVALID_RESPONSE, $http, null);
        }
        if (!$this->isZero($json['ApiResult']) || !$this->isZero($json['ApiResultCode'])) {
            return $this->failure($survey, $method, self::STATUS_API_ERROR, $http, $json, $messages);
        }

        $link = $this->extractLink(isset($json['SupplierLink']) ? $json['SupplierLink'] : null);
        if ($link === null) {
            return $this->failure($survey, $method, self::STATUS_INVALID_RESPONSE, $http, $json, $messages);
        }

        $result = $this->result(true, $successStatus, $survey, $http, $json, $messages);
        $result['link'] = $link;

        return $result;
    }

    /** SupplierLink validato: LiveLink e TestLink con SID GUID, tipo e tracking presenti. */
    private function extractLink($raw)
    {
        if (!is_array($raw)) {
            return null;
        }
        $live = self::parseEntryLink(isset($raw['LiveLink']) ? $raw['LiveLink'] : null);
        $test = self::parseEntryLink(isset($raw['TestLink']) ? $raw['TestLink'] : null);
        $type = isset($raw['SupplierLinkTypeCode']) && is_string($raw['SupplierLinkTypeCode']) ? trim($raw['SupplierLinkTypeCode']) : '';
        $tracking = isset($raw['TrackingTypeCode']) && is_string($raw['TrackingTypeCode']) ? trim($raw['TrackingTypeCode']) : '';
        if ($live === null || $test === null || $type === '' || $tracking === '') {
            return null;
        }

        $redirects = [];
        $hosts = [];
        foreach (self::REDIRECT_KEYS as $key) {
            $url = isset($raw[$key]) && is_string($raw[$key]) && $raw[$key] !== '' ? $raw[$key] : null;
            $redirects[$key] = $url;
            $host = $url !== null ? parse_url($url, PHP_URL_HOST) : null;
            if ($host) {
                $hosts[strtolower($host)] = true;
            }
        }

        $rpi = isset($raw['RPI']) && is_array($raw['RPI']) ? $raw['RPI'] : [];

        return [
            'live_link'          => $raw['LiveLink'],
            'test_link'          => $raw['TestLink'],
            'live_sid'           => $live['sid'],
            'test_sid'           => $test['sid'],
            'link_type_code'     => $type,
            'tracking_type_code' => $tracking,
            'rpi'                => isset($rpi['value']) && is_numeric($rpi['value']) ? (float) $rpi['value'] : null,
            'rpi_currency'       => isset($rpi['currency_code']) && is_string($rpi['currency_code']) ? $rpi['currency_code'] : null,
            'redirects'          => $redirects,
            'redirect_hosts'     => array_keys($hosts),
        ];
    }

    private function failure(string $survey, string $method, string $status, int $http = null, array $json = null, array $messages = [], string $exception = null): array
    {
        Log::warning('Cint Exchange: Entry Link, chiamata non riuscita', array_filter([
            'survey'          => $survey,
            'method'          => $method,
            'status'          => $status,
            'http_status'     => $http,
            'ApiResult'       => $json !== null && is_scalar($json['ApiResult']) ? $json['ApiResult'] : null,
            'ApiResultCode'   => $json !== null && is_scalar($json['ApiResultCode']) ? $json['ApiResultCode'] : null,
            'exception'       => $exception,
        ], function ($v) {
            return $v !== null;
        }));

        return $this->result(false, $status, $survey, $http, $json, $messages);
    }

    private function result(bool $ok, string $status, string $survey, int $http = null, array $json = null, array $messages = []): array
    {
        return [
            'ok'              => $ok,
            'status'          => $status,
            'survey_number'   => $survey,
            'http_status'     => $http,
            'api_result'      => $json !== null && is_scalar($json['ApiResult']) ? $json['ApiResult'] : null,
            'api_result_code' => $json !== null && is_scalar($json['ApiResultCode']) ? $json['ApiResultCode'] : null,
            'messages'        => $messages,
            'link'            => null,
        ];
    }

    /** ApiMessages come stringhe, con il supplier code mascherato. */
    private function messages(array $json): array
    {
        $out = [];
        foreach ((array) (isset($json['ApiMessages']) ? $json['ApiMessages'] : []) as $m) {
            if (is_scalar($m)) {
                $out[] = $this->supplierCode !== '' ? str_replace($this->supplierCode, '{SupplierCode}', (string) $m) : (string) $m;
            }
        }

        return $out;
    }

    private function surveyNumber($value): string
    {
        $value = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : '');
        if (!preg_match('/^[1-9]\d{0,18}\z/', $value)) {
            throw new \InvalidArgumentException('Numero survey non valido.');
        }

        return $value;
    }

    private static function isHttpsUrl(string $url): bool
    {
        // solo ASCII stampabile senza spazi: i segnaposto Cint come [%MID%] devono restare validi
        if (!preg_match('/^[\x21-\x7E]+\z/', $url)) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts) && isset($parts['scheme'], $parts['host'])
            && strtolower($parts['scheme']) === 'https'
            && preg_match('/^[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)+$/', $parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']);
    }

    private function isZero($value): bool
    {
        return is_numeric($value) && (float) $value === 0.0;
    }
}
