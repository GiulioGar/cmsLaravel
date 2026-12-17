<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintSampleBatchService;
use App\Services\CintExchange\OpportunityStore;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Campioni Cint persistenti: preparazione dalla simulazione, impronta, concorrenza, rollback, annullamento,
 * scadenza e protezione. Schema USA E GETTA; nessuna chiamata API.
 */
class CintExchangeSampleBatchTest extends TestCase
{
    const SCHEMA = 'cms_cintx_batch_test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost']);
        URL::forceRootUrl('http://localhost');
        config([
            'cache.default' => 'array',
            'cint_exchange.settings_path' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cintx_batch_settings_' . uniqid() . '.json',
            'cint_exchange.incentive.percent' => '25',
            'cint_exchange.demand.min_margin_per_1000' => 2.0,
            'cint_exchange.sampling.reservation_minutes' => 60,
        ]);
        Cache::flush();
        $this->withoutMiddleware(ThrottleRequests::class);   // piu' richieste nello stesso test

        $base = config('database.connections.mysql');
        try {
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
            DB::connection('mysql')->statement('CREATE DATABASE `' . self::SCHEMA . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }
        config(['database.connections.cintx_batch' => array_merge($base, ['database' => self::SCHEMA])]);
        config(['database.connections.cintx_batch_other' => array_merge($base, ['database' => self::SCHEMA])]);
        config(['database.default' => 'cintx_batch']);
        DB::purge('cintx_batch');

        require_once base_path('database/migrations/2026_12_10_000001_create_cint_exchange_surveys_table.php');
        require_once base_path('database/migrations/2026_12_16_000001_create_cint_sample_tables.php');
        (new \CreateCintExchangeSurveysTable())->up();
        (new \CreateCintSampleTables())->up();
        require_once base_path('database/migrations/2026_12_17_000002_add_credit_columns_to_cint_exchange_invites.php');
        (new \AddCreditColumnsToCintExchangeInvites())->up();

        DB::statement('CREATE TABLE t_user_info (user_id VARCHAR(10) CHARACTER SET latin1 COLLATE latin1_swedish_ci PRIMARY KEY, gender SMALLINT NULL,
            province_id SMALLINT NULL, birth_date VARCHAR(20) NULL, active TINYINT NOT NULL DEFAULT 1, confirm TINYINT NOT NULL DEFAULT 1,
            email VARCHAR(100) NULL)');
        DB::statement('CREATE TABLE t_user_invites (user_id VARCHAR(10) PRIMARY KEY, invites INT NOT NULL DEFAULT 1, updated_at DATETIME NULL)');
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('cintx_batch');
            DB::purge('cintx_batch_other');
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
        } catch (\Throwable $e) {
            // schema mai creato
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ dati

    private function survey(int $id, array $extra = []): array
    {
        return array_replace([
            'survey_id' => $id, 'survey_name' => 'Sondaggio ' . $id, 'account_name' => 'Cliente', 'country_language' => 'ita_it',
            'is_live' => true, 'revenue_per_interview' => ['value' => '1.500000000', 'currency_code' => 'EUR'],
            'revenue_per_click' => 0.45, 'bid_length_of_interview' => 10, 'bid_incidence' => 50,
            'conversion' => 0.3, 'total_client_entrants' => 100, 'overall_completes' => 30, 'total_remaining' => 40,
            'survey_quota_calc_type' => 'completes', 'survey_group_ids' => [7001],
            'survey_qualifications' => [['question_id' => 43, 'logical_operator' => 'OR', 'precodes' => ['2']]],
            'survey_quotas' => [['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 40, 'questions' => null]],
        ], $extra);
    }

    private function seedPanel(array $surveys = null, int $women = 5)
    {
        (new OpportunityStore())->store($surveys ?: [$this->survey(101)], time());
        for ($i = 1; $i <= $women; $i++) {
            DB::table('t_user_info')->insert(['user_id' => 'DONNA' . $i, 'gender' => 2, 'province_id' => 79,
                'birth_date' => now()->subYears(30)->toDateString(), 'email' => 'donna' . $i . '@example.test']);
        }
        DB::table('t_user_info')->insert(['user_id' => 'UOMO1', 'gender' => 1, 'province_id' => 79, 'birth_date' => now()->subYears(30)->toDateString()]);
    }

    private function asUser()
    {
        return $this->withSession(['user' => (object) ['id' => 7, 'name' => 'Operatore']]);
    }

    private function simulate(array $body = ['modalita' => 'auto'])
    {
        return $this->asUser()->postJson('/cintExchange/opportunita/simula', $body)->assertOk();
    }

    private function prepare(string $fingerprint, array $body = ['modalita' => 'auto'])
    {
        return $this->asUser()->postJson('/cintExchange/campioni/prepara', $body + ['impronta' => $fingerprint]);
    }

    private function counts(): array
    {
        return [DB::table('cint_sample_batches')->count(), DB::table('cint_sample_batch_surveys')->count(), DB::table('cint_exchange_invites')->count(), DB::table('cint_survey_groups')->count()];
    }

    // ------------------------------------------------------------------ test

    public function test_creazione_con_snapshot_degli_incentivi_e_senza_duplicati()
    {
        $this->seedPanel();
        $sim = $this->simulate();
        $this->assertTrue($sim->json('summary.can_prepare'));
        $this->assertStringContainsString('Prepara campione', $sim->json('html'));
        $this->assertSame(5, $sim->json('summary.users.assigned'));

        $r = $this->prepare($sim->json('summary.fingerprint'))->assertStatus(201);
        $this->assertStringContainsString('Campione #', $r->json('html'));
        $batch = DB::table('cint_sample_batches')->first();
        $this->assertSame(CintSampleBatchService::PREPARED, (int) $batch->status);
        $this->assertSame(5, (int) $batch->invites_count);
        $this->assertSame(1, (int) $batch->surveys_count);
        $this->assertSame(7, (int) $batch->created_by);
        $this->assertSame(4, (int) $batch->interval_hours);
        $this->assertSame(2, (int) $batch->max_invites_24h);
        $minutes = (strtotime($batch->expires_at) - strtotime($batch->created_at)) / 60;
        $this->assertEqualsWithDelta(60, $minutes, 1);
        // convenzione UTC: created_at segue l'orologio UTC, non NOW() della sessione MySQL (in locale ora italiana)
        $this->assertEqualsWithDelta(time(), CintClock::timestamp($batch->created_at), 30);
        // all'operatore la scadenza si mostra in ora italiana
        $this->assertStringContainsString('scade alle ' . CintClock::display($batch->expires_at, 'H:i'), $r->json('html'));
        $list = $this->asUser()->getJson('/cintExchange/campioni')->assertOk();
        $this->assertStringContainsString(CintClock::display($batch->created_at, 'd/m/Y H:i'), $list->json('html'));

        $snap = DB::table('cint_sample_batch_surveys')->first();
        $this->assertSame(['101', '1.500000000', '0.450000000', 'EUR', '10.00', '0.300000', '1.000000', '25.00', 370],
            [(string) $snap->survey_id, $snap->revenue_per_interview, $snap->revenue_per_click, $snap->currency_code, $snap->length_of_interview,
             $snap->conversion, $snap->eur_exchange_rate, $snap->incentive_percent, (int) $snap->incentive_bytes]);
        $this->assertSame([['survey_group_id' => 7001, 'survey_id' => 101]], array_map(function ($g) { return ['survey_group_id' => (int) $g->survey_group_id, 'survey_id' => (int) $g->survey_id]; }, DB::table('cint_survey_groups')->get()->all()));

        $invites = DB::table('cint_exchange_invites')->get();
        $this->assertCount(5, $invites);
        $this->assertSame(5, $invites->pluck('user_id')->unique()->count(), 'nessuna assegnazione duplicata');
        $this->assertNull($invites->whereNotNull('sent_at')->first(), 'sent_at sempre NULL');
        $this->assertNotContains('UOMO1', $invites->pluck('user_id')->all());
        // nessun dato anagrafico duplicato: solo chiavi e date
        $this->assertSame(['id', 'batch_id', 'survey_id', 'user_id', 'created_at', 'sent_at', 'outcome', 'outcome_at',
            'credit_status', 'credit_started_at', 'credited_at', 'history_id'], array_keys((array) $invites->first()));
        $this->assertSame([0], $invites->pluck('credit_status')->map(function ($v) { return (int) $v; })->unique()->values()->all(), 'nessun accredito alla preparazione');
        $this->assertStringNotContainsString('DONNA', $r->getContent(), 'nessun UID nella risposta');
    }

    public function test_iscritti_gia_riservati_esclusi_dai_campioni_successivi()
    {
        $this->seedPanel([$this->survey(101), $this->survey(102, ['survey_group_ids' => []])]);
        $first = $this->simulate();
        $this->prepare($first->json('summary.fingerprint'))->assertStatus(201);
        $this->assertSame(5, DB::table('cint_exchange_invites')->count(), 'ognuno su una sola opportunita\'');

        // nuova simulazione: le 5 donne sono prenotate, nessun altro iscritto compatibile
        $again = $this->simulate();
        $this->assertSame(0, $again->json('summary.users.assigned'));
        $this->assertFalse($again->json('summary.can_prepare'));
        $this->assertStringContainsString('Nessuna assegnazione valida', $again->json('html'));
        $this->prepare($again->json('summary.fingerprint'))->assertStatus(422);
        $this->assertSame(1, DB::table('cint_sample_batches')->count());
    }

    public function test_simulazione_obsoleta_richiede_nuova_conferma()
    {
        $this->seedPanel();
        $old = $this->simulate()->json('summary.fingerprint');

        // dopo la simulazione arriva un nuovo iscritto compatibile: il campione sarebbe diverso
        DB::table('t_user_info')->insert(['user_id' => 'DONNA9', 'gender' => 2, 'province_id' => 79, 'birth_date' => now()->subYears(40)->toDateString()]);
        $stale = $this->prepare($old)->assertStatus(409);
        $this->assertStringContainsString('Simulazione aggiornata', $stale->json('html'));
        $this->assertSame(6, $stale->json('summary.users.assigned'));
        $this->assertNotSame($old, $stale->json('summary.fingerprint'));
        $this->assertSame([0, 0, 0, 0], $this->counts(), 'nessun salvataggio silenzioso');

        // cambio delle impostazioni economiche: anche questo invalida l'impronta
        $fresh = $stale->json('summary.fingerprint');
        config(['cint_exchange.incentive.percent' => '20']);
        $this->prepare($fresh)->assertStatus(409);

        config(['cint_exchange.incentive.percent' => '25']);
        $this->prepare($fresh)->assertStatus(201);
        $this->assertSame(6, DB::table('cint_exchange_invites')->count());
    }

    public function test_preparazione_concorrente_bloccata()
    {
        $this->seedPanel();
        $fp = $this->simulate()->json('summary.fingerprint');

        // un'altra sessione MySQL sta preparando un campione
        $other = DB::connection('cintx_batch_other');
        $this->assertSame(1, (int) $other->selectOne('SELECT GET_LOCK(?, 0) AS l', [CintSampleBatchService::LOCK])->l);
        $this->prepare($fp)->assertStatus(423)->assertJsonPath('message', 'Un altro campione è in preparazione: riprova tra qualche secondo.');
        $this->assertSame([0, 0, 0, 0], $this->counts());
        $other->selectOne('SELECT RELEASE_LOCK(?) AS l', [CintSampleBatchService::LOCK]);

        $this->prepare($fp)->assertStatus(201);
        // il lock viene rilasciato anche dopo il successo
        $this->assertSame(1, (int) $other->selectOne('SELECT GET_LOCK(?, 0) AS l', [CintSampleBatchService::LOCK])->l);
        $other->selectOne('SELECT RELEASE_LOCK(?) AS l', [CintSampleBatchService::LOCK]);
    }

    public function test_rollback_completo_in_caso_di_errore()
    {
        $this->seedPanel();
        $fp = $this->simulate()->json('summary.fingerprint');

        // riga incoerente invisibile alle esclusioni (campione inviato ma sent_at NULL) che occupa il vincolo UNIQUE
        $ghost = DB::table('cint_sample_batches')->insertGetId(['status' => CintSampleBatchService::SENT, 'expires_at' => now(), 'created_at' => now()]);
        DB::table('cint_exchange_invites')->insert(['batch_id' => $ghost, 'survey_id' => 101, 'user_id' => 'DONNA3', 'created_at' => now()]);
        $before = $this->counts();

        $this->prepare($fp)->assertStatus(500)->assertJsonPath('message', 'Preparazione non riuscita: nessun dato salvato. Riprova; se il problema persiste verifica il log del CMS.');
        $this->assertSame($before, $this->counts(), 'campione, snapshot, gruppi e inviti annullati insieme');
        $this->assertSame(1, (int) DB::selectOne('SELECT GET_LOCK(?, 0) AS l', [CintSampleBatchService::LOCK])->l, 'lock rilasciato dopo l\'errore');
        DB::selectOne('SELECT RELEASE_LOCK(?) AS l', [CintSampleBatchService::LOCK]);
    }

    public function test_annullamento_libera_le_prenotazioni_e_conserva_lo_storico()
    {
        $this->seedPanel();
        $this->prepare($this->simulate()->json('summary.fingerprint'))->assertStatus(201);
        $id = (int) DB::table('cint_sample_batches')->value('id');

        $list = $this->asUser()->getJson('/cintExchange/campioni')->assertOk()->json('html');
        $this->assertStringContainsString('#' . $id, $list);
        $this->assertStringContainsString('Preparato', $list);
        $this->assertStringContainsString('data-cxb-cancel="' . $id . '"', $list);
        $detail = $this->asUser()->getJson('/cintExchange/campioni/' . $id)->assertOk()->json('html');
        $this->assertStringContainsString('370 Bytes', $detail);
        $this->assertStringNotContainsString('DONNA', $detail);

        $this->asUser()->postJson('/cintExchange/campioni/' . $id . '/annulla')->assertOk()->assertJsonPath('released', 5);
        $batch = DB::table('cint_sample_batches')->find($id);
        $this->assertSame(CintSampleBatchService::CANCELLED, (int) $batch->status);
        $this->assertNotNull($batch->closed_at);
        $this->assertSame(0, DB::table('cint_exchange_invites')->count());
        $this->assertSame(1, DB::table('cint_sample_batch_surveys')->count(), 'snapshot conservato');
        $this->assertSame(1, DB::table('cint_survey_groups')->count(), 'storico survey group conservato');
        $this->asUser()->postJson('/cintExchange/campioni/' . $id . '/annulla')->assertStatus(422);
        $this->asUser()->postJson('/cintExchange/campioni/999/annulla')->assertStatus(404);

        // gli iscritti liberati tornano disponibili
        $this->assertSame(5, $this->simulate()->json('summary.users.assigned'));
    }

    public function test_scadenza_con_pulizia_lazy()
    {
        $this->seedPanel();
        $this->prepare($this->simulate()->json('summary.fingerprint'))->assertStatus(201);
        $id = (int) DB::table('cint_sample_batches')->value('id');
        DB::table('cint_sample_batches')->where('id', $id)->update(['expires_at' => now()->subMinute()]);

        // una prenotazione scaduta non blocca gli iscritti nemmeno prima della pulizia
        $sim = $this->simulate();
        $this->assertSame(5, $sim->json('summary.users.assigned'));
        $this->assertSame(5, DB::table('cint_exchange_invites')->count(), 'la simulazione non scrive');

        // la pulizia avviene nelle operazioni pertinenti (qui l'elenco dei campioni)
        $this->assertStringContainsString('Scaduto', $this->asUser()->getJson('/cintExchange/campioni')->json('html'));
        $this->assertSame(CintSampleBatchService::EXPIRED, (int) DB::table('cint_sample_batches')->where('id', $id)->value('status'));
        $this->assertSame(0, DB::table('cint_exchange_invites')->count());
        $this->asUser()->postJson('/cintExchange/campioni/' . $id . '/annulla')->assertStatus(422);

        // nuova preparazione possibile sugli stessi iscritti (vincoli UNIQUE liberati)
        $this->prepare($sim->json('summary.fingerprint'))->assertStatus(201);
        $this->assertSame(5, DB::table('cint_exchange_invites')->count());
    }

    public function test_autenticazione_csrf_e_richieste_non_valide()
    {
        $this->seedPanel();
        $this->postJson('/cintExchange/campioni/prepara', ['modalita' => 'auto', 'impronta' => str_repeat('a', 40)])->assertStatus(302);
        $this->getJson('/cintExchange/campioni')->assertStatus(302);
        $this->postJson('/cintExchange/campioni/1/annulla')->assertStatus(302);
        $this->asUser()->get('/cintExchange/campioni/prepara')->assertStatus(405);

        foreach (['cintExchange.campioni.prepara' => 'throttle:6,1', 'cintExchange.campioni.annulla' => 'throttle:20,1'] as $name => $throttle) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertSame(['POST'], $route->methods());
            $this->assertContains('web', $route->gatherMiddleware(), 'gruppo web: sessione e CSRF');
            $this->assertContains($throttle, $route->gatherMiddleware());
        }

        $this->asUser()->postJson('/cintExchange/campioni/prepara', ['modalita' => 'auto', 'impronta' => 'non-valida'])->assertStatus(422);
        $this->asUser()->postJson('/cintExchange/campioni/prepara', ['modalita' => 'selezione', 'ids' => [], 'impronta' => str_repeat('a', 40)])->assertStatus(422);
        $this->assertSame([0, 0, 0, 0], $this->counts());
    }

    public function test_preparazione_impedita_senza_tabelle()
    {
        $this->seedPanel();
        $fp = $this->simulate()->json('summary.fingerprint');
        (new \CreateCintSampleTables())->down();

        $sim = $this->simulate();
        $this->assertFalse($sim->json('summary.can_prepare'));
        $this->assertStringContainsString('le tabelle dei campioni non sono ancora state create', $sim->json('html'));
        $this->prepare($fp)->assertStatus(422)->assertJsonPath('message', 'Le tabelle dei campioni non esistono: eseguire prima lo SQL cint_sample_tables.');
        $this->assertStringContainsString('non sono ancora state create', $this->asUser()->getJson('/cintExchange/campioni')->json('html'));
    }
}
