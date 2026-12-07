<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Pagina "Costi" (macro area Panel): utilizzo e costi annuali di panel
 * Interactive ed esterni, Italia e resto del mondo.
 *
 * Fonti, senza tabelle aggiuntive:
 *  - t_panel_control: una riga per ricerca (anno da sur_date, nazione da
 *    paese, complete_int/complete_ext, bytes = bytes dati per ogni completa);
 *  - costo Interactive: 1 byte = 0,001 euro, quindi bytes x complete
 *    Interactive / 1000, ricalcolato qui (t_panel_control.costo resta fermo
 *    al conteggio di complete del momento in cui e' stato salvato);
 *  - t_panel_control_costs: costi dei panel esterni registrati per ricerca
 *    (costo_totale oppure solo CPI; panel_name "Panel|ISO3" per i multicountry).
 *
 * Regole:
 *  - Interactive esiste solo in Italia, e solo per le ricerche di tipo
 *    Interactive (panel = 1): fuori dall'Italia complete_int viene ignorato
 *    e segnalato (sono complete non attribuite a un panel esterno).
 *  - Costo di un panel esterno: costo_totale se registrato; con solo il CPI
 *    si stima CPI x complete esterne solo se la ricerca ha un solo panel
 *    esterno e non e' divisa per paese (stessa regola dell'elenco Ricerche).
 */
class PanelCostsReportService
{
    const FIRST_YEAR = 2024;
    const UNKNOWN = 'NSP';

    /** Nomi liberi di t_panel_control.paese non presenti in MulticountryService::COUNTRIES */
    const COUNTRY_ALIASES = ['uk' => 'GBR', 'inghilterra' => 'GBR', 'usa' => 'USA', 'paesi bassi' => 'NLD', 'olanda' => 'NLD'];

    public function years(): array
    {
        return range((int) date('Y'), self::FIRST_YEAR);
    }

    public function normalizeYear($year): int
    {
        $year = (int) $year;

        return in_array($year, $this->years(), true) ? $year : (int) date('Y');
    }

    public function build(int $year): array
    {
        $current = $this->compute($year);
        $previous = $this->compute($year - 1);

        $current['italy']['previous'] = $previous['italy']['kpi'];
        $current['world']['previous'] = $previous['world']['kpi'];
        $current['year'] = $year;

        return $current;
    }

    private function compute(int $year): array
    {
        $surveys = DB::table('t_panel_control')
            ->select('sur_id', 'prj', 'description', 'paese', 'panel', 'complete', 'complete_int', 'complete_ext', 'bytes', 'sur_date')
            ->whereBetween('sur_date', [$year . '-01-01 00:00:00', $year . '-12-31 23:59:59'])
            ->get();

        $costRows = $surveys->isEmpty() ? collect() : DB::table('t_panel_control_costs')
            ->select('prj', 'sur_id', 'panel_name', 'cpi', 'costo_totale')
            ->whereIn('sur_id', $surveys->pluck('sur_id')->unique()->all())
            ->get()
            ->groupBy(function ($c) {
                return $c->prj . '|' . $c->sur_id;
            });

        $italy = $this->emptyItaly();
        $countries = [];
        $ledger = [];
        $notes = ['unknown_country' => 0, 'foreign_int' => 0, 'foreign_int_complete' => 0, 'multicountry' => 0, 'list' => 0];

        foreach ($surveys as $s) {
            $month = (int) substr((string) $s->sur_date, 5, 2);
            $costs = MulticountryService::activeCosts($costRows->get($s->prj . '|' . $s->sur_id, collect()));
            $multi = MulticountryService::parse($s->paese);
            $codes = $multi !== null ? array_column($multi['countries'], 'code') : [$this->countryCode($s->paese)];
            if ($multi !== null) {
                $notes['multicountry']++;
            }

            // Da lista: complete mai conteggiate (complete_ext mescola lista e panel
            // esterni); la ricerca entra solo con gli eventuali costi esterni registrati
            $isList = (int) $s->panel === 2;
            if ($isList) {
                $notes['list']++;
                if ($costs->isEmpty()) {
                    continue;
                }
            }

            $completeInt = $isList ? 0 : max(0, (int) $s->complete_int);
            $completeExt = $isList ? 0 : max(0, (int) $s->complete_ext);
            $usesInteractive = in_array('ITA', $codes, true) && (int) $s->panel === 1 && $completeInt > 0;
            $externalCosts = $this->externalCosts($costs, $completeExt, $multi !== null);

            if ($codes === [self::UNKNOWN]) {
                $notes['unknown_country']++;
            }
            if (!in_array('ITA', $codes, true) && $completeInt > 0) {
                $notes['foreign_int']++;
                $notes['foreign_int_complete'] += $completeInt;
            }

            $ledger[] = $this->ledgerRow($s, $codes, $multi !== null, $isList, $usesInteractive, $completeInt, $completeExt, $externalCosts);

            foreach ($codes as $code) {
                // costi del paese: righe "Panel|ISO3" nei multicountry, tutte nelle ricerche singole
                $countryCosts = array_values(array_filter($externalCosts, function ($c) use ($code, $multi) {
                    return $multi === null || $c['country'] === $code;
                }));
                // complete esterne per paese non note nei multicountry
                $ext = ($multi === null && !$isList) ? $completeExt : null;
                $usesExternal = ($multi === null && !$isList) ? $completeExt > 0 : !empty($countryCosts);

                if ($code === 'ITA') {
                    $this->addItaly($italy, $s, $month, $usesInteractive, $usesExternal, $completeInt, $ext, $countryCosts);
                } else {
                    $this->addCountry($countries, $code, $s, $usesExternal, $ext, $countryCosts);
                }
            }
        }

        return [
            'italy' => $this->finishItaly($italy),
            'world' => $this->finishWorld($countries),
            'notes' => $notes,
            'ledger' => $this->sortLedger($ledger),
        ];
    }

    /**
     * Riga del dettaglio costi (modale): una per ricerca che ha usato
     * Interactive o panel esterni, con il dettaglio di ogni voce di costo.
     *
     * Stato: int = solo Interactive; missing = panel esterni senza costo
     * registrato; partial = qualche voce con solo CPI non calcolabile;
     * estimated = totale stimato da CPI x complete; ok = costi registrati.
     */
    private function ledgerRow($s, array $codes, bool $isMulti, bool $isList, bool $usesInteractive, int $completeInt, int $completeExt, array $externalCosts): ?array
    {
        $usesExternal = (!$isMulti && !$isList) ? $completeExt > 0 : !empty($externalCosts);
        if (!$usesInteractive && !$usesExternal) {
            return null;
        }

        $costInt = $usesInteractive ? $this->interactiveCost($s->bytes, $completeInt) : 0.0;
        $costExt = 0.0;
        $lines = [];
        $hasPending = false;
        $hasEstimated = false;

        foreach ($externalCosts as $c) {
            if ($c['value'] === null) {
                $hasPending = true;
            } else {
                $costExt += $c['value'];
            }
            if ($c['estimated']) {
                $hasEstimated = true;
            }
            $lines[] = [
                'panel'     => $c['panel'],
                'country'   => $c['country'] !== null ? self::countryInfo($c['country'])['name'] : null,
                'value'     => $c['value'],
                'estimated' => $c['estimated'],
                'cpi_saved' => $c['cpi_saved'],
                'complete'  => $c['complete'],
                'cpi'       => ($c['value'] !== null && $c['complete']) ? round($c['value'] / $c['complete'], 2) : null,
            ];
        }

        if (!$usesExternal) {
            $status = 'int';
        } elseif (empty($lines)) {
            $status = 'missing';
        } elseif ($hasPending) {
            $status = 'partial';
        } elseif ($hasEstimated) {
            $status = 'estimated';
        } else {
            $status = 'ok';
        }

        return [
            'prj'          => (string) $s->prj,
            'sur_id'       => (string) $s->sur_id,
            'description'  => trim((string) $s->description),
            'date'         => substr((string) $s->sur_date, 0, 10),
            'area'         => in_array('ITA', $codes, true) ? (count($codes) > 1 ? 'mixed' : 'ita') : 'world',
            'countries'    => array_map([self::class, 'countryInfo'], $codes),
            'list'         => $isList,
            'multi'        => $isMulti,
            'interactive'  => $usesInteractive ? ['bytes' => (int) $s->bytes, 'complete' => $completeInt, 'cost' => $costInt] : null,
            'external'     => $lines,
            'uses_external' => $usesExternal,
            'complete_ext' => (!$isMulti && !$isList) ? $completeExt : null,
            'cost_int'     => round($costInt, 2),
            'cost_ext'     => round($costExt, 2),
            'total'        => round($costInt + $costExt, 2),
            'status'       => $status,
        ];
    }

    private function sortLedger(array $ledger): array
    {
        $ledger = array_values(array_filter($ledger));
        usort($ledger, function ($a, $b) {
            return strcmp($b['date'], $a['date']);
        });

        return $ledger;
    }

    /** Costi esterni di una ricerca, con stima del totale quando c'e' solo il CPI */
    private function externalCosts($costs, int $completeExt, bool $isMulti): array
    {
        $single = $costs->count() === 1 && !$isMulti && $completeExt > 0;
        $out = [];

        foreach ($costs as $c) {
            list($panel, $country) = MulticountryService::splitCostKey($c->panel_name);
            $value = $c->costo_totale !== null ? (float) $c->costo_totale : null;
            $estimated = false;
            if ($value === null && $c->cpi !== null && $single) {
                $value = round((float) $c->cpi * $completeExt, 2);
                $estimated = true;
            }
            $out[] = [
                'panel'     => $panel,
                'country'   => $country,
                'value'     => $value,
                'estimated' => $estimated,
                'cpi_saved' => $c->cpi !== null ? (float) $c->cpi : null,
                // complete del panel note solo con un unico panel esterno
                'complete'  => $single || ($costs->count() === 1 && !$isMulti) ? $completeExt : null,
            ];
        }

        return $out;
    }

    /** Costo Interactive di una ricerca: 1 byte = 0,001 euro per ogni completa */
    private function interactiveCost($bytes, int $completeInt): float
    {
        return round(max(0, (int) $bytes) * $completeInt / 1000, 2);
    }

    private function countryCode($paese): string
    {
        $name = mb_strtolower(trim((string) $paese));
        if ($name === '' || $name === 'altro') {
            return self::UNKNOWN;
        }
        if (isset(self::COUNTRY_ALIASES[$name])) {
            return self::COUNTRY_ALIASES[$name];
        }
        foreach (MulticountryService::COUNTRIES as $code => $info) {
            if (mb_strtolower($info[0]) === $name) {
                return $code;
            }
        }

        return self::UNKNOWN;
    }

    public static function countryInfo(string $code): array
    {
        if ($code === self::UNKNOWN) {
            return ['code' => $code, 'name' => 'Non specificato', 'flag' => ''];
        }
        $info = MulticountryService::COUNTRIES[$code] ?? [$code, ''];

        return ['code' => $code, 'name' => $info[0], 'flag' => $info[1]];
    }

    /* ---------------- Italia ---------------- */

    private function emptyItaly(): array
    {
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[$m] = ['interactive' => 0, 'external' => 0, 'cost_int' => 0.0, 'cost_ext' => 0.0];
        }

        return [
            'surveys' => 0, 'only_int' => 0, 'only_ext' => 0, 'both' => 0, 'none' => 0,
            'complete_int' => 0, 'complete_ext' => 0,
            'cost_int' => 0.0, 'cost_int_complete' => 0, 'bytes_min' => null, 'bytes_max' => null,
            'cost_ext' => 0.0, 'cost_ext_complete' => 0, 'ext_with_cost' => 0, 'ext_surveys' => 0,
            'estimated' => 0, 'pending' => 0,
            'months' => $months, 'panels' => [],
        ];
    }

    private function addItaly(array &$it, $s, int $month, bool $int, bool $ext, int $completeInt, ?int $completeExt, array $costs): void
    {
        $it['surveys']++;
        if ($int && $ext) {
            $it['both']++;
        } elseif ($int) {
            $it['only_int']++;
        } elseif ($ext) {
            $it['only_ext']++;
        } else {
            $it['none']++;
        }

        if ($int) {
            $it['complete_int'] += $completeInt;
            $it['months'][$month]['interactive']++;
            $cost = $this->interactiveCost($s->bytes, $completeInt);
            if ($cost > 0) {
                $it['cost_int'] += $cost;
                $it['cost_int_complete'] += $completeInt;
                $it['months'][$month]['cost_int'] += $cost;
                $bytes = (int) $s->bytes;
                $it['bytes_min'] = $it['bytes_min'] === null ? $bytes : min($it['bytes_min'], $bytes);
                $it['bytes_max'] = max((int) $it['bytes_max'], $bytes);
            }
        }

        if ($ext) {
            $it['ext_surveys']++;
            $it['complete_ext'] += (int) $completeExt;
            $it['months'][$month]['external']++;
            $this->addCosts($it, $costs, $month);
        }
    }

    /** Somma i costi esterni di una ricerca nell'aggregato (Italia o paese) */
    private function addCosts(array &$agg, array $costs, ?int $month = null): void
    {
        $known = 0.0;
        $knownComplete = 0;
        $hasValue = false;

        foreach ($costs as $c) {
            $p = $c['panel'];
            if (!isset($agg['panels'][$p])) {
                $agg['panels'][$p] = ['name' => $p, 'surveys' => 0, 'cost' => 0.0, 'complete' => 0, 'cost_with_complete' => 0.0, 'pending' => 0];
            }
            $agg['panels'][$p]['surveys']++;

            if ($c['value'] === null) {
                $agg['panels'][$p]['pending']++;
                $agg['pending']++;
                continue;
            }
            $hasValue = true;
            $known += $c['value'];
            $agg['panels'][$p]['cost'] += $c['value'];
            if ($c['estimated']) {
                $agg['estimated']++;
            }
            if ($c['complete'] !== null && $c['complete'] > 0) {
                $agg['panels'][$p]['complete'] += $c['complete'];
                $agg['panels'][$p]['cost_with_complete'] += $c['value'];
                $knownComplete += $c['complete'];
            }
        }

        if ($hasValue) {
            $agg['ext_with_cost']++;
            $agg['cost_ext'] += $known;
            $agg['cost_ext_complete'] += $knownComplete;
            if ($month !== null) {
                $agg['months'][$month]['cost_ext'] += $known;
            }
        }
    }

    private function finishItaly(array $it): array
    {
        $panels = array_values(array_map(function ($p) {
            $p['cpi'] = $p['complete'] > 0 ? round($p['cost_with_complete'] / $p['complete'], 2) : null;
            return $p;
        }, $it['panels']));
        usort($panels, function ($a, $b) {
            return $b['cost'] <=> $a['cost'];
        });

        return [
            'kpi' => [
                'surveys'       => $it['surveys'],
                'interactive'   => $it['only_int'] + $it['both'],
                'external'      => $it['ext_surveys'],
                'only_int'      => $it['only_int'],
                'only_ext'      => $it['only_ext'],
                'both'          => $it['both'],
                'none'          => $it['none'],
                'complete_int'  => $it['complete_int'],
                'complete_ext'  => $it['complete_ext'],
                'cost_int'      => round($it['cost_int'], 2),
                'cost_ext'      => round($it['cost_ext'], 2),
                'cpi_int'       => $it['cost_int_complete'] > 0 ? round($it['cost_int'] / $it['cost_int_complete'], 2) : null,
                'bytes_min'     => $it['bytes_min'],
                'bytes_max'     => $it['bytes_max'],
                'cpi_ext'       => $it['cost_ext_complete'] > 0 ? round($this->costWithComplete($panels) / $it['cost_ext_complete'], 2) : null,
                'ext_with_cost' => $it['ext_with_cost'],
                'estimated'     => $it['estimated'],
                'pending'       => $it['pending'],
            ],
            'months' => array_values($it['months']),
            'panels' => $panels,
        ];
    }

    private function costWithComplete(array $panels): float
    {
        return array_sum(array_column($panels, 'cost_with_complete'));
    }

    /* ---------------- Resto del mondo ---------------- */

    private function addCountry(array &$countries, string $code, $s, bool $ext, ?int $completeExt, array $costs): void
    {
        if (!isset($countries[$code])) {
            $countries[$code] = self::countryInfo($code) + [
                'surveys' => 0, 'ext_surveys' => 0, 'complete_ext' => 0, 'complete_unknown' => 0,
                'cost_ext' => 0.0, 'cost_ext_complete' => 0, 'ext_with_cost' => 0,
                'estimated' => 0, 'pending' => 0, 'panels' => [],
            ];
        }
        $c = &$countries[$code];
        $c['surveys']++;
        if (!$ext) {
            return;
        }
        $c['ext_surveys']++;
        if ($completeExt === null) {
            $c['complete_unknown']++;
        } else {
            $c['complete_ext'] += $completeExt;
        }
        $this->addCosts($c, $costs);
    }

    private function finishWorld(array $countries): array
    {
        $list = [];
        $kpi = ['countries' => 0, 'surveys' => 0, 'ext_surveys' => 0, 'complete_ext' => 0, 'cost_ext' => 0.0, 'ext_with_cost' => 0, 'cost_ext_complete' => 0, 'cost_with_complete' => 0.0, 'pending' => 0];

        foreach ($countries as $c) {
            $panels = array_values(array_map(function ($p) {
                $p['cpi'] = $p['complete'] > 0 ? round($p['cost_with_complete'] / $p['complete'], 2) : null;
                return $p;
            }, $c['panels']));
            usort($panels, function ($a, $b) {
                return $b['cost'] <=> $a['cost'];
            });
            $withComplete = $this->costWithComplete($panels);

            $c['panels'] = $panels;
            $c['cost_ext'] = round($c['cost_ext'], 2);
            $c['cpi'] = $c['cost_ext_complete'] > 0 ? round($withComplete / $c['cost_ext_complete'], 2) : null;
            $list[] = $c;

            if ($c['code'] !== self::UNKNOWN) {
                $kpi['countries']++;
            }
            $kpi['surveys'] += $c['surveys'];
            $kpi['ext_surveys'] += $c['ext_surveys'];
            $kpi['complete_ext'] += $c['complete_ext'];
            $kpi['cost_ext'] += $c['cost_ext'];
            $kpi['ext_with_cost'] += $c['ext_with_cost'];
            $kpi['cost_ext_complete'] += $c['cost_ext_complete'];
            $kpi['cost_with_complete'] += $withComplete;
            $kpi['pending'] += $c['pending'];
        }

        // nazioni note per numero di ricerche, "Non specificato" sempre in fondo
        usort($list, function ($a, $b) {
            if (($a['code'] === self::UNKNOWN) !== ($b['code'] === self::UNKNOWN)) {
                return $a['code'] === self::UNKNOWN ? 1 : -1;
            }
            return [$b['surveys'], $b['cost_ext']] <=> [$a['surveys'], $a['cost_ext']];
        });

        $kpi['cost_ext'] = round($kpi['cost_ext'], 2);
        $kpi['cpi'] = $kpi['cost_ext_complete'] > 0 ? round($kpi['cost_with_complete'] / $kpi['cost_ext_complete'], 2) : null;
        unset($kpi['cost_with_complete'], $kpi['cost_ext_complete']);

        return ['kpi' => $kpi, 'countries' => $list];
    }
}
