<?php

namespace App\Http\Controllers;

use App\Services\CintExchange\CintOutcomeService;
use App\Services\CintExchange\CintRewardService;
use App\Services\CintExchange\RedirectBridgeAuthenticator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Ponte dei redirect Cint: riceve dagli script pubblici su cint.millebytes.com, server to server,
 * l'URL originale del redirect e lo passa a CintOutcomeService (verifica, registrazione, accredito).
 * Nessuna logica di esito o accredito qui.
 *
 * Richiesta: POST HTTPS, body = URL del redirect cosi' come ricevuto, header di RedirectBridgeAuthenticator.
 * Risposta JSON essenziale, campo "status":
 *   credited (+ bytes, balance) | already_processed | no_incentive | review | blocked | error
 * Endpoint disattivato (404) senza CINT_EXCHANGE_REDIRECT_BRIDGE_KEY valida, per metodi diversi da POST
 * e per richieste non HTTPS. Nei log e nelle risposte mai URL, PID, user_id, firme o chiavi.
 */
class CintExchangeRedirectController extends Controller
{
    const LOG_CHANNEL = 'cint_exchange';
    const MAX_BODY_BYTES = 8192;

    const CREDITED = 'credited';
    const ALREADY_PROCESSED = 'already_processed';
    const NO_INCENTIVE = 'no_incentive';
    const REVIEW = 'review';
    const BLOCKED = 'blocked';
    const ERROR = 'error';

    public function receive(Request $request, RedirectBridgeAuthenticator $auth, CintOutcomeService $service)
    {
        if (!$auth->enabled() || !$request->isMethod('POST') || !$request->isSecure()) {
            abort(404);
        }

        $body = $request->getContent();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            $this->log('warning', 'Redirect bridge: richiesta rifiutata', ['reason' => 'payload_too_large', 'ip' => $request->ip()]);

            return $this->reply(413, self::ERROR);
        }

        $check = $auth->verify(
            $request->header(RedirectBridgeAuthenticator::HEADER_TIMESTAMP),
            $request->header(RedirectBridgeAuthenticator::HEADER_SIGNATURE),
            $body
        );
        if (!$check['ok']) {
            $this->log('warning', 'Redirect bridge: richiesta rifiutata', ['reason' => $check['reason'], 'ip' => $request->ip()]);

            return $this->reply(401, self::ERROR);
        }

        try {
            $result = $service->handleRedirect($body);
        } catch (\Throwable $e) {
            $this->log('error', 'Redirect bridge: elaborazione non riuscita', ['error' => get_class($e)]);

            return $this->reply(500, self::ERROR);
        }

        list($httpStatus, $status, $extra) = self::map($result);
        $this->log($status === self::ERROR ? 'warning' : 'info', 'Redirect bridge: redirect elaborato', [
            'status'         => $status,
            'outcome_status' => $result['status'],
            'reason'         => $result['reason'],
            'credit_result'  => $result['credit']['result'] ?? null,
            'invite_id'      => $result['invite_id'],
            'survey_id'      => $result['survey_id'],
            'outcome'        => $result['outcome'],
        ]);

        return $this->reply($httpStatus, $status, $extra);
    }

    /**
     * Risultato di CintOutcomeService -> [codice HTTP, status, campi aggiuntivi].
     */
    public static function map(array $r): array
    {
        switch ($r['status']) {
            case CintOutcomeService::STATUS_BLOCKED:
                return [200, self::BLOCKED, []];
            case CintOutcomeService::STATUS_CONFLICT:
                return [200, self::ALREADY_PROCESSED, []];
            case CintOutcomeService::STATUS_RECORDED:
            case CintOutcomeService::STATUS_DUPLICATE:
                break;
            case CintOutcomeService::STATUS_ERROR:
                return [503, self::ERROR, []];
            default:   // rejected, unrecognized
                return [422, self::ERROR, []];
        }

        $credit = $r['credit'];
        if ($credit === null) {
            // esito senza Bytes (screenout, quota piena, qualita', altro)
            return [200, $r['status'] === CintOutcomeService::STATUS_DUPLICATE ? self::ALREADY_PROCESSED : self::NO_INCENTIVE, []];
        }
        switch ($credit['result']) {
            case CintRewardService::RESULT_CREDITED:
                return [200, self::CREDITED, ['bytes' => (int) $credit['bytes'], 'balance' => (int) $credit['new_level']]];
            case CintRewardService::RESULT_ALREADY_CREDITED:
            case CintRewardService::RESULT_IN_PROGRESS:
                return [200, self::ALREADY_PROCESSED, []];
            case CintRewardService::RESULT_NEEDS_REVIEW:
                return [200, self::REVIEW, []];
            default:   // refused
                // incentivo configurato a 0. Incentivo mancante: CintRewardService lo porta a verifica (review)
                if ($credit['reason'] === 'incentive_zero') {
                    return [200, self::NO_INCENTIVE, []];
                }

                return [200, self::ERROR, []];
        }
    }

    private function reply(int $http, string $status, array $extra = [])
    {
        return response()->json(['status' => $status] + $extra, $http, ['Cache-Control' => 'no-store']);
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
