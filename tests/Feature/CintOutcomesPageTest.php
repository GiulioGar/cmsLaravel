<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintInviteIdentity;
use App\Services\CintExchange\CintRespondentOutcomeStore;
use App\Services\CintExchange\OpportunityStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Cint Exchange - Esiti e verifiche: pagina, filtri, contatori, dettaglio e verifiche scadute su uno schema usa e getta. */
class CintOutcomesPageTest extends TestCase
{
    const SCHEMA = 'cms_cintx_outcomes_page_test';
    const PID_KEY = 'pid-key-di-prova-0123456789abcdef';
    const DATA = '/cintExchange/esiti/dati?';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'cint_exchange.pid_key' => self::PID_KEY, 'cache.default' => 'array',
            'logging.channels.cint_exchange' => ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class]]);
        URL::forceRootUrl('http://localhost');
        Cache::flush();
        Http::fake(function () {
            return Http::response('nessuna chiamata prevista', 599);
        });
        $base = config('database.connections.mysql');
        try {
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
            DB::connection('mysql')->statement('CREATE DATABASE `' . self::SCHEMA . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }
        config(['database.connections.cintx_page' => array_merge($base, ['database' => self::SCHEMA]), 'database.default' => 'cintx_page']);
        DB::purge('cintx_page');
        foreach (['2026_12_10_000001_create_cint_exchange_surveys_table' => 'CreateCintExchangeSurveysTable',
            '2026_12_16_000001_create_cint_sample_tables' => 'CreateCintSampleTables',
            '2026_12_17_000002_add_credit_columns_to_cint_exchange_invites' => 'AddCreditColumnsToCintExchangeInvites'] as $file => $class) {
            require_once base_path("database/migrations/$file.php");
            (new $class())->up();
        }
        DB::statement('CREATE TABLE t_users (id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL, password VARCHAR(50) NOT NULL, roles VARCHAR(255) NULL)');
        DB::table('t_users')->insert([['id' => 1, 'name' => 'mario <b>', 'password' => '', 'roles' => 'admin'], ['id' => 2, 'name' => 'lucia', 'password' => '', 'roles' => 'editor'],
            ['id' => 3, 'name' => 'nessuno', 'password' => '', 'roles' => null], ['id' => 4, 'name' => 'multi', 'password' => '', 'roles' => 'crm, Admin']]);
        $sql = file_get_contents(base_path('docs/sql/cint_exchange_respondent_outcomes.sql'));
        $this->assertSame(2, preg_match_all('/^CREATE TABLE `millebytesdb`\..*?^  COMMENT=[^;]*;/ms', $sql, $m));
        foreach ($m[0] as $create) {
            DB::unprepared(str_replace('`millebytesdb`', '`' . self::SCHEMA . '`', $create));
        }
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('cintx_page');
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
        } catch (\Throwable $e) {
            // schema mai creato
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ supporto

    private function invite(string $userId, int $surveyId, array $attrs = [], int $bytes = 370): string
    {
        $now = CintClock::sql();
        $batchId = DB::table('cint_sample_batches')->insertGetId(['status' => 3, 'expires_at' => $now, 'created_at' => $now, 'sent_at' => $now]);
        DB::table('cint_sample_batch_surveys')->insert(['batch_id' => $batchId, 'survey_id' => $surveyId, 'revenue_per_interview' => 1.5,
            'currency_code' => 'USD', 'eur_exchange_rate' => 0.9, 'incentive_percent' => 25, 'incentive_bytes' => $bytes]);

        return (string) DB::table('cint_exchange_invites')->insertGetId($attrs + ['batch_id' => $batchId, 'survey_id' => $surveyId,
            'user_id' => $userId, 'created_at' => $now, 'sent_at' => $now]);
    }

    private function message(string $rid, string $inviteId, string $userId, int $surveyId, array $over = []): array
    {
        $m = json_decode(file_get_contents(base_path('tests/cintExchange/respondent_outcomes/respondent_v2.json')), true);

        return array_merge($m, ['respondent_id' => $rid, 'panelist_id' => (new CintInviteIdentity())->pid($userId),
            'session_id' => CintInviteIdentity::mid($inviteId), 'survey_id' => $surveyId], $over);
    }

    private function store(array $messages, int $now = null): void
    {
        $r = (new CintRespondentOutcomeStore())->storeBody(json_encode($messages), $now);
        $this->assertTrue($r['ok']);
        $this->assertSame(0, $r['invalid']);
    }

    private function credited(): array
    {
        return ['outcome' => 2, 'outcome_at' => CintClock::sql(), 'credit_status' => 2, 'credited_at' => CintClock::sql()];
    }

    /** Un caso per situazione: accreditata, completa in attesa, conflitto, riconciliazione negativa, non identificata. */
    private function scenario(int $now = null): void
    {
        (new OpportunityStore())->store([['survey_id' => 501, 'survey_name' => 'Bevande <b>', 'account_name' => 'Cliente A', 'is_live' => true]], time());
        $a = $this->invite('UA', 501, $this->credited());
        $b = $this->invite('UB', 502);
        $c = $this->invite('UC', 503, ['outcome' => 3, 'outcome_at' => CintClock::sql()]);
        $d = $this->invite('UD', 504, $this->credited(), 130);
        $e = $this->invite('UE', 505);
        $this->store([
            $this->message('SESS-A', $a, 'UA', 501),
            $this->message('SESS-B', $b, 'UB', 502),
            $this->message('SESS-C', $c, 'UC', 503, ['client_status' => 20]),
            $this->message('SESS-D', $d, 'UD', 504),
            $this->message('SESS-D', $d, 'UD', 504, ['client_status' => 26, 'last_date' => '2026-12-20T10:00:00Z', 'reconciliation_reason_description' => 'Speeder <i>']),
            $this->message('SESS-E', $e, 'ALTRO', 505, ['client_status' => 20]),
        ], $now);
    }

    private function asUser()
    {
        return $this->withSession(['user' => (object) ['id' => 1, 'name' => 'Test']]);
    }

    private function data(array $query)
    {
        return $this->asUser()->getJson(self::DATA . http_build_query($query))->assertOk();
    }

    /** Sessioni (o casi) nell'ordine mostrato. */
    private function sessions(array $query): array
    {
        preg_match_all('/<td class="cxe-session">(\S+)/', $this->data($query)['html'], $m);

        return $m[1];
    }

    private function cases(array $query): array
    {
        preg_match_all('/title="Sessione (\S+)">#\d+/', $this->data($query + ['scheda' => 'verifiche'])['html'], $m);

        return $m[1];
    }

    // ------------------------------------------------------------------ accesso

    public function test_rotte_protette_e_sola_lettura_tranne_le_scadute()
    {
        foreach (['cintExchange.esiti' => 'GET', 'cintExchange.esiti.dati' => 'GET', 'cintExchange.esiti.comunicazioni' => 'GET', 'cintExchange.esiti.scadute' => 'POST', 'cintExchange.esiti.chiudi' => 'POST', 'cintExchange.esiti.accredita' => 'POST'] as $name => $method) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertContains('auth.custom', $route->gatherMiddleware(), $name);
            $this->assertContains('web', $route->gatherMiddleware(), $name . ' (CSRF)');
            $this->assertSame($method, $route->methods()[0], $name);
        }
        $this->get('/cintExchange/esiti')->assertRedirect(route('login'));
        $this->getJson(self::DATA)->assertStatus(302);
        $this->post('/cintExchange/esiti/scadute')->assertStatus(302);
        $this->post('/cintExchange/esiti/verifiche/1/chiudi')->assertRedirect(route('login'));
    }

    public function test_pagina_con_schede_e_filtri_dall_indirizzo()
    {
        $this->asUser()->get('/cintExchange/esiti')->assertOk()
            ->assertSee('Esiti e verifiche')->assertSee('Verifiche manuali')->assertSee('js/cintExchangeEsiti.js', false)
            ->assertSee('data-tab="esiti"', false);
        $html = $this->asUser()->get('/cintExchange/esiti?scheda=verifiche&tipo=credit_review&stato=chiusi&page=3&q=' . urlencode('"><script>'))
            ->assertOk()->assertSee('data-tab="verifiche"', false)->assertSee('data-page="3"', false)->getContent();
        $this->assertStringContainsString('<option value="credit_review" selected>', $html);
        $this->assertStringContainsString('<option value="chiusi" selected>', $html);
        $this->assertStringNotContainsString('"><script>"', $html);
        // la voce compare nella navigazione delle altre pagine Cint
        $this->asUser()->get('/cintExchange')->assertOk()->assertSee(route('cintExchange.esiti'), false);
    }

    // ------------------------------------------------------------------ scheda Esiti

    public function test_esiti_colonne_e_uid_solo_se_certo()
    {
        $this->scenario();
        $html = $this->data([])['html'];
        $rows = [];
        foreach (array_slice(preg_split('/<tr data-cxe-row/', $html), 1) as $row) {
            preg_match('/<td class="cxe-session">(\S+)/', $row, $m);
            $rows[$m[1]] = $row;
        }
        $this->assertCount(5, $rows);
        $this->assertStringContainsString(route('user.profile', 'UA'), $rows['SESS-A']);
        $this->assertStringContainsString('<strong>370</strong>', $rows['SESS-A']);
        $this->assertStringContainsString('Cliente A · Bevande &lt;b&gt;', $rows['SESS-A']);
        $this->assertStringContainsString('non registrato', $rows['SESS-B']);
        $this->assertStringContainsString('Screenout', $rows['SESS-C']);
        $this->assertStringContainsString('Quota piena', $rows['SESS-C']);
        $this->assertStringContainsString('Esclusa per qualità', $rows['SESS-D']);
        $this->assertStringContainsString('<strong>130</strong>', $rows['SESS-D'], 'nessuno storno: Bytes ancora accreditati');
        $this->assertStringContainsString('non identificato', $rows['SESS-E']);
        $this->assertStringNotContainsString('UE', strip_tags($rows['SESS-E']), 'invito dichiarato dal MID non mostrato');
    }

    public function test_esiti_filtri()
    {
        $this->scenario();
        $sorted = function (array $query) {
            $s = $this->sessions($query);
            sort($s);

            return $s;
        };
        $cases = [
            [['esito_cint' => 'complete'], ['SESS-A', 'SESS-B']],
            [['esito_cint' => 'quality_termination'], ['SESS-D']],
            [['esito_mb' => 'nessuno'], ['SESS-B']],
            [['esito_mb' => '2'], ['SESS-A', 'SESS-D']],
            [['accredito' => 'accreditati'], ['SESS-A', 'SESS-D']],
            [['accredito' => 'non_accreditati'], ['SESS-B', 'SESS-C']],
            [['identificazione' => 'incerta'], ['SESS-E']],
            [['identificazione' => 'certa'], ['SESS-A', 'SESS-B', 'SESS-C', 'SESS-D']],
            [['q' => 'UB'], ['SESS-B']],
            [['q' => 'UE'], []],                       // UID solo dichiarato: non trovabile
            [['q' => '503'], ['SESS-C']],
            [['q' => 'SESS-'], ['SESS-A', 'SESS-B', 'SESS-C', 'SESS-D', 'SESS-E']],
            [['q' => '%'], []],
            [['q' => 'perché'], []],                   // nessun errore di collation
            [['esito_cint' => 'inventato', 'esito_mb' => '99'], ['SESS-A', 'SESS-B', 'SESS-C', 'SESS-D', 'SESS-E']],
            [['q' => 'UA', 'esito_cint' => 'screenout'], []],
        ];
        foreach ($cases as list($query, $expected)) {
            $this->assertSame($expected, $sorted($query), json_encode($query));
        }
        $this->data(['q' => ['x'], 'dal' => ['x'], 'page' => ['x'], 'per_pagina' => ['x'], 'esito_cint' => ['x']]);
    }

    public function test_date_in_ora_italiana_ordine_e_paginazione_sul_server()
    {
        $id = $this->invite('U1', 501);
        // 22:30 UTC del 14 dicembre = 23:30 in Italia; 23:30 UTC = 00:30 del 15 dicembre
        $this->store([$this->message('GIORNO-14', $id, 'U1', 501)], gmmktime(22, 30, 0, 12, 14, 2026));
        $this->store([$this->message('GIORNO-15', $id, 'U1', 501)], gmmktime(23, 30, 0, 12, 14, 2026));
        $this->assertSame(['GIORNO-15'], $this->sessions(['dal' => '2026-12-15']));
        $this->assertSame(['GIORNO-14'], $this->sessions(['al' => '2026-12-14']));
        $this->assertSame(['GIORNO-15', 'GIORNO-14'], $this->sessions(['dal' => '2026-12-14', 'al' => '2026-12-15']));
        $this->assertSame(['GIORNO-14', 'GIORNO-15'], $this->sessions(['dir' => 'asc']));
        $this->assertCount(2, $this->sessions(['dal' => '2026-02-31', 'al' => 'x']), 'date non valide ignorate');

        $many = [];
        for ($i = 0; $i < 60; $i++) {
            $many[] = $this->message(sprintf('P-%02d', $i), $id, 'U1', 501);
        }
        $this->store($many);
        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $r = $this->data(['page' => $page, 'q' => 'P-']);
            $this->assertSame([60, $page], [$r['total'], $r['page']]);
            $seen = array_merge($seen, $this->sessions(['page' => $page, 'q' => 'P-']));
        }
        $this->assertCount(60, array_unique($seen), 'nessuna riga ripetuta o persa con date uguali');
        $this->assertStringContainsString('51–60 di 60', $r['html']);
        $this->assertSame(3, $this->data(['page' => 99, 'q' => 'P-'])['page']);
        $this->assertCount(50, $this->sessions(['per_pagina' => 50]));
        $this->assertCount(25, $this->sessions(['per_pagina' => 7]));
    }

    public function test_contatori_indipendenti_dai_filtri_e_bytes_per_invito()
    {
        $this->scenario();
        // seconda sessione dello stesso invito accreditato: i Bytes non si contano due volte
        $a = (string) DB::table('cint_exchange_invites')->where('user_id', 'UA')->value('id');
        $this->store([$this->message('SESS-A2', $a, 'UA', 501)]);

        $c = $this->data(['q' => 'nulla'])['counters'];
        $this->assertSame(['sessions' => 6, 'identified' => 5, 'completes' => 3, 'credited' => 2, 'bytes' => 500, 'open' => 2, 'scheduled' => 1],
            array_diff_key($c, ['types' => 1]));
        $this->assertSame(['complete_review' => 1, 'credit_review' => 0, 'reversal_review' => 1, 'outcome_conflict' => 1, 'order_review' => 0], $c['types']);
    }

    // ------------------------------------------------------------------ scheda Verifiche

    public function test_verifiche_pendenti_filtri_e_stati()
    {
        $this->scenario();
        $this->assertEqualsCanonicalizing(['SESS-B', 'SESS-C', 'SESS-D'], $this->cases([]));
        $this->assertEqualsCanonicalizing(['SESS-C', 'SESS-D'], $this->cases(['stato' => 'da_verificare']));
        $this->assertSame(['SESS-B'], $this->cases(['stato' => 'in_attesa']));
        $this->assertSame(['SESS-C'], $this->cases(['tipo' => 'outcome_conflict']));
        $this->assertSame(['SESS-D'], $this->cases(['q' => 'UD']));
        $this->assertSame([], $this->cases(['stato' => 'chiusi']));
        $html = $this->data(['scheda' => 'verifiche'])['html'];
        foreach (['Riconciliazione negativa', 'Esiti discordanti', 'Completa non accreditata', 'Motivo Cint: Speeder &lt;i&gt;'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_scadute_elaborate_solo_dalla_chiamata_dedicata()
    {
        $this->scenario(time() - 700);
        $credited = DB::table('cint_exchange_invites')->where('user_id', 'UB');
        $second = $this->invite('UF', 506);
        $this->store([$this->message('SESS-F', $second, 'UF', 506)], time() - 700);
        $credited->update($this->credited());                 // il redirect ha accreditato durante l'attesa
        $invites = DB::table('cint_exchange_invites')->orderBy('id')->get()->all();

        $this->asUser()->get('/cintExchange/esiti')->assertOk();
        $this->assertSame(2, $this->data(['scheda' => 'verifiche'])['counters']['scheduled'], 'pagina e dati non scrivono');

        $this->asUser()->postJson('/cintExchange/esiti/scadute')->assertOk()
            ->assertExactJson(['checked' => 2, 'opened' => 1, 'closed' => 1, 'failed' => 0, 'more' => false]);
        $this->asUser()->postJson('/cintExchange/esiti/scadute')->assertOk()->assertJson(['checked' => 0]);

        $this->assertSame(['SESS-B'], $this->cases(['stato' => 'chiusi']));
        $this->assertContains('SESS-F', $this->cases(['stato' => 'da_verificare']));
        $this->assertSame(0, $this->data([])['counters']['scheduled']);
        $this->assertEquals($invites, DB::table('cint_exchange_invites')->orderBy('id')->get()->all(), 'nessun accredito, storno o esito');
    }

    // ------------------------------------------------------------------ chiusura manuale

    private function closeAs($userId, int $eventId, array $body)
    {
        // come nel login del CMS: in sessione c'e' l'ID
        return $this->withSession(['user' => $userId])->postJson("/cintExchange/esiti/verifiche/$eventId/chiudi", $body);
    }

    private function caseId(string $rid): int
    {
        return (int) DB::table('cint_exchange_outcome_events')->where('respondent_id', $rid)->where('review_status', '<>', 0)->max('id');
    }

    public function test_chiusura_solo_per_i_ruoli_autorizzati()
    {
        $this->scenario();
        $id = $this->caseId('SESS-D');
        $body = ['motivazione' => 'other', 'nota' => 'x'];
        $before = DB::table('cint_exchange_outcome_events')->get()->all();
        foreach ([2, 3, 99, 0, 'admin'] as $user) {
            $this->closeAs($user, $id, $body)->assertForbidden();
        }
        config(['cint_exchange.review_close_roles' => '']);
        $this->closeAs(1, $id, $body)->assertForbidden();
        config(['cint_exchange.review_close_roles' => 'admin']);
        $this->assertEquals($before, DB::table('cint_exchange_outcome_events')->get()->all());

        // interfaccia: comandi assenti senza autorizzazione
        $list = self::DATA . 'scheda=verifiche';
        $detail = "/cintExchange/esiti/comunicazioni/$id";
        $this->withSession(['user' => 2]);
        $this->assertStringNotContainsString('data-cxe-close', $this->getJson($list)['html']);
        $this->assertStringNotContainsString('data-cxe-review-form', $this->getJson($detail)['html']);
        $this->withSession(['user' => 1]);
        $this->assertSame(2, substr_count($this->getJson($list)['html'], 'data-cxe-close '), 'solo i casi da verificare, non quello in attesa');
        $this->assertStringContainsString("data-cxe-review-form=\"$id\"", $this->getJson($detail)['html']);

        // ruolo riletto a ogni richiesta, non dalla sessione
        DB::table('t_users')->where('id', 1)->update(['roles' => 'editor']);
        $this->closeAs(1, $id, $body)->assertForbidden();
        $this->closeAs(4, $id, $body)->assertOk();
    }

    public function test_chiusura_registrata_e_mostrata()
    {
        $this->scenario();
        $id = $this->caseId('SESS-D');
        $invites = DB::table('cint_exchange_invites')->orderBy('id')->get()->all();
        $events = DB::table('cint_exchange_outcome_events')->count();

        foreach ([[], ['motivazione' => 'other'], ['motivazione' => 'other', 'nota' => '   '], ['motivazione' => 'inventata', 'nota' => 'x'], ['motivazione' => 'redirect_credited', 'nota' => 'x'],
            ['motivazione' => ['other'], 'nota' => 'x'], ['motivazione' => 'other', 'nota' => ['x']], ['motivazione' => 'other', 'nota' => str_repeat('a', 1001)]] as $bad) {
            $this->closeAs(1, $id, $bad)->assertStatus(422)->assertJsonStructure(['message']);
        }
        $this->closeAs(1, $this->caseId('SESS-B'), ['motivazione' => 'other', 'nota' => 'x'])->assertStatus(409);   // in attesa del redirect
        $this->closeAs(1, (int) DB::table('cint_exchange_outcome_events')->where('review_status', 0)->value('id'), ['motivazione' => 'other', 'nota' => 'x'])->assertNotFound();
        $this->closeAs(1, 999999, ['motivazione' => 'other', 'nota' => 'x'])->assertNotFound();
        $this->closeAs(1, $this->caseId('SESS-C'), ['motivazione' => 'credit_already_done', 'nota' => 'x'])->assertStatus(422);
        $option = '~value="credit_already_done"\s+disabled~';
        $this->assertMatchesRegularExpression($option, $this->getJson('/cintExchange/esiti/comunicazioni/' . $this->caseId('SESS-C'))['html']);
        $this->assertDoesNotMatchRegularExpression($option, $this->getJson("/cintExchange/esiti/comunicazioni/$id")['html']);
        $this->assertSame(2, $this->data([])['counters']['open']);

        $this->closeAs(1, $id, ['motivazione' => 'credit_not_due', 'nota' => 'Verificato <script>'])->assertOk();
        $this->closeAs(4, $id, ['motivazione' => 'other', 'nota' => 'seconda'])->assertStatus(409);

        $row = DB::table('cint_exchange_outcome_events')->where('id', $id)->first();
        $this->assertSame([3, 1, 'credit_not_due', 'Verificato <script>'], [(int) $row->review_status, (int) $row->reviewed_by, $row->review_resolution, $row->review_note]);
        $this->assertEqualsWithDelta(time(), strtotime($row->reviewed_at . ' UTC'), 30);
        $this->assertSame(0, (int) DB::table('cint_exchange_sessions')->where('respondent_id', 'SESS-D')->value('unresolved_review_count'));
        $this->assertSame(1, $this->data([])['counters']['open']);
        $this->assertSame($events, DB::table('cint_exchange_outcome_events')->count());
        $this->assertEquals($invites, DB::table('cint_exchange_invites')->orderBy('id')->get()->all(), 'nessun accredito o storno');

        $this->assertSame(['SESS-D'], $this->cases(['stato' => 'chiusi']));
        $list = $this->data(['scheda' => 'verifiche', 'stato' => 'chiusi'])['html'];
        $detail = $this->asUser()->getJson("/cintExchange/esiti/comunicazioni/$id")['html'];
        foreach ([$list, $detail] as $html) {
            $this->assertStringContainsString('Accredito non dovuto', $html);
            $this->assertStringContainsString('mario &lt;b&gt;', $html);
        }
        $this->assertStringContainsString('Verificato &lt;script&gt;', $detail);
        $this->assertStringNotContainsString('data-cxe-review-form', $detail);
    }

    // ------------------------------------------------------------------ dettaglio ed errori

    public function test_dettaglio_delle_comunicazioni()
    {
        $this->scenario();
        $d = (string) DB::table('cint_exchange_invites')->where('user_id', 'UD')->value('id');
        $this->store([$this->message('SESS-D', $d, 'UD', 504)]);   // retry
        $ids = DB::table('cint_exchange_outcome_events')->where('respondent_id', 'SESS-D')->orderBy('id')->pluck('id');
        $html = $this->asUser()->getJson('/cintExchange/esiti/comunicazioni/' . $ids[1])->assertOk()['html'];

        $this->assertSame(2, substr_count($html, '<li class="cxe-event'));
        $this->assertSame(1, substr_count($html, 'is-case'));
        foreach (['SESS-D', 'UD', 'Rettifica negativa', 'Motivo Cint: Speeder &lt;i&gt;', 'ricevuta 2 volte', "Caso #{$ids[1]}: Riconciliazione negativa", 'Invito inviato'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach ([(new CintInviteIdentity())->pid('UD'), CintInviteIdentity::mid($d)] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
        $this->asUser()->getJson('/cintExchange/esiti/comunicazioni/999999')->assertNotFound();
    }

    public function test_rettifica_non_identificata_associazione_storica_separata()
    {
        $id = $this->invite('MB777', 86470326, ['outcome' => 2, 'credit_status' => 2, 'credited_at' => CintClock::sql()]);
        $anonymous = ['panelist_id' => '', 'session_id' => ''];
        $this->store([$this->message('S-STORICO', $id, 'MB777', 86470326)]);
        $this->store([$this->message('S-STORICO', $id, 'MB777', 86470326, $anonymous + ['client_status' => 26])]);
        $case = $this->caseId('S-STORICO');
        $this->asUser();

        $list = $this->data(['scheda' => 'verifiche', 'q' => 'S-STORICO'])['html'];
        $this->assertStringContainsString('la sessione era associata a un invito accreditato', $list);
        $this->assertStringContainsString('non identificato', $list);
        $this->assertStringNotContainsString('MB777', $list);

        $detail = "/cintExchange/esiti/comunicazioni/$case";
        $html = $this->getJson($detail)->assertOk()['html'];
        $this->assertStringContainsString('Associazione precedente', $html);
        $this->assertStringContainsString("invito #$id", $html);
        $this->assertStringContainsString('la rettifica non identifica l&#039;iscritto', str_replace("l'iscritto", 'l&#039;iscritto', $html));
        $this->assertStringContainsString('non identificato', $html);

        // Cint anonimizza la sessione dopo l'apertura del caso: l'associazione non si mostra piu'
        $this->store([$this->message('S-STORICO', $id, 'MB777', 86470326, $anonymous + ['marketplace_status' => 236, 'client_status' => -1])]);
        $html = $this->getJson($detail)->assertOk()['html'];
        $this->assertStringNotContainsString('Associazione precedente', $html);
        $this->assertStringNotContainsString('MB777', $html);
    }

    public function test_nessun_dato_e_tabelle_assenti()
    {
        $r = $this->data([]);
        $this->assertSame([0, 0, 0], [$r['total'], $r['counters']['bytes'], $r['counters']['completes']]);
        $this->assertStringContainsString('Nessuna sessione da mostrare', $r['html']);
        $this->assertStringContainsString('Nessun caso da mostrare', $this->data(['scheda' => 'verifiche'])['html']);

        DB::statement('DROP TABLE cint_exchange_outcome_events, cint_exchange_sessions');
        $this->asUser()->get('/cintExchange/esiti')->assertOk();
        $this->asUser()->getJson(self::DATA)->assertStatus(503)->assertJsonStructure(['message']);
        $this->asUser()->postJson('/cintExchange/esiti/scadute')->assertStatus(503);
    }
}
