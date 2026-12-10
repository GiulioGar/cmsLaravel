<?php

namespace App\Services\CintExchange;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Salvataggio atomico dei messaggi webhook verificati.
 *
 * L'insert e' arbitrato dal vincolo unico cx_webhook_dedup: con consegne concorrenti
 * una sola riga vince, le altre vengono riconosciute come duplicate (delivery_count + 1).
 * Un errore di unicita' che non corrisponde a una riga esistente viene rilanciato:
 * nessuna risposta 2xx senza un dato realmente acquisito.
 */
class WebhookMessageStore
{
    const TABLE = 'cint_exchange_webhook_messages';

    const STORED = 'stored';
    const DUPLICATE = 'duplicate';

    /** @var string|null */
    private $connection;

    public function __construct(string $connection = null)
    {
        $this->connection = $connection;
    }

    /**
     * @param array $signature risultato di WebhookSignatureVerifier::verify (ok = true)
     * @return array ['result' => stored|duplicate, 'id' => int]
     * @throws \Throwable su qualunque errore di persistenza
     */
    public function store(string $feedType, string $body, array $signature, int $itemCount = null, string $remoteIp = null): array
    {
        $hash = hash('sha256', $body);
        $now = now();

        try {
            $id = $this->db()->table(self::TABLE)->insertGetId([
                'feed_type'           => $feedType,
                'payload_hash'        => $hash,
                'signature_timestamp' => $signature['timestamp'],
                'signature_version'   => $signature['version'],
                'signature_key_id'    => $signature['key_id'],
                'signature_count'     => min(255, (int) $signature['signature_count']),
                'payload'             => $body,
                'payload_bytes'       => strlen($body),
                'item_count'          => $itemCount,
                'status'              => 'received',
                'delivery_count'      => 1,
                'remote_ip'           => $remoteIp,
                'received_at'         => $now,
                'last_received_at'    => $now,
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);

            return ['result' => self::STORED, 'id' => (int) $id];
        } catch (QueryException $e) {
            if (!$this->isIntegrityViolation($e)) {
                throw $e;
            }

            $existing = $this->db()->table(self::TABLE)
                ->where('feed_type', $feedType)
                ->where('signature_timestamp', $signature['timestamp'])
                ->where('payload_hash', $hash)
                ->value('id');

            if (!$existing) {
                throw $e; // vincolo violato ma nessun duplicato reale: errore vero
            }

            $this->db()->table(self::TABLE)->where('id', $existing)->update([
                'delivery_count'   => DB::raw('delivery_count + 1'),
                'last_received_at' => $now,
                'updated_at'       => $now,
            ]);

            return ['result' => self::DUPLICATE, 'id' => (int) $existing];
        }
    }

    private function isIntegrityViolation(QueryException $e): bool
    {
        $info = $e->errorInfo;

        return is_array($info) && isset($info[0]) && $info[0] === '23000';
    }

    private function db()
    {
        return DB::connection($this->connection);
    }
}
