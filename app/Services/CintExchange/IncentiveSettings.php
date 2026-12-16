<?php

namespace App\Services\CintExchange;

/**
 * Parametri economici dell'incentivo Cint modificabili dal CMS (pagina Configurazione).
 *
 * File JSON fuori dalla cartella pubblica: storage/app/cint_exchange/settings.json (config
 * cint_exchange.settings_path). Ogni valore salvato prevale su .env; se il file manca o non e'
 * leggibile si usano i valori di config/cint_exchange.php (.env). Scrittura con lock esclusivo e
 * rename atomico: un lettore vede sempre il file vecchio o quello nuovo, mai uno parziale.
 *
 * Modificabili: percent, usd_eur_rate, min_bytes, max_bytes e la soglia di distribuzione min_margin_per_1000
 * (sezione distribution). Fissi: bytes_per_euro, rounding_step.
 */
class IncentiveSettings
{
    const MAX_BYTES_LIMIT = 65535; // cint_sample_batch_surveys.incentive_bytes SMALLINT UNSIGNED

    /** @var string */
    private $path;

    public function __construct(string $path = null)
    {
        $this->path = $path ?: (string) config('cint_exchange.settings_path', storage_path('app/cint_exchange/settings.json'));
    }

    /** Parametri effettivi per IncentiveCalculator (stesse chiavi di config cint_exchange.incentive). */
    public function incentiveParams(): array
    {
        $params = (array) config('cint_exchange.incentive', []);
        $saved = $this->saved();
        foreach (['percent', 'min_bytes', 'max_bytes'] as $key) {
            if (array_key_exists($key, $saved)) {
                $params[$key] = $saved[$key];
            }
        }
        if (array_key_exists('usd_eur_rate', $saved)) {
            $params['eur_rates'] = array_merge((array) ($params['eur_rates'] ?? []), ['USD' => $saved['usd_eur_rate']]);
        }

        return $params;
    }

    /** Ricavo residuo atteso minimo per la distribuzione (EUR ogni 1.000 inviti); 0 = soglia disattivata. */
    public function minMarginPer1000(): float
    {
        $saved = $this->savedMargin();
        $value = $saved !== null ? $saved : config('cint_exchange.demand.min_margin_per_1000', 2);

        return max(0.0, (float) $value);
    }

    /** Valori mostrati nel modulo, con la provenienza di ciascuno (cms | env) e l'ultima modifica. */
    public function current(): array
    {
        $params = $this->incentiveParams();
        $saved = $this->saved();
        $meta = $this->read()['meta'] ?? [];
        $margin = $this->minMarginPer1000();

        return [
            'percent'        => $params['percent'] ?? null,
            'usd_eur_rate'   => $params['eur_rates']['USD'] ?? null,
            'min_bytes'      => $params['min_bytes'] ?? null,
            'max_bytes'      => $params['max_bytes'] ?? null,
            'bytes_per_euro' => $params['bytes_per_euro'] ?? null,
            'rounding_step'  => $params['rounding_step'] ?? null,
            // stringa decimale senza zeri superflui (es. "2", "1.5")
            'min_margin_per_1000' => $this->trimZeros(rtrim(rtrim(sprintf('%.2F', $margin), '0'), '.') ?: '0'),
            'source'         => [
                'percent'      => array_key_exists('percent', $saved) ? 'cms' : 'env',
                'usd_eur_rate' => array_key_exists('usd_eur_rate', $saved) ? 'cms' : 'env',
                'min_bytes'    => array_key_exists('min_bytes', $saved) ? 'cms' : 'env',
                'max_bytes'    => array_key_exists('max_bytes', $saved) ? 'cms' : 'env',
                'min_margin_per_1000' => $this->savedMargin() !== null ? 'cms' : 'env',
            ],
            'updated_at'     => $meta['updated_at'] ?? null,
            'updated_by'     => $meta['updated_by'] ?? null,
        ];
    }

    /**
     * Valida e normalizza l'input del modulo (virgola decimale accettata).
     *
     * @return array [array $values, array $errors campo => messaggio]
     */
    public function validate(array $input): array
    {
        $errors = [];
        $values = [];
        $step = (int) config('cint_exchange.incentive.rounding_step', 10);

        $percent = $this->decimalInput($input['percent'] ?? null);
        if ($percent === null || !preg_match('/^\d{1,3}(\.\d{1,2})?$/', $percent) || (float) $percent <= 0 || (float) $percent > 100) {
            $errors['percent'] = 'Percentuale tra 0 e 100, al massimo 2 decimali.';
        } else {
            $values['percent'] = $this->trimZeros($percent);
        }

        $rate = $this->decimalInput($input['usd_eur_rate'] ?? null);
        if ($rate === null || !preg_match('/^\d{1,6}(\.\d{1,6})?$/', $rate) || (float) $rate <= 0) {
            $errors['usd_eur_rate'] = 'Cambio positivo, al massimo 6 decimali (euro per 1 USD).';
        } else {
            $values['usd_eur_rate'] = $this->trimZeros($rate);
        }

        foreach (['min_bytes' => 'minimo', 'max_bytes' => 'massimo'] as $key => $label) {
            $raw = isset($input[$key]) ? str_replace('.', '', trim((string) $input[$key])) : '';
            if (!preg_match('/^\d{1,5}$/', $raw) || (int) $raw > self::MAX_BYTES_LIMIT || ($key === 'max_bytes' && (int) $raw === 0)) {
                $errors[$key] = 'Bytes ' . $label . ': numero intero' . ($key === 'max_bytes' ? ' positivo' : '') . ' fino a ' . number_format(self::MAX_BYTES_LIMIT, 0, ',', '.') . '.';
            } elseif ($step > 0 && (int) $raw % $step !== 0) {
                $errors[$key] = 'Bytes ' . $label . ': deve essere un multiplo di ' . $step . '.';
            } else {
                $values[$key] = (int) $raw;
            }
        }
        // soglia di rendimento: facoltativa nell'input (se assente resta quella attuale); 0 = disattivata
        if (array_key_exists('min_margin_per_1000', $input)) {
            $margin = $this->decimalInput($input['min_margin_per_1000']);
            if ($margin === null || !preg_match('/^\d{1,4}(\.\d{1,2})?$/', $margin) || (float) $margin > 1000) {
                $errors['min_margin_per_1000'] = 'Rendimento minimo tra 0 e 1.000 € ogni 1.000 inviti, al massimo 2 decimali (0 = disattivato).';
            } else {
                $values['min_margin_per_1000'] = $this->trimZeros($margin);
            }
        }
        if (isset($values['min_bytes'], $values['max_bytes']) && $values['min_bytes'] > $values['max_bytes']) {
            $errors['max_bytes'] = 'Il massimo non può essere inferiore al minimo.';
        }

        return [$values, $errors];
    }

    /** Salva valori gia' validati. */
    public function save(array $values, string $user = null): void
    {
        $data = [
            'incentive' => [
                'percent'      => (string) $values['percent'],
                'usd_eur_rate' => (string) $values['usd_eur_rate'],
                'min_bytes'    => (int) $values['min_bytes'],
                'max_bytes'    => (int) $values['max_bytes'],
            ],
            'distribution' => [
                // se non inviata resta quella attuale (salvata o predefinita)
                'min_margin_per_1000' => (string) ($values['min_margin_per_1000'] ?? $this->current()['min_margin_per_1000']),
            ],
            'meta' => [
                'updated_at' => CintClock::sql(),
                'updated_by' => $user,
            ],
        ];

        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cartella delle impostazioni non creabile.');
        }

        $lock = @fopen($this->path . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Impostazioni non bloccabili per la scrittura.');
        }
        try {
            $tmp = $this->path . '.' . uniqid('', true) . '.tmp';
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (@file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || !@rename($tmp, $this->path)) {
                @unlink($tmp);
                throw new \RuntimeException('Impostazioni non scrivibili.');
            }
            @chmod($this->path, 0664);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Soglia salvata dal CMS (stringa numerica) o null. */
    private function savedMargin()
    {
        $value = $this->read()['distribution']['min_margin_per_1000'] ?? null;

        return is_numeric($value) && (float) $value >= 0 ? (string) $value : null;
    }

    private function saved(): array
    {
        $incentive = $this->read()['incentive'] ?? [];

        return is_array($incentive) ? $incentive : [];
    }

    private function read(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($this->path), true);

        return is_array($data) ? $data : [];
    }

    private function decimalInput($value)
    {
        if (!is_scalar($value)) {
            return null;
        }
        $value = str_replace(',', '.', trim((string) $value));

        return $value === '' ? null : $value;
    }

    private function trimZeros(string $value): string
    {
        $parts = explode('.', $value, 2);
        $int = ltrim($parts[0], '0');
        $int = $int === '' ? '0' : $int;
        $frac = isset($parts[1]) ? rtrim($parts[1], '0') : '';

        return $frac === '' ? $int : $int . '.' . $frac;
    }
}
