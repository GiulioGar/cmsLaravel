<?php

namespace Tests\Feature;

use App\Http\CintExchangeBridge;
use App\Http\CintRespondentOutcomeBridge;
use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintInviteIdentity;
use App\Services\CintExchange\RespondentOutcomeKeyRing;
use App\Services\CintExchange\WebhookKeyRing;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\CintExchangeSigning;
use Tests\TestCase;

/**
 * Webhook Respondent Outcomes v2 attraverso il ponte: firma simulata, schema usa e getta con le tabelle dello script SQL
 * approvato. Nessuna chiamata reale: le due sottoscrizioni sono finte e hanno chiavi diverse.
 */
class CintRespondentOutcomeWebhookTest extends TestCase
{
    use CintExchangeSigning;

    const SCHEMA = 'cms_cintx_ro_webhook_test';
    const PID_KEY = 'pid-key-di-prova-0123456789abcdef';
    const SURVEY = 86470326;
    const OUTCOMES_URL = '*/supply/respondent-outcomes/v2/subscriptions/6942';
    const OPPORTUNITIES_URL = '*/supply/opportunities/v1/subscriptions/6942';

    private $key;
    private $opportunitiesKey;
    private $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->key = $this->makeEcKey();
        $this->opportunitiesKey = $this->makeEcKey();
        config(['cint_exchange.pid_key' => self::PID_KEY, 'cint_exchange.api_key' => 'CHIAVE-API-TEST', 'cint_exchange.supplier_code' => '6942']);
        $this->fakeSubscriptions([$this->key['public_pem']]);
        $this->logFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cintx-ro-' . uniqid('', true) . '.log';
        config(['logging.channels.cint_exchange' => ['driver' => 'single', 'path' => $this->logFile, 'level' => 'info']]);

        $base = config('database.connections.mysql');
        try {
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
            DB::connection('mysql')->statement('CREATE DATABASE `' . self::SCHEMA . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }
        config(['database.connections.cintx_ro_webhook' => array_merge($base, ['database' => self::SCHEMA]), 'database.default' => 'cintx_ro_webhook']);
        DB::purge('cintx_ro_webhook');
        require_once base_path('database/migrations/2026_12_16_000001_create_cint_sample_tables.php');
        require_once base_path('database/migrations/2026_12_17_000002_add_credit_columns_to_cint_exchange_invites.php');
        (new \CreateCintSampleTables())->up();
        (new \AddCreditColumnsToCintExchangeInvites())->up();
        $sql = file_get_contents(base_path('docs/sql/cint_exchange_respondent_outcomes.sql'));
        $this->assertSame(2, preg_match_all('/^CREATE TABLE `millebytesdb`\..*?^  COMMENT=[^;]*;/ms', $sql, $m));
        foreach ($m[0] as $create) {
            DB::unprepared(str_replace('`millebytesdb`', '`' . self::SCHEMA . '`', $create));
        }
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('cintx_ro_webhook');
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
        } catch (\Throwable $e) {
            // schema mai creato
        }
        @unlink($this->logFile);
        parent::tearDown();
    }

    // ------------------------------------------------------------------ supporto

    private function fakeSubscriptions(array $outcomeKeys, int $status = 200): void
    {
        Http::swap(new Factory());
        Http::fake([
            self::OUTCOMES_URL => Http::response(['campo' => $outcomeKeys], $status),
            self::OPPORTUNITIES_URL => Http::response(['campo' => [$this->opportunitiesKey['public_pem']]], 200),
            '*' => Http::response('nessuna chiamata prevista', 599),
        ]);
    }

    private function invite(): string
    {
        $batchId = DB::table('cint_sample_batches')->insertGetId(['status' => 3, 'expires_at' => CintClock::sql(),
            'created_at' => CintClock::sql(), 'sent_at' => CintClock::sql()]);

        return (string) DB::table('cint_exchange_invites')->insertGetId(['batch_id' => $batchId, 'survey_id' => self::SURVEY,
            'user_id' => 'U1', 'created_at' => CintClock::sql(), 'sent_at' => CintClock::sql()]);
    }

    private function message(string $inviteId, array $over = []): array
    {
        $m = json_decode(file_get_contents(base_path('tests/cintExchange/respondent_outcomes/respondent_v2.json')), true);

        return array_merge($m, ['panelist_id' => (new CintInviteIdentity())->pid('U1'), 'session_id' => CintInviteIdentity::mid($inviteId)], $over);
    }

    private function signed(string $body, int $ts = null, $private = null): string
    {
        $ts = $ts !== null ? $ts : time();

        return $this->lucidHeader($ts, ['6ffbb59a' => $this->signLucid($body, $ts, $private !== null ? $private : $this->key['private'])]);
    }

    private function server(string $header = null): array
    {
        return ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/cms_tr/webhook_outcomes.php/../x?y=1', 'QUERY_STRING' => 'y=1',
            'PATH_INFO' => '/api/user', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'DELETE', 'HTTPS' => 'on', 'REMOTE_ADDR' => '203.0.113.20',
            'CONTENT_TYPE' => 'application/json'] + ($header !== null ? ['HTTP_X_LUCID_SIGNATURE' => $header] : []);
    }

    private function send(string $body, string $header = null): TestResponse
    {
        return TestResponse::fromBaseResponse($this->app->make(Kernel::class)
            ->handle(CintRespondentOutcomeBridge::makeRequest($this->server($header), $body)));
    }

    private function sendSigned($messages): TestResponse
    {
        $body = is_string($messages) ? $messages : json_encode($messages);

        return $this->send($body, $this->signed($body));
    }

    private function events(): int
    {
        return DB::table('cint_exchange_outcome_events')->count();
    }

    private function logged(): string
    {
        return is_file($this->logFile) ? file_get_contents($this->logFile) : '';
    }

    // ------------------------------------------------------------------ ricezione

    public function test_messaggi_salvati_senza_toccare_inviti_e_verifiche_in_attesa()
    {
        $id = $this->invite();
        $invite = DB::table('cint_exchange_invites')->first();
        $m = $this->message($id);
        $this->sendSigned($m)->assertOk()->assertExactJson(['status' => 'ok', 'received' => 1, 'stored' => 1, 'duplicates' => 0, 'invalid' => 0]);
        DB::table('cint_exchange_outcome_events')->update(['review_due_at' => '2020-01-01 00:00:00.000000']);   // scaduta

        $this->sendSigned([$m, $this->message($id, ['respondent_id' => 'R2', 'client_status' => 20])])
            ->assertOk()->assertJson(['stored' => 1, 'duplicates' => 1]);

        $this->assertSame([1, 0], DB::table('cint_exchange_outcome_events')->orderBy('id')->pluck('review_status')->map('intval')->all(),
            'il webhook non elabora le verifiche scadute');
        $this->assertEquals($invite, DB::table('cint_exchange_invites')->first(), 'nessun esito o accredito');
        Http::assertSentCount(1);
    }

    public function test_rotta_solo_dal_ponte_con_limite_separato()
    {
        $body = json_encode($this->message($this->invite()));
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LUCID_SIGNATURE' => $this->signed($body)];
        foreach (['POST', 'GET', 'PUT', 'DELETE'] as $method) {
            $this->call($method, CintRespondentOutcomeBridge::URI, [], [], [], $server, $body)->assertNotFound();
        }
        $this->assertSame(0, $this->events());
        Http::assertNothingSent();

        $this->app->make(Kernel::class);
        $middleware = $this->app->make('router')->gatherRouteMiddleware(Route::getRoutes()->getByName('cintExchange.webhook.respondentOutcomes'));
        $throttles = array_values(array_filter($middleware, function ($m) {
            return strpos($m, \Illuminate\Routing\Middleware\ThrottleRequests::class) === 0;
        }));
        $this->assertSame([\Illuminate\Routing\Middleware\ThrottleRequests::class . ':cint_outcomes_webhook'], $throttles);

        for ($i = 0; $i < 120; $i++) {
            $this->send('{}')->assertStatus(401);
        }
        $this->send('{}')->assertStatus(429);
        $opportunities = $this->app->make(Kernel::class)->handle(CintExchangeBridge::makeRequest($this->server(), '[]'));
        $this->assertSame(401, $opportunities->getStatusCode(), 'il limite di Opportunities non e\' consumato');
    }

    public function test_ponte_run_solo_post()
    {
        ob_start();
        $get = CintRespondentOutcomeBridge::run($this->app, ['REQUEST_METHOD' => 'GET'], '');
        $body = json_encode($this->message($this->invite()));
        $post = CintRespondentOutcomeBridge::run($this->app, $this->server($this->signed($body)), $body);
        $output = ob_get_clean();
        $this->assertSame([405, 'POST', 200], [$get->getStatusCode(), $get->headers->get('Allow'), $post->getStatusCode()]);
        $this->assertStringContainsString('"status":"ok"', $output);
    }

    // ------------------------------------------------------------------ autenticita' e integrita'

    public function test_firma_mancante_alterata_scaduta_o_estranea()
    {
        $body = json_encode($this->message($this->invite()));
        $headers = [
            'mancante' => [null, $body],
            'malformata' => ['abc', $body],
            'body alterato' => [$this->signed($body), str_replace('"client_status":10', '"client_status":20', $body)],
            'scaduta' => [$this->signed($body, time() - 90100), $body],
            'futura' => [$this->signed($body, time() + 3600), $body],
            'altra chiave' => [$this->signed($body, null, $this->makeEcKey()['private']), $body],
        ];
        $this->assertNotSame($body, $headers['body alterato'][1]);
        foreach ($headers as $name => list($header, $sent)) {
            $this->assertSame(401, $this->send($sent, $header)->getStatusCode(), $name);
        }
        $this->assertSame(0, $this->events());
        $this->assertSame(0, DB::table('cint_exchange_sessions')->count());
    }

    public function test_chiavi_e_cache_separate_da_opportunities()
    {
        $this->assertSame(WebhookKeyRing::REFRESHED, (new WebhookKeyRing())->refresh()['status']);
        $before = Cache::get(WebhookKeyRing::CACHE_KEY);
        $body = json_encode($this->message($this->invite()));

        // firma valida per Opportunities: qui rifiutata, anche con la sua chiave gia' in cache
        $this->send($body, $this->signed($body, null, $this->opportunitiesKey['private']))->assertStatus(401);
        // chiavi recuperate dalla sottoscrizione giusta, nonostante l'aggiornamento Opportunities appena fatto
        $this->sendSigned($body)->assertOk();

        $this->assertSame($before, Cache::get(WebhookKeyRing::CACHE_KEY), 'chiavi Opportunities invariate');
        $this->assertSame([], array_intersect_key($before, Cache::get(RespondentOutcomeKeyRing::CACHE_KEY)));
        // e viceversa: una firma Respondent Outcomes non vale per Opportunities
        $r = $this->app->make(Kernel::class)->handle(CintExchangeBridge::makeRequest($this->server($this->signed('[]')), '[]'));
        $this->assertSame(401, $r->getStatusCode());
        $urls = [];
        Http::recorded(function ($request) use (&$urls) {
            $urls[] = $request->method() . ' ' . parse_url($request->url(), PHP_URL_PATH);
        });
        $this->assertSame(['GET /supply/opportunities/v1/subscriptions/6942', 'GET /supply/respondent-outcomes/v2/subscriptions/6942'], $urls);
    }

    public function test_senza_sottoscrizione_nessuna_accettazione()
    {
        $this->fakeSubscriptions([], 404);
        $this->sendSigned($this->message($this->invite()))->assertStatus(401);
        $this->assertSame(0, $this->events());
    }

    // ------------------------------------------------------------------ errori: mai un falso successo

    public function test_errore_temporaneo_500_e_il_nuovo_invio_completa()
    {
        $id = $this->invite();
        DB::unprepared("CREATE TRIGGER ro_fail BEFORE INSERT ON cint_exchange_outcome_events FOR EACH ROW
            BEGIN IF NEW.respondent_id = 'R-KO' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'prova'; END IF; END");
        $body = [$this->message($id, ['respondent_id' => 'R-1']), $this->message($id, ['respondent_id' => 'R-KO'])];
        $this->sendSigned($body)->assertStatus(500)->assertExactJson(['status' => 'storage_error']);
        $this->assertSame(1, $this->events());

        DB::unprepared('DROP TRIGGER ro_fail');
        $this->sendSigned($body)->assertOk()->assertJson(['stored' => 1, 'duplicates' => 1]);
        $this->assertSame(2, $this->events());
    }

    public function test_tabelle_o_chiave_pid_mancanti_500()
    {
        $m = $this->message($this->invite());
        config(['cint_exchange.pid_key' => null]);
        $this->sendSigned($m)->assertStatus(500);
        $this->assertSame(0, DB::table('cint_exchange_sessions')->count());

        config(['cint_exchange.pid_key' => self::PID_KEY]);
        DB::statement('DROP TABLE cint_exchange_outcome_events');
        $this->sendSigned($m)->assertStatus(500);
    }

    public function test_corpi_non_riconosciuti_o_malformati()
    {
        foreach (['{"respondent_id":' => 400, '"testo"' => 400, '' => 400, '{}' => 422, '[1,2]' => 422,
            '{"respondents":[{"respondent_id":"SEGRETO"}]}' => 422] as $body => $status) {
            $this->assertSame($status, $this->sendSigned((string) $body)->getStatusCode(), (string) $body);
        }
        $this->assertStringContainsString('"keys":["respondents"]', $this->logged());
        $this->assertStringNotContainsString('SEGRETO', $this->logged());
        $this->sendSigned('[]')->assertOk()->assertJson(['received' => 0]);

        config(['cint_exchange.respondent_outcomes.max_payload_mb' => 0]);
        $this->sendSigned('[]')->assertStatus(413);
        $this->assertSame(0, $this->events());
    }

    public function test_messaggio_malformato_non_blocca_la_consegna()
    {
        $this->sendSigned([$this->message($this->invite()), ['respondent_id' => 'R-X']])
            ->assertOk()->assertJson(['received' => 2, 'stored' => 1, 'invalid' => 1]);
        $this->assertStringContainsString('marketplace_status,client_status', $this->logged());
        $this->assertStringContainsString('WARNING', $this->logged());
    }

    // ------------------------------------------------------------------ log

    public function test_log_senza_dati_riservati_e_mai_bloccanti()
    {
        $m = $this->message($this->invite(), ['email' => 'x@example.com']);
        $body = json_encode($m);
        $header = $this->signed($body);
        $this->send($body, $header)->assertOk();
        $this->send($body . ' ', $header)->assertStatus(401);
        DB::statement('DROP TABLE cint_exchange_outcome_events');
        $this->sendSigned($m)->assertStatus(500);
        $log = $this->logged();
        $this->assertStringContainsString('messaggio elaborato', $log);
        foreach ([$m['panelist_id'], $m['session_id'], 'x@example.com', substr($header, -40), 'CHIAVE-API-TEST', self::PID_KEY] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }

        config(['logging.channels.cint_exchange' => ['driver' => 'single', 'path' => sys_get_temp_dir()]]);
        $this->app->forgetInstance('log');
        \Illuminate\Support\Facades\Log::clearResolvedInstances();
        $this->sendSigned([])->assertOk();
    }
}
