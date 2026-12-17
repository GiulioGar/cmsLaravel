<?php

namespace App\Services\CintExchange;

/**
 * Identificativi degli inviti Cint Exchange da passare negli Entry Link.
 *
 * PID: pseudonimo stabile dell'iscritto, MB1_ + HMAC-SHA256(user_id) in esadecimale minuscolo (68 caratteri).
 *   - chiave dedicata CINT_EXCHANGE_PID_KEY (config cint_exchange.pid_key), diversa dalla Hash Key Cint;
 *   - user_id normalizzato in maiuscolo: t_user_info.user_id e' latin1_swedish_ci, dove 'ab1' e 'AB1' sono lo
 *     stesso iscritto; spazi e caratteri non ASCII stampabili sono rifiutati (con PAD SPACE 'AB1 ' = 'AB1');
 *   - non reversibile: si verifica con verifyPid(); non usa ne' scrive t_user_info.pid (token push).
 *   La chiave e' permanente: cambiarla cambia tutti i PID.
 *
 * MID: CX1_ + cint_exchange_invites.id in decimale (BIGINT UNSIGNED: fino a 20 cifre, oltre PHP_INT_MAX).
 *   L'ID resta sempre una stringa: nessuna conversione a int o float che perda precisione.
 *   Il MID non e' segreto ne' firmato: l'autenticita' dei redirect va verificata con la firma Cint.
 *
 * Entrambi rispettano il limite Cint di 128 caratteri e usano solo [A-Za-z0-9_].
 * La chiave resta nella proprieta' privata: mai argomento di metodo, mai nei messaggi, nascosta a var_dump.
 */
class CintInviteIdentity
{
    const PID_PREFIX = 'MB1_';
    const MID_PREFIX = 'CX1_';

    /** Limite Cint per PID e MID. */
    const MAX_LENGTH = 128;

    const PID_LENGTH = 68;            // 4 + 64 esadecimali
    const MIN_KEY_LENGTH = 32;
    const USER_ID_MAX_LENGTH = 10;    // t_user_info.user_id VARCHAR(10)

    /** BIGINT UNSIGNED massimo. */
    const MAX_INVITE_ID = '18446744073709551615';

    /** @var string|null */
    private $key;

    /**
     * La chiave del PID serve solo per pid()/verifyPid(): il MID funziona anche senza.
     *
     * @param string|null $pidKey null = config('cint_exchange.pid_key')
     */
    public function __construct(string $pidKey = null)
    {
        $key = $pidKey !== null ? $pidKey : config('cint_exchange.pid_key');
        $this->key = is_string($key) && $key !== '' ? $key : null;
    }

    /*
    |--------------------------------------------------------------------------
    | PID
    |--------------------------------------------------------------------------
    */

    /**
     * @throws \RuntimeException chiave mancante, troppo corta o uguale alla Hash Key
     * @throws \InvalidArgumentException user_id non valido
     */
    public function pid($userId): string
    {
        $this->assertKey();

        return self::PID_PREFIX . hash_hmac('sha256', self::normalizeUserId($userId), $this->key);
    }

    /** true se $pid e' il PID di $userId (confronto a tempo costante). Mai eccezioni per input non validi. */
    public function verifyPid($userId, $pid): bool
    {
        if (!self::isValidPid($pid)) {
            return false;
        }
        try {
            $expected = $this->pid($userId);
        } catch (\InvalidArgumentException $e) {
            return false;
        }

        return hash_equals($expected, $pid);
    }

    /** Solo il formato: MB1_ + 64 esadecimali minuscoli. */
    public static function isValidPid($pid): bool
    {
        return is_string($pid) && preg_match('/^MB1_[0-9a-f]{64}\z/', $pid) === 1;
    }

    /**
     * user_id come lo identifica MySQL: maiuscolo, 1-10 caratteri ASCII stampabili senza spazi.
     *
     * @throws \InvalidArgumentException
     */
    public static function normalizeUserId($userId): string
    {
        if (is_int($userId)) {
            $userId = (string) $userId;
        }
        if (!is_string($userId) || !preg_match('/^[\x21-\x7E]{1,' . self::USER_ID_MAX_LENGTH . '}\z/', $userId)) {
            throw new \InvalidArgumentException('user_id non valido per il PID.');
        }

        return strtoupper($userId);
    }

    /*
    |--------------------------------------------------------------------------
    | MID
    |--------------------------------------------------------------------------
    */

    /**
     * @param int|string $inviteId cint_exchange_invites.id (stringa per valori oltre PHP_INT_MAX)
     * @throws \InvalidArgumentException
     */
    public static function mid($inviteId): string
    {
        $id = self::normalizeInviteId($inviteId);
        if ($id === null) {
            throw new \InvalidArgumentException('ID invito non valido per il MID.');
        }

        return self::MID_PREFIX . $id;
    }

    /**
     * Inverso di mid(): l'ID dell'invito come stringa decimale, oppure null se il MID non e' valido
     * (prefisso diverso, zeri iniziali, segni, spazi, zero, oltre BIGINT UNSIGNED...).
     *
     * @return string|null
     */
    public static function inviteIdFromMid($mid)
    {
        if (!is_string($mid) || strlen($mid) > self::MAX_LENGTH || strncmp($mid, self::MID_PREFIX, strlen(self::MID_PREFIX)) !== 0) {
            return null;
        }

        return self::normalizeInviteId(substr($mid, strlen(self::MID_PREFIX)), true);
    }

    public static function isValidMid($mid): bool
    {
        return self::inviteIdFromMid($mid) !== null;
    }

    /**
     * ID invito canonico (stringa decimale da 1 a BIGINT UNSIGNED massimo) o null.
     * Accetta int positivi e stringhe di sole cifre senza zeri iniziali; mai float.
     */
    private static function normalizeInviteId($value, bool $stringOnly = false)
    {
        if (is_int($value) && !$stringOnly) {
            $value = $value > 0 ? (string) $value : '';
        }
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,19}\z/', $value)) {
            return null;
        }
        // confronto tra stringhe di pari lunghezza: niente aritmetica, niente perdita di precisione
        if (strlen($value) === strlen(self::MAX_INVITE_ID) && strcmp($value, self::MAX_INVITE_ID) > 0) {
            return null;
        }

        return $value;
    }

    /*
    |--------------------------------------------------------------------------
    | Interni
    |--------------------------------------------------------------------------
    */

    private function assertKey(): void
    {
        if ($this->key === null || trim($this->key) === '') {
            throw new \RuntimeException('Chiave PID Cint non configurata (CINT_EXCHANGE_PID_KEY).');
        }
        if (strlen($this->key) < self::MIN_KEY_LENGTH) {
            throw new \RuntimeException('Chiave PID Cint troppo corta: servono almeno ' . self::MIN_KEY_LENGTH . ' caratteri.');
        }
        $hashKey = config('cint_exchange.hash_key');
        if (is_string($hashKey) && $hashKey !== '' && hash_equals($hashKey, $this->key)) {
            throw new \RuntimeException('La chiave PID deve essere diversa dalla Hash Key Cint.');
        }
    }

    /** Nasconde la chiave a var_dump(), dump() e dd(). */
    public function __debugInfo()
    {
        return ['key' => $this->key === null ? null : '***'];
    }
}
