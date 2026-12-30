<?php

namespace App\Services;

/**
 * Quale risposta fa uscire (screenout/quotafull) da una domanda a scelta.
 *
 * Si ricava dai contatori di PanoramicaService::getSummary() confrontando chi esce
 * con chi prosegue, mai dalle sole risposte di chi esce: la piu' frequente fra loro
 * puo' essere molto scelta anche da chi va avanti. Usato da Sintesi, scheda domanda
 * di Panoramica e card Uscite di FieldControl, che cosi' dicono la stessa cosa.
 */
class ExitFilterService
{
    /** Stati che fermano l'intervista sulla domanda */
    const STOPS = ['screenout', 'quotafull', 'sospese', 'bloccate'];

    /** Stati con un vero filtro: sospese e bloccate non escono per una risposta */
    const FILTERS = ['screenout', 'quotafull'];

    const MIN_PEOPLE = 5;

    /** Sotto questo numero di persone che proseguono i limiti di un intervallo sarebbero casuali */
    const MIN_RANGE = 50;

    /** Oltre questo numero di valori diversi i numeri sono raccolti in fasce di dieci */
    const MAX_VALUES = 12;

    /** Distanza minima fra chi esce e chi prosegue per parlare di filtro */
    const MIN_GAP = 0.5;

    /**
     * kind:
     *  - chosen:  esce chi sceglie una delle 'answers'
     *  - missing: esce chi non sceglie nessuna delle 'answers'
     *  - unclear: nessuna risposta separa i due gruppi; in 'answers' la piu' frequente fra chi esce
     *  - end:     quasi nessuno prosegue, manca il confronto
     *  - few:     troppe poche uscite
     *  - type:    non e' una domanda a scelta ne' un numero
     *
     * 'title', 'rows' e 'note' sono pronti da mostrare: tutte le risposte date da chi esce qui, con
     * persone e quota; 'hot' segna quelle che fanno uscire, 'head' e' un'intestazione fra le righe.
     *
     * @return array|null null se su questa domanda non esce nessuno
     */
    public function explain(string $key, int $qid, array $summary, ?array $question): ?array
    {
        $stats = $summary['per_question'][$qid] ?? [];
        $exitN = (int) ($stats[$key] ?? 0);
        if ($exitN === 0) {
            return null;
        }

        // chi prosegue = arrivati alla domanda meno chi si e' fermato li' (qualsiasi stato)
        $passN = (int) ($stats['reached'] ?? 0);
        foreach (self::STOPS as $stop) {
            $passN -= (int) ($stats[$stop] ?? 0);
        }
        $passN = max(0, $passN);

        $isNumber = $question !== null && $question['type'] === 'open'
            && array_sum($summary['exit_numbers'][$key][$qid] ?? []) >= 0.9 * $exitN;
        $isChoice = $question !== null && $question['type'] === 'choice';
        $rates = $isChoice ? $this->rates($key, $qid, $exitN, $passN, $summary, $question['options']) : [];
        // Risposta singola: piu' opzioni possono far uscire ognuna una parte delle persone
        $isSingle = $isNumber || array_sum($summary['answer_counts'][$qid] ?? []) <= (int) ($stats['reached'] ?? 0);

        $result = function (string $kind, array $answers = []) use ($key, $qid, $exitN, $passN, $summary, $isNumber, $isSingle, $rates) {
            $answers = array_values($answers);
            $rows = $isNumber
                ? $this->numberRows($answers, $summary['exit_numbers'][$key][$qid])
                : $this->choiceRows($kind, $answers, $rates, $exitN);
            $counted = array_sum(array_column($rows, 'n'));
            if ($rows && $isSingle && $kind !== 'missing' && $counted < $exitN) {
                $rows[] = ['labels' => ['Senza risposta registrata'], 'n' => $exitN - $counted, 'hot' => false];
            }

            return [
                'kind' => $kind, 'exit_n' => $exitN, 'pass_n' => $passN, 'answers' => $answers,
                'title' => $this->title($kind, $key, count($answers)),
                'note' => $isSingle || $counted <= $exitN ? '' : 'Si potevano dare più risposte: il totale supera il 100%.',
                'rows' => array_map(function ($row) use ($exitN) {
                    return isset($row['head']) ? $row : $row + ['share' => $row['n'] / $exitN];
                }, $rows),
            ];
        };

        if ((!$isChoice && !$isNumber) || ($isChoice && !$rates)) {
            return $result('type');
        }
        if ($exitN < self::MIN_PEOPLE) {
            return $result('few');
        }
        if ($passN < self::MIN_PEOPLE) {
            return $result('end');
        }

        if ($isNumber) {
            $range = $this->outOfRange($key, $qid, $exitN, $passN, $summary);

            return $result($range ? 'chosen' : 'unclear', $range);
        }

        $answers = $rates;
        $group = $isSingle ? $this->exclusiveGroup($answers, $exitN) : [];
        if ($group) {
            return $result('chosen', $group);
        }

        $chosen = null;
        foreach ($answers as $a) {
            if ($chosen === null || $a['exit'] - $a['pass'] > $chosen['exit'] - $chosen['pass']) {
                $chosen = $a;
            }
        }
        $missing = $this->missing($answers);
        $chosenGap = $chosen['exit'] - $chosen['pass'];
        $missingGap = $missing ? $missing[0]['pass'] - $missing[0]['exit'] : 0;

        if ($chosenGap >= self::MIN_GAP && $chosenGap >= $missingGap) {
            return $result('chosen', [$chosen]);
        }
        if ($missingGap >= self::MIN_GAP) {
            return $result('missing', $missing);
        }

        usort($answers, function ($a, $b) {
            return $b['n'] <=> $a['n'];
        });

        return $result('unclear', $answers[0]['n'] > 0 ? [$answers[0]] : []);
    }

    private function title(string $kind, string $key, int $count): string
    {
        $isQuota = $key === 'quotafull';
        switch ($kind) {
            case 'chosen':
                return ($isQuota ? 'Quota già piena per chi risponde' : 'Esce chi risponde') . ($count > 1 ? ' una di queste' : '');
            case 'missing':
                return 'Esce chi non sceglie' . ($count > 1 ? ' nessuna di queste' : '');
            case 'unclear':
                return ($isQuota ? 'Le quote piene qui non dipendono da una risposta sola.' : 'Qui non c\'è una risposta sola che fa uscire.');
            case 'few':
                return 'Ancora poche uscite per capire quale risposta conta.';
            case 'end':
                return 'Da qui non prosegue quasi nessuno: non si può dire quale risposta conta.';
            default:
                return 'Non è una domanda a scelta: non c\'è una risposta precisa da indicare.';
        }
    }

    /** Tutte le risposte date da chi esce, prima quelle che lo fanno uscire */
    private function choiceRows(string $kind, array $hot, array $rates, int $exitN): array
    {
        $rows = [];
        if ($kind === 'missing') {
            // conta chi NON le ha scelte
            $n = max(0, $exitN - array_sum(array_column($hot, 'n')));
            $rows[] = ['labels' => array_column($hot, 'label'), 'n' => $n, 'hot' => true];
        }
        $given = array_filter($rates, function ($a) {
            return $a['n'] > 0;
        });
        if ($rows && $given) {
            $rows[] = ['head' => 'Hanno scelto invece'];
        }

        $hotLabels = $kind === 'chosen' ? array_column($hot, 'label') : [];
        usort($given, function ($a, $b) use ($hotLabels) {
            return [in_array($b['label'], $hotLabels, true), $b['n']] <=> [in_array($a['label'], $hotLabels, true), $a['n']];
        });
        foreach ($given as $a) {
            $rows[] = ['labels' => [$a['label']], 'n' => $a['n'], 'hot' => in_array($a['label'], $hotLabels, true)];
        }

        return $rows;
    }

    /** Numeri: i limiti che fanno uscire e chi sta in mezzo; senza limiti, i valori uno per uno o a fasce */
    private function numberRows(array $hot, array $numbers): array
    {
        $rows = [];
        if ($hot) {
            $low = $high = null;
            foreach ($hot as $a) {
                $rows[] = ['labels' => [$a['label']], 'n' => $a['n'], 'hot' => true];
                if (strpos($a['label'], 'Meno') === 0) {
                    $low = $a['limit'];
                } else {
                    $high = $a['limit'];
                }
            }
            $middle = array_sum($numbers) - array_sum(array_column($hot, 'n'));
            if ($middle > 0) {
                $label = $low === null ? $high . ' o meno' : ($high === null ? $low . ' o più' : 'Da ' . $low . ' a ' . $high);
                $rows[] = ['labels' => [$label], 'n' => $middle, 'hot' => false];
            }

            return $rows;
        }

        $groups = [];
        foreach ($numbers as $value => $n) {
            $from = count($numbers) > self::MAX_VALUES ? 10 * intdiv($value, 10) : $value;
            $groups[$from] = ($groups[$from] ?? 0) + $n;
        }
        ksort($groups);
        foreach ($groups as $from => $n) {
            $label = count($numbers) > self::MAX_VALUES ? 'Da ' . $from . ' a ' . ($from + 9) : (string) $from;
            $rows[] = ['labels' => [$label], 'n' => $n, 'hot' => false];
        }

        return $rows;
    }

    /** Per ogni opzione: quanti la scelgono fra chi esce e quota fra chi esce e chi prosegue */
    private function rates(string $key, int $qid, int $exitN, int $passN, array $summary, array $options): array
    {
        $answers = [];
        foreach ($options as $idx => $label) {
            if ($label === '') {
                continue;
            }
            $passed = (int) ($summary['answer_counts'][$qid][$idx] ?? 0);
            foreach (self::STOPS as $stop) {
                $passed -= (int) ($summary['exit_answers'][$stop][$qid][$idx] ?? 0);
            }
            $n = (int) ($summary['exit_answers'][$key][$qid][$idx] ?? 0);
            $answers[] = [
                'label'  => $label,
                'n'      => $n,
                'passed' => max(0, $passed),
                'exit'   => $n / $exitN,
                'pass'   => max(0, $passed) / max(1, $passN),
            ];
        }

        return $answers;
    }

    /**
     * Numeri (es. eta'): esce chi e' sotto o sopra un certo valore. Il limite e' il punto
     * piu' estremo oltre il quale si trova solo chi esce (1% di eccezioni).
     */
    private function outOfRange(string $key, int $qid, int $exitN, int $passN, array $summary): array
    {
        $passed = $summary['number_counts'][$qid] ?? [];
        foreach (self::STOPS as $stop) {
            foreach ($summary['exit_numbers'][$stop][$qid] ?? [] as $value => $n) {
                $passed[$value] = ($passed[$value] ?? 0) - $n;
            }
        }
        $passed = array_filter($passed, function ($n) {
            return $n > 0;
        });
        if (array_sum($passed) < self::MIN_RANGE) {
            return [];
        }

        // Da un estremo verso l'interno: vale l'ultimo limite che lascia fuori (quasi) solo chi esce
        $exits = $summary['exit_numbers'][$key][$qid];
        $values = array_keys($passed + $exits);
        sort($values);
        $answers = [];
        foreach (['Meno di ' => $values, 'Più di ' => array_reverse($values)] as $label => $ordered) {
            $n = $out = 0;
            $best = null;
            foreach ($ordered as $limit) {
                if ($n > 0 && $out <= 0.01 * $n) {
                    $best = ['label' => $label . $limit, 'limit' => $limit, 'n' => $n, 'passed' => $out, 'exit' => $n / $exitN, 'pass' => $out / $passN];
                }
                $n += $exits[$limit] ?? 0;
                $out += $passed[$limit] ?? 0;
            }
            if ($best) {
                $answers[] = $best;
            }
        }
        usort($answers, function ($a, $b) {
            return $b['n'] <=> $a['n'];
        });

        return array_sum(array_column($answers, 'n')) >= self::MIN_GAP * $exitN ? $answers : [];
    }

    /**
     * Opzioni con cui (quasi) nessuno prosegue e che insieme spiegano almeno il 90% delle uscite.
     * Vuoto se ne basta una sola: ci pensa il confronto normale.
     */
    private function exclusiveGroup(array $answers, int $exitN): array
    {
        $group = array_filter($answers, function ($a) {
            return $a['n'] > 0 && $a['passed'] <= 0.05 * ($a['passed'] + $a['n']);
        });
        usort($group, function ($a, $b) {
            return $b['n'] <=> $a['n'];
        });
        if (count($group) < 2 || $group[0]['exit'] >= 0.95 || array_sum(array_column($group, 'n')) < 0.9 * $exitN) {
            return [];
        }

        return $group;
    }

    /**
     * Opzioni "richieste": chi prosegue le sceglie, chi esce quasi mai.
     * Somma delle scelte di chi esce <= 10%: almeno il 90% non ne ha scelta nessuna.
     */
    private function missing(array $answers): array
    {
        $required = array_filter($answers, function ($a) {
            return $a['exit'] <= 0.05 && $a['pass'] >= 0.2;
        });
        usort($required, function ($a, $b) {
            return $b['pass'] <=> $a['pass'];
        });

        $missing = [];
        $sum = 0.0;
        foreach ($required as $a) {
            $sum += $a['exit'];
            if ($sum > 0.10) {
                break;
            }
            $missing[] = $a;
        }

        return $missing;
    }
}
