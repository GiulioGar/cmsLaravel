<?php

namespace App\Http;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ponte pubblico per il webhook Feed Opportunities di Cint Exchange.
 *
 * Usato SOLO dallo script esterno cms_tr/webhook.php: Cint conosce l'URL di cms_tr, mai quello
 * del CMS. Il ponte non contiene logica: costruisce la richiesta interna e la passa al kernel
 * HTTP di Laravel, quindi firma, salvataggio, middleware e log restano quelli del webhook.
 *
 * - Solo POST (altrimenti 405, senza avviare il kernel).
 * - Path interno fisso: URI, query string e path info della richiesta esterna sono ignorati,
 *   quindi dal ponte non si raggiunge nessun'altra rotta.
 * - Body e header (X-Lucid-Signature, Content-Type, ...) passati invariati; nessun cookie.
 * - La rotta Laravel accetta solo richieste marcate dal ponte (middleware cint.bridge):
 *   l'attributo e' interno all'oggetto Request e non puo' essere impostato via HTTP.
 */
final class CintExchangeBridge
{
    const URI = '/api/cint-exchange/opportunities';
    const ATTRIBUTE = 'cint_exchange_bridge';

    /** Variabili della richiesta esterna che non devono influenzare il routing interno. */
    const DROPPED_SERVER_KEYS = [
        'REQUEST_URI', 'QUERY_STRING', 'PATH_INFO', 'ORIG_PATH_INFO', 'PATH_TRANSLATED',
        'SCRIPT_NAME', 'SCRIPT_FILENAME', 'PHP_SELF', 'ORIG_SCRIPT_NAME', 'HTTP_COOKIE',
        'HTTP_X_HTTP_METHOD_OVERRIDE', 'HTTP_X_ORIGINAL_URL', 'HTTP_X_REWRITE_URL',
    ];

    /**
     * Gestisce la richiesta corrente e invia la risposta.
     *
     * @param array|null  $server default $_SERVER
     * @param string|null $body   default php://input
     */
    public static function run(Application $app, array $server = null, string $body = null): Response
    {
        $server = $server !== null ? $server : $_SERVER;
        $method = strtoupper(isset($server['REQUEST_METHOD']) ? (string) $server['REQUEST_METHOD'] : '');

        if ($method !== 'POST') {
            $response = new JsonResponse(['status' => 'method_not_allowed'], 405, ['Allow' => 'POST']);
            $response->send();

            return $response;
        }

        $request = self::makeRequest($server, $body !== null ? $body : (string) file_get_contents('php://input'));

        $kernel = $app->make(Kernel::class);
        $response = $kernel->handle($request);
        $response->send();
        $kernel->terminate($request, $response);

        return $response;
    }

    /** Richiesta interna verso la sola rotta del webhook, con body e header originali. */
    public static function makeRequest(array $server, string $body): Request
    {
        foreach (self::DROPPED_SERVER_KEYS as $key) {
            unset($server[$key]);
        }

        $request = Request::create(self::URI, 'POST', [], [], [], $server, $body);
        $request->attributes->set(self::ATTRIBUTE, true);

        return $request;
    }
}
