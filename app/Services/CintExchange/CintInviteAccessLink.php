<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\DB;

/**
 * Link pubblici individuali degli inviti Cint Exchange: https://cint.millebytes.com/start.php?token=...
 *
 * Token v1: "cxa1." . <id dell'invito> . "." . <firma>
 *   firma = Base64url senza padding di HMAC-SHA256(chiave, "cxa1|id|batch_id|survey_id|user_id|created_at")
 * - identifica un solo invito di cint_exchange_invites; contiene solo il suo ID (nessun user_id, email o altro dato
 *   personale). Batch, survey, utente e data di creazione entrano solo nella firma: un ID riassegnato a un altro
 *   invito (possibile con InnoDB dopo cancellazioni e riavvio) non rende valido il vecchio link;
 * - deterministico: stesso invito => stesso link a ogni esportazione, senza colonne o tabelle aggiuntive. I campi
 *   firmati non cambiano dopo la creazione; invio, esito e accredito non modificano il link;
 * - chiave dedicata CINT_EXCHANGE_ACCESS_LINK_KEY, mai la Hash Key Cint ne' le altre chiavi. Cambiarla invalida
 *   tutti i link emessi. La chiave non compare mai in eccezioni o dump.
 *
 * Solo lettura: nessuna scrittura su cint_exchange_invites, nessun cambio dello stato di invio.
 * La validazione non decide se l'invito e' ancora utilizzabile (inviato, gia' concluso...): lo fa chi la chiama.
 */
class CintInviteAccessLink
{
    const BASE_URL = 'https://cint.millebytes.com/start.php';
    const PARAM = 'token';
    const VERSION = 'cxa1';
    const MIN_KEY_LENGTH = 32;
    const SIGNATURE_LENGTH = 43;     // 32 byte in Base64url senza padding
    const MAX_TOKEN_LENGTH = 80;

    // motivi di rifiuto
    const R_MALFORMED = 'token_malformed';
    const R_NOT_FOUND = 'invite_not_found';
    const R_SIGNATURE = 'signature_invalid';

    /** Chiavi da cui la chiave dei link deve essere diversa. */
    const OTHER_KEYS = ['cint_exchange.hash_key', 'cint_exchange.pid_key', 'cint_exchange.redirect_bridge.key', 'cint_exchange.api_key'];

    /** @var string|null */
    private $key;
    /** @var string|null */
    private $connectionName;

    /**
     * @param string|null $key        null = config('cint_exchange.access_link_key')
     * @param string|null $connection connessione del database (null = predefinita)
     */
    public function __construct(string $key = null, string $connection = null)
    {
        $key = $key !== null ? $key : config('cint_exchange.access_link_key');
        $this->key = is_string($key) && $key !== '' ? $key : null;
        $this->connectionName = $connection;
    }

    /*
    |--------------------------------------------------------------------------
    | Generazione
    |--------------------------------------------------------------------------
    */

    /**
     * Link dell'invito.
     *
     * @param object|array $invite riga di cint_exchange_invites (id, batch_id, survey_id, user_id, created_at)
     * @throws \RuntimeException chiave mancante o non valida
     * @throws \InvalidArgumentException invito incompleto
     */
    public function url($invite): string
    {
        return self::BASE_URL . '?' . self::PARAM . '=' . $this->token($invite);
    }

    /** @see url() */
    public function token($invite): string
    {
        $this->assertKey();
        $f = self::fields($invite);
        if ($f === null) {
            throw new \InvalidArgumentException('Invito incompleto: servono id, batch_id, survey_id, user_id e created_at.');
        }

        return self::VERSION . '.' . $f['id'] . '.' . $this->signature($f);
    }

    /** Link dell'invito letto dal database; null se non esiste. */
    public function urlFor($inviteId)
    {
        $id = self::inviteId($inviteId);
        $row = $id === null ? null : $this->db()->table('cint_exchange_invites')->where('id', $id)->first(self::COLUMNS);

        return $row ? $this->url($row) : null;
    }

    /**
     * Link di piu' inviti con una sola query (per le esportazioni). Gli ID inesistenti non compaiono.
     *
     * @param array $inviteIds
     * @return array id (stringa) => link
     */
    public function urlsFor(array $inviteIds): array
    {
        $this->assertKey();
        $ids = [];
        foreach ($inviteIds as $raw) {
            $id = self::inviteId($raw);
            if ($id !== null) {
                $ids[$id] = true;
            }
        }
        $out = [];
        foreach (array_chunk(array_keys($ids), 1000) as $chunk) {
            foreach ($this->db()->table('cint_exchange_invites')->whereIn('id', array_map('strval', $chunk))->get(self::COLUMNS) as $row) {
                $out[(string) $row->id] = $this->url($row);
            }
        }
        $ordered = [];
        foreach (array_keys($ids) as $id) {
            if (isset($out[(string) $id])) {
                $ordered[(string) $id] = $out[(string) $id];
            }
        }

        return $ordered;
    }

    /*
    |--------------------------------------------------------------------------
    | Validazione (sola lettura)
    |--------------------------------------------------------------------------
    */

    /**
     * @param mixed $token valore del parametro token cosi' come ricevuto
     * @return array ok, reason, invite (riga di cint_exchange_invites, solo se ok)
     * @throws \RuntimeException chiave mancante o non valida
     */
    public function validate($token): array
    {
        $this->assertKey();
        $id = self::parse($token);
        if ($id === null) {
            return ['ok' => false, 'reason' => self::R_MALFORMED, 'invite' => null];
        }
        $row = $this->db()->table('cint_exchange_invites')->where('id', $id)->first();
        if (!$row) {
            return ['ok' => false, 'reason' => self::R_NOT_FOUND, 'invite' => null];
        }
        $f = self::fields($row);
        $expected = $f !== null ? self::VERSION . '.' . $f['id'] . '.' . $this->signature($f) : '';
        if ($f === null || !hash_equals($expected, $token)) {
            return ['ok' => false, 'reason' => self::R_SIGNATURE, 'invite' => null];
        }

        return ['ok' => true, 'reason' => null, 'invite' => $row];
    }

    /**
     * Valida un link completo: deve essere esattamente BASE_URL?token=<token>, senza altri parametri.
     */
    public function validateUrl($url): array
    {
        $prefix = self::BASE_URL . '?' . self::PARAM . '=';
        if (!is_string($url) || strncmp($url, $prefix, strlen($prefix)) !== 0) {
            $this->assertKey();

            return ['ok' => false, 'reason' => self::R_MALFORMED, 'invite' => null];
        }

        return $this->validate(substr($url, strlen($prefix)));
    }

    /**
     * ID dell'invito dal token (solo formato, firma NON verificata); null se il formato non e' valido.
     *
     * @return string|null
     */
    public static function parse($token)
    {
        if (!is_string($token) || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return null;
        }
        if (!preg_match('/^' . self::VERSION . '\.([1-9][0-9]{0,19})\.([A-Za-z0-9_-]{' . self::SIGNATURE_LENGTH . '})\z/', $token, $m)) {
            return null;
        }

        return self::inviteId($m[1]);
    }

    /*
    |--------------------------------------------------------------------------
    | Interni
    |--------------------------------------------------------------------------
    */

    const COLUMNS = ['id', 'batch_id', 'survey_id', 'user_id', 'created_at'];

    private function signature(array $f): string
    {
        $message = implode('|', [self::VERSION, $f['id'], $f['batch_id'], $f['survey_id'], $f['user_id'], $f['created_at']]);

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $message, $this->key, true)), '+/', '-_'), '=');
    }

    /** Campi firmati come stringhe canoniche; null se mancano o non sono validi. */
    private static function fields($invite)
    {
        $invite = is_object($invite) ? (array) $invite : $invite;
        if (!is_array($invite)) {
            return null;
        }
        foreach (self::COLUMNS as $c) {
            if (!isset($invite[$c]) || !is_scalar($invite[$c]) || is_bool($invite[$c])) {
                return null;
            }
        }
        $id = self::inviteId($invite['id']);
        $batch = (string) $invite['batch_id'];
        $survey = (string) $invite['survey_id'];
        $user = (string) $invite['user_id'];
        $created = (string) $invite['created_at'];
        if ($id === null || !preg_match('/^[1-9][0-9]*\z/', $batch) || !preg_match('/^[1-9][0-9]*\z/', $survey)
            || $user === '' || strpos($user, '|') !== false || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $created)) {
            return null;
        }

        return ['id' => $id, 'batch_id' => $batch, 'survey_id' => $survey, 'user_id' => $user, 'created_at' => $created];
    }

    /** ID come stringa decimale (BIGINT UNSIGNED, senza perdita di precisione); null se non valido. */
    private static function inviteId($value)
    {
        if (is_int($value)) {
            $value = $value > 0 ? (string) $value : '';
        }
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,19}\z/', $value)) {
            return null;
        }
        $max = CintInviteIdentity::MAX_INVITE_ID;
        if (strlen($value) === strlen($max) && strcmp($value, $max) > 0) {
            return null;
        }

        return $value;
    }

    private function assertKey(): void
    {
        if ($this->key === null || trim($this->key) !== $this->key || strlen($this->key) < self::MIN_KEY_LENGTH) {
            throw new \RuntimeException('Chiave dei link di accesso Cint non configurata o troppo corta (CINT_EXCHANGE_ACCESS_LINK_KEY, almeno '
                . self::MIN_KEY_LENGTH . ' caratteri).');
        }
        foreach (self::OTHER_KEYS as $other) {
            $value = config($other);
            if (is_string($value) && $value !== '' && hash_equals($value, $this->key)) {
                throw new \RuntimeException('La chiave dei link di accesso Cint deve essere diversa dalle altre chiavi Cint (' . $other . ').');
            }
        }
    }

    private function db()
    {
        return DB::connection($this->connectionName);
    }

    /** Nasconde la chiave a var_dump(), dump() e dd(). */
    public function __debugInfo()
    {
        return ['key' => $this->key === null ? null : '***'];
    }
}
