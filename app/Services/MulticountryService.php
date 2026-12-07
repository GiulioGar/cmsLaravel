<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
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
        'ITA' => ['Italia', 'it'], 'SAU' => ['Arabia Saudita', 'sa'], 'ARG' => ['Argentina', 'ar'], 'AUS' => ['Australia', 'au'],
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
     * Riepilogo per paese delle interviste gia' elaborate da FieldControl
     * (ognuna con 'split_value'). Le interviste senza paese vanno in
     * "Non assegnato" e restano contate nel totale.
     *
     * IR segue la formula di FieldControl:
     * (complete + bad quality) / (contatti - sospese - bloccate - quotafull).
     */
    public function summarize(array $config, array $interviews): array
    {
        $byValue = [];
        $buckets = [];

        foreach ($config['countries'] as $index => $country) {
            $buckets[$country['code']] = $this->emptyBucket($country['code'], $country['name'], $country['flag'], $country['goal'], $index);

            foreach ($country['values'] as $value) {
                $byValue[$value] = $country['code'];
            }
        }

        $unassigned = $this->emptyBucket(null, 'Non assegnato', '', 0, null);
        $total = $this->emptyBucket(null, 'Totale', '', array_sum(array_column($config['countries'], 'goal')), null);
        $statusKeys = [3 => 'complete', 4 => 'non_target', 5 => 'over_quota', 0 => 'sospese', 7 => 'bloccate', 10 => 'bad_quality'];
        $unmapped = [];
        $missing = 0;
        $interactiveAbroad = 0;
        $daily = []; // data => codice => complete
        $grouped = [];

        foreach ($interviews as $interview) {
            $value = $interview['split_value'] ?? null;
            $code = ($value !== null && isset($byValue[$value])) ? $byValue[$value] : null;

            if ($value === null || $value === '') {
                $missing++;
            } elseif ($code === null) {
                $unmapped[$value] = ($unmapped[$value] ?? 0) + 1;
            }

            // il panel Interactive e' sempre e solo Italia
            if ($code !== null && $code !== 'ITA' && ($interview['panel'] ?? '') === 'Interactive') {
                $interactiveAbroad++;
            }

            $status = $statusKeys[(int) $interview['status_code']] ?? null;

            if ($code !== null) {
                $this->addInterview($buckets[$code], $status, $interview);
                $grouped[$code][] = $interview;
            } else {
                $this->addInterview($unassigned, $status, $interview);
            }

            $this->addInterview($total, $status, $interview);

            if ($status === 'complete') {
                $date = $this->sreService->parseDateToCarbon($interview['end_date'] ?? null);

                if ($date) {
                    $day = $date->format('Y-m-d');
                    $key = $code ?? '-';
                    $daily[$day][$key] = ($daily[$day][$key] ?? 0) + 1;
                }
            }
        }

        $countries = array_map(function ($bucket) {
            return $this->finalizeBucket($bucket);
        }, array_values($buckets));

        // stessi conteggi del Totale di FieldControl (esiti, device, ultime attivita')
        foreach ($countries as &$country) {
            $rows = $grouped[$country['code']] ?? [];
            $bySummary = $this->sreService->summarizeInterviews($rows, count($rows));
            $country['counts'] = $bySummary['counts'];
            $country['panels'] = $bySummary['panelCounts'];
        }
        unset($country);

        $unassigned = $this->finalizeBucket($unassigned);
        $total = $this->finalizeBucket($total);

        foreach ($countries as &$country) {
            $country['share'] = $total['complete'] > 0 ? round($country['complete'] / $total['complete'] * 100, 1) : 0.0;
        }
        unset($country);

        $unassigned['share'] = $total['complete'] > 0 ? round($unassigned['complete'] / $total['complete'] * 100, 1) : 0.0;
        ksort($unmapped);

        return [
            'variable'           => $config['variable'],
            'countries'          => $countries,
            'unassigned'         => $unassigned,
            'total'              => $total,
            'reached'            => count(array_filter($countries, function ($c) { return $c['reached']; })),
            'unmapped'           => $unmapped,
            'missing'            => $missing,
            'interactive_abroad' => $interactiveAbroad,
            'trend'              => $this->buildTrend($daily, $countries, $unassigned),
        ];
    }

    private function emptyBucket(?string $code, string $name, string $flag, int $goal, ?int $index): array
    {
        return [
            'code' => $code, 'name' => $name, 'flag' => $flag, 'goal' => $goal, 'color' => $this->seriesColor($index),
            'contatti' => 0, 'complete' => 0, 'non_target' => 0, 'over_quota' => 0,
            'sospese' => 0, 'bloccate' => 0, 'bad_quality' => 0, 'durations' => [],
        ];
    }

    private function addInterview(array &$bucket, ?string $status, array $interview): void
    {
        $bucket['contatti']++;

        if ($status === null) {
            return;
        }

        $bucket[$status]++;

        if ($status === 'complete' && (int) $interview['duration'] > 0) {
            $bucket['durations'][] = (int) $interview['duration'];
        }
    }

    private function finalizeBucket(array $b): array
    {
        $base = $b['contatti'] - $b['sospese'] - $b['bloccate'] - $b['over_quota'];
        $b['ir'] = $base > 0 ? round(($b['complete'] + $b['bad_quality']) / $base * 100, 2) : 0.0;
        $b['redemption'] = $b['contatti'] > 0 ? round($b['complete'] / $b['contatti'] * 100, 1) : 0.0;

        $durations = $b['durations'];
        unset($b['durations']);
        sort($durations);
        $b['median_minutes'] = $durations ? round($durations[intdiv(count($durations), 2)] / 60, 1) : null;

        $b['pct'] = $b['goal'] > 0 ? (int) round($b['complete'] / $b['goal'] * 100) : null;
        $b['reached'] = $b['goal'] > 0 && $b['complete'] >= $b['goal'];
        $b['missing_goal'] = max(0, $b['goal'] - $b['complete']);
        $b['over_goal'] = $b['goal'] > 0 ? max(0, $b['complete'] - $b['goal']) : 0;

        return $b;
    }

    /** Complete cumulate per giorno, una serie per paese */
    private function buildTrend(array $daily, array $countries, array $unassigned): array
    {
        if (empty($daily)) {
            return ['dates' => [], 'series' => []];
        }

        ksort($daily);
        $day = new \DateTime(array_key_first($daily));
        $last = new \DateTime(array_key_last($daily));
        $days = [];

        while ($day <= $last) {
            $days[] = $day->format('Y-m-d');
            $day->modify('+1 day');
        }

        $rows = $countries;

        if ($unassigned['complete'] > 0) {
            $rows[] = $unassigned;
        }

        $series = [];

        foreach ($rows as $row) {
            $key = $row['code'] ?? '-';
            $sum = 0;
            $data = [];

            foreach ($days as $d) {
                $sum += $daily[$d][$key] ?? 0;
                $data[] = $sum;
            }

            $series[] = ['name' => $row['name'], 'color' => $row['color'], 'data' => $data];
        }

        return [
            'dates'  => array_map(function ($d) { return date('d/m', strtotime($d)); }, $days),
            'series' => $series,
        ];
    }

    /** Interviste (con 'split_value') raggruppate per codice paese; le non assegnate restano fuori */
    public static function groupByCountry(array $config, array $interviews): array
    {
        $byValue = [];
        $groups = [];

        foreach ($config['countries'] as $country) {
            $groups[$country['code']] = [];

            foreach ($country['values'] as $value) {
                $byValue[$value] = $country['code'];
            }
        }

        foreach ($interviews as $interview) {
            $value = $interview['split_value'] ?? null;

            if ($value !== null && isset($byValue[$value])) {
                $groups[$byValue[$value]][] = $interview;
            }
        }

        return $groups;
    }

    /**
     * Limita i file .sre a un paese della ricerca. Senza codice, o se la ricerca
     * non e' multicountry, restano tutti; un codice non configurato non
     * restituisce nulla (meglio vuoto che dati di altri paesi).
     */
    public function filterFiles(array $files, ?string $sid, ?string $code): array
    {
        if ((string) $code === '') {
            return $files;
        }

        $config = self::parse(DB::table('t_panel_control')->where('sur_id', $sid)->value('paese'));

        if ($config === null) {
            return $files;
        }

        foreach ($config['countries'] as $country) {
            if ($country['code'] !== $code) {
                continue;
            }

            return array_values(array_filter($files, function ($file) use ($config, $country) {
                $value = $this->sreService->readSreVariable($file, $config['variable']);

                return $value !== null && in_array($value, $country['values'], true);
            }));
        }

        return [];
    }

    /*
     * Costi per paese: nessuna colonna nuova, la chiave in
     * t_panel_control_costs.panel_name diventa "Panel|ISO3".
     */
    public static function costKey(string $panel, string $code): string
    {
        return $panel . '|' . $code;
    }

    /** @return array{0:string,1:?string} nome del panel e codice paese (null = costo non diviso) */
    public static function splitCostKey(string $key): array
    {
        if (preg_match('/^(.*)\|([A-Z]{3})$/', $key, $m) && isset(self::COUNTRIES[$m[2]])) {
            return [$m[1], $m[2]];
        }

        return [$key, null];
    }

    /** Esclude il costo unico di un panel quando esistono i suoi costi per paese */
    public static function activeCosts(\Illuminate\Support\Collection $costs): \Illuminate\Support\Collection
    {
        $divided = [];

        foreach ($costs as $cost) {
            list($panel, $code) = self::splitCostKey($cost->panel_name);

            if ($code !== null) {
                $divided[$panel] = true;
            }
        }

        return $costs->reject(function ($cost) use ($divided) {
            return isset($divided[$cost->panel_name]);
        })->values();
    }

    public static function costLabel(string $key): string
    {
        list($panel, $code) = self::splitCostKey($key);

        return $code === null ? $panel : $panel . ' · ' . self::COUNTRIES[$code][0];
    }

    /**
     * Aggiunge a ogni paese il costo dei suoi panel. Interactive e' sempre e
     * solo Italia: il suo costo non viene suddiviso.
     *
     * @param array $panelCosts righe di FieldControlSreService::getPanelCostsList()
     */
    public function attachCosts(array $summary, array $panelCosts, ?float $interactiveCost): array
    {
        $hasSources = $interactiveCost !== null || !empty($panelCosts);

        foreach ($summary['countries'] as &$country) {
            $total = 0.0;
            $known = false;
            $partial = false;

            if ($country['code'] === 'ITA' && $interactiveCost !== null) {
                $total += $interactiveCost;
                $known = true;
            }

            foreach ($panelCosts as $row) {
                if (($row['country_code'] ?? null) !== $country['code']) {
                    continue;
                }

                if ($row['costo_display'] !== null) {
                    $total += (float) $row['costo_display'];
                    $known = true;
                } elseif ($row['cpi'] === null) {
                    $partial = true;
                } else {
                    $known = true; // CPI impostato, ancora nessuna completa
                }
            }

            $country['cost'] = $known ? round($total, 2) : null;
            $country['cost_partial'] = $partial;
        }
        unset($country);
        $summary['has_costs'] = $hasSources;

        return $summary;
    }

    /** Testi dei costi per paese, usati dalla vista e dall'aggiornamento AJAX */
    public static function formatCost(array $country): string
    {
        if (!isset($country['cost'])) {
            return !empty($country['cost_partial']) ? 'Da inserire' : '—';
        }

        return '€ ' . number_format($country['cost'], 2, ',', '.') . (!empty($country['cost_partial']) ? ' (parziale)' : '');
    }

    /** Colore fisso per posizione in configurazione; oltre l'ottavo paese, grigio */
    private function seriesColor(?int $index): string
    {
        $palette = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'];

        return ($index !== null && isset($palette[$index])) ? $palette[$index] : '#9c9c9c';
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
