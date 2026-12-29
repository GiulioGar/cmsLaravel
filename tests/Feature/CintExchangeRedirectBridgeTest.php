<?php

namespace Tests\Feature;

use App\Http\Controllers\CintExchangeRedirectController;
use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintEntryLinkSigner;
use App\Services\CintExchange\CintInviteIdentity;
use App\Services\CintExchange\CintOutcomeClassifier;
use App\Services\CintExchange\CintOutcomeService;
use App\Services\CintExchange\CintRedirectVerifier;
use App\Services\CintExchange\CintRewardService;
use App\Services\CintExchange\RedirectBridgeAuthenticator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Ponte dei redirect (POST /api/cint-exchange/redirect): autenticazione HMAC-SHA256, scadenza, integrita' del
 * payload e traduzione degli esiti di CintOutcomeService. Schema usa e getta come CintExchangeOutcomeTest;
 * il blocco "firma Cint non confermata" e' aperto solo legando nel container una sottoclasse di test.
 * Nessuna chiamata API, nessun accesso a millebytesdb.
 */
class CintExchangeRedirectBridgeTest extends TestCase
{
    const SCHEMA = 'cms_cintx_bridge_test';
    const URI = 'https://localhost/api/cint-exchange/redirect';
    const BRIDGE_KEY = 'bridge-key-di-prova-0123456789abcdefXYZ';
    const HASH_KEY = 'FAKE-HASH-KEY-456';
    const PID_KEY = 'pid-key-di-prova-0123456789abcdef';
    const SURVEY = 86470326;

    /** @var array messaggi di log catturati: [livello, messaggio, contesto] */
    private $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureLogs();
        config([
            'cint_exchange.hash_key' => self::HASH_KEY,
            'cint_exchange.pid_key' => self::PID_KEY,
            'cint_exchange.redirect_bridge.key' => self::BRIDGE_KEY,
            'cint_exchange.redirect_bridge.max_skew' => 300,
        ]);

        $base = config('database.connections.mysql');
        try {
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
            DB::connection('mysql')->statement('CREATE DATABASE `' . self::SCHEMA . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }
        config(['database.connections.cintx_bridge' => array_merge($base, ['database' => self::SCHEMA])]);
        config(['database.default' => 'cintx_bridge']);
        DB::purge('cintx_bridge');

        require_once base_path('database/migrations/2026_12_16_000001_create_cint_sample_tables.php');
        require_once base_path('database/migrations/2026_12_17_000001_rename_cint_invites_to_cint_exchange_invites.php');
        require_once base_path('database/migrations/2026_12_17_000002_add_credit_columns_to_cint_exchange_invites.php');
        (new \CreateCintSampleTables())->up();
        (new \RenameCintInvitesToCintExchangeInvites())->up();
        (new \AddCreditColumnsToCintExchangeInvites())->up();

        DB::statement("CREATE TABLE `t_user_history` (
              `user_id` varchar(10) NOT NULL, `event_date` datetime NOT NULL, `event_type` varchar(45) NOT NULL,
              `event_info` varchar(255) NOT NULL, `prev_level` int(11) NOT NULL, `new_level` int(11) NOT NULL,
              `pagato` int(11) NOT NULL DEFAULT 0, `id` int(11) NOT NULL AUTO_INCREMENT, `codice` varchar(150) DEFAULT NULL,
              `giorno_paga` datetime DEFAULT NULL, `verifica` int(11) DEFAULT NULL, `ip` varchar(20) DEFAULT NULL,
              `codice2` varchar(150) DEFAULT NULL, PRIMARY KEY (`id`)
            ) ENGINE=MyISAM DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci");
        DB::statement("CREATE TABLE `t_user_info` (
              `user_id` varchar(10) NOT NULL DEFAULT '0', `points` int(11) DEFAULT 0, `active` tinyint(4) NOT NULL DEFAULT 1,
              PRIMARY KEY (`user_id`)
            ) ENGINE=MyISAM DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci");
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('cintx_bridge');
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
        } catch (\Throwable $e) {
            // schema mai creato
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ supporto

    /** Sostituisce il logger: cattura facade e canali (Log::warning, Log::channel(...)->info). */
    private function captureLogs(): void
    {
        $logs = &$this->logs;
        Log::swap(new class($logs) {
            private $logs;

            public function __construct(array &$logs)
            {
                $this->logs = &$logs;
            }

            public function channel($name = null)
            {
                return $this;
            }

            public function __call($level, $args)
            {
                $this->logs[] = [$level, isset($args[0]) ? $args[0] : '', isset($args[1]) ? $args[1] : []];
            }
        });
    }

    private function invite(string $userId = 'U1', array $attrs = [], int $bytes = 260, int $active = 1, int $surveyId = self::SURVEY): int
    {
        if (!DB::table('t_user_info')->where('user_id', $userId)->exists()) {
            DB::table('t_user_info')->insert(['user_id' => $userId, 'points' => 1000, 'active' => $active]);
        }
        $batchId = (int) DB::table('cint_sample_batches')->insertGetId([
            'status' => 3, 'expires_at' => CintClock::sql(), 'created_at' => CintClock::sql(), 'sent_at' => CintClock::sql(),
        ]);
        if ($bytes > 0) {
            DB::table('cint_sample_batch_surveys')->insert([
                'batch_id' => $batchId, 'survey_id' => $surveyId, 'revenue_per_interview' => 1.5, 'currency_code' => 'USD',
                'eur_exchange_rate' => 0.95, 'incentive_percent' => 25, 'incentive_bytes' => $bytes,
            ]);
        }

        return (int) DB::table('cint_exchange_invites')->insertGetId(array_merge([
            'batch_id' => $batchId, 'survey_id' => $surveyId, 'user_id' => $userId, 'created_at' => CintClock::sql(),
            'sent_at' => CintClock::sql(), 'outcome' => null, 'outcome_at' => null,
        ], $attrs));
    }

    /** Redirect Cint firmato (schema documentato, vedi CintRedirectVerifier). */
    private function redirect(int $inviteId, string $endpoint = 'complete', string $ms = '3', string $cs = '10', string $user = 'U1'): string
    {
        $survey = DB::table('cint_exchange_invites')->where('id', $inviteId)->value('survey_id') ?: self::SURVEY;

        return (new CintEntryLinkSigner(self::HASH_KEY))->sign('https://cint.millebytes.com/' . $endpoint . '_it.php?pid='
            . (new CintInviteIdentity(self::PID_KEY))->pid($user) . '&mid=' . CintInviteIdentity::mid($inviteId)
            . '&survey_id=' . $survey . '&marketplace_status=' . $ms . '&client_status=' . $cs);
    }

    /** POST firmato dal ponte; $headers sostituisce timestamp/firma calcolati. */
    private function send(string $body, array $headers = [], string $uri = self::URI, string $method = 'POST')
    {
        $ts = isset($headers['ts']) ? $headers['ts'] : (string) time();
        $sig = array_key_exists('sig', $headers) ? $headers['sig'] : RedirectBridgeAuthenticator::signature(self::BRIDGE_KEY, $ts, $body);
        $server = ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'];
        if ($ts !== null && !array_key_exists('no_ts', $headers)) {
            $server['HTTP_X_CINT_BRIDGE_TIMESTAMP'] = $ts;
        }
        if ($sig !== null) {
            $server['HTTP_X_CINT_BRIDGE_SIGNATURE'] = $sig;
        }

        return $this->call($method, $uri, [], [], [], $server, $body);
    }

    /** Solo test: servizio con blocco aperto, come sara' con la firma Cint confermata. */
    private function openService(): void
    {
        $service = new class(
            new CintRedirectVerifier(new CintEntryLinkSigner(self::HASH_KEY)),
            new CintOutcomeClassifier(),
            new CintInviteIdentity(self::PID_KEY),
            new CintRewardService()
        ) extends CintOutcomeService {
            protected function redirectRecordingEnabled(): bool
            {
                return true;
            }
        };
        $this->app->instance(CintOutcomeService::class, $service);
    }

    /** Servizio finto che registra l'URL ricevuto. */
    private function spyService(array $result = null): \ArrayObject
    {
        $seen = new \ArrayObject();
        $result = $result ?: ['ok' => false, 'status' => CintOutcomeService::STATUS_BLOCKED, 'reason' => 'x', 'invite_id' => null,
            'survey_id' => null, 'category' => null, 'outcome' => null, 'existing_outcome' => null, 'credit' => null];
        $this->app->instance(CintOutcomeService::class, new class($seen, $result) extends CintOutcomeService {
            private $seen;
            private $result;

            public function __construct($seen, $result)
            {
                $this->seen = $seen;
                $this->result = $result;
            }

            public function handleRedirect(string $url): array
            {
                $this->seen[] = $url;

                return $this->result;
            }
        });

        return $seen;
    }

    private function points(string $userId = 'U1'): int
    {
        return (int) DB::table('t_user_info')->where('user_id', $userId)->value('points');
    }

    private function assertError($response, int $http)
    {
        $response->assertStatus($http);
        $this->assertSame(['status' => 'error'], $response->json());
    }

    /*
    |--------------------------------------------------------------------------
    | Disattivazione e trasporto
    |--------------------------------------------------------------------------
    */

    public function test_rotta_con_limite_dedicato()
    {
        $route = Route::getRoutes()->getByName('cintExchange.redirect.bridge');
        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertContains('throttle:cint_redirect', $middleware);
        $this->assertNotContains('cint.bridge', $middleware);
        $this->assertSame('api/cint-exchange/redirect', $route->uri());
    }

    public function test_disattivato_senza_chiave_valida()
    {
        $id = $this->invite();
        $body = $this->redirect($id);
        foreach ([null, '', 'corta', ' ' . self::BRIDGE_KEY, self::HASH_KEY . str_repeat('x', 0), self::PID_KEY] as $key) {
            config(['cint_exchange.redirect_bridge.key' => $key]);
            if ($key === self::HASH_KEY) {
                config(['cint_exchange.hash_key' => $key]);
            }
            $sig = is_string($key) && $key !== '' ? RedirectBridgeAuthenticator::signature($key, (string) time(), $body) : null;
            $this->send($body, ['sig' => $sig])->assertStatus(404);
        }
        // chiave uguale alla Hash Key
        config(['cint_exchange.redirect_bridge.key' => str_repeat('h', 40), 'cint_exchange.hash_key' => str_repeat('h', 40)]);
        $this->assertFalse((new RedirectBridgeAuthenticator())->enabled());
        $this->assertNull(DB::table('cint_exchange_invites')->where('id', $id)->value('outcome'));
    }

    public function test_solo_post_https()
    {
        $seen = $this->spyService();
        $body = $this->redirect($this->invite());

        foreach (['GET', 'PUT', 'DELETE', 'PATCH'] as $method) {
            $this->send($body, [], self::URI, $method)->assertStatus(404);
        }
        $this->send($body, [], 'http://localhost/api/cint-exchange/redirect')->assertStatus(404);
        $this->assertCount(0, $seen);

        $this->send($body)->assertStatus(200);
        $this->assertCount(1, $seen);
    }

    public function test_payload_troppo_grande()
    {
        $seen = $this->spyService();
        $this->assertError($this->send(str_repeat('a', CintExchangeRedirectController::MAX_BODY_BYTES + 1)), 413);
        $this->assertCount(0, $seen);
    }

    /*
    |--------------------------------------------------------------------------
    | Autenticazione, scadenza, integrita'
    |--------------------------------------------------------------------------
    */

    public function test_firma_di_riferimento()
    {
        // vettore calcolato a parte: printf 'v1\n1766000000\nhttps://x' | openssl dgst -sha256 -hmac <chiave>
        $this->assertSame(
            'v1=' . hash_hmac('sha256', "v1\n1766000000\nhttps://x", self::BRIDGE_KEY),
            RedirectBridgeAuthenticator::signature(self::BRIDGE_KEY, '1766000000', 'https://x')
        );
        $this->assertMatchesRegularExpression('/^v1=[0-9a-f]{64}\z/', RedirectBridgeAuthenticator::signature(self::BRIDGE_KEY, '1', ''));
        $this->assertStringNotContainsString(self::BRIDGE_KEY, print_r(new RedirectBridgeAuthenticator(), true));
    }

    public function test_autenticazione_mancante_o_errata()
    {
        $seen = $this->spyService();
        $body = $this->redirect($this->invite());
        $ts = (string) time();
        $good = RedirectBridgeAuthenticator::signature(self::BRIDGE_KEY, $ts, $body);

        $cases = [
            'senza timestamp'      => ['no_ts' => true, 'ts' => $ts, 'sig' => $good],
            'timestamp non numerico' => ['ts' => 'abc', 'sig' => $good],
            'timestamp con segno'  => ['ts' => '+' . $ts, 'sig' => $good],
            'timestamp decimale'   => ['ts' => $ts . '.5', 'sig' => $good],
            'senza firma'          => ['sig' => null],
            'firma senza versione' => ['sig' => substr($good, 3)],
            'firma maiuscola'      => ['sig' => 'v1=' . strtoupper(substr($good, 3))],
            'firma v2'             => ['sig' => 'v2=' . substr($good, 3)],
            'firma troncata'       => ['sig' => substr($good, 0, -1)],
            'chiave sbagliata'     => ['sig' => RedirectBridgeAuthenticator::signature(strrev(self::BRIDGE_KEY), $ts, $body)],
            'firma di un altro ts' => ['ts' => (string) ($ts - 1), 'sig' => $good],
        ];
        foreach ($cases as $case => $headers) {
            $this->assertError($this->send($body, $headers), 401);
        }
        $this->assertCount(0, $seen, 'nessuna richiesta non autenticata arriva al servizio');
    }

    public function test_richieste_scadute_o_dal_futuro()
    {
        $seen = $this->spyService();
        $body = $this->redirect($this->invite());

        foreach ([-301, 301, -86400, 86400] as $delta) {
            $ts = (string) (time() + $delta);
            $this->assertError($this->send($body, ['ts' => $ts]), 401);
        }
        $this->assertCount(0, $seen);
        $this->assertSame(RedirectBridgeAuthenticator::R_EXPIRED, end($this->logs)[2]['reason']);

        foreach ([-290, 290] as $delta) {
            $this->send($body, ['ts' => (string) (time() + $delta)])->assertStatus(200);
        }
        $this->assertCount(2, $seen);

        $auth = new RedirectBridgeAuthenticator(self::BRIDGE_KEY, 300);
        $sig = RedirectBridgeAuthenticator::signature(self::BRIDGE_KEY, '1766000000', $body);
        $this->assertTrue($auth->verify('1766000000', $sig, $body, 1766000300)['ok']);
        $this->assertSame(RedirectBridgeAuthenticator::R_EXPIRED, $auth->verify('1766000000', $sig, $body, 1766000301)['reason']);
    }

    public function test_payload_alterato()
    {
        $seen = $this->spyService();
        $body = $this->redirect($this->invite());
        $ts = (string) time();
        $sig = RedirectBridgeAuthenticator::signature(self::BRIDGE_KEY, $ts, $body);

        $parts = explode('?', $body, 2);
        $params = explode('&', $parts[1]);
        $swapped = $params;
        list($swapped[0], $swapped[1]) = [$swapped[1], $swapped[0]];

        $altered = [
            'un byte cambiato'      => substr_replace($body, 'X', 40, 1),
            'parametri riordinati'  => $parts[0] . '?' . implode('&', $swapped),
            'codifica cambiata'     => str_replace('mid=CX1_', 'mid=CX1%5F', $body),
            'maiuscole nell\'host'  => str_replace('cint.millebytes.com', 'Cint.millebytes.com', $body),
            'spazio finale'         => $body . ' ',
            'a capo finale'         => $body . "\n",
            'parametro aggiunto'    => $body . '&x=1',
            'body vuoto'            => '',
        ];
        foreach ($altered as $case => $other) {
            $this->assertError($this->send($other, ['ts' => $ts, 'sig' => $sig]), 401);
        }
        $this->assertCount(0, $seen);
    }

    public function test_url_trasmesso_al_servizio_byte_per_byte()
    {
        $seen = $this->spyService();
        $raw = 'https://cint.millebytes.com/complete_it.php?survey_id=1&pid=a%2Bb&mid=CX1_5&x=%7e+%20&client_status=10&marketplace_status=3&hash=AbC-_';

        $this->send($raw)->assertStatus(200);

        $this->assertCount(1, $seen);
        $this->assertSame($raw, $seen[0]);
    }

    public function test_risposte_e_log_senza_dati_sensibili()
    {
        $this->openService();
        $id = $this->invite();
        $url = $this->redirect($id);
        $pid = (new CintInviteIdentity(self::PID_KEY))->pid('U1');
        $ts = (string) time();

        $responses = [
            $this->send($url, ['ts' => $ts, 'sig' => 'v1=' . str_repeat('0', 64)]),             // firma errata
            $this->send(str_replace('client_status=10', 'client_status=11', $url)),            // redirect Cint non valido
            $this->send($url),                                                                  // accreditato
        ];
        foreach ($responses as $r) {
            $dump = $r->getContent() . json_encode($r->headers->all());
            foreach ([$url, $pid, 'U1', self::BRIDGE_KEY, self::HASH_KEY, self::PID_KEY, 'millebytes', 'hash='] as $secret) {
                $this->assertStringNotContainsString($secret, $dump);
            }
        }
        $this->assertNotEmpty($this->logs);
        foreach ($this->logs as $entry) {
            $dump = $entry[1] . json_encode($entry[2]);
            foreach ([$url, $pid, 'U1', self::BRIDGE_KEY, self::HASH_KEY, self::PID_KEY, 'millebytes', 'hash=', 'v1='] as $secret) {
                $this->assertStringNotContainsString($secret, $dump, $entry[1]);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Esiti
    |--------------------------------------------------------------------------
    */

    public function test_bloccato_finche_la_firma_cint_non_e_confermata()
    {
        $this->assertFalse(CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED);
        $id = $this->invite();

        $r = $this->send($this->redirect($id));

        $r->assertStatus(200);
        $this->assertSame(['status' => 'blocked'], $r->json());
        $this->assertNull(DB::table('cint_exchange_invites')->where('id', $id)->value('outcome'));
        $this->assertSame(1000, $this->points());
        $this->assertSame(0, DB::table('t_user_history')->count());
    }

    public function test_accreditato_con_bytes_e_saldo_poi_gia_elaborato()
    {
        $this->openService();
        $id = $this->invite();
        $url = $this->redirect($id);

        $r = $this->send($url);
        $r->assertStatus(200);
        $this->assertSame(['status' => 'credited', 'bytes' => 260, 'balance' => 1260], $r->json());

        $r = $this->send($url);
        $this->assertSame(['status' => 'already_processed'], $r->json());
        $this->assertSame(1260, $this->points());
        $this->assertSame(1, DB::table('t_user_history')->count());
    }

    public function test_esiti_senza_incentivo()
    {
        $this->openService();
        $id = $this->invite();
        $url = $this->redirect($id, 'screenout', '23', '-1');

        $this->assertSame(['status' => 'no_incentive'], $this->send($url)->json());
        $this->assertSame(['status' => 'already_processed'], $this->send($url)->json());

        // completa con incentivo configurato a 0 Bytes: nessun incentivo, nessuna scrittura di accredito
        $id2 = $this->invite('U1', [], 260, 1, self::SURVEY + 1);
        DB::table('cint_sample_batch_surveys')->where('survey_id', self::SURVEY + 1)->update(['incentive_bytes' => 0]);
        $this->assertSame(['status' => 'no_incentive'], $this->send($this->redirect($id2))->json());
        $this->assertSame(0, (int) DB::table('cint_exchange_invites')->where('id', $id2)->value('credit_status'));
        $this->assertSame(1000, $this->points());
    }

    public function test_completa_senza_incentivo_configurato_in_verifica()
    {
        $this->openService();
        $id = $this->invite('U1', [], 0);   // nessuna riga di incentivo per (batch, survey)
        $url = $this->redirect($id);

        $this->assertSame(['status' => 'review'], $this->send($url)->json());
        $row = DB::table('cint_exchange_invites')->where('id', $id)->first();
        $this->assertSame(2, (int) $row->outcome);
        $this->assertSame(CintRewardService::STATUS_REVIEW, (int) $row->credit_status);
        $this->assertSame(['status' => 'review'], $this->send($url)->json(), 'ripetuto: resta in verifica');
        $this->assertSame(1000, $this->points());
        $this->assertSame(0, DB::table('t_user_history')->count());
    }

    public function test_configurazione_mancante_404_o_503()
    {
        $this->openService();
        $id = $this->invite();
        $url = $this->redirect($id);

        // 404: endpoint non attivo (manca la chiave del ponte), come una rotta inesistente
        config(['cint_exchange.redirect_bridge.key' => null]);
        $r = $this->send($url, ['sig' => RedirectBridgeAuthenticator::signature(self::BRIDGE_KEY, (string) time(), $url)]);
        $r->assertStatus(404);
        $this->assertNotSame(['status' => 'error'], $r->json(), 'il 404 non rivela l\'endpoint');

        // 503: endpoint attivo e richiesta autentica, ma manca una chiave necessaria all'elaborazione
        config(['cint_exchange.redirect_bridge.key' => self::BRIDGE_KEY]);
        $this->app->forgetInstance(CintOutcomeService::class);
        foreach (['cint_exchange.hash_key', 'cint_exchange.pid_key'] as $missing) {
            config(['cint_exchange.hash_key' => self::HASH_KEY, 'cint_exchange.pid_key' => self::PID_KEY, $missing => null]);
            $this->app->instance(CintOutcomeService::class, new class extends CintOutcomeService {
                protected function redirectRecordingEnabled(): bool
                {
                    return true;
                }
            });
            $this->assertError($this->send($url), 503);
        }
        $this->assertNull(DB::table('cint_exchange_invites')->where('id', $id)->value('outcome'));
        $this->assertSame(1000, $this->points());
        $reasons = array_column(array_column($this->logs, 2), 'reason');
        $this->assertContains('hash_key_unavailable', $reasons);
        $this->assertContains('pid_key_unavailable', $reasons);
    }

    public function test_esito_contrastante_gia_elaborato()
    {
        $this->openService();
        $id = $this->invite();
        $this->send($this->redirect($id));

        $r = $this->send($this->redirect($id, 'screenout', '23', '-1'));

        $this->assertSame(['status' => 'already_processed'], $r->json());
        $this->assertSame(2, (int) DB::table('cint_exchange_invites')->where('id', $id)->value('outcome'));
        $this->assertSame(1260, $this->points());
    }

    public function test_in_verifica()
    {
        $this->openService();
        // utente bannato
        $id = $this->invite('B1', [], 260, CintRewardService::USER_BANNED);
        $this->assertSame(['status' => 'review'], $this->send($this->redirect($id, 'complete', '3', '10', 'B1'))->json());
        // accredito gia' portato a "da verificare"
        $id2 = $this->invite('U1', ['outcome' => 2, 'outcome_at' => CintClock::sql(), 'credit_status' => 3, 'credit_started_at' => CintClock::sql()]);
        $this->assertSame(['status' => 'review'], $this->send($this->redirect($id2))->json());
        $this->assertSame(1000, $this->points('U1'));
        $this->assertSame(1000, $this->points('B1'));
    }

    public function test_redirect_cint_non_valido_o_non_riconosciuto()
    {
        $this->openService();
        $id = $this->invite();
        $url = $this->redirect($id);

        $this->assertError($this->send(str_replace('client_status=10', 'client_status=11', $url)), 422);   // firma Cint rotta
        $this->assertError($this->send($this->redirect($id, 'complete', '3', '11')), 422);                 // esito non riconosciuto
        $this->assertError($this->send($this->redirect(999999)), 422);                                      // invito inesistente
        $this->assertNull(DB::table('cint_exchange_invites')->where('id', $id)->value('outcome'));
    }

    public function test_errore_interno()
    {
        $this->app->instance(CintOutcomeService::class, new class extends CintOutcomeService {
            public function __construct()
            {
            }

            public function handleRedirect(string $url): array
            {
                throw new \RuntimeException('dettaglio interno ' . $url);
            }
        });
        $r = $this->send($this->redirect($this->invite()));

        $this->assertError($r, 500);
        $this->assertStringNotContainsString('dettaglio interno', json_encode($this->logs));
    }

    public function test_mappatura_degli_esiti()
    {
        $base = ['ok' => true, 'reason' => null, 'invite_id' => '1', 'survey_id' => '1', 'category' => null, 'outcome' => 2, 'existing_outcome' => null];
        $credit = function ($result, $reason = null, $bytes = 260, $new = 1260) {
            return ['result' => $result, 'reason' => $reason, 'bytes' => $bytes, 'new_level' => $new];
        };
        $cases = [
            [['status' => 'blocked', 'credit' => null], 200, 'blocked'],
            [['status' => 'conflict', 'credit' => null], 200, 'already_processed'],
            [['status' => 'rejected', 'credit' => null], 422, 'error'],
            [['status' => 'unrecognized', 'credit' => null], 422, 'error'],
            [['status' => 'error', 'credit' => null], 503, 'error'],
            [['status' => 'recorded', 'credit' => null], 200, 'no_incentive'],
            [['status' => 'duplicate', 'credit' => null], 200, 'already_processed'],
            [['status' => 'recorded', 'credit' => $credit('credited')], 200, 'credited'],
            [['status' => 'duplicate', 'credit' => $credit('already_credited')], 200, 'already_processed'],
            [['status' => 'duplicate', 'credit' => $credit('in_progress')], 200, 'already_processed'],
            [['status' => 'recorded', 'credit' => $credit('needs_review', 'user_banned')], 200, 'review'],
            [['status' => 'recorded', 'credit' => $credit('refused', 'incentive_zero')], 200, 'no_incentive'],
            [['status' => 'recorded', 'credit' => $credit('needs_review', 'incentive_not_found')], 200, 'review'],
            [['status' => 'recorded', 'credit' => $credit('refused', 'user_not_found')], 200, 'error'],
        ];
        foreach ($cases as $c) {
            list($http, $status, $extra) = CintExchangeRedirectController::map(array_merge($base, $c[0]));
            $this->assertSame([$c[1], $c[2]], [$http, $status], json_encode($c[0]));
            $this->assertSame($status === 'credited' ? ['bytes' => 260, 'balance' => 1260] : [], $extra);
        }
    }
}
