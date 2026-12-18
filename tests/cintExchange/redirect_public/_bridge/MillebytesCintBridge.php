<?php

/**
 * Pagine di ritorno Cint Exchange su cint.millebytes.com (complete_it.php, screenout_it.php, quotafull_it.php).
 * PHP 7.4, nessuna dipendenza, nessun accesso al database, niente t_respint ne' vecchia integrazione Cint.
 *
 * Ogni pagina:
 * 1. ricostruisce l'URL originale del redirect: host fisso + REQUEST_URI grezzo (mai rielaborato);
 * 2. lo inoltra al CMS (POST /api/cint-exchange/redirect) firmato HMAC-SHA256 v1, come richiede
 *    App\Services\CintExchange\RedirectBridgeAuthenticator: "v1\n" . timestamp . "\n" . body;
 * 3. mostra all'iscritto l'esito dichiarato dal CMS. Bytes e saldo compaiono SOLO con status "credited"
 *    e valori validi; qualunque altro caso (bloccato, in verifica, duplicato, errore, risposta inattesa,
 *    errore di rete) non dichiara alcun accredito.
 *
 * Configurazione protetta (mai nel codice): file PHP fuori dalla document root che restituisce
 *   ['endpoint' => 'https://<cms>/api/cint-exchange/redirect', 'key' => '<CINT_EXCHANGE_REDIRECT_BRIDGE_KEY>',
 *    'timeout' => 8, 'connect_timeout' => 3]
 * Percorso: variabile d'ambiente MILLEBYTES_CINT_BRIDGE_CONFIG, altrimenti cint_bridge.config.php nella
 * cartella che contiene la document root. Vedi config.example.php.
 *
 * Log (error_log): solo codici brevi, mai URL, parametri, chiave o risposta del CMS.
 *
 * La stessa configurazione serve anche a start.php (MillebytesCintStart): endpoint .../cint-exchange/start
 * ricavato da quello dei redirect (o 'start_endpoint' facoltativo), stessa chiave, firma distinta "v1-start".
 */
final class MillebytesCintBridge
{
    const HOST = 'cint.millebytes.com';
    const ENDPOINTS = ['complete', 'screenout', 'quotafull'];
    const STATUSES = ['credited', 'already_processed', 'no_incentive', 'review', 'blocked', 'error'];
    const ENV_CONFIG = 'MILLEBYTES_CINT_BRIDGE_CONFIG';
    const MAX_URI_LENGTH = 4000;
    const MIN_KEY_LENGTH = 32;
    const MAX_RESPONSE_BYTES = 4096;
    const DEFAULT_TIMEOUT = 8;
    const DEFAULT_CONNECT_TIMEOUT = 3;
    const DASHBOARD_URL = 'https://millebytes.com/';

    /** Stato mostrato quando non si puo' confermare nulla. */
    const UNCONFIRMED = 'unconfirmed';

    /** Domini di firma per operazione (identici a RedirectBridgeAuthenticator::DOMAINS del CMS). */
    const OP_REDIRECT = 'redirect';
    const OP_START = 'start';
    const DOMAINS = [self::OP_REDIRECT => 'v1', self::OP_START => 'v1-start'];

    const ICONS = [
        'ok'   => '<path d="M20 6 9 17l-5-5"/>',
        'info' => '<circle cx="12" cy="12" r="9"/><path d="M12 8h.01M11 12h1v5h1"/>',
        'wait' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'go'   => '<path d="M5 12h14M13 6l6 6-6 6"/>',
    ];

    /*
    |--------------------------------------------------------------------------
    | Ingresso
    |--------------------------------------------------------------------------
    */

    /** Elabora la richiesta corrente e stampa la pagina. */
    public static function run(string $endpoint): void
    {
        $result = self::handle($endpoint, $_SERVER, self::loadConfig());

        self::headers("'none'");
        echo self::render($endpoint, $result);
    }

    /** Header di sicurezza comuni; $formAction: sorgente CSP form-action ("'none'" o "'self'"). */
    public static function headers(string $formAction): void
    {
        if (headers_sent()) {
            return;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; font-src 'self'; img-src 'self' data:; base-uri 'none'; form-action " . $formAction . "; frame-ancestors 'none'");
    }

    /**
     * @param array      $server    $_SERVER (o simulato)
     * @param array|null $config    configurazione caricata (null = mancante)
     * @param callable|null $transport function (array $curlOptions): array ['http' => int, 'body' => ?string, 'error' => ?string]
     * @return array state (uno di STATUSES o UNCONFIRMED), bytes, balance
     */
    public static function handle(string $endpoint, array $server, $config, callable $transport = null): array
    {
        if (!in_array($endpoint, self::ENDPOINTS, true)) {
            return self::unconfirmed('endpoint_unknown');
        }
        $method = isset($server['REQUEST_METHOD']) ? strtoupper((string) $server['REQUEST_METHOD']) : '';
        if ($method !== 'GET') {
            // anteprime, HEAD e simili: nessun inoltro (Cint porta l'iscritto con un GET)
            return self::unconfirmed(null);
        }
        $url = self::originalUrl($server);
        if ($url === null) {
            return self::unconfirmed('request_uri_invalid');
        }
        if (!self::validConfig($config)) {
            return self::unconfirmed('config_missing');
        }

        return self::send($url, $config, $transport);
    }

    /*
    |--------------------------------------------------------------------------
    | URL originale e configurazione
    |--------------------------------------------------------------------------
    */

    /** https://cint.millebytes.com + REQUEST_URI grezzo; null se assente o non plausibile. Host mai preso dalla richiesta. */
    public static function originalUrl(array $server)
    {
        $uri = isset($server['REQUEST_URI']) ? $server['REQUEST_URI'] : null;
        if (!is_string($uri) || $uri === '' || $uri[0] !== '/' || strlen($uri) > self::MAX_URI_LENGTH) {
            return null;
        }
        if (strncmp($uri, '//', 2) === 0 || preg_match('/[\x00-\x20\x7F]/', $uri)) {
            return null;    // niente spazi o caratteri di controllo: un REQUEST_URI reale li ha gia' codificati
        }

        return 'https://' . self::HOST . $uri;
    }

    /** Carica il file di configurazione protetto; null se manca o non e' valido. */
    public static function loadConfig(string $path = null)
    {
        if ($path === null) {
            $env = getenv(self::ENV_CONFIG);
            $path = is_string($env) && $env !== '' ? $env : dirname(__DIR__, 2) . '/cint_bridge.config.php';
        }
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $config = include $path;

        return self::validConfig($config) ? $config : null;
    }

    public static function validConfig($config): bool
    {
        if (!is_array($config) || !isset($config['endpoint'], $config['key']) || !is_string($config['endpoint']) || !is_string($config['key'])) {
            return false;
        }
        $parts = parse_url($config['endpoint']);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        $key = $config['key'];
        if (strlen($key) < self::MIN_KEY_LENGTH || trim($key) !== $key || stripos($key, 'INSERIRE') !== false) {
            return false;
        }

        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | Comunicazione server to server
    |--------------------------------------------------------------------------
    */

    /** Firma v1 (identica a RedirectBridgeAuthenticator::signature del CMS), dominio distinto per operazione. */
    public static function signature(string $key, string $timestamp, string $body, string $operation = self::OP_REDIRECT): string
    {
        if (!isset(self::DOMAINS[$operation])) {
            throw new \InvalidArgumentException('operation_unknown');
        }

        return 'v1=' . hash_hmac('sha256', self::DOMAINS[$operation] . "\n" . $timestamp . "\n" . $body, $key);
    }

    /**
     * Endpoint del CMS per start.php: 'start_endpoint' se presente e valido, altrimenti quello dei redirect
     * con /cint-exchange/redirect sostituito da /cint-exchange/start. null se non ricavabile.
     */
    public static function startEndpoint(array $config)
    {
        if (isset($config['start_endpoint'])) {
            return self::validConfig(['endpoint' => $config['start_endpoint']] + $config) ? $config['start_endpoint'] : null;
        }
        $suffix = '/cint-exchange/redirect';
        $endpoint = isset($config['endpoint']) && is_string($config['endpoint']) ? $config['endpoint'] : '';
        if (substr($endpoint, -strlen($suffix)) !== $suffix) {
            return null;
        }

        return substr($endpoint, 0, -strlen($suffix)) . '/cint-exchange/start';
    }

    /** Opzioni cURL: TLS verificato, solo HTTPS, nessun redirect seguito, timeout. */
    public static function curlOptions(array $config, string $body, int $timestamp, string $operation = self::OP_REDIRECT): array
    {
        $ts = (string) $timestamp;
        $start = $operation === self::OP_START;
        $options = [
            CURLOPT_URL            => $start ? (string) self::startEndpoint($config) : $config['endpoint'],
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => [
                $start ? 'Content-Type: application/json' : 'Content-Type: text/plain; charset=utf-8',
                'Accept: application/json',
                'X-Cint-Bridge-Timestamp: ' . $ts,
                'X-Cint-Bridge-Signature: ' . self::signature($config['key'], $ts, $body, $operation),
                'Expect:',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS      => 0,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::seconds($config, 'connect_timeout', self::DEFAULT_CONNECT_TIMEOUT, 10),
            CURLOPT_TIMEOUT        => self::seconds($config, 'timeout', self::DEFAULT_TIMEOUT, 20),
            CURLOPT_USERAGENT      => 'millebytes-cint-bridge/1',
        ];
        if (isset($config['ca_file']) && is_string($config['ca_file']) && $config['ca_file'] !== '') {
            $options[CURLOPT_CAINFO] = $config['ca_file'];
        }

        return $options;
    }

    /** Inoltra l'URL al CMS e interpreta la risposta. */
    public static function send(string $url, array $config, callable $transport = null, int $now = null): array
    {
        $options = self::curlOptions($config, $url, $now !== null ? $now : time());
        $transport = $transport ?: [self::class, 'curlTransport'];
        try {
            $response = call_user_func($transport, $options);
        } catch (\Throwable $e) {
            return self::unconfirmed('transport_exception');
        }
        if (!is_array($response) || !empty($response['error'])) {
            return self::unconfirmed('network_error');
        }

        return self::parse((int) ($response['http'] ?? 0), $response['body'] ?? null);
    }

    /** Trasporto reale (cURL). */
    public static function curlTransport(array $options): array
    {
        if (!function_exists('curl_init')) {
            return ['http' => 0, 'body' => null, 'error' => 'curl_missing'];
        }
        $ch = curl_init();
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return ['http' => $http, 'body' => is_string($body) ? $body : null, 'error' => $errno !== 0 ? 'curl_' . $errno : null];
    }

    /**
     * Risposta del CMS -> stato da mostrare. Accettati solo 200 con JSON e status noto; "credited" solo con
     * bytes > 0 e saldo interi. Tutto il resto e' "non confermato" o "error".
     */
    public static function parse(int $http, $body): array
    {
        if (!is_string($body) || $body === '' || strlen($body) > self::MAX_RESPONSE_BYTES) {
            return self::unconfirmed('response_invalid');
        }
        $data = json_decode($body, true);
        if (!is_array($data) || !isset($data['status']) || !is_string($data['status']) || !in_array($data['status'], self::STATUSES, true)) {
            return self::unconfirmed('response_invalid');
        }
        $status = $data['status'];
        if ($http !== 200 || $status === 'error') {
            return self::unconfirmed($http === 200 ? 'cms_error' : 'http_' . $http);
        }
        if ($status === 'credited') {
            $bytes = $data['bytes'] ?? null;
            $balance = $data['balance'] ?? null;
            if (!is_int($bytes) || $bytes <= 0 || !is_int($balance)) {
                return self::unconfirmed('credit_incomplete');
            }

            return ['state' => 'credited', 'bytes' => $bytes, 'balance' => $balance];
        }

        return ['state' => $status, 'bytes' => null, 'balance' => null];
    }

    /*
    |--------------------------------------------------------------------------
    | Pagina
    |--------------------------------------------------------------------------
    */

    /** Testi per pagina e stato: [titolo, messaggio]. Nessun testo dichiara Bytes se lo stato non e' "credited". */
    public static function texts(string $endpoint, array $result): array
    {
        $state = $result['state'];
        if ($state === 'credited') {
            return ['Intervista completata!', 'Grazie per la tua partecipazione: i Bytes sono stati accreditati sul tuo profilo.'];
        }
        $titles = [
            'complete'  => 'Grazie per la tua partecipazione!',
            'screenout' => 'Grazie per la tua disponibilità',
            'quotafull' => 'Grazie per la tua disponibilità',
        ];
        $title = $titles[$endpoint] ?? 'Grazie per la tua partecipazione';
        switch ($state) {
            case 'already_processed':
                return [$title, 'Il risultato di questa intervista è già stato registrato. Trovi la situazione aggiornata dei tuoi Bytes nella Dashboard.'];
            case 'no_incentive':
                if ($endpoint === 'screenout') {
                    return [$title, 'Purtroppo il tuo profilo non corrisponde a quello richiesto da questa ricerca. Ti aspettano altre occasioni nella Dashboard.'];
                }
                if ($endpoint === 'quotafull') {
                    return [$title, 'Questa ricerca ha già raggiunto il numero di partecipanti richiesto per il tuo profilo. Ti aspettano altre occasioni nella Dashboard.'];
                }

                return [$title, 'Il risultato è stato registrato. Per questa intervista non sono previsti Bytes.'];
            case 'review':
                return [$title, 'Il risultato è in verifica. Gli eventuali Bytes saranno accreditati dopo il controllo e compariranno nella Dashboard.'];
            case 'blocked':
                return [$title, 'Abbiamo ricevuto il risultato e lo stiamo verificando. Gli eventuali Bytes compariranno nella Dashboard al termine della verifica.'];
            default:
                return [$title, 'Al momento non è possibile confermare il risultato. Nessun accredito è stato confermato in questa pagina: gli eventuali Bytes compariranno nella Dashboard dopo la verifica.'];
        }
    }

    public static function render(string $endpoint, array $result): string
    {
        list($title, $message) = self::texts($endpoint, $result);
        $h = function ($s) {
            return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        $credited = $result['state'] === 'credited';
        $kind = $credited ? 'ok' : (in_array($result['state'], ['already_processed', 'no_incentive'], true) ? 'info' : 'wait');

        $amounts = '';
        if ($credited) {
            $amounts = '<div class="amounts">'
                . '<div class="amount"><span class="label">Bytes guadagnati</span><span class="value">+' . $h(number_format($result['bytes'], 0, ',', '.')) . '</span></div>'
                . '<div class="amount"><span class="label">Il tuo saldo</span><span class="value">' . $h(number_format($result['balance'], 0, ',', '.')) . ' <small>Bytes</small></span></div>'
                . '</div>';
        }

        return self::page($title, $message, $kind, $amounts . "\n" . self::dashboardButton(), $credited);
    }

    /** Pulsante verso la Dashboard (unico link esterno delle pagine). */
    public static function dashboardButton(): string
    {
        return '<a class="button" href="' . htmlspecialchars(self::DASHBOARD_URL, ENT_QUOTES, 'UTF-8') . '" rel="noreferrer noopener">Vai alla Dashboard <span aria-hidden="true">&rsaquo;</span></a>';
    }

    /**
     * Pagina Club Millebytes comune: titolo e messaggio (testo, escapati qui), $actions HTML gia' sicuro,
     * $check = segno di spunta nell'illustrazione.
     */
    public static function page(string $title, string $message, string $kind, string $actions, bool $check = false): string
    {
        $h = function ($s) {
            return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        $kind = isset(self::ICONS[$kind]) ? $kind : 'wait';

        return '<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<meta name="robots" content="noindex, nofollow">
<meta name="format-detection" content="telephone=no">
<title>' . $h($title) . ' - Club Millebytes</title>
<style>
@font-face{font-family:"Lato-Light";src:url(fonts/Lato-Light.ttf);font-display:swap}
@font-face{font-family:"Lato-Medium";src:url(fonts/Lato-Medium.ttf);font-display:swap}
@font-face{font-family:"Lato-Black";src:url(fonts/Lato-Black.ttf);font-display:swap}
@font-face{font-family:"OpenSans-Regular";src:url(fonts/OpenSans-Regular.ttf);font-display:swap}
@font-face{font-family:"OpenSans-Semibold";src:url(fonts/OpenSans-Semibold.ttf);font-display:swap}
*{box-sizing:border-box}
html,body{margin:0;padding:0}
body{font-family:"OpenSans-Regular","Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:#333;background:#fff;-webkit-text-size-adjust:100%;min-height:100vh;display:flex;flex-direction:column}
.nav{padding:20px 0}
.wrap{width:100%;max-width:1100px;margin:0 auto;padding:0 20px}
.brand{font-family:"Lato-Black","Segoe UI",Arial,sans-serif;font-weight:900;font-size:32px;letter-spacing:.5px;text-transform:uppercase;background:linear-gradient(90deg,#FE9F1C,#f86401);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;color:#FE9F1C}
.hero{flex:1;display:flex;align-items:center;padding:20px 0 60px}
.grid{display:flex;align-items:center;gap:40px}
.text{flex:1 1 55%}
.art{flex:1 1 45%;display:flex;justify-content:center}
.badge{width:64px;height:64px;border-radius:50%;display:flex;align-items:center;justify-content:center;margin-bottom:24px;background:linear-gradient(90deg,#FE9F1C,#f9dc38)}
.badge.info,.badge.wait{background:#fff3e0}
.badge svg{width:34px;height:34px;fill:none;stroke:#fff;stroke-width:2.4;stroke-linecap:round;stroke-linejoin:round}
.badge.info svg,.badge.wait svg{stroke:#f86401}
h1{font-family:"Lato-Light","Segoe UI",Arial,sans-serif;font-weight:300;font-size:44px;line-height:1.15;color:#000;margin:0 0 20px;max-width:560px}
p{font-size:18px;line-height:1.6;color:#666;margin:0 0 28px;max-width:520px}
.amounts{display:flex;gap:16px;flex-wrap:wrap;margin:0 0 32px}
.amount{flex:1 1 180px;background:#fcfcfc;border:1px solid #f1e4d2;border-radius:16px;padding:18px 20px;box-shadow:0 8px 24px rgba(254,159,28,.12)}
.label{display:block;font-size:14px;color:#999;text-transform:uppercase;letter-spacing:.6px;margin-bottom:6px}
.value{font-family:"Lato-Medium","Segoe UI",Arial,sans-serif;font-size:32px;color:#f86401}
.value small{font-size:16px;color:#999}
.button{display:inline-flex;align-items:center;gap:14px;background:linear-gradient(90deg,#FE9F1C,#f9dc38);color:#fff;font-family:"OpenSans-Semibold","Segoe UI",Arial,sans-serif;font-weight:600;font-size:17px;text-transform:uppercase;text-decoration:none;border-radius:50px;padding:6px 6px 6px 28px}
.button span{width:34px;height:34px;border-radius:50%;background:#fff;color:#f9a825;display:flex;align-items:center;justify-content:center;font-size:22px;line-height:1}
.button:focus-visible{outline:3px solid #f86401;outline-offset:3px}
button.button{border:0;cursor:pointer;line-height:inherit}
.art svg{width:100%;max-width:380px;height:auto}
footer{padding:24px 0;color:#999;font-size:14px;border-top:1px solid #f1f1f1}
@media (max-width:767px){
.brand{font-size:24px}
.grid{flex-direction:column;gap:10px;text-align:left}
.art{order:-1}
.art svg{max-width:200px}
h1{font-size:32px}
p{font-size:16px}
.hero{padding:10px 0 40px}
}
</style>
</head>
<body>
<header class="nav"><div class="wrap"><span class="brand">Millebytes.com</span></div></header>
<main class="hero"><div class="wrap grid">
<section class="text">
<div class="badge ' . $kind . '" aria-hidden="true"><svg viewBox="0 0 24 24">' . self::ICONS[$kind] . '</svg></div>
<h1>' . $h($title) . '</h1>
<p>' . $h($message) . '</p>
' . $actions . '
</section>
<div class="art" aria-hidden="true"><svg viewBox="0 0 400 320"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#FE9F1C"/><stop offset="1" stop-color="#f9dc38"/></linearGradient></defs><path d="M330 20 90 62C58 68 42 98 53 127l52 140c9 23 37 35 63 29l200-49c23-6 39-28 36-50l-17-136c-4-28-29-48-57-41Z" fill="url(#g)" opacity=".16"/><rect x="110" y="70" width="180" height="190" rx="18" fill="#fff" stroke="#f1e4d2" stroke-width="3"/><rect x="140" y="105" width="120" height="12" rx="6" fill="#FE9F1C" opacity=".8"/><rect x="140" y="135" width="95" height="10" rx="5" fill="#e6e6e6"/><rect x="140" y="160" width="110" height="10" rx="5" fill="#e6e6e6"/><rect x="140" y="185" width="80" height="10" rx="5" fill="#e6e6e6"/>' . ($check ? '<circle cx="290" cy="235" r="42" fill="url(#g)"/><path d="m272 236 12 12 22-24" fill="none" stroke="#fff" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"/>' : '') . '</svg></div>
</div></main>
<footer><div class="wrap">Club Millebytes &middot; Interactive Market Research</div></footer>
</body>
</html>';
    }

    /*
    |--------------------------------------------------------------------------
    | Interni
    |--------------------------------------------------------------------------
    */

    private static function unconfirmed($code): array
    {
        if ($code !== null) {
            self::log($code);
        }

        return ['state' => self::UNCONFIRMED, 'bytes' => null, 'balance' => null];
    }

    private static function seconds(array $config, string $name, int $default, int $max): int
    {
        $value = isset($config[$name]) ? (int) $config[$name] : $default;

        return $value >= 1 && $value <= $max ? $value : $default;
    }

    /** Solo un codice breve: mai URL, parametri, chiavi o risposte. */
    private static function log(string $code): void
    {
        @error_log('[millebytes-cint-bridge] ' . preg_replace('/[^a-z0-9_]/', '', $code));
    }
}
