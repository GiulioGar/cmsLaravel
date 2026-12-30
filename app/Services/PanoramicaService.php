<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Panoramica field domanda per domanda.
 *
 * Tutte le analisi leggono i file .sre in un solo passaggio e accumulano solo
 * contatori (mai le interviste intere), per restare leggeri anche con
 * migliaia di file. Attribuzione dell'uscita: ultima domanda da sistema
 * (prima riga del .sre), come la vista predefinita di fieldControl; se l'intervista
 * non ha una risposta a quella domanda, ultima domanda nel File Dati.
 */
class PanoramicaService
{
    const STATUS_COMPLETE  = 3;
    const STATUS_SCREENOUT = 4;
    const STATUS_QUOTAFULL = 5;
    const STATUS_SOSPESE   = 0;
    const STATUS_BLOCCATE  = 7;

    // Tipi di domanda mostrati nel menu laterale
    const SUPPORTED_TYPES = ['choice', 'scale', 'open'];

    // Oltre questo numero di valori distinti una variabile non e' incrociabile
    const MAX_CROSS_VALUES = 30;

    /** @var FieldControlSreService */
    private $sre;

    /** @var PanoramicaSdlService */
    private $sdl;

    private $multicountry;

    /** @var string Codice ISO3 del paese analizzato nelle ricerche multicountry ('' = tutti) */
    private $country = '';

    /** @var CiroSurveyService */
    private $ciro;

    /** @var string[] tipi di intervista Ciro esclusi dall'analisi (chiavi di CiroSurveyService::SPECIAL_KINDS) */
    private $excludedKinds = [];

    private $fileLists = [];

    /** @var ExitQuestionService */
    private $exitQuestion;

    /** @var array ordine del questionario della ricerca in lettura, per la domanda di uscita */
    private $order = [];

    /** @var array file .sre => tipo di intervista, gia' letti in questa richiesta */
    private $fileKinds = [];

    public function __construct(FieldControlSreService $sre, PanoramicaSdlService $sdl, MulticountryService $multicountry, CiroSurveyService $ciro, ExitQuestionService $exitQuestion)
    {
        $this->exitQuestion = $exitQuestion;
        $this->ciro = $ciro;
        $this->sre = $sre;
        $this->sdl = $sdl;
        $this->multicountry = $multicountry;
    }

    public function setCountry(string $code): void
    {
        $this->country = preg_match('/^[A-Z]{3}$/', $code) ? $code : '';
    }

    /** @param string $kinds tipi separati da virgola (es. "synthetic,test"); quelli sconosciuti sono ignorati */
    public function setExcludedKinds(string $kinds): void
    {
        $this->excludedKinds = array_values(array_intersect(array_keys(CiroSurveyService::SPECIAL_KINDS), explode(',', $kinds)));
    }

    public function excludedKinds(): array
    {
        return $this->excludedKinds;
    }

    /** Interviste reali, sintetiche e di collaudo del paese scelto, prima delle esclusioni; null se non e' Ciro. */
    public function getKindCounts(string $prj, string $sid): ?array
    {
        $inspection = $this->ciro->inspect($prj, $sid);
        if (!$inspection['is_ciro']) {
            return null;
        }

        return Cache::remember("panoramica_kinds_v1_{$prj}_{$sid}_{$this->country}", now()->addMinutes(5), function () use ($prj, $sid, $inspection) {
            $counts = array_fill_keys(CiroSurveyService::SYNTH_OPTIONS, 0);
            foreach ($this->countryFiles($prj, $sid) as $file) {
                $counts[$this->fileKind($file, $inspection)]++;
            }

            return $counts;
        });
    }

    private function fileKind(string $file, array $inspection): string
    {
        if (!isset($this->fileKinds[$file])) {
            $this->fileKinds[$file] = $this->ciro->readSre($file, $inspection)['kind'];
        }

        return $this->fileKinds[$file];
    }

    /** Parte finale delle chiavi di cache: ogni combinazione di filtri ha i suoi risultati */
    private function filterKey(): string
    {
        return $this->country . ($this->excludedKinds ? '_no-' . implode('-', $this->excludedKinds) : '');
    }

    /** File .sre da analizzare: paese scelto, senza i tipi di intervista esclusi */
    private function sreFiles(string $prj, string $sid): array
    {
        $this->order = $this->exitQuestion->order($prj, $sid);
        $files = $this->countryFiles($prj, $sid);
        $inspection = $this->excludedKinds ? $this->ciro->inspect($prj, $sid) : null;

        if (!$inspection || !$inspection['is_ciro']) {
            return $files;
        }

        return array_values(array_filter($files, function ($file) use ($inspection) {
            return !in_array($this->fileKind($file, $inspection), $this->excludedKinds, true);
        }));
    }

    private function countryFiles(string $prj, string $sid): array
    {
        // il filtro paese legge ogni file: una volta sola per richiesta
        $key = "{$prj}|{$sid}|{$this->country}";

        if (!isset($this->fileLists[$key])) {
            $this->fileLists[$key] = $this->multicountry->filterFiles(
                $this->sre->getSreFiles($this->sre->resolveResultsDirectory($prj, $sid)),
                $sid,
                $this->country
            );
        }

        return $this->fileLists[$key];
    }

    /*
    |--------------------------------------------------------------------------
    | CATALOGO DOMANDE (Primis)
    |--------------------------------------------------------------------------
    */

    public function getQuestionCatalog(PrimisApiService $primis, string $prj, string $sid): array
    {
        $cacheKey = "panoramica_catalog_v5_{$prj}_{$sid}";

        return Cache::remember($cacheKey, now()->addMinutes(10), function () use ($primis, $prj, $sid) {
            try {
                $response = $primis->listQuestions($prj, $sid);
            } catch (\Exception $e) {
                return [];
            }

            if (empty($response['questions']) || !is_array($response['questions'])) {
                return [];
            }

            $catalog = [];
            foreach ($response['questions'] as $q) {
                $type = $q['type'] ?? '';
                if (!isset($q['id']) || !in_array($type, self::SUPPORTED_TYPES, true)) {
                    continue;
                }

                $catalog[] = [
                    'id'        => (int) $q['id'],
                    'code'      => (string) ($q['code'] ?? $q['id']),
                    'text'      => $this->cleanLabel($q['text'] ?? ''),
                    'type'      => $type,
                    'selection' => $q['selection'] ?? null,
                    'options'   => array_map([$this, 'cleanLabel'], $q['options'] ?? []),
                    'rows'      => array_map([$this, 'cleanLabel'], $q['rows'] ?? []),
                    'cols'      => array_map([$this, 'cleanLabel'], $q['cols'] ?? []),
                    'context'   => null,
                    'loop'      => null,
                ];
            }

            return $this->applySdlContext($prj, $sid, $catalog);
        });
    }

    /**
     * Arricchisce il catalogo con quanto ricavato dall'SDL: etichetta del
     * ciclo (es. Q12p3 -> Tananai) e righe reali al posto dei segnaposto.
     */
    private function applySdlContext(string $prj, string $sid, array $catalog): array
    {
        $codes = [];
        foreach ($catalog as $q) {
            $codes[$q['code']] = true;
        }

        try {
            $contexts = $this->sdl->getQuestionContext($prj, $sid, $codes);
        } catch (\Exception $e) {
            return $catalog;
        }

        foreach ($catalog as &$q) {
            $ctx = $contexts[$q['code']] ?? null;
            if ($ctx === null) {
                continue;
            }
            $q['context'] = $ctx['context'];
            $q['loop'] = $ctx['loop'];
            // Righe sostituite solo se la forma coincide con quella di Primis
            if (!empty($ctx['rows']) && count($ctx['rows']) === count($q['rows'])) {
                $q['rows'] = array_values($ctx['rows']);
            }
        }
        unset($q);

        return $catalog;
    }

    public function findQuestion(array $catalog, int $questionId): ?array
    {
        foreach ($catalog as $q) {
            if ($q['id'] === $questionId) {
                return $q;
            }
        }
        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | RIEPILOGO GENERALE (menu laterale + KPI)
    |--------------------------------------------------------------------------
    */

    /**
     * Totali per stato + per ogni domanda: quante interviste ci sono arrivate
     * e quante sono uscite (screenout/quotafull) proprio li'.
     */
    public function getSummary(string $prj, string $sid): array
    {
        $cacheKey = "panoramica_summary_v8_{$prj}_{$sid}_{$this->filterKey()}";

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($prj, $sid) {
            $files = $this->sreFiles($prj, $sid);

            $totals = [
                self::STATUS_COMPLETE  => 0,
                self::STATUS_SCREENOUT => 0,
                self::STATUS_QUOTAFULL => 0,
                self::STATUS_SOSPESE   => 0,
                self::STATUS_BLOCCATE  => 0,
            ];
            $perQuestion = [];
            // [stato][qid][indice opzione] => conteggio: risposta data all'ultima
            // domanda di chi non ha completato (solo domande a scelta)
            $exitAnswers = [];
            // [qid][indice opzione] => conteggio su tutti quelli arrivati alla domanda:
            // per differenza si ricava cosa scelgono quelli che proseguono, e quindi
            // il filtro di uscita (es. esce chi NON sceglie un'opzione)
            $answerCounts = [];
            // Come sopra per le risposte numeriche (es. eta'): [qid][valore] e [stato][qid][valore]
            $numberCounts = [];
            $exitNumbers = [];
            $variableValues = [];
            $variablePresence = [];
            // [variabile][qid][valore][opzione] => conteggio, per associare etichette
            $variablePairs = [];

            foreach ($files as $file) {
                $interview = $this->readInterview($file);
                if ($interview === null) {
                    continue;
                }

                $status = $interview['status'];
                if (isset($totals[$status])) {
                    $totals[$status]++;
                }

                $crossTags = [];
                foreach ($interview['tags'] as $key => $value) {
                    if (!$this->isCrossableVariable($key)) {
                        continue;
                    }
                    if (!isset($variableValues[$key])) {
                        $variableValues[$key] = [];
                    }
                    // Oltre la soglia la variabile non e' incrociabile: smettiamo di raccogliere
                    if (count($variableValues[$key]) <= self::MAX_CROSS_VALUES) {
                        $variableValues[$key][$value] = true;
                        $crossTags[$key] = $value;
                    }
                }

                if (!empty($crossTags)) {
                    foreach ($crossTags as $key => $value) {
                        $variablePresence[$key] = ($variablePresence[$key] ?? 0) + 1;
                    }
                    // Solo choice singole (4 campi): candidate a contenere l'etichetta della variabile
                    foreach ($interview['rows'] as $qid => $parts) {
                        if (($parts[0] ?? '') !== 'choice' || count($parts) !== 4 || (int) $parts[3] < 0) {
                            continue;
                        }
                        $opt = (int) $parts[3];
                        foreach ($crossTags as $key => $value) {
                            $variablePairs[$key][$qid][$value][$opt] = ($variablePairs[$key][$qid][$value][$opt] ?? 0) + 1;
                        }
                    }
                }

                foreach ($interview['rows'] as $qid => $parts) {
                    if (!isset($perQuestion[$qid])) {
                        $perQuestion[$qid] = ['reached' => 0, 'complete' => 0, 'screenout' => 0, 'quotafull' => 0, 'sospese' => 0, 'bloccate' => 0];
                    }
                    $perQuestion[$qid]['reached']++;
                    if ($status === self::STATUS_COMPLETE) {
                        $perQuestion[$qid]['complete']++;
                    }
                    if (($parts[0] ?? '') === 'choice') {
                        foreach ($this->parseChoice($parts) as $idx) {
                            $answerCounts[$qid][$idx] = ($answerCounts[$qid][$idx] ?? 0) + 1;
                        }
                    } elseif (($number = $this->wholeNumber($parts)) !== null) {
                        $numberCounts[$qid][$number] = ($numberCounts[$qid][$number] ?? 0) + 1;
                    }
                }

                $exitQid = $interview['exit_qid'];
                $exitKey = $status === self::STATUS_COMPLETE ? null : $this->statusKey($status);
                if ($exitQid > 0 && $exitKey !== null) {
                    // Bloccate: la domanda e' stata vista ma non ha una riga, eppure ci sono arrivate
                    if (!isset($interview['rows'][$exitQid])) {
                        $perQuestion[$exitQid] = $perQuestion[$exitQid] ?? ['reached' => 0, 'complete' => 0, 'screenout' => 0, 'quotafull' => 0, 'sospese' => 0, 'bloccate' => 0];
                        $perQuestion[$exitQid]['reached']++;
                    }
                    $perQuestion[$exitQid][$exitKey]++;

                    $parts = $interview['rows'][$exitQid] ?? [];
                    if (($parts[0] ?? '') === 'choice') {
                        foreach ($this->parseChoice($parts) as $idx) {
                            $exitAnswers[$exitKey][$exitQid][$idx] = ($exitAnswers[$exitKey][$exitQid][$idx] ?? 0) + 1;
                        }
                    } elseif (($number = $this->wholeNumber($parts)) !== null) {
                        $exitNumbers[$exitKey][$exitQid][$number] = ($exitNumbers[$exitKey][$exitQid][$number] ?? 0) + 1;
                    }
                }
            }

            // Variabili incrociabili: almeno 2 valori distinti e non troppi
            $variables = [];
            foreach ($variableValues as $key => $values) {
                $count = count($values);
                if ($count < 2 || $count > self::MAX_CROSS_VALUES) {
                    continue;
                }
                $list = array_map('strval', array_keys($values));
                natsort($list);
                $variables[$key] = array_values($list);
            }
            ksort($variables);

            return [
                'files'        => count($files),
                'complete'     => $totals[self::STATUS_COMPLETE],
                'screenout'    => $totals[self::STATUS_SCREENOUT],
                'quotafull'    => $totals[self::STATUS_QUOTAFULL],
                'sospese'      => $totals[self::STATUS_SOSPESE],
                'bloccate'     => $totals[self::STATUS_BLOCCATE],
                'per_question' => $perQuestion,
                'exit_answers' => $exitAnswers,
                'answer_counts' => $answerCounts,
                'exit_numbers' => $exitNumbers,
                'number_counts' => $numberCounts,
                'variables'    => $variables,
                'variable_links' => $this->findVariableLinks($variables, $variablePairs, $variablePresence),
            ];
        });
    }

    /**
     * Cerca, per ogni variabile, una choice singola in cui ogni valore della
     * variabile corrisponde sempre alla stessa opzione (es. cella -> persSelez):
     * quell'opzione diventa l'etichetta del valore.
     */
    private function findVariableLinks(array $variables, array $pairs, array $presence): array
    {
        $links = [];

        foreach ($variables as $key => $values) {
            $best = null;

            foreach ($pairs[$key] ?? [] as $qid => $byValue) {
                $total = 0;
                $pure = 0;
                $map = [];
                $usedOptions = [];

                foreach ($byValue as $value => $options) {
                    $max = max($options);
                    $map[(string) $value] = (int) array_search($max, $options, true);
                    $usedOptions[$map[(string) $value]] = true;
                    $total += array_sum($options);
                    $pure += $max;
                }

                $isComplete = count($map) === count($values);
                $isInjective = count($usedOptions) === count($map);
                $coverage = ($presence[$key] ?? 0) > 0 ? $total / $presence[$key] : 0;
                $purity = $total > 0 ? $pure / $total : 0;

                if (!$isComplete || !$isInjective || $coverage < 0.8 || $purity < 0.95) {
                    continue;
                }
                if ($best === null || $total > $best['total'] || ($total === $best['total'] && $purity > $best['purity'])) {
                    $best = ['question_id' => (int) $qid, 'map' => $map, 'total' => $total, 'purity' => $purity];
                }
            }

            if ($best !== null) {
                $links[$key] = ['question_id' => $best['question_id'], 'map' => $best['map']];
            }
        }

        return $links;
    }

    /**
     * Etichette leggibili per i valori delle variabili incrociabili.
     * 1) dai dati: opzione della domanda associata (findVariableLinks)
     * 2) dall'SDL: vector X = new vector {...} usato come X.get(var),
     *    anche con scostamento lineare (es. leg=cella+1)
     * Restituisce [var => ['source' => string, 'labels' => [valore => etichetta]]].
     */
    public function getVariableLabels(string $prj, string $sid, array $summary, array $catalog): array
    {
        $variables = $summary['variables'] ?? [];
        $result = [];

        foreach ($summary['variable_links'] ?? [] as $key => $link) {
            $question = $this->findQuestion($catalog, $link['question_id']);
            if ($question === null) {
                continue;
            }
            $labels = [];
            foreach ($link['map'] as $value => $optIdx) {
                $labels[(string) $value] = $question['options'][$optIdx] ?? (string) $value;
            }
            $result[$key] = ['source' => $question['code'], 'labels' => $labels];
        }

        $missing = array_diff(array_keys($variables), array_keys($result));
        if (!empty($missing)) {
            foreach ($this->sdl->getVariableVectors($prj, $sid, $missing) as $key => $vector) {
                $labels = [];
                foreach ($variables[$key] as $value) {
                    $idx = is_numeric($value) ? (int) $value - $vector['offset'] : -1;
                    if (isset($vector['items'][$idx]) && $vector['items'][$idx] !== '') {
                        $labels[(string) $value] = $vector['items'][$idx];
                    }
                }
                if (!empty($labels)) {
                    $result[$key] = ['source' => 'SDL', 'labels' => $labels];
                }
            }
        }

        return $result;
    }


    /**
     * Mappa nome file .sre -> panel, con la stessa classificazione di
     * fieldControl (pan=, poi UID Interactive, altrimenti "Da lista"),
     * piu' l'elenco dei panel presenti tra le complete.
     */
    public function getPanelMap(string $prj, string $sid): array
    {
        $cacheKey = "panoramica_panel_map_v2_{$prj}_{$sid}_{$this->filterKey()}";

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($prj, $sid) {
            $files = $this->sreFiles($prj, $sid);
            $map = [];
            $completePanels = [];
            foreach ($this->sre->buildInterviewDataset($files, $prj, $sid) as $interview) {
                $panel = (string) $interview['panel'];
                $map[basename($interview['file'])] = $panel;
                if ((int) $interview['status_code'] === self::STATUS_COMPLETE) {
                    $completePanels[$panel] = true;
                }
            }
            return ['map' => $map, 'complete_panels' => array_keys($completePanels)];
        });
    }

    /**
     * Costruisce la definizione di incrocio a partire dal valore della select
     * ("panel", "var:leg", "q:30"). Restituisce null se non valido.
     */
    public function resolveCross(string $prj, string $sid, string $crossKey, array $catalog, array $question): ?array
    {
        if ($crossKey === 'panel') {
            $panels = $this->getPanelMap($prj, $sid);
            if (count($panels['complete_panels']) < 2) {
                return null;
            }
            return ['type' => 'panel', 'label' => 'Panel', 'map' => $panels['map']];
        }

        if (strpos($crossKey, 'var:') === 0) {
            $key = substr($crossKey, 4);
            $summary = $this->getSummary($prj, $sid);
            $variables = $summary['variables'] ?? [];
            if (!isset($variables[$key])) {
                return null;
            }
            $known = $this->getVariableLabels($prj, $sid, $summary, $catalog)[$key] ?? null;
            $labels = [];
            foreach ($variables[$key] as $value) {
                $labels[$value] = $known['labels'][$value] ?? $value;
            }
            return [
                'type'   => 'var',
                'key'    => $key,
                'label'  => 'Variabile ' . $key . ($known ? ' (etichette da ' . $known['source'] . ')' : ''),
                'labels' => $labels,
                'raw_values' => $known !== null,
            ];
        }

        if (strpos($crossKey, 'q:') === 0) {
            $crossQuestion = $this->findQuestion($catalog, (int) substr($crossKey, 2));
            if ($crossQuestion === null || $crossQuestion['type'] !== 'choice' || $crossQuestion['id'] === $question['id']) {
                return null;
            }
            $labels = [];
            foreach ($crossQuestion['options'] as $idx => $option) {
                $labels[(string) $idx] = $option !== '' ? $option : 'Opzione ' . ($idx + 1);
            }
            return [
                'type'   => 'question',
                'id'     => $crossQuestion['id'],
                'label'  => $crossQuestion['code'] . ' - ' . $crossQuestion['text'],
                'labels' => $labels,
            ];
        }

        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | ANALISI SINGOLA DOMANDA
    |--------------------------------------------------------------------------
    */

    public function analyzeQuestion(string $prj, string $sid, array $question, ?array $cross = null): array
    {
        $files = $this->sreFiles($prj, $sid);
        $qid = $question['id'];
        $type = $question['type'];

        $complete = $this->emptyDistribution($question);
        $exits = [
            'screenout' => $this->emptyDistribution($question),
            'quotafull' => $this->emptyDistribution($question),
            'bloccate'  => $this->emptyDistribution($question),
            'sospese'   => $this->emptyDistribution($question),
        ];
        $reached = ['total' => 0, 'complete' => 0, 'screenout' => 0, 'quotafull' => 0, 'bloccate' => 0, 'sospese' => 0];
        $totals = ['complete' => 0, 'screenout' => 0, 'quotafull' => 0, 'bloccate' => 0, 'sospese' => 0];
        $exitCounts = ['screenout' => 0, 'quotafull' => 0, 'bloccate' => 0, 'sospese' => 0];
        $daily = [];
        $isMultiple = false;
        $crossDist = [];
        $crossMissing = 0;

        foreach ($files as $file) {
            $interview = $this->readInterview($file);
            if ($interview === null) {
                continue;
            }

            $statusKey = $this->statusKey($interview['status']);
            if ($statusKey !== null) {
                $totals[$statusKey]++;
            }

            $parts = $interview['rows'][$qid] ?? null;
            $exitsHere = $interview['exit_qid'] === $qid && $statusKey !== null && $statusKey !== 'complete';
            if ($parts === null && !$exitsHere) {
                continue;
            }
            $reached['total']++;
            if ($statusKey === null) {
                continue;
            }
            $reached[$statusKey]++;

            if ($type === 'choice' && $parts !== null && count($parts) >= 5) {
                $isMultiple = true;
            }

            $day = $interview['day'];
            if ($day !== null && !isset($daily[$day])) {
                $daily[$day] = [
                    'complete' => 0, 'screenout' => 0, 'quotafull' => 0, 'bloccate' => 0, 'sospese' => 0,
                    'answered' => 0, 'options' => [], 'num_sum' => 0, 'num_n' => 0,
                ];
            }

            $lang = $interview['tags']['lang'] ?? null;

            if ($statusKey === 'complete') {
                $baseBefore = $complete['base'];
                $answer = $this->accumulate($complete, $question, $parts, $lang);
                $answered = $complete['base'] > $baseBefore;

                if ($day !== null) {
                    $daily[$day]['complete']++;
                    if ($answered) {
                        $daily[$day]['answered']++;
                    }
                    if ($type === 'choice') {
                        foreach ($answer as $idx) {
                            $daily[$day]['options'][$idx] = ($daily[$day]['options'][$idx] ?? 0) + 1;
                        }
                    } elseif ($type === 'open' && $answered) {
                        $number = $this->toNumber($parts);
                        if ($number !== null) {
                            $daily[$day]['num_sum'] += $number;
                            $daily[$day]['num_n']++;
                        }
                    }
                }

                if ($cross !== null && $answered) {
                    $categories = $this->crossCategories($interview, $file, $cross);
                    if (empty($categories)) {
                        $crossMissing++;
                    }
                    foreach ($categories as $category) {
                        if (!isset($crossDist[$category])) {
                            $crossDist[$category] = $this->emptyDistribution($question);
                        }
                        $this->accumulate($crossDist[$category], $question, $parts, $lang);
                    }
                }
            } elseif ($exitsHere) {
                // Uscita avvenuta proprio su questa domanda; nelle bloccate manca la risposta
                $exitCounts[$statusKey]++;
                if ($parts !== null) {
                    $this->accumulate($exits[$statusKey], $question, $parts, $lang);
                }
                if ($day !== null) {
                    $daily[$day][$statusKey]++;
                }
            }
        }

        ksort($daily);

        // Residuo per status non riconosciuti (rari): non dovrebbe mai capitare
        $reached['pending'] = max(0, $reached['total'] - $reached['complete'] - $reached['screenout']
            - $reached['quotafull'] - $reached['bloccate'] - $reached['sospese']);

        return [
            'question'    => $question,
            'is_multiple' => $isMultiple,
            'totals'      => $totals,
            'reached'     => $reached,
            'exit_counts' => $exitCounts,
            'complete'    => $this->finalizeDistribution($complete, $type),
            'screenout'   => $this->finalizeDistribution($exits['screenout'], $type),
            'quotafull'   => $this->finalizeDistribution($exits['quotafull'], $type),
            'bloccate'    => $this->finalizeDistribution($exits['bloccate'], $type),
            'sospese'     => $this->finalizeDistribution($exits['sospese'], $type),
            'daily'       => $daily,
            'cross'       => $cross !== null ? $this->finalizeCross($cross, $crossDist, $crossMissing, $type) : null,
        ];
    }

    /**
     * Esporta in CSV le risposte grezze (non normalizzate) di una domanda
     * aperta, una riga per intervista che ha risposto, per la ricodifica
     * manuale fuori sistema. Stream riga per riga sullo stesso elenco file
     * usato per l'analisi, senza caricare le interviste in memoria.
     */
    public function streamOpenAnswersCsv(string $prj, string $sid, array $question): void
    {
        $qid = $question['id'];
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel apre l'UTF-8 correttamente
        fputcsv($out, ['IID', 'UID', 'Stato', 'Lingua', 'Risposta'], ';');

        $files = $this->sreFiles($prj, $sid);
        foreach ($files as $file) {
            $interview = $this->readInterview($file);
            if ($interview === null || !isset($interview['rows'][$qid])) {
                continue;
            }

            $value = $this->openValue($interview['rows'][$qid]);
            if ($value === '') {
                continue;
            }

            fputcsv($out, [
                $interview['iid'] ?? '',
                $interview['uid'] ?? '',
                $this->statusKey($interview['status']) ?? 'altro',
                $interview['tags']['lang'] ?? '',
                $value,
            ], ';');
        }

        fclose($out);
    }

    /**
     * Categorie dell'incrocio a cui appartiene l'intervista (piu' di una
     * se la domanda di incrocio e' a risposta multipla).
     */
    private function crossCategories(array $interview, string $file, array $cross): array
    {
        if ($cross['type'] === 'panel') {
            return [$cross['map'][basename($file)] ?? 'Sconosciuto'];
        }

        if ($cross['type'] === 'var') {
            return isset($interview['tags'][$cross['key']]) ? [(string) $interview['tags'][$cross['key']]] : [];
        }

        $parts = $interview['rows'][$cross['id']] ?? null;
        if ($parts === null || ($parts[0] ?? '') !== 'choice') {
            return [];
        }
        return array_map('strval', $this->parseChoice($parts));
    }

    private function finalizeCross(array $cross, array $crossDist, int $missing, string $type): array
    {
        // Ordine colonne: quello delle opzioni/valori; per il panel per numerosita'
        if ($cross['type'] === 'panel') {
            uasort($crossDist, function ($a, $b) {
                return $b['base'] - $a['base'];
            });
            $order = array_keys($crossDist);
        } else {
            $order = array_map('strval', array_keys($cross['labels']));
        }

        $columns = [];
        foreach ($order as $key) {
            $key = (string) $key;
            if (!isset($crossDist[$key]) || $crossDist[$key]['base'] === 0) {
                continue;
            }
            $columns[] = [
                'key'   => $key,
                'label' => $cross['labels'][$key] ?? $key,
                'dist'  => $this->finalizeDistribution($crossDist[$key], $type),
            ];
        }

        return [
            'type'    => $cross['type'],
            'label'   => $cross['label'],
            'columns' => $columns,
            'missing' => $missing,
            // Con etichette risolte mostriamo anche il valore grezzo (es. leg 3)
            'show_keys' => !empty($cross['raw_values']) ? ($cross['key'] ?? '') : '',
        ];
    }

    /**
     * Vista aggregata di una famiglia loop: una riga (base + distribuzione)
     * per ogni domanda del ciclo, lette in un solo passaggio sui .sre.
     * Richiede domande con lo stesso tipo (garantito dall'SDL: stesso prefisso).
     */
    public function analyzeFamily(string $prj, string $sid, array $questions): array
    {
        $files = $this->sreFiles($prj, $sid);
        $type = $questions[0]['type'];

        $dists = [];
        foreach ($questions as $q) {
            $dists[$q['id']] = $this->emptyDistribution($q);
        }

        foreach ($files as $file) {
            $interview = $this->readInterview($file);
            if ($interview === null || $interview['status'] !== self::STATUS_COMPLETE) {
                continue;
            }
            $lang = $interview['tags']['lang'] ?? null;
            foreach ($questions as $q) {
                $qid = $q['id'];
                if (isset($interview['rows'][$qid])) {
                    $this->accumulate($dists[$qid], $q, $interview['rows'][$qid], $lang);
                }
            }
        }

        $items = [];
        foreach ($questions as $q) {
            $items[] = [
                'id'      => $q['id'],
                'code'    => $q['code'],
                'context' => $q['context'],
                'dist'    => $this->finalizeDistribution($dists[$q['id']], $type),
            ];
        }

        return [
            'type'    => $type,
            'options' => $questions[0]['options'] ?? [],
            'rows'    => $questions[0]['rows'] ?? [],
            'cols'    => $questions[0]['cols'] ?? [],
            'items'   => $items,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | LETTURA .SRE
    |--------------------------------------------------------------------------
    */

    /**
     * Legge un .sre e restituisce solo cio' che serve: stato, giorno,
     * righe risposta indicizzate per question id, domanda di uscita.
     */
    private function readInterview(string $file): ?array
    {
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines) || empty($lines)) {
            return null;
        }

        $header = explode(';', trim((string) $lines[0]));
        $columns = $this->sre->getSreColumnMap($header);

        $rows = [];
        $count = count($lines);
        for ($i = 1; $i < $count; $i++) {
            $parts = explode(';', trim((string) $lines[$i]));
            if (!isset($parts[1]) || !is_numeric($parts[1])) {
                continue;
            }
            $qid = (int) $parts[1];
            $rows[$qid] = $parts;
        }

        $status = (int) ($header[$columns['status']] ?? -1);
        $systemQid = (int) ($header[$columns['last_question_code']] ?? 0);
        $exitQid = $this->exitQuestion->resolve($status, $systemQid, array_keys($rows), $this->order);

        $rawDate = $header[$columns['end_date']] ?? '';
        if ($rawDate === '' || $rawDate === 'N/A') {
            $rawDate = $header[$columns['start_date']] ?? '';
        }
        $date = $this->sre->parseDateToCarbon($rawDate);

        // Variabili chiave=valore della prima riga (dopo i campi fissi)
        $tags = [];
        $headerCount = count($header);
        for ($i = $columns['last_question_code'] + 1; $i < $headerCount; $i++) {
            $eq = strpos($header[$i], '=');
            if ($eq > 0) {
                $tags[substr($header[$i], 0, $eq)] = substr($header[$i], $eq + 1);
            }
        }

        return [
            'status'   => $status,
            'day'      => $date ? $date->format('Y-m-d') : null,
            'rows'     => $rows,
            'exit_qid' => $exitQid,
            'tags'     => $tags,
            'iid'      => $header[$columns['iid']] ?? null,
            'uid'      => $header[$columns['uid']] ?? null,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | DISTRIBUZIONI
    |--------------------------------------------------------------------------
    */

    private function emptyDistribution(array $question): array
    {
        if ($question['type'] === 'choice') {
            return ['base' => 0, 'counts' => array_fill(0, count($question['options']), 0)];
        }

        if ($question['type'] === 'scale') {
            $rowCount = max(1, count($question['rows']));
            return [
                'base'      => 0,
                'row_bases' => array_fill(0, $rowCount, 0),
                'counts'    => array_fill(0, $rowCount, array_fill(0, count($question['cols']), 0)),
            ];
        }

        return ['base' => 0, 'values' => [], 'non_numeric' => 0, 'noise' => 0, 'texts' => [], 'words' => []];
    }

    /**
     * Aggiunge una riga risposta alla distribuzione. Per le choice restituisce
     * gli indici selezionati (riusati per la serie giornaliera).
     */
    private function accumulate(array &$dist, array $question, array $parts, ?string $lang = null): array
    {
        $type = $question['type'];

        if ($type === 'choice') {
            $selected = $this->parseChoice($parts);
            if (empty($selected)) {
                return [];
            }
            $dist['base']++;
            foreach ($selected as $idx) {
                if (isset($dist['counts'][$idx])) {
                    $dist['counts'][$idx]++;
                }
            }
            return $selected;
        }

        if ($type === 'scale') {
            // scale;id;nRows;nCols;colRow0;colRow1;... (-1 = riga non mostrata)
            $nRows = (int) ($parts[2] ?? 0);
            $answered = false;
            for ($r = 0; $r < $nRows; $r++) {
                $col = isset($parts[4 + $r]) ? (int) $parts[4 + $r] : -1;
                if ($col < 0 || !isset($dist['counts'][$r][$col])) {
                    continue;
                }
                $dist['counts'][$r][$col]++;
                $dist['row_bases'][$r]++;
                $answered = true;
            }
            if ($answered) {
                $dist['base']++;
            }
            return [];
        }

        // open: open;id;valore (il valore puo' contenere ';')
        if ($this->openValue($parts) === '') {
            return [];
        }
        $dist['base']++;
        $number = $this->toNumber($parts);
        if ($number !== null) {
            $dist['values'][] = $number;
            return [];
        }

        $dist['non_numeric']++;
        $norm = $this->normalizeOpenText($this->openValue($parts));
        if ($norm === '') {
            return [];
        }

        if ($this->isNoiseAnswer($norm, $lang)) {
            $dist['noise']++;
            return [];
        }

        $dist['texts'][$norm] = ($dist['texts'][$norm] ?? 0) + 1;
        foreach ($this->tokenizeWords($norm, $lang) as $word) {
            $dist['words'][$word] = ($dist['words'][$word] ?? 0) + 1;
        }

        return [];
    }

    /**
     * Normalizza una risposta aperta testuale per raggruppare le risposte
     * identiche a meno di maiuscole/spazi/punteggiatura finale (es. "Si",
     * "si ", "SI." finiscono tutte nello stesso bucket "si").
     */
    private function normalizeOpenText(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = trim($text, " \t\n\r\0\x0B.,;:!?");

        return $text;
    }

    // Risposte "senza contenuto" valide in qualsiasi lingua (sigle, segnaposto)
    private const NOISE_UNIVERSAL = ['-', '--', '.', '...', 'x', 'xx', '0', '/', 'na', 'n/a', '?', 'nd', 'n.d.'];

    // Equivalenti di "non so / nessuno / niente" nelle lingue principali del panel
    // (vedi mapping paesi in fieldControl.blade.php). Se la lingua dell'intervista
    // non e' in lista, controlliamo comunque su tutte per non perdere il rumore.
    private const NOISE_ANSWERS = [
        'it' => ['non so', 'nessuno', 'nessuna', 'niente', 'boh', 'nulla', 'non saprei', 'non ricordo', 'ns', 'n.s.'],
        'en' => ['dont know', "don't know", 'i dont know', "i don't know", 'none', 'nothing', 'no idea', 'not sure', 'dk'],
        'fr' => ['je ne sais pas', 'aucun', 'aucune', 'rien', 'ne sais pas', 'nsp'],
        'de' => ['weiss nicht', 'weiß nicht', 'keine', 'keiner', 'nichts', 'keine ahnung', 'kein'],
        'es' => ['no se', 'no sé', 'ninguno', 'ninguna', 'nada', 'no lo se', 'no lo sé'],
        'pt' => ['nao sei', 'não sei', 'nenhum', 'nenhuma', 'nada'],
        'nl' => ['weet niet', 'geen', 'niets'],
    ];

    private function isNoiseAnswer(string $norm, ?string $lang): bool
    {
        if (in_array($norm, self::NOISE_UNIVERSAL, true)) {
            return true;
        }

        $langKey = $lang ? strtolower(substr($lang, 0, 2)) : null;
        if ($langKey !== null && isset(self::NOISE_ANSWERS[$langKey])) {
            return in_array($norm, self::NOISE_ANSWERS[$langKey], true);
        }

        // Lingua non mappata: controlliamo su tutte le liste, meglio un falso
        // positivo occasionale che lasciare "non so" tradotto tra le risposte di contenuto
        foreach (self::NOISE_ANSWERS as $list) {
            if (in_array($norm, $list, true)) {
                return true;
            }
        }

        return false;
    }

    // Parole-vuote principali per il conteggio di frequenza delle singole parole
    private const STOPWORDS = [
        'it' => ['il', 'lo', 'la', 'le', 'gli', 'di', 'da', 'del', 'della', 'dei', 'delle', 'un', 'una', 'uno', 'e', 'ed', 'o', 'che', 'non', 'per', 'con', 'come', 'ma', 'si', 'mi', 'ti', 'ci', 'sono', 'era', 'anche', 'più', 'meno', 'molto', 'poco', 'questo', 'questa', 'quello', 'quella', 'in', 'su', 'tra', 'fra', 'ho', 'ha'],
        'en' => ['the', 'a', 'an', 'of', 'and', 'or', 'to', 'is', 'are', 'was', 'were', 'it', 'that', 'this', 'in', 'on', 'for', 'with', 'as', 'not', 'but', 'be', 'very', 'so', 'too', 'you', 'we', 'they'],
        'fr' => ['le', 'la', 'les', 'un', 'une', 'de', 'des', 'et', 'ou', 'que', 'qui', 'est', 'sont', 'pas', 'ne', 'pour', 'avec', 'ce', 'cette', 'en', 'dans', 'du', 'au', 'aux'],
        'de' => ['der', 'die', 'das', 'und', 'oder', 'ist', 'sind', 'nicht', 'ein', 'eine', 'mit', 'für', 'auf', 'zu', 'von', 'im', 'den', 'dem', 'des'],
        'es' => ['el', 'la', 'los', 'las', 'un', 'una', 'de', 'y', 'o', 'que', 'es', 'son', 'no', 'para', 'con', 'en', 'del', 'al'],
    ];

    private const WORD_MIN_LENGTH = 3;

    /**
     * Tokenizza una risposta aperta in parole per il conteggio di frequenza,
     * escludendo numeri e le parole-vuote della lingua dell'intervista (se nota).
     */
    private function tokenizeWords(string $norm, ?string $lang): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $norm, -1, PREG_SPLIT_NO_EMPTY);
        if (empty($words)) {
            return [];
        }

        $langKey = $lang ? strtolower(substr($lang, 0, 2)) : null;
        $stop = ($langKey !== null && isset(self::STOPWORDS[$langKey])) ? self::STOPWORDS[$langKey] : [];

        $out = [];
        foreach ($words as $word) {
            if (mb_strlen($word, 'UTF-8') < self::WORD_MIN_LENGTH || is_numeric($word) || in_array($word, $stop, true)) {
                continue;
            }
            $out[] = $word;
        }

        return $out;
    }

    /**
     * Toglie gli accenti latini piu' comuni, solo per il confronto di
     * similarita' tra risposte (non per la visualizzazione).
     */
    private function foldAccents(string $text): string
    {
        static $map = [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
            'ý' => 'y', 'ÿ' => 'y', 'ñ' => 'n', 'ç' => 'c', 'ß' => 'ss',
        ];

        return strtr($text, $map);
    }

    /**
     * Confronta due risposte (gia' senza accenti) e dice se sono abbastanza
     * simili da essere la stessa risposta scritta in modo leggermente diverso
     * (es. "costoso" / "troppo costoso"). Soglia 82%, stessa usata altrove nel
     * progetto per il similarity check tra risposte (vedi FieldQuality).
     */
    private function textsAreSimilar(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if (mb_strlen($a, 'UTF-8') < 4 || mb_strlen($b, 'UTF-8') < 4) {
            return false;
        }

        similar_text($a, $b, $percent);

        return $percent >= 82.0;
    }

    // Oltre questo numero di testi distinti non proviamo piu' ad accorpare per
    // similarita': il confronto a coppie diventerebbe troppo costoso e le
    // risposte piu' rare in coda non cambierebbero comunque la Top 10
    const OPEN_CLUSTER_POOL = 50;

    /**
     * Accorpa risposte testuali molto simili tra loro (refuso, variante con
     * parola in piu', maiuscole diverse non gia' normalizzate) sotto l'etichetta
     * piu' frequente delle due, per non spezzettare il conteggio.
     */
    private function clusterSimilarTexts(array $texts): array
    {
        arsort($texts);
        $keys = array_keys($texts);
        $pool = array_slice($keys, 0, self::OPEN_CLUSTER_POOL);
        $rest = array_slice($keys, self::OPEN_CLUSTER_POOL);

        $clusters = [];
        $folded = [];

        foreach ($pool as $text) {
            $textFolded = $this->foldAccents($text);
            $matched = null;

            foreach ($folded as $rep => $repFolded) {
                if ($this->textsAreSimilar($textFolded, $repFolded)) {
                    $matched = $rep;
                    break;
                }
            }

            if ($matched !== null) {
                $clusters[$matched] += $texts[$text];
            } else {
                $clusters[$text] = $texts[$text];
                $folded[$text] = $textFolded;
            }
        }

        foreach ($rest as $text) {
            $clusters[$text] = $texts[$text];
        }

        return $clusters;
    }

    // Percentuali del Top risposte/parole calcolate sulla base delle sole
    // risposte di contenuto (testuali - rumore), non sul totale generico
    const OPEN_TOP_MIN_SAMPLE = 10;
    const OPEN_TOP_LIMIT = 10;
    const OPEN_TOP_MIN_COUNT = 2;

    /**
     * Prende i conteggi grezzi (testo/parola => n) e restituisce la Top N con
     * percentuale sulla base data; sotto la soglia minima di occorrenze (o oltre
     * il limite) i conteggi finiscono tutti in un'unica voce "Altro".
     */
    private function buildTopBuckets(array $counts, int $base): array
    {
        arsort($counts);

        $top = [];
        $otherCount = 0;
        foreach ($counts as $label => $count) {
            if (count($top) < self::OPEN_TOP_LIMIT && $count >= self::OPEN_TOP_MIN_COUNT) {
                $top[$label] = $count;
            } else {
                $otherCount += $count;
            }
        }

        $out = [];
        foreach ($top as $label => $count) {
            $out[] = ['label' => $label, 'count' => $count, 'pct' => $base > 0 ? round($count / $base * 100, 1) : 0];
        }
        if ($otherCount > 0) {
            $out[] = ['label' => 'Altro', 'count' => $otherCount, 'pct' => $base > 0 ? round($otherCount / $base * 100, 1) : 0];
        }

        return $out;
    }

    private function openValue(array $parts): string
    {
        return trim(implode(';', array_slice($parts, 2)));
    }

    private function toNumber(array $parts): ?float
    {
        $value = str_replace(',', '.', $this->openValue($parts));
        return ($value !== '' && is_numeric($value)) ? (float) $value : null;
    }

    /**
     * Esclude variabili tecniche: sys*, pan (gestito come "Panel"), lang,
     * randomizzazioni tipo r12 / Svar3.
     */
    /** Numero intero di una risposta aperta breve, come l'eta'; null per tutto il resto (telefoni e CAP compresi) */
    private function wholeNumber(array $parts): ?int
    {
        if (($parts[0] ?? '') !== 'open') {
            return null;
        }
        $value = trim($this->openValue($parts));

        return preg_match('/^\d{1,4}$/', $value) ? (int) $value : null;
    }

    private function isCrossableVariable(string $key): bool
    {
        if ($key === '' || $key === 'pan' || $key === 'lang' || stripos($key, 'sys') === 0) {
            return false;
        }
        return !preg_match('/^(r|Svar)\d+$/', $key);
    }

    /**
     * choice;id;nOpt;indice          -> singola
     * choice;id;nOpt;stringa01;extra -> multipla
     */
    private function parseChoice(array $parts): array
    {
        $nOpt = (int) ($parts[2] ?? 0);
        $field = isset($parts[3]) ? trim($parts[3]) : '';
        if ($field === '') {
            return [];
        }

        if (count($parts) >= 5 && strlen($field) === $nOpt && preg_match('/^[01]+$/', $field)) {
            $selected = [];
            for ($i = 0; $i < $nOpt; $i++) {
                if ($field[$i] === '1') {
                    $selected[] = $i;
                }
            }
            return $selected;
        }

        $idx = (int) $field;
        return $idx >= 0 ? [$idx] : [];
    }

    /**
     * Fasce per il grafico dei numeri (al massimo 12, a passi tondi). I pochi valori estremi finiscono
     * nella prima o nell'ultima fascia, che resta aperta: from o to a null.
     */
    public static function numberBins(array $sorted): array
    {
        $last = count($sorted) - 1;
        if ($last < 1) {
            return [];
        }
        $low = (int) floor($sorted[(int) floor($last * .01)]);
        $high = (int) floor($sorted[(int) ceil($last * .99)]);

        $step = 1;
        for ($power = 1; intdiv($high, $step) - intdiv($low, $step) >= 12; $power *= 10) {
            foreach ([1, 2, 5] as $factor) {
                $step = $factor * $power;
                if (intdiv($high, $step) - intdiv($low, $step) < 12) {
                    break;
                }
            }
        }

        $first = (int) floor($low / $step);
        $size = (int) floor($high / $step) - $first + 1;
        $counts = array_fill(0, $size, 0);
        foreach ($sorted as $value) {
            $counts[max(0, min($size - 1, (int) floor($value / $step) - $first))]++;
        }

        $bins = [];
        foreach ($counts as $i => $n) {
            $from = ($first + $i) * $step;
            $bins[] = [
                'from' => $i === 0 && $sorted[0] < $from ? null : $from,
                'to'   => $i === $size - 1 && $sorted[$last] >= $from + $step ? null : $from + $step - 1,
                'n'    => $n,
            ];
        }

        return $bins;
    }

    private function finalizeDistribution(array $dist, string $type): array
    {
        if ($type !== 'open') {
            return $dist;
        }

        // Per le open numeriche restituiamo solo statistiche, non i valori grezzi
        $values = $dist['values'];
        sort($values);
        $n = count($values);
        $stats = null;
        if ($n > 0) {
            $mid = intdiv($n, 2);
            $stats = [
                'count'  => $n,
                'min'    => $values[0],
                'max'    => $values[$n - 1],
                'mean'   => round(array_sum($values) / $n, 1),
                'median' => $n % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2,
                'bins'   => self::numberBins($values),
            ];
        }

        // Percentuali calcolate sulle sole risposte "di contenuto" (testuali
        // meno il rumore "non so / nessuno / ..."), altrimenti il rumore
        // diluirebbe artificialmente le percentuali delle risposte vere.
        $contentCount = $dist['non_numeric'] - $dist['noise'];
        $sampleTooSmall = $contentCount < self::OPEN_TOP_MIN_SAMPLE;

        $topTexts = [];
        $topWords = [];
        if (!$sampleTooSmall) {
            $topTexts = $this->buildTopBuckets($this->clusterSimilarTexts($dist['texts']), $contentCount);
            $topWords = $this->buildTopBuckets($dist['words'], $contentCount);
        }

        return [
            'base'              => $dist['base'],
            'non_numeric'       => $dist['non_numeric'],
            'noise'             => $dist['noise'],
            'stats'             => $stats,
            'top_texts'         => $topTexts,
            'top_words'         => $topWords,
            'sample_too_small'  => $sampleTooSmall,
        ];
    }

    private function statusKey(int $status): ?string
    {
        if ($status === self::STATUS_COMPLETE) {
            return 'complete';
        }
        if ($status === self::STATUS_SCREENOUT) {
            return 'screenout';
        }
        if ($status === self::STATUS_QUOTAFULL) {
            return 'quotafull';
        }
        if ($status === self::STATUS_BLOCCATE) {
            return 'bloccate';
        }
        if ($status === self::STATUS_SOSPESE) {
            return 'sospese';
        }
        return null;
    }

    /**
     * Testo leggibile da HTML Primis: via blocchi <script>/<style>, tag e
     * snippet jQuery incollati nel testo (es. $(document).ready(function(){...});).
     */
    private function cleanLabel($label): string
    {
        $text = (string) $label;
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $text);
        // Spazio prima di ogni tag: evita parole incollate quando il tag viene rimosso
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $text)), ENT_QUOTES, 'UTF-8');
        $text = preg_replace('/\$\(\s*(?:document|window|this|[\'"][^\'"]*[\'"])\s*\)\s*\.[\s\S]*?\}\s*\)\s*;?/u', ' ', $text);
        $text = preg_replace('/\bfunction\s*\w*\s*\([^)]*\)\s*\{[^{}]*\}\s*;?/u', ' ', $text);
        // Chiusure di script rimaste davanti al testo: "});En su casa..."
        $text = preg_replace('/^[\s})\];]+/u', '', $text);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
