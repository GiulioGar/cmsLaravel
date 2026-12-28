<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintInviteAccessLink;
use App\Services\CintExchange\CintInviteStartService;
use App\Services\CintExchange\CintRedirectVerifier;
use App\Services\CintExchange\CintSampleBatchService;
use App\Services\CintExchange\CintSampleExportService;
use App\Services\CintExchange\OpportunityStore;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Esportazione CSV / Copia dei campioni Cint Exchange (CintSampleExportService, POST /cintExchange/campioni/{id}/esporta):
 * Supplier Link verificati (ensureLink: creati solo se assenti), redirect confrontati con quelli dell'account senza
 * modificarli, nessuna esportazione parziale, incentivo del campione, link individuali stabili, nessun sent_at.
 * Schema usa e getta; API Cint simulate con Http::fake (nessuna chiamata reale).
 */
class CintExchangeSampleExportTest extends TestCase
{
    const SCHEMA = 'cms_cintx_export_test';
    const SUPPLIER = '6942';
    const API = 'https://api.samplicio.us/Supply/v1/SupplierLinks/';
    const SID = '11111111-aaaa-4bbb-8ccc-222222222222';

    /** @var HttpRequest[] */
    private $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost']);
        URL::forceRootUrl('http://localhost');
        config([
            'cache.default' => 'array',
            'cint_exchange.settings_path' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cintx_export_settings_' . uniqid() . '.json',
            'cint_exchange.incentive.percent' => '25',
            'cint_exchange.demand.min_margin_per_1000' => 2.0,
            'cint_exchange.sampling.reservation_minutes' => 60,
            'cint_exchange.access_link_key' => 'access-link-key-di-prova-0123456789abcdef',
            'cint_exchange.hash_key' => 'FAKE-HASH-KEY-456',
            'cint_exchange.pid_key' => 'pid-key-di-prova-0123456789abcdef',
            'cint_exchange.api_key' => 'FAKE-API-KEY',
            'cint_exchange.api_url' => 'https://api.samplicio.us/',
            'cint_exchange.supplier_code' => self::SUPPLIER,
        ]);
        Cache::flush();
        $this->withoutMiddleware(ThrottleRequests::class);

        $base = config('database.connections.mysql');
        try {
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
            DB::connection('mysql')->statement('CREATE DATABASE `' . self::SCHEMA . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }
        config(['database.connections.cintx_export' => array_merge($base, ['database' => self::SCHEMA])]);
        config(['database.default' => 'cintx_export']);
        DB::purge('cintx_export');

        require_once base_path('database/migrations/2026_12_10_000001_create_cint_exchange_surveys_table.php');
        require_once base_path('database/migrations/2026_12_16_000001_create_cint_sample_tables.php');
        require_once base_path('database/migrations/2026_12_17_000002_add_credit_columns_to_cint_exchange_invites.php');
        (new \CreateCintExchangeSurveysTable())->up();
        (new \CreateCintSampleTables())->up();
        (new \AddCreditColumnsToCintExchangeInvites())->up();
        DB::statement('CREATE TABLE t_user_info (user_id VARCHAR(10) CHARACTER SET latin1 COLLATE latin1_swedish_ci PRIMARY KEY, gender SMALLINT NULL,
            province_id SMALLINT NULL, birth_date VARCHAR(20) NULL, active TINYINT NOT NULL DEFAULT 1, confirm TINYINT NOT NULL DEFAULT 1,
            email VARCHAR(100) NULL, first_name VARCHAR(100) NULL, token VARCHAR(100) NULL, points INT NULL DEFAULT 0)');
        DB::statement('CREATE TABLE t_user_invites (user_id VARCHAR(10) PRIMARY KEY, invites INT NOT NULL DEFAULT 1, updated_at DATETIME NULL)');

        $this->fakeCint();
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('cintx_export');
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
        } catch (\Throwable $e) {
            // schema mai creato
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ supporto

    /** Redirect predefiniti dell'account (come restituiti da Cint il 17/12/2026, accorciati dei campi di profilo). */
    public static function accountRedirects(): array
    {
        $q = function ($rpi) {
            return '?pid=[%PID%]&mid=[%MID%]' . ($rpi ? '&rpi=[%REVENUE%]' : '') . '&survey_id=[%RSFN%]&marketplace_status=[%InitialStatus%]'
                . '&client_status=[%ClientStatus%]&termed_qualification_id=[%TermedQualificationID%]&termed_quota_id=[%TermedQuotaID%]&42=[%AGE%]&43=[%GENDER%]&';
        };
        $base = 'https://cint.millebytes.com/';

        return [
            'SuccessLink'            => $base . 'complete_it.php' . $q(true),
            'OverQuotaLink'          => $base . 'quotafull_it.php' . $q(false),
            'FailureLink'            => $base . 'screenout_it.php' . $q(false),
            'QualityTerminationLink' => $base . 'screenout_it.php' . $q(false),
            'DefaultLink'            => $base . 'screenout_it.php' . $q(false),
        ];
    }

    private static function linkResponse(array $redirects)
    {
        return Http::response(['ApiResult' => 0, 'ApiResultCode' => 0, 'ApiMessages' => [], 'SupplierLink' => array_merge([
            'SupplierLinkTypeCode' => 'OWS', 'TrackingTypeCode' => 'NONE',
            'LiveLink' => 'https://www.samplicio.us/s/default.aspx?SID=' . self::SID . '&PID=',
            'TestLink' => 'https://www.samplicio.us/s/default.aspx?SID=' . self::SID . '&FIRID=X&SUMSTAT=1&PID=TEST',
        ], $redirects)], 200);
    }

    /**
     * Cint simulato. $bySurvey: survey => 'found' | 'absent' | 'error' | 'down' | array di redirect sostituiti.
     * Le survey non indicate hanno un link esistente con i redirect dell'account. Create risponde con i redirect dell'account.
     */
    private function fakeCint(array $bySurvey = []): void
    {
        $this->sent = [];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (HttpRequest $request) use ($bySurvey) {
            $this->sent[] = $request;
            $path = substr($request->url(), strlen(self::API));
            $parts = explode('/', $path);
            $action = $parts[0];
            $survey = $parts[1] ?? '';
            $mode = $bySurvey[$survey] ?? 'found';
            if ($request->method() === 'POST' && $action === 'Create') {
                return self::linkResponse(self::accountRedirects());
            }
            if ($request->method() !== 'GET' || $action !== 'BySurveyNumber') {
                return Http::response('richiesta non prevista', 599);
            }
            if ($mode === 'absent') {
                return Http::response(['ApiResult' => 2, 'ApiResultCode' => 2, 'ApiMessages' => ['Supplier link does not exist']], 404);
            }
            if ($mode === 'error') {
                return Http::response(['ApiResult' => 1, 'ApiResultCode' => 1, 'ApiMessages' => ['Survey closed']], 400);
            }
            if ($mode === 'down') {
                throw new \Illuminate\Http\Client\ConnectionException('timeout');
            }

            return self::linkResponse(is_array($mode) ? array_merge(self::accountRedirects(), $mode) : self::accountRedirects());
        });
    }

    private function methods(): array
    {
        return array_map(function (HttpRequest $r) {
            return $r->method() . ' ' . explode('/', substr($r->url(), strlen(self::API)))[0];
        }, $this->sent);
    }

    private function asUser()
    {
        return $this->withSession(['user' => (object) ['id' => 7, 'name' => 'Operatore']]);
    }

    private function export(int $batchId)
    {
        return $this->asUser()->postJson('/cintExchange/campioni/' . $batchId . '/esporta');
    }

    private function user(string $uid, array $attrs = []): void
    {
        DB::table('t_user_info')->insert(array_merge(['user_id' => $uid, 'gender' => 2, 'province_id' => 79,
            'birth_date' => now()->subYears(30)->toDateString(), 'email' => strtolower($uid) . '@example.test',
            'first_name' => 'Nome ' . $uid, 'token' => 'tok-' . $uid], $attrs));
    }

    /**
     * Campione costruito direttamente: $surveys = survey => [bytes, loi, [uid...]].
     */
    private function batch(array $surveys, int $status = CintSampleBatchService::PREPARED): int
    {
        $now = CintClock::sql();
        $id = (int) DB::table('cint_sample_batches')->insertGetId(['status' => $status, 'expires_at' => CintClock::sql(time() + 3600),
            'created_at' => $now, 'invites_count' => 0, 'surveys_count' => count($surveys)]);
        foreach ($surveys as $sid => list($bytes, $loi, $uids)) {
            DB::table('cint_sample_batch_surveys')->insert(['batch_id' => $id, 'survey_id' => $sid, 'revenue_per_interview' => 1.5,
                'currency_code' => 'EUR', 'length_of_interview' => $loi, 'conversion' => 0.3, 'eur_exchange_rate' => 1,
                'incentive_percent' => 25, 'incentive_bytes' => $bytes]);
            foreach ($uids as $uid) {
                if (!DB::table('t_user_info')->where('user_id', $uid)->exists()) {
                    $this->user($uid);
                }
                DB::table('cint_exchange_invites')->insert(['batch_id' => $id, 'survey_id' => $sid, 'user_id' => $uid, 'created_at' => $now]);
            }
        }

        return $id;
    }

    private function state(int $batchId): array
    {
        $b = DB::table('cint_sample_batches')->where('id', $batchId)->first();

        // ultimo valore: inviti con sent_at + campione con sent_at (deve restare 0: nessuna conferma d'invio automatica)
        return [(int) $b->status, (int) $b->export_count, $b->exported_at !== null,
            DB::table('cint_exchange_invites')->whereNotNull('sent_at')->count() + ($b->sent_at !== null ? 1 : 0)];
    }

    private function rows(string $csv): array
    {
        return array_map(function ($l) {
            return str_getcsv($l, ';');
        }, explode("\n", $csv));
    }

    /*
    |--------------------------------------------------------------------------
    | Percorso completo
    |--------------------------------------------------------------------------
    */

    public function test_campione_reale_esportato_con_incentivo_memorizzato_e_link_stabili()
    {
        // preparazione reale (simulazione + prenotazione), come nella pagina
        (new OpportunityStore())->store([[
            'survey_id' => 101, 'survey_name' => 'Studio cliente segreto', 'account_name' => 'Cliente', 'country_language' => 'ita_it',
            'is_live' => true, 'revenue_per_interview' => ['value' => '1.500000000', 'currency_code' => 'EUR'],
            'revenue_per_click' => 0.45, 'bid_length_of_interview' => 10, 'length_of_interview' => 12.4, 'bid_incidence' => 50,
            'conversion' => 0.3, 'total_client_entrants' => 100, 'overall_completes' => 30, 'total_remaining' => 40,
            'survey_quota_calc_type' => 'completes', 'survey_group_ids' => [7001],
            'survey_qualifications' => [['question_id' => 43, 'logical_operator' => 'OR', 'precodes' => ['2']]],
            'survey_quotas' => [['survey_quota_id' => 1, 'survey_quota_type' => 'Total', 'number_of_respondents' => 40, 'questions' => null]],
        ]], time());
        foreach (['DONNA1', 'DONNA2', 'DONNA3'] as $uid) {
            $this->user($uid);
        }
        $sim = $this->asUser()->postJson('/cintExchange/opportunita/simula', ['modalita' => 'auto'])->assertOk();
        $this->asUser()->postJson('/cintExchange/campioni/prepara', ['modalita' => 'auto', 'impronta' => $sim->json('summary.fingerprint')])->assertStatus(201);
        $batchId = (int) DB::table('cint_sample_batches')->value('id');
        $stored = (int) DB::table('cint_sample_batch_surveys')->value('incentive_bytes');
        $loi = DB::table('cint_sample_batch_surveys')->value('length_of_interview');
        $this->assertSame(370, $stored);

        $r = $this->export($batchId)->assertOk();
        $csv = $r->json('csv_text');
        $this->assertSame(base64_encode($csv), $r->json('csv_base64'), 'Download e Copia: stesso contenuto');
        $this->assertSame(3, $r->json('rows'));
        $this->assertStringContainsString('Nessuna email inviata', $r->json('message'));
        $this->assertMatchesRegularExpression('/^cint_campione_' . $batchId . '_\d{8}_\d{6}\.csv$/', $r->json('filename'));

        $rows = $this->rows($csv);
        $this->assertSame(['uid', 'email', 'firstName', 'genderSuffix', 'sid', 'prj', 'argo', 'bytes', 'loi', 'token', 'link'], $rows[0]);
        $this->assertCount(4, $rows);
        $links = new CintInviteAccessLink();
        foreach (array_slice($rows, 1) as $row) {
            list($uid, $email, $name, $suffix, $sid, $prj, $argo, $bytes, $rowLoi, $token, $link) = $row;
            $invite = DB::table('cint_exchange_invites')->where('user_id', $uid)->first();
            $this->assertSame([strtolower($uid) . '@example.test', 'Nome ' . $uid, 'a', '101', 'CX101', 'Sondaggio di opinione', '370', (string) (int) ceil((float) $loi), 'tok-' . $uid],
                [$email, $name, $suffix, $sid, $prj, $argo, $bytes, $rowLoi, $token]);
            $this->assertSame($links->url($invite), $link);
            $this->assertStringStartsWith('https://cint.millebytes.com/start.php?token=cxa1.' . $invite->id . '.', $link);
            $this->assertTrue($links->validateUrl($link)['ok']);
        }
        $this->assertStringNotContainsString('segreto', $csv, 'nome della survey Cint mai nel CSV');
        $this->assertSame([CintSampleBatchService::EXPORTED, 1, true, 0], $this->state($batchId));
        $this->assertSame(['GET BySurveyNumber'], $this->methods(), 'Supplier Link esistente: solo lettura');

        // incentivo e RPI cambiati dopo la preparazione: il CSV usa sempre quanto memorizzato nel campione
        config(['cint_exchange.incentive.percent' => '50']);
        DB::table(OpportunityStore::TABLE)->where('survey_id', 101)->update(['revenue_per_interview' => 9.99]);
        $again = $this->export($batchId)->assertOk();
        $this->assertSame($csv, $again->json('csv_text'), 'seconda esportazione identica: stessi link, stesso incentivo');
        $this->assertSame([CintSampleBatchService::EXPORTED, 2, true, 0], $this->state($batchId));
        $this->assertSame(370, (int) DB::table('cint_sample_batch_surveys')->value('incentive_bytes'));

        // gli esportati restano non inviati: start.php li rifiuta; e il blocco della firma resta
        $invite = DB::table('cint_exchange_invites')->first();
        $this->assertSame(['invalid', 'not_sent'], array_values(array_slice((new CintInviteStartService())->check($links->token($invite)), 0, 2)));
        $this->assertFalse(CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED);

        // elenco: esportato, ripetibile
        $list = $this->asUser()->getJson('/cintExchange/campioni')->assertOk()->json('html');
        $this->assertStringContainsString('Esporta di nuovo', $list);
        $this->assertStringContainsString('esportato 2 volte', $list);
    }

    public function test_supplier_link_assente_creato_una_volta_senza_redirect_personalizzati()
    {
        $this->fakeCint([201 => 'absent']);
        $id = $this->batch([201 => [300, 10, ['U1']], 202 => [250, 8.2, ['U2']]]);

        $r = $this->export($id)->assertOk();

        $this->assertSame(['GET BySurveyNumber', 'POST Create', 'GET BySurveyNumber'], $this->methods(), 'crea solo il link assente, nessun PUT');
        $create = $this->sent[1]->data();
        $this->assertSame(['SupplierLinkTypeCode' => 'OWS', 'TrackingTypeCode' => 'NONE'], $create, 'redirect non inviati: restano quelli dell\'account');
        $rows = $this->rows($r->json('csv_text'));
        $this->assertSame(['U1', '201', 'CX201', '300', '10'], [$rows[1][0], $rows[1][4], $rows[1][5], $rows[1][7], $rows[1][8]]);
        $this->assertSame(['U2', '202', 'CX202', '250', '9'], [$rows[2][0], $rows[2][4], $rows[2][5], $rows[2][7], $rows[2][8]]);
    }

    /*
    |--------------------------------------------------------------------------
    | Nessuna esportazione incompleta
    |--------------------------------------------------------------------------
    */

    public function test_redirect_diversi_bloccano_senza_modificarli()
    {
        $bad = self::accountRedirects();
        $cases = [
            'host diverso'          => ['SuccessLink' => str_replace('cint.millebytes.com', 'www.millebytes.com', $bad['SuccessLink'])],
            'script scambiato'      => ['OverQuotaLink' => str_replace('quotafull_it', 'screenout_it', $bad['OverQuotaLink'])],
            'pid mancante'          => ['FailureLink' => str_replace('pid=[%PID%]&', '', $bad['FailureLink'])],
            'stato senza segnaposto' => ['DefaultLink' => str_replace('[%InitialStatus%]', '3', $bad['DefaultLink'])],
            'redirect assente'      => ['QualityTerminationLink' => null],
        ];
        foreach ($cases as $name => $override) {
            $this->fakeCint([301 => $override]);
            $id = $this->batch([301 => [300, 10, ['R' . count($this->sent) . substr(md5($name), 0, 4)]]]);
            $r = $this->export($id)->assertStatus(422);
            $this->assertStringContainsString('Survey 301: i redirect del Supplier Link non corrispondono a quelli configurati su cint.millebytes.com', $r->json('message'), $name);
            $this->assertStringContainsString('Non vengono modificati', $r->json('message'));
            $this->assertArrayNotHasKey('csv_text', $r->json());
            $this->assertSame(['GET BySurveyNumber'], $this->methods(), "$name: nessun PUT Update, nessuna creazione");
            $this->assertSame([CintSampleBatchService::PREPARED, 0, false, 0], $this->state($id), $name);
        }
    }

    public function test_una_survey_in_errore_blocca_tutto_il_campione()
    {
        foreach (['error' => 'Cint ha rifiutato la richiesta del Supplier Link (HTTP 400)', 'down' => 'Cint non raggiungibile'] as $mode => $text) {
            $this->fakeCint([402 => $mode]);
            DB::table('cint_exchange_invites')->delete();
            DB::table('cint_sample_batch_surveys')->delete();
            $id = $this->batch([401 => [300, 10, ['A1' . $mode]], 402 => [300, 10, ['A2' . $mode]], 403 => [300, 10, ['A3' . $mode]]]);

            $r = $this->export($id)->assertStatus(422);

            $this->assertStringStartsWith('Survey 402: ' . $text, $r->json('message'));
            $this->assertStringEndsWith('Nessun file esportato.', $r->json('message'));
            $this->assertSame([CintSampleBatchService::PREPARED, 0, false, 0], $this->state($id), $mode);
        }
    }

    public function test_altri_motivi_di_blocco_con_messaggio_comprensibile()
    {
        $this->user('NOMAIL', ['email' => ' ']);
        $noMail = $this->batch([501 => [300, 10, ['NOMAIL', 'OK1']]]);
        $this->assertStringContainsString('1 iscritto del campione non ha più un profilo o un indirizzo email', $this->export($noMail)->assertStatus(422)->json('message'));

        $gone = $this->batch([502 => [300, 10, ['GONE1']]]);
        DB::table('t_user_info')->where('user_id', 'GONE1')->delete();
        $this->assertStringContainsString('non ha più un profilo', $this->export($gone)->assertStatus(422)->json('message'));

        $noBytes = $this->batch([503 => [0, 10, ['NB1']]]);
        $this->assertSame('Survey 503: incentivo del campione non disponibile. Esportazione annullata.', $this->export($noBytes)->assertStatus(422)->json('message'));

        $this->assertSame([], $this->sent, 'controlli locali prima di qualsiasi chiamata a Cint');

        config(['cint_exchange.access_link_key' => null]);
        $ok = $this->batch([504 => [300, 10, ['K1']]]);
        $this->assertStringContainsString('CINT_EXCHANGE_ACCESS_LINK_KEY', $this->export($ok)->assertStatus(422)->json('message'));
        $this->assertSame([], $this->sent);
        $this->assertSame([CintSampleBatchService::PREPARED, 0, false, 0], $this->state($ok));
    }

    public function test_stati_non_esportabili()
    {
        foreach ([CintSampleBatchService::SENT => 'inviato', CintSampleBatchService::CANCELLED => 'annullato'] as $status => $label) {
            $id = $this->batch([600 + $status => [300, 10, ['S' . $status]]], $status);
            $this->assertSame('Il campione è ' . $label . ': non può essere esportato.', $this->export($id)->assertStatus(422)->json('message'));
        }
        $expired = $this->batch([611 => [300, 10, ['EXP1']]]);
        DB::table('cint_sample_batches')->where('id', $expired)->update(['expires_at' => CintClock::sql(time() - 10)]);
        $this->assertStringContainsString('scaduto', $this->export($expired)->assertStatus(422)->json('message'));

        $this->export(999999)->assertStatus(404);
        $this->assertSame([], $this->sent);
    }

    public function test_esportazione_solo_con_sessione_del_cms()
    {
        $id = $this->batch([620 => [300, 10, ['G1']]]);
        $this->postJson('/cintExchange/campioni/' . $id . '/esporta')->assertStatus(302);
        $this->assertSame([CintSampleBatchService::PREPARED, 0, false, 0], $this->state($id));
        $this->assertSame([], $this->sent);
    }

    /*
    |--------------------------------------------------------------------------
    | Redirect e CSV
    |--------------------------------------------------------------------------
    */

    public function test_confronto_dei_redirect_con_quelli_dell_account()
    {
        $ok = self::accountRedirects();
        $this->assertSame([], CintSampleExportService::redirectProblems($ok));
        $tsfn = array_map(function ($u) {
            return str_replace('[%RSFN%]', '[%TSFN%]', $u);
        }, $ok);
        $this->assertSame([], CintSampleExportService::redirectProblems($tsfn), 'TSFN ammesso per survey_id');

        foreach ([
            'http'               => ['SuccessLink', str_replace('https://', 'http://', $ok['SuccessLink'])],
            'porta'              => ['SuccessLink', str_replace('millebytes.com/', 'millebytes.com:8443/', $ok['SuccessLink'])],
            'completa su screenout' => ['SuccessLink', $ok['FailureLink']],
            'mid ripetuto'       => ['FailureLink', $ok['FailureLink'] . 'mid=[%MID%]&'],
            'mid fisso'          => ['FailureLink', str_replace('[%MID%]', '123', $ok['FailureLink'])],
            'client_status assente' => ['DefaultLink', str_replace('&client_status=[%ClientStatus%]', '', $ok['DefaultLink'])],
            'hash gia presente'  => ['DefaultLink', $ok['DefaultLink'] . 'hash=abc'],
            'vuoto'              => ['OverQuotaLink', ''],
        ] as $name => list($key, $url)) {
            $problems = CintSampleExportService::redirectProblems([$key => $url] + $ok);
            $this->assertNotEmpty($problems, $name);
        }
        $this->assertCount(5, CintSampleExportService::redirectProblems([]));
    }

    public function test_csv_con_virgolette_come_gestione_campioni_e_ordine_stabile()
    {
        $this->user('Q2', ['first_name' => 'Anna; "Maria"', 'gender' => 1, 'token' => null]);
        $this->user('Q1', ['first_name' => "Riga\nnuova", 'gender' => null]);
        $id = $this->batch([702 => [300, null, ['Q2']], 701 => [300, 15, ['Q1']]]);

        $csv = $this->export($id)->assertOk()->json('csv_text');
        $lines = explode("\n", $csv);

        $this->assertCount(3, $lines, 'nessun a capo dentro i campi');
        $this->assertStringStartsWith('Q1;q1@example.test;Riga nuova;;701;CX701;Sondaggio di opinione;300;15;tok-Q1;https://cint.millebytes.com/start.php?token=cxa1.', $lines[1]);
        $this->assertStringStartsWith('Q2;q2@example.test;"Anna; ""Maria""";o;702;CX702;Sondaggio di opinione;300;;;https://', $lines[2]);
    }

    /*
    |--------------------------------------------------------------------------
    | Conferma d'invio (stato 2 -> 3, sent_at): nessuna email, nessuna chiamata a Cint
    |--------------------------------------------------------------------------
    */

    private function confirmSent(int $batchId, array $data = ['conferma' => true])
    {
        return $this->asUser()->postJson('/cintExchange/campioni/' . $batchId . '/conferma-invio', $data);
    }

    /** Campione gia' esportato e coerente (come dopo una vera esportazione). */
    private function exportedBatch(array $surveys): int
    {
        $id = $this->batch($surveys, CintSampleBatchService::EXPORTED);
        DB::table('cint_sample_batches')->where('id', $id)->update(['exported_at' => CintClock::sql(time() - 60), 'export_count' => 1,
            'invites_count' => DB::table('cint_exchange_invites')->where('batch_id', $id)->count()]);

        return $id;
    }

    private function snapshot(): array
    {
        return [DB::table('cint_sample_batches')->orderBy('id')->get()->toArray(), DB::table('cint_exchange_invites')->orderBy('id')->get()->toArray()];
    }

    public function test_conferma_invio_aggiorna_campione_e_inviti_insieme()
    {
        Mail::fake();
        $id = $this->exportedBatch([701 => [300, 10, ['C1', 'C2']], 702 => [250, 8, ['C3']]]);
        $other = $this->exportedBatch([703 => [300, 10, ['C4']]]);
        $links = new CintInviteAccessLink();
        $token = $links->token(DB::table('cint_exchange_invites')->where('batch_id', $id)->first());
        $this->assertSame('not_sent', array_values((new CintInviteStartService())->check($token))[1]);

        $list = $this->asUser()->getJson('/cintExchange/campioni')->assertOk()->json('html');
        $this->assertStringContainsString('data-cxb-confirm="' . $id . '"', $list);
        $this->assertStringContainsString('Questa funzione non invia email.', $list);
        $this->assertStringContainsString('sto per inviare subito le email', $list, 'conferma prima dell\'invio, non dopo');
        $this->assertStringContainsString('2 sondaggi del campione non sono più aperti', $list, 'survey assenti dal Feed segnalate');

        $r = $this->confirmSent($id)->assertOk()->assertJsonPath('invites', 3);
        $this->assertStringContainsString('3 inviti abilitati. Ora invia subito le email con il mailer: il CMS non le invia.', $r->json('message'));

        $b = DB::table('cint_sample_batches')->find($id);
        $this->assertSame(CintSampleBatchService::SENT, (int) $b->status);
        $this->assertEqualsWithDelta(time(), CintClock::timestamp($b->sent_at), 10, 'data in UTC');
        $this->assertNull($b->closed_at);
        $this->assertSame([$b->sent_at], DB::table('cint_exchange_invites')->where('batch_id', $id)->distinct()->pluck('sent_at')->all());
        $this->assertSame(3, DB::table('cint_exchange_invites')->where('batch_id', $id)->whereNull('outcome')->where('credit_status', 0)->count());
        $this->assertSame(CintSampleBatchService::EXPORTED, (int) DB::table('cint_sample_batches')->where('id', $other)->value('status'));
        $this->assertSame(1, DB::table('cint_exchange_invites')->where('batch_id', $other)->whereNull('sent_at')->count(), 'altri campioni invariati');

        // l'invito e' riconosciuto; resta fermo solo perche' la survey non e' nel Feed
        $this->assertSame('survey_missing', array_values((new CintInviteStartService())->check($token))[1]);

        $list = $this->asUser()->getJson('/cintExchange/campioni')->json('html');
        $this->assertStringNotContainsString('data-cxb-confirm="' . $id . '"', $list);
        $this->assertStringNotContainsString('data-cxb-export="' . $id . '"', $list);
        $this->assertStringContainsString('invio confermato il', $list);
        $this->assertStringNotContainsString('Prenotazioni liberate', $this->asUser()->getJson('/cintExchange/campioni/' . $id)->json('html'));

        Mail::assertNothingSent();
        $this->assertSame([], $this->sent, 'nessuna chiamata a Cint');
        $this->assertSame(0, DB::table('t_user_invites')->count());
    }

    public function test_conferma_invio_ripetuta_non_modifica_nulla()
    {
        $id = $this->exportedBatch([711 => [300, 10, ['D1', 'D2']]]);
        $this->confirmSent($id)->assertOk();
        // date spostate indietro: una seconda conferma non deve riscriverle ne' allungare la validita' dei link
        $old = CintClock::sql(time() - 7200);
        DB::table('cint_sample_batches')->where('id', $id)->update(['sent_at' => $old]);
        DB::table('cint_exchange_invites')->where('batch_id', $id)->update(['sent_at' => $old]);
        $before = $this->snapshot();

        $this->assertStringContainsString('già stato confermato', $this->confirmSent($id)->assertStatus(409)->json('message'));
        $this->export($id)->assertStatus(422);
        $this->asUser()->postJson('/cintExchange/campioni/' . $id . '/annulla')->assertStatus(422);
        $this->assertEquals($before, $this->snapshot());
    }

    public function test_conferma_invio_solo_per_campioni_esportati()
    {
        $cases = [CintSampleBatchService::PREPARED => 'non è ancora stato esportato', CintSampleBatchService::CANCELLED => 'annullato', CintSampleBatchService::EXPIRED => 'scaduto'];
        foreach ($cases as $status => $text) {
            $id = $this->batch([720 + $status => [300, 10, ['E' . $status]]], $status);
            $before = $this->snapshot();
            $this->assertStringContainsString($text, $this->confirmSent($id)->assertStatus(422)->json('message'));
            $this->assertEquals($before, $this->snapshot());
        }
        $this->confirmSent(999999)->assertStatus(404);
    }

    public function test_conferma_invio_rifiuta_campioni_incoerenti()
    {
        $invite = function (array $attrs) {
            return function ($id) use ($attrs) {
                DB::table('cint_exchange_invites')->where('batch_id', $id)->limit(1)->update($attrs);
            };
        };
        $batch = function (array $attrs) {
            return function ($id) use ($attrs) {
                DB::table('cint_sample_batches')->where('id', $id)->update($attrs);
            };
        };
        $cases = [
            ['non corrispondono', $batch(['invites_count' => 3])],
            ['non risulta esportato', $batch(['exported_at' => null])],
            ['non risulta esportato', $batch(['export_count' => 0])],
            ['va verificato', $batch(['sent_at' => CintClock::sql()])],
            ['va verificato', $invite(['sent_at' => CintClock::sql()])],
            ['va verificato', $invite(['outcome' => 1])],
            ['va verificato', $invite(['credit_status' => 3])],
            ['non contiene inviti', function ($id) {
                DB::table('cint_exchange_invites')->where('batch_id', $id)->delete();
            }],
            ['Incentivo non disponibile', function ($id) {
                DB::table('cint_sample_batch_surveys')->where('batch_id', $id)->update(['incentive_bytes' => 0]);
            }],
        ];
        foreach ($cases as $n => list($text, $break)) {
            $id = $this->exportedBatch([740 + $n => [300, 10, ['F' . $n, 'G' . $n]]]);
            $break($id);
            $before = $this->snapshot();
            $this->assertStringContainsString($text, $this->confirmSent($id)->assertStatus(422)->json('message'), "caso $n");
            $this->assertEquals($before, $this->snapshot(), "caso $n: nessuna modifica");
        }
    }

    public function test_conferma_invio_annullata_per_intero_in_caso_di_errore()
    {
        $id = $this->exportedBatch([761 => [300, 10, ['H1', 'H2']]]);
        $before = $this->snapshot();
        // errore dopo l'aggiornamento del campione, sul secondo invito
        DB::unprepared("CREATE TRIGGER cx_test_fail BEFORE UPDATE ON cint_exchange_invites FOR EACH ROW
            BEGIN IF NEW.user_id = 'H2' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'errore di prova'; END IF; END");
        $this->assertStringContainsString('nessun dato modificato', $this->confirmSent($id)->assertStatus(500)->json('message'));
        $this->assertEquals($before, $this->snapshot());

        DB::unprepared('DROP TRIGGER cx_test_fail');
        $this->confirmSent($id)->assertOk();
    }

    public function test_conferma_invio_attende_il_blocco_di_un_altra_operazione()
    {
        $id = $this->exportedBatch([771 => [300, 10, ['I1']]]);
        $before = $this->snapshot();
        config(['database.connections.cintx_other' => config('database.connections.cintx_export')]);
        $other = DB::connection('cintx_other');
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            // un'altra operazione tiene il campione: la conferma non passa e non scrive nulla
            $other->beginTransaction();
            $other->table('cint_sample_batches')->where('id', $id)->lockForUpdate()->first();
            $this->confirmSent($id)->assertStatus(500);
            $this->assertEquals($before, $this->snapshot());
            // l'altra operazione e' un annullamento: la conferma successiva lo vede
            $other->table('cint_sample_batches')->where('id', $id)->update(['status' => CintSampleBatchService::CANCELLED]);
            $other->commit();
            $this->assertStringContainsString('annullato', $this->confirmSent($id)->assertStatus(422)->json('message'));
        } finally {
            DB::purge('cintx_other');
        }
        $this->assertSame(0, DB::table('cint_exchange_invites')->whereNotNull('sent_at')->count());
    }

    public function test_conferma_invio_richiede_conferma_esplicita_e_sessione()
    {
        $id = $this->exportedBatch([781 => [300, 10, ['L1']]]);
        foreach ([[], ['conferma' => false], ['conferma' => '0'], ['conferma' => 'no'], ['conferma' => ['1']]] as $data) {
            $this->confirmSent($id, $data)->assertStatus(422);
        }
        $this->app['session']->flush();
        $this->postJson('/cintExchange/campioni/' . $id . '/conferma-invio', ['conferma' => true])->assertStatus(302);
        $this->assertSame([CintSampleBatchService::EXPORTED, 1, true, 0], $this->state($id));
    }
}
