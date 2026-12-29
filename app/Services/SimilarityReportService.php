<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Prepara per la pagina Controllo Qualita' i gruppi trovati da InterviewSimilarityService:
 * motivi in chiaro, precedenti degli utenti, risposte leggibili e segnalazione per gruppo.
 */
class SimilarityReportService
{
    // Colonna uid di t_panel_similar: un codice piu' lungo verrebbe troncato
    const MAX_UID = 20;

    // Fino a questa dimensione si confrontano le risposte membro per membro
    const MAX_COLUMNS = 8;

    // Sotto queste risposte confrontate la percentuale va letta con prudenza
    const FEW_ANSWERS = 45;

    /** @var InterviewSimilarityService */
    private $similarity;
    /** @var PrimisApiService */
    private $primis;
    /** @var PanoramicaSdlService */
    private $sdl;
    /** @var CiroSurveyService */
    private $ciro;

    public function __construct(
        InterviewSimilarityService $similarity,
        PrimisApiService $primis,
        PanoramicaSdlService $sdl,
        CiroSurveyService $ciro
    ) {
        $this->similarity = $similarity;
        $this->primis     = $primis;
        $this->sdl        = $sdl;
        $this->ciro       = $ciro;
    }

    // =========================================================================
    // GRUPPI
    // =========================================================================

    public function report(string $directory, string $prj, string $sid): array
    {
        $files      = $this->ciro->realFiles(glob($directory . '/*.sre') ?: [], $prj, $sid);
        $interviews = $this->similarity->readInterviews($files);
        $questions  = $this->questions($prj, $sid);
        $result     = $this->similarity->analyze($interviews, self::profileKeys($interviews, $questions));

        $uids = [];
        foreach (['clones', 'profiles'] as $kind) {
            foreach ($result[$kind] as $group) {
                $uids = array_merge($uids, array_column($group['members'], 'uid'));
            }
        }
        $history   = $uids ? $this->history(array_values(array_unique($uids)), $prj, $sid) : [];

        foreach (['clones' => 'clone', 'profiles' => 'profile'] as $list => $kind) {
            foreach ($result[$list] as $i => $group) {
                $result[$list][$i] = $this->present($kind, $group, $result['normal_pct'], $history, $questions);
            }
        }
        $result['discarded']['below'] = array_map(function ($combo) use ($questions) {
            return $this->readableCombo($combo, $questions);
        }, $result['discarded']['below']);
        $result['links'] = $this->links($prj, $sid);

        return $result;
    }

    /** Domande che chiedono eta' e regione, riconosciute dal testo e dalle risposte date davvero. */
    public static function profileKeys(array $interviews, array $questions): array
    {
        $values = [];
        foreach ($questions as $id => $q) {
            $topic = self::topic($q);
            if ($topic === 'age' || $topic === 'region') {
                $values[($topic === 'age' ? 'n' : 'c') . $id] = [];
            }
        }
        foreach ($interviews as $interview) {
            foreach (array_intersect_key($interview['answers'], $values) as $key => $value) {
                $values[$key][$value] = ($values[$key][$value] ?? 0) + 1;
            }
        }

        $ages = $regions = [];
        foreach ($values as $key => $counts) {
            if ($key[0] === 'n') {
                $plausible = 0;
                foreach ($counts as $value => $count) {
                    $plausible += $value >= 10 && $value <= 99 ? $count : 0;
                }
                if (count($counts) >= 5 && $plausible >= 0.9 * array_sum($counts)) {
                    $ages[$key] = array_sum($counts);
                }
            } elseif (count($counts) >= 4) {
                $regions[$key] = count($counts);
            }
        }
        arsort($ages);
        // Prima la domanda piu' dettagliata: la macroarea serve solo se manca la regione
        arsort($regions);

        return ['age' => $ages ? key($ages) : null, 'regions' => array_keys($regions)];
    }

    /** Argomento anagrafico di una domanda; null = opinione, abitudine o altro. */
    public static function topic(array $question): ?string
    {
        $text = mb_strtolower($question['text'] ?? '');
        if (preg_match('/esperienza|experience|experiencia/u', $text)) {
            return null;
        }
        foreach ($question['options'] ?? [] as $option) {
            if (preg_match('/^(maschio|femmina|uomo|donna|male|female|man|woman|hombre|mujer)\b/iu', $option) && count($question['options']) <= 5) {
                return 'gender';
            }
        }
        $topics = [
            'children' => '/\b(hai|ha|quanti|avete) figli\b|children (do you have|living)|tiene hijos|cuántos hijos/u',
            'region'   => '/\bregion[ei]? .*(viv|abit|risied)|region .*(live|reside)|regi[oó]n .*(viv|resid)|comunidad autónoma|\bprovincia .*(viv|abit|risied)/u',
            'age'      => '/quanti anni ha|\bet[aà]( |:|\W*$)|\bedad\b|how old|\bage( in years| last birthday|\W*$)|your age/u',
            'family'   => '/nucleo famil|persone .*(vivono con te|composta la tua famiglia)|household|núcleo familiar/u',
            'study'    => '/titolo di studio|level of education|nivel de estudios/u',
            'job'      => '/situazione lavorativa|posizione lavorativa|settore lavori|professione|\boccupazione\b|occupation|employment|ocupación/u',
            'income'   => '/reddito|household income|ingresos/u',
            'marital'  => '/stato civile|marital status|estado civil/u',
        ];
        foreach ($topics as $topic => $pattern) {
            if (preg_match($pattern, $text)) {
                return $topic;
            }
        }

        return null;
    }

    private function readableCombo(array $combo, array $questions): array
    {
        $region = $questions[$combo['question_id']]['options'][(int) $combo['region']] ?? $combo['region'];
        if (mb_strtoupper($region) === $region) {
            $region = mb_convert_case($region, MB_CASE_TITLE);
        }

        return ['age' => $combo['age'], 'region' => $region, 'people' => $combo['people'], 'expected' => $combo['expected']];
    }

    private function present(string $kind, array $group, ?int $normal, array $history, array $questions): array
    {
        $members = [];
        foreach ($group['members'] as $m) {
            $h         = $history[$m['uid']] ?? $this->emptyHistory();
            $members[] = [
                'iid'       => $m['iid'],
                'uid'       => $m['uid'],
                'file'      => $m['file'],
                'core'      => $m['core'],
                'degree'    => $m['degree'],
                'start'     => $m['start'] === null ? null : date('d/m/Y H:i', $m['start']),
                'loi'       => $m['loi'],
                'flaggable' => self::isFlaggable($m['uid']),
            ] + $h;
        }

        $inside         = array_values(array_filter($group['members'], function ($m) {
            return $m['core'];
        }));
        $uids           = array_column($inside, 'uid');
        $precedents     = self::precedents($uids, $history);
        $group['combo'] = empty($group['combo']) ? null : $this->readableCombo($group['combo'], $questions);

        return [
            'kind'       => $kind,
            'size'       => $group['size'],
            'pct'        => $group['pct'],
            'min_pct'    => $group['min_pct'],
            'normal_pct' => $normal,
            'strip'      => $group['strip'],
            'combo'      => $kind === 'profile' ? $group['combo'] : null,
            'reasons'    => array_merge($this->reasons($kind, $group, $normal), $this->clues($group, $questions), self::sameNames($uids, $history), $precedents['reasons']),
            'cautions'   => $this->cautions($kind, ['members' => $inside] + $group),
            'signature'  => $this->readableSignature($group['signature'] ?? [], $questions),
            'precedents' => $precedents['people'],
            'members'    => self::sortMembers($members),
        ];
    }

    /** Prima chi e' nel gruppo; poi gli account attivi, su cui si puo' ancora intervenire; poi i piu' simili. */
    public static function sortMembers(array $members): array
    {
        $rank = function (array $m): array {
            return [$m['core'] ? 0 : 1, $m['active'] === 1 ? 0 : ($m['active'] === null ? 1 : 2), -(int) $m['degree'], (int) $m['iid']];
        };
        usort($members, function ($a, $b) use ($rank) {
            return $rank($a) <=> $rank($b);
        });

        return $members;
    }

    private function reasons(string $kind, array $group, ?int $normal): array
    {
        $usual = $normal === null ? '' : "Fra due persone prese a caso in tutta la ricerca: {$normal}%";
        $combo = $group['combo'];

        if ($kind === 'clone') {
            $reasons = [$this->reason('answers', "{$group['pct']}% di risposte uguali: {$group['same']} su {$group['compared']} confrontate", $usual)];
            if ($combo !== null) {
                $reasons[] = $this->reason('profile', "Stessa età e stessa regione: {$combo['age']} anni, {$combo['region']}");
            }

            return $reasons;
        }

        $reasons = [];
        if ($combo !== null) {
            $reasons[] = $this->reason('profile', "{$combo['people']} persone con la stessa età precisa e la stessa regione", "{$combo['age']} anni, {$combo['region']}");
        }
        $reasons[] = $this->reason('answers', "Risposte uguali fra due persone del gruppo: {$group['pct']}%", $usual);

        return $reasons;
    }

    private function clues(array $group, array $questions): array
    {
        $reasons = [];
        foreach (array_slice($group['same_texts'], 0, 3) as $t) {
            $code      = $questions[$t['question_id']]['code'] ?? ('Q' . $t['question_id']);
            $reasons[] = $this->reason('text', "Stesso testo aperto alla domanda {$code}, scritto da {$t['count']} persone", '«' . $t['text'] . '»');
        }
        if ($group['close_in_time']) {
            $reasons[] = $this->reason('time', self::closeTimeTitle($group['size'], (int) $group['minutes']));
        }

        return $reasons;
    }

    /** Account diversi del gruppo intestati allo stesso nome e cognome. */
    public static function sameNames(array $uids, array $history): array
    {
        $names = [];
        foreach (array_unique($uids) as $uid) {
            $name = trim((string) preg_replace('/\s+/u', ' ', $history[$uid]['name'] ?? ''));
            // Un nome solo ("Maria") e' troppo comune per essere un indizio
            if (strpos($name, ' ') !== false) {
                $words = explode(' ', mb_strtolower($name));
                sort($words);
                $names[implode(' ', $words)][] = $name;
            }
        }

        $found = array_values(array_filter($names, function ($list) {
            return count($list) > 1;
        }));
        if (!$found) {
            return [];
        }
        $accounts = array_sum(array_map('count', $found));

        return [[
            'type'   => 'name',
            'title'  => count($found) === 1
                ? "Stesso nome e cognome su {$accounts} account diversi"
                : count($found) . " nomi ripetuti su {$accounts} account diversi",
            'detail' => implode(', ', array_map(function ($list) {
                return $list[0] . ' (' . count($list) . ' account)';
            }, $found)),
        ]];
    }

    private static function closeTimeTitle(int $size, int $minutes): string
    {
        $gap = $minutes === 1 ? '1 minuto' : "{$minutes} minuti";
        if ($minutes < 1) {
            return 'Iniziate nello stesso minuto';
        }

        return $size === 2 ? "Iniziate a {$gap} di distanza" : "Tutte iniziate nell'arco di {$gap}";
    }

    private function cautions(string $kind, array $group): array
    {
        $cautions = [];
        if ($kind === 'clone' && $group['compared'] < self::FEW_ANSWERS) {
            $cautions[] = "Confronto su sole {$group['compared']} risposte: con poche domande due persone oneste possono somigliarsi.";
        }
        $external = 0;
        foreach ($group['members'] as $m) {
            $external += self::isFlaggable($m['uid']) ? 0 : 1;
        }
        if ($external > 0) {
            $cautions[] = $external === 1
                ? 'Un accesso non è riconducibile a una persona del panel e non si può segnalare.'
                : "{$external} accessi non sono riconducibili a persone del panel e non si possono segnalare.";
        }

        return $cautions;
    }

    private function reason(string $type, string $title, string $detail = ''): array
    {
        return ['type' => $type, 'title' => $title, 'detail' => $detail];
    }

    public static function isFlaggable(string $uid): bool
    {
        return $uid !== '' && strtoupper($uid) !== 'GUEST' && $uid !== 'N/A'
            && strlen($uid) <= self::MAX_UID && preg_match('/^[A-Za-z0-9_.\-]+\z/', $uid) === 1;
    }

    // =========================================================================
    // PRECEDENTI
    // =========================================================================

    private function emptyHistory(): array
    {
        return ['name' => null, 'city' => null, 'bytes' => null, 'active' => null, 'malus' => 0, 'warned' => false, 'quality' => null, 'flags' => []];
    }

    /** Query separate e mirate: fra queste tabelle le collation non coincidono, un JOIN perderebbe gli indici. */
    private function history(array $uids, string $prj, string $sid): array
    {
        $history = array_fill_keys($uids, $this->emptyHistory());

        $set = function ($uid, string $field, $value) use (&$history) {
            if (isset($history[$uid])) {
                $history[$uid][$field] = $value;
            }
        };

        foreach (array_chunk($uids, 500) as $chunk) {
            foreach (DB::table('t_user_info')->whereIn('user_id', $chunk)->get(['user_id', 'first_name', 'second_name', 'city', 'points', 'active']) as $u) {
                $set($u->user_id, 'name', trim($u->first_name . ' ' . $u->second_name));
                $set($u->user_id, 'city', $u->city);
                $set($u->user_id, 'bytes', (int) $u->points);
                $set($u->user_id, 'active', (int) $u->active);
            }
            foreach (DB::table('t_quality_malus')->whereIn('uid', $chunk)->selectRaw('uid, COUNT(*) AS n')->groupBy('uid')->get() as $r) {
                $set($r->uid, 'malus', (int) $r->n);
            }
            foreach (DB::table('t_user_history')->whereIn('user_id', $chunk)->where('event_type', 'AMMONITO DUPLICATI')->distinct()->pluck('user_id') as $uid) {
                $set($uid, 'warned', true);
            }
            foreach (DB::table('t_user_quality')->whereIn('uid', $chunk)->where('sid', '!=', $sid)->whereNotNull('quality_score')
                         ->selectRaw('uid, ROUND(AVG(quality_score)) AS q')->groupBy('uid')->get() as $r) {
                $set($r->uid, 'quality', (int) $r->q);
            }
            $flags = DB::table('t_panel_similar')->whereIn('uid', $chunk)
                ->where(function ($q) use ($prj, $sid) {
                    $q->where('prj', '!=', $prj)->orWhere('sid', '!=', $sid);
                })
                ->get(['uid', 'sid', 'similar_to']);
            foreach ($flags as $f) {
                if (isset($history[$f->uid])) {
                    $history[$f->uid]['flags'][] = ['sid' => $f->sid, 'with' => self::splitUids($f->similar_to)];
                }
            }
        }

        return $history;
    }

    /**
     * Precedenti del gruppo. Sono indizi a parte: non entrano mai nella percentuale.
     *
     * @return array people = utenti con almeno un precedente, reasons = motivi da mostrare
     */
    public static function precedents(array $uids, array $history): array
    {
        $uids    = array_values(array_unique($uids));
        $total   = count($uids);
        $banned  = $malus = $warned = $flagged = 0;
        $people  = 0;
        $pairs   = [];
        foreach ($uids as $uid) {
            $h = $history[$uid] ?? null;
            if ($h === null) {
                continue;
            }
            $banned  += $h['active'] === 8 ? 1 : 0;
            $malus   += $h['malus'] > 0 ? 1 : 0;
            $warned  += $h['warned'] ? 1 : 0;
            $flagged += $h['flags'] ? 1 : 0;
            $people  += $h['active'] === 8 || $h['malus'] > 0 || $h['warned'] || $h['flags'] ? 1 : 0;
            foreach ($h['flags'] as $flag) {
                foreach (array_intersect($flag['with'], $uids) as $other) {
                    if ($other !== $uid) {
                        $pairs[$uid] = $pairs[$other] = true;
                    }
                }
            }
        }

        $of      = " su {$total}";
        $reasons = [];
        if ($pairs) {
            $n         = count($pairs);
            $reasons[] = ['type' => 'together', 'title' => "{$n} persone{$of} già segnalate insieme in un'altra ricerca", 'detail' => 'È il precedente più forte: le stesse persone si ritrovano simili più volte.'];
        } elseif ($flagged) {
            $reasons[] = ['type' => 'flag', 'title' => ($flagged === 1 ? "1 persona{$of} già segnalata" : "{$flagged} persone{$of} già segnalate") . ' come duplicato in altre ricerche', 'detail' => 'Segnalate con persone diverse da quelle di questo gruppo.'];
        }
        if ($banned) {
            $reasons[] = ['type' => 'ban', 'title' => $banned === 1 ? "1 account{$of} è bannato" : "{$banned} account{$of} sono bannati", 'detail' => ''];
        }
        if ($malus) {
            $reasons[] = ['type' => 'malus', 'title' => $malus === 1 ? "1 persona{$of} ha già ricevuto un malus" : "{$malus} persone{$of} hanno già ricevuto un malus", 'detail' => ''];
        }
        if ($warned) {
            $reasons[] = ['type' => 'warn', 'title' => $warned === 1 ? "1 persona{$of} è già stata ammonita per duplicati" : "{$warned} persone{$of} sono già state ammonite per duplicati", 'detail' => ''];
        }

        return ['people' => $people, 'reasons' => $reasons];
    }

    // =========================================================================
    // RISPOSTE IN CHIARO
    // =========================================================================

    /** Confronto delle risposte di un gruppo; $files sono nomi di file .sre della ricerca. */
    public function compare(string $directory, array $files, string $prj, string $sid): array
    {
        $paths = [];
        foreach (array_unique($files) as $file) {
            $path = $directory . '/' . $file;
            if (preg_match('/^[A-Za-z0-9_\-]+\.sre\z/', (string) $file) === 1 && is_file($path)) {
                $paths[] = $path;
            }
        }

        return $this->compareInterviews($this->similarity->readInterviews($paths), $this->questions($prj, $sid));
    }

    public function compareInterviews(array $interviews, array $questions): array
    {
        $size  = count($interviews);
        $votes = [];
        foreach ($interviews as $i => $iv) {
            foreach ($iv['answers'] as $key => $value) {
                $votes[$key][$i] = (string) $value;
            }
            foreach ($iv['texts'] as $qid => $text) {
                $votes['t' . $qid][$i] = $text;
            }
        }

        $rows = [];
        foreach ($votes as $key => $values) {
            $counts = array_count_values(array_map(function ($v) {
                return mb_strtolower(trim($v));
            }, $values));
            arsort($counts);
            $common = (string) key($counts);
            $top    = '';
            foreach ($values as $v) {
                if (mb_strtolower(trim($v)) === $common) {
                    $top = $v;
                    break;
                }
            }

            $qid   = (int) substr($key, 1);
            $q     = $questions[$qid] ?? null;
            $row   = $key[0] === 's' ? (int) substr($key, strpos($key, '.') + 1) : null;
            $entry = [
                'qid'      => $qid,
                'row'      => $row,
                'code'     => $q['code'] ?? ('Q' . $qid),
                'text'     => $q['text'] ?? '',
                'item'     => $row === null ? null : ($q['rows'][$row] ?? ('Riga ' . ($row + 1))),
                'answered' => count($values),
                'same'     => reset($counts),
                'top'      => $this->answer($key, $top, $q),
                'equal'    => count($values) === $size && reset($counts) === $size,
            ];
            if ($size <= self::MAX_COLUMNS) {
                $entry['values'] = [];
                foreach (array_keys($interviews) as $i) {
                    $entry['values'][] = isset($values[$i])
                        ? ['text' => $this->answer($key, $values[$i], $q), 'common' => mb_strtolower(trim($values[$i])) === $common]
                        : null;
                }
            }
            $rows[] = $entry;
        }
        usort($rows, function ($a, $b) {
            return [$a['qid'], $a['row']] <=> [$b['qid'], $b['row']];
        });

        return ['size' => $size, 'iids' => array_column($interviews, 'iid'), 'rows' => $rows];
    }

    private function answer(string $key, string $value, ?array $question): string
    {
        $type = $key[0];
        if ($type === 'c') {
            return $question['options'][(int) $value] ?? $value;
        }
        if ($type === 's') {
            return $question['cols'][(int) $value] ?? $value;
        }
        if ($type === 'm') {
            $labels = [];
            foreach (str_split($value) as $i => $bit) {
                if ($bit === '1') {
                    $labels[] = $question['options'][$i] ?? (string) $i;
                }
            }

            return implode(' · ', $labels);
        }

        return $value;
    }

    private function readableSignature(array $signature, array $questions): array
    {
        $out = [];
        foreach ($signature as $s) {
            $q     = $questions[$s['question_id']] ?? null;
            $out[] = [
                'personal'   => $q !== null && self::topic($q) !== null,
                'code'       => $q['code'] ?? ('Q' . $s['question_id']),
                'text'       => $q['text'] ?? '',
                'answer'     => $s['type'] === 'c' ? ($q['options'][(int) $s['answer']] ?? $s['answer']) : $s['answer'],
                'pct'        => $s['pct'],
                'normal_pct' => $s['normal_pct'],
            ];
        }
        // Prima le risposte piu' insolite rispetto al resto della ricerca
        usort($out, function ($a, $b) {
            return ($b['pct'] - $b['normal_pct']) <=> ($a['pct'] - $a['normal_pct']);
        });

        return $out;
    }

    /** Domande da Primis; se non risponde i gruppi si vedono comunque, con i codici al posto dei testi. */
    private function questions(string $prj, string $sid): array
    {
        try {
            $list = $this->primis->listQuestions($prj, $sid)['questions'] ?? [];
        } catch (\Throwable $e) {
            Log::warning("Controlla duplicati: domande non disponibili per {$prj}/{$sid}: " . $e->getMessage());

            return [];
        }

        $codes = [];
        foreach ($list as $q) {
            $codes[(string) ($q['code'] ?? '')] = true;
        }
        $context = $this->sdl->getQuestionContext($prj, $sid, $codes);

        $questions = [];
        foreach ($list as $q) {
            if (!isset($q['id'])) {
                continue;
            }
            $code  = (string) ($q['code'] ?? ('Q' . $q['id']));
            $extra = $context[$code] ?? [];
            $clean = function ($items) {
                return array_map([self::class, 'plain'], (array) $items);
            };
            $questions[(int) $q['id']] = [
                'code'    => $code,
                'text'    => self::plain($q['text'] ?? ''),
                'options' => $clean($q['options'] ?? []),
                'rows'    => $clean(!empty($extra['rows']) ? $extra['rows'] : ($q['rows'] ?? [])),
                'cols'    => $clean($q['cols'] ?? []),
            ];
        }

        return $questions;
    }

    public static function plain($text): string
    {
        $text = preg_replace('#<(script|style)\b.*?</\1>#is', ' ', (string) $text);
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Codice jQuery rimasto nel testo: $(...).nome(...); con parentesi bilanciate, oppure fino in fondo se e' tronco
        $start = '\$\s*(?=\(\s*(?:document|window|function|["\']))';
        $text  = preg_replace(['/' . $start . '(\((?:[^()]++|(?1))*\))(?:\.\w+\s*(?1))*\s*;?/s', '/' . $start . '.*\z/s'], ' ', $text);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    // =========================================================================
    // SEGNALAZIONE
    // =========================================================================

    /** Legami gia' salvati per questa ricerca: uid => [uid simili]. */
    public function links(string $prj, string $sid): array
    {
        $links = [];
        foreach (DB::table('t_panel_similar')->where('prj', $prj)->where('sid', $sid)->get(['uid', 'similar_to']) as $r) {
            $links[$r->uid] = array_values(array_unique(array_merge($links[$r->uid] ?? [], self::splitUids($r->similar_to))));
        }

        return $links;
    }

    /** Lega fra loro i soli utenti indicati, conservando gli altri legami della stessa ricerca. */
    public function flag(string $prj, string $sid, array $uids): void
    {
        $this->changeLinks($prj, $sid, $uids, function (array $current, array $others) {
            return array_values(array_unique(array_merge($current, $others)));
        });
    }

    /** Scioglie i legami fra gli utenti indicati; quelli con altre persone restano. */
    public function unflag(string $prj, string $sid, array $uids): void
    {
        $this->changeLinks($prj, $sid, $uids, function (array $current, array $others) {
            return array_values(array_diff($current, $others));
        });
    }

    /** Una sola riga per utente e ricerca: Qualita' Panel conta le righe come segnalazioni distinte. */
    private function changeLinks(string $prj, string $sid, array $uids, callable $change): void
    {
        DB::transaction(function () use ($prj, $sid, $uids, $change) {
            $rows = DB::table('t_panel_similar')->where('prj', $prj)->where('sid', $sid)->whereIn('uid', $uids)
                ->orderBy('id')->lockForUpdate()->get()->groupBy('uid');
            $now  = now()->format('Y-m-d H:i:s');

            foreach ($uids as $uid) {
                $own     = $rows->get($uid);
                $current = [];
                foreach ($own ?? [] as $r) {
                    $current = array_merge($current, self::splitUids($r->similar_to));
                }
                $current = array_values(array_unique($current));
                $next    = $change($current, array_values(array_diff($uids, [$uid])));
                if ($next === $current) {
                    continue;
                }

                if (!$own) {
                    DB::table('t_panel_similar')->insert(['prj' => $prj, 'sid' => $sid, 'uid' => $uid, 'similar_to' => implode(';', $next), 'flagged_at' => $now]);
                    continue;
                }
                $ids = $own->pluck('id')->all();
                if (!$next) {
                    DB::table('t_panel_similar')->whereIn('id', $ids)->delete();
                    continue;
                }
                DB::table('t_panel_similar')->where('id', array_shift($ids))->update(['similar_to' => implode(';', $next)]);
                if ($ids) {
                    DB::table('t_panel_similar')->whereIn('id', $ids)->delete();
                }
            }
        });
    }

    private static function splitUids($value): array
    {
        return array_values(array_filter(array_map('trim', explode(';', (string) $value)), 'strlen'));
    }
}
