<?php

namespace App\Services;

/**
 * Ricerca di interviste sospette dentro una ricerca, in due categorie:
 *
 * - CLONI: interviste quasi identiche (>= 90% di risposte uguali). Bastano 2 interviste e
 *   ogni membro deve superare la soglia con tutti gli altri.
 * - PROFILI RIPETUTI: persone con la stessa eta' precisa e la stessa regione, molte piu' di
 *   quante ne darebbe il caso, e con almeno meta' delle risposte uguali. Le domande di opinione
 *   non formano mai un gruppo. Se la ricerca non chiede eta' e regione si cercano almeno 8
 *   interviste con le stesse risposte singole, confermate da scale e multiple.
 *
 * Sola lettura e nessun accesso al database: lavora sui file .sre passati dal chiamante.
 */
class InterviewSimilarityService
{
    const CLONE_THRESHOLD = 0.90;
    const MIN_COMPARED    = 15;

    // Oltre questa quota la risposta e' "attesa da tutti" e gonfierebbe la percentuale
    const DOMINANT_LIMIT = 0.90;

    // Una griglia con quasi tutte le righe uguali vale come una risposta sola
    const FLAT_GRID_SHARE = 0.80;
    const FLAT_GRID_MIN   = 3;

    const PROFILE_THRESHOLD  = 0.82;
    const PROFILE_MIN_SIZE   = 8;
    const PROFILE_MIN_WEIGHT = 1.0;
    const HIGH_ENTROPY       = 2.0;

    // Conferma dei profili: quanto le altre risposte devono superare il caso
    const CONFIRM_RATIO        = 1.5;
    const CONFIRM_DELTA        = 0.08;
    const CONFIRM_MIN_COMPARED = 5;

    // Stessa eta' e stessa regione: quante persone, e quante volte piu' del caso
    const COMBO_MIN_SIZE = 8;
    const COMBO_EXCESS   = 3.0;

    // Un gruppo di profili si mostra solo con almeno meta' delle risposte uguali
    const GROUP_MIN_PCT  = 0.50;
    const GROUP_MIN_SIZE = 5;

    // Chi somiglia al gruppo meno di cosi' ne resta fuori, anche se la media regge
    const MEMBER_MIN_PCT = 0.40;

    const LONG_TEXT       = 20;
    const NEAR_MINUTES    = 60;
    const SAMPLE_PAIRS    = 4000;

    // Oltre questa dimensione le medie del gruppo si calcolano su un massimo di 100 confronti per membro
    const MAX_FULL_GROUP = 200;

    /** @var array */
    private $interviews = [];

    /** @var array risposte utili (non dominanti) di ogni intervista: chiave => valore */
    private $useful = [];

    // =========================================================================
    // LETTURA FILE
    // =========================================================================

    /** Legge le sole interviste complete (status 3). */
    public function readInterviews(array $files, array $statuses = [3]): array
    {
        $interviews = [];
        foreach ($files as $file) {
            $lines = @file($file, FILE_IGNORE_NEW_LINES);
            if (!$lines) {
                continue;
            }
            $interview = $this->parseInterview($lines, $statuses);
            if ($interview !== null) {
                $interview['file'] = basename($file);
                $interviews[] = $interview;
            }
        }

        return $interviews;
    }

    /**
     * Chiavi delle risposte: c12 singola, m12 multipla, n12 aperta numerica, s12.4 riga di scala.
     */
    public function parseInterview(array $lines, array $statuses = [3]): ?array
    {
        $head   = explode(';', trim((string) array_shift($lines)));
        $offset = $head[0] === '2.0' ? 0 : -1;
        if (!in_array((int) ($head[8 + $offset] ?? 0), $statuses, true)) {
            return null;
        }

        $answers = [];
        $texts   = [];
        $flat    = [];
        foreach ($lines as $line) {
            $f   = explode(';', rtrim($line));
            $qid = (int) ($f[1] ?? 0);
            if ($qid <= 0) {
                continue;
            }

            if ($f[0] === 'choice') {
                $answer = $f[3] ?? '';
                $nOpt   = (int) ($f[2] ?? 0);
                if ($answer === '' || $answer === '-1' || $nOpt <= 0) {
                    continue;
                }
                if (strlen($answer) === $nOpt && $nOpt > 1) {
                    if (strpos($answer, '1') !== false) {
                        $answers['m' . $qid] = $answer;
                    }
                } elseif ($nOpt > 1) {
                    $answers['c' . $qid] = $answer;
                }
            } elseif ($f[0] === 'scale') {
                $values = [];
                for ($i = 4, $n = count($f); $i < $n; $i++) {
                    if ($f[$i] !== '' && $f[$i] !== '-1') {
                        $values[$i - 4] = $f[$i];
                    }
                }
                foreach ($values as $row => $value) {
                    $answers['s' . $qid . '.' . $row] = $value;
                }
                if (count($values) >= self::FLAT_GRID_MIN) {
                    $votes = array_count_values($values);
                    arsort($votes);
                    if (reset($votes) / count($values) >= self::FLAT_GRID_SHARE) {
                        $flat[$qid] = (string) key($votes);
                    }
                }
            } elseif ($f[0] === 'open') {
                $text = trim($f[2] ?? '');
                if (ctype_digit($text)) {
                    $answers['n' . $qid] = $text;
                } elseif ($text !== '') {
                    $texts[$qid] = $text;
                }
            }
        }

        return [
            'iid'     => (string) ($head[3 + $offset] ?? ''),
            'uid'     => (string) ($head[4 + $offset] ?? ''),
            'start'   => $this->timestamp($head[5 + $offset] ?? ''),
            'loi'     => (int) ($head[7 + $offset] ?? 0),
            'answers' => $answers,
            'flat'    => $flat,
            'texts'   => $texts,
        ];
    }

    private function timestamp(string $value): ?int
    {
        $date = \DateTime::createFromFormat('d/m/Y H:i:s', substr(trim($value), 0, 19));

        return $date ? $date->getTimestamp() : null;
    }

    // =========================================================================
    // ANALISI
    // =========================================================================

    /**
     * @param array $profile domande anagrafiche: ['age' => 'n40', 'regions' => ['c45', ...]]
     */
    public function analyze(array $interviews, array $profile = []): array
    {
        $this->interviews = array_values($interviews);
        $n                = count($this->interviews);
        $byCombo          = !empty($profile['age']) && !empty($profile['regions']);

        $result = [
            'total_interviews' => $n,
            'questions_used'   => 0,
            'normal_pct'       => null,
            'profile_mode'     => $byCombo ? 'age_region' : 'answers',
            'clones'           => [],
            'profiles'         => [],
            'discarded'        => ['weak' => 0, 'unverifiable' => 0, 'below' => []],
        ];
        if ($n < 2) {
            $this->reset();

            return $result;
        }

        $freq = $this->frequencies();
        $this->keepUseful($freq);
        $result['questions_used'] = count($this->usefulKeys($freq));

        $sample = $this->normalValues();
        $result['normal_pct'] = $sample['all'] === null ? null : $this->pct($sample['all']);

        $combos = $byCombo ? $this->combos($profile) : [];
        list($clonePairs, $profileGroups) = $this->candidates($freq, !$byCombo);

        foreach ($this->cliques($clonePairs) as $members) {
            $group          = $this->describe($members, $sample);
            $group['combo'] = $this->commonCombo($members, $combos);
            $result['clones'][] = $group;
        }
        usort($result['clones'], function ($a, $b) {
            return [$b['pct'], $b['size']] <=> [$a['pct'], $a['size']];
        });

        foreach ($combos as $combo) {
            if (count($combo['members']) < self::COMBO_MIN_SIZE || count($combo['members']) < self::COMBO_EXCESS * $combo['expected']) {
                continue;
            }
            list($core, $others) = $this->core($combo['members']);
            if (count($core) < self::GROUP_MIN_SIZE) {
                $result['discarded']['below'][] = $this->comboInfo($combo);
                continue;
            }
            $group               = $this->describe($core, $sample, $others);
            $group['combo']      = $this->comboInfo($combo);
            $group['signature']  = $this->signature($core, $freq, array_merge([$profile['age']], $profile['regions']));
            $result['profiles'][] = $group;
        }

        foreach ($profileGroups as $members) {
            if (count($this->signature($members, $freq)) < 2) {
                $result['discarded']['weak']++;
                continue;
            }
            $group  = $this->describe($members, $sample);
            $status = $this->confirmation($group['check_pct_raw'], $sample['check']);
            if ($status !== 'confirmed') {
                $result['discarded'][$status]++;
                continue;
            }
            list($core, $others) = $this->core($members);
            if (count($core) < self::PROFILE_MIN_SIZE) {
                $result['discarded']['weak']++;
                continue;
            }
            $group               = $others ? $this->describe($core, $sample, $others) : $group;
            $group['combo']      = null;
            $group['signature']  = $this->signature($core, $freq);
            $result['profiles'][] = $group;
        }
        usort($result['profiles'], function ($a, $b) {
            return [$b['size'], $b['pct']] <=> [$a['size'], $a['pct']];
        });

        $this->reset();

        return $result;
    }

    // =========================================================================
    // STESSA ETA' E STESSA REGIONE
    // =========================================================================

    /** Persone per eta' e regione, con il numero atteso se le due cose fossero indipendenti. */
    private function combos(array $profile): array
    {
        $ages   = $regions = $combos = [];
        $total  = 0;
        foreach ($this->interviews as $i => $interview) {
            $age    = $interview['answers'][$profile['age']] ?? null;
            $region = null;
            // Le ricerche multipaese hanno una domanda sulla regione per ogni paese
            foreach ($profile['regions'] as $key) {
                if (isset($interview['answers'][$key])) {
                    $region = $key . '|' . $interview['answers'][$key];
                    break;
                }
            }
            if ($age === null || $region === null) {
                continue;
            }
            $total++;
            $ages[$age]       = ($ages[$age] ?? 0) + 1;
            $regions[$region] = ($regions[$region] ?? 0) + 1;
            $id               = $age . '|' . $region;
            if (!isset($combos[$id])) {
                list($key, $answer) = explode('|', $region);
                $combos[$id]        = ['age' => (string) $age, 'region_key' => $key, 'region' => $answer, 'region_id' => $region, 'members' => []];
            }
            $combos[$id]['members'][] = $i;
        }
        foreach ($combos as $id => $combo) {
            $combos[$id]['expected'] = $ages[$combo['age']] * $regions[$combo['region_id']] / $total;
        }

        return $combos;
    }

    private function comboInfo(array $combo): array
    {
        return [
            'age'         => $combo['age'],
            'question_id' => (int) substr($combo['region_key'], 1),
            'region'      => $combo['region'],
            'people'      => count($combo['members']),
            'expected'    => round($combo['expected'], 1),
        ];
    }

    private function commonCombo(array $members, array $combos): ?array
    {
        foreach ($combos as $combo) {
            if (!array_diff($members, $combo['members'])) {
                return $this->comboInfo($combo);
            }
        }

        return null;
    }

    /**
     * Toglie i meno simili finche' il gruppo e ogni suo membro arrivano alla quota minima di risposte uguali.
     *
     * @return array [membri del gruppo, esclusi]
     */
    private function core(array $members): array
    {
        $sums   = $counts = array_fill_keys($members, 0);
        $values = [];
        $size   = count($members);
        for ($a = 0; $a < $size; $a++) {
            for ($b = $a + 1; $b < $size; $b++) {
                $value = $this->likeness($members[$a], $members[$b]);
                if ($value === null) {
                    continue;
                }
                $values[$members[$a]][$members[$b]] = $values[$members[$b]][$members[$a]] = $value;
                foreach ([$members[$a], $members[$b]] as $m) {
                    $sums[$m] += $value;
                    $counts[$m]++;
                }
            }
        }

        $others = [];
        while ($sums) {
            $worst = null;
            $low   = 2.0;
            foreach ($sums as $m => $sum) {
                $mean = $counts[$m] ? $sum / $counts[$m] : 0.0;
                if ($mean < $low) {
                    $low   = $mean;
                    $worst = $m;
                }
            }
            if ($low >= self::MEMBER_MIN_PCT && array_sum($sums) / array_sum($counts) >= self::GROUP_MIN_PCT) {
                break;
            }
            unset($sums[$worst], $counts[$worst]);
            $others[] = $worst;
            foreach ($values[$worst] ?? [] as $m => $value) {
                if (isset($sums[$m])) {
                    $sums[$m] -= $value;
                    $counts[$m]--;
                }
            }
        }

        return [array_keys($sums), $others];
    }

    private function likeness(int $i, int $j): ?float
    {
        $c = $this->compare($i, $j);

        return $c['compared'] >= self::MIN_COMPARED ? $c['same'] / $c['compared'] : null;
    }

    private function reset(): void
    {
        $this->interviews = [];
        $this->useful     = [];
    }

    private function frequencies(): array
    {
        $freq = [];
        foreach ($this->interviews as $interview) {
            foreach ($interview['answers'] as $key => $value) {
                $freq[$key][$value] = ($freq[$key][$value] ?? 0) + 1;
            }
        }

        return $freq;
    }

    private function usefulKeys(array $freq): array
    {
        $keys = [];
        foreach ($freq as $key => $votes) {
            if (max($votes) / array_sum($votes) < self::DOMINANT_LIMIT) {
                $keys[$key] = true;
            }
        }

        return $keys;
    }

    private function keepUseful(array $freq): void
    {
        $keys         = $this->usefulKeys($freq);
        $this->useful = [];
        foreach ($this->interviews as $i => $interview) {
            $this->useful[$i] = array_intersect_key($interview['answers'], $keys);
        }
    }

    /**
     * Confronto esatto fra due interviste. Se entrambe hanno una griglia piatta, quella
     * griglia conta una volta sola: chi risponde sempre uguale non e' un clone.
     *
     * @return array same, compared, scale_same, scale_compared, check_same, check_compared
     *               (check = scale e multiple, cioe' quello che non forma i profili)
     */
    private function compare(int $i, int $j): array
    {
        $a     = $this->useful[$i];
        $b     = $this->useful[$j];
        $flatA = $this->interviews[$i]['flat'];
        $flatB = $this->interviews[$j]['flat'];
        $out   = ['same' => 0, 'compared' => 0, 'scale_same' => 0, 'scale_compared' => 0, 'check_same' => 0, 'check_compared' => 0];
        $done  = [];

        foreach ($a as $key => $value) {
            if (!isset($b[$key])) {
                continue;
            }
            $type  = $key[0];
            $equal = $b[$key] === $value ? 1 : 0;
            if ($type === 's') {
                $qid = (int) substr($key, 1);
                if (isset($flatA[$qid], $flatB[$qid])) {
                    if (isset($done[$qid])) {
                        continue;
                    }
                    $done[$qid] = true;
                    $equal      = $flatA[$qid] === $flatB[$qid] ? 1 : 0;
                }
                $out['scale_same'] += $equal;
                $out['scale_compared']++;
            }
            if ($type === 's' || $type === 'm') {
                $out['check_same'] += $equal;
                $out['check_compared']++;
            }
            $out['same'] += $equal;
            $out['compared']++;
        }

        return $out;
    }

    /** Valori "normali": mediana su coppie prese in modo regolare e ripetibile. */
    private function normalValues(): array
    {
        $n     = count($this->interviews);
        $all   = [];
        $check = [];
        $add   = function (int $i, int $j) use (&$all, &$check) {
            $c = $this->compare($i, $j);
            if ($c['compared'] >= self::MIN_COMPARED) {
                $all[] = $c['same'] / $c['compared'];
            }
            if ($c['check_compared'] >= self::CONFIRM_MIN_COMPARED) {
                $check[] = $c['check_same'] / $c['check_compared'];
            }
        };

        if ($n * ($n - 1) / 2 <= self::SAMPLE_PAIRS) {
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $add($i, $j);
                }
            }
        } else {
            $seed = 1;
            for ($k = 0; $k < self::SAMPLE_PAIRS; $k++) {
                $seed = ($seed * 16807) % 2147483647;
                $i    = $seed % $n;
                $seed = ($seed * 16807) % 2147483647;
                $j    = $seed % $n;
                if ($i !== $j) {
                    $add($i, $j);
                }
            }
        }

        return ['all' => $this->median($all), 'check' => $this->median($check)];
    }

    // =========================================================================
    // COPPIE CANDIDATE
    // =========================================================================

    /**
     * Le interviste diventano stringhe di byte: l'operatore ^ le confronta in un colpo solo.
     * Serve solo a scartare in fretta; chi passa viene ricontrollato con il calcolo esatto.
     */
    private function candidates(array $freq, bool $withProfiles): array
    {
        $entropy   = $withProfiles ? $this->profileWeights($freq) : [];
        $high      = array_filter($entropy, function ($h) {
            return $h > self::HIGH_ENTROPY;
        });
        $cloneKeys = $this->usefulKeys($freq);

        list($full, $fullMask) = $this->encode(array_fill_keys(array_keys($cloneKeys), 1), $freq);
        list($top)             = $this->encode(array_fill_keys(array_keys($high), 1), $freq, true);
        // Il peso della domanda e' reso ripetendo il suo byte
        list($weighted, $weightedMask) = $this->encode(array_map(function ($h) {
            return max(1, (int) round($h * 4));
        }, $entropy), $freq);

        // Risposte presenti in ogni intervista: bastano per un limite minimo di byte uguali,
        // cosi' quasi tutte le coppie si scartano con un solo conteggio
        $answered = $answeredWeight = [];
        foreach ($fullMask as $i => $mask) {
            $answered[$i]       = substr_count($mask, "\1");
            $answeredWeight[$i] = substr_count($weightedMask[$i], "\1");
        }
        $length         = strlen($fullMask[0]);
        $weightedLength = strlen($weightedMask[0]);
        $profileLimit   = self::PROFILE_THRESHOLD - 0.08;

        $n            = count($this->interviews);
        $clonePairs   = [];
        $parent       = range(0, $n - 1);
        for ($i = 0; $i < $n; $i++) {
            $fi = $full[$i];
            $mi = $fullMask[$i];
            $ti = $top[$i];
            for ($j = $i + 1; $j < $n; $j++) {
                $zeros = substr_count($fi ^ $full[$j], "\0");
                if ($zeros >= self::CLONE_THRESHOLD * ($answered[$i] + $answered[$j] - $length)) {
                    $missing = substr_count($mi | $fullMask[$j], "\0");
                    $common  = $answered[$i] + $answered[$j] - $length + $missing;
                    if ($common >= self::MIN_COMPARED && $zeros - $missing >= self::CLONE_THRESHOLD * $common) {
                        $c = $this->compare($i, $j);
                        if ($c['compared'] >= self::MIN_COMPARED && $c['same'] >= self::CLONE_THRESHOLD * $c['compared']) {
                            $clonePairs[] = [$c['same'] / $c['compared'], $i, $j];
                        }
                    }
                }

                // Almeno una domanda molto varia deve coincidere (byte 0 = uguali, mai entrambe assenti)
                if ($high && strpos($ti[0] ^ $top[$j][1], "\0") !== false) {
                    $common = $answeredWeight[$i] + $answeredWeight[$j] - $weightedLength;
                    $zeros  = substr_count($weighted[$i] ^ $weighted[$j], "\0");
                    if ($zeros < $profileLimit * $common) {
                        continue;
                    }
                    $missing = substr_count($weightedMask[$i] | $weightedMask[$j], "\0");
                    $common += $missing;
                    if ($common > 0 && $zeros - $missing >= $profileLimit * $common) {
                        $ri = $this->root($parent, $i);
                        $rj = $this->root($parent, $j);
                        // Gia' nello stesso gruppo: inutile rifare il calcolo esatto
                        if ($ri !== $rj && $this->sameProfile($i, $j, $entropy)) {
                            $parent[$ri] = $rj;
                        }
                    }
                }
            }
        }

        $groups = [];
        for ($i = 0; $i < $n; $i++) {
            $groups[$this->root($parent, $i)][] = $i;
        }
        $groups = array_filter($groups, function ($members) {
            return count($members) >= self::PROFILE_MIN_SIZE;
        });

        return [$clonePairs, array_values($groups)];
    }

    /** Capogruppo di un'intervista: A-B e B-C finiscono nello stesso gruppo. */
    private function root(array &$parent, int $x): int
    {
        while ($parent[$x] !== $x) {
            $parent[$x] = $parent[$parent[$x]];
            $x          = $parent[$x];
        }

        return $x;
    }

    /** Domande che formano il profilo: singole con piu' di 2 opzioni e numeriche, pesate per entropia. */
    private function profileWeights(array $freq): array
    {
        $weights = [];
        foreach ($freq as $key => $votes) {
            if ($key[0] !== 'c' && $key[0] !== 'n') {
                continue;
            }
            $total = array_sum($votes);
            if (max($votes) / $total >= 0.99 || ($key[0] === 'c' && count($votes) <= 2)) {
                continue;
            }
            $h = 0.0;
            foreach ($votes as $count) {
                $p  = $count / $total;
                $h -= $p * log($p, 2);
            }
            if ($h >= 0.05) {
                $weights[$key] = $h;
            }
        }

        return $weights;
    }

    private function sameProfile(int $i, int $j, array $weights): bool
    {
        $a     = $this->interviews[$i]['answers'];
        $b     = $this->interviews[$j]['answers'];
        $total = $match = 0.0;
        $high  = false;
        foreach ($weights as $key => $w) {
            if (!isset($a[$key], $b[$key])) {
                continue;
            }
            $total += $w;
            if ($a[$key] === $b[$key]) {
                $match += $w;
                $high   = $high || $w > self::HIGH_ENTROPY;
            }
        }

        return $high && $total >= self::PROFILE_MIN_WEIGHT && $match / $total >= self::PROFILE_THRESHOLD;
    }

    /**
     * @param array $repeat    chiave => quante volte ripetere il byte
     * @param bool  $twoSides  true: due versioni con "assente" diverso, cosi' due assenze non coincidono mai
     */
    private function encode(array $repeat, array $freq, bool $twoSides = false): array
    {
        $codes = [];
        foreach ($repeat as $key => $_) {
            $votes = $freq[$key];
            arsort($votes);
            $code = 0;
            foreach ($votes as $value => $count) {
                // Oltre 250 valori diversi i piu' rari condividono un codice: decide il calcolo esatto
                $code                = min(250, $code + 1);
                $codes[$key][$value] = chr($code);
            }
        }

        $strings = [];
        $masks   = [];
        foreach ($this->interviews as $i => $interview) {
            $s = $m = $other = '';
            foreach ($repeat as $key => $times) {
                $has = isset($interview['answers'][$key]);
                $s  .= str_repeat($has ? $codes[$key][$interview['answers'][$key]] : "\0", $times);
                $m  .= str_repeat($has ? "\1" : "\0", $times);
                if ($twoSides) {
                    $other .= $has ? $codes[$key][$interview['answers'][$key]] : "\xFF";
                }
            }
            $strings[$i] = $twoSides ? [$s, $other] : $s;
            $masks[$i]   = $m;
        }

        return [$strings, $masks];
    }

    // =========================================================================
    // GRUPPI
    // =========================================================================

    /** Gruppi in cui ogni coppia supera la soglia, a partire dalle coppie piu' simili. */
    private function cliques(array $pairs): array
    {
        usort($pairs, function ($a, $b) {
            return [$b[0], $a[1], $a[2]] <=> [$a[0], $b[1], $b[2]];
        });
        $linked = [];
        foreach ($pairs as $p) {
            $linked[$p[1]][$p[2]] = $linked[$p[2]][$p[1]] = true;
        }

        $groups = [];
        $where  = [];
        $next   = 0;
        foreach ($pairs as $p) {
            list(, $i, $j) = $p;
            if (isset($where[$i], $where[$j]) && $where[$i] === $where[$j]) {
                continue;
            }
            $gi = isset($where[$i]) ? $groups[$where[$i]] : [$i];
            $gj = isset($where[$j]) ? $groups[$where[$j]] : [$j];
            foreach ($gi as $a) {
                foreach ($gj as $b) {
                    if (!isset($linked[$a][$b])) {
                        continue 3;
                    }
                }
            }
            if (isset($where[$i])) {
                unset($groups[$where[$i]]);
            }
            if (isset($where[$j])) {
                unset($groups[$where[$j]]);
            }
            $groups[++$next] = array_merge($gi, $gj);
            foreach ($groups[$next] as $m) {
                $where[$m] = $next;
            }
        }

        return array_values($groups);
    }

    private function describe(array $members, array $sample, array $others = []): array
    {
        $values = $scales = $checks = [];
        $same   = $compared = 0;
        $pairs  = 0;
        $size   = count($members);
        $degree = [];
        for ($a = 0; $a < $size; $a++) {
            $last = min($size, $size > self::MAX_FULL_GROUP ? $a + 101 : $size);
            for ($b = $a + 1; $b < $last; $b++) {
                $c = $this->compare($members[$a], $members[$b]);
                $pairs++;
                $same     += $c['same'];
                $compared += $c['compared'];
                if ($c['compared'] >= self::MIN_COMPARED) {
                    $values[] = $value = $c['same'] / $c['compared'];
                    $degree[$members[$a]][] = $degree[$members[$b]][] = $value;
                }
                if ($c['scale_compared'] >= self::CONFIRM_MIN_COMPARED) {
                    $scales[] = $c['scale_same'] / $c['scale_compared'];
                }
                if ($c['check_compared'] >= self::CONFIRM_MIN_COMPARED) {
                    $checks[] = $c['check_same'] / $c['check_compared'];
                }
            }
        }

        $starts = [];
        $rows   = [];
        foreach ($others as $m) {
            foreach ($members as $other) {
                $value = $this->likeness($m, $other);
                if ($value !== null) {
                    $degree[$m][] = $value;
                }
            }
        }
        foreach (array_merge($members, $others) as $position => $m) {
            $iv     = $this->interviews[$m];
            $inside = $position < $size;
            $rows[] = [
                'iid'    => $iv['iid'],
                'uid'    => $iv['uid'],
                'start'  => $iv['start'],
                'loi'    => $iv['loi'],
                'file'   => $iv['file'] ?? null,
                'core'   => $inside,
                // Media delle risposte uguali con gli altri membri del gruppo
                'degree' => empty($degree[$m]) ? null : $this->pct(array_sum($degree[$m]) / count($degree[$m])),
            ];
            if ($inside && $iv['start'] !== null) {
                $starts[] = $iv['start'];
            }
        }
        usort($rows, function ($a, $b) {
            return (int) $a['iid'] <=> (int) $b['iid'];
        });

        $minutes = count($starts) === $size ? (int) round((max($starts) - min($starts)) / 60) : null;
        $check   = $this->median($checks);

        return [
            'size'             => $size,
            'pct'              => $values ? $this->pct(array_sum($values) / count($values)) : null,
            'min_pct'          => $values ? $this->pct(min($values)) : null,
            'same'             => (int) round($same / $pairs),
            'compared'         => (int) round($compared / $pairs),
            'scale_pct'        => $scales ? $this->pct(array_sum($scales) / count($scales)) : null,
            'check_pct'        => $check === null ? null : $this->pct($check),
            'check_normal_pct' => $sample['check'] === null ? null : $this->pct($sample['check']),
            'check_pct_raw'    => $check,
            'minutes'          => $minutes,
            'close_in_time'    => $minutes !== null && $minutes <= self::NEAR_MINUTES,
            'same_texts'       => $this->sameTexts($members),
            'strip'            => $this->strip($members),
            'members'          => $rows,
        ];
    }

    /**
     * "Impronta" del gruppo: una cifra per ogni risposta confrontata, in ordine di questionario.
     * 9 = tutti uguali, valori piu' bassi = quota di membri con la risposta piu' comune.
     */
    private function strip(array $members): string
    {
        $size  = count($members);
        $grids = [];
        foreach ($members as $m) {
            $seen = [];
            foreach ($this->useful[$m] as $key => $_) {
                if ($key[0] === 's') {
                    $seen[(int) substr($key, 1)] = true;
                }
            }
            foreach (array_keys($seen) as $qid) {
                $grids[$qid] = ($grids[$qid] ?? true) && isset($this->interviews[$m]['flat'][$qid]);
            }
        }

        $votes = [];
        foreach ($members as $m) {
            $own = [];
            foreach ($this->useful[$m] as $key => $value) {
                $qid = (int) substr($key, 1);
                if ($key[0] === 's' && $grids[$qid]) {
                    $own[$qid . '.0'] = $this->interviews[$m]['flat'][$qid];
                } else {
                    $own[$qid . '.' . ($key[0] === 's' ? substr($key, strpos($key, '.') + 1) : 0)] = $value;
                }
            }
            foreach ($own as $key => $value) {
                $votes[$key][] = $value;
            }
        }

        $ticks = [];
        foreach ($votes as $key => $values) {
            if (count($values) < max(2, $size / 2)) {
                continue;
            }
            $share       = max(array_count_values($values)) / count($values);
            $ticks[$key] = $share >= 1 ? 9 : min(8, (int) floor($share * 9));
        }
        uksort($ticks, function ($a, $b) {
            return array_map('intval', explode('.', $a)) <=> array_map('intval', explode('.', $b));
        });

        return implode('', $ticks);
    }

    /** Testi aperti lunghi scritti identici da almeno due membri. */
    private function sameTexts(array $members): array
    {
        $found = [];
        foreach ($members as $m) {
            foreach ($this->interviews[$m]['texts'] as $qid => $text) {
                $key = mb_strtolower((string) preg_replace('/\s+/u', ' ', $text));
                if (mb_strlen($key) < self::LONG_TEXT) {
                    continue;
                }
                $id = $qid . '|' . $key;
                if (!isset($found[$id])) {
                    $found[$id] = ['question_id' => $qid, 'text' => $text, 'count' => 0];
                }
                $found[$id]['count']++;
            }
        }

        return array_values(array_filter($found, function ($t) {
            return $t['count'] >= 2;
        }));
    }

    /**
     * Risposte che caratterizzano il gruppo: comuni nel gruppo, non nel resto della ricerca.
     *
     * @param array $known domande gia' mostrate a parte (eta' e regione)
     */
    private function signature(array $members, array $freq, array $known = []): array
    {
        $size  = count($members);
        $total = count($this->interviews);
        $votes = [];
        foreach ($members as $m) {
            foreach ($this->interviews[$m]['answers'] as $key => $value) {
                if ($key[0] === 'c' || $key[0] === 'n') {
                    $votes[$key][$value] = ($votes[$key][$value] ?? 0) + 1;
                }
            }
        }

        $signature = [];
        foreach ($votes as $key => $counts) {
            if (in_array($key, $known, true)) {
                continue;
            }
            arsort($counts);
            $answer = (string) key($counts);
            $group  = reset($counts) / $size;
            $global = $freq[$key][$answer] / $total;
            if ($group >= 0.70 && $global < 0.70 && $group - $global >= 0.20) {
                $signature[$key] = [
                    'type'        => $key[0],
                    'question_id' => (int) substr($key, 1),
                    'answer'      => $answer,
                    'pct'         => $this->pct($group),
                    'normal_pct'  => $this->pct($global),
                ];
            }
        }

        // La macroarea ricavata dalla regione, o la fascia dall'eta', ripete la stessa informazione
        $sources = array_unique(array_merge($known, array_keys($signature)));
        foreach (array_keys($signature) as $key) {
            foreach ($sources as $source) {
                if ($source !== $key && (in_array($source, $known, true) || isset($signature[$source])) && $this->isDerived($key, $source, $freq)) {
                    unset($signature[$key]);
                    break;
                }
            }
        }

        return array_values($signature);
    }

    /** Vero se la risposta a $key dipende solo da quella a $source, che e' piu' dettagliata. */
    private function isDerived(string $key, string $source, array $freq): bool
    {
        $values = count($freq[$source] ?? []);
        if ($values <= count($freq[$key]) || $values * 5 > count($this->interviews)) {
            return false;
        }
        $map = [];
        foreach ($this->interviews as $interview) {
            $from = $interview['answers'][$source] ?? null;
            $to   = $interview['answers'][$key] ?? null;
            if ($from !== null && $to !== null) {
                $map[$from][$to] = ($map[$from][$to] ?? 0) + 1;
            }
        }
        $same = $all = 0;
        foreach ($map as $counts) {
            $same += max($counts);
            $all  += array_sum($counts);
        }

        return $all > 0 && $same / $all >= 0.99;
    }

    private function confirmation(?float $group, ?float $normal): string
    {
        if ($group === null || $normal === null) {
            return 'unverifiable';
        }

        return $group >= self::CONFIRM_RATIO * $normal && $group - $normal >= self::CONFIRM_DELTA ? 'confirmed' : 'weak';
    }

    private function median(array $values): ?float
    {
        if (!$values) {
            return null;
        }
        sort($values);

        return (float) $values[(int) floor((count($values) - 1) / 2)];
    }

    /** Arrotonda per difetto: "100%" solo se e' davvero tutto uguale. */
    private function pct(float $value): int
    {
        return (int) floor($value * 100 + 0.000001);
    }
}
