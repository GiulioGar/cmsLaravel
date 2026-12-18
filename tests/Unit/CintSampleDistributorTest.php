<?php

namespace Tests\Unit;

use App\Services\CintExchange\IncentiveCalculator;
use App\Services\CintExchange\InviteDemandPlanner;
use App\Services\CintExchange\InviteExclusions;
use App\Services\CintExchange\SampleDistributor;
use App\Services\CintExchange\SurveyMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Distribuzione massiva simulata, in memoria (nessun database): priorita' economica, target ristretti,
 * sottoquote sovrapposte, esclusioni, fabbisogno e unicita' delle assegnazioni.
 */
class CintSampleDistributorTest extends TestCase
{
    const NOW = 1797000000;

    private function distributor(): SampleDistributor
    {
        $matcher = new SurveyMatcher();
        $incentives = new IncentiveCalculator(['percent' => '25', 'bytes_per_euro' => 1000, 'rounding_step' => 10, 'min_bytes' => 100, 'max_bytes' => 1000, 'eur_rates' => []]);
        $planner = new InviteDemandPlanner(['click_rate' => 0.1, 'prescreener_pass_rate' => 1.0], $matcher, $incentives);

        return new SampleDistributor($matcher, null, $planner);
    }

    /** JSON minimo campionabile; $quals = qualificazioni, $quotas = sottoquote aperte aggiuntive */
    private function survey(int $id, array $quals = [], array $quotas = [], int $remaining = 100): array
    {
        return [
            'survey_id' => $id, 'is_live' => true, 'total_remaining' => $remaining, 'survey_quota_calc_type' => 'completes',
            'survey_qualifications' => $quals,
            'survey_quotas' => array_merge([['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => $remaining, 'questions' => null]], $quotas),
        ];
    }

    /** riga del planner: valore per invito = 0,1 x conversione x (rpi - costo) */
    private function row(int $id, int $recommended, float $conversion = 0.5, float $rpi = 2.0, string $status = InviteDemandPlanner::PLAN, int $remaining = 100): array
    {
        return ['survey_id' => $id, 'status' => $status, 'calc_type' => 'completes', 'recommended' => $recommended, 'remaining' => $remaining,
            'conversion' => $conversion, 'rpi_eur' => $rpi, 'cost_eur' => 0.2];
    }

    private function user(string $uid, int $gender = 1, int $age = 30, $province = 53, $lastInvite = null): array
    {
        return ['uid' => $uid, 'gender' => $gender, 'age' => $age, 'province_id' => $province, 'last_invite' => $lastInvite];
    }

    private function q(int $question, array $precodes): array
    {
        return ['question_id' => $question, 'logical_operator' => 'OR', 'precodes' => array_map('strval', $precodes)];
    }

    private function none(): InviteExclusions
    {
        return InviteExclusions::none(0, 2, self::NOW);
    }

    private function simulateRun(array $surveys, array $rows, array $users, InviteExclusions $ex = null): array
    {
        $byId = [];
        foreach ($surveys as $s) {
            $byId[$s['survey_id']] = $s;
        }

        return $this->distributor()->distribute($byId, $rows, $users, $ex ?: $this->none());
    }

    private function bySurvey(array $out): array
    {
        $groups = [];
        foreach ($out['assignments'] as $uid => $sid) {
            $groups[$sid][] = $uid;
        }
        foreach ($groups as &$list) {
            sort($list);
        }

        return $groups;
    }

    public function test_priorita_economica_e_fabbisogno_massimo()
    {
        $users = [$this->user('U1'), $this->user('U2'), $this->user('U3'), $this->user('U4')];
        $out = $this->simulateRun([$this->survey(10), $this->survey(20)],
            [$this->row(20, 3, 0.1), $this->row(10, 3, 0.5)],     // 10 vale di piu' per invito
            $users);

        $r = array_column($out['surveys'], null, 'survey_id');
        $this->assertSame(10, $out['surveys'][0]['survey_id'], 'prima l\'opportunita\' con ricavo residuo per invito piu\' alto');
        $this->assertSame(3, $r[10]['assigned'], 'mai oltre il fabbisogno consigliato');
        $this->assertSame(1, $r[20]['assigned']);
        $this->assertSame(['taken_by_others'], $r[20]['shortfall_reasons']);
        $this->assertSame(0.09, $r[10]['value_per_invite']);   // 0,1 x 0,5 x (2 - 0,2)
        $this->assertSame(0, $out['duplicates']);
        $this->assertSame(4, $out['users']['assigned']);
    }

    public function test_target_ristretto_preservato_dai_generalisti()
    {
        // G generalista vale di piu' e passa per prima, ma prende gli iscritti meno contesi (uomini) e lascia le donne a R
        $users = [$this->user('D1', 2), $this->user('D2', 2), $this->user('M1', 1), $this->user('M2', 1), $this->user('M3', 1)];
        $out = $this->simulateRun(
            [$this->survey(1), $this->survey(2, [$this->q(43, [2])])],
            [$this->row(1, 2, 0.5), $this->row(2, 2, 0.2)],
            $users
        );
        $g = $this->bySurvey($out);
        $this->assertSame(['D1', 'D2'], $g[2], 'il target ristretto riceve gli iscritti che solo lui puo\' usare');
        $this->assertCount(2, $g[1]);
        $this->assertSame([], array_intersect($g[1], ['D1', 'D2']));
        $this->assertSame(1, $out['users']['free']);
        $r = array_column($out['surveys'], null, 'survey_id');
        $this->assertTrue($r[2]['rare']);
    }

    public function test_a_parita_prima_i_contattati_meno_di_recente()
    {
        $at = function ($h) { return gmdate('Y-m-d H:i:s', self::NOW - $h * 3600); };
        $users = [$this->user('RECENTE', 1, 30, 53, $at(5)), $this->user('MAI'), $this->user('VECCHIO', 1, 30, 53, $at(500)), $this->user('MEDIO', 1, 30, 53, $at(50))];
        $out = $this->simulateRun([$this->survey(1)], [$this->row(1, 2)], $users);
        $this->assertSame(['MAI', 'VECCHIO'], $this->bySurvey($out)[1]);
    }

    public function test_esclusioni_dello_storico_rispettate()
    {
        $ex = new InviteExclusions(
            ['LIMITE' => self::NOW - 20 * 3600, 'RECENTE' => self::NOW - 3600],
            ['LIMITE' => 2],
            ['RISERVATO' => true],
            [1 => ['STESSA' => true], 9 => ['GRUPPO' => true]],
            [9 => [77]],
            4, 2, self::NOW
        );
        $users = [$this->user('RISERVATO'), $this->user('STESSA'), $this->user('GRUPPO'), $this->user('LIMITE'), $this->user('RECENTE'), $this->user('LIBERO')];
        $data = $this->survey(1) + ['survey_group_ids' => [77]];
        $out = $this->simulateRun([$data], [$this->row(1, 10)], $users, $ex);

        $this->assertSame(['LIBERO'], $this->bySurvey($out)[1]);
        $r = $out['surveys'][0];
        $this->assertSame(5, $r['excluded_history']);
        $this->assertSame(1, $r['eligible']);
        $this->assertSame(['few_eligible'], $r['shortfall_reasons']);
        // riepilogo: bacino = riservati + nuove assegnazioni + non assegnati ne' riservati (in pausa o senza opportunita')
        $this->assertSame(['base' => 6, 'reserved' => 1, 'with_opportunity' => 1, 'assigned' => 1, 'free' => 4, 'paused' => 2, 'no_opportunity' => 2], $out['users']);
    }

    public function test_sottoquote_sovrapposte_non_sommate()
    {
        // Total 10, fabbisogno 10. Quota donne: residuo 2 => tetto 2. Quota eta' 25-30: residuo 5 => tetto 5.
        // Una donna di 27 anni consuma entrambe le quote: nessuna somma delle disponibilita'.
        $quotas = [
            ['survey_quota_id' => 2, 'survey_quota_type' => 'Client', 'number_of_respondents' => 2, 'questions' => [$this->q(43, [2])]],
            ['survey_quota_id' => 3, 'survey_quota_type' => 'Client', 'number_of_respondents' => 5, 'questions' => [$this->q(42, range(25, 30))]],
        ];
        $users = [];
        for ($i = 1; $i <= 6; $i++) {
            $users[] = $this->user('D' . $i, 2, 27);
            $users[] = $this->user('M' . $i, 1, 27);
        }
        $users[] = $this->user('M40', 1, 40);   // fuori da entrambe le sottoquote
        $out = $this->simulateRun([$this->survey(1, [], $quotas, 10)], [$this->row(1, 10, 0.5, 2.0, InviteDemandPlanner::PLAN, 10)], $users);

        $assigned = $this->bySurvey($out)[1];
        $women = array_filter($assigned, function ($u) { return $u[0] === 'D'; });
        $this->assertCount(2, $women, 'tetto della quota donne');
        $aged = array_filter($assigned, function ($u) { return $u !== 'M40'; });
        $this->assertCount(5, $aged, 'tetto della quota 25-30, condiviso con le donne');
        $this->assertContains('M40', $assigned);
        $this->assertCount(6, $assigned);

        $r = $out['surveys'][0];
        $this->assertSame([2, 5], array_column($r['quotas'], 'cap'));
        $this->assertSame([2, 5], array_column($r['quotas'], 'used'));
        $this->assertContains('quota_caps', $r['shortfall_reasons']);
        $this->assertNotEmpty($out['critical']['quota_capped']);
    }

    public function test_sottoquote_non_verificabili_e_dati_mancanti_segnalati()
    {
        $quotas = [
            // reddito: non gestito, ma disponibilita' pari al totale => non puo' limitare (solo segnalata)
            ['survey_quota_id' => 5, 'survey_quota_type' => 'Client', 'number_of_respondents' => 10, 'questions' => [$this->q(61076, [1])]],
            ['survey_quota_id' => 6, 'survey_quota_type' => 'Client', 'number_of_respondents' => 10, 'questions' => [$this->q(12429, [9])]],  // Lombardia
        ];
        $users = [$this->user('MILANO'), $this->user('SENZAGEO', 1, 30, null), $this->user('ROMA', 1, 30, 79)];
        $out = $this->simulateRun([$this->survey(1, [], $quotas, 10)], [$this->row(1, 10, 0.5, 2.0, InviteDemandPlanner::PLAN, 10)], $users);

        $this->assertCount(3, $out['assignments'], 'quota non verificabile ma non rilevante: nessun tetto');
        $this->assertSame([['survey_id' => 1, 'quota_id' => 5]], $out['critical']['unverifiable_quotas']);
        $this->assertSame(1, $out['critical']['unknown_quota_members'], 'SENZAGEO conta prudenzialmente nella quota Lombardia');
        $r = $out['surveys'][0];
        $this->assertSame(2, $r['quotas'][1]['used']);
        $this->assertNull($r['quotas'][0]['cap']);
    }

    public function test_sottoquote_non_verificabili_rilevanti_escludono_l_opportunita()
    {
        // reddito non gestito con residuo 3 su 10: non sappiamo chi vi rientra => nessuna distribuzione automatica
        $quotas = [['survey_quota_id' => 5, 'survey_quota_type' => 'Client', 'number_of_respondents' => 3, 'questions' => [$this->q(61076, [1])]]];
        $out = $this->simulateRun([$this->survey(1, [], $quotas, 10), $this->survey(2)],
            [$this->row(1, 10, 0.5, 2.0, InviteDemandPlanner::PLAN, 10), $this->row(2, 1, 0.1)],
            [$this->user('U1'), $this->user('U2')]);

        $this->assertSame([2], array_column($out['surveys'], 'survey_id'), 'solo l\'opportunita\' verificabile');
        $this->assertSame([2], array_values(array_unique($out['assignments'])));
        $nd = $out['not_distributed'];
        $this->assertCount(1, $nd, 'resta consultabile con il motivo');
        $this->assertSame([1, 'not_sampleable'], [$nd[0]['survey_id'], $nd[0]['reason']]);
        $this->assertStringContainsString('Quota #5 aperta con condizioni non supportate (disponibilità 3 su 10)', $nd[0]['message']);
        $this->assertSame(1, $out['skipped']['not_sampleable']);
    }

    public function test_sel_esclusa_dal_campione_come_nella_simulazione()
    {
        // stesso JSON per simulazione (planner) e generazione (distributore): la survey SEL non riceve iscritti
        $sel = $this->survey(1, [], [['survey_quota_id' => 5, 'survey_quota_type' => 'Client', 'number_of_respondents' => 100,
            'questions' => [$this->q(200725, [3])]]]);
        $ok = $this->survey(2);
        $planner = new InviteDemandPlanner(['click_rate' => 0.1, 'prescreener_pass_rate' => 1.0], new SurveyMatcher(),
            new IncentiveCalculator(['percent' => '25', 'bytes_per_euro' => 1000, 'rounding_step' => 10, 'min_bytes' => 100, 'max_bytes' => 1000, 'eur_rates' => []]));
        $plan = $planner->planSurvey($sel + ['revenue_per_interview' => ['value' => '2', 'currency_code' => 'EUR'], 'conversion' => 0.5], [], self::NOW);
        $this->assertSame(InviteDemandPlanner::EXCLUDED, $plan['status']);
        $this->assertSame(0, (int) $plan['recommended']);
        $this->assertContains('not_sampleable', array_column($plan['limits'], 'code'));
        $this->assertStringContainsString('qualificazioni SEL', implode(' ', array_column($plan['limits'], 'message')));

        // anche se una riga "plan" arrivasse per la survey SEL, la generazione la scarta con lo stesso motivo
        $out = $this->simulateRun([$sel, $ok], [$this->row(1, 2), $this->row(2, 2)], [$this->user('U1'), $this->user('U2'), $this->user('U3')]);
        $this->assertSame([2], array_values(array_unique($out['assignments'])));
        $nd = $out['not_distributed'];
        $this->assertSame([1, 'not_sampleable'], [$nd[0]['survey_id'], $nd[0]['reason']]);
        $this->assertStringStartsWith('Richiede qualificazioni SEL (livello socio-economico) non supportate: QuestionID 200725', $nd[0]['message']);
    }
    public function test_soglia_minima_di_rendimento_ed_esplorativi_esenti()
    {
        // valori ogni 1.000 inviti: 10 -> 90 EUR; 20 -> 1,8 EUR (sotto 2); 30 esplorativo (0, esente)
        $byId = [10 => $this->survey(10), 20 => $this->survey(20), 30 => $this->survey(30)];
        $rows = [$this->row(10, 1, 0.5), $this->row(20, 2, 0.01), $this->row(30, 2, 0.5, 2.0, InviteDemandPlanner::EXPLORATORY)];
        $users = [$this->user('U1'), $this->user('U2'), $this->user('U3'), $this->user('U4')];

        $on = $this->distributor()->distribute($byId, $rows, $users, $this->none(), 2.0);
        $this->assertSame([10, 30], array_column($on['surveys'], 'survey_id'));
        $this->assertSame(2.0, $on['min_margin_per_1000']);
        $this->assertSame('below_min_margin', $on['not_distributed'][0]['reason']);
        $this->assertSame(1.8, $on['not_distributed'][0]['value_per_1000']);
        $this->assertStringContainsString('sotto la soglia di 2,00', $on['not_distributed'][0]['message']);
        $this->assertCount(3, $on['assignments']);
        $this->assertSame(1, $on['users']['free'], 'gli iscritti non usati restano liberi');

        // soglia 0: disattivata
        $off = $this->distributor()->distribute($byId, $rows, $users, $this->none(), 0.0);
        $this->assertSame([10, 20, 30], array_column($off['surveys'], 'survey_id'));
        $this->assertSame([], $off['not_distributed']);
        // esattamente sulla soglia: ammessa
        $edge = $this->distributor()->distribute($byId, $rows, $users, $this->none(), 1.8);
        $this->assertContains(20, array_column($edge['surveys'], 'survey_id'));
    }

    public function test_fabbisogno_realistico_su_bacino_sottoquote_e_competizione()
    {
        // A (vale di piu') vuole 4 donne, ne esistono 3. B vuole 4 di chiunque, sottoquota uomini residuo 1 su 10 => tetto 1.
        $quotas = [['survey_quota_id' => 2, 'survey_quota_type' => 'Client', 'number_of_respondents' => 1, 'questions' => [$this->q(43, [1])]]];
        $users = [$this->user('D1', 2), $this->user('D2', 2), $this->user('D3', 2), $this->user('M1'), $this->user('M2')];
        $out = $this->simulateRun(
            [$this->survey(1, [$this->q(43, [2])]), $this->survey(2, [], $quotas, 10)],
            [['theoretical' => 9] + $this->row(1, 4, 0.5), ['theoretical' => 8] + $this->row(2, 4, 0.1, 2.0, InviteDemandPlanner::PLAN, 10)],
            $users
        );
        $r = array_column($out['surveys'], null, 'survey_id');
        $this->assertSame(['theoretical' => 9, 'recommended' => 4, 'compatible' => 3, 'limited_by_pool' => 3, 'achievable' => 3, 'assigned' => 3], $r[1]['demand']);
        // B da sola: 3 donne + 1 uomo (tetto) = 4; con A che prende le donne resta 1 uomo
        $this->assertSame(['theoretical' => 8, 'recommended' => 4, 'compatible' => 5, 'limited_by_pool' => 4, 'achievable' => 4, 'assigned' => 1], $r[2]['demand']);
        // ricavo residuo atteso per livello (0,09 EUR per invito)
        $this->assertSame(['recommended' => 0.36, 'limited_by_pool' => 0.27, 'achievable' => 0.27, 'assigned' => 0.27], $r[1]['margin_levels']);
        $lv = $out['totals']['levels'];
        $this->assertSame([8, 7, 7, 4], [$lv['recommended']['invites'], $lv['limited_by_pool']['invites'], $lv['achievable']['invites'], $lv['assigned']['invites']]);
        $this->assertSame(0.29, $lv['assigned']['margin_eur']);   // 3 x 0,09 + 1 x 0,018 (arrotondato)
    }

    public function test_esplorativi_senza_rendimento_inventato_e_iscritti_senza_opportunita()
    {
        $users = [$this->user('U1'), $this->user('U2'), $this->user('U3'), $this->user('ANZIANO', 1, 70)];
        $out = $this->simulateRun(
            [$this->survey(1, [$this->q(42, range(18, 60))]), $this->survey(2, [$this->q(42, range(18, 60))])],
            [$this->row(2, 2, 0.5, 2.0, InviteDemandPlanner::EXPLORATORY), $this->row(1, 2)],
            $users
        );
        $r = array_column($out['surveys'], null, 'survey_id');
        $this->assertSame(1, $out['surveys'][0]['survey_id'], 'esplorativo per ultimo');
        $this->assertSame(0.0, $r[2]['value_per_invite']);
        $this->assertTrue($r[2]['indicative']);
        $this->assertSame([2, 1], [$r[1]['assigned'], $r[2]['assigned']]);

        $t = $out['totals'];
        $this->assertSame(1, $t['assigned_exploratory']);
        // ricavo residuo solo dai fabbisogni misurati: 2 inviti x 0,1 x 0,5 x (2 - 0,2) = 0,18
        $this->assertSame(0.18, $t['margin_eur']);
        $this->assertSame(60.0, $t['margin_per_1000_invites']);   // 0,18 / 3 inviti x 1000

        $this->assertSame(['base' => 4, 'reserved' => 0, 'with_opportunity' => 3, 'assigned' => 3, 'free' => 1, 'paused' => 0, 'no_opportunity' => 1], $out['users']);
        $this->assertArrayNotHasKey('ANZIANO', $out['assignments']);
    }

    public function test_solo_opportunita_con_fabbisogno_e_stato_valido()
    {
        $out = $this->simulateRun([$this->survey(1), $this->survey(2), $this->survey(3)], [
            $this->row(1, 0),
            ['survey_id' => 2, 'status' => InviteDemandPlanner::LOW_PRODUCTIVITY, 'recommended' => 0] + $this->row(2, 0),
            ['status' => InviteDemandPlanner::EXCLUDED] + $this->row(3, 5),
        ], [$this->user('U1')]);
        $this->assertSame([], $out['surveys']);
        $this->assertSame([], $out['assignments']);
        $this->assertSame(3, array_sum($out['skipped']));
    }

    public function test_condizioni_compilate_equivalenti_a_qualifies()
    {
        $m = new SurveyMatcher();
        $data = $this->survey(1, [$this->q(42, range(20, 45)), ['question_id' => 43, 'logical_operator' => 'AND', 'precodes' => ['2']], $this->q(12423, [3, 4])], [
            ['survey_quota_id' => 9, 'survey_quota_type' => 'Client', 'number_of_respondents' => 0, 'questions' => [$this->q(12429, [9])]], // chiusa: Lombardia
        ]);
        $analysis = $m->analyze($data);
        $this->assertTrue($analysis['sampleable']);
        $compiled = $m->compile($analysis);
        $checked = 0;
        foreach ([1, 2, 0] as $gender) {
            foreach ([17, 20, 33, 45, 46] as $age) {
                foreach ([53, 97, 79, 104, null, 20] as $province) {
                    $v = $m->profileValues(['age' => $age, 'gender' => $gender, 'province_id' => $province]);
                    if ($v === null) {
                        continue;
                    }
                    $this->assertSame($m->qualifies($analysis, $v), SurveyMatcher::qualifiesCompiled($compiled, $v), json_encode([$gender, $age, $province]));
                    $checked++;
                }
            }
        }
        $this->assertGreaterThan(50, $checked);
    }
}
