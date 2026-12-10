<?php

namespace App\Http\Controllers;

use App\Services\CintExchange\WebhookMessageStore;
use App\Services\CintExchange\WebhookSignatureVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Ricezione webhook Feed di Cint Exchange (rotte api: niente sessione ne' CSRF,
 * l'autenticita' e' garantita dalla firma X-Lucid-Signature).
 *
 * Fase attuale: verifica + salvataggio del payload. Nessuna elaborazione di
 * sondaggi, quote o qualificazioni. Nei log mai payload, firme o chiavi.
 *
 * Risposte: 200 solo dopo salvataggio riuscito o duplicato gia' acquisito;
 * 401 firma non verificabile; 400 JSON non valido; 413 payload troppo grande;
 * 500 errore di salvataggio (Cint ritentera' la consegna).
 */
class CintExchangeWebhookController extends Controller
{
    const FEED_OPPORTUNITIES = 'opportunities';

    public function opportunities(Request $request, WebhookSignatureVerifier $verifier, WebhookMessageStore $store)
    {
        return $this->receive(self::FEED_OPPORTUNITIES, $request, $verifier, $store);
    }

    private function receive(string $feed, Request $request, WebhookSignatureVerifier $verifier, WebhookMessageStore $store)
    {
        $this->ensureMemory();

        $body = $request->getContent();
        $bytes = strlen($body);
        $maxBytes = (int) config('cint_exchange.webhook.max_payload_mb', 10) * 1024 * 1024;

        if ($bytes > $maxBytes) {
            $this->logRejected($feed, 'payload_too_large', $request, $bytes);

            return $this->reply(413, 'payload_too_large');
        }

        $signature = $verifier->verify($request->header(WebhookSignatureVerifier::HEADER), $body);
        if (!$signature['ok']) {
            $this->logRejected($feed, $signature['reason'], $request, $bytes, $signature);

            return $this->reply(401, 'invalid_signature');
        }

        $decoded = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            $this->logRejected($feed, 'invalid_json', $request, $bytes, $signature);

            return $this->reply(400, 'invalid_json');
        }
        $itemCount = $this->itemCount($decoded);
        unset($decoded);

        try {
            $saved = $store->store($feed, $body, $signature, $itemCount, $request->ip());
        } catch (\Throwable $e) {
            Log::error('Cint Exchange webhook: salvataggio non riuscito', [
                'feed'  => $feed,
                'bytes' => $bytes,
                'hash'  => substr(hash('sha256', $body), 0, 16),
                'error' => get_class($e),
                'code'  => $e->getCode(),
            ]);

            return $this->reply(500, 'storage_error');
        }

        Log::info('Cint Exchange webhook: messaggio acquisito', [
            'feed'   => $feed,
            'result' => $saved['result'],
            'id'     => $saved['id'],
            'bytes'  => $bytes,
            'items'  => $itemCount,
            'key_id' => $signature['key_id'],
        ]);

        return $this->reply(200, $saved['result']);
    }

    /** Lista di sondaggi o oggetto con una lista "surveys"; altrimenti non determinabile. */
    private function itemCount(array $decoded)
    {
        if ($decoded === [] || array_keys($decoded) === range(0, count($decoded) - 1)) {
            return count($decoded);
        }
        if (isset($decoded['surveys']) && is_array($decoded['surveys'])) {
            return count($decoded['surveys']);
        }
        if (isset($decoded['survey_id'])) {
            return 1;
        }

        return null;
    }

    /** Payload fino a ~10 MB: json_decode puo' richiedere molte volte la dimensione del body. */
    private function ensureMemory()
    {
        $limit = ini_get('memory_limit');
        if ($limit === '-1') {
            return;
        }

        $value = (int) $limit;
        $unit = strtolower(substr(trim($limit), -1));
        $bytes = $unit === 'g' ? $value * 1073741824 : ($unit === 'm' ? $value * 1048576 : ($unit === 'k' ? $value * 1024 : $value));

        if ($bytes < 512 * 1048576) {
            @ini_set('memory_limit', '512M');
        }
    }

    private function logRejected(string $feed, string $reason, Request $request, int $bytes, array $signature = null)
    {
        Log::warning('Cint Exchange webhook: richiesta rifiutata', [
            'feed'       => $feed,
            'reason'     => $reason,
            'bytes'      => $bytes,
            'timestamp'  => $signature['timestamp'] ?? null,
            'signatures' => $signature['signature_count'] ?? 0,
            'ip'         => $request->ip(),
        ]);
    }

    private function reply(int $status, string $result)
    {
        return response()->json(['status' => $result], $status);
    }
}
