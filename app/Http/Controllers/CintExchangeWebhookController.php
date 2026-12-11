<?php

namespace App\Http\Controllers;

use App\Services\CintExchange\OpportunityStore;
use App\Services\CintExchange\WebhookSignatureVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Ricezione webhook Feed Opportunities di Cint Exchange (rotte api: niente sessione ne' CSRF,
 * l'autenticita' e' garantita dalla firma X-Lucid-Signature).
 *
 * Flusso sincrono e senza archivio: verifica firma -> decodifica -> upsert dello stato corrente
 * dei sondaggi (OpportunityStore) -> 200. Nei log mai payload, firme o chiavi.
 *
 * Risposte: 200 solo dopo il commit; 401 firma non verificabile; 400 JSON non valido;
 * 422 involucro non riconosciuto; 413 payload troppo grande; 500 errore di salvataggio.
 */
class CintExchangeWebhookController extends Controller
{
    const LOG_CHANNEL = 'cint_exchange';

    public function opportunities(Request $request, WebhookSignatureVerifier $verifier, OpportunityStore $store)
    {
        $this->ensureMemory();

        $body = $request->getContent();
        $bytes = strlen($body);
        $maxBytes = (int) config('cint_exchange.webhook.max_payload_mb', 10) * 1024 * 1024;

        if ($bytes > $maxBytes) {
            $this->rejected('payload_too_large', $request, $bytes);

            return $this->reply(413, ['status' => 'payload_too_large']);
        }

        $signature = $verifier->verify($request->header(WebhookSignatureVerifier::HEADER), $body);
        if (!$signature['ok']) {
            $this->rejected($signature['reason'], $request, $bytes, $signature);

            return $this->reply(401, ['status' => 'invalid_signature']);
        }

        $decoded = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);
        unset($body);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            $this->rejected('invalid_json', $request, $bytes, $signature);

            return $this->reply(400, ['status' => 'invalid_json']);
        }

        $surveys = OpportunityStore::extractSurveys($decoded);
        if ($surveys === null) {
            // solo i nomi delle chiavi di primo livello, per capire l'involucro (mai i valori)
            $this->rejected('unsupported_payload', $request, $bytes, $signature, [
                'keys' => array_slice(array_map('strval', array_keys($decoded)), 0, 10),
            ]);

            return $this->reply(422, ['status' => 'unsupported_payload']);
        }
        unset($decoded);

        try {
            $result = $store->store($surveys, $signature['timestamp']);
        } catch (\Throwable $e) {
            $this->log('error', 'Opportunities: salvataggio non riuscito', [
                'bytes'   => $bytes,
                'surveys' => count($surveys),
                'error'   => get_class($e),
                'code'    => $e->getCode(),
            ]);

            return $this->reply(500, ['status' => 'storage_error']);
        }

        $context = $result + ['bytes' => $bytes, 'feed_ts' => $signature['timestamp'], 'key_id' => $signature['key_id'], 'key' => $signature['key_fingerprint']];
        if ($result['invalid'] > 0 || $result['stale'] > 0) {
            $this->log('warning', 'Opportunities: messaggio applicato con scarti', $context);
        } else {
            $this->log('info', 'Opportunities: messaggio applicato', $context);
        }

        return $this->reply(200, ['status' => 'ok'] + $result);
    }

    /** Payload di alcuni MB: json_decode richiede ~8-10 volte la dimensione del body. */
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

    private function rejected(string $reason, Request $request, int $bytes, array $signature = null, array $extra = [])
    {
        $this->log('warning', 'Opportunities: richiesta rifiutata', [
            'reason'     => $reason,
            'bytes'      => $bytes,
            'feed_ts'    => $signature['timestamp'] ?? null,
            'signatures' => $signature['signature_count'] ?? 0,
            'ip'         => $request->ip(),
        ] + $extra);
    }

    /** Un errore di log (file non scrivibile, disco pieno) non deve mai cambiare la risposta a Cint. */
    private function log(string $level, string $message, array $context)
    {
        try {
            Log::channel(self::LOG_CHANNEL)->{$level}($message, $context);
        } catch (\Throwable $e) {
            // ignorato di proposito
        }
    }

    private function reply(int $status, array $data)
    {
        return response()->json($data, $status);
    }
}
