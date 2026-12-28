<?php

namespace App\Http\Controllers;

use App\Services\CintExchange\CintRespondentOutcomeService;
use App\Services\CintExchange\CintRespondentOutcomeStore;
use App\Services\CintExchange\RespondentOutcomeSignatureVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Ricezione del Feed Respondent Outcomes v2 di Cint Exchange, raggiungibile solo dal ponte cms_tr/webhook_outcomes.php.
 *
 * Firma verificata sul body grezzo, poi CintRespondentOutcomeStore: nessun accredito o storno, nessun esito scritto sugli
 * inviti, nessuna elaborazione delle verifiche programmate (processDueReviews non si richiama da qui).
 *
 * Risposte (FAQ Cint: ogni non-2xx viene ritentato fino a 24 ore; un messaggio mai consegnato fa CANCELLARE la
 * sottoscrizione):
 * - 200 solo quando ogni messaggio valido e' stato salvato o era gia' presente. I singoli messaggi malformati dentro un
 *   corpo riconosciuto non bloccano la consegna (un nuovo invio non li correggerebbe): restano a log come warning;
 * - 500 se anche un solo messaggio valido non e' stato salvato: al nuovo invio quelli gia' salvati sono duplicati;
 * - 401 firma non verificabile, 413 corpo troppo grande, 400 JSON non valido, 422 involucro non riconosciuto.
 * Nei log mai payload, firme, chiavi, PID o MID.
 */
class CintRespondentOutcomeWebhookController extends Controller
{
    const LOG_CHANNEL = 'cint_exchange';
    const MEMORY_LIMIT = 536870912;

    public function receive(Request $request, RespondentOutcomeSignatureVerifier $verifier, CintRespondentOutcomeStore $store)
    {
        $start = microtime(true);
        $this->ensureMemory();

        $body = $request->getContent();
        $context = ['bytes' => strlen($body), 'ip' => $request->ip()];
        $maxBytes = min((int) config('cint_exchange.respondent_outcomes.max_payload_mb', 10) * 1048576, CintRespondentOutcomeService::MAX_BODY_BYTES);
        if (strlen($body) > $maxBytes) {
            return $this->reject(413, 'payload_too_large', 'payload_too_large', $context);
        }

        $signature = $verifier->verify($request->header(RespondentOutcomeSignatureVerifier::HEADER), $body);
        $context += ['feed_ts' => $signature['timestamp'], 'key_id' => $signature['key_id'], 'key' => $signature['key_fingerprint']];
        if ($signature['ok'] !== true) {
            return $this->reject(401, 'invalid_signature', $signature['reason'], $context);
        }

        if (preg_match('/^\s*\[\s*\]\s*\z/', $body)) {
            return $this->accepted(['received' => 0, 'stored' => 0, 'duplicates' => 0, 'invalid' => 0], $context, $start);
        }

        try {
            $result = $store->storeBody($body);
        } catch (\Throwable $e) {
            return $this->reject(500, 'storage_error', 'exception', $context + ['error' => get_class($e)], 'error');
        }

        $counts = array_intersect_key($result, array_flip(['received', 'stored', 'duplicates', 'invalid']));
        if ($result['ok'] === true) {
            return $this->accepted($counts, $context + ['reviews' => $result['reviews']], $start);
        }
        if (in_array($result['reason'], ['json_invalid', 'body_size'], true)) {
            return $this->reject(400, 'invalid_json', $result['reason'], $context);
        }
        if (in_array($result['reason'], ['unsupported_payload', 'message_count'], true)) {
            return $this->reject(422, 'unsupported_payload', $result['reason'], $context + ['keys' => $result['keys']]);
        }

        return $this->reject(500, 'storage_error', (string) $result['reason'], $context + $counts + ['failed' => $result['failed']], 'error');
    }

    private function accepted(array $counts, array $context, float $start)
    {
        $this->log($counts['invalid'] > 0 ? 'warning' : 'info', 'Respondent Outcomes: messaggio elaborato',
            $counts + $context + ['ms' => (int) round((microtime(true) - $start) * 1000)]);

        return response()->json(['status' => 'ok'] + $counts);
    }

    private function reject(int $http, string $status, string $reason, array $context, string $level = 'warning')
    {
        $this->log($level, 'Respondent Outcomes: richiesta non accettata', ['http' => $http, 'reason' => $reason] + $context);

        return response()->json(['status' => $status], $http);
    }

    /** Un errore di log non deve mai cambiare la risposta a Cint. */
    private function log(string $level, string $message, array $context)
    {
        try {
            Log::channel(self::LOG_CHANNEL)->{$level}($message, $context);
        } catch (\Throwable $e) {
            // ignorato di proposito
        }
    }

    /** json_decode richiede circa 8-10 volte la dimensione del body. */
    private function ensureMemory()
    {
        $limit = trim((string) ini_get('memory_limit'));
        $units = ['k' => 1024, 'm' => 1048576, 'g' => 1073741824];
        $bytes = (int) $limit * ($units[strtolower(substr($limit, -1))] ?? 1);
        if ($bytes > 0 && $bytes < self::MEMORY_LIMIT) {
            @ini_set('memory_limit', (string) self::MEMORY_LIMIT);
        }
    }
}
