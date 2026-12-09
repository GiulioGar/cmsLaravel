<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Modello del costo per completa dei panel esterni in Italia, usato per
 * stimare quanto sarebbero costate con un panel esterno le complete fatte
 * con il panel Interactive.
 *
 * Ricalcolato a ogni richiesta sui costi registrati in t_panel_control_costs,
 * quindi si aggiorna da solo quando si registrano nuovi costi.
 *
 *   ln(CPI) = a + b * durata + c * ln(IR)
 *
 * - Dati: ricerche italiane dal 2024, non "Da lista", con complete esterne,
 *   durata e IR noti e costo esterno completo (somma dei costi totali di tutti
 *   i panel, oppure CPI x complete se il panel esterno e' uno solo).
 * - Pesi: radice delle complete esterne (le ricerche grandi contano di piu'
 *   senza schiacciare le altre) e pesi robusti di Huber, che attenuano i
 *   preventivi fuori scala (target di nicchia, poche complete).
 * - Vincoli: b >= 0 (piu' durata non puo' costare meno) e c <= 0 (IR piu'
 *   basso non puo' costare meno); se i dati li violano il termine va a 0.
 * - Stima: exp(...) corretta con lo smearing di Duan (il log sottostima la
 *   media); forbice dal 25 al 75 percentile dei residui.
 */
class PanelSavingsModel
{
    const FIRST_YEAR = 2024;
    const MIN_SURVEYS = 15;
    const HUBER_K = 1.345;

    /** @var array|null */
    private $model;

    public function get(): array
    {
        if ($this->model === null) {
            $this->model = $this->fit($this->trainingSet());
        }

        return $this->model;
    }

    /**
     * CPI esterno stimato per durata (minuti) e IR (%), con forbice.
     * Fuori dall'intervallo dei dati si usa il valore limite (niente estrapolazioni).
     */
    public function predict(float $loi, float $ir): ?array
    {
        $m = $this->get();
        if (!$m['ok'] || $loi <= 0 || $ir <= 0) {
            return null;
        }
        $x1 = min(max($loi, $m['loi_range'][0]), $m['loi_range'][1]);
        $x2 = min(max($ir, $m['ir_range'][0]), $m['ir_range'][1]);
        $core = $m['coef'][0] + $m['coef'][1] * $x1 + $m['coef'][2] * log($x2);

        return [
            'cpi'  => round(exp($core) * $m['smearing'], 2),
            'low'  => round(exp($core + $m['q25']), 2),
            'high' => round(exp($core + $m['q75']), 2),
        ];
    }

    private function trainingSet(): array
    {
        $surveys = DB::table('t_panel_control')
            ->select('prj', 'sur_id', 'durata', 'red_surv', 'complete_ext')
            ->where('paese', 'Italia')
            ->where('sur_date', '>=', self::FIRST_YEAR . '-01-01')
            ->where('panel', '<>', 2)
            ->where('complete_ext', '>', 0)
            ->where('durata', '>', 0)
            ->where('red_surv', '>', 0)
            ->get();
        if ($surveys->isEmpty()) {
            return [];
        }

        $costs = DB::table('t_panel_control_costs')
            ->select('prj', 'sur_id', 'panel_name', 'cpi', 'costo_totale', 'updated_at')
            ->whereIn('sur_id', $surveys->pluck('sur_id')->unique()->all())
            ->get()
            ->groupBy(function ($c) {
                return $c->prj . '|' . $c->sur_id;
            });

        $points = [];
        foreach ($surveys as $s) {
            $rows = MulticountryService::activeCosts($costs->get($s->prj . '|' . $s->sur_id, collect()));
            if ($rows->isEmpty()) {
                continue;
            }
            $completeExt = (int) $s->complete_ext;
            if ($rows->every(function ($c) { return $c->costo_totale !== null; })) {
                $total = (float) $rows->sum('costo_totale');
            } elseif ($rows->count() === 1 && $rows[0]->cpi !== null) {
                $total = (float) $rows[0]->cpi * $completeExt;
            } else {
                continue;
            }
            $cpi = $total / $completeExt;
            if ($cpi <= 0) {
                continue;
            }
            $points[] = [
                'loi'     => (float) $s->durata,
                'ir'      => min(100.0, (float) $s->red_surv),
                'cpi'     => $cpi,
                'n'       => $completeExt,
                'updated' => (string) $rows->max('updated_at'),
            ];
        }

        return $points;
    }

    private function fit(array $points): array
    {
        $n = count($points);
        $base = ['ok' => false, 'surveys' => $n, 'min_surveys' => self::MIN_SURVEYS];
        if ($n < self::MIN_SURVEYS) {
            return $base;
        }

        $X = [];
        $y = [];
        $w0 = [];
        foreach ($points as $p) {
            $X[] = [1.0, $p['loi'], log($p['ir'])];
            $y[] = log($p['cpi']);
            $w0[] = sqrt($p['n']);
        }

        // termini attivi: si tolgono quelli con il segno sbagliato e si rifa' il fit
        $active = [true, true, true];
        for ($round = 0; $round < 3; $round++) {
            list($coef, $w) = $this->robustFit($X, $y, $w0, $active);
            $changed = false;
            if ($active[1] && $coef[1] < 0) {
                $active[1] = false;
                $changed = true;
            }
            if ($active[2] && $coef[2] > 0) {
                $active[2] = false;
                $changed = true;
            }
            if (!$changed) {
                break;
            }
        }

        $res = [];
        $sw = 0.0;
        $smear = 0.0;
        $ssr = 0.0;
        $sst = 0.0;
        $meanY = array_sum($y) / $n;
        foreach ($X as $i => $x) {
            $r = $y[$i] - ($coef[0] + $coef[1] * $x[1] + $coef[2] * $x[2]);
            $res[] = $r;
            $sw += $w[$i];
            $smear += $w[$i] * exp($r);
            $ssr += $r * $r;
            $sst += ($y[$i] - $meanY) ** 2;
        }

        $totalCost = 0.0;
        $totalComplete = 0;
        foreach ($points as $p) {
            $totalCost += $p['cpi'] * $p['n'];
            $totalComplete += $p['n'];
        }

        return [
            'ok'          => true,
            'surveys'     => $n,
            'min_surveys' => self::MIN_SURVEYS,
            'coef'        => $coef,
            'smearing'    => $sw > 0 ? $smear / $sw : 1.0,
            'q25'         => $this->quantile($res, .25),
            'q75'         => $this->quantile($res, .75),
            'loi_range'   => [min(array_column($points, 'loi')), max(array_column($points, 'loi'))],
            'ir_range'    => [min(array_column($points, 'ir')), max(array_column($points, 'ir'))],
            'r2'          => $sst > 0 ? round(1 - $ssr / $sst, 2) : null,
            // effetti leggibili: +% CPI per minuto in piu', +% CPI se l'IR si dimezza
            'loi_effect'  => round((exp($coef[1]) - 1) * 100, 1),
            'ir_effect'   => round((pow(2, -$coef[2]) - 1) * 100, 1),
            'cpi_mean'    => $totalComplete > 0 ? round($totalCost / $totalComplete, 2) : null,
            'updated_at'  => substr((string) max(array_column($points, 'updated')), 0, 10),
        ];
    }

    /** Minimi quadrati pesati iterati con pesi di Huber; termini non attivi a 0 */
    private function robustFit(array $X, array $y, array $w0, array $active): array
    {
        $w = $w0;
        $coef = [0.0, 0.0, 0.0];
        for ($iter = 0; $iter < 20; $iter++) {
            $next = $this->wls($X, $y, $w, $active);
            $res = [];
            foreach ($X as $i => $x) {
                $res[] = $y[$i] - ($next[0] + $next[1] * $x[1] + $next[2] * $x[2]);
            }
            $med = $this->quantile($res, .5);
            $mad = $this->quantile(array_map(function ($r) use ($med) { return abs($r - $med); }, $res), .5);
            $scale = max(1.4826 * $mad, 1e-6);
            foreach ($res as $i => $r) {
                $u = abs($r) / ($scale * self::HUBER_K);
                $w[$i] = $w0[$i] * ($u <= 1 ? 1.0 : 1.0 / $u);
            }
            $delta = abs($next[0] - $coef[0]) + abs($next[1] - $coef[1]) + abs($next[2] - $coef[2]);
            $coef = $next;
            if ($delta < 1e-7) {
                break;
            }
        }

        return [$coef, $w];
    }

    /** Minimi quadrati pesati sulle sole colonne attive (Gauss-Jordan) */
    private function wls(array $X, array $y, array $w, array $active): array
    {
        $cols = array_keys(array_filter($active));
        $k = count($cols);
        $A = array_fill(0, $k, array_fill(0, $k, 0.0));
        $B = array_fill(0, $k, 0.0);
        foreach ($X as $i => $x) {
            foreach ($cols as $a => $ca) {
                $B[$a] += $w[$i] * $x[$ca] * $y[$i];
                foreach ($cols as $b => $cb) {
                    $A[$a][$b] += $w[$i] * $x[$ca] * $x[$cb];
                }
            }
        }
        for ($i = 0; $i < $k; $i++) {
            $pivot = $A[$i][$i];
            if (abs($pivot) < 1e-12) {
                continue;
            }
            for ($j = 0; $j < $k; $j++) {
                $A[$i][$j] /= $pivot;
            }
            $B[$i] /= $pivot;
            for ($r = 0; $r < $k; $r++) {
                if ($r === $i) {
                    continue;
                }
                $f = $A[$r][$i];
                for ($j = 0; $j < $k; $j++) {
                    $A[$r][$j] -= $f * $A[$i][$j];
                }
                $B[$r] -= $f * $B[$i];
            }
        }

        $coef = [0.0, 0.0, 0.0];
        foreach ($cols as $a => $ca) {
            $coef[$ca] = $B[$a];
        }

        return $coef;
    }

    private function quantile(array $values, float $q): float
    {
        sort($values);
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }
        $pos = ($n - 1) * $q;
        $lo = (int) floor($pos);
        $hi = (int) ceil($pos);

        return $values[$lo] + ($values[$hi] - $values[$lo]) * ($pos - $lo);
    }
}
