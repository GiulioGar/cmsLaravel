<?php

namespace Tests\Unit;

use App\Services\CintExchange\IncentiveCalculator;
use App\Services\CintExchange\InviteDemandPlanner;
use App\Services\CintExchange\InviteHistoryLoader;
use PHPUnit\Framework\TestCase;

/**
 * Fabbisogno di inviti: formule completes/prescreens, storico Cint, inviti precedenti, tetti e stime.
 * Nessun database (lo storico e' simulato).
 */
class CintInviteDemandPlannerTest extends TestCase
{
    const NOW = 1797000000;

    private function planner(array $override = [], InviteHistoryLoader $loader = null): InviteDemandPlanner
    {
        $incentives = new IncentiveCalculator(['percent' => '25', 'bytes_per_euro' => 1000, 'rounding_step' => 10,
            'min_bytes' => 100, 'max_bytes' => 1000, 'eur_rates' => ['USD' => '0.5']]);

        return new InviteDemandPlanner($override + [
            'click_rate' => 0.075, 'prescreener_pass_rate' => 0.80, 'first_tranche_share' => 0.5, 'next_tranche_share' => 1.0,
            'max_invites_per_survey' => 1000, 'exploratory_invites' => 50, 'tranche_interval_hours' => 4,
            'min_reliable_entrants' => 20, 'pending_window_hours' => 24,
        ], null, $incentives, $loader);
    }

    /** RPI 2 EUR => 500 Bytes (costo 0,50 EUR per complete) */
    private function survey(array $extra = []): array
    {
        return array_replace([
            'survey_id' => 100, 'is_live' => true, 'total_remaining' => 30, 'survey_quota_calc_type' => 'completes',
            'conversion' => 0.25, 'total_client_entrants' => 100, 'overall_completes' => 25,
            'revenue_per_interview' => ['value' => '2.000000000', 'currency_code' => 'EUR'],
            'survey_qualifications' => [['question_id' => 43, 'logical_operator' => 'OR', 'precodes' => ['1']]],
            'survey_quotas' => [['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 30, 'questions' => null]],
        ], $extra);
    }

    private function plan(array $data, array $stats = [], array $params = []): array
    {
        return $this->planner($params)->planSurvey($data, $stats, self::NOW);
    }

    private function codes(array $row): array
    {
        return array_column($row['limits'], 'code');
    }

    public function test_completes_con_conversione_misurata()
    {
        $r = $this->plan($this->survey());
        // 30 / (0,075 x 0,80 x 0,25) = 2.000; prima tranche 50% = 1.000
        $this->assertSame(InviteDemandPlanner::PLAN, $r['status']);
        $this->assertSame('measured', $r['history']);
        $this->assertSame(2000, $r['theoretical']);
        $this->assertTrue($r['first_tranche']);
        $this->assertSame(1000, $r['recommended']);
        $this->assertSame([], $this->codes($r));
        $this->assertSame(['invites' => 1000, 'clicks' => 75.0, 'entries' => 60.0, 'completes' => 15.0,
            'revenue_eur' => 30.0, 'incentive_eur' => 7.5, 'margin_eur' => 22.5], $r['estimate']);
    }

    public function test_prescreens_senza_conversione_nel_fabbisogno()
    {
        $r = $this->plan($this->survey(['survey_quota_calc_type' => 'prescreens']));
        // 30 ingressi / (0,075 x 0,80) = 500; prima tranche 250; complete stimate 250 x 0,06 x 0,25
        $this->assertSame(500, $r['theoretical']);
        $this->assertSame(250, $r['recommended']);
        $this->assertSame(3.8, $r['estimate']['completes']);
        $this->assertSame(15.0, $r['estimate']['entries']);
    }

    public function test_tetto_per_elaborazione_e_quantitativi_sproporzionati()
    {
        $r = $this->plan($this->survey(['total_remaining' => 100, 'conversion' => 0.01, 'survey_quotas' => [['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 100, 'questions' => null]]]));
        // 100 / 0,0006 = 166.667 => 83.334 => tetto 1.000
        $this->assertSame(166667, $r['theoretical']);
        $this->assertSame(1000, $r['recommended']);
        $this->assertContains('capped', $this->codes($r));
    }

    public function test_disponibilita_di_survey_senza_sommare_sottoquote()
    {
        $r = $this->plan($this->survey(['total_remaining' => 50, 'survey_quotas' => [
            ['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 20, 'questions' => null],
            ['survey_quota_id' => 2, 'survey_quota_type' => 'Client', 'number_of_respondents' => 40, 'questions' => []],
            ['survey_quota_id' => 3, 'survey_quota_type' => 'Client', 'number_of_respondents' => 40, 'questions' => []],
        ]]));
        $this->assertSame(20, $r['remaining'], 'minimo tra total_remaining e quota Total; sottoquote ignorate');
    }

    public function test_storico_mancante_senza_ingressi_o_non_affidabile_esplorativo()
    {
        $missing = $this->plan($this->survey(['conversion' => null]));
        $none = $this->plan($this->survey(['conversion' => 0, 'total_client_entrants' => 0, 'overall_completes' => 0]));
        $few = $this->plan($this->survey(['conversion' => 0.5, 'total_client_entrants' => 4, 'overall_completes' => 2]));
        $fewZero = $this->plan($this->survey(['conversion' => 0, 'total_client_entrants' => 10, 'overall_completes' => 0]));

        $this->assertSame(['missing', 'no_entrants', 'unreliable', 'unreliable'], [$missing['history'], $none['history'], $few['history'], $fewZero['history']]);
        foreach ([$missing, $none, $few, $fewZero] as $r) {
            $this->assertSame(InviteDemandPlanner::EXPLORATORY, $r['status']);
            $this->assertNull($r['theoretical']);
            $this->assertSame(50, $r['recommended']);
            $this->assertContains('exploratory', $this->codes($r));
        }
        $this->assertNull($missing['estimate']['completes'], 'senza conversione nessuna stima di complete');
        $this->assertSame(1.5, $few['estimate']['completes'], 'conversione non affidabile usata solo come indicazione');
        // anche i prescreen senza storico affidabile vanno in esplorazione
        $this->assertSame(InviteDemandPlanner::EXPLORATORY, $this->plan($this->survey(['survey_quota_calc_type' => 'prescreens', 'conversion' => null]))['status']);
    }

    public function test_molti_ingressi_e_nessuna_completa_scarsamente_produttiva()
    {
        foreach ([['conversion' => 0, 'total_client_entrants' => 150, 'overall_completes' => 0],
                  ['conversion' => null, 'total_client_entrants' => 40, 'overall_completes' => 0],
                  ['conversion' => 0, 'total_client_entrants' => 150, 'overall_completes' => 0, 'survey_quota_calc_type' => 'prescreens']] as $extra) {
            $r = $this->plan($this->survey($extra));
            $this->assertSame(InviteDemandPlanner::LOW_PRODUCTIVITY, $r['status'], json_encode($extra));
            $this->assertSame(0, $r['recommended']);
            $this->assertContains('low_productivity', $this->codes($r));
        }
    }

    public function test_opportunita_escluse_dai_servizi_esistenti()
    {
        $r = $this->plan($this->survey(['is_live' => false, 'total_remaining' => 0,
            'revenue_per_interview' => ['value' => '0.10', 'currency_code' => 'EUR'],
            'survey_qualifications' => [['question_id' => 61076, 'logical_operator' => 'OR', 'precodes' => ['1']]]]));
        $this->assertSame(InviteDemandPlanner::EXCLUDED, $r['status']);
        $this->assertSame(['closed', 'no_availability', 'not_sampleable', 'not_economic'], $this->codes($r));
        $this->assertSame(0, $r['recommended']);
        $this->assertNull($r['estimate']);
        // senza quota Total ne' total_remaining: nessuna disponibilita' e non campionabile (SurveyMatcher)
        $this->assertSame(['no_availability', 'not_sampleable'], $this->codes($this->plan($this->survey(['total_remaining' => null, 'survey_quotas' => []]))));
    }

    public function test_inviti_precedenti_ancora_produttivi_e_tranche_successive()
    {
        // remaining 10: teorico 667; 300 inviti pendenti => 4,5 complete attese; residuo 5,5 / 0,015 = 367; tranche successiva 100%
        $data = $this->survey(['total_remaining' => 10, 'survey_quotas' => [['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 10, 'questions' => null]]]);
        $r = $this->plan($data, ['sent_total' => 300, 'pending_recent' => 300, 'last_sent' => self::NOW - 6 * 3600]);
        $this->assertFalse($r['first_tranche']);
        $this->assertSame(667, $r['theoretical']);
        $this->assertSame(300, $r['pending']);
        $this->assertSame(4.5, $r['pending_yield']);
        $this->assertSame(367, $r['residual']);
        $this->assertSame(367, $r['recommended']);
        $this->assertContains('pending', $this->codes($r));

        // pendenti sufficienti a coprire la disponibilita': nessun nuovo invito
        $full = $this->plan($data, ['sent_total' => 1000, 'pending_recent' => 1000, 'last_sent' => self::NOW - 6 * 3600]);
        $this->assertSame([0, 0], [$full['residual'], $full['recommended']]);

        // inviti vecchi (fuori finestra) gia' riflessi nella disponibilita': solo la quota della tranche cambia
        $old = $this->plan($data, ['sent_total' => 500, 'pending_recent' => 0, 'last_sent' => self::NOW - 72 * 3600]);
        $this->assertSame(667, $old['recommended']);

        // esplorativo: i pendenti riducono il campione di prova
        $exp = $this->plan($this->survey(['conversion' => null]), ['sent_total' => 30, 'pending_recent' => 30, 'last_sent' => self::NOW - 5 * 3600]);
        $this->assertSame(20, $exp['recommended']);
    }

    public function test_intervallo_tra_tranche_e_campione_aperto()
    {
        $recent = $this->plan($this->survey(), ['sent_total' => 100, 'pending_recent' => 100, 'last_sent' => self::NOW - 2 * 3600]);
        $this->assertSame(InviteDemandPlanner::WAITING, $recent['status']);
        $this->assertSame(0, $recent['recommended']);
        $this->assertContains('tranche_interval', $this->codes($recent));
        $this->assertSame(0.0, $recent['estimate']['clicks']);

        $open = $this->plan($this->survey(), ['reserved_active' => 40]);
        $this->assertSame(InviteDemandPlanner::WAITING, $open['status']);
        $this->assertContains('open_sample', $this->codes($open));
        $this->assertFalse($open['first_tranche'], 'un campione aperto non e\' piu\' una prima tranche');

        $later = $this->plan($this->survey(), ['sent_total' => 100, 'pending_recent' => 0, 'last_sent' => self::NOW - 5 * 3600]);
        $this->assertSame(InviteDemandPlanner::PLAN, $later['status']);
    }

    public function test_parametri_configurabili_e_nessuna_divisione_per_zero()
    {
        $r = $this->plan($this->survey(), [], ['click_rate' => 0.10, 'first_tranche_share' => 1.0, 'max_invites_per_survey' => 5000]);
        // 30 / (0,10 x 0,80 x 0,25) = 1.500
        $this->assertSame([1500, 1500], [$r['theoretical'], $r['recommended']]);

        $zero = $this->planner(['click_rate' => 0, 'prescreener_pass_rate' => -1]);
        $this->assertSame(0.075, $zero->params()['click_rate'], 'tassi nulli o non validi => predefiniti');
        $this->assertSame(0.80, $zero->params()['prescreener_pass_rate']);
        $this->assertSame(2000, $zero->planSurvey($this->survey(), [], self::NOW)['theoretical']);
    }

    public function test_piano_complessivo_con_una_sola_lettura_dello_storico()
    {
        $loader = new class extends InviteHistoryLoader {
            public $calls = 0;

            public function surveyStats(array $surveyIds, int $pendingHours, int $now = null)
            {
                $this->calls++;

                return [200 => ['sent_total' => 10, 'pending_recent' => 0, 'reserved_active' => 0, 'last_sent' => 1797000000 - 3600]];
            }
        };
        $out = $this->planner([], $loader)->plan([
            $this->survey(),                                                  // 1.000
            $this->survey(['survey_id' => 200]),                              // in attesa (tranche 1 h fa)
            $this->survey(['survey_id' => 300, 'conversion' => null]),        // esplorativo 50
            $this->survey(['survey_id' => 400, 'is_live' => false]),          // escluso
        ], self::NOW);

        $this->assertSame(1, $loader->calls);
        $this->assertTrue($out['history_available']);
        $t = $out['totals'];
        $this->assertSame(4, $t['surveys']);
        $this->assertSame(['plan' => 1, 'waiting' => 1, 'exploratory' => 1, 'excluded' => 1], $t['by_status']);
        $this->assertSame(1050, $t['recommended']);
        $this->assertSame(1, $t['completes_unknown']);
        $this->assertSame(15.0, $t['completes']);
        $this->assertSame(22.5, $t['margin_eur']);
    }
}
