<?php

namespace App\Services\CintExchange;

/**
 * Chiavi pubbliche ECDSA per verificare i webhook Feed di Cint Exchange.
 *
 * Fonte attuale: config('cint_exchange.webhook.public_keys'). Nella prossima fase
 * le chiavi arriveranno dalle API delle sottoscrizioni: bastera' alimentare
 * questa classe (stesso formato) senza toccare verifica o controller.
 *
 * L'header contiene un identificativo abbreviato della chiave ("primi caratteri
 * dell'ID restituito alla creazione della sottoscrizione"): il confronto e' per prefisso.
 */
class WebhookKeyRing
{
    /** Lunghezza minima dell'identificativo nell'header, per evitare prefissi ambigui. */
    const MIN_KEY_ID_LENGTH = 6;

    /** @var array [['id' => string, 'public_key' => string], ...] */
    private $keys;

    /** @var array cache delle chiavi OpenSSL gia' caricate */
    private $loaded = [];

    public function __construct(array $keys = null)
    {
        $this->keys = $keys !== null ? $keys : (array) config('cint_exchange.webhook.public_keys', []);
    }

    public function isEmpty(): bool
    {
        return count($this->keys) === 0;
    }

    /**
     * Chiave OpenSSL per l'identificativo dell'header, o null se sconosciuta/non valida.
     *
     * @return array|null ['id' => ID completo, 'key' => resource]
     */
    public function find(string $headerKeyId)
    {
        if (strlen($headerKeyId) < self::MIN_KEY_ID_LENGTH) {
            return null;
        }

        foreach ($this->keys as $entry) {
            $id = isset($entry['id']) ? (string) $entry['id'] : '';
            if ($id === '' || strpos($id, $headerKeyId) !== 0) {
                continue;
            }

            $key = $this->load($id, isset($entry['public_key']) ? (string) $entry['public_key'] : '');
            if ($key !== null) {
                return ['id' => $id, 'key' => $key];
            }
        }

        return null;
    }

    /** Accetta PEM oppure DER (SubjectPublicKeyInfo) in base64/base64url; solo chiavi EC. */
    private function load(string $id, string $material)
    {
        if (array_key_exists($id, $this->loaded)) {
            return $this->loaded[$id];
        }

        $material = trim($material);
        if ($material !== '' && strpos($material, '-----BEGIN') === false) {
            $der = base64_decode(strtr(preg_replace('/\s+/', '', $material), '-_', '+/'), true);
            $material = $der === false ? '' : "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        }

        $key = $material !== '' ? @openssl_pkey_get_public($material) : false;
        if ($key !== false) {
            $details = openssl_pkey_get_details($key);
            if (!$details || $details['type'] !== OPENSSL_KEYTYPE_EC) {
                $key = false;
            }
        }

        return $this->loaded[$id] = ($key === false ? null : $key);
    }
}
