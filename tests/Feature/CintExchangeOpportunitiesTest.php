<?php

namespace Tests\Feature;

use App\Services\CintExchange\OpportunityStore;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Pagina Opportunita': lettura da cint_exchange_surveys (schema USA E GETTA cms_cintx_test),
 * filtri, ordinamento, paginazione, modale e traduzione qualificazioni con cache.
 * Il database operativo non viene toccato; le API Cint sono simulate con Http::fake.
 */
class CintExchangeOpportunitiesTest extends TestCase
{
    const TEST_SCHEMA = 'cms_cintx_test';
    const LOOKUP = 'https://api.samplicio.us/Lookup/v1/QuestionLibrary/';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        URL::forceRootUrl('http://localhost');
        config([
            'cint_exchange.api_url' => 'https://api.samplicio.us/',
            'cint_exchange.api_key' => 'CHIAVE-API-TEST',
            'cint_exchange.country_language_id' => 13,
            'cache.default' => 'array',
        ]);
        Cache::flush();
        $this->fakeLookup();

        $base = config('database.connections.mysql');
        try {
            DB::connection('mysql')->statement('CREATE DATABASE IF NOT EXISTS `' . self::TEST_SCHEMA . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }
        config(['database.connections.cintx_test' => array_merge($base, ['database' => self::TEST_SCHEMA])]);
        config(['database.default' => 'cintx_test']);
        DB::purge('cintx_test');

        require_once base_path('database/migrations/2026_12_10_000001_create_cint_exchange_surveys_table.php');
        $migration = new \CreateCintExchangeSurveysTable();
        $migration->down();
        $migration->up();
    }

    protected function tearDown(): void
    {
        try {
            DB::connection('cintx_test')->statement('DROP DATABASE IF EXISTS `' . self::TEST_SCHEMA . '`');
            DB::purge('cintx_test');
        } catch (\Throwable $e) {
            // schema mai creato (test saltato)
        }

        parent::tearDown();
    }

    private function fakeLookup(array $override = [])
    {
        Http::swap(new Factory());
        Http::fake($override + [
            self::LOOKUP . 'AllQuestions/13' => Http::response(['ApiResult' => 0, 'ApiResultCode' => 0, 'Questions' => [
                ['QuestionID' => 42, 'Name' => 'AGE', 'QuestionText' => 'Quanti anni hai?', 'QuestionType' => 'Numeric - Open-end'],
                ['QuestionID' => 43, 'Name' => 'GENDER', 'QuestionText' => 'Sei...', 'QuestionType' => 'Single Punch'],
                ['QuestionID' => 98, 'Name' => 'REGION', 'QuestionText' => 'In quale regione vivi?', 'QuestionType' => 'Single Punch'],
            ]], 200),
            self::LOOKUP . 'AllQuestionOptions/13/43' => Http::response(['ApiResult' => 0, 'QuestionOptions' => [
                ['Precode' => '1', 'OptionText' => 'Uomo', 'QuestionID' => 43],
                ['Precode' => '2', 'OptionText' => 'Donna', 'QuestionID' => 43],
            ]], 200),
            self::LOOKUP . 'AllQuestionOptions/13/98' => Http::response(['ApiResult' => 0, 'QuestionOptions' => [
                ['Precode' => '3', 'OptionText' => 'Lombardia', 'QuestionID' => 98],
            ]], 200),
            self::LOOKUP . '*' => Http::response(['ApiResult' => 0, 'QuestionOptions' => []], 200),
        ]);
    }

    private function survey(int $id, array $extra = []): array
    {
        return array_merge([
            'survey_id' => $id,
            'survey_name' => 'Sondaggio ' . $id,
            'account_name' => 'Cliente A',
            'country_language' => 'ita_it',
            'study_type' => 'adhoc',
            'industry' => 'other',
            'is_live' => true,
            'revenue_per_interview' => ['value' => 1.5, 'currency_code' => 'EUR'],
            'bid_length_of_interview' => 10,
            'bid_incidence' => 50,
            'conversion' => 0.3,
            'total_remaining' => 40,
            'survey_quota_calc_type' => 'completes',
            'survey_qualifications' => [
                ['question_id' => 42, 'logical_operator' => 'OR', 'precodes' => ['25', '26', '40']],
                ['question_id' => 43, 'logical_operator' => 'OR', 'precodes' => ['2']],
            ],
            'survey_quotas' => [
                ['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'conversion' => 0.3, 'number_of_respondents' => 40, 'questions' => null],
            ],
        ], $extra);
    }

    private function seedSurveys(array $surveys)
    {
        (new OpportunityStore())->store($surveys, time());
    }

    private function asUser()
    {
        return $this->withSession(['user' => (object) ['id' => 1, 'name' => 'Test']]);
    }

    private function list(array $query = [])
    {
        return $this->asUser()->getJson('/cintExchange/opportunita/lista?' . http_build_query($query));
    }

    public function test_rotte_protette_da_login()
    {
        foreach (['cintExchange.opportunita', 'cintExchange.opportunita.lista', 'cintExchange.opportunita.dettaglio'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains('auth.custom', $route->gatherMiddleware(), $name);
            $this->assertSame(['GET', 'HEAD'], $route->methods(), $name);
        }
        $this->get('/cintExchange/opportunita')->assertRedirect(route('login'));
        $this->getJson('/cintExchange/opportunita/lista')->assertStatus(302);
    }

    public function test_pagina_principale_e_tab_attivo()
    {
        $this->seedSurveys([$this->survey(101), $this->survey(102, ['account_name' => 'Cliente B'])]);

        $this->asUser()->get('/cintExchange/opportunita')
            ->assertOk()
            ->assertSee('Aggiorna sondaggi')
            ->assertSee('Cliente B')
            ->assertSee('js/cintExchangeOpportunita.js', false)
            ->assertSee('cx-tab is-active', false);
    }

    public function test_lista_kpi_e_schede()
    {
        $this->seedSurveys([
            $this->survey(101),
            $this->survey(102, ['revenue_per_interview' => ['value' => 2.5, 'currency_code' => 'EUR'], 'bid_length_of_interview' => 20]),
            $this->survey(103, ['is_live' => false]),
        ]);

        $r = $this->list()->assertOk();
        $this->assertSame(2, $r->json('total'));          // default: solo attivi
        $this->assertSame('2', $r->json('kpis.live'));
        $this->assertSame('2,00 EUR', $r->json('kpis.avg_rpi'));
        $this->assertSame('15,0 min', $r->json('kpis.avg_loi'));
        $this->assertSame('su 3 ricevuti dal feed', $r->json('kpis.live_note'));

        $html = $r->json('html');
        $this->assertStringContainsString('ID 102', $html);
        $this->assertStringNotContainsString('ID 103', $html);
        $this->assertStringContainsString('25–26, 40 anni', $html); // eta' dalle precodes (non contigue), senza Lookup
        $this->assertStringContainsString('Donna', $html);          // genere tradotto dalla Lookup
        $this->assertStringContainsString('Conversione Cint', $html);
        $this->assertStringContainsString('30%', $html);            // frazione 0.3 => 30%
        $this->assertStringContainsString('Incidenza dichiarata', $html);
        $this->assertStringContainsString('cxo-calc--completes', $html);
        // RPI 2,50 prima di 1,50 (ordinamento predefinito)
        $this->assertLessThan(strpos($html, 'ID 101'), strpos($html, 'ID 102'));
    }

    public function test_filtri_ricerca_e_stato()
    {
        $this->seedSurveys([
            $this->survey(101, ['survey_name' => 'Abitudini alimentari']),
            $this->survey(102, ['account_name' => 'Cliente B', 'bid_length_of_interview' => 25]),
            $this->survey(103, ['is_live' => false, 'revenue_per_interview' => ['value' => 0.5, 'currency_code' => 'EUR']]),
        ]);

        $this->assertSame(1, $this->list(['q' => 'alimentari'])->json('total'));
        $this->assertSame(1, $this->list(['q' => '102'])->json('total'));
        $this->assertSame(1, $this->list(['q' => 'Cliente B'])->json('total'));
        $this->assertSame(0, $this->list(['q' => '100%'])->json('total'));        // % trattato come testo
        $this->assertSame(1, $this->list(['cliente' => 'Cliente B'])->json('total'));
        $this->assertSame(1, $this->list(['stato' => 'chiusi'])->json('total'));
        $this->assertSame(3, $this->list(['stato' => 'tutti'])->json('total'));
        $this->assertSame(2, $this->list(['stato' => 'tutti', 'rpi_min' => '1,2'])->json('total'));
        $this->assertSame(1, $this->list(['loi_max' => 15])->json('total'));
        $this->assertSame(2, $this->list(['stato' => 'inventato', 'ordina' => 'xxx'])->json('total')); // valori ignoti => default
    }

    public function test_ordinamenti()
    {
        $this->seedSurveys([
            $this->survey(101, ['conversion' => 0.1, 'total_remaining' => 500, 'bid_length_of_interview' => 30]),
            $this->survey(102, ['conversion' => 0.6, 'total_remaining' => 5, 'bid_length_of_interview' => 5]),
            $this->survey(103, ['total_remaining' => null, 'bid_length_of_interview' => null]),
        ]);
        $order = function ($sort) {
            preg_match_all('/data-cxo-detail="(\d+)"/', $this->list(['ordina' => $sort])->json('html'), $m);

            return array_map('intval', $m[1]);
        };

        $this->assertSame([102, 103, 101], $order('conversion'));   // 0.6, 0.3 (default), 0.1
        $this->assertSame([101, 102, 103], $order('remaining'));    // null in fondo
        $this->assertSame([102, 101, 103], $order('loi'));          // null in fondo
    }

    public function test_paginazione()
    {
        $surveys = [];
        for ($i = 1; $i <= 14; $i++) {
            $surveys[] = $this->survey(200 + $i);
        }
        $this->seedSurveys($surveys);

        $first = $this->list();
        $this->assertSame(12, substr_count($first->json('html'), 'data-cxo-detail='));
        $this->assertStringContainsString('1–12 di 14', $first->json('html'));

        $second = $this->list(['page' => 2]);
        $this->assertSame(2, $second->json('page'));
        $this->assertSame(2, substr_count($second->json('html'), 'data-cxo-detail='));

        $this->assertSame(2, $this->list(['page' => 99])->json('page')); // oltre l'ultima: ultima pagina
    }

    public function test_dettaglio_qualificazioni_quote_e_codici_non_riconosciuti()
    {
        $this->seedSurveys([$this->survey(101, [
            'revenue_per_click' => 0.42,
            'length_of_interview' => 0,
            'px_buyer_message' => ['tag-uno'],
            'campo_nuovo' => 'valore',
            'survey_qualifications' => [
                ['question_id' => 43, 'logical_operator' => 'OR', 'precodes' => ['2', '9']],
                ['question_id' => 98, 'logical_operator' => 'OR', 'precodes' => ['3']],
                ['question_id' => 777777, 'logical_operator' => 'OR', 'precodes' => ['5']],
            ],
            'survey_quotas' => [
                ['survey_quota_id' => 2, 'survey_quota_type' => 'Client', 'conversion' => 0.5, 'number_of_respondents' => 0,
                    'questions' => [['question_id' => 43, 'logical_operator' => 'OR', 'precodes' => ['1']]]],
                ['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'conversion' => 0.3, 'number_of_respondents' => 40, 'questions' => null],
            ],
        ])]);

        $r = $this->asUser()->getJson('/cintExchange/opportunita/101')->assertOk();
        $html = $r->json('html');
        $this->assertSame('Sondaggio 101', $r->json('title'));
        $this->assertStringContainsString('Lombardia', $html);              // regione tradotta
        $this->assertStringContainsString('In quale regione vivi?', $html);
        $this->assertStringContainsString('Domanda 777777', $html);         // non riconosciuta: codice
        $this->assertStringContainsString('non riconosciuta dalla Lookup', $html);
        $this->assertStringContainsString('cxo-val--code', $html);          // precode 9 senza traduzione
        $this->assertStringContainsString('Quota totale', $html);
        $this->assertStringContainsString('Piena', $html);
        $this->assertLessThan(strpos($html, 'Sottoquota'), strpos($html, 'Quota totale')); // Total per prima
        $this->assertStringContainsString('non ancora calcolata', $html);   // LOI mediana 0 = non calcolata
        $this->assertStringContainsString('tag-uno', $html);
        $this->assertStringContainsString('campo_nuovo', $html);            // altri campi del JSON
        $this->assertStringContainsString('Selezione del campione in preparazione', $html);
        $this->assertStringNotContainsString('CHIAVE-API-TEST', $html);

        $this->asUser()->getJson('/cintExchange/opportunita/999')->assertStatus(404);
    }

    public function test_lookup_in_cache_niente_chiamate_ripetute()
    {
        $this->seedSurveys([$this->survey(101), $this->survey(102)]);

        $this->list()->assertOk();
        $this->asUser()->getJson('/cintExchange/opportunita/101')->assertOk();
        $calls = count(Http::recorded());
        $this->assertGreaterThan(0, $calls);

        $this->list()->assertOk();
        $this->asUser()->getJson('/cintExchange/opportunita/101')->assertOk();
        $this->asUser()->getJson('/cintExchange/opportunita/102')->assertOk();
        $this->assertSame($calls, count(Http::recorded()), 'le traduzioni gia\' in cache non devono richiamare le API');

        Http::assertSent(function (HttpRequest $request) {
            return $request->hasHeader('Authorization', 'CHIAVE-API-TEST') && $request->method() === 'GET';
        });
    }

    public function test_lookup_non_disponibile_mostra_i_codici()
    {
        Http::swap(new Factory());
        Http::fake(['*' => Http::response('errore', 500)]);
        $this->seedSurveys([$this->survey(101)]);

        $html = $this->list()->assertOk()->json('html');
        $this->assertStringContainsString('25–26, 40 anni', $html); // eta' da domanda standard 42 anche senza Lookup
        $this->assertStringContainsString('Donna', $html);          // sesso: ID 43 confermato, etichette di riserva

        // anche nella modale il sesso e' riconosciuto per ID (le domande ignote restano codici: vedi test_dettaglio_*)
        $detail = $this->asUser()->getJson('/cintExchange/opportunita/101')->json('html');
        $this->assertStringNotContainsString('Domanda 43', $detail);

        $before = count(Http::recorded());
        $this->list()->assertOk();
        $this->assertSame($before, count(Http::recorded()), 'un errore Lookup resta in cache per qualche minuto');
    }

    public function test_senza_api_key_nessuna_chiamata()
    {
        config(['cint_exchange.api_key' => null]);
        $this->seedSurveys([$this->survey(101)]);

        $this->list()->assertOk();
        $html = $this->asUser()->getJson('/cintExchange/opportunita/101')->assertOk()->json('html');
        $this->assertStringContainsString('API Lookup non configurate', $html);
        Http::assertNothingSent();
    }

    public function test_tabella_vuota()
    {
        $r = $this->list()->assertOk();
        $this->assertSame(0, $r->json('total'));
        $this->assertSame('–', $r->json('kpis.avg_rpi'));
        $this->assertStringContainsString('Nessuna opportunità corrisponde ai filtri', $r->json('html'));
    }
    /** JSON reale del Feed (produzione), anonimizzato: ID, committente e compensi sostituiti. */
    private function realSurvey(): array
    {
        return json_decode(file_get_contents(base_path('tests/fixtures/cintExchange/survey_feed_anonimo.json')), true);
    }

    private function allLookupsFail()
    {
        Http::swap(new Factory());
        Http::fake(['*' => Http::response('errore', 500)]);
    }

    public function test_json_reale_scheda()
    {
        $this->allLookupsFail(); // ID confermati riconosciuti anche senza Lookup
        $this->seedSurveys([$this->realSurvey()]);

        $html = $this->list()->assertOk()->json('html');
        $this->assertStringContainsString('Committente_Test', $html);
        $this->assertStringContainsString('Other Survey', $html);
        $this->assertStringContainsString('ID 90000001', $html);
        $this->assertStringContainsString('18–34 anni', $html);
        $this->assertStringContainsString('Uomo', $html);
        $this->assertStringContainsString('Macroarea: Centro, Nord-Est', $html);
        $this->assertStringNotContainsString('altro criterio', $html);       // tutte e 3 le qualificazioni riconosciute
        $this->assertStringNotContainsString('Codice', $html);
        $this->assertStringContainsString('2,50', $html);                    // RPI arrivato come stringa "2.500000000"
        $this->assertStringContainsString('USD', $html);
        $this->assertStringContainsString('93%', $html);                     // bid_incidence gia' percentuale
        $this->assertStringContainsString('3,0%', $html);                    // conversion 0.0297 => 3,0%
        $this->assertStringContainsString('cxo-calc--prescreens', $html);
        $this->assertMatchesRegularExpression('#Disponibilità</span>\s*<strong>25</strong>#u', $html);
        $this->assertStringContainsString('mediana reale 4 min', $html);

        $kpis = $this->list()->json('kpis');
        $this->assertSame('2,50 USD', $kpis['avg_rpi']);
        $this->assertSame('3,0 min', $kpis['avg_loi']);
    }

    public function test_json_reale_modale_e_quote()
    {
        $this->allLookupsFail();
        $this->seedSurveys([$this->realSurvey()]);

        $html = $this->asUser()->getJson('/cintExchange/opportunita/90000001')->assertOk()->json('html');
        $this->assertStringContainsString('2,50 USD', $html);                // RPI
        $this->assertStringContainsString('0,07 USD', $html);                // RPC
        $this->assertStringContainsString('3,0%', $html);                    // conversione
        $this->assertStringContainsString('da mobile: 2,0%', $html);
        $this->assertStringContainsString('89%', $html);                     // completion 0.8899
        $this->assertStringContainsString('Non disponibile', $html);         // termination 0: con 202 ingressi non significa "meno di 6"
        $this->assertStringContainsString('non correggere con la conversione', $html);
        $this->assertStringContainsString('Disponibilità totale del sondaggio (prescreen)', $html);
        $this->assertStringContainsString('Macroarea geografica', $html);
        $this->assertStringContainsString('Sesso', $html);
        $this->assertStringNotContainsString('non riconosciuta', $html);
        $this->assertStringContainsString('01TESTTARGETGROUP000000000', $html);
        $this->assertStringContainsString('90000002', $html);

        // quote: la totale per prima, poi le 5 sottoquote (tutte a 25) nell'ordine del feed
        preg_match_all('/cxo-quota-id">#(\d+)/', $html, $m);
        $this->assertSame(['90000101', '90000102', '90000103', '90000104', '90000105', '90000106'], $m[1]);
        $quotas = substr($html, strpos($html, 'cxo-quotas'));
        $this->assertStringContainsString('18–24 anni', $quotas);
        $this->assertStringContainsString('30–34 anni', $quotas);
        $this->assertStringContainsString('Nord-Est', $quotas);
        $this->assertStringContainsString('Centro', $quotas);
        $this->assertStringContainsString('Uomo', $quotas);
        $this->assertSame(6, substr_count($quotas, '25 prescreen'));
        $this->assertStringNotContainsString('Piena', $quotas);
    }

    public function test_json_reale_eta_non_contigua()
    {
        $this->allLookupsFail();
        $survey = $this->realSurvey();
        $survey['survey_qualifications'][0]['precodes'] = ['18', '19', '20', '21', '22', '23', '24', '30', '31', '32', '33', '34'];
        $this->seedSurveys([$survey]);

        $this->assertStringContainsString('18–24, 30–34 anni', $this->list()->json('html'));
    }

    public function test_json_reale_testi_lookup_prevalgono()
    {
        $this->fakeLookup([
            self::LOOKUP . 'AllQuestionOptions/13/12423' => Http::response(['ApiResult' => 0, 'QuestionOptions' => [
                ['Precode' => '1', 'OptionText' => 'Italia Centrale', 'QuestionID' => 12423],
            ]], 200),
        ]);
        $this->seedSurveys([$this->realSurvey()]);

        $html = $this->list()->json('html');
        $this->assertStringContainsString('Macroarea: Italia Centrale, Nord-Est', $html); // Lookup + riserva per il precode mancante
        $this->assertStringContainsString('Uomo', $html);
    }
}
