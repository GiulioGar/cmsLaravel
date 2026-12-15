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

    /** Lista nella vista a schede (i test della tabella usano table()). */
    private function list(array $query = [])
    {
        return $this->asUser()->getJson('/cintExchange/opportunita/lista?' . http_build_query($query + ['vista' => 'schede']));
    }

    /** Lista nella vista predefinita (tabella). */
    private function table(array $query = [])
    {
        return $this->asUser()->getJson('/cintExchange/opportunita/lista?' . http_build_query($query));
    }

    /** survey_id nell'ordine in cui compaiono nell'HTML. */
    private function idsIn(string $html): array
    {
        preg_match_all('/data-cxo-detail="(\d+)"/', $html, $m);

        return array_map('intval', $m[1]);
    }

    public function test_rotte_protette_da_login()
    {
        foreach (['cintExchange.opportunita', 'cintExchange.opportunita.lista', 'cintExchange.opportunita.ids', 'cintExchange.opportunita.dettaglio', 'cintExchange.opportunita.campione'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains('auth.custom', $route->gatherMiddleware(), $name);
            $this->assertSame(['GET', 'HEAD'], $route->methods(), $name);
        }
        $this->get('/cintExchange/opportunita')->assertRedirect(route('login'));
        $this->getJson('/cintExchange/opportunita/lista')->assertStatus(302);
        $this->getJson('/cintExchange/opportunita/ids')->assertStatus(302);
        $this->getJson('/cintExchange/opportunita/1/campione')->assertStatus(302);
        $this->assertContains('throttle:20,1', Route::getRoutes()->getByName('cintExchange.opportunita.campione')->gatherMiddleware());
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
        for ($i = 1; $i <= 60; $i++) {
            $surveys[] = $this->survey(200 + $i);
        }
        $this->seedSurveys($surveys);

        $first = $this->table();                                   // 50 predefinito
        $this->assertSame(50, substr_count($first->json('html'), 'data-cxo-detail='));
        $this->assertStringContainsString('1–50 di 60', $first->json('html'));

        $second = $this->table(['page' => 2]);
        $this->assertSame(2, $second->json('page'));
        $this->assertSame(10, substr_count($second->json('html'), 'data-cxo-detail='));

        $this->assertSame(25, substr_count($this->table(['per_pagina' => 25])->json('html'), 'data-cxo-detail='));
        $this->assertSame(60, substr_count($this->table(['per_pagina' => 100])->json('html'), 'data-cxo-detail='));
        $this->assertSame(50, substr_count($this->table(['per_pagina' => 7])->json('html'), 'data-cxo-detail=')); // valore non ammesso
        $this->assertSame(3, $this->table(['per_pagina' => 25, 'page' => 99])->json('page')); // oltre l'ultima: ultima pagina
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
        $this->assertStringContainsString('Calcola utenti compatibili', $html);
        $this->assertStringContainsString('Sondaggio non campionabile in automatico', $html);   // domanda 777777 non supportata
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
        $this->assertStringContainsString('0,074 USD', $html);               // RPC con tre decimali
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
    public function test_tabella_predefinita_colonne_e_ordinamento_dalle_intestazioni()
    {
        $this->seedSurveys([$this->realSurvey(), $this->survey(101), $this->survey(103, ['is_live' => false])]);

        $html = $this->table(['stato' => 'tutti'])->assertOk()->json('html');
        $this->assertStringContainsString('cxo-table', $html);
        $this->assertStringNotContainsString('cxo-card', $html);
        foreach (['Survey ID', 'Committente', 'Nome sondaggio', 'Target', 'RPI', 'LOI', 'Incidenza', 'Conversione', 'Disponibilità', 'Stato'] as $col) {
            $this->assertStringContainsString($col, $html, $col);
        }
        $this->assertStringContainsString('data-cxo-select-page', $html);                 // seleziona la pagina
        $this->assertSame(3, substr_count($html, 'data-cxo-select="'));                    // una casella per riga
        $this->assertStringContainsString('data-cxo-sort="conversion"', $html);
        $this->assertStringContainsString('Committente_Test', $html);
        $this->assertStringContainsString('Macroarea: Centro, Nord-Est', $html);
        $this->assertStringContainsString('2,50</strong> <small>USD', $html);
        $this->assertStringContainsString('3,0%', $html);
        $this->assertStringContainsString('cxo-calc--prescreens', $html);
        $this->assertStringContainsString('Chiuso', $html);
        // ordinamento predefinito RPI decrescente, colonna evidenziata
        $this->assertSame([90000001, 103, 101], $this->idsIn($html));
        $this->assertStringContainsString('is-sorted" aria-sort="descending"><button type="button" data-cxo-sort="rpi"', $html);

        $asc = $this->table(['stato' => 'tutti', 'ordina' => 'rpi', 'dir' => 'asc'])->json('html');
        $this->assertSame([103, 101, 90000001], $this->idsIn($asc)); // RPI pari: survey_id decrescente come spareggio stabile
        $this->assertStringContainsString('aria-sort="ascending"', $asc);
    }

    public function test_ordinamento_con_direzione_e_valori_mancanti_in_fondo()
    {
        $this->seedSurveys([
            $this->survey(101, ['bid_incidence' => 20, 'conversion' => 0.1]),
            $this->survey(102, ['bid_incidence' => 80, 'conversion' => 0.6]),
            $this->survey(103, ['bid_incidence' => null, 'conversion' => null]),
        ]);

        $this->assertSame([102, 101, 103], $this->idsIn($this->table(['ordina' => 'ir'])->json('html')));
        $this->assertSame([101, 102, 103], $this->idsIn($this->table(['ordina' => 'ir', 'dir' => 'asc'])->json('html')));
        $this->assertSame([101, 102, 103], $this->idsIn($this->table(['ordina' => 'conversion', 'dir' => 'asc'])->json('html')));
        $this->assertSame([103, 102, 101], $this->idsIn($this->table(['ordina' => 'id'])->json('html')));
        $this->assertSame([101, 102, 103], $this->idsIn($this->table(['ordina' => 'id', 'dir' => 'asc'])->json('html')));
        $this->assertSame([102, 101, 103], $this->idsIn($this->table(['ordina' => 'ir', 'dir' => 'zzz'])->json('html'))); // direzione ignota => predefinita
    }

    public function test_nuovi_filtri_incidenza_conversione_disponibilita()
    {
        $this->seedSurveys([
            $this->survey(101, ['bid_incidence' => 20, 'conversion' => 0.05, 'total_remaining' => 10]),
            $this->survey(102, ['bid_incidence' => 80, 'conversion' => 0.40, 'total_remaining' => 300]),
            $this->survey(103, ['bid_incidence' => 50, 'conversion' => null, 'total_remaining' => null]),
        ]);

        $this->assertSame([103, 102], $this->idsIn($this->table(['ir_min' => 50, 'ordina' => 'id'])->json('html')));
        $this->assertSame([102], $this->idsIn($this->table(['conv_min' => 10])->json('html')));          // 10% => frazione 0.10
        $this->assertSame([102, 101], $this->idsIn($this->table(['conv_min' => '4,5', 'ordina' => 'id'])->json('html')));
        $this->assertSame([102], $this->idsIn($this->table(['rem_min' => 100])->json('html')));
        $this->assertSame(0, $this->table(['ir_min' => 50, 'rem_min' => 500])->json('total'));
        $this->assertSame(3, $this->table(['ir_min' => 'abc', 'conv_min' => '-5'])->json('total'));    // valori non validi ignorati
    }

    public function test_ids_di_tutti_i_risultati_filtrati()
    {
        $surveys = [];
        for ($i = 1; $i <= 60; $i++) {
            $surveys[] = $this->survey(300 + $i, ['total_remaining' => $i]);
        }
        $surveys[] = $this->survey(999, ['is_live' => false]);
        $this->seedSurveys($surveys);

        $r = $this->asUser()->getJson('/cintExchange/opportunita/ids?ordina=remaining&per_pagina=25&page=2')->assertOk();
        $this->assertSame(60, $r->json('total'));                  // tutte le pagine, solo gli attivi
        $this->assertCount(60, $r->json('ids'));
        $this->assertFalse($r->json('truncated'));
        $this->assertSame(360, $r->json('ids.0'));                 // stesso ordine della lista
        $this->assertNotContains(999, $r->json('ids'));

        $filtered = $this->asUser()->getJson('/cintExchange/opportunita/ids?rem_min=55')->json();
        $this->assertSame(6, $filtered['total']);
        $this->assertEqualsCanonicalizing([355, 356, 357, 358, 359, 360], $filtered['ids']);
    }

    public function test_pagina_barra_selezione_e_nuovi_controlli()
    {
        $this->seedSurveys([$this->survey(101)]);

        $this->asUser()->get('/cintExchange/opportunita?per_pagina=100&ir_min=30')
            ->assertOk()
            ->assertSee('Prepara campioni')
            ->assertSee('Prossimamente')
            ->assertSee('Annulla selezione')
            ->assertSee('Seleziona la pagina')
            ->assertSee('id="cxoSelAll"', false)
            ->assertSee('name="ir_min"', false)
            ->assertSee('name="conv_min"', false)
            ->assertSee('name="rem_min"', false)
            ->assertSee('value="30"', false)
            ->assertSee('data-cxo-view="tabella" class="is-active"', false)
            ->assertSee(str_replace('/', '\/', route('cintExchange.opportunita.ids')), false); // @json escapa le barre

        $html = $this->asUser()->get('/cintExchange/opportunita?per_pagina=100')->getContent();
        $this->assertMatchesRegularExpression('/<option value="100"\s+selected\s*>/', $html);
    }
    public function test_rpc_colonna_tre_decimali_zero_e_non_disponibile()
    {
        $this->seedSurveys([
            $this->survey(101, ['revenue_per_click' => 0.13097727]),
            $this->survey(102, ['revenue_per_click' => 0]),
            $this->survey(103, ['revenue_per_click' => null]),
            $this->survey(104),                                   // campo assente
            $this->survey(105, ['revenue_per_click' => 1.5]),
        ]);

        $html = $this->table(['ordina' => 'id', 'dir' => 'asc'])->assertOk()->json('html');
        $this->assertStringContainsString('data-cxo-sort="rpc"', $html);
        preg_match_all('#<td class="text-end cxo-num cxo-col-rpc"[^>]*>\s*(.*?)\s*</td>#s', $html, $m);
        $cells = array_map(function ($c) { return trim(preg_replace('/\s+/', ' ', strip_tags($c))); }, $m[1]);
        $this->assertSame(['0,131 EUR', '0,000 EUR', 'n.d.', 'n.d.', '1,500 EUR'], $cells);

        // ordinamento RPC: decrescente predefinito, non disponibili sempre in fondo; zero prima dei non disponibili
        $this->assertSame([105, 101, 102], array_slice($this->idsIn($this->table(['ordina' => 'rpc'])->json('html')), 0, 3));
        $this->assertSame([102, 101, 105], array_slice($this->idsIn($this->table(['ordina' => 'rpc', 'dir' => 'asc'])->json('html')), 0, 3));
        $this->assertEqualsCanonicalizing([103, 104], array_slice($this->idsIn($this->table(['ordina' => 'rpc', 'dir' => 'asc'])->json('html')), 3));

        // filtro RPC minimo (virgola accettata); i non disponibili sono esclusi
        $this->assertSame([105, 101], $this->idsIn($this->table(['rpc_min' => '0,1', 'ordina' => 'rpc'])->json('html')));
        $this->assertSame(3, $this->table(['rpc_min' => 0])->json('total'));
        $this->assertSame(3, $this->asUser()->getJson('/cintExchange/opportunita/ids?rpc_min=0')->json('total'));

        // modale: tre decimali, e "Non disponibile" se il campo manca
        $this->assertStringContainsString('0,000 EUR', $this->asUser()->getJson('/cintExchange/opportunita/102')->json('html'));
        $this->assertStringContainsString('Non disponibile', $this->asUser()->getJson('/cintExchange/opportunita/104')->json('html'));

        $this->asUser()->get('/cintExchange/opportunita?rpc_min=0.05')->assertOk()->assertSee('name="rpc_min"', false)->assertSee('value="0.05"', false);
    }
    /** Tabelle minime del panel nello schema usa e getta (solo le colonne lette dal matching). */
    private function createPanelTables(array $users, array $invites = [])
    {
        DB::statement('CREATE TABLE t_user_info (user_id VARCHAR(10) PRIMARY KEY, gender SMALLINT NULL, province_id SMALLINT NULL,
            birth_date VARCHAR(20) NULL, active TINYINT NOT NULL DEFAULT 1, confirm TINYINT NOT NULL DEFAULT 1)');
        DB::statement('CREATE TABLE t_user_invites (user_id VARCHAR(10) PRIMARY KEY, invites INT NOT NULL DEFAULT 1, updated_at DATETIME NULL)');
        foreach ($users as $u) {
            DB::table('t_user_info')->insert($u + ['active' => 1, 'confirm' => 1]);
        }
        foreach ($invites as $uid => $at) {
            DB::table('t_user_invites')->insert(['user_id' => $uid, 'invites' => 1, 'updated_at' => $at]);
        }
    }

    private function born(int $age): string
    {
        return now()->subYears($age)->subDays(10)->toDateString();
    }

    public function test_modale_campione_campionabile_e_calcolo_solo_su_richiesta()
    {
        $this->seedSurveys([$this->realSurvey()]);
        $this->createPanelTables([
            ['user_id' => 'CENTRO', 'gender' => 1, 'province_id' => 79, 'birth_date' => $this->born(25)],      // Roma
            ['user_id' => 'NE', 'gender' => 1, 'province_id' => 97, 'birth_date' => $this->born(30)],          // Venezia
            ['user_id' => 'RECENTE', 'gender' => 1, 'province_id' => 32, 'birth_date' => $this->born(22)],     // Firenze, invitato da poco
            ['user_id' => 'NO', 'gender' => 1, 'province_id' => 53, 'birth_date' => $this->born(25)],          // Milano: Nord-Ovest escluso
            ['user_id' => 'DONNA', 'gender' => 2, 'province_id' => 79, 'birth_date' => $this->born(25)],
            ['user_id' => 'MINORE', 'gender' => 1, 'province_id' => 79, 'birth_date' => $this->born(17)],
            ['user_id' => 'ALTRO', 'gender' => 1, 'province_id' => 104, 'birth_date' => $this->born(25)],      // geografia non verificabile
            ['user_id' => 'INATTIVO', 'gender' => 1, 'province_id' => 79, 'birth_date' => $this->born(25), 'active' => 0],
            ['user_id' => 'NONCONF', 'gender' => 1, 'province_id' => 79, 'birth_date' => $this->born(25), 'confirm' => 0],
        ], ['RECENTE' => now()->subHours(3)->toDateTimeString(), 'NE' => now()->subDays(5)->toDateTimeString()]);

        // apertura della modale: analisi dal JSON, nessun calcolo sugli iscritti
        DB::enableQueryLog();
        $html = $this->asUser()->getJson('/cintExchange/opportunita/90000001')->assertOk()->json('html');
        $this->assertEmpty(array_filter(DB::getQueryLog(), function ($q) { return stripos($q['query'], 't_user_info') !== false; }));
        DB::disableQueryLog();
        $this->assertStringContainsString('Sondaggio campionabile in automatico', $html);
        $this->assertStringContainsString('Calcola utenti compatibili', $html);
        $this->assertStringContainsString('value="24"', $html);
        $this->assertStringContainsString('/cintExchange/opportunita/90000001/campione', $html);
        $this->assertStringContainsString('supportato', $html);

        $r = $this->asUser()->getJson('/cintExchange/opportunita/90000001/campione?ore=24')->assertOk();
        $this->assertTrue($r->json('analysis.sampleable'));
        $this->assertSame(6, $r->json('result.base'));                     // attivi, confermati, maggiorenni (no MINORE, INATTIVO, NONCONF)
        $this->assertSame(3, $r->json('result.compatible'));               // CENTRO, NE, RECENTE (uomini 18-34, Centro o Nord-Est)
        $this->assertSame(1, $r->json('result.excluded_by_frequency'));    // RECENTE
        $this->assertSame(2, $r->json('result.invitable'));
        $this->assertSame(1, $r->json('result.never_invited'));
        $this->assertSame(1, $r->json('result.geo_unverifiable'));         // ALTRO
        $this->assertSame(24, $r->json('result.interval_hours'));

        $this->assertSame(0, $this->asUser()->getJson('/cintExchange/opportunita/90000001/campione?ore=2')->json('result.excluded_by_frequency'));
        $this->asUser()->getJson('/cintExchange/opportunita/90000001/campione?ore=-1')->assertStatus(422);
        $this->asUser()->getJson('/cintExchange/opportunita/90000001/campione?ore=abc')->assertStatus(422);
        $this->asUser()->getJson('/cintExchange/opportunita/90000001/campione?ore=721')->assertStatus(422);
        $this->asUser()->getJson('/cintExchange/opportunita/999/campione')->assertStatus(404);

        // nessuna scrittura: tabelle del panel invariate
        $this->assertSame(9, DB::table('t_user_info')->count());
        $this->assertSame(2, DB::table('t_user_invites')->count());
        $this->assertSame(now()->subDays(5)->toDateString(), substr(DB::table('t_user_invites')->where('user_id', 'NE')->value('updated_at'), 0, 10));
    }

    public function test_campione_non_campionabile_nessun_calcolo()
    {
        $survey = $this->realSurvey();
        $survey['survey_qualifications'][] = ['question_id' => 61076, 'logical_operator' => 'OR', 'precodes' => ['3']];
        $this->seedSurveys([$survey]);
        $this->createPanelTables([['user_id' => 'A', 'gender' => 1, 'province_id' => 79, 'birth_date' => $this->born(25)]]);

        $html = $this->asUser()->getJson('/cintExchange/opportunita/90000001')->json('html');
        $this->assertStringContainsString('Sondaggio non campionabile in automatico', $html);
        $this->assertStringContainsString('#61076: non supportata', $html);
        $this->assertMatchesRegularExpression('/id="cxoMatchBtn"\s+disabled/', $html);

        $r = $this->asUser()->getJson('/cintExchange/opportunita/90000001/campione')->assertOk();
        $this->assertFalse($r->json('analysis.sampleable'));
        $this->assertNull($r->json('result.compatible'));
    }
}
