<?php

namespace App\Services;

/**
 * Sintesi del field per la Panoramica, costruita a regole dai contatori di
 * PanoramicaService::getSummary() e resa dal partial panoramica-digest:
 * com'e' andata a chi ha iniziato (esiti) e, stato per stato, da quali domande si esce (tappe).
 * Solo descrizione dei numeri: nessuna soglia, nessun allarme.
 */
class PanoramicaDigestService
{
    const OUTCOMES = [
        'complete'  => ['label' => 'Complete',    'help' => 'hanno finito l\'intervista',                          'icon' => 'fas fa-check'],
        'screenout' => ['label' => 'Screenout',   'help' => 'non rientrano fra le persone cercate',               'icon' => 'fas fa-bullseye'],
        'quotafull' => ['label' => 'Quota full',  'help' => 'il loro gruppo aveva già abbastanza interviste',     'icon' => 'fas fa-arrow-trend-up'],
        'sospese'   => ['label' => 'Sospese',     'help' => 'hanno iniziato ma non hanno ancora finito',          'icon' => 'fas fa-hourglass-half'],
        'bloccate'  => ['label' => 'Bloccate',    'help' => 'l\'intervista si è bloccata prima della fine',       'icon' => 'fas fa-ban'],
    ];

    /** Come l'assistente introduce ogni stato di uscita */
    const INTROS = [
        'screenout' => ['noun' => 'screenout',            'where' => 'dove escono'],
        'quotafull' => ['noun' => 'quota full',           'where' => 'dove escono'],
        'sospese'   => ['noun' => 'interviste sospese',   'where' => 'l\'ultima domanda a cui hanno risposto'],
        'bloccate'  => ['noun' => 'interviste bloccate',  'where' => 'dove si sono bloccate'],
    ];

    /** @var ExitFilterService */
    private $exitFilter;

    public function __construct(ExitFilterService $exitFilter)
    {
        $this->exitFilter = $exitFilter;
    }

    /**
     * @return array files, complete, outcomes, figures (100 figure per esito) e statuses:
     *               per ogni stato le sue tappe e unplaced (uscite senza domanda registrata)
     */
    public function build(array $summary, array $catalog, array $order = []): array
    {
        $files = (int) ($summary['files'] ?? 0);
        $outcomes = [];
        foreach (self::OUTCOMES as $key => $info) {
            $n = (int) ($summary[$key] ?? 0);
            if ($n > 0) {
                $outcomes[$key] = $info + ['n' => $n, 'share' => $files > 0 ? $n / $files : 0];
            }
        }

        $statuses = [];
        foreach (self::INTROS as $key => $intro) {
            if (isset($outcomes[$key])) {
                $stops = $this->stops($key, $outcomes[$key]['n'], $summary, $catalog, $order);
                $statuses[$key] = $outcomes[$key] + $intro + [
                    'stops'    => $stops,
                    'unplaced' => max(0, $outcomes[$key]['n'] - array_sum(array_column($stops, 'n'))),
                ];
            }
        }

        return [
            'files'    => $files,
            'complete' => (int) ($summary['complete'] ?? 0),
            'outcomes' => $outcomes,
            'figures'  => $this->figures($outcomes),
            'statuses' => $statuses,
        ];
    }

    /** Domande da cui si esce con uno stato, nell'ordine del questionario, con quante uscite restano dopo ognuna */
    private function stops(string $key, int $total, array $summary, array $catalog, array $order): array
    {
        $byId = $position = [];
        foreach (array_values($catalog) as $i => $question) {
            $byId[$question['id']] = $question;
            $position[$question['id']] = $i;
        }
        $position = $order['position'] ?? $position; // comprende anche le domande che non sono nel menu

        $stops = [];
        foreach ($summary['per_question'] ?? [] as $qid => $stats) {
            $n = (int) ($stats[$key] ?? 0);
            if ($n === 0) {
                continue;
            }

            // Pagine informative e simili non sono nel menu: stanno dopo l'ultima domanda che le precede
            $at = $position[$qid] ?? -1;
            if (!isset($position[$qid])) {
                foreach ($position as $id => $i) {
                    if ($id < $qid) {
                        $at = max($at, $i + 0.5);
                    }
                }
            }
            $stops[] = [
                'qid'       => (int) $qid,
                'at'        => $at,
                'question'  => $byId[$qid] ?? null,
                'label'     => ExitQuestionService::label((int) $qid, $byId + ($order['labels'] ?? [])),
                'n'         => $n,
                'share'     => $n / $total,
                'filter'    => $this->exitFilter->explain($key, (int) $qid, $summary, $byId[$qid] ?? null),
            ];
        }
        usort($stops, function ($a, $b) {
            return [$a['at'], $a['qid']] <=> [$b['at'], $b['qid']];
        });

        $max = $stops ? max(array_column($stops, 'n')) : 0;
        $left = $total;
        foreach ($stops as &$stop) {
            $stop['top'] = $stop['n'] === $max;
            $max = $stop['top'] ? null : $max; // una sola, anche a parita'
            $left -= $stop['n'];
            $stop['left'] = max(0, $left);
        }

        return $stops;
    }

    /** 100 figure divise fra gli esiti, col metodo dei resti piu' alti (la somma fa sempre 100) */
    private function figures(array $outcomes): array
    {
        $figures = $rest = [];
        foreach ($outcomes as $key => $outcome) {
            $exact = 100 * $outcome['share'];
            $figures[$key] = (int) floor($exact);
            $rest[$key] = $exact - $figures[$key];
        }
        arsort($rest);
        $missing = $outcomes ? 100 - array_sum($figures) : 0;
        foreach (array_slice(array_keys($rest), 0, max(0, $missing)) as $key) {
            $figures[$key]++;
        }

        return $figures;
    }

    public static function num(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    /** "il 37%", "l'8%": percentuale arrotondata con l'articolo giusto, gia' in HTML */
    public static function about(float $share): string
    {
        $p = (int) round(100 * $share);
        if ($p === 0) {
            return '<b>meno dell\'1%</b>';
        }

        return (in_array($p, [1, 8, 11], true) || ($p >= 80 && $p < 90) ? 'l\'' : 'il ') . '<b>' . $p . '%</b>';
    }

    /** Percentuale con al massimo un decimale; 99,97% non diventa 100% e 0,02% non diventa 0% */
    public static function pct(float $share): string
    {
        $value = round(100 * $share, 1);
        if ($share < 1 && $value >= 100) {
            $value = 99.9;
        } elseif ($share > 0 && $value <= 0) {
            $value = 0.1;
        }

        return str_replace(',0', '', number_format($value, 1, ',', '')) . '%';
    }
}
