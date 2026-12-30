<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Domanda di uscita di un'intervista, uguale per Panoramica e FieldControl (vista "da sistema").
 *
 * Verificata sull'export SPSS di R2607123 (LASTVIEW):
 *  - screenout, quota full e bloccate: vale la domanda "da sistema" del .sre. Nelle bloccate e'
 *    la domanda vista e non ancora risposta, quindi senza riga nel File Dati;
 *  - sospese: quella "da sistema" e' un punto di salvataggio (spesso una domanda nascosta) e
 *    resta indietro: vale la domanda piu' avanti nel questionario fra quelle con risposta.
 *
 * Le righe del .sre sono ordinate per ID, non per ordine di compilazione: "piu' avanti" si
 * misura sull'elenco di Primis, che segue il questionario.
 */
class ExitQuestionService
{
    const SUSPENDED = 0;

    /** Sotto questo numero di giri un blocco di domande ripetute non e' trattato come ciclo */
    const MIN_LOOPS = 3;

    /** @var PrimisApiService */
    private $primis;

    public function __construct(PrimisApiService $primis)
    {
        $this->primis = $primis;
    }

    /** Ordine del questionario; vuoto se Primis non risponde (in quel caso vale la domanda da sistema) */
    public function order(string $prj, string $sid): array
    {
        $key = "exit_question_order_v2_{$prj}_{$sid}";
        $order = Cache::get($key);
        if ($order === null) {
            try {
                $order = self::buildOrder($this->primis->listQuestions($prj, $sid)['questions'] ?? []);
            } catch (\Exception $e) {
                return [];
            }
            Cache::put($key, $order, now()->addMinutes(10));
        }

        return $order;
    }

    /**
     * position: [id => posizione], ids: id crescenti, rounds: [id => [ciclo, giro]],
     * ends: [ciclo => [giro => id dell'ultima domanda del giro]], labels: [id => code, text]
     */
    public static function buildOrder(array $questions): array
    {
        $position = $runs = $labels = [];
        $previous = null;
        foreach (array_values($questions) as $i => $question) {
            if (!isset($question['id'])) {
                continue;
            }
            $id = (int) $question['id'];
            $position[$id] = $i;
            $labels[$id] = ['code' => (string) ($question['code'] ?? $id), 'text' => trim(html_entity_decode(strip_tags((string) ($question['text'] ?? '')), ENT_QUOTES, 'UTF-8'))];

            // Giro di un ciclo: domande consecutive con lo stesso numero finale (q11pers3, q11apers3...)
            $match = [];
            $round = preg_match('/^(.*\D)(\d+)$/', (string) ($question['code'] ?? ''), $match) ? (int) $match[2] : null;
            if ($round !== null && $round === $previous) {
                $runs[count($runs) - 1]['ids'][] = $id;
            } elseif ($round !== null) {
                $runs[] = ['loop' => $match[1], 'round' => $round, 'ids' => [$id]];
            }
            $previous = $round;
        }

        $rounds = $ends = [];
        foreach ($runs as $run) {
            if (count($run['ids']) > 1) {
                $ends[$run['loop']][$run['round']] = end($run['ids']);
                foreach ($run['ids'] as $id) {
                    $rounds[$id] = [$run['loop'], $run['round']];
                }
            }
        }

        $ids = array_keys($position);
        sort($ids);

        return ['position' => $position, 'ids' => $ids, 'rounds' => $rounds, 'ends' => $ends, 'labels' => $labels];
    }

    /**
     * @param int   $system   domanda "da sistema" del .sre (0 se manca)
     * @param int[] $answered domande con una riga nel File Dati
     */
    public function resolve(int $status, int $system, array $answered, array $order): int
    {
        if (!$order) {
            return $system ?: (int) end($answered);
        }
        if ($system > 0 && $status !== self::SUSPENDED) {
            return $system;
        }

        $furthest = $this->furthest($system > 0 ? array_merge($answered, [$system]) : $answered, $order);

        return $status === self::SUSPENDED ? $this->unfinishedRound($furthest, $answered, $order) : $furthest;
    }

    /** Domanda dell'elenco che precede un ID non presente (pagine informative create dentro un ciclo) */
    public static function anchor(int $id, array $sortedIds): ?int
    {
        $low = 0;
        $high = count($sortedIds);
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if ($sortedIds[$mid] <= $id) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return $low > 0 ? $sortedIds[$low - 1] : null;
    }

    /** Codice e testo di una domanda di uscita; le pagine fuori elenco si descrivono con la domanda che le precede */
    public static function label(int $id, array $labels): array
    {
        if (isset($labels[$id])) {
            return $labels[$id];
        }
        $ids = array_keys($labels);
        sort($ids);
        $anchor = self::anchor($id, $ids);

        return [
            'code' => 'Q' . $id,
            'text' => 'Pagina informativa' . ($anchor === null ? '' : ' dopo ' . $labels[$anchor]['code']),
        ];
    }

    private function furthest(array $ids, array $order): int
    {
        $best = 0;
        $bestAt = -2;
        foreach ($ids as $id) {
            $anchor = isset($order['position'][$id]) ? $id : self::anchor($id, $order['ids']);
            $at = $anchor === null ? -1 : $order['position'][$anchor] + ($anchor === $id ? 0 : 0.5);
            if ($at > $bestAt) {
                $best = $id;
                $bestAt = $at;
            }
        }

        return $best;
    }

    /**
     * Cicli mostrati in ordine casuale: il giro piu' avanti nell'elenco non e' per forza l'ultimo
     * visto. Se un solo giro e' rimasto a meta' (manca la sua ultima domanda) e' quello.
     */
    private function unfinishedRound(int $furthest, array $answered, array $order): int
    {
        $roundOf = function (int $id) use ($order) {
            return $order['rounds'][$id] ?? $order['rounds'][(int) self::anchor($id, $order['ids'])] ?? null;
        };
        $loop = $roundOf($furthest)[0] ?? null;
        if ($loop === null || count($order['ends'][$loop]) < self::MIN_LOOPS) {
            return $furthest;
        }

        $byRound = [];
        foreach ($answered as $id) {
            $round = $roundOf($id);
            if ($round !== null && $round[0] === $loop) {
                $byRound[$round[1]][] = $id;
            }
        }
        $open = array_filter($byRound, function ($ids, $round) use ($order, $loop) {
            return !in_array($order['ends'][$loop][$round], $ids, true);
        }, ARRAY_FILTER_USE_BOTH);

        return count($open) === 1 ? $this->furthest(reset($open), $order) : $furthest;
    }
}
