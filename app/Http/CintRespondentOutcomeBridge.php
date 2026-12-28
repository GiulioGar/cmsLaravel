<?php

namespace App\Http;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ponte pubblico per il webhook Feed Respondent Outcomes v2, usato SOLO da cms_tr/webhook_outcomes.php.
 * Stesse regole di CintExchangeBridge (solo POST, path interno fisso, nessun cookie, body e firma invariati, attributo
 * interno richiesto dal middleware cint.bridge), ma script, URL e rotta distinti: da un ponte non si raggiunge l'altro webhook.
 */
final class CintRespondentOutcomeBridge
{
    const URI = '/api/cint-exchange/respondent-outcomes';

    /**
     * @param array|null  $server default $_SERVER
     * @param string|null $body   default php://input
     */
    public static function run(Application $app, array $server = null, string $body = null): Response
    {
        $server = $server !== null ? $server : $_SERVER;
        if (strtoupper((string) ($server['REQUEST_METHOD'] ?? '')) !== 'POST') {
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

    public static function makeRequest(array $server, string $body): Request
    {
        $server = array_diff_key($server, array_flip(CintExchangeBridge::DROPPED_SERVER_KEYS));
        $request = Request::create(self::URI, 'POST', [], [], [], $server, $body);
        $request->attributes->set(CintExchangeBridge::ATTRIBUTE, true);

        return $request;
    }
}
