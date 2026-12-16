<?php

namespace App\Services\CintExchange;

use Carbon\Carbon;

/**
 * Trasforma una riga di cint_exchange_surveys (colonne + JSON del feed) nei dati di scheda e modale.
 * Nessuna interpretazione inventata: un campo assente resta null, una qualificazione non
 * riconosciuta resta il suo codice.
 */
class OpportunityPresenter
{
    /** Domande standard Cint note dalla documentazione (fallback se la Lookup non risponde). */
    const QUESTION_AGE = 42;
    const QUESTION_GENDER = 43;
    const QUESTION_MACROAREA = 12423;

    /**
     * Domande standard Cint per il mercato italiano confermate sui dati reali: riconosciute per ID.
     * Testi e opzioni della Lookup hanno la precedenza; questi valori servono se la Lookup non risponde.
     */
    const KNOWN_QUESTIONS = [
        self::QUESTION_AGE => ['name' => 'AGE', 'text' => 'Età', 'short' => 'Età', 'options' => []],
        self::QUESTION_GENDER => ['name' => 'GENDER', 'text' => 'Sesso', 'short' => 'Sesso', 'options' => ['1' => 'Uomo', '2' => 'Donna']],
        self::QUESTION_MACROAREA => ['name' => 'MACROAREA', 'text' => 'Macroarea geografica', 'short' => 'Macroarea',
            'options' => ['1' => 'Centro', '2' => 'Isole', '3' => 'Nord-Est', '4' => 'Nord-Ovest', '5' => 'Sud']],
    ];

    /** Nomi di domande geografiche nella libreria Cint (match sul campo Name della Lookup). */
    const GEO_NAME_PATTERN = '/(REGION|PROVINCE|PROVINCIA|ZIP|POSTAL|CITY|STATE|COUNTY|DMA|NUTS|AREA)/i';

    /** Valori mostrati per condizione prima di raggrupparli in "altri N". */
    const MAX_VALUES = 40;

    /** Campi del JSON gia' mostrati altrove: esclusi da "Altri campi del feed". */
    const KNOWN_FIELDS = [
        'survey_id', 'survey_name', 'account_name', 'buyer_id', 'target_group_id', 'country_language', 'industry',
        'study_type', 'bid_length_of_interview', 'bid_incidence', 'collects_pii', 'survey_group_ids', 'is_live',
        'survey_quota_calc_type', 'is_only_supplier_in_group', 'revenue_per_interview', 'total_client_entrants',
        'total_remaining', 'completion_percentage', 'conversion', 'length_of_interview', 'overall_completes',
        'mobile_conversion', 'revenue_per_click', 'termination_length_of_interview', 'relationship_type',
        'respondent_pids', 'recontact_count', 'message_reason', 'px_buyer_message', 'survey_quotas',
        'survey_qualifications',
    ];

    /** @var QualificationLookup */
    private $lookup;

    /** @var IncentiveCalculator */
    private $incentives;

    public function __construct(QualificationLookup $lookup, IncentiveCalculator $incentives = null)
    {
        $this->lookup = $lookup;
        $this->incentives = $incentives ?: new IncentiveCalculator();
    }

    public function card($row): array
    {
        $data = $this->decode($row);

        return array_merge($this->base($row, $data), [
            'target' => $this->target($data),
        ]);
    }

    public function detail($row): array
    {
        $data = $this->decode($row);
        $base = $this->base($row, $data);

        $qualifications = [];
        foreach ($this->listOf($data['survey_qualifications'] ?? null) as $condition) {
            $qualifications[] = $this->condition($condition);
        }

        $quotas = [];
        foreach ($this->listOf($data['survey_quotas'] ?? null) as $quota) {
            $conditions = [];
            foreach ($this->listOf($quota['questions'] ?? null) as $condition) {
                $conditions[] = $this->condition($condition);
            }
            $quotas[] = [
                'position'   => count($quotas),
                'id'         => $this->scalar($quota['survey_quota_id'] ?? null),
                'type'       => $this->scalar($quota['survey_quota_type'] ?? null),
                'conversion' => $this->fractionPct($quota['conversion'] ?? null),
                'remaining'  => $this->number($quota['number_of_respondents'] ?? null),
                'conditions' => $conditions,
            ];
        }
        // la quota Total per prima, poi le sottoquote con meno posti residui (le piu' critiche)
        usort($quotas, function ($a, $b) {
            $ta = strcasecmp((string) $a['type'], 'Total') === 0 ? 0 : 1;
            $tb = strcasecmp((string) $b['type'], 'Total') === 0 ? 0 : 1;
            if ($ta !== $tb) {
                return $ta - $tb;
            }

            $byRemaining = ($a['remaining'] ?? PHP_INT_MAX) <=> ($b['remaining'] ?? PHP_INT_MAX);

            return $byRemaining !== 0 ? $byRemaining : $a['position'] - $b['position'];
        });

        $extra = [];
        foreach ($data as $key => $value) {
            if (in_array($key, self::KNOWN_FIELDS, true)) {
                continue;
            }
            $extra[$key] = is_scalar($value) || $value === null ? $this->display($value) : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return array_merge($base, [
            'target'          => $this->target($data),
            'qualifications'  => $qualifications,
            'quotas'          => $quotas,
            'info'            => [
                'Committente (buyer ID)'       => $this->display($data['buyer_id'] ?? null),
                'Settore'                      => $this->display($data['industry'] ?? null),
                'Tipo di studio'               => $this->display($data['study_type'] ?? null),
                'Mercato'                      => $this->display($data['country_language'] ?? null),
                'Relazione'                    => $this->display($data['relationship_type'] ?? null),
                'Raccoglie dati personali'     => $this->yesNo($data['collects_pii'] ?? null),
                'Allocazione riservata a noi'  => $this->yesNo($data['is_only_supplier_in_group'] ?? null),
                'Survey group'                 => $this->joinList($data['survey_group_ids'] ?? null),
                'Target group'                 => $this->display($data['target_group_id'] ?? null),
                'Recontact (ID selezionati)'   => $this->display($data['recontact_count'] ?? null),
                'Motivo ultimo messaggio'      => $this->display($data['message_reason'] ?? null),
            ],
            'buyer_tags'      => array_values(array_filter(array_map([$this, 'scalar'], $this->listOf($data['px_buyer_message'] ?? null, false)), 'strlen')),
            'extra'           => $extra,
            'lookup_ready'    => $this->lookup->isAvailable(),
        ]);
    }

    private function base($row, array $data): array
    {
        $rpi = $row->revenue_per_interview !== null ? (float) $row->revenue_per_interview : null;
        $calc = $this->scalar($data['survey_quota_calc_type'] ?? null);

        return [
            'id'               => (int) $row->survey_id,
            'name'             => $row->survey_name,
            'account'          => $row->account_name,
            'live'             => (bool) $row->is_live,
            'reason'           => $row->message_reason,
            'rpi'              => $rpi,
            'currency'         => $row->currency_code,
            'rpc'              => $this->number($data['revenue_per_click'] ?? null, true),
            'loi_bid'          => $row->bid_length_of_interview !== null ? (float) $row->bid_length_of_interview : null,
            'loi_median'       => $this->positiveNumber($data['length_of_interview'] ?? null),
            'loi_termination'  => $this->positiveNumber($data['termination_length_of_interview'] ?? null),
            'ir_bid'           => $row->bid_incidence !== null ? (float) $row->bid_incidence : null,
            'conversion'       => $this->fractionPct($data['conversion'] ?? null),
            'mobile_conversion' => $this->fractionPct($data['mobile_conversion'] ?? null),
            'completion'       => $this->fractionPct($data['completion_percentage'] ?? null),
            'overall_completes' => $this->number($data['overall_completes'] ?? null),
            'client_entrants'  => $this->number($data['total_client_entrants'] ?? null),
            'remaining'        => $row->total_remaining !== null ? (int) $row->total_remaining : null,
            'calc_type'        => in_array($calc, ['completes', 'prescreens'], true) ? $calc : null,
            'calc_label'       => $calc === 'prescreens' ? 'prescreen' : ($calc === 'completes' ? 'complete' : null),
            'updated_at'       => $row->updated_at ? Carbon::parse($row->updated_at) : null,
            // Bytes previsti e ricavo residuo, dal valore originale del JSON (non dalla colonna arrotondata)
            'incentive'        => $this->incentives->forOpportunity($data),
        ];
    }

    /** Target sintetico: eta', genere e area geografica, solo se presenti nelle qualificazioni. */
    private function target(array $data): array
    {
        $byQuestion = [];
        foreach ($this->listOf($data['survey_qualifications'] ?? null) as $condition) {
            $id = isset($condition['question_id']) && is_numeric($condition['question_id']) ? (int) $condition['question_id'] : null;
            if ($id !== null) {
                $byQuestion[$id] = array_values(array_filter(array_map([$this, 'scalar'], $this->listOf($condition['precodes'] ?? null, false)), 'strlen'));
            }
        }
        if (!$byQuestion) {
            return ['age' => null, 'gender' => null, 'area' => null, 'others' => 0];
        }

        $questions = $this->lookup->questions();
        $nameOf = function ($id) use ($questions) {
            return isset($questions[$id]['name']) ? strtoupper((string) $questions[$id]['name']) : null;
        };

        $age = $gender = $area = null;
        $used = [];
        foreach ($byQuestion as $id => $codes) {
            $name = $nameOf($id);
            if ($age === null && ($id === self::QUESTION_AGE || $name === 'AGE')) {
                $age = $this->ageRange($codes);
                $used[] = $id;
            } elseif ($gender === null && ($id === self::QUESTION_GENDER || $name === 'GENDER')) {
                $gender = $this->genderLabel($id, $codes);
                $used[] = $id;
            } elseif ($area === null && ($id === self::QUESTION_MACROAREA || ($name !== null && preg_match(self::GEO_NAME_PATTERN, $name)))) {
                $area = $this->areaLabel($id, $codes, $this->questionInfo($id) ?: ['name' => $name, 'text' => null]);
                $used[] = $id;
            }
        }

        return [
            'age'    => $age,
            'gender' => $gender,
            'area'   => $area,
            'others' => count($byQuestion) - count($used),
        ];
    }

    private function ageRange(array $codes)
    {
        $ages = array_map('intval', array_filter($codes, 'ctype_digit'));
        if (!$ages) {
            return null;
        }
        $ages = array_values(array_unique($ages));
        sort($ages);
        $ranges = [];
        $start = $prev = $ages[0];
        foreach (array_slice($ages, 1) as $age) {
            if ($age !== $prev + 1) {
                $ranges[] = $start === $prev ? (string) $start : $start . '–' . $prev;
                $start = $age;
            }
            $prev = $age;
        }
        $ranges[] = $start === $prev ? (string) $start : $start . '–' . $prev;

        return implode(', ', $ranges) . ' anni';
    }

    private function genderLabel(int $id, array $codes)
    {
        if (!$codes) {
            return null;
        }
        $options = $this->optionsOf($id);
        if (count($options) > 0 && count(array_diff(array_keys($options), $codes)) === 0) {
            return 'Tutti';
        }
        $labels = [];
        foreach ($codes as $code) {
            $labels[] = isset($options[$code]) ? $options[$code] : 'Codice ' . $code;
        }

        return implode(', ', $labels);
    }

    private function areaLabel(int $id, array $codes, array $question)
    {
        $label = isset(self::KNOWN_QUESTIONS[$id]) ? self::KNOWN_QUESTIONS[$id]['short']
            : ($this->geoLabel((string) $question['name']) ?: ($question['text'] ?: $question['name']));
        if (count($codes) > 3) {
            return $label . ': ' . count($codes) . ' valori';
        }
        $options = $this->optionsOf($id);
        $values = [];
        foreach ($codes as $code) {
            $values[] = isset($options[$code]) ? $options[$code] : 'Codice ' . $code;
        }

        return $label . ': ' . implode(', ', $values);
    }

    /** Domanda dalla Lookup; per gli ID confermati, nome/testo di riserva se la Lookup non la conosce. */
    private function questionInfo(int $id)
    {
        $question = $this->lookup->question($id);
        if (isset(self::KNOWN_QUESTIONS[$id])) {
            $known = self::KNOWN_QUESTIONS[$id];

            return [
                'name' => $question['name'] ?? $known['name'],
                'text' => isset($question['text']) && $question['text'] !== '' ? $question['text'] : $known['text'],
                'type' => $question['type'] ?? null,
            ];
        }

        return $question;
    }

    /** Opzioni dalla Lookup, completate con quelle confermate per gli ID noti. */
    private function optionsOf(int $id): array
    {
        $options = $this->lookup->options($id);

        return isset(self::KNOWN_QUESTIONS[$id]) ? $options + self::KNOWN_QUESTIONS[$id]['options'] : $options;
    }

    /** Etichetta breve per la scheda; null se il nome Cint non e' tra quelli noti (si usa il testo della domanda). */
    private function geoLabel(string $name)
    {
        $map = ['REGION' => 'Regione', 'PROVINCE' => 'Provincia', 'PROVINCIA' => 'Provincia', 'ZIP' => 'CAP',
            'POSTAL' => 'CAP', 'CITY' => 'Città', 'NUTS' => 'Area NUTS'];
        foreach ($map as $needle => $label) {
            if (stripos($name, $needle) !== false) {
                return $label;
            }
        }

        return null;
    }

    /** Condizione (qualificazione o quota): domanda tradotta se nota, valori tradotti se noti. */
    private function condition(array $condition): array
    {
        $id = isset($condition['question_id']) && is_numeric($condition['question_id']) ? (int) $condition['question_id'] : null;
        $codes = array_values(array_filter(array_map([$this, 'scalar'], $this->listOf($condition['precodes'] ?? null, false)), 'strlen'));
        $question = $id !== null ? $this->questionInfo($id) : null;
        $isAge = $id === self::QUESTION_AGE || ($question && strtoupper((string) $question['name']) === 'AGE');
        $options = $id !== null && $codes && !$isAge ? $this->optionsOf($id) : [];

        $values = [];
        foreach ($codes as $code) {
            $values[] = ['code' => $code, 'text' => isset($options[$code]) ? $options[$code] : null];
        }
        return [
            'question_id' => $id,
            'name'        => $question['name'] ?? null,
            'text'        => $question['text'] ?? null,
            'known'       => $question !== null,
            'operator'    => $this->scalar($condition['logical_operator'] ?? null),
            'summary'     => $isAge ? $this->ageRange($codes) : null,
            'values'      => array_slice($values, 0, self::MAX_VALUES),
            'more'        => array_slice($values, self::MAX_VALUES),
            'count'       => count($values),
        ];
    }

    /** JSON del Feed salvato per il sondaggio (array vuoto se illeggibile). */
    public function rawData($row): array
    {
        return $this->decode($row);
    }

    private function decode($row): array
    {
        $data = is_string($row->data ?? null) ? json_decode($row->data, true) : null;

        return is_array($data) ? $data : [];
    }

    /** Lista di oggetti (array associativi) o di scalari; qualunque altra forma diventa []. */
    private function listOf($value, bool $objects = true): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if ($objects ? is_array($item) : (is_scalar($item) && !is_bool($item))) {
                $out[] = $item;
            }
        }

        return $out;
    }

    private function scalar($value)
    {
        return is_scalar($value) && !is_bool($value) ? trim((string) $value) : null;
    }

    private function number($value, bool $float = false)
    {
        if (!is_numeric($value)) {
            return null;
        }

        return $float ? (float) $value : (int) round((float) $value);
    }

    /** Durate mediane Cint: 0 significa "non ancora calcolata" (meno di 6 casi), non zero minuti. */
    private function positiveNumber($value)
    {
        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }

    /** conversion, mobile_conversion e completion_percentage arrivano sempre come frazione (0.39 = 39%). */
    private function fractionPct($value)
    {
        if (!is_numeric($value)) {
            return null;
        }
        $value = (float) $value;

        return $value * 100;
    }

    private function yesNo($value)
    {
        return is_bool($value) ? ($value ? 'Sì' : 'No') : null;
    }

    private function joinList($value)
    {
        $items = array_filter(array_map([$this, 'scalar'], $this->listOf($value, false)), 'strlen');

        return $items ? implode(', ', $items) : null;
    }

    private function display($value)
    {
        if (is_bool($value)) {
            return $value ? 'Sì' : 'No';
        }
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return is_scalar($value) ? (string) $value : null;
    }
}
