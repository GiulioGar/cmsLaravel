<?php

namespace App\Services;

/**
 * Sintesi del field per la Panoramica: messaggi brevi, in tono colloquiale,
 * costruiti a regole dai contatori di PanoramicaService::getSummary().
 * Solo descrizione dei numeri: nessuna soglia, nessun allarme.
 *
 * Ogni messaggio e' un elenco di parti, rese dal partial panoramica-digest:
 *   ['t' => testo]                       testo semplice
 *   ['b' => testo]                       testo in evidenza
 *   ['q' => id, 'code' => .., 'text' => ..] domanda (cliccabile se nel menu)
 *   ['a' => etichetta]                   risposta
 */
class PanoramicaDigestService
{
    /** Ordine e testi degli stati di uscita raccontati nella sintesi */
    private const EXITS = [
        'screenout' => ['icon' => 'fas fa-bullseye',       'tone' => 'screenout'],
        'quotafull' => ['icon' => 'fas fa-arrow-trend-up', 'tone' => 'quotafull'],
        'sospese'   => ['icon' => 'fas fa-hourglass-half', 'tone' => 'sospese'],
        'bloccate'  => ['icon' => 'fas fa-ban',            'tone' => 'bloccate'],
    ];

    public function build(array $summary, array $catalog, bool $countryFilter = false): array
    {
        $files = (int) ($summary['files'] ?? 0);
        $messages = [];

        if ($files === 0) {
            return [[
                'icon' => 'ai', 'tone' => 'intro',
                'parts' => [['t' => 'Qui non ci sono ancora interviste. Appena arrivano ti racconto come sta andando il field.']],
            ]];
        }

        $byId = [];
        foreach ($catalog as $q) {
            $byId[$q['id']] = $q;
        }

        $messages[] = $this->overview($summary, $files, $countryFilter);

        foreach (array_keys(self::EXITS) as $key) {
            $message = $this->exitMessage($key, $summary, $byId);
            if ($message !== null) {
                $messages[] = $message;
            }
        }

        $messages[] = [
            'icon' => 'fas fa-hand-pointer', 'tone' => 'hint',
            'parts' => [['t' => 'Clicca sul nome di una domanda per aprirne il dettaglio, oppure sceglila dal menu a sinistra. Per tornare qui usa "Sintesi del field" in cima al menu.']],
        ];

        return $messages;
    }

    private function overview(array $summary, int $files, bool $countryFilter): array
    {
        $labels = [
            'complete'  => ['complete', 'completa'],
            'screenout' => ['screenout', 'screenout'],
            'quotafull' => ['quota full', 'quota full'],
            'sospese'   => ['sospese', 'sospesa'],
            'bloccate'  => ['bloccate', 'bloccata'],
        ];

        $items = [];
        foreach ($labels as $key => $names) {
            $n = (int) ($summary[$key] ?? 0);
            if ($n > 0) {
                $items[] = $this->num($n) . ' ' . ($n === 1 ? $names[1] : $names[0]);
            }
        }

        $parts = [
            ['t' => 'Ciao! Ho letto le '],
            ['b' => $this->num($files) . ' interviste'],
            ['t' => $countryFilter ? ' di questo paese. ' : ' arrivate finora. '],
        ];

        if (!empty($items)) {
            $parts[] = ['t' => 'Al momento ci sono '];
            $parts[] = ['b' => $this->joinList($items)];
            $parts[] = ['t' => '.'];
        }

        $complete = (int) ($summary['complete'] ?? 0);
        if ($complete > 0) {
            $parts[] = ['t' => ' Le complete sono il ' . $this->pct($complete, $files) . ' del totale.'];
        }

        return ['icon' => 'ai', 'tone' => 'intro', 'parts' => $parts];
    }

    private function exitMessage(string $key, array $summary, array $byId): ?array
    {
        $ranking = [];
        foreach ($summary['per_question'] ?? [] as $qid => $stats) {
            $n = (int) ($stats[$key] ?? 0);
            if ($n > 0) {
                $ranking[$qid] = $n;
            }
        }
        if (empty($ranking)) {
            return null;
        }
        arsort($ranking);

        // Il totale dello stato puo' includere interviste senza domande nel File Dati
        $attributed = array_sum($ranking);
        $total = max((int) ($summary[$key] ?? 0), $attributed);
        $qids = array_keys($ranking);
        $topQid = $qids[0];
        $topN = $ranking[$topQid];
        $single = count($ranking) === 1;

        $parts = $this->exitLead($key, $total, $single, $topN, $attributed);
        $parts[] = $this->questionPart($topQid, $byId);
        $parts[] = ['t' => $single ? '' : ' (' . $this->num($topN) . ', il ' . $this->pct($topN, $total) . ')'];

        if ($key === 'screenout' || $key === 'quotafull') {
            $parts = array_merge($parts, $this->filterParts($key, $topQid, $topN, $summary, $byId));
        } else {
            $parts = array_merge($parts, $this->lastAnswerParts($key, $topQid, $topN, $summary, $byId));
        }
        $parts[] = ['t' => '.'];

        // Seconda domanda, se pesa ancora qualcosa
        if (isset($qids[1])) {
            $secondN = $ranking[$qids[1]];
            $parts[] = ['t' => ' Subito dopo viene '];
            $parts[] = $this->questionPart($qids[1], $byId);
            $parts[] = ['t' => ' con ' . $this->num($secondN) . '.'];
        }

        return ['icon' => self::EXITS[$key]['icon'], 'tone' => self::EXITS[$key]['tone'], 'parts' => $parts];
    }

    /**
     * Apertura della frase per stato. Tre casi: tutte sulla stessa domanda,
     * la maggior parte (oltre meta') su una domanda, oppure "soprattutto".
     */
    private function exitLead(string $key, int $total, bool $single, int $topN, int $attributed): array
    {
        $mode = $total === 1 ? 'one' : ($single ? 'all' : ($topN * 2 > $attributed ? 'most' : 'mainly'));
        $n = $this->num($total);

        $texts = [
            'screenout' => [
                'one'    => 'L\'unico screenout esce alla domanda ',
                'all'    => 'Tutti gli screenout (' . $n . ') escono alla domanda ',
                'most'   => 'La maggior parte degli screenout (' . $n . ') esce alla domanda ',
                'mainly' => 'Gli screenout (' . $n . ') escono soprattutto alla domanda ',
            ],
            'quotafull' => [
                'one'    => 'L\'unico quota full si ferma alla domanda ',
                'all'    => 'Tutti i quota full (' . $n . ') si fermano alla domanda ',
                'most'   => 'La maggior parte dei quota full (' . $n . ') si ferma alla domanda ',
                'mainly' => 'I quota full (' . $n . ') si fermano soprattutto alla domanda ',
            ],
            'sospese' => [
                'one'    => ': si è fermata dopo la domanda ',
                'all'    => ': tutte si sono fermate dopo la domanda ',
                'most'   => ': la maggior parte si è fermata dopo la domanda ',
                'mainly' => ': si sono fermate soprattutto dopo la domanda ',
            ],
            'bloccate' => [
                'one'    => ': è ferma dopo la domanda ',
                'all'    => ': sono tutte ferme dopo la domanda ',
                'most'   => ': la maggior parte è ferma dopo la domanda ',
                'mainly' => ': sono ferme soprattutto dopo la domanda ',
            ],
        ];

        if ($key === 'screenout' || $key === 'quotafull') {
            return [['t' => $texts[$key][$mode]]];
        }

        $noun = $key === 'sospese' ? ($total === 1 ? ' sospesa' : ' sospese') : ($total === 1 ? ' bloccata' : ' bloccate');

        return [
            ['t' => $total === 1 ? 'C\'è ' : 'Ci sono '],
            ['b' => $n . $noun],
            ['t' => $texts[$key][$mode]],
        ];
    }

    /**
     * Filtro di uscita (screenout/quotafull) su una domanda a scelta, letto
     * confrontando chi esce con chi prosegue, mai dalle sole risposte di chi esce:
     *  - esce chi SCEGLIE un'opzione: molto piu' scelta da chi esce (es. "No");
     *  - esce chi NON sceglie: opzioni che chi esce non sceglie quasi mai e chi
     *    prosegue si' (es. multipla con categoria obbligatoria).
     * Se nessuna opzione separa davvero i due gruppi non si commenta la risposta.
     */
    private function filterParts(string $key, int $qid, int $exitN, array $summary, array $byId): array
    {
        $question = $byId[$qid] ?? null;
        $stats = $summary['per_question'][$qid] ?? null;
        if ($question === null || $question['type'] !== 'choice' || $stats === null || $exitN < 5) {
            return [];
        }

        // chi prosegue = arrivati alla domanda meno chi si e' fermato li' (qualsiasi stato)
        $stopped = 0;
        foreach (array_keys(self::EXITS) as $s) {
            $stopped += (int) ($stats[$s] ?? 0);
        }
        $passN = (int) $stats['reached'] - $stopped;
        if ($passN < 5) {
            return [];
        }

        $all = $summary['answer_counts'][$qid] ?? [];
        $exit = $summary['exit_answers'][$key][$qid] ?? [];
        $rates = [];
        foreach ($question['options'] as $idx => $label) {
            if ($label === '') {
                continue;
            }
            $stoppedOpt = 0;
            foreach (array_keys(self::EXITS) as $s) {
                $stoppedOpt += (int) ($summary['exit_answers'][$s][$qid][$idx] ?? 0);
            }
            $rates[$idx] = [
                'label' => $label,
                'n'     => (int) ($exit[$idx] ?? 0),
                'e'     => ($exit[$idx] ?? 0) / $exitN,
                'p'     => max(0, ($all[$idx] ?? 0) - $stoppedOpt) / $passN,
            ];
        }
        if (empty($rates)) {
            return [];
        }

        // Caso 1: esce chi sceglie un'opzione
        $chosen = null;
        foreach ($rates as $r) {
            if ($chosen === null || ($r['e'] - $r['p']) > ($chosen['e'] - $chosen['p'])) {
                $chosen = $r;
            }
        }
        $chosenGap = $chosen['e'] - $chosen['p'];

        // Caso 2: esce chi non sceglie nessuna delle opzioni "richieste".
        // Somma delle scelte di chi esce <= 10%: almeno il 90% non ne ha scelta nessuna.
        $required = array_filter($rates, function ($r) {
            return $r['e'] <= 0.05 && $r['p'] >= 0.2;
        });
        uasort($required, function ($a, $b) {
            return $b['p'] <=> $a['p'];
        });
        $missing = [];
        $missingE = 0.0;
        foreach ($required as $r) {
            if ($missingE + $r['e'] > 0.10) {
                break;
            }
            $missing[] = $r;
            $missingE += $r['e'];
        }
        $missingGap = empty($missing) ? 0 : $missing[0]['p'] - $missing[0]['e'];

        if ($chosenGap >= 0.5 && $chosenGap >= $missingGap) {
            $parts = [['t' => $chosen['e'] >= 0.95 ? ', scegliendo ' : ', per lo più scegliendo '], ['a' => $chosen['label']]];
            if ($chosen['e'] < 0.95) {
                $parts[] = ['t' => ' (' . $this->num($chosen['n']) . ')'];
            }
            return $parts;
        }

        if ($missingGap >= 0.5) {
            $parts = [['t' => ': ' . ($missingE == 0.0 ? 'nessuno di loro' : 'quasi nessuno di loro') . ' ha scelto ']];
            if (count($missing) === 1) {
                $parts[] = ['a' => $missing[0]['label']];
            } else {
                $parts[] = ['t' => 'nessuna tra '];
                $shown = array_slice($missing, 0, 3);
                foreach ($shown as $i => $r) {
                    if ($i > 0) {
                        $parts[] = ['t' => $i === count($shown) - 1 && count($missing) <= 3 ? ' e ' : ', '];
                    }
                    $parts[] = ['a' => $r['label']];
                }
                if (count($missing) > 3) {
                    $parts[] = ['t' => ' e altre ' . (count($missing) - 3)];
                }
            }
            $passPct = number_format(floor($missing[0]['p'] * 1000) / 10, 1, ',', '.');
            $parts[] = ['t' => count($missing) === 1
                ? ', che invece sceglie il ' . $passPct . '% di chi prosegue'
                : ' (la prima è scelta dal ' . $passPct . '% di chi prosegue)'];
            return $parts;
        }

        return [];
    }

    /**
     * Sospese/bloccate: non c'e' un filtro, solo l'ultima risposta data.
     * Riportata solo per domande a risposta singola, dove e' una descrizione
     * fedele (nelle multiple ogni intervistato sceglie piu' opzioni).
     */
    private function lastAnswerParts(string $key, int $qid, int $exitN, array $summary, array $byId): array
    {
        $question = $byId[$qid] ?? null;
        $counts = $summary['exit_answers'][$key][$qid] ?? [];
        if ($question === null || $question['type'] !== 'choice' || empty($counts) || array_sum($counts) > $exitN) {
            return [];
        }
        arsort($counts);
        $idx = (int) array_key_first($counts);
        $label = $question['options'][$idx] ?? '';
        if ($label === '') {
            return [];
        }

        $n = (int) $counts[$idx];
        if ($n >= $exitN) {
            return [['t' => ', tutte con ultima risposta '], ['a' => $label]];
        }

        return [
            ['t' => $n * 2 > $exitN ? ', per lo più con ultima risposta ' : ', e l\'ultima risposta più frequente è '],
            ['a' => $label],
            ['t' => ' (' . $this->num($n) . ')'],
        ];
    }

    private function questionPart(int $qid, array $byId): array
    {
        $q = $byId[$qid] ?? null;
        if ($q === null) {
            // tipi non mostrati in Panoramica (es. testo, pagine informative)
            return ['b' => '#' . $qid . ' (non presente nel menu)'];
        }

        $code = $q['code'] . (!empty($q['context']) ? ' [' . $q['context'] . ']' : '');

        // testo uguale al codice (domande tecniche): basta il codice
        $text = strcasecmp(trim($q['text']), trim($q['code'])) === 0 ? '' : $q['text'];

        return ['q' => $qid, 'code' => $code, 'text' => $text];
    }

    private function joinList(array $items): string
    {
        if (count($items) === 1) {
            return $items[0];
        }
        $last = array_pop($items);

        return implode(', ', $items) . ' e ' . $last;
    }

    private function num(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    private function pct(int $part, int $base): string
    {
        $value = $base > 0 ? $part / $base * 100 : 0;
        if ($value >= 10) {
            return number_format($value, 0, ',', '.') . '%';
        }
        $txt = number_format($value, 1, ',', '.');

        return (substr($txt, -2) === ',0' ? substr($txt, 0, -2) : $txt) . '%';
    }
}
