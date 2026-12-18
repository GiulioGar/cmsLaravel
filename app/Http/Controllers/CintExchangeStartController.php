<?php

namespace App\Http\Controllers;

use App\Services\CintExchange\CintInviteStartService;
use App\Services\CintExchange\RedirectBridgeAuthenticator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Accesso al sondaggio da start.php su cint.millebytes.com, server to server. Nessuna logica qui: verifiche e
 * Entry Link sono di CintInviteStartService.
 *
 * Richiesta: POST HTTPS, body JSON {"action":"check"|"start","token":"<token dell'invito>"}, header di
 * RedirectBridgeAuthenticator con l'operazione "start" (stessa chiave del ponte, firma distinta: una firma
 * dei redirect non vale qui e viceversa).
 *   check: sola lettura, nessuna chiamata a Cint (la pagina mostra il pulsante)
 *   start: dopo il click; con "redirect" restituisce anche l'Entry Link individuale firmato (url)
 * Risposta JSON: status = ready | redirect (+ url) | blocked | invalid | expired | used | unavailable | error.
 * 404 senza chiave del ponte valida, per metodi diversi da POST e senza HTTPS. Nei log e nelle risposte
 * mai token, Entry Link, PID, user_id, email, firme o chiavi.
 */
class CintExchangeStartController extends Controller
{
    const LOG_CHANNEL = 'cint_exchange';
    const MAX_BODY_BYTES = 1024;
    const ACTIONS = ['check', 'start'];

    public function receive(Request $request, RedirectBridgeAuthenticator $auth, CintInviteStartService $service)
    {
        if (!$auth->enabled() || !$request->isMethod('POST') || !$request->isSecure()) {
            abort(404);
        }

        $body = $request->getContent();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            $this->log('warning', 'Start bridge: richiesta rifiutata', ['reason' => 'payload_too_large', 'ip' => $request->ip()]);

            return $this->reply(413, CintInviteStartService::ERROR);
        }
        $check = $auth->verify(
            $request->header(RedirectBridgeAuthenticator::HEADER_TIMESTAMP),
            $request->header(RedirectBridgeAuthenticator::HEADER_SIGNATURE),
            $body,
            null,
            RedirectBridgeAuthenticator::OP_START
        );
        if (!$check['ok']) {
            $this->log('warning', 'Start bridge: richiesta rifiutata', ['reason' => $check['reason'], 'ip' => $request->ip()]);

            return $this->reply(401, CintInviteStartService::ERROR);
        }

        $data = json_decode($body, true);
        $action = is_array($data) && isset($data['action']) && is_string($data['action']) ? $data['action'] : null;
        if (!in_array($action, self::ACTIONS, true) || !array_key_exists('token', $data) || count($data) !== 2) {
            $this->log('warning', 'Start bridge: richiesta rifiutata', ['reason' => 'body_invalid']);

            return $this->reply(422, CintInviteStartService::ERROR);
        }

        $result = $action === 'start' ? $service->start($data['token']) : $service->check($data['token']);

        $this->log($result['status'] === CintInviteStartService::ERROR ? 'warning' : 'info', 'Start bridge: richiesta elaborata', [
            'action'    => $action,
            'status'    => $result['status'],
            'reason'    => $result['reason'],
            'invite_id' => $result['invite_id'],
            'survey_id' => $result['survey_id'],
        ]);

        if ($result['status'] === CintInviteStartService::REDIRECT) {
            return $this->reply(200, $result['status'], ['url' => $result['url']]);
        }

        return $this->reply($result['status'] === CintInviteStartService::ERROR ? 503 : 200, $result['status']);
    }

    private function reply(int $http, string $status, array $extra = [])
    {
        return response()->json(['status' => $status] + $extra, $http, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }

    /** Un errore di log non deve mai cambiare la risposta. */
    private function log(string $level, string $message, array $context)
    {
        try {
            Log::channel(self::LOG_CHANNEL)->{$level}($message, $context);
        } catch (\Throwable $e) {
            // ignorato di proposito
        }
    }
}
