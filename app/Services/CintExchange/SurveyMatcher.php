<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\DB;

/**
 * Matching tra un sondaggio del Feed Cint e gli iscritti Millebytes: SOLO analisi e simulazione.
 * Nessun campione persistente, link, sessione o invito; nessuna scrittura.
 *
 * Qualificazioni supportate: 42 eta', 43 sesso, 12423 macroarea, 12429 regione, 12425 provincia
 * (geografia da CintGeoMap). Semantica dalla documentazione Cint "Matching respondents to survey data":
 *  - ogni qualificazione deve essere soddisfatta (AND tra domande, OR tra i precodes della stessa);
 *  - quota Total aperta; l'iscritto non deve ricadere in nessuna quota chiusa (ricade in una quota
 *    se soddisfa tutte le sue condizioni).
 * Domande SEL (SEL_QUESTIONS) in qualificazioni o quote: sondaggio non campionabile, con motivo dedicato.
 * Requisiti sconosciuti o non supportati non sono mai considerati soddisfatti: una qualificazione non
 * supportata o un operatore non gestito rendono il sondaggio non campionabile; un dato mancante
 * dell'iscritto (es. geografia non verificabile) fa fallire la condizione che lo richiede.
 */
class SurveyMatcher
{
    const QUESTION_AGE = 42;
    const QUESTION_GENDER = 43;

    const SUPPORTED = [
        self::QUESTION_AGE              => 'Età',
        self::QUESTION_GENDER           => 'Sesso',
        CintGeoMap::QUESTION_MACROAREA  => 'Macroarea',
        CintGeoMap::QUESTION_REGION     => 'Regione',
        CintGeoMap::QUESTION_PROVINCE   => 'Provincia',
    ];

    /**
     * Domande SEL (livello socio-economico): domande "dummy" che Cint NON calcola. Profiling Guide Cint: vanno passate
     * nell'Entry Link, altrimenti il rispondente viene terminato. Non le gestiamo: un sondaggio che le usa, nelle
     * qualificazioni o in qualunque quota (anche aperta), non e' campionabile.
     */
    const SEL_QUESTIONS = [
        199411, 199412, 199413, 199414,
        200721, 200722, 200723, 200724, 200725, 200726, 200727, 200728, 200729,
        200730, 200731, 200732, 200733, 200734, 200735, 200736, 200737,
    ];

    const MIN_AGE = 18;
    const DEFAULT_INTERVAL_HOURS = 4;
    const MAX_INTERVAL_HOURS = 720;
    const DEFAULT_MAX_INVITES_24H = 2;
    const MAX_INVITES_24H_LIMIT = 50;

    /** @var QualificationLookup|null */
    private $lookup;

    /** @var InviteHistoryLoader */
    private $history;

    public function __construct(QualificationLookup $lookup = null, InviteHistoryLoader $history = null)
    {
        $this->lookup = $lookup;
        $this->history = $history ?: new InviteHistoryLoader();
    }

    /** Intervallo minimo predefinito (config cint_exchange.sampling.interval_hours, 4 ore). */
    public static function defaultIntervalHours(): int
    {
        return max(0, min(self::MAX_INTERVAL_HOURS, (int) config("cint_exchange.sampling.interval_hours", self::DEFAULT_INTERVAL_HOURS)));
    }

    /** Inviti Cint confermati ammessi nelle ultime 24 ore (config cint_exchange.sampling.max_invites_24h, 2). */
    public static function defaultMaxInvites24h(): int
    {
        return max(1, min(self::MAX_INVITES_24H_LIMIT, (int) config("cint_exchange.sampling.max_invites_24h", self::DEFAULT_MAX_INVITES_24H)));
    }

    /**
     * Campionabilita' del sondaggio dal solo JSON del Feed (nessuna query sugli iscritti).
     *
     * @return array sampleable, blockers[], warnings[], qualifications[], closed_quotas[], supported_questions
     */
    public function analyze(array $data): array
    {
        $blockers = [];
        $warnings = [];

        $sel = self::selQuestions($data);
        if ($sel) {
            $blockers[] = 'Richiede qualificazioni SEL (livello socio-economico) non supportate: QuestionID ' . implode(', ', $sel)
                . '. Cint termina i rispondenti senza dati SEL nell\'Entry Link.';
        }

        if (empty($data['is_live'])) {
            $blockers[] = 'Il sondaggio non è attivo (is_live = false).';
        }
        if (isset($data['message_reason']) && $data['message_reason'] === 'deactivated') {
            $blockers[] = 'Il sondaggio è stato disattivato dal Feed (message_reason = deactivated).';
        }
        if ((int) ($data['recontact_count'] ?? 0) > 0 || !empty($data['respondent_pids'])) {
            $blockers[] = 'Sondaggio recontact: riservato agli ID selezionati dal committente.';
        }
        if (array_key_exists('total_remaining', $data) && is_numeric($data['total_remaining']) && (int) $data['total_remaining'] <= 0) {
            $blockers[] = 'Nessuna disponibilità residua per noi (total_remaining = 0).';
        }

        // qualificazioni generali
        $qualifications = [];
        foreach ($this->listOf($data['survey_qualifications'] ?? null) as $raw) {
            $condition = $this->condition($raw);
            $qualifications[] = $condition;
            if ($condition['problem'] !== null && !self::isSelQuestion($condition['question_id'])) {
                $blockers[] = 'Qualificazione ' . $this->label($condition['question_id']) . ': ' . $condition['problem'];
            }
            $unmapped = $condition['question_id'] !== null ? CintGeoMap::unmappedPrecodes($condition['question_id'], $condition['precodes']) : [];
            if ($unmapped && $condition['problem'] === null) {
                $warnings[] = $this->label($condition['question_id']) . ': ' . count($unmapped) . ' valori senza corrispondenza esatta nel panel (' . implode(', ', array_slice($unmapped, 0, 8)) . (count($unmapped) > 8 ? '…' : '') . ').';
            }
        }

        // quote: Total aperta; le quote chiuse escludono chi vi ricade
        $total = null;
        $closed = [];
        $unverifiable = [];
        foreach ($this->listOf($data['survey_quotas'] ?? null) as $quota) {
            $remaining = is_numeric($quota['number_of_respondents'] ?? null) ? (int) $quota['number_of_respondents'] : null;
            if (strcasecmp((string) ($quota['survey_quota_type'] ?? ''), 'Total') === 0) {
                $total = $remaining;
                continue;
            }
            $conditions = array_map([$this, 'condition'], $this->listOf($quota['questions'] ?? null));
            $problems = array_filter($conditions, function ($c) { return $c['problem'] !== null && !self::isSelQuestion($c['question_id']); });
            $id = $quota['survey_quota_id'] ?? '?';
            if ($sel && !$problems && self::conditionsUseSel($conditions)) {
                continue;   // quota con sole condizioni SEL: motivo dedicato gia' presente
            }
            if ($remaining !== null && $remaining > 0) {
                if ($problems) {
                    $unverifiable[] = ['id' => $id, 'remaining' => $remaining];
                }
                continue;
            }
            if (!$conditions) {
                $blockers[] = 'Quota #' . $id . ' esaurita senza condizioni.';
            } elseif ($problems) {
                $blockers[] = 'Quota #' . $id . ' esaurita con condizioni non supportate: impossibile sapere chi vi ricade.';
            } else {
                $closed[] = ['id' => $id, 'conditions' => $conditions];
            }
        }
        // sottoquote aperte non verificabili: vincolo rilevante se la loro disponibilita' e' inferiore a quella
        // totale (non sappiamo chi vi rientra: le condizioni sconosciute non sono mai considerate soddisfatte)
        foreach ($unverifiable as $q) {
            if ($total !== null && $q['remaining'] < $total) {
                $blockers[] = 'Quota #' . $q['id'] . ' aperta con condizioni non supportate (disponibilità ' . $q['remaining'] . ' su ' . $total . '): impossibile verificare chi vi rientra, esclusa dalla distribuzione automatica.';
            } else {
                $warnings[] = 'Quota #' . $q['id'] . ' aperta con condizioni non supportate ma disponibilità non inferiore al totale: non limita gli inviti.';
            }
        }
        if ($total === null) {
            $blockers[] = 'Quota totale assente nel Feed.';
        } elseif ($total <= 0) {
            $blockers[] = 'Quota totale esaurita.';
        }

        if (!empty($data['collects_pii'])) {
            $warnings[] = 'Il sondaggio raccoglie dati personali (collects_pii).';
        }

        return [
            'sampleable'          => count($blockers) === 0,
            'blockers'            => array_values(array_unique($blockers)),
            'warnings'            => array_values(array_unique($warnings)),
            'qualifications'      => $qualifications,
            'closed_quotas'       => $closed,
            'supported_questions' => self::SUPPORTED,
            'sel_questions'       => $sel,
        ];
    }

    public static function isSelQuestion($questionId): bool
    {
        return is_numeric($questionId) && in_array((int) $questionId, self::SEL_QUESTIONS, true);
    }

    /**
     * QuestionID SEL presenti nelle qualificazioni generali o nelle condizioni di qualunque quota, ordinati.
     *
     * @return int[]
     */
    public static function selQuestions(array $data): array
    {
        $found = [];
        $collect = function ($list) use (&$found) {
            foreach (is_array($list) ? $list : [] as $raw) {
                $id = is_array($raw) && isset($raw['question_id']) ? $raw['question_id'] : null;
                if (self::isSelQuestion($id)) {
                    $found[(int) $id] = true;
                }
            }
        };
        $collect($data['survey_qualifications'] ?? null);
        foreach (is_array($data['survey_quotas'] ?? null) ? $data['survey_quotas'] : [] as $quota) {
            $collect(is_array($quota) ? ($quota['questions'] ?? null) : null);
        }
        $ids = array_keys($found);
        sort($ids);

        return $ids;
    }

    private static function conditionsUseSel(array $conditions): bool
    {
        foreach ($conditions as $c) {
            if (self::isSelQuestion($c['question_id'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Simulazione sugli iscritti del panel (active = 1, confirm = 1, almeno 18 anni).
     */
    public function match(array $data, int $intervalHours = null, int $maxPer24h = null): array
    {
        $now = time();
        $intervalHours = $intervalHours ?? self::defaultIntervalHours();
        $maxPer24h = $maxPer24h ?? self::defaultMaxInvites24h();
        $exclusions = InviteExclusions::none($intervalHours, $maxPer24h, $now);
        if ($this->analyze($data)['sampleable']) {
            // storico Cint del solo sondaggio richiesto: numero fisso di query
            $exclusions = $this->history->load([(int) ($data['survey_id'] ?? 0) => self::groupIds($data)], $intervalHours, $maxPer24h, $now);
        }

        return $this->evaluate($data, $this->profiles(), $intervalHours, $now, $exclusions);
    }

    /** Profili del bacino in streaming (cursore): per chi li trasforma subito senza tenerli tutti in memoria. */
    public function profileCursor()
    {
        return $this->profiles();
    }

    /**
     * Profili del bacino gia' materializzati, da caricare UNA volta e riusare con evaluate() su piu'
     * opportunita' (insieme a un solo InviteHistoryLoader::load() con tutti i sondaggi).
     */
    public function loadProfiles(): array
    {
        $out = [];
        foreach ($this->profiles() as $p) {
            $out[] = (array) $p;
        }

        return $out;
    }

    /**
     * Matching su profili gia' caricati (uid, age, gender, province_id, last_invite = t_user_invites.updated_at).
     *
     * @param iterable              $profiles   oggetti o array
     * @param int                   $now        timestamp di riferimento
     * @param InviteExclusions|null $exclusions storico Cint gia' caricato; null = nessuno storico Cint
     *                                          (resta l'intervallo su t_user_invites). Se presente, intervallo
     *                                          e limite 24 ore sono i suoi.
     */
    public function evaluate(array $data, $profiles, int $intervalHours, int $now, InviteExclusions $exclusions = null): array
    {
        $intervalHours = max(0, min(self::MAX_INTERVAL_HOURS, $intervalHours));
        $exclusions = $exclusions ?: InviteExclusions::none($intervalHours, self::DEFAULT_MAX_INVITES_24H, $now);
        $intervalHours = $exclusions->intervalHours();
        $analysis = $this->analyze($data);
        $result = [
            'interval_hours'          => $intervalHours,
            'max_invites_24h'         => $exclusions->maxPer24h(),
            'history_available'       => $exclusions->historyAvailable(),
            'base'                    => null,
            'failed_by_question'      => [],
            'geo_unverifiable'        => null,
            'excluded_by_quota'       => null,
            'compatible'              => null,
            'excluded_reserved'       => null,
            'excluded_same_survey'    => null,
            'excluded_survey_group'   => null,
            'excluded_by_daily_limit' => null,
            'excluded_by_frequency'   => null,
            'excluded_total'          => null,
            'exclusions'              => [],
            'invitable'               => null,
            'never_invited'           => null,
        ];
        if (!$analysis['sampleable']) {
            return ['analysis' => $analysis, 'result' => $result];
        }

        $survey = $exclusions->forSurvey((int) ($data['survey_id'] ?? 0), self::groupIds($data));
        $byReason = array_fill_keys(array_keys(InviteExclusions::LABELS), 0);
        $base = $compatible = $byQuota = $neverInvited = $geoUnverifiable = 0;
        $failed = [];
        $geoQuestions = [CintGeoMap::QUESTION_MACROAREA, CintGeoMap::QUESTION_REGION, CintGeoMap::QUESTION_PROVINCE];

        foreach ($profiles as $p) {
            $p = (array) $p;
            $age = isset($p['age']) && is_numeric($p['age']) ? (int) $p['age'] : null;
            if ($age === null || $age < self::MIN_AGE) {
                continue;
            }
            $base++;
            $values = $this->profileValues($p);

            $ok = true;
            foreach ($analysis['qualifications'] as $c) {
                if (!$this->satisfies($c, $values)) {
                    $failed[$c['question_id']] = ($failed[$c['question_id']] ?? 0) + 1;
                    if (in_array($c['question_id'], $geoQuestions, true) && $values[$c['question_id']] === null) {
                        $geoUnverifiable++;
                    }
                    $ok = false;
                    break;
                }
            }
            if (!$ok) {
                continue;
            }

            foreach ($analysis['closed_quotas'] as $quota) {
                // true = ricade nella quota chiusa; null = non verificabile (dato mancante): escluso comunque
                if ($this->fallsInto($quota['conditions'], $values) !== false) {
                    $byQuota++;
                    continue 2;
                }
            }
            $compatible++;

            $uid = (string) ($p['uid'] ?? '');
            $legacy = $p['last_invite'] ?? null;
            if ($exclusions->lastContact($uid, $legacy) === null) {
                $neverInvited++;
            }
            $reason = $exclusions->reason($uid, $legacy, $survey);
            if ($reason !== null) {
                $byReason[$reason]++;
            }
        }

        // nell'ordine delle qualificazioni del sondaggio
        $failedLabeled = [];
        foreach ($analysis['qualifications'] as $c) {
            $qid = $c['question_id'];
            if (isset($failed[$qid])) {
                $failedLabeled[] = ['question_id' => $qid, 'label' => $this->label($qid), 'count' => $failed[$qid]];
                unset($failed[$qid]);
            }
        }

        $excluded = array_sum($byReason);
        $list = [];
        foreach (InviteExclusions::LABELS as $key => $label) {
            $list[] = ['key' => $key, 'label' => $label, 'count' => $byReason[$key]];
        }

        $result = array_merge($result, [
            'base'                    => $base,
            'failed_by_question'      => $failedLabeled,
            'geo_unverifiable'        => $geoUnverifiable,
            'excluded_by_quota'       => $byQuota,
            'compatible'              => $compatible,
            'excluded_reserved'       => $byReason[InviteExclusions::RESERVED],
            'excluded_same_survey'    => $byReason[InviteExclusions::SAME_SURVEY],
            'excluded_survey_group'   => $byReason[InviteExclusions::SURVEY_GROUP],
            'excluded_by_daily_limit' => $byReason[InviteExclusions::DAILY_LIMIT],
            'excluded_by_frequency'   => $byReason[InviteExclusions::INTERVAL],
            'excluded_total'          => $excluded,
            'exclusions'              => $list,
            'invitable'               => $compatible - $excluded,
            'never_invited'           => $neverInvited,
            'survey_groups'           => count($survey['groups']),
        ]);

        return ['analysis' => $analysis, 'result' => $result];
    }

    /** Iscritti attivi e confermati con eta' effettiva (anni compiuti oggi) e ultimo invito registrato. */
    protected function profiles()
    {
        return DB::table('t_user_info as u')
            ->leftJoin('t_user_invites as i', 'i.user_id', '=', 'u.user_id')
            ->where('u.active', 1)
            ->where('u.confirm', 1)
            ->whereRaw("u.birth_date REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}'")
            ->selectRaw("u.user_id AS uid, u.gender, u.province_id, i.updated_at AS last_invite,
                TIMESTAMPDIFF(YEAR, STR_TO_DATE(LEFT(u.birth_date, 10), '%Y-%m-%d'), CURDATE()) AS age")
            ->orderBy('u.user_id')
            ->cursor();
    }

    // ------------------------------------------------------------------ riuso nella distribuzione massiva

    /**
     * Valori Cint dell'iscritto (eta', sesso, macroarea, regione, provincia), o null se non ha almeno 18 anni.
     * Da calcolare una volta per profilo e riusare su tutte le opportunita'.
     */
    public function profileValues(array $p)
    {
        $age = isset($p['age']) && is_numeric($p['age']) ? (int) $p['age'] : null;
        if ($age === null || $age < self::MIN_AGE) {
            return null;
        }

        return [self::QUESTION_AGE => (string) $age, self::QUESTION_GENDER => in_array((int) ($p['gender'] ?? 0), [1, 2], true) ? (string) (int) $p['gender'] : null]
            + CintGeoMap::forProvince($p['province_id'] ?? null);
    }

    /** Stesse regole di evaluate(): tutte le qualificazioni soddisfatte e nessuna quota chiusa in cui ricade (o potrebbe). */
    public function qualifies(array $analysis, array $values): bool
    {
        foreach ($analysis['qualifications'] as $c) {
            if (!$this->satisfies($c, $values)) {
                return false;
            }
        }
        foreach ($analysis['closed_quotas'] as $quota) {
            if ($this->fallsInto($quota['conditions'], $values) !== false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Sottoquote APERTE (esclusa la Total) con la disponibilita' residua di ciascuna. supported = false se
     * una condizione non e' gestita: non si puo' sapere chi vi ricade.
     */
    public function openQuotas(array $data): array
    {
        $out = [];
        foreach ($this->listOf($data['survey_quotas'] ?? null) as $quota) {
            $remaining = is_numeric($quota['number_of_respondents'] ?? null) ? (int) $quota['number_of_respondents'] : null;
            if (strcasecmp((string) ($quota['survey_quota_type'] ?? ''), 'Total') === 0 || $remaining === null || $remaining <= 0) {
                continue;
            }
            $conditions = array_map([$this, 'condition'], $this->listOf($quota['questions'] ?? null));
            $problems = array_filter($conditions, function ($c) { return $c['problem'] !== null; });
            $out[] = [
                'id'         => $quota['survey_quota_id'] ?? null,
                'remaining'  => $remaining,
                'conditions' => $conditions,
                // senza condizioni la quota vale per tutti: verificabile (limita come le altre)
                'supported'  => !$problems,
            ];
        }

        return $out;
    }

    /** true ricade nella quota, false no, null non verificabile (dato dell'iscritto mancante). */
    public function quotaMembership(array $conditions, array $values)
    {
        return $this->fallsInto($conditions, $values);
    }

    /**
     * Versione compilata di qualificazioni e quote chiuse (precodes in insiemi), per valutare molti iscritti
     * con le stesse regole di qualifies() ma senza ricerche lineari. Una volta per opportunita'.
     */
    public function compile(array $analysis): array
    {
        $compiled = ['q' => array_map([$this, 'compileCondition'], $analysis['qualifications']), 'closed' => []];
        foreach ($analysis['closed_quotas'] as $quota) {
            $compiled['closed'][] = array_map([$this, 'compileCondition'], $quota['conditions']);
        }

        return $compiled;
    }

    public function compileConditions(array $conditions): array
    {
        return array_map([$this, 'compileCondition'], $conditions);
    }

    /** Equivalente di qualifies() su compile(). */
    public static function qualifiesCompiled(array $compiled, array $values): bool
    {
        foreach ($compiled['q'] as $c) {
            if (!self::matchCompiled($c, $values[$c[0]] ?? null)) {
                return false;
            }
        }
        foreach ($compiled['closed'] as $conditions) {
            if (self::membershipCompiled($conditions, $values) !== false) {
                return false;
            }
        }

        return true;
    }

    /** Equivalente di quotaMembership() su condizioni compilate. */
    public static function membershipCompiled(array $conditions, array $values)
    {
        $unknown = false;
        foreach ($conditions as $c) {
            $v = $values[$c[0]] ?? null;
            if ($v === null) {
                $unknown = true;
            } elseif (!self::matchCompiled($c, $v)) {
                return false;
            }
        }

        return $unknown ? null : true;
    }

    /** [question_id, AND?, insieme dei precodes, unico precode o null] */
    private function compileCondition(array $c): array
    {
        return [$c['question_id'], $c['operator'] === 'AND', array_fill_keys($c['precodes'], true), count($c['precodes']) === 1 ? $c['precodes'][0] : null];
    }

    private static function matchCompiled(array $c, $value): bool
    {
        if ($value === null) {
            return false;
        }

        return $c[1] ? ($c[3] !== null && $c[3] === $value) : isset($c[2][$value]);
    }

    /** Condizione normalizzata, con l'eventuale motivo per cui non e' gestibile. */
    private function condition($raw): array
    {
        $id = isset($raw['question_id']) && is_numeric($raw['question_id']) ? (int) $raw['question_id'] : null;
        $operator = strtoupper(trim((string) ($raw['logical_operator'] ?? '')));
        $precodes = [];
        foreach ((array) ($raw['precodes'] ?? []) as $p) {
            if (is_scalar($p) && !is_bool($p) && trim((string) $p) !== '') {
                $precodes[] = trim((string) $p);
            }
        }
        $precodes = array_values(array_unique($precodes));

        $problem = null;
        if ($id === null || !isset(self::SUPPORTED[$id])) {
            $problem = 'non supportata';
        } elseif (!in_array($operator, ['OR', 'AND'], true)) {
            $problem = 'operatore logico "' . ($operator !== '' ? $operator : 'assente') . '" non gestito';
        } elseif (!$precodes) {
            $problem = 'nessun valore indicato';
        }

        return ['question_id' => $id, 'operator' => $operator, 'precodes' => $precodes, 'problem' => $problem];
    }

    /**
     * OR: il valore dell'iscritto e' tra i precodes. AND su un attributo a valore singolo: tutti i
     * precodes devono coincidere con il valore (possibile solo con un unico precode).
     */
    private function satisfies(array $c, array $values): bool
    {
        $value = $values[$c['question_id']] ?? null;
        if ($value === null) {
            return false; // dato mancante o non verificabile: mai soddisfatto
        }
        if ($c['operator'] === 'AND') {
            return count($c['precodes']) === 1 && $c['precodes'][0] === $value;
        }

        return in_array($value, $c['precodes'], true);
    }

    /**
     * L'iscritto ricade nella quota se soddisfa tutte le sue condizioni.
     *
     * @return bool|null null se una condizione non e' valutabile (dato dell'iscritto mancante) e
     *                   nessuna delle altre lo esclude con certezza
     */
    private function fallsInto(array $conditions, array $values)
    {
        $unknown = false;
        foreach ($conditions as $c) {
            if (($values[$c['question_id']] ?? null) === null) {
                $unknown = true;
            } elseif (!$this->satisfies($c, $values)) {
                return false;
            }
        }

        return $unknown ? null : true;
    }

    private function label($questionId): string
    {
        if ($questionId === null) {
            return 'senza ID';
        }
        if (isset(self::SUPPORTED[$questionId])) {
            return self::SUPPORTED[$questionId] . ' (' . $questionId . ')';
        }
        if (self::isSelQuestion($questionId)) {
            return 'SEL #' . $questionId;
        }
        $q = $this->lookup ? $this->lookup->question((int) $questionId) : null;

        return ($q && ($q['text'] || $q['name']) ? '«' . ($q['text'] ?: $q['name']) . '» ' : '') . '#' . $questionId;
    }

    /** survey_group_ids del Feed come interi. */
    private static function groupIds(array $data): array
    {
        $ids = [];
        foreach ((array) ($data['survey_group_ids'] ?? []) as $g) {
            if (is_numeric($g)) {
                $ids[] = (int) $g;
            }
        }

        return $ids;
    }

    private function listOf($value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
