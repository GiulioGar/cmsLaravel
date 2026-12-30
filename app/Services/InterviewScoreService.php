<?php

namespace App\Services;

/**
 * Voto di qualita' di un'intervista: ogni intervista parte da 100 e perde punti per ogni problema.
 *
 * Un solo problema non grave lascia l'intervista regolare; per essere anomala ne serve uno molto
 * grave o piu' d'uno. La somiglianza fra interviste non entra nel voto: resta in Controlla duplicati.
 *
 * Nessuna query e nessun salvataggio: i voti li scrive FieldQualityController.
 */
class InterviewScoreService
{
    // Chiavi salvate in t_user_quality.quality_tier, lette anche da Qualita' Panel e profilo utente
    const LABELS = ['regolare' => 'Regolare', 'incerta' => 'Da controllare', 'anomala' => 'Anomala', 'nessuno' => 'Non valutabile'];

    const REGULAR_MIN = 70;
    const CHECK_MIN   = 50;

    // [quota, punti tolti]: fra un punto e l'altro la penalita' cresce in modo graduale
    // Durata: 8 minuti su 10 = minima, 5 su 10 = media, 2 su 10 = alta
    const SPEED_CURVE = [[0.20, 60], [0.50, 30], [0.80, 5], [0.90, 0]];
    // Quota di griglie con una risposta sola, e quota di aperte senza senso
    const GRID_CURVE  = [[0.60, 0], [1.00, 20]];
    const OPEN_CURVE  = [[0.00, 0], [1.00, 55]];

    // Interviste con un numero di domande simile, con cui confrontare la durata
    const SPEED_SAMPLE   = 30;
    const SPEED_MIN      = 10;
    const SPEED_NEAR     = 0.05;
    const SHORT_SECONDS  = 60;
    const SHORT_SURVEY   = 180;
    const SHORT_POINTS   = 60;

    // Griglie: almeno 4 righe, e solo quelle in cui di solito le risposte sono varie
    const GRID_MIN_ROWS    = 4;
    const GRID_USUAL_FLAT  = 0.50;
    const GRID_MIN_COUNT   = 3;

    const OPEN_SINGLE_POINTS = 10;

    /**
     * @param array $interviews interviste della pagina, con open_total e open_suspicious
     * @param array $read       interviste lette da InterviewSimilarityService::readInterviews()
     *
     * @return array iid => ['score', 'tier', 'losses' => [['area','points','text']], 'checks' => [...]]
     */
    public function score(array $interviews, array $read): array
    {
        $speed  = $this->speed($interviews);
        $grids  = $this->grids($read);

        $result = [];
        foreach ($interviews as $iv) {
            $iid    = (string) $iv['iid'];
            $losses = array_values(array_filter([
                $this->speedLoss($iv, $speed[$iid] ?? null),
                $this->openLoss((int) ($iv['open_suspicious'] ?? 0), (int) ($iv['open_total'] ?? 0)),
                $this->gridLoss($grids[$iid] ?? null),
            ]));
            usort($losses, function ($a, $b) {
                return $b['points'] <=> $a['points'];
            });

            $checks = [
                'speed' => isset($speed[$iid]),
                'open'  => !empty($iv['open_total']),
                'grid'  => isset($grids[$iid]),
            ];
            // Senza nessun controllo possibile un 100 sarebbe ingannevole
            $score        = array_filter($checks) ? max(0, 100 - array_sum(array_column($losses, 'points'))) : null;
            $result[$iid] = [
                'score'  => $score,
                'tier'   => self::tier($score),
                'losses' => $losses,
                'checks' => $checks,
                'speed'  => $speed[$iid] ?? null,
                'grid'   => $grids[$iid] ?? null,
            ];
        }

        return $result;
    }

    public static function tier(?int $score): string
    {
        if ($score === null) {
            return 'nessuno';
        }

        return $score >= self::REGULAR_MIN ? 'regolare' : ($score >= self::CHECK_MIN ? 'incerta' : 'anomala');
    }

    // =========================================================================
    // DURATA
    // =========================================================================

    /**
     * Tempo per domanda di ognuno rispetto a chi ha fatto un numero simile di domande.
     * Cosi' un percorso piu' lungo o con piu' video non fa da riferimento per tutti.
     */
    private function speed(array $interviews): array
    {
        $byCount = [];
        $total   = 0;
        foreach ($interviews as $iv) {
            if ((int) $iv['loiSec'] > 0 && (int) $iv['questionsAnswered'] > 0) {
                $byCount[(int) $iv['questionsAnswered']][] = $iv['loiSec'] / $iv['questionsAnswered'];
                $total++;
            }
        }
        if ($total < self::SPEED_MIN) {
            return [];
        }

        $typical = [];
        foreach (array_keys($byCount) as $count) {
            $distances = [];
            foreach (array_keys($byCount) as $other) {
                $distances[$other] = abs($other - $count);
            }
            asort($distances);
            $values = [];
            foreach ($distances as $other => $distance) {
                if ($distance > $count * self::SPEED_NEAR && count($values) >= self::SPEED_SAMPLE) {
                    break;
                }
                $values = array_merge($values, $byCount[$other]);
            }
            $typical[$count] = $this->median($values);
        }

        $speed = [];
        foreach ($interviews as $iv) {
            $count = (int) $iv['questionsAnswered'];
            if ((int) $iv['loiSec'] > 0 && $count > 0) {
                $expected                    = $typical[$count] * $count;
                $speed[(string) $iv['iid']] = ['expected' => $expected, 'ratio' => $iv['loiSec'] / $expected];
            }
        }

        return $speed;
    }

    private function speedLoss(array $iv, ?array $speed): ?array
    {
        if ($speed === null) {
            return null;
        }
        $text = 'Ha impiegato ' . $this->minutes((int) $iv['loiSec']) . ', di solito servono circa ' . $this->minutes((int) round($speed['expected']));
        if ($iv['loiSec'] < self::SHORT_SECONDS && $speed['expected'] > self::SHORT_SURVEY) {
            return $this->loss('Durata', self::SHORT_POINTS, $text);
        }
        $points = self::curve(self::SPEED_CURVE, $speed['ratio']);

        return $points ? $this->loss('Durata', $points, $text . ' (' . round(100 * $speed['ratio']) . '%)') : null;
    }

    // =========================================================================
    // GRIGLIE
    // =========================================================================

    /** Per intervista: griglie valutabili e quelle compilate con una risposta sola (id domanda => risposta). */
    private function grids(array $read): array
    {
        $byInterview = $seen = $flat = [];
        foreach ($read as $iv) {
            $rows = [];
            foreach ($iv['answers'] as $key => $value) {
                if ($key[0] === 's') {
                    $rows[substr($key, 1, strpos($key, '.') - 1)][] = $value;
                }
            }
            foreach ($rows as $question => $values) {
                if (count($values) < self::GRID_MIN_ROWS) {
                    continue;
                }
                $isFlat                                   = count(array_unique($values)) === 1;
                $byInterview[$iv['iid']][$question]       = $isFlat ? (string) $values[0] : null;
                $seen[$question]                          = ($seen[$question] ?? 0) + 1;
                $flat[$question]                          = ($flat[$question] ?? 0) + ($isFlat ? 1 : 0);
            }
        }

        $result = [];
        foreach ($byInterview as $iid => $questions) {
            $counted = 0;
            $same    = [];
            foreach ($questions as $question => $answer) {
                // Se la maggioranza risponde sempre uguale e' la domanda a essere fatta cosi'
                if ($flat[$question] / $seen[$question] >= self::GRID_USUAL_FLAT) {
                    continue;
                }
                $counted++;
                if ($answer !== null) {
                    $same[(int) $question] = $answer;
                }
            }
            if ($counted >= self::GRID_MIN_COUNT) {
                $result[(string) $iid] = ['counted' => $counted, 'same' => count($same), 'answers' => $same];
            }
        }

        return $result;
    }

    private function gridLoss(?array $grid): ?array
    {
        if ($grid === null) {
            return null;
        }
        $points = self::curve(self::GRID_CURVE, $grid['same'] / $grid['counted']);

        return $points ? $this->loss('Griglie', $points, "Stessa risposta a tutte le righe in {$grid['same']} griglie su {$grid['counted']}") : null;
    }

    // =========================================================================
    // APERTE
    // =========================================================================

    private function openLoss(int $bad, int $total): ?array
    {
        if ($bad === 0) {
            return null;
        }
        if ($total === 1) {
            return $this->loss('Aperte', self::OPEN_SINGLE_POINTS, "L'unica risposta aperta sembra senza senso");
        }
        $points = max(1, self::curve(self::OPEN_CURVE, $bad / $total));
        $text   = $bad === 1 ? "1 risposta aperta su {$total} sembra" : "{$bad} risposte aperte su {$total} sembrano";

        return $this->loss('Aperte', $points, $text . ' senza senso');
    }

    /** Punti tolti per un valore, in linea retta fra i punti della curva. */
    public static function curve(array $curve, float $value): int
    {
        $previous = null;
        foreach ($curve as list($at, $points)) {
            if ($value <= $at) {
                if ($previous === null) {
                    return $points;
                }

                return (int) round($previous[1] + ($points - $previous[1]) * ($value - $previous[0]) / ($at - $previous[0]));
            }
            $previous = [$at, $points];
        }

        return $previous[1];
    }

    private function loss(string $area, int $points, string $text): array
    {
        return ['area' => $area, 'points' => $points, 'text' => $text];
    }

    private function minutes(int $seconds): string
    {
        return $seconds < 60 ? "{$seconds} secondi" : intdiv($seconds, 60) . ' min' . ($seconds % 60 ? ' ' . ($seconds % 60) . ' s' : '');
    }

    private function median(array $values): float
    {
        sort($values);
        $n = count($values);

        return $n % 2 ? (float) $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
    }
}
