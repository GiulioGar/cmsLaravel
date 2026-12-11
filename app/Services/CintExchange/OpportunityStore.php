<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\DB;

/**
 * Stato corrente delle opportunita' Cint Exchange: una riga per survey_id.
 *
 * - Upsert (INSERT ... ON DUPLICATE KEY UPDATE) a blocchi, tutto il messaggio in una transazione:
 *   o il messaggio e' applicato per intero o per niente (il webhook risponde 2xx solo dopo il commit).
 * - Ordine: ogni colonna si aggiorna solo se il feed_timestamp del messaggio e' >= quello salvato.
 *   Un retry (stesso timestamp) riscrive gli stessi valori; un messaggio piu' vecchio non ha effetto.
 *   Il confronto avviene dentro l'upsert sulla riga bloccata: corretto anche con consegne concorrenti.
 * - Nessun payload archiviato: si conserva solo l'oggetto sondaggio corrente (quote/qualificazioni incluse).
 */
class OpportunityStore
{
    const TABLE = 'cint_exchange_surveys';

    /** Dimensione massima di un blocco: ben sotto max_allowed_packet anche di un MySQL con 1 MB. */
    const CHUNK_BYTES = 524288;
    const CHUNK_ROWS = 200;

    /** Colonne aggiornate (in quest'ordine) quando il messaggio e' piu' recente o uguale. */
    const UPDATE_COLUMNS = [
        'survey_name', 'account_name', 'country_language', 'study_type', 'is_live', 'message_reason',
        'revenue_per_interview', 'currency_code', 'bid_length_of_interview', 'bid_incidence',
        'total_remaining', 'data', 'updated_at',
    ];

    /** @var string|null */
    private $connection;

    public function __construct(string $connection = null)
    {
        $this->connection = $connection;
    }

    /**
     * Lista dei sondaggi contenuti nel payload decodificato. L'involucro della callback non e'
     * documentato: accetta una lista, un oggetto con "opportunities"/"surveys" o un singolo sondaggio.
     *
     * @return array|null null se la forma non e' riconosciuta
     */
    public static function extractSurveys(array $decoded)
    {
        if ($decoded === [] || array_keys($decoded) === range(0, count($decoded) - 1)) {
            return $decoded;
        }
        foreach (['opportunities', 'surveys'] as $key) {
            if (isset($decoded[$key]) && is_array($decoded[$key])) {
                return array_values($decoded[$key]);
            }
        }
        if (isset($decoded['survey_id'])) {
            return [$decoded];
        }

        return null;
    }

    /**
     * @param array $surveys        oggetti sondaggio del messaggio
     * @param int   $feedTimestamp  "t:" della firma verificata
     * @return array received, applied, stale, invalid
     * @throws \Throwable su qualunque errore di persistenza (nessuna modifica applicata)
     */
    public function store(array $surveys, int $feedTimestamp): array
    {
        $now = now()->toDateTimeString();
        $rows = [];
        $invalid = 0;

        foreach ($surveys as $survey) {
            $row = is_array($survey) ? $this->row($survey, $feedTimestamp, $now) : null;
            if ($row === null) {
                $invalid++;
                continue;
            }
            $rows[$row['survey_id']] = $row; // survey_id ripetuto nello stesso messaggio: vale l'ultimo
        }
        ksort($rows); // ordine di lock costante tra messaggi concorrenti (niente deadlock incrociati)

        $stale = 0;
        if ($rows) {
            $db = $this->db();
            $update = $this->updateExpressions();

            $db->transaction(function () use ($db, $rows, $feedTimestamp, $update, &$stale) {
                $stale = 0;
                foreach ($this->chunks($rows) as $chunk) {
                    $stale += $db->table(self::TABLE)
                        ->whereIn('survey_id', array_keys($chunk))
                        ->where('feed_timestamp', '>', $feedTimestamp)
                        ->count();
                    $db->table(self::TABLE)->upsert(array_values($chunk), ['survey_id'], $update);
                }
            }, 3); // ritenta in caso di deadlock
        }

        return [
            'received' => count($surveys),
            'applied'  => count($rows) - $stale,
            'stale'    => $stale,
            'invalid'  => $invalid,
        ];
    }

    private function updateExpressions(): array
    {
        $newer = 'VALUES(`feed_timestamp`) >= `feed_timestamp`';
        $update = [];
        foreach (self::UPDATE_COLUMNS as $column) {
            $update[$column] = DB::raw('IF(' . $newer . ', VALUES(`' . $column . '`), `' . $column . '`)');
        }
        // per ultimo: le espressioni sopra devono confrontare il timestamp ancora salvato
        $update['feed_timestamp'] = DB::raw('GREATEST(`feed_timestamp`, VALUES(`feed_timestamp`))');

        return $update;
    }

    /** @return array|null riga della tabella, o null se il sondaggio non ha un survey_id valido */
    private function row(array $survey, int $feedTimestamp, string $now)
    {
        $id = isset($survey['survey_id']) ? $survey['survey_id'] : null;
        if (!(is_int($id) || (is_string($id) && ctype_digit($id))) || (int) $id <= 0) {
            return null;
        }

        $data = json_encode($survey, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($data === false) {
            return null;
        }

        $rpi = isset($survey['revenue_per_interview']) ? $survey['revenue_per_interview'] : null;
        $rpiValue = is_array($rpi) ? (isset($rpi['value']) ? $rpi['value'] : null) : $rpi;
        $currency = is_array($rpi) && isset($rpi['currency_code']) ? $this->text($rpi['currency_code'], 3) : null;

        return [
            'survey_id'               => (int) $id,
            'survey_name'             => $this->text($survey['survey_name'] ?? null, 255),
            'account_name'            => $this->text($survey['account_name'] ?? null, 255),
            'country_language'        => $this->text($survey['country_language'] ?? null, 16),
            'study_type'              => $this->text($survey['study_type'] ?? null, 32),
            'is_live'                 => !empty($survey['is_live']) ? 1 : 0,
            'message_reason'          => $this->text($survey['message_reason'] ?? null, 32),
            'revenue_per_interview'   => $this->decimal($rpiValue, 99999999.99),
            'currency_code'           => $currency,
            'bid_length_of_interview' => $this->decimal($survey['bid_length_of_interview'] ?? null, 999999.99),
            'bid_incidence'           => $this->decimal($survey['bid_incidence'] ?? null, 999999.99),
            'total_remaining'         => $this->integer($survey['total_remaining'] ?? null),
            'data'                    => $data,
            'feed_timestamp'          => $feedTimestamp,
            'created_at'              => $now,
            'updated_at'              => $now,
        ];
    }

    /** Blocchi limitati per numero di righe e per byte (il JSON del sondaggio domina la dimensione). */
    private function chunks(array $rows): array
    {
        $chunks = [];
        $current = [];
        $bytes = 0;

        foreach ($rows as $id => $row) {
            $size = strlen($row['data']) + 512;
            if ($current && ($bytes + $size > self::CHUNK_BYTES || count($current) >= self::CHUNK_ROWS)) {
                $chunks[] = $current;
                $current = [];
                $bytes = 0;
            }
            $current[$id] = $row;
            $bytes += $size;
        }
        if ($current) {
            $chunks[] = $current;
        }

        return $chunks;
    }

    private function text($value, int $max)
    {
        if (!is_scalar($value) || is_bool($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function decimal($value, float $max)
    {
        if (!is_numeric($value)) {
            return null;
        }
        $value = round((float) $value, 2);

        return abs($value) > $max ? null : $value;
    }

    private function integer($value)
    {
        if (!is_numeric($value)) {
            return null;
        }
        $value = (float) $value;

        return abs($value) > 2147483647 ? null : (int) $value;
    }

    private function db()
    {
        return DB::connection($this->connection);
    }
}
