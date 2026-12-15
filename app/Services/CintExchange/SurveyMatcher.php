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

    const MIN_AGE = 18;
    const DEFAULT_INTERVAL_HOURS = 24;
    const MAX_INTERVAL_HOURS = 720;

    /** @var QualificationLookup|null */
    private $lookup;

    public function __construct(QualificationLookup $lookup = null)
    {
        $this->lookup = $lookup;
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
            if ($condition['problem'] !== null) {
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
        foreach ($this->listOf($data['survey_quotas'] ?? null) as $quota) {
            $remaining = is_numeric($quota['number_of_respondents'] ?? null) ? (int) $quota['number_of_respondents'] : null;
            if (strcasecmp((string) ($quota['survey_quota_type'] ?? ''), 'Total') === 0) {
                $total = $remaining;
                continue;
            }
            $conditions = array_map([$this, 'condition'], $this->listOf($quota['questions'] ?? null));
            $problems = array_filter($conditions, function ($c) { return $c['problem'] !== null; });
            $id = $quota['survey_quota_id'] ?? '?';
            if ($remaining !== null && $remaining > 0) {
                if ($problems) {
                    $warnings[] = 'Quota #' . $id . ' aperta con condizioni non supportate: non esclude nessuno.';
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
        if ($total === null) {
            $blockers[] = 'Quota totale assente nel Feed.';
        } elseif ($total <= 0) {
            $blockers[] = 'Quota totale esaurita.';
        }

        if (!empty($data['collects_pii'])) {
            $warnings[] = 'Il sondaggio raccoglie dati personali (collects_pii).';
        }
        if (!empty($data['survey_group_ids'])) {
            $warnings[] = 'Survey group presenti: il controllo dei duplicati per survey group non è ancora attivo.';
        }

        return [
            'sampleable'          => count($blockers) === 0,
            'blockers'            => array_values(array_unique($blockers)),
            'warnings'            => array_values(array_unique($warnings)),
            'qualifications'      => $qualifications,
            'closed_quotas'       => $closed,
            'supported_questions' => self::SUPPORTED,
        ];
    }

    /**
     * Simulazione sugli iscritti del panel (active = 1, confirm = 1, almeno 18 anni).
     */
    public function match(array $data, int $intervalHours = self::DEFAULT_INTERVAL_HOURS): array
    {
        return $this->evaluate($data, $this->profiles(), $intervalHours, time());
    }

    /**
     * Matching su profili gia' caricati (uid, age, gender, province_id, last_invite).
     *
     * @param iterable $profiles oggetti o array
     * @param int      $now      timestamp di riferimento
     */
    public function evaluate(array $data, $profiles, int $intervalHours, int $now): array
    {
        $intervalHours = max(0, min(self::MAX_INTERVAL_HOURS, $intervalHours));
        $analysis = $this->analyze($data);
        $result = [
            'interval_hours'     => $intervalHours,
            'base'               => null,
            'failed_by_question' => [],
            'geo_unverifiable'   => null,
            'excluded_by_quota'  => null,
            'compatible'         => null,
            'excluded_by_frequency' => null,
            'invitable'          => null,
            'never_invited'      => null,
        ];
        if (!$analysis['sampleable']) {
            return ['analysis' => $analysis, 'result' => $result];
        }

        $threshold = $now - $intervalHours * 3600;
        $base = $compatible = $byQuota = $byFrequency = $neverInvited = $geoUnverifiable = 0;
        $failed = [];
        $geoQuestions = [CintGeoMap::QUESTION_MACROAREA, CintGeoMap::QUESTION_REGION, CintGeoMap::QUESTION_PROVINCE];

        foreach ($profiles as $p) {
            $p = (array) $p;
            $age = isset($p['age']) && is_numeric($p['age']) ? (int) $p['age'] : null;
            if ($age === null || $age < self::MIN_AGE) {
                continue;
            }
            $base++;
            $values = [self::QUESTION_AGE => (string) $age, self::QUESTION_GENDER => in_array((int) ($p['gender'] ?? 0), [1, 2], true) ? (string) (int) $p['gender'] : null]
                + CintGeoMap::forProvince($p['province_id'] ?? null);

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

            $last = !empty($p['last_invite']) ? strtotime((string) $p['last_invite']) : false;
            if ($last === false) {
                $neverInvited++;
            } elseif ($last > $threshold) {
                $byFrequency++;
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

        $result = array_merge($result, [
            'base'                  => $base,
            'failed_by_question'    => $failedLabeled,
            'geo_unverifiable'      => $geoUnverifiable,
            'excluded_by_quota'     => $byQuota,
            'compatible'            => $compatible,
            'excluded_by_frequency' => $byFrequency,
            'invitable'             => $compatible - $byFrequency,
            'never_invited'         => $neverInvited,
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
        $q = $this->lookup ? $this->lookup->question((int) $questionId) : null;

        return ($q && ($q['text'] || $q['name']) ? '«' . ($q['text'] ?: $q['name']) . '» ' : '') . '#' . $questionId;
    }

    private function listOf($value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
