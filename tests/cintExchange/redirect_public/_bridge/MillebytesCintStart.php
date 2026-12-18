<?php

require_once __DIR__ . '/MillebytesCintBridge.php';

/**
 * start.php su cint.millebytes.com: accesso al sondaggio dal link individuale dell'invito
 * (https://cint.millebytes.com/start.php?token=...). PHP 7.4, nessun database, nessuna credenziale propria:
 * riusa la configurazione protetta del ponte (MillebytesCintBridge::loadConfig) e la sua chiave, con la
 * firma distinta "v1-start" verso POST /api/cint-exchange/start del CMS.
 *
 * Due passi, perche' i filtri antispam che aprono i link delle email non avviino sessioni Cint:
 *   GET  ?token=...  -> "check" (sola lettura sul CMS, nessuna chiamata a Cint): pulsante "Partecipa al sondaggio"
 *                       oppure il messaggio di invito non valido / scaduto / gia' utilizzato / non disponibile
 *   POST token=...   -> "start" (solo dal pulsante): con "redirect" e un Entry Link Cint valido, 303 verso Cint;
 *                       altrimenti il messaggio corrispondente
 * Ogni altro metodo (HEAD, OPTIONS...) non contatta il CMS. Bloccato, risposta inattesa, errore di rete:
 * "errore temporaneo". Il token appare solo nel campo nascosto del modulo; log con soli codici brevi.
 */
final class MillebytesCintStart
{
    const STATES = ['ready', 'redirect', 'blocked', 'invalid', 'expired', 'used', 'unavailable', 'error'];
    const TOKEN_PATTERN = '/^cxa1\.[1-9][0-9]{0,19}\.[A-Za-z0-9_-]{43}\z/';
    const ENTRY_HOSTS = ['www.samplicio.us', 'samplicio.us'];
    const ENTRY_PATH = '/s/default.aspx';
    const MAX_ENTRY_LINK = 1999;
    const MAX_RESPONSE_BYTES = 8192;
    const FORM_ACTION = 'start.php';

    /** Elabora la richiesta corrente: redirect 303 verso Cint oppure la pagina. */
    public static function run(): void
    {
        $result = self::handle($_SERVER, $_GET, $_POST, MillebytesCintBridge::loadConfig());

        if ($result['state'] === 'redirect' && !headers_sent()) {
            header('Cache-Control: no-store, max-age=0');
            header('Referrer-Policy: no-referrer');
            header('Location: ' . $result['url'], true, 303);

            return;
        }
        if ($result['state'] === 'redirect') {
            $result = self::state('error', 'headers_sent');
        }
        MillebytesCintBridge::headers("'self'");
        echo self::render($result);
    }

    /**
     * @param array         $server    $_SERVER
     * @param array         $query     $_GET
     * @param array         $post      $_POST
     * @param array|null    $config    configurazione del ponte (null = mancante)
     * @param callable|null $transport come MillebytesCintBridge::send
     * @return array state, url (solo redirect), token (solo ready, per il modulo)
     */
    public static function handle(array $server, array $query, array $post, $config, callable $transport = null, int $now = null): array
    {
        $method = isset($server['REQUEST_METHOD']) ? strtoupper((string) $server['REQUEST_METHOD']) : '';
        if ($method === 'GET') {
            $action = 'check';
            $token = isset($query['token']) ? $query['token'] : null;
        } elseif ($method === 'POST') {
            $action = 'start';
            $token = isset($post['token']) ? $post['token'] : null;
        } else {
            return self::state('invalid', null);   // anteprime e simili: nessun contatto con il CMS
        }
        if (!is_string($token) || !preg_match(self::TOKEN_PATTERN, $token)) {
            return self::state('invalid', 'token_format');
        }
        if (!MillebytesCintBridge::validConfig($config) || MillebytesCintBridge::startEndpoint($config) === null) {
            return self::state('error', 'config_missing');
        }

        $body = json_encode(['action' => $action, 'token' => $token], JSON_UNESCAPED_SLASHES);
        $options = MillebytesCintBridge::curlOptions($config, $body, $now !== null ? $now : time(), MillebytesCintBridge::OP_START);
        $transport = $transport ?: ['MillebytesCintBridge', 'curlTransport'];
        try {
            $response = call_user_func($transport, $options);
        } catch (\Throwable $e) {
            return self::state('error', 'transport_exception');
        }
        if (!is_array($response) || !empty($response['error'])) {
            return self::state('error', 'network_error');
        }

        $r = self::parse($action, (int) ($response['http'] ?? 0), $response['body'] ?? null);
        if ($r['state'] === 'ready') {
            $r['token'] = $token;
        }

        return $r;
    }

    /**
     * Risposta del CMS -> stato. "ready" solo per check, "redirect" solo per start e con un Entry Link Cint valido;
     * tutto il resto e' "error".
     */
    public static function parse(string $action, int $http, $body): array
    {
        if (!is_string($body) || $body === '' || strlen($body) > self::MAX_RESPONSE_BYTES) {
            return self::state('error', 'response_invalid');
        }
        $data = json_decode($body, true);
        $status = is_array($data) && isset($data['status']) && is_string($data['status']) ? $data['status'] : null;
        if (!in_array($status, self::STATES, true)) {
            return self::state('error', 'response_invalid');
        }
        if ($http !== 200 || $status === 'error') {
            return self::state('error', $http === 200 ? 'cms_error' : 'http_' . $http);
        }
        if ($status === 'blocked') {
            return self::state('error', 'access_blocked');
        }
        if ($status === 'ready' && $action !== 'check') {
            return self::state('error', 'response_unexpected');
        }
        if ($status === 'redirect') {
            $url = isset($data['url']) ? $data['url'] : null;
            if ($action !== 'start' || !self::validEntryLink($url)) {
                return self::state('error', 'entry_link_invalid');
            }

            return ['state' => 'redirect', 'url' => $url, 'token' => null];
        }

        return self::state($status, null);
    }

    /** Solo https://www.samplicio.us/s/default.aspx?..., ASCII stampabile, al massimo 1999 caratteri. */
    public static function validEntryLink($url): bool
    {
        if (!is_string($url) || strlen($url) > self::MAX_ENTRY_LINK || !preg_match('/^[\x21-\x7E]+\z/', $url)) {
            return false;
        }
        $p = parse_url($url);

        return is_array($p) && ($p['scheme'] ?? '') === 'https' && in_array(strtolower($p['host'] ?? ''), self::ENTRY_HOSTS, true)
            && !isset($p['port']) && !isset($p['user']) && !isset($p['pass']) && !isset($p['fragment'])
            && ($p['path'] ?? '') === self::ENTRY_PATH && !empty($p['query']);
    }

    /*
    |--------------------------------------------------------------------------
    | Pagina
    |--------------------------------------------------------------------------
    */

    /** [titolo, messaggio, tipo di icona] per stato. */
    public static function texts(string $state): array
    {
        switch ($state) {
            case 'ready':
                return ['Un nuovo sondaggio ti aspetta', 'Grazie per la tua disponibilità. Quando sei pronto, premi il pulsante: il sondaggio si aprirà in questa pagina.', 'go'];
            case 'invalid':
                return ['Invito non valido', 'Il link che hai aperto non è valido o è incompleto. Controlla di averlo copiato per intero: altre occasioni ti aspettano nella Dashboard.', 'info'];
            case 'expired':
                return ['Invito scaduto', 'Questo invito non è più valido. Altre occasioni per partecipare ti aspettano nella Dashboard.', 'wait'];
            case 'used':
                return ['Invito già utilizzato', 'Hai già partecipato a questo sondaggio e il risultato è stato registrato. Trovi la situazione aggiornata dei tuoi Bytes nella Dashboard.', 'info'];
            case 'unavailable':
                return ['Sondaggio non disponibile', 'Questo sondaggio non è più disponibile: potrebbe essere stato chiuso o aver raggiunto i partecipanti richiesti. Altre occasioni ti aspettano nella Dashboard.', 'info'];
            default:
                return ['Errore temporaneo', 'Al momento non è possibile avviare il sondaggio. Riprova tra qualche minuto aprendo di nuovo il link dell\'invito.', 'wait'];
        }
    }

    public static function render(array $result): string
    {
        list($title, $message, $kind) = self::texts($result['state']);
        if ($result['state'] === 'ready' && is_string($result['token'] ?? null) && preg_match(self::TOKEN_PATTERN, $result['token'])) {
            $actions = '<form method="post" action="' . self::FORM_ACTION . '">'
                . '<input type="hidden" name="token" value="' . htmlspecialchars($result['token'], ENT_QUOTES, 'UTF-8') . '">'
                . '<button class="button" type="submit">Partecipa al sondaggio <span aria-hidden="true">&rsaquo;</span></button>'
                . '</form>';
        } else {
            $actions = MillebytesCintBridge::dashboardButton();
        }

        return MillebytesCintBridge::page($title, $message, $kind, $actions);
    }

    /*
    |--------------------------------------------------------------------------
    | Interni
    |--------------------------------------------------------------------------
    */

    private static function state(string $state, $code): array
    {
        if ($code !== null) {
            @error_log('[millebytes-cint-start] ' . preg_replace('/[^a-z0-9_]/', '', $code));
        }

        return ['state' => $state, 'url' => null, 'token' => null];
    }
}
