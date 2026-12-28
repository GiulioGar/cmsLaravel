<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintEntryLinkBuilder;
use App\Services\CintExchange\CintEntryLinkSigner;
use App\Services\CintExchange\CintInviteAccessLink;
use App\Services\CintExchange\CintInviteIdentity;
use App\Services\CintExchange\CintInviteStartService;
use App\Services\CintExchange\OpportunityStore;
use App\Services\CintExchange\RedirectBridgeAuthenticator;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Accesso al sondaggio da start.php: CintInviteStartService (verifiche, blocco, Entry Link) e l'endpoint
 * POST /api/cint-exchange/start (firma distinta "v1-start"). Schema usa e getta; Supplier Link simulati con
 * Http::fake (nessuna chiamata reale). Il blocco "firma dei redirect non confermata" si apre solo con una
 * sottoclasse di test.
 */
class CintInviteStartTest extends TestCase
{
    const SCHEMA = 'cms_cintx_start_test';
    const URI = 'https://localhost/api/cint-exchange/start';
    const ACCESS_KEY = 'access-link-key-di-prova-0123456789abcdef';
    const BRIDGE_KEY = 'bridge-key-di-prova-0123456789abcdefXYZ';
    const HASH_KEY = 'FAKE-HASH-KEY-456';
    const PID_KEY = 'pid-key-di-prova-0123456789abcdef';
    const SUPPLIER = '6942';
    const API = 'https://api.samplicio.us/Supply/v1/SupplierLinks/';
    const SID = '11111111-aaaa-4bbb-8ccc-222222222222';
    const SURVEY = 86470326;
    const EMAIL = 'Mario.Rossi@Example.it';

    /** @var HttpRequest[] */
    private $sent = [];
    /** @var array */
    private $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureLogs();
        config([
            'cint_exchange.access_link_key' => self::ACCESS_KEY,
            'cint_exchange.redirect_bridge.key' => self::BRIDGE_KEY,
            'cint_exchange.redirect_bridge.max_skew' => 300,
            'cint_exchange.hash_key' => self::HASH_KEY,
            'cint_exchange.pid_key' => self::PID_KEY,
            'cint_exchange.api_key' => 'FAKE-API-KEY',
            'cint_exchange.api_url' => 'https://api.samplicio.us/',
            'cint_exchange.supplier_code' => self::SUPPLIER,
            'cint_exchange.start.invite_valid_hours' => 168,
        ]);
        $base = config('database.connections.mysql');
        try {
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
            DB::connection('mysql')->statement('CREATE DATABASE `' . self::SCHEMA . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }
        config(['database.connections.cintx_start' => array_merge($base, ['database' => self::SCHEMA])]);
        config(['database.default' => 'cintx_start']);
        DB::purge('cintx_start');

        require_once base_path('database/migrations/2026_12_10_000001_create_cint_exchange_surveys_table.php');
        require_once base_path('database/migrations/2026_12_16_000001_create_cint_sample_tables.php');
        require_once base_path('database/migrations/2026_12_17_000001_rename_cint_invites_to_cint_exchange_invites.php');
        require_once base_path('database/migrations/2026_12_17_000002_add_credit_columns_to_cint_exchange_invites.php');
        (new \CreateCintExchangeSurveysTable())->up();
        (new \CreateCintSampleTables())->up();
        (new \RenameCintInvitesToCintExchangeInvites())->up();
        (new \AddCreditColumnsToCintExchangeInvites())->up();
        DB::statement("CREATE TABLE `t_user_info` (
              `user_id` varchar(10) NOT NULL DEFAULT '0', `points` int(11) DEFAULT 0, `active` tinyint(4) NOT NULL DEFAULT 1,
              `confirm` tinyint(4) NOT NULL DEFAULT 1, `email` varchar(255) DEFAULT NULL, `gender` smallint DEFAULT NULL,
              `province_id` smallint DEFAULT NULL, `birth_date` varchar(20) DEFAULT NULL, PRIMARY KEY (`user_id`)
            ) ENGINE=MyISAM DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci");

        $this->fakeCint();
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('cintx_start');
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
        } catch (\Throwable $e) {
            // schema mai creato
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ supporto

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

    /** Supplier Link simulato: 'found' (predefinito), 'absent', 'error'. Ogni richiesta viene registrata. */
    private function fakeCint(string $mode = 'found'): void
    {
        $this->sent = [];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (HttpRequest $request) use ($mode) {
            $this->sent[] = $request;
            if ($request->method() !== 'GET' || strpos($request->url(), self::API . 'BySurveyNumber/') !== 0) {
                return Http::response('richiesta non prevista', 599);
            }
            if ($mode === 'absent') {
                return Http::response(['ApiResult' => 2, 'ApiResultCode' => 2, 'ApiMessages' => ['Supplier link does not exist']], 404);
            }
            if ($mode === 'error') {
                return Http::response(['ApiResult' => 1, 'ApiResultCode' => 1, 'ApiMessages' => ['authorization_error']], 401);
            }
            $r = 'https://cint.millebytes.com/';
            $q = '?pid=[%PID%]&mid=[%MID%]';

            return Http::response(['ApiResult' => 0, 'ApiResultCode' => 0, 'ApiMessages' => [], 'SupplierLink' => [
                'SupplierLinkTypeCode' => 'OWS', 'TrackingTypeCode' => 'NONE',
                'LiveLink' => 'https://www.samplicio.us/s/default.aspx?SID=' . self::SID . '&PID=',
                'TestLink' => 'https://www.samplicio.us/s/default.aspx?SID=' . self::SID . '&FIRID=X&SUMSTAT=1&PID=TEST',
                'SuccessLink' => $r . 'complete_it.php' . $q, 'OverQuotaLink' => $r . 'quotafull_it.php' . $q,
                'FailureLink' => $r . 'screenout_it.php' . $q, 'QualityTerminationLink' => $r . 'screenout_it.php' . $q,
                'DefaultLink' => $r . 'screenout_it.php' . $q,
            ]], 200);
        });
    }

    private function feed(int $surveyId = self::SURVEY, array $extra = []): void
    {
        (new OpportunityStore())->store([array_merge([
            'survey_id' => $surveyId, 'survey_name' => 'Sondaggio', 'account_name' => 'Cliente', 'country_language' => 'ita_it',
            'study_type' => 'adhoc', 'industry' => 'other', 'is_live' => true,
            'revenue_per_interview' => ['value' => 1.5, 'currency_code' => 'EUR'], 'bid_length_of_interview' => 10, 'bid_incidence' => 50,
            'conversion' => 0.3, 'total_remaining' => 40, 'survey_quota_calc_type' => 'completes',
            'survey_qualifications' => [
                ['question_id' => 42, 'logical_operator' => 'OR', 'precodes' => ['25', '26', '40']],
                ['question_id' => 43, 'logical_operator' => 'OR', 'precodes' => ['2']],
            ],
            'survey_quotas' => [['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 40, 'questions' => null]],
        ], $extra)], time());
    }

    private function user(string $userId = 'U1', array $attrs = []): void
    {
        DB::table('t_user_info')->insert(array_merge(['user_id' => $userId, 'points' => 500, 'active' => 1, 'confirm' => 1,
            'email' => self::EMAIL, 'gender' => 2, 'province_id' => 79,
            'birth_date' => now()->subYears(25)->subDays(10)->toDateString()], $attrs));
    }

    /** Invito inviato (campione in stato 3) di un iscritto idoneo a una survey disponibile. */
    private function invite(array $attrs = [], int $batchStatus = 3, string $userId = 'U1', int $surveyId = self::SURVEY): string
    {
        if (!DB::table('t_user_info')->where('user_id', $userId)->exists()) {
            $this->user($userId);
        }
        if (!DB::table(OpportunityStore::TABLE)->where('survey_id', $surveyId)->exists()) {
            $this->feed($surveyId);
        }
        $batchId = (int) DB::table('cint_sample_batches')->insertGetId([
            'status' => $batchStatus, 'expires_at' => CintClock::sql(), 'created_at' => CintClock::sql(), 'sent_at' => CintClock::sql(),
        ]);

        return (string) DB::table('cint_exchange_invites')->insertGetId(array_merge([
            'batch_id' => $batchId, 'survey_id' => $surveyId, 'user_id' => $userId,
            'created_at' => CintClock::sql(time() - 7200), 'sent_at' => CintClock::sql(time() - 3600),
        ], $attrs));
    }

    private function token(string $id): string
    {
        return (new CintInviteAccessLink())->token(DB::table('cint_exchange_invites')->where('id', $id)->first());
    }

    /** Servizio con l'accesso reale aperto (solo nei test). */
    private function openService(int $validHours = null): CintInviteStartService
    {
        return new class(null, null, null, null, $validHours) extends CintInviteStartService {
            protected function accessEnabled(): bool
            {
                return true;
            }
        };
    }

    private function snapshot(): array
    {
        $rows = function ($table) {
            return DB::table($table)->get()->map(function ($r) {
                return (array) $r;
            })->all();
        };

        return [$rows('cint_exchange_invites'), $rows('cint_sample_batches'), $rows('t_user_info')];
    }

    private function bridgePost(string $body, string $operation = RedirectBridgeAuthenticator::OP_START, int $ts = null, string $uri = self::URI)
    {
        $ts = (string) ($ts !== null ? $ts : time());

        return $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CINT_BRIDGE_TIMESTAMP' => $ts,
            'HTTP_X_CINT_BRIDGE_SIGNATURE' => RedirectBridgeAuthenticator::signature(self::BRIDGE_KEY, $ts, $body, $operation),
        ], $body);
    }

    private function body(string $action, $token): string
    {
        return json_encode(['action' => $action, 'token' => $token]);
    }

    /*
    |--------------------------------------------------------------------------
    | Servizio: verifiche
    |--------------------------------------------------------------------------
    */

    public function test_invito_in_regola_pronto_senza_chiamate_ne_scritture()
    {
        $id = $this->invite();
        $before = $this->snapshot();

        $r = (new CintInviteStartService())->check($this->token($id));

        $this->assertSame(['status' => 'ready', 'reason' => null, 'invite_id' => $id, 'survey_id' => (string) self::SURVEY], $r);
        $this->assertSame([], $this->sent, 'nessuna chiamata a Cint nella verifica');
        $this->assertSame($before, $this->snapshot(), 'sola lettura');
    }

    public function test_invito_non_valido()
    {
        $id = $this->invite();
        $token = $this->token($id);
        $notSent = $this->invite(['sent_at' => null], 1, 'U2', 111);
        $exported = $this->invite([], 2, 'U3', 112);
        $cancelled = $this->invite([], 8, 'U4', 113);
        $s = new CintInviteStartService();

        foreach ([
            'firma alterata' => [substr($token, 0, -1) . (substr($token, -1) === 'A' ? 'B' : 'A'), 'signature_invalid'],
            'formato'        => ['abc', 'token_malformed'],
            'non stringa'    => [['x'], 'token_malformed'],
            'inesistente'    => ['cxa1.999999.' . substr($token, -43), 'invite_not_found'],
            'non inviato'    => [$this->token($notSent), 'not_sent'],
            'solo esportato' => [$this->token($exported), 'not_sent'],
            'annullato'      => [$this->token($cancelled), 'not_sent'],
        ] as $name => list($t, $reason)) {
            $r = $s->check($t);
            $this->assertSame('invalid', $r['status'], $name);
            $this->assertSame($reason, $r['reason'], $name);
        }
    }

    public function test_invito_gia_utilizzato_prevale_sulla_scadenza()
    {
        foreach ([1, 2, 3, 4, 5] as $outcome) {
            $id = $this->invite(['outcome' => $outcome, 'outcome_at' => CintClock::sql(), 'sent_at' => CintClock::sql(time() - 30 * 86400)], 3, 'U' . $outcome, 200 + $outcome);
            $this->assertSame(['used', 'outcome_recorded'], array_values(array_slice((new CintInviteStartService())->check($this->token($id)), 0, 2)), "esito $outcome");
        }
    }

    public function test_invito_accreditato_a_mano_senza_esito_non_riutilizzabile()
    {
        $n = 0;
        foreach ([['credit_status' => 1], ['credit_status' => 2, 'credited_at' => CintClock::sql(), 'history_id' => 10], ['credit_status' => 3], ['history_id' => 11]] as $attrs) {
            $n++;
            $id = $this->invite($attrs, 3, 'U' . $n, 250 + $n);
            $token = $this->token($id);
            foreach ([(new CintInviteStartService())->check($token), $this->openService()->check($token), $this->openService()->start($token)] as $r) {
                $this->assertSame(['used', 'credit_recorded'], [$r['status'], $r['reason']], json_encode($attrs));
                $this->assertArrayNotHasKey('url', $r);
            }
        }
        $this->assertSame([], $this->sent, 'nessuna chiamata a Cint');
        $ok = $this->invite([], 3, 'U9', 260);
        $this->assertSame('ready', (new CintInviteStartService())->check($this->token($ok))['status']);
    }

    public function test_invito_scaduto_al_limite_di_validita()
    {
        $now = time();
        $ok = $this->invite(['sent_at' => CintClock::sql($now - 168 * 3600)], 3, 'U1', 301);
        $old = $this->invite(['sent_at' => CintClock::sql($now - 168 * 3600 - 1)], 3, 'U2', 302);
        $s = new CintInviteStartService();

        $this->assertSame('ready', $s->check($this->token($ok), $now)['status'], 'esattamente al limite: valido');
        $this->assertSame('expired', $s->check($this->token($old), $now)['status']);

        config(['cint_exchange.start.invite_valid_hours' => 24]);
        $this->assertSame(24, (new CintInviteStartService())->validHours());
        $this->assertSame('expired', (new CintInviteStartService())->check($this->token($ok), $now)['status']);
        foreach ([0, -5, 99999] as $bad) {
            config(['cint_exchange.start.invite_valid_hours' => $bad]);
            $this->assertSame(168, (new CintInviteStartService())->validHours(), (string) $bad);
        }
    }

    public function test_iscritto_non_idoneo()
    {
        $cases = [
            'bannato'          => ['active' => 8],
            'disattivato'      => ['active' => 0],
            'non confermato'   => ['confirm' => 0],
            'minorenne'        => ['birth_date' => now()->subYears(17)->toDateString()],
            'nascita assente'  => ['birth_date' => null],
            'email assente'    => ['email' => null],
            'email non valida' => ['email' => 'senza-chiocciola'],
        ];
        $i = 0;
        foreach ($cases as $name => $attrs) {
            $uid = 'N' . (++$i);
            $this->user($uid, $attrs);
            $id = $this->invite([], 3, $uid, 400 + $i);
            $r = (new CintInviteStartService())->check($this->token($id));
            $this->assertSame('unavailable', $r['status'], $name);
            $this->assertStringStartsWith('user_', $r['reason'], $name);
        }
        $id = $this->invite([], 3, 'GONE', 499);
        DB::table('t_user_info')->where('user_id', 'GONE')->delete();
        $this->assertSame('user_not_eligible', (new CintInviteStartService())->check($this->token($id))['reason'], 'utente cancellato');
    }

    public function test_sondaggio_non_disponibile_secondo_il_feed()
    {
        $cases = [
            'chiuso'              => [['is_live' => false], 'survey_closed'],
            'esaurito'            => [['total_remaining' => 0, 'survey_quotas' => [['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 0, 'questions' => null]]], 'survey_not_sampleable'],
            'SEL'                 => [['survey_qualifications' => [['question_id' => 199411, 'logical_operator' => 'OR', 'precodes' => ['1']]]], 'survey_not_sampleable'],
            'profilo cambiato'    => [['survey_qualifications' => [['question_id' => 43, 'logical_operator' => 'OR', 'precodes' => ['1']]]], 'profile_mismatch'],
            'eta fuori target'    => [['survey_qualifications' => [['question_id' => 42, 'logical_operator' => 'OR', 'precodes' => ['50']]]], 'profile_mismatch'],
            'quota chiusa'        => [['survey_quotas' => [
                ['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 40, 'questions' => null],
                ['survey_quota_id' => 2, 'survey_quota_type' => 'Client', 'number_of_respondents' => 0, 'questions' => [['question_id' => 43, 'logical_operator' => 'OR', 'precodes' => ['2']]]],
            ]], 'profile_mismatch'],
        ];
        $i = 0;
        foreach ($cases as $name => list($extra, $reason)) {
            $survey = 500 + (++$i);
            $this->feed($survey, $extra);
            $id = $this->invite([], 3, 'U' . $i, $survey);
            $r = (new CintInviteStartService())->check($this->token($id));
            $this->assertSame(['unavailable', $reason], [$r['status'], $r['reason']], $name);
        }
        $id = $this->invite([], 3, 'UX', 599);
        DB::table(OpportunityStore::TABLE)->where('survey_id', 599)->delete();
        $this->assertSame('survey_missing', (new CintInviteStartService())->check($this->token($id))['reason']);
        $this->assertSame([], $this->sent);
    }

    public function test_chiave_dei_link_mancante_errore_temporaneo()
    {
        $id = $this->invite();
        $token = $this->token($id);
        config(['cint_exchange.access_link_key' => null]);

        $r = (new CintInviteStartService())->check($token);
        $this->assertSame('error', $r['status']);
        $this->assertStringNotContainsString(self::ACCESS_KEY, json_encode($r));
        $this->assertSame('error', (new CintInviteStartService())->start($token)['status']);
    }

    /*
    |--------------------------------------------------------------------------
    | Servizio: accesso
    |--------------------------------------------------------------------------
    */

    public function test_accesso_bloccato_finche_la_firma_non_e_confermata()
    {
        $id = $this->invite();
        $before = $this->snapshot();

        $r = (new CintInviteStartService())->start($this->token($id));

        $this->assertSame('blocked', $r['status']);
        $this->assertSame('signature_unconfirmed', $r['reason']);
        $this->assertArrayNotHasKey('url', $r);
        $this->assertSame([], $this->sent, 'nessuna chiamata a Cint con il blocco attivo');
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(\App\Services\CintExchange\CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED);
    }

    public function test_entry_link_individuale_firmato_dal_supplier_link_esistente()
    {
        $id = $this->invite();
        $before = $this->snapshot();

        $r = $this->openService()->start($this->token($id));

        $this->assertSame('redirect', $r['status']);
        $url = $r['url'];
        $this->assertCount(1, $this->sent);
        $this->assertSame('GET', $this->sent[0]->method(), 'solo lettura del Supplier Link');
        $this->assertSame(self::API . 'BySurveyNumber/' . self::SURVEY . '/' . self::SUPPLIER, $this->sent[0]->url());

        $pid = (new CintInviteIdentity())->pid('U1');
        $expected = 'https://www.samplicio.us/s/default.aspx?SID=' . self::SID . '&PID=' . $pid . '&MID=CX1_' . $id
            . '&cint_email=' . hash('sha256', 'mario.rossi@example.it') . '&42=25&43=2&';
        $this->assertSame($expected . 'hash=' . (new CintEntryLinkSigner(self::HASH_KEY))->hash($expected), $url);
        $this->assertStringNotContainsString('U1', str_replace($pid, '', $url));
        $this->assertStringNotContainsString('rossi', strtolower($url), 'email mai in chiaro');
        $this->assertStringNotContainsString('=79', $url, 'provincia non richiesta dal sondaggio: non inviata');
        $this->assertSame($before, $this->snapshot(), 'stato dell\'invito invariato');

        // stesso invito, stesso link
        $this->assertSame($url, $this->openService()->start($this->token($id))['url']);
    }

    public function test_qualificazioni_geografiche_solo_se_usate_dal_sondaggio()
    {
        $this->feed(700, ['survey_quotas' => [
            ['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 40, 'questions' => null],
            ['survey_quota_id' => 2, 'survey_quota_type' => 'Client', 'number_of_respondents' => 10, 'questions' => [['question_id' => 12429, 'logical_operator' => 'OR', 'precodes' => ['7']]]],
        ]]);
        $id = $this->invite([], 3, 'U1', 700);
        $url = $this->openService()->start($this->token($id))['url'];

        $this->assertStringContainsString('&42=25&43=2&12429=7&hash=', $url, 'regione (quota) si, macroarea e provincia no');
        $this->assertSame(['42', '43', '12429'], array_values(array_filter(array_map(function ($p) {
            return explode('=', $p)[0];
        }, explode('&', parse_url($url, PHP_URL_QUERY))), 'ctype_digit')));
    }

    public function test_supplier_link_assente_non_viene_creato()
    {
        $this->fakeCint('absent');
        $id = $this->invite();

        $r = $this->openService()->start($this->token($id));

        $this->assertSame(['unavailable', 'supplier_link_missing'], [$r['status'], $r['reason']]);
        $this->assertCount(1, $this->sent);
        $this->assertSame('GET', $this->sent[0]->method(), 'nessun POST Create');
    }

    public function test_errore_api_o_configurazione_errore_temporaneo()
    {
        $id = $this->invite();
        $this->fakeCint('error');
        $this->assertSame('error', $this->openService()->start($this->token($id))['status']);

        $this->fakeCint();
        config(['cint_exchange.hash_key' => null]);
        $this->assertSame('error', $this->openService()->start($this->token($id))['status'], 'Hash Key mancante');
        config(['cint_exchange.hash_key' => self::HASH_KEY, 'cint_exchange.supplier_code' => '']);
        $this->assertSame('error', $this->openService()->start($this->token($id))['status'], 'supplier code mancante');
    }

    public function test_start_rifa_tutte_le_verifiche_prima_di_chiamare_cint()
    {
        $used = $this->invite(['outcome' => 1, 'outcome_at' => CintClock::sql()], 3, 'U1', 801);
        $expired = $this->invite(['sent_at' => CintClock::sql(time() - 200 * 3600)], 3, 'U2', 802);
        $this->user('U3', ['active' => 8]);
        $banned = $this->invite([], 3, 'U3', 803);

        $s = $this->openService();
        $this->assertSame('used', $s->start($this->token($used))['status']);
        $this->assertSame('expired', $s->start($this->token($expired))['status']);
        $this->assertSame('unavailable', $s->start($this->token($banned))['status']);
        $this->assertSame('invalid', $s->start('cxa1.1.' . str_repeat('A', 43))['status']);
        $this->assertSame([], $this->sent);
    }

    /*
    |--------------------------------------------------------------------------
    | Endpoint
    |--------------------------------------------------------------------------
    */

    public function test_endpoint_disattivato_o_non_https_risponde_404()
    {
        $body = $this->body('check', 'x');
        $this->call('GET', self::URI)->assertStatus(404);
        $this->bridgePost($body, RedirectBridgeAuthenticator::OP_START, null, 'http://localhost/api/cint-exchange/start')->assertStatus(404);
        config(['cint_exchange.redirect_bridge.key' => null]);
        $this->bridgePost($body)->assertStatus(404);
        config(['cint_exchange.redirect_bridge.key' => self::HASH_KEY . str_repeat('x', 40)]);
        config(['cint_exchange.hash_key' => self::HASH_KEY . str_repeat('x', 40)]);
        $this->bridgePost($body)->assertStatus(404, 'chiave uguale alla Hash Key');
    }

    public function test_endpoint_firma_distinta_dai_redirect_scadenza_e_integrita()
    {
        $id = $this->invite();
        $body = $this->body('check', $this->token($id));

        $this->bridgePost($body)->assertOk()->assertExactJson(['status' => 'ready']);

        // firma dei redirect: non vale qui; firma start: non vale sul ponte dei redirect
        $this->bridgePost($body, RedirectBridgeAuthenticator::OP_REDIRECT)->assertStatus(401)->assertExactJson(['status' => 'error']);
        $this->bridgePost($body, RedirectBridgeAuthenticator::OP_START, null, 'https://localhost/api/cint-exchange/redirect')->assertStatus(401);

        $this->bridgePost($body, RedirectBridgeAuthenticator::OP_START, time() - 301)->assertStatus(401);
        $this->bridgePost($body, RedirectBridgeAuthenticator::OP_START, time() + 301)->assertStatus(401);

        $ts = (string) time();
        $this->call('POST', self::URI, [], [], [], [
            'HTTP_X_CINT_BRIDGE_TIMESTAMP' => $ts,
            'HTTP_X_CINT_BRIDGE_SIGNATURE' => RedirectBridgeAuthenticator::signature(self::BRIDGE_KEY, $ts, $body, 'start'),
        ], str_replace('"check"', '"start"', $body))->assertStatus(401, 'azione cambiata dopo la firma');

        $this->bridgePost(str_repeat('a', 1025))->assertStatus(413);
    }

    public function test_endpoint_body_non_valido_422()
    {
        foreach (['non json', json_encode(['action' => 'delete', 'token' => 'x']), json_encode(['token' => 'x']),
            json_encode(['action' => 'check', 'token' => 'x', 'user_id' => 'U1']), json_encode(['action' => ['check'], 'token' => 'x']), '[]'] as $body) {
            $this->bridgePost($body)->assertStatus(422)->assertExactJson(['status' => 'error']);
        }
    }

    public function test_endpoint_stati_e_risposta_essenziale()
    {
        $ok = $this->invite();
        $used = $this->invite(['outcome' => 2, 'outcome_at' => CintClock::sql()], 3, 'U2', 901);

        $this->bridgePost($this->body('check', $this->token($ok)))->assertOk()->assertExactJson(['status' => 'ready']);
        $this->bridgePost($this->body('start', $this->token($ok)))->assertOk()->assertExactJson(['status' => 'blocked']);
        $this->bridgePost($this->body('check', $this->token($used)))->assertOk()->assertExactJson(['status' => 'used']);
        $this->bridgePost($this->body('start', 'cxa1.1.' . str_repeat('A', 43)))->assertOk()->assertExactJson(['status' => 'invalid']);
        $this->bridgePost($this->body('check', null))->assertOk()->assertExactJson(['status' => 'invalid']);
        $this->assertSame([], $this->sent);

        $this->app->instance(CintInviteStartService::class, $this->openService());
        $r = $this->bridgePost($this->body('start', $this->token($ok)))->assertOk();
        $this->assertSame(['status', 'url'], array_keys($r->json()));
        $this->assertStringStartsWith('https://www.samplicio.us/s/default.aspx?SID=' . self::SID . '&PID=MB1_', $r->json('url'));
        $this->assertStringNotContainsString('\\/', $r->getContent());
        $this->assertSame('no-store, private', $r->headers->get('Cache-Control'));

        $okToken = $this->token($ok);
        config(['cint_exchange.access_link_key' => null]);
        $this->app->instance(CintInviteStartService::class, new CintInviteStartService());
        $this->bridgePost($this->body('check', $okToken))->assertStatus(503)->assertExactJson(['status' => 'error']);

        // log: nessun token, Entry Link, PID, user_id o email
        $dump = json_encode($this->logs);
        foreach (['cxa1.', 'samplicio', 'MB1_', '"U1"', '"U2"', 'example.it', hash('sha256', 'mario.rossi@example.it'), self::BRIDGE_KEY] as $secret) {
            $this->assertStringNotContainsString($secret, $dump, $secret);
        }
        $this->assertStringContainsString('Start bridge: richiesta elaborata', $dump);
    }
}
