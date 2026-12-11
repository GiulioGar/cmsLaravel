<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\CintExchangeSigning;
use Tests\TestCase;

/**
 * Webhook Opportunities: firma ECDSA simulata + stato corrente dei sondaggi su MySQL reale.
 *
 * Usa uno schema USA E GETTA (cms_cintx_test) sullo stesso server MySQL, creato e
 * distrutto dal test: il database operativo non viene toccato e nessuna migration
 * viene eseguita su di esso.
 */
class CintExchangeWebhookTest extends TestCase
{
    use CintExchangeSigning;

    const TEST_SCHEMA = 'cms_cintx_test';
    const KEY_ID = '6ffbb59a-1111-2222-3333-444455556666';
    const URI = '/api/cint-exchange/opportunities';

    private $key;
    private $logFile;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        URL::forceRootUrl('http://localhost');

        $this->key = $this->makeEcKey();
        // chiavi servite da una finta GET sottoscrizione (struttura arbitraria: quella reale non e' documentata)
        Cache::flush();
        Http::swap(new Factory());
        config(['cint_exchange.api_key' => 'CHIAVE-API-TEST', 'cint_exchange.supplier_code' => '6942']);
        Http::fake(['*/supply/opportunities/v1/subscriptions/6942' => Http::response(['campo' => [$this->key['public_pem']]], 200)]);

        $this->logFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cintx-test-' . uniqid('', true) . '.log';
        @unlink($this->logFile);
        config(['logging.channels.cint_exchange' => ['driver' => 'single', 'path' => $this->logFile, 'level' => 'info']]);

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
        @unlink($this->logFile);

        parent::tearDown();
    }

    private function survey(int $id, array $extra = []): array
    {
        return array_merge([
            'survey_id'               => $id,
            'survey_name'             => 'Café è test ' . $id,
            'account_name'            => 'Sample_Account',
            'country_language'        => 'ita_it',
            'study_type'              => 'adhoc',
            'bid_length_of_interview' => 12,
            'bid_incidence'           => 45.5,
            'is_live'                 => true,
            'revenue_per_interview'   => ['value' => 1.35, 'currency_code' => 'USD'],
            'total_remaining'         => 46,
            'message_reason'          => 'new',
            'survey_quotas'           => [
                ['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 46, 'questions' => null],
                ['survey_quota_id' => 2, 'survey_quota_type' => 'Client', 'number_of_respondents' => 30,
                    'questions' => [['question_id' => 42, 'logical_operator' => 'OR', 'precodes' => ['25', '26']]]],
            ],
            'survey_qualifications'   => [['question_id' => 42, 'logical_operator' => 'OR', 'precodes' => ['25', '26']]],
        ], $extra);
    }

    private function body(array $surveys): string
    {
        return json_encode($surveys, JSON_UNESCAPED_UNICODE);
    }

    /** $_SERVER di una richiesta di Cint verso https://stats.primisoft.com/cms_tr/webhook.php */
    private function server(string $header = null, array $extra = []): array
    {
        $server = [
            'REQUEST_METHOD'  => 'POST',
            'REQUEST_URI'     => '/cms_tr/webhook.php',
            'SCRIPT_NAME'     => '/cms_tr/webhook.php',
            'SCRIPT_FILENAME' => '/var/www/primistats/cms_tr/webhook.php',
            'HTTP_HOST'       => 'stats.primisoft.com',
            'HTTPS'           => 'on',
            'REMOTE_ADDR'     => '203.0.113.10',
            'CONTENT_TYPE'    => 'application/json',
            'HTTP_ACCEPT'     => 'application/json',
        ];
        if ($header !== null) {
            $server['HTTP_X_LUCID_SIGNATURE'] = $header;
        }

        return array_merge($server, $extra);
    }

    /** Richiesta di Cint attraverso il ponte cms_tr (stesso percorso della produzione). */
    private function send(string $body, string $header = null, array $extraServer = [])
    {
        $request = \App\Http\CintExchangeBridge::makeRequest($this->server($header, $extraServer), $body);
        $response = $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->handle($request);

        return \Illuminate\Testing\TestResponse::fromBaseResponse($response);
    }

    private function signed(string $body, int $ts = null): string
    {
        $ts = $ts !== null ? $ts : time();

        return $this->lucidHeader($ts, ['6ffbb59a' => $this->signLucid($body, $ts, $this->key['private'])]);
    }

    private function sendSigned(array $surveys, int $ts, array $extraServer = [])
    {
        $body = $this->body($surveys);

        return $this->send($body, $this->signed($body, $ts), $extraServer);
    }

    private function rows()
    {
        return DB::table('cint_exchange_surveys')->orderBy('survey_id')->get();
    }

    private function row(int $id)
    {
        return DB::table('cint_exchange_surveys')->where('survey_id', $id)->first();
    }

    public function test_middleware_globali_non_decodificano_il_json_del_webhook()
    {
        $json = new \ReflectionProperty(\Illuminate\Http\Request::class, 'json');
        $json->setAccessible(true);
        $next = function ($r) {
            return $r;
        };

        foreach ([self::URI => true, '/api/altro' => false] as $uri => $skipped) {
            $request = \Illuminate\Http\Request::create($uri, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $this->body([$this->survey(1)]));
            $this->app->make(\App\Http\Middleware\TrimStrings::class)->handle($request, $next);
            $this->app->make(\Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class)->handle($request, $next);

            $this->assertSame($skipped, $json->getValue($request) === null, $uri);
        }
    }

    public function test_rotta_senza_sessione_csrf_e_login()
    {
        $route = Route::getRoutes()->getByName('cintExchange.webhook.opportunities');
        $middleware = $route->gatherMiddleware();

        $this->assertContains('POST', $route->methods());
        $this->assertContains('api', $middleware);
        $this->assertNotContains('web', $middleware);
        $this->assertNotContains('auth.custom', $middleware);
        // le rotte del CMS restano protette
        $this->assertContains('web', Route::getRoutes()->getByName('cintExchange.testConnection')->gatherMiddleware());
    }

    public function test_guardia_prima_del_limite_per_ip_senza_limite_globale_api()
    {
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class); // registra i gruppi di middleware nel router
        $route = Route::getRoutes()->getByName('cintExchange.webhook.opportunities');
        $resolved = $this->app->make(\Illuminate\Routing\Router::class)->gatherRouteMiddleware($route);

        $throttles = array_values(array_filter($resolved, function ($m) {
            return strpos($m, \Illuminate\Routing\Middleware\ThrottleRequests::class) === 0;
        }));
        $this->assertSame([\Illuminate\Routing\Middleware\ThrottleRequests::class . ':cint_webhook'], $throttles);
        $this->assertLessThan(
            array_search($throttles[0], $resolved, true),
            array_search(\App\Http\Middleware\CintExchangeBridgeOnly::class, $resolved, true)
        );
    }

    public function test_dal_cms_la_rotta_risponde_404_anche_con_firma_valida()
    {
        $body = $this->body([$this->survey(1)]);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_LUCID_SIGNATURE' => $this->signed($body)];

        $this->call('POST', self::URI, [], [], [], $server, $body)->assertNotFound();
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $this->call($method, self::URI)->assertNotFound(); // nemmeno 405: l'esistenza della rotta non trapela
        }
        $this->call('POST', self::URI . '?cint_exchange_bridge=1', ['cint_exchange_bridge' => true], [], [], $server, $body)->assertNotFound();

        $this->assertCount(0, $this->rows());
        Http::assertNothingSent(); // nessuna GET chiavi provocata da richieste dal CMS
    }

    public function test_limite_per_ip_non_consumato_dalle_richieste_dal_cms()
    {
        $body = $this->body([$this->survey(1)]);
        for ($i = 0; $i < 130; $i++) {
            $this->call('POST', self::URI, [], [], [], ['REMOTE_ADDR' => '203.0.113.10'], $body)->assertNotFound();
        }
        for ($i = 0; $i < 120; $i++) {
            $this->send($body)->assertStatus(401);
        }
        $this->send($body)->assertStatus(429);
        // un altro IP (es. Cint) non e' bloccato da chi ha esaurito il proprio limite
        $this->send($body, null, ['REMOTE_ADDR' => '198.51.100.7'])->assertStatus(401);
    }

    public function test_ponte_ignora_uri_query_e_path_della_richiesta_esterna()
    {
        $this->sendSigned([$this->survey(1)], time(), [
            'REQUEST_URI'  => '/cms_tr/webhook.php/../../api/user?foo=bar',
            'QUERY_STRING' => 'foo=bar',
            'PATH_INFO'    => '/../../api/user',
            'HTTP_X_HTTP_METHOD_OVERRIDE' => 'DELETE',
            'HTTP_COOKIE'  => 'laravel_session=abc',
        ])->assertOk();

        $this->assertCount(1, $this->rows());
    }

    public function test_ponte_run_solo_post_e_risposta_inviata()
    {
        ob_start();
        $get = \App\Http\CintExchangeBridge::run($this->app, ['REQUEST_METHOD' => 'GET'], '');
        $this->assertSame(405, $get->getStatusCode());
        $this->assertSame('POST', $get->headers->get('Allow'));

        $body = $this->body([$this->survey(7)]);
        $post = \App\Http\CintExchangeBridge::run($this->app, $this->server($this->signed($body)), $body);
        $output = ob_get_clean();

        $this->assertSame(200, $post->getStatusCode());
        $this->assertStringContainsString('"status":"ok"', $output);
        $this->assertNotNull($this->row(7));
    }

    public function test_ponte_errore_di_firma_restituisce_401_a_cint()
    {
        $body = $this->body([$this->survey(1)]);
        $this->send($body, 't:' . time() . ',v1:abc:Zm9v')->assertStatus(401)->assertExactJson(['status' => 'invalid_signature']);
    }

    public function test_una_riga_per_sondaggio_con_stato_corrente()
    {
        $ts = time();
        $this->sendSigned([$this->survey(111), $this->survey(222, ['is_live' => false, 'message_reason' => 'deactivated'])], $ts)
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'received' => 2, 'applied' => 2, 'stale' => 0, 'invalid' => 0]);

        $this->assertCount(2, $this->rows());
        $row = $this->row(111);
        $this->assertSame('Café è test 111', $row->survey_name);
        $this->assertSame('ita_it', $row->country_language);
        $this->assertSame('adhoc', $row->study_type);
        $this->assertSame(1, (int) $row->is_live);
        $this->assertSame('1.35', (string) $row->revenue_per_interview);
        $this->assertSame('USD', $row->currency_code);
        $this->assertSame('12.00', (string) $row->bid_length_of_interview);
        $this->assertSame('45.50', (string) $row->bid_incidence);
        $this->assertSame(46, (int) $row->total_remaining);
        $this->assertSame($ts, (int) $row->feed_timestamp);
        $this->assertNotNull($row->created_at);

        $data = json_decode($row->data, true);
        $this->assertSame($this->survey(111)['survey_quotas'], $data['survey_quotas']);
        $this->assertSame($this->survey(111)['survey_qualifications'], $data['survey_qualifications']);

        $this->assertSame(0, (int) $this->row(222)->is_live);
        $this->assertSame('deactivated', $this->row(222)->message_reason);
    }

    public function test_aggiornamento_sostituisce_quote_e_qualificazioni()
    {
        $ts = time() - 60;
        $this->sendSigned([$this->survey(111)], $ts)->assertOk();
        $created = $this->row(111)->created_at;

        $newQuotas = [['survey_quota_id' => 9, 'survey_quota_type' => 'Total', 'number_of_respondents' => 5, 'questions' => null]];
        $this->sendSigned([$this->survey(111, ['total_remaining' => 5, 'survey_quotas' => $newQuotas, 'survey_qualifications' => [], 'message_reason' => 'updated'])], $ts + 30)
            ->assertOk()->assertJson(['applied' => 1, 'stale' => 0]);

        $this->assertCount(1, $this->rows());
        $row = $this->row(111);
        $data = json_decode($row->data, true);
        $this->assertSame($newQuotas, $data['survey_quotas']);
        $this->assertSame([], $data['survey_qualifications']);
        $this->assertSame(5, (int) $row->total_remaining);
        $this->assertSame('updated', $row->message_reason);
        $this->assertSame($ts + 30, (int) $row->feed_timestamp);
        $this->assertSame($created, $row->created_at);
    }

    public function test_messaggio_piu_vecchio_non_sovrascrive_quello_piu_recente()
    {
        $ts = time() - 60;
        $this->sendSigned([$this->survey(111, ['total_remaining' => 5])], $ts + 30)->assertOk();

        // consegna ritardata di un messaggio precedente: 111 e' scartato, 333 (nuovo) viene inserito
        $this->sendSigned([$this->survey(111, ['total_remaining' => 46]), $this->survey(333)], $ts)
            ->assertOk()->assertJson(['received' => 2, 'applied' => 1, 'stale' => 1]);

        $this->assertSame(5, (int) $this->row(111)->total_remaining);
        $this->assertSame(5, json_decode($this->row(111)->data, true)['total_remaining']);
        $this->assertSame($ts + 30, (int) $this->row(111)->feed_timestamp);
        $this->assertNotNull($this->row(333));
    }

    public function test_consegna_ripetuta_non_crea_copie()
    {
        $body = $this->body([$this->survey(111), $this->survey(222)]);
        $header = $this->signed($body);

        $this->send($body, $header)->assertOk();
        $before = $this->rows()->map(function ($r) {
            return [$r->survey_id, $r->data, $r->feed_timestamp, $r->total_remaining];
        })->all();

        $this->send($body, $header)->assertOk()->assertJson(['applied' => 2, 'stale' => 0]);
        $this->send($body, $header)->assertOk();

        $after = $this->rows()->map(function ($r) {
            return [$r->survey_id, $r->data, $r->feed_timestamp, $r->total_remaining];
        })->all();
        $this->assertSame($before, $after);
        $this->assertCount(2, $after);
    }

    public function test_sondaggio_ripetuto_nello_stesso_messaggio_vale_l_ultimo()
    {
        $this->sendSigned([$this->survey(111, ['total_remaining' => 1]), $this->survey(111, ['total_remaining' => 2])], time())
            ->assertOk()->assertJson(['received' => 2, 'applied' => 1]);

        $this->assertSame(2, (int) $this->row(111)->total_remaining);
    }

    public function test_involucri_accettati_e_non_riconosciuti()
    {
        $ts = time();
        foreach ([
            ['opportunities' => [$this->survey(1)]],
            ['surveys' => [$this->survey(2)]],
            $this->survey(3),
            [],
        ] as $payload) {
            $body = json_encode($payload);
            $this->send($body, $this->signed($body, $ts))->assertOk();
        }
        $this->assertSame([1, 2, 3], $this->rows()->pluck('survey_id')->map('intval')->all());

        $body = json_encode(['messaggio' => 'sconosciuto', 'dati' => [1, 2]]);
        $this->send($body, $this->signed($body, $ts))->assertStatus(422)->assertExactJson(['status' => 'unsupported_payload']);
        $this->assertStringContainsString('"keys":["messaggio","dati"]', file_get_contents($this->logFile));
    }

    public function test_sondaggi_senza_survey_id_valido_scartati()
    {
        $this->sendSigned([$this->survey(111), ['survey_name' => 'senza id'], $this->survey(0), 'testo', $this->survey(222)], time())
            ->assertOk()->assertJson(['received' => 5, 'applied' => 2, 'invalid' => 3]);

        $this->assertCount(2, $this->rows());
    }

    public function test_firma_mancante()
    {
        $this->send($this->body([$this->survey(1)]))->assertStatus(401)->assertExactJson(['status' => 'invalid_signature']);
        $this->assertCount(0, $this->rows());
    }

    public function test_payload_alterato()
    {
        $body = $this->body([$this->survey(1)]);
        $header = $this->signed($body);

        $this->send(str_replace('1.35', '9.99', $body), $header)->assertStatus(401);
        $this->assertCount(0, $this->rows());
    }

    public function test_prima_consegna_recupera_le_chiavi_con_una_sola_get()
    {
        $this->sendSigned([$this->survey(1)], time())->assertOk();
        $this->sendSigned([$this->survey(2)], time())->assertOk();
        $this->sendSigned([$this->survey(3)], time())->assertOk();

        Http::assertSentCount(1);
        $this->assertCount(3, $this->rows());
    }

    public function test_chiave_non_fornita_da_cint_e_get_senza_chiavi()
    {
        $other = $this->makeEcKey();
        $body = $this->body([$this->survey(1)]);
        $ts = time();
        $this->send($body, $this->lucidHeader($ts, ['6ffbb59a' => $this->signLucid($body, $ts, $other['private'])]))->assertStatus(401);

        Cache::flush();
        Http::swap(new Factory());
        Http::fake(['*' => Http::response(['callback' => 'https://example.test'], 200)]);
        $this->send($body, $this->signed($body))->assertStatus(401);

        $this->assertCount(0, $this->rows());
    }

    public function test_timestamp_scaduto_e_futuro()
    {
        $body = $this->body([$this->survey(1)]);

        $this->send($body, $this->signed($body, time() - 90100))->assertStatus(401);
        $this->send($body, $this->signed($body, time() + 3600))->assertStatus(401);
        $this->assertCount(0, $this->rows());
    }

    public function test_rotazione_con_firme_multiple()
    {
        $old = $this->makeEcKey();
        $body = $this->body([$this->survey(1)]);
        $ts = time();
        $header = $this->lucidHeader($ts, [
            'e21612ec' => $this->signLucid($body, $ts, $old['private']),
            '6ffbb59a' => $this->signLucid($body, $ts, $this->key['private']),
        ]);

        $this->send($body, $header)->assertOk();
        $this->assertCount(1, $this->rows());
    }

    public function test_json_non_valido_anche_se_firmato()
    {
        foreach (['{"survey_id": 1,', '"solo una stringa"', ''] as $body) {
            $this->send($body, $this->signed($body))->assertStatus(400)->assertExactJson(['status' => 'invalid_json']);
        }
        $this->assertCount(0, $this->rows());
    }

    public function test_errore_di_persistenza_nessun_2xx()
    {
        DB::statement('DROP TABLE cint_exchange_surveys');

        $this->sendSigned([$this->survey(1)], time())->assertStatus(500)->assertExactJson(['status' => 'storage_error']);
    }

    public function test_messaggio_applicato_per_intero_o_per_niente()
    {
        // 300 sondaggi => 2 blocchi; un trigger fa fallire il secondo: il primo deve essere annullato
        $surveys = [];
        for ($i = 1; $i <= 300; $i++) {
            $surveys[] = $this->survey($i);
        }
        DB::unprepared("CREATE TRIGGER cx_fail BEFORE INSERT ON cint_exchange_surveys FOR EACH ROW
            BEGIN IF NEW.survey_id = 250 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test'; END IF; END");

        $this->sendSigned($surveys, time())->assertStatus(500);
        $this->assertCount(0, $this->rows());
    }

    public function test_payload_oltre_il_limite_configurato()
    {
        config(['cint_exchange.webhook.max_payload_mb' => 1]);
        $body = '[' . str_repeat('{"survey_id":1},', 70000) . '{"survey_id":2}]';

        $this->send($body, $this->signed($body))->assertStatus(413);
        $this->assertCount(0, $this->rows());
    }

    /** 8 MB di sondaggi realistici: i blocchi da 512 KB restano entro max_allowed_packet anche a 1 MB. */
    public function test_payload_8_mb_salvato_a_blocchi_senza_alzare_max_allowed_packet()
    {
        $template = $this->survey(0, ['survey_quotas' => array_fill(0, 12, $this->survey(0)['survey_quotas'][1])]);
        $surveys = [];
        $size = 0;
        for ($i = 1; $size < 8 * 1024 * 1024; $i++) {
            $template['survey_id'] = $i;
            $surveys[] = $template;
            $size += strlen(json_encode($template)) + 1;
        }

        $this->sendSigned($surveys, time())->assertOk()->assertJson(['applied' => count($surveys), 'invalid' => 0]);
        $this->assertSame(count($surveys), DB::table('cint_exchange_surveys')->count());
    }

    public function test_nessun_payload_archiviato_oltre_lo_stato_corrente()
    {
        $this->sendSigned([$this->survey(1)], time())->assertOk();

        $tables = array_map('current', DB::select('SHOW TABLES'));
        $this->assertSame(['cint_exchange_surveys'], $tables);
    }

    public function test_log_non_scrivibile_non_cambia_la_risposta()
    {
        // il percorso e' una cartella: il canale non puo' scrivere
        config(['logging.channels.cint_exchange.path' => sys_get_temp_dir()]);

        $this->sendSigned([$this->survey(1)], time())->assertOk();
        $this->assertCount(1, $this->rows());
    }

    public function test_nei_log_nessun_payload_firma_o_chiave()
    {
        $marker = 'MARCATORE-PAYLOAD-RISERVATO';
        $body = $this->body([$this->survey(1, ['survey_name' => $marker])]);
        $header = $this->signed($body);

        $this->send($body, $header)->assertOk();
        $this->send(str_replace('1.35', '2.00', $body), $header)->assertStatus(401);
        DB::statement('DROP TABLE cint_exchange_surveys');
        $this->send($body, $this->signed($body, time() - 5))->assertStatus(500);

        $log = file_get_contents($this->logFile);
        $this->assertStringContainsString('Opportunities: messaggio applicato', $log);
        $this->assertStringContainsString('invalid_signature', $log);
        $this->assertStringContainsString('salvataggio non riuscito', $log);
        $this->assertStringNotContainsString($marker, $log);
        $this->assertStringNotContainsString(explode(':', $header)[3], $log);
        $this->assertStringNotContainsString('BEGIN PUBLIC KEY', $log);
    }
}
