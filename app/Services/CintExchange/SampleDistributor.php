<?php

namespace App\Services\CintExchange;

/**
 * Distribuzione massiva degli iscritti tra piu' opportunita' Cint: SOLO SIMULAZIONE.
 * Nessuna scrittura, nessun campione, link o invito.
 *
 * Profili, storico inviti e fabbisogno si caricano UNA volta (SurveyMatcher::loadProfiles,
 * InviteHistoryLoader::load, InviteDemandPlanner::plan); il resto avviene in memoria.
 *
 * Algoritmo (greedy, semplice e migliorabile):
 *  1. per ogni opportunita' con fabbisogno consigliato > 0: iscritti idonei (qualificazioni, quote chiuse) e
 *     non esclusi dallo storico (InviteExclusions); "pressione" = fabbisogno / idonei;
 *  2. contesa di ogni iscritto = somma delle pressioni delle opportunita' per cui e' idoneo: chi serve ai
 *     target ristretti ha una contesa alta;
 *  3. opportunita' in ordine di ricavo residuo atteso per invito (InviteDemandPlanner::marginPerInvite),
 *     a parita' prima le piu' ristrette; gli esplorativi valgono 0 (nessun rendimento inventato) e vengono
 *     per ultimi;
 *  4. ogni opportunita' prende gli iscritti liberi meno contesi (i piu' sostituibili: i generalisti lasciano
 *     ai target ristretti chi serve loro), a parita' quelli contattati meno di recente, fino al fabbisogno e
 *     nel rispetto delle sottoquote aperte;
 *  5. una sola opportunita' per iscritto; chi non ha un'opportunita' adeguata resta libero.
 *
 * Sottoquote aperte: nessuna somma di quote sovrapposte. Ogni sottoquota ha un tetto proprio di inviti,
 * proporzionale alla sua disponibilita' (fabbisogno x residuo quota / residuo survey) e controllato in modo
 * indipendente; un iscritto con dato mancante per una condizione conta prudenzialmente nella quota.
 * Sottoquote con condizioni non gestite: non verificabili, nessun tetto applicato, segnalate.
 */
class SampleDistributor
{
    /** pressione (fabbisogno / idonei) oltre la quale il target e' considerato ristretto */
    const RARE_PRESSURE = 0.5;

    /** @var SurveyMatcher */
    private $matcher;
    /** @var InviteHistoryLoader */
    private $history;
    /** @var InviteDemandPlanner */
    private $planner;

    public function __construct(SurveyMatcher $matcher = null, InviteHistoryLoader $history = null, InviteDemandPlanner $planner = null)
    {
        $this->matcher = $matcher ?: new SurveyMatcher();
        $this->history = $history ?: new InviteHistoryLoader();
        $this->planner = $planner ?: new InviteDemandPlanner(null, $this->matcher);
    }

    /**
     * Simulazione completa sulle opportunita' indicate (JSON del Feed), con dati letti dal database.
     */
    public function simulate($surveys, int $now = null, int $intervalHours = null, int $maxPer24h = null, float $minMarginPer1000 = null): array
    {
        // soglia di rendimento: Configurazione (JSON delle impostazioni), altrimenti config/.env
        $minMarginPer1000 = $minMarginPer1000 ?? (new IncentiveSettings())->minMarginPer1000();
        $started = microtime(true);
        $now = $now ?? time();
        $byId = [];
        foreach ($surveys as $data) {
            if (is_array($data) && isset($data['survey_id'])) {
                $byId[(int) $data['survey_id']] = $data;
            }
        }
        $plan = $this->planner->plan($byId, $now);
        $groups = [];
        foreach ($plan['surveys'] as $row) {
            if ($row['recommended'] > 0) {
                $groups[$row['survey_id']] = (array) ($byId[$row['survey_id']]['survey_group_ids'] ?? []);
            }
        }
        $exclusions = $this->history->load($groups, $intervalHours ?? SurveyMatcher::defaultIntervalHours(), $maxPer24h ?? SurveyMatcher::defaultMaxInvites24h(), $now);
        // i profili grezzi passano solo a distribute(), che li libera dopo averne ricavato i valori
        $out = $this->distribute($byId, $plan['surveys'], $this->matcher->profileCursor(), $exclusions, $minMarginPer1000);
        $out['history_available'] = $exclusions->historyAvailable() && $plan['history_available'];
        // opportunita' senza fabbisogno secondo il planner, con i motivi (consultabili; nessun iscritto coinvolto)
        $out['plan_excluded'] = [];
        foreach ($plan['surveys'] as $row) {
            if ($row['recommended'] <= 0 || !in_array($row['status'], [InviteDemandPlanner::PLAN, InviteDemandPlanner::EXPLORATORY], true)) {
                $out['plan_excluded'][] = [
                    'survey_id' => $row['survey_id'],
                    'status'    => $row['status'],
                    'message'   => $row['limits'] ? implode(' ', array_column($row['limits'], 'message')) : 'Fabbisogno già coperto dagli inviti recenti.',
                ];
            }
        }
        $out['params'] = $this->planner->params();
        $out['duration_ms'] = (int) round((microtime(true) - $started) * 1000);

        return $out;
    }

    /**
     * Distribuzione in memoria (nessuna query).
     *
     * @param array            $surveysById survey_id => JSON del Feed
     * @param array            $planRows    righe di InviteDemandPlanner::plan()['surveys']
     * @param iterable         $profiles    righe di SurveyMatcher::loadProfiles() o profileCursor()
     * @param float            $minMarginPer1000 ricavo residuo atteso minimo (EUR ogni 1.000 inviti) per le
     *                                           opportunita' misurate; 0 = nessuna soglia; esplorativi esenti
     */
    public function distribute(array $surveysById, array $planRows, $profiles, InviteExclusions $exclusions, float $minMarginPer1000 = 0.0): array
    {
        // 1. iscritti: valori Cint, ultimo contatto (una volta)
        // I valori Cint dipendono solo da eta', sesso e provincia: le combinazioni distinte sono poche migliaia, quindi
        // l'array dei valori e' condiviso tra iscritti uguali e l'idoneita' si calcola una volta per combinazione.
        $uids = $keys = $values = $combo = $lastContact = $lastOrNull = [];
        $blocked = [];          // indice => stato indipendente dal sondaggio (riservato, in pausa): solo riepilogo
        $reservedCount = $pausedCount = 0;
        $comboIndex = [];
        foreach ($profiles as $p) {
            $p = (array) $p;
            $v = $this->matcher->profileValues($p);
            if ($v === null) {
                continue;
            }
            $signature = implode('|', $v);
            if (!isset($comboIndex[$signature])) {
                $comboIndex[$signature] = count($comboIndex);
                $values[$comboIndex[$signature]] = $v;
            }
            $uid = (string) $p['uid'];
            $last = $exclusions->lastContact($uid, $p['last_invite'] ?? null);
            $uids[] = $uid;
            $keys[] = strtoupper($uid);
            $combo[] = $comboIndex[$signature];
            $lastOrNull[] = $last;
            $lastContact[] = (int) $last; // 0 = mai contattato: per primo a parita' di contesa
            $standing = $exclusions->standing(strtoupper($uid), $last);
            if ($standing !== null) {
                $blocked[count($uids) - 1] = true;
                $standing === InviteExclusions::RESERVED ? $reservedCount++ : $pausedCount++;
            }
        }
        $n = count($uids);
        unset($profiles, $p, $v, $comboIndex);

        // 2. opportunita' candidate e iscritti idonei
        $candidates = [];
        $skipped = [];
        $notDistributed = [];   // consultabili: opportunita' con fabbisogno ma escluse prima dell'assegnazione
        foreach ($planRows as $row) {
            $id = $row['survey_id'];
            if ($row['recommended'] <= 0 || !in_array($row['status'], [InviteDemandPlanner::PLAN, InviteDemandPlanner::EXPLORATORY], true) || !isset($surveysById[$id])) {
                $skipped[$row['status']] = ($skipped[$row['status']] ?? 0) + 1;
                continue;
            }
            $data = $surveysById[$id];
            $analysis = $this->matcher->analyze($data);
            // vincoli non verificabili (es. sottoquote rilevanti con condizioni non gestite): mai considerati soddisfatti
            if (!$analysis['sampleable']) {
                $skipped['not_sampleable'] = ($skipped['not_sampleable'] ?? 0) + 1;
                $notDistributed[] = ['survey_id' => $id, 'reason' => 'not_sampleable', 'message' => implode(' ', $analysis['blockers']), 'recommended' => $row['recommended']];
                continue;
            }
            // soglia economica sulle sole opportunita' misurate: gli esplorativi non hanno un rendimento affidabile
            $value = $this->planner->marginPerInvite($row);
            if ($row['status'] === InviteDemandPlanner::PLAN && $minMarginPer1000 > 0 && $value * 1000 < $minMarginPer1000) {
                $skipped['below_min_margin'] = ($skipped['below_min_margin'] ?? 0) + 1;
                $notDistributed[] = ['survey_id' => $id, 'reason' => 'below_min_margin', 'recommended' => $row['recommended'],
                    'value_per_1000' => round($value * 1000, 2),
                    'message' => 'Ricavo residuo atteso ' . number_format($value * 1000, 2, ',', '.') . ' € ogni 1.000 inviti, sotto la soglia di ' . number_format($minMarginPer1000, 2, ',', '.') . ' €.'];
                continue;
            }
            $compiled = $this->matcher->compile($analysis);
            $prepared = $exclusions->forSurvey($id, (array) ($data['survey_group_ids'] ?? []));
            $eligible = [];
            $excludedHistory = 0;
            $memo = []; // combinazione => idonea (qualificazioni e quote chiuse)
            for ($i = 0; $i < $n; $i++) {
                $c = $combo[$i];
                if (!isset($memo[$c])) {
                    $memo[$c] = SurveyMatcher::qualifiesCompiled($compiled, $values[$c]);
                }
                if (!$memo[$c]) {
                    continue;
                }
                if ($exclusions->reasonFor($keys[$i], $lastOrNull[$i], $prepared) !== null) {
                    $excludedHistory++;
                    continue;
                }
                $eligible[] = $i;
            }
            $quotas = [];
            foreach ($this->matcher->openQuotas($data) as $q) {
                $remaining = max(1, (int) $row['remaining']);
                $quotas[] = ['compiled' => $this->matcher->compileConditions($q['conditions'])] + $q + [
                    'cap'  => $q['supported'] ? (int) ceil($row['recommended'] * min($q['remaining'], $remaining) / $remaining) : null,
                    'used' => 0,
                ];
            }
            $candidates[$id] = [
                'row'              => $row,
                'value'            => $value,
                // indici degli idonei come interi a 32 bit in una stringa: 4 byte per iscritto invece di ~32
                'eligible'         => $eligible ? pack('V*', ...$eligible) : '',
                'eligible_count'   => count($eligible),
                'excluded_history' => $excludedHistory,
                'pressure'         => $row['recommended'] / max(1, count($eligible)),
                'quotas'           => $quotas,
            ];
        }

        unset($keys, $lastOrNull, $memo, $eligible); // servono solo per gli idonei

        // 3. contesa degli iscritti e ordine globale: meno contesi, poi contattati meno di recente
        $contention = $n ? array_fill(0, $n, 0.0) : [];
        $alternatives = $n ? array_fill(0, $n, 0) : [];
        foreach ($candidates as $c) {
            foreach (self::indexes($c['eligible']) as $i) {
                $contention[$i] += $c['pressure'];
                $alternatives[$i]++;
            }
        }
        $rank = [];
        if ($n) {
            // ordinamento sul posto: contesa e ultimo contatto non servono piu' dopo
            $order = range(0, $n - 1);
            array_multisort($contention, SORT_ASC, SORT_NUMERIC, $lastContact, SORT_ASC, SORT_NUMERIC, $order);
            $rank = array_fill(0, $n, 0);
            foreach ($order as $position => $i) {
                $rank[$i] = $position;
            }
        }
        unset($contention, $lastContact, $order);

        // 4. opportunita' per ricavo residuo atteso per invito, poi le piu' ristrette
        uksort($candidates, function ($a, $b) use ($candidates) {
            $ca = $candidates[$a];
            $cb = $candidates[$b];
            if ($ca['value'] != $cb['value']) {
                return $cb['value'] <=> $ca['value'];
            }
            if ($ca['pressure'] != $cb['pressure']) {
                return $cb['pressure'] <=> $ca['pressure'];
            }

            return $a <=> $b;
        });

        // 5. assegnazione
        $assignedTo = [];
        $rows = [];
        foreach ($candidates as $id => $c) {
            $list = self::indexes($c['eligible']);
            if ($list) {
                $sortKeys = [];
                foreach ($list as $i) {
                    $sortKeys[] = $rank[$i];
                }
                array_multisort($sortKeys, SORT_ASC, SORT_NUMERIC, $list);
            }
            $want = $c['row']['recommended'];

            // realizzabile da sola (sottoquote e sovrapposizioni comprese, senza competizione): stesso criterio di accettazione
            $alone = $this->fill($list, $want, $c['quotas'], $values, $combo, []);
            // assegnazione effettiva, con gli iscritti gia' presi dalle opportunita' precedenti
            $real = $this->fill($list, $want, $c['quotas'], $values, $combo, $assignedTo);
            foreach ($real['accepted'] as $i) {
                $assignedTo[$i] = $id;
            }
            $assigned = count($real['accepted']);
            // iscritti scartati per sottoquote piene (contati solo se il fabbisogno non e' stato raggiunto)
            $blockedByQuota = $assigned < $want ? count($list) - $assigned - $real['taken'] : 0;

            $rows[] = $this->surveyResult($c, $assigned, $real['taken'], $blockedByQuota, $real['unknown'], $real['quotas'], count($alone['accepted']));
        }

        // 6. riepilogo
        $assignments = [];
        foreach ($assignedTo as $i => $sid) {
            $assignments[$uids[$i]] = $sid;
        }
        $withOpportunity = $noOpportunity = 0;
        foreach ($alternatives as $i => $a) {
            if ($a > 0) {
                $withOpportunity++;
            } elseif (!isset($blocked[$i])) {
                $noOpportunity++;
            }
        }

        return [
            'users'       => [
                // base = reserved + assigned + free; free comprende paused e no_opportunity, che non sono invitabili
                'base'             => $n,
                'reserved'         => $reservedCount,
                'with_opportunity' => $withOpportunity,
                'assigned'         => count($assignedTo),
                'free'             => $n - $reservedCount - count($assignedTo),
                'paused'           => $pausedCount,
                'no_opportunity'   => $noOpportunity,
            ],
            'surveys'     => $rows,
            'skipped'     => $skipped,
            'not_distributed' => $notDistributed,
            'min_margin_per_1000' => $minMarginPer1000,
            'totals'      => $this->totals($rows),
            'assignments' => $assignments,
            'duplicates'  => count($assignments) - count(array_unique(array_map('strtoupper', array_keys($assignments)))),
            'critical'    => $this->critical($rows),
        ];
    }

    /**
     * Accetta gli iscritti della lista (gia' ordinata) fino a $want, nel rispetto dei tetti delle sottoquote
     * verificabili; salta chi e' gia' in $taken (indice => survey). Nessun effetto collaterale.
     *
     * @return array accepted (indici), taken (saltati perche' gia' assegnati), unknown (contati in quota per
     *               dato mancante), quotas (con 'used' aggiornato)
     */
    private function fill(array $list, int $want, array $quotas, array $values, array $combo, array $taken): array
    {
        $accepted = [];
        $skippedTaken = $unknownQuota = 0;
        foreach ($list as $i) {
            if (count($accepted) >= $want) {
                break;
            }
            if (isset($taken[$i])) {
                $skippedTaken++;
                continue;
            }
            $touched = [];
            $unknown = false;
            foreach ($quotas as $k => $q) {
                if (!$q['supported']) {
                    continue; // non verificabile e non rilevante (le rilevanti escludono l'opportunita')
                }
                $m = SurveyMatcher::membershipCompiled($q['compiled'], $values[$combo[$i]]);
                if ($m === false) {
                    continue;
                }
                if ($q['used'] >= $q['cap']) {
                    continue 2; // sottoquota piena: l'iscritto non serve a questa opportunita'
                }
                $touched[] = $k;
                $unknown = $unknown || $m === null;
            }
            foreach ($touched as $k) {
                $quotas[$k]['used']++;
            }
            if ($unknown) {
                $unknownQuota++;
            }
            $accepted[] = $i;
        }

        return ['accepted' => $accepted, 'taken' => $skippedTaken, 'unknown' => $unknownQuota, 'quotas' => $quotas];
    }

    /** Indici degli idonei (array) da una stringa pack('V*'). */
    private static function indexes(string $packed): array
    {
        return $packed === '' ? [] : array_values(unpack('V*', $packed));
    }

    private function surveyResult(array $c, int $assigned, int $takenByOthers, int $blockedByQuota, int $unknownQuota, array $quotas, int $achievable): array
    {
        $row = $c['row'];
        $eligible = $c['eligible_count'];
        $want = $row['recommended'];
        $shortfall = $want - $assigned;
        // motivi dell'ammanco, anche piu' di uno: idonei insufficienti, idonei gia' assegnati altrove, sottoquote piene
        $reasons = [];
        if ($shortfall > 0) {
            if ($eligible < $want) {
                $reasons[] = 'few_eligible';
            }
            if ($takenByOthers > 0) {
                $reasons[] = 'taken_by_others';
            }
            if ($blockedByQuota > 0) {
                $reasons[] = 'quota_caps';
            }
        }

        return [
            'survey_id'        => $row['survey_id'],
            'status'           => $row['status'],
            'calc_type'        => $row['calc_type'],
            'recommended'      => $want,
            'eligible'         => $eligible,
            'excluded_history' => $c['excluded_history'],
            'assigned'         => $assigned,
            'shortfall'        => $shortfall,
            'shortfall_reasons' => $reasons,
            'blocked_by_quota' => $blockedByQuota,
            'taken_by_others'  => $takenByOthers,
            'pressure'         => round($c['pressure'], 3),
            'rare'             => $c['pressure'] >= self::RARE_PRESSURE,
            'value_per_invite' => round($c['value'], 4),
            'quotas'           => array_map(function ($q) {
                return ['id' => $q['id'], 'remaining' => $q['remaining'], 'supported' => $q['supported'], 'cap' => $q['cap'], 'used' => $q['used']];
            }, $quotas),
            'unknown_quota_members' => $unknownQuota,
            'estimate'         => $this->planner->estimateFor($row, $assigned),
            'indicative'       => $row['status'] !== InviteDemandPlanner::PLAN,
            // fabbisogno realistico: teorico -> consigliato -> limitato dal bacino -> realizzabile da sola (sottoquote) -> assegnato
            'demand'           => self::levels($row['theoretical'] ?? null, $want, $eligible, $achievable, $assigned),
            'margin_levels'    => array_map(function ($n) use ($c) { return round($c['value'] * (int) $n, 2); }, array_intersect_key(self::levels(null, $want, $eligible, $achievable, $assigned), array_flip(['recommended', 'limited_by_pool', 'achievable', 'assigned']))),
        ];
    }

    private static function levels($theoretical, int $recommended, int $compatible, int $achievable, int $assigned): array
    {
        return [
            'theoretical'     => $theoretical,
            'recommended'     => $recommended,
            'compatible'      => $compatible,
            'limited_by_pool' => min($recommended, $compatible),
            'achievable'      => $achievable,
            'assigned'        => $assigned,
        ];
    }

    private function totals(array $rows): array
    {
        $t = ['candidates' => count($rows), 'used' => 0, 'recommended' => 0, 'assigned' => 0, 'assigned_exploratory' => 0,
            'completes' => 0.0, 'revenue_eur' => 0.0, 'incentive_eur' => 0.0, 'margin_eur' => 0.0, 'exploratory_completes_indicative' => 0.0];
        foreach ($rows as $r) {
            $t['recommended'] += $r['recommended'];
            $t['assigned'] += $r['assigned'];
            $t['used'] += $r['assigned'] > 0 ? 1 : 0;
            $e = $r['estimate'];
            if ($r['indicative']) {
                $t['assigned_exploratory'] += $r['assigned'];
                $t['exploratory_completes_indicative'] += (float) $e['completes'];
                continue; // nessun rendimento inventato per gli esplorativi
            }
            $t['completes'] += (float) $e['completes'];
            $t['revenue_eur'] += (float) $e['revenue_eur'];
            $t['incentive_eur'] += (float) $e['incentive_eur'];
            $t['margin_eur'] += (float) $e['margin_eur'];
        }
        $t['margin_per_1000_invites'] = $t['assigned'] > 0 ? round($t['margin_eur'] / $t['assigned'] * 1000, 2) : null;
        $measured = $t['assigned'] - $t['assigned_exploratory'];
        $t['margin_per_1000_measured'] = $measured > 0 ? round($t['margin_eur'] / $measured * 1000, 2) : null;
        // livelli del fabbisogno (solo fabbisogni misurati): inviti e ricavo residuo atteso
        $t['levels'] = [];
        foreach ($rows as $r) {
            if ($r['indicative']) {
                continue;
            }
            foreach ($r['margin_levels'] as $level => $margin) {
                $t['levels'][$level]['invites'] = ($t['levels'][$level]['invites'] ?? 0) + $r['demand'][$level];
                $t['levels'][$level]['margin_eur'] = round(($t['levels'][$level]['margin_eur'] ?? 0) + $margin, 2);
            }
        }
        foreach (['completes', 'revenue_eur', 'incentive_eur', 'margin_eur', 'exploratory_completes_indicative'] as $k) {
            $t[$k] = round($t[$k], 2);
        }

        return $t;
    }

    private function critical(array $rows): array
    {
        $out = ['rare_short' => [], 'unverifiable_quotas' => [], 'quota_capped' => [], 'unknown_quota_members' => 0];
        foreach ($rows as $r) {
            if ($r['rare'] && $r['shortfall'] > 0) {
                $out['rare_short'][] = ['survey_id' => $r['survey_id'], 'recommended' => $r['recommended'], 'eligible' => $r['eligible'], 'assigned' => $r['assigned'], 'reasons' => $r['shortfall_reasons']];
            }
            foreach ($r['quotas'] as $q) {
                if (!$q['supported']) {
                    $out['unverifiable_quotas'][] = ['survey_id' => $r['survey_id'], 'quota_id' => $q['id']];
                } elseif ($q['used'] >= $q['cap'] && $r['shortfall'] > 0) {
                    $out['quota_capped'][] = ['survey_id' => $r['survey_id'], 'quota_id' => $q['id'], 'cap' => $q['cap']];
                }
            }
            $out['unknown_quota_members'] += $r['unknown_quota_members'];
        }

        return $out;
    }
}
