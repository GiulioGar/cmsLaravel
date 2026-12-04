<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Ricerche multicountry. La configurazione sta in t_panel_control.paese:
 *
 *   Multi:lan|ITA=1/1500|ESP=2/500|FRA=3,5/500
 *
 * variabile del link, poi per ogni paese codice=valori/obiettivo.
 */
class MulticountryService
{
    const PREFIX = 'Multi:';
    const MAX_LENGTH = 255;

    /** Codice ISO 3166-1 alpha-3 => [nome, alpha-2 per la bandiera] */
    const COUNTRIES = [
        'ITA' => ['Italia', 'it'], 'ARG' => ['Argentina', 'ar'], 'AUS' => ['Australia', 'au'],
        'AUT' => ['Austria', 'at'], 'BEL' => ['Belgio', 'be'], 'BRA' => ['Brasile', 'br'],
        'BGR' => ['Bulgaria', 'bg'], 'CAN' => ['Canada', 'ca'], 'CHL' => ['Cile', 'cl'],
        'CHN' => ['Cina', 'cn'], 'COL' => ['Colombia', 'co'], 'KOR' => ['Corea del Sud', 'kr'],
        'HRV' => ['Croazia', 'hr'], 'DNK' => ['Danimarca', 'dk'], 'ARE' => ['Emirati Arabi Uniti', 'ae'],
        'EST' => ['Estonia', 'ee'], 'FIN' => ['Finlandia', 'fi'], 'FRA' => ['Francia', 'fr'],
        'DEU' => ['Germania', 'de'], 'JPN' => ['Giappone', 'jp'], 'GRC' => ['Grecia', 'gr'],
        'IND' => ['India', 'in'], 'IRL' => ['Irlanda', 'ie'], 'LVA' => ['Lettonia', 'lv'],
        'LUX' => ['Lussemburgo', 'lu'], 'MLT' => ['Malta', 'mt'], 'MAR' => ['Marocco', 'ma'],
        'MEX' => ['Messico', 'mx'], 'NOR' => ['Norvegia', 'no'], 'NLD' => ['Olanda', 'nl'],
        'PER' => ['Perù', 'pe'], 'POL' => ['Polonia', 'pl'], 'PRT' => ['Portogallo', 'pt'],
        'GBR' => ['Regno Unito', 'gb'], 'CZE' => ['Repubblica Ceca', 'cz'], 'ROU' => ['Romania', 'ro'],
        'RUS' => ['Russia', 'ru'], 'SRB' => ['Serbia', 'rs'], 'SGP' => ['Singapore', 'sg'],
        'SVK' => ['Slovacchia', 'sk'], 'SVN' => ['Slovenia', 'si'], 'ESP' => ['Spagna', 'es'],
        'USA' => ['Stati Uniti', 'us'], 'ZAF' => ['Sudafrica', 'za'], 'SWE' => ['Svezia', 'se'],
        'CHE' => ['Svizzera', 'ch'], 'TUR' => ['Turchia', 'tr'], 'UKR' => ['Ucraina', 'ua'],
        'HUN' => ['Ungheria', 'hu'],
    ];

    /** Lingua indicata nel questionario => paese proposto (l'utente conferma) */
    const LANGUAGE_SUGGESTIONS = [
        'italiano' => 'ITA', 'spagnolo' => 'ESP', 'francese' => 'FRA', 'tedesco' => 'DEU',
        'inglese' => 'GBR', 'portoghese' => 'PRT', 'olandese' => 'NLD', 'polacco' => 'POL',
        'rumeno' => 'ROU', 'greco' => 'GRC', 'turco' => 'TUR', 'russo' => 'RUS',
        'svedese' => 'SWE', 'danese' => 'DNK', 'norvegese' => 'NOR', 'finlandese' => 'FIN',
        'ungherese' => 'HUN', 'ceco' => 'CZE', 'cinese' => 'CHN', 'giapponese' => 'JPN',
    ];

    /** Parametri tecnici del link che non possono identificare un paese */
    const IGNORED_VARIABLES = [
        'sid', 'prj', 'uid', 'iid', 'pan', 'test', 'rst', 'synth', 'debug', 'browser',
        'device', 'autotest', 'sysuid', 'sysiid', 'syssid', 'sysprj', 'sysrst',
    ];

    private $sreService;

    public function __construct(FieldControlSreService $sreService)
    {
        $this->sreService = $sreService;
    }

    public static function isMulticountry(?string $paese): bool
    {
        return strncmp((string) $paese, self::PREFIX, strlen(self::PREFIX)) === 0;
    }

    /**
     * @return array|null ['variable' => 'lan', 'countries' => [[code, name, flag, values[], goal]]]
     */
    public static function parse(?string $paese): ?array
    {
        if (!self::isMulticountry($paese)) {
            return null;
        }

        $parts = explode('|', substr($paese, strlen(self::PREFIX)));
        $variable = trim((string) array_shift($parts));
        $countries = [];

        foreach ($parts as $part) {
            if (!preg_match('/^([A-Z]{3})=([^\/]*)\/(\d+)$/', trim($part), $m)) {
                continue;
            }

            $countries[] = [
                'code'   => $m[1],
                'name'   => self::COUNTRIES[$m[1]][0] ?? $m[1],
                'flag'   => self::COUNTRIES[$m[1]][1] ?? '',
                'values' => array_values(array_filter(explode(',', $m[2]), 'strlen')),
                'goal'   => (int) $m[3],
            ];
        }

        return ['variable' => $variable, 'countries' => $countries];
    }

    /**
     * Valida le righe inserite in modale e restituisce la stringa da salvare
     * in t_panel_control.paese insieme all'obiettivo totale.
     *
     * @param array $rows [['code' => 'ITA', 'values' => '1,5', 'goal' => 1500], ...]
     * @return array ['paese' => string, 'goal' => int]
     * @throws InvalidArgumentException
     */
    public function build(?string $variable, array $rows): array
    {
        $variable = trim((string) $variable);

        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,29}$/', $variable)) {
            throw new InvalidArgumentException('Indica la variabile di split (lettere, numeri e _).');
        }

        if (count($rows) < 2) {
            throw new InvalidArgumentException('Una ricerca multicountry richiede almeno 2 paesi.');
        }

        $segments = [];
        $usedCodes = [];
        $usedValues = [];
        $total = 0;

        foreach ($rows as $row) {
            $code = strtoupper(trim((string) ($row['code'] ?? '')));

            if (!isset(self::COUNTRIES[$code])) {
                throw new InvalidArgumentException('Seleziona il paese in ogni riga.');
            }

            $name = self::COUNTRIES[$code][0];

            if (isset($usedCodes[$code])) {
                throw new InvalidArgumentException("Il paese {$name} è ripetuto: unisci i valori in una sola riga.");
            }

            $usedCodes[$code] = true;
            $values = array_values(array_filter(array_map('trim', explode(',', (string) ($row['values'] ?? ''))), 'strlen'));

            if (empty($values)) {
                throw new InvalidArgumentException("Indica almeno un valore della variabile per {$name}.");
            }

            foreach ($values as $value) {
                if (!preg_match('/^[A-Za-z0-9_\-]+$/', $value)) {
                    throw new InvalidArgumentException("Valore non valido per {$name}: {$value}");
                }

                if (isset($usedValues[$value])) {
                    throw new InvalidArgumentException("Il valore {$value} è assegnato a più paesi.");
                }

                $usedValues[$value] = true;
            }

            $goal = trim((string) ($row['goal'] ?? ''));

            if ($goal === '' || !ctype_digit($goal)) {
                throw new InvalidArgumentException("Indica l'obiettivo per {$name}.");
            }

            $total += (int) $goal;
            $segments[] = $code . '=' . implode(',', $values) . '/' . (int) $goal;
        }

        $paese = self::PREFIX . $variable . '|' . implode('|', $segments);

        if (strlen($paese) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('Configurazione troppo lunga: riduci paesi o valori.');
        }

        return ['paese' => $paese, 'goal' => $total];
    }

    /**
     * Rilevamento in sola lettura da .sdl e interviste: variabili candidate,
     * valori trovati nella prima riga dei .sre e paese proposto per valore.
     */
    public function detect(string $prj, string $sid, ?string $variable = null): array
    {
        $result = [
            'variables' => [],
            'variable'  => null,
            'values'    => [],
            'files'     => 0,
            'missing'   => 0,
            'sdl_found' => false,
        ];

        // prj/sid finiscono in un percorso: solo caratteri semplici
        if (!preg_match('/^[A-Za-z0-9_\-]+$/', $prj) || !preg_match('/^[A-Za-z0-9_\-]+$/', $sid)) {
            return $result;
        }

        $sdl = $this->readSdl($prj, $sid);
        $result['sdl_found'] = $sdl !== '';
        $sdlVariables = $this->sdlVariables($sdl);

        $files = $this->sreService->getSreFiles($this->sreService->resolveResultsDirectory($prj, $sid));
        $counts = []; // variabile => valore => numero di interviste

        foreach ($files as $file) {
            $handle = @fopen($file, 'r');

            if (!$handle) {
                continue;
            }

            $line = rtrim((string) fgets($handle), "\r\n");
            fclose($handle);
            $result['files']++;

            foreach (explode(';', $line) as $field) {
                if (!preg_match('/^([A-Za-z][A-Za-z0-9_]*)=([A-Za-z0-9_\-]{1,20})$/', $field, $m)) {
                    continue;
                }

                if ($this->isIgnoredVariable($m[1])) {
                    continue;
                }

                $counts[$m[1]][$m[2]] = ($counts[$m[1]][$m[2]] ?? 0) + 1;
            }
        }

        $candidates = array_unique(array_merge(array_keys($sdlVariables), array_keys($counts)));

        // prima le variabili lette dal questionario, "lan"/"country" in testa
        usort($candidates, function ($a, $b) use ($sdlVariables) {
            return [$this->variableRank($a, $sdlVariables), $a] <=> [$this->variableRank($b, $sdlVariables), $b];
        });

        $result['variables'] = array_values($candidates);
        $selected = $variable ?: ($candidates[0] ?? null);
        $result['variable'] = $selected;

        if ($selected === null) {
            return $result;
        }

        $found = $counts[$selected] ?? [];
        $labels = $sdlVariables[$selected] ?? [];
        $allValues = array_unique(array_map('strval', array_merge(array_keys($labels), array_keys($found))));
        natsort($allValues);

        foreach ($allValues as $value) {
            $label = $labels[$value] ?? null;

            $result['values'][] = [
                'value'     => $value,
                'count'     => $found[$value] ?? 0,
                'label'     => $label,
                'suggested' => $label !== null ? (self::LANGUAGE_SUGGESTIONS[mb_strtolower($label)] ?? null) : null,
            ];
        }

        $result['missing'] = $result['files'] - array_sum($found);

        return $result;
    }

    private function readSdl(string $prj, string $sid): string
    {
        $relative = "var/imr/fields/{$prj}/{$sid}/{$sid}.sdl";

        foreach ([base_path($relative), '/' . $relative] as $path) {
            if (is_file($path)) {
                return (string) file_get_contents($path);
            }
        }

        return '';
    }

    /**
     * Variabili lette dal questionario con system.getProperty("x") e, dove il
     * codice segue lo schema "// regola N -> Lingua", l'etichetta di ogni valore.
     *
     * @return array variabile => [valore => etichetta]
     */
    private function sdlVariables(string $sdl): array
    {
        $variables = [];

        if ($sdl === '') {
            return $variables;
        }

        if (preg_match_all('/system\.getProperty\("([A-Za-z][A-Za-z0-9_]*)"\)/', $sdl, $matches)) {
            foreach ($matches[1] as $name) {
                if (!$this->isIgnoredVariable($name) && !preg_match('/^ans\d+/i', $name)) {
                    $variables[$name] = $variables[$name] ?? [];
                }
            }
        }

        foreach (preg_split('/\/\/\s*regola\s+\d+\s*->/i', $sdl) as $index => $block) {
            if ($index === 0) {
                continue;
            }

            if (preg_match('/^\s*([^\r\n]+).{0,300}?system\.getProperty\("(\w+)"\).{0,200}?==\s*"([A-Za-z0-9_\-]+)"/s', $block, $m)
                && isset($variables[$m[2]])) {
                $variables[$m[2]][$m[3]] = trim($m[1]);
            }
        }

        return $variables;
    }

    private function isIgnoredVariable(string $name): bool
    {
        $lower = strtolower($name);

        // rm...: variabili di randomizzazione generate dal questionario
        return in_array($lower, self::IGNORED_VARIABLES, true) || strncmp($lower, 'rm', 2) === 0;
    }

    private function variableRank(string $name, array $sdlVariables): int
    {
        if (preg_match('/^(lan|country|cty|paese|naz|nazione)$/i', $name)) {
            return 0;
        }

        return isset($sdlVariables[$name]) ? 1 : 2;
    }
}
