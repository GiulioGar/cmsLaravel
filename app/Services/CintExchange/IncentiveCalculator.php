<?php

namespace App\Services\CintExchange;

/**
 * Incentivo in Bytes per una complete Cint e idoneita' economica dell'opportunita'.
 * Riutilizzabile dal futuro motore di distribuzione; nessuna query, nessuna scrittura.
 *
 *   RPI in euro = RPI originale x cambio (EUR -> 1)
 *   Bytes      = floor(RPI in euro x percent% x bytes_per_euro / rounding_step) x rounding_step, max max_bytes
 *   Idonea     = Bytes (prima del tetto) >= min_bytes
 *   Costo      = Bytes / bytes_per_euro;  Ricavo residuo = RPI in euro - Costo
 *
 * I Bytes si calcolano in aritmetica decimale ESATTA sulle stringhe del Feed (RPI fino a 9 decimali,
 * cambio fino a 6): nessun errore di virgola mobile sulle soglie e sull'arrotondamento. I valori in
 * euro restituiti sono float, solo per visualizzazione e ordinamento.
 *
 * Parametri: un array con le chiavi di config('cint_exchange.incentive'); se omesso, IncentiveSettings
 * (valori salvati dalla pagina Configurazione, altrimenti .env).
 */
class IncentiveCalculator
{
    const OK = 'ok';
    const BELOW_MINIMUM = 'below_minimum';
    const MISSING_RPI = 'missing_rpi';
    const INVALID_RPI = 'invalid_rpi';
    const UNSUPPORTED_CURRENCY = 'unsupported_currency';
    const MISSING_RATE = 'missing_rate';
    const INVALID_RATE = 'invalid_rate';
    const INVALID_CONFIG = 'invalid_config';

    // limiti coerenti con cint_sample_batch_surveys: RPI DECIMAL(16,9), cambio DECIMAL(12,6), percentuale DECIMAL(5,2)
    const RPI_SCALE = 9;
    const RPI_INT_DIGITS = 7;
    const RATE_SCALE = 6;
    const RATE_INT_DIGITS = 6;

    /** @var array|null percentuale come decimale [cifre, scala] */
    private $percent;
    /** @var string|null */
    private $percentText;
    private $bytesPerEuro;
    private $step;
    private $minBytes;
    private $maxBytes;
    /** @var array valuta => valore grezzo del cambio */
    private $rates = [];
    /** @var string|null */
    private $configError;

    public function __construct(array $params = null)
    {
        // senza parametri espliciti: valori salvati dal CMS (Configurazione), altrimenti .env
        $p = $params !== null ? $params : (new IncentiveSettings())->incentiveParams();

        $this->percent = self::decimal($p['percent'] ?? null, 2, 3);
        $this->percentText = $this->percent ? self::toString($this->percent) : null;
        $this->bytesPerEuro = self::positiveInt($p['bytes_per_euro'] ?? null);
        $this->step = self::positiveInt($p['rounding_step'] ?? null);
        $this->minBytes = isset($p['min_bytes']) && is_numeric($p['min_bytes']) && (int) $p['min_bytes'] >= 0 ? (int) $p['min_bytes'] : null;
        $this->maxBytes = self::positiveInt($p['max_bytes'] ?? null);
        foreach ((array) ($p['eur_rates'] ?? []) as $currency => $rate) {
            $this->rates[strtoupper(trim((string) $currency))] = $rate;
        }

        if ($this->percent === null || self::isZero($this->percent) || (float) $this->percentText > 100) {
            $this->configError = 'percentuale non valida (tra 0 e 100, massimo 2 decimali)';
        } elseif ($this->bytesPerEuro === null || $this->step === null) {
            $this->configError = 'conversione Bytes/euro o arrotondamento non validi';
        } elseif ($this->minBytes === null || $this->maxBytes === null || $this->minBytes > $this->maxBytes) {
            $this->configError = 'minimo e massimo Bytes non validi';
        }
    }

    /** Parametri effettivi, da conservare con il campione. */
    public function params(): array
    {
        return [
            'percent'        => $this->percentText,
            'bytes_per_euro' => $this->bytesPerEuro,
            'rounding_step'  => $this->step,
            'min_bytes'      => $this->minBytes,
            'max_bytes'      => $this->maxBytes,
        ];
    }

    /** Dal JSON del Feed: revenue_per_interview {value, currency_code} oppure valore semplice + currency_code. */
    public function forOpportunity(array $data): array
    {
        $raw = $data['revenue_per_interview'] ?? null;
        if (is_array($raw)) {
            return $this->calculate($raw['value'] ?? null, $raw['currency_code'] ?? null);
        }

        return $this->calculate($raw, $data['currency_code'] ?? null);
    }

    /**
     * @param mixed $rpi      stringa decimale (come nel Feed) o numero
     * @param mixed $currency codice ISO a 3 lettere
     */
    public function calculate($rpi, $currency): array
    {
        $out = [
            'status'     => null,
            'eligible'   => false,
            'message'    => null,
            'rpi'        => null,
            'currency'   => is_string($currency) && trim($currency) !== '' ? strtoupper(trim($currency)) : null,
            'rate'       => null,
            'percent'    => $this->percentText,
            'rpi_eur'    => null,
            'bytes_raw'  => null,
            'bytes'      => null,
            'capped'     => false,
            'cost_eur'   => null,
            'margin_eur' => null,
            'min_bytes'  => $this->minBytes,
            'max_bytes'  => $this->maxBytes,
        ];

        if ($this->configError !== null) {
            return $this->fail($out, self::INVALID_CONFIG, 'Parametri dell\'incentivo non validi: ' . $this->configError . '.');
        }
        if ($rpi === null || (is_string($rpi) && trim($rpi) === '')) {
            return $this->fail($out, self::MISSING_RPI, 'RPI non indicato dal Feed.');
        }
        $rpiDec = self::decimal($rpi, self::RPI_SCALE, self::RPI_INT_DIGITS);
        if ($rpiDec === null) {
            return $this->fail($out, self::INVALID_RPI, 'RPI non valido.');
        }
        $out['rpi'] = self::toString($rpiDec);

        $code = $out['currency'];
        if ($code === null || !preg_match('/^[A-Z]{3}$/', $code)) {
            return $this->fail($out, self::UNSUPPORTED_CURRENCY, $code === null ? 'Valuta dell\'RPI non indicata.' : 'Valuta dell\'RPI non valida.');
        }
        if ($code === 'EUR') {
            $rateDec = ['1', 0];
        } else {
            if (!array_key_exists($code, $this->rates)) {
                return $this->fail($out, self::UNSUPPORTED_CURRENCY, 'Valuta ' . $code . ' non supportata: nessun cambio verso l\'euro previsto.');
            }
            $rawRate = $this->rates[$code];
            if ($rawRate === null || (is_string($rawRate) && trim($rawRate) === '')) {
                return $this->fail($out, self::MISSING_RATE, 'Cambio ' . $code . '/EUR non configurato.');
            }
            $rateDec = self::decimal($rawRate, self::RATE_SCALE, self::RATE_INT_DIGITS);
            if ($rateDec === null || self::isZero($rateDec)) {
                return $this->fail($out, self::INVALID_RATE, 'Cambio ' . $code . '/EUR non valido (numero positivo, massimo 6 decimali).');
            }
        }
        $out['rate'] = self::toString($rateDec);

        $eur = self::mul($rpiDec, $rateDec);
        // percentuale / 100 = scala + 2
        $bytesExact = self::mul(self::mul($eur, $this->percent), [(string) $this->bytesPerEuro, 2]);
        $whole = self::intPart($bytesExact);
        $rounded = intdiv($whole, $this->step) * $this->step;
        $bytes = min($rounded, $this->maxBytes);

        $out['rpi_eur'] = (float) self::toString($eur);
        $out['bytes_raw'] = (float) self::toString($bytesExact);
        $out['bytes'] = $bytes;
        $out['capped'] = $rounded > $this->maxBytes;
        $out['cost_eur'] = (float) ($bytes / $this->bytesPerEuro);
        $out['margin_eur'] = round($out['rpi_eur'] - $out['cost_eur'], 6);

        if ($rounded < $this->minBytes) {
            $out['status'] = self::BELOW_MINIMUM;
            $out['message'] = 'Incentivo di ' . number_format($rounded, 0, ',', '.') . ' Bytes, sotto il minimo di '
                . number_format($this->minBytes, 0, ',', '.') . ': opportunità economicamente non idonea.';

            return $out;
        }

        $out['status'] = self::OK;
        $out['eligible'] = true;
        if ($out['capped']) {
            $out['message'] = 'Incentivo limitato al massimo di ' . number_format($this->maxBytes, 0, ',', '.') . ' Bytes.';
        }

        return $out;
    }

    private function fail(array $out, string $status, string $message): array
    {
        $out['status'] = $status;
        $out['message'] = $message;

        return $out;
    }

    // ------------------------------------------------------------ decimali esatti [cifre, scala]

    /** Decimale non negativo come [cifre senza zeri iniziali, scala], oppure null se non valido. */
    private static function decimal($value, int $maxScale, int $maxIntDigits)
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value)) {
            if (!is_finite($value)) {
                return null;
            }
            $value = sprintf('%.' . $maxScale . 'F', $value);
        } elseif (!is_string($value)) {
            return null;
        }
        if (!preg_match('/^(\d+)(?:\.(\d+))?$/', trim($value), $m)) {
            return null;
        }
        $int = ltrim($m[1], '0');
        $frac = rtrim($m[2] ?? '', '0');
        if (strlen($int) > $maxIntDigits || strlen($frac) > $maxScale) {
            return null;
        }
        $digits = ltrim($int . $frac, '0');

        return [$digits === '' ? '0' : $digits, strlen($frac)];
    }

    private static function positiveInt($value)
    {
        return is_numeric($value) && (int) $value > 0 && (float) $value == (int) $value ? (int) $value : null;
    }

    private static function isZero(array $d): bool
    {
        return $d[0] === '0';
    }

    private static function mul(array $a, array $b): array
    {
        return [self::mulDigits($a[0], $b[0]), $a[1] + $b[1]];
    }

    private static function intPart(array $d): int
    {
        $len = strlen($d[0]);

        return $len <= $d[1] ? 0 : (int) substr($d[0], 0, $len - $d[1]);
    }

    private static function toString(array $d): string
    {
        list($digits, $scale) = $d;
        if ($scale === 0) {
            return $digits;
        }
        $digits = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);
        $int = substr($digits, 0, -$scale);
        $frac = rtrim(substr($digits, -$scale), '0');

        return $frac === '' ? $int : $int . '.' . $frac;
    }

    /** Prodotto di due interi non negativi in forma di stringa (base 10^4, senza estensioni). */
    private static function mulDigits(string $x, string $y): string
    {
        if ($x === '0' || $y === '0') {
            return '0';
        }
        $a = self::chunks($x);
        $b = self::chunks($y);
        $r = array_fill(0, count($a) + count($b), 0);
        foreach ($a as $i => $ai) {
            $carry = 0;
            foreach ($b as $j => $bj) {
                $cur = $r[$i + $j] + $ai * $bj + $carry;
                $r[$i + $j] = $cur % 10000;
                $carry = intdiv($cur, 10000);
            }
            $k = $i + count($b);
            while ($carry > 0) {
                $cur = $r[$k] + $carry;
                $r[$k] = $cur % 10000;
                $carry = intdiv($cur, 10000);
                $k++;
            }
        }
        while (count($r) > 1 && end($r) === 0) {
            array_pop($r);
        }
        $out = (string) array_pop($r);
        while ($r) {
            $out .= str_pad((string) array_pop($r), 4, '0', STR_PAD_LEFT);
        }

        return $out;
    }

    /** Cifre in gruppi da 4, dal meno significativo. */
    private static function chunks(string $s): array
    {
        $out = [];
        for ($i = strlen($s); $i > 0; $i -= 4) {
            $start = max(0, $i - 4);
            $out[] = (int) substr($s, $start, $i - $start);
        }

        return $out;
    }
}
