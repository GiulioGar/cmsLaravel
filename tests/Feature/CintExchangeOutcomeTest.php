<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintEntryLinkSigner;
use App\Services\CintExchange\CintInviteIdentity;
use App\Services\CintExchange\CintOutcomeClassifier;
use App\Services\CintExchange\CintOutcomeService;
use App\Services\CintExchange\CintRedirectVerifier;
use App\Services\CintExchange\CintRewardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Registrazione degli esiti Cint Exchange da redirect (CintOutcomeService).
 *
 * Schema USA E GETTA come CintExchangeRewardTest (tabelle Cint dalle migration, t_user_info/t_user_history MyISAM).
 * Il blocco "firma non confermata" e' aperto SOLO da una sottoclasse di test (open()); il servizio reale resta
 * bloccato. Concorrenza con processi PHP separati. Nessuna chiamata API, nessun accesso a millebytesdb.
 */
class CintExchangeOutcomeTest extends TestCase
{
    const SCHEMA = 'cms_cintx_outcome_test';
    const WORKER = 'tests/cintExchange/outcome_worker.php';
    const HASH_KEY = 'FAKE-HASH-KEY-456';
    const PID_KEY = 'pid-key-di-prova-0123456789abcdef';
    const SURVEY = 86470326;

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
        config(['cint_exchange.hash_key' => self::HASH_KEY, 'cint_exchange.pid_key' => self::PID_KEY]);

        $base = config('database.connections.mysql');
        try {
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
            DB::connection('mysql')->statement('CREATE DATABASE `' . self::SCHEMA . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }
        config(['database.connections.cintx_outcome' => array_merge($base, ['database' => self::SCHEMA])]);
        config(['database.default' => 'cintx_outcome']);
        DB::purge('cintx_outcome');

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
            DB::purge('cintx_outcome');
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
        } catch (\Throwable $e) {
            // schema mai creato
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ dati e servizi

    /** Utente + batch con incentivo + invito inviato senza esito. */
    private function invite(string $userId = 'U1', int $surveyId = self::SURVEY, array $attrs = [], int $bytes = 260): int
    {
        if (!DB::table('t_user_info')->where('user_id', $userId)->exists()) {
            DB::table('t_user_info')->insert(['user_id' => $userId, 'points' => 1000]);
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

    /** Redirect firmato come lo presume CintRedirectVerifier. */
    private function url(int $inviteId, string $endpoint, string $ms, string $cs, array $over = []): string
    {
        $p = array_merge([
            'pid' => (new CintInviteIdentity(self::PID_KEY))->pid('U1'),
            'mid' => CintInviteIdentity::mid($inviteId),
            'survey_id' => (string) (DB::table('cint_exchange_invites')->where('id', $inviteId)->value('survey_id') ?: self::SURVEY),
            'marketplace_status' => $ms,
            'client_status' => $cs,
        ], $over);
        $query = [];
        foreach ($p as $k => $v) {
            $query[] = $k . '=' . $v;
        }

        return (new CintEntryLinkSigner(self::HASH_KEY))->sign('https://cint.millebytes.com/' . $endpoint . '_it.php?' . implode('&', $query));
    }

    private function complete(int $id, array $over = []): string
    {
        return $this->url($id, 'complete', '3', '10', $over);
    }

    private function screenout(int $id, array $over = []): string
    {
        return $this->url($id, 'screenout', '23', '-1', $over);
    }

    private function args(): array
    {
        return [
            new CintRedirectVerifier(new CintEntryLinkSigner(self::HASH_KEY)),
            new CintOutcomeClassifier(),
            new CintInviteIdentity(self::PID_KEY),
            new CintRewardService(),
        ];
    }

    /** Servizio reale: blocco attivo. */
    private function blocked(): CintOutcomeService
    {
        return new CintOutcomeService(...$this->args());
    }

    /** Solo test: blocco aperto, come sara' con la firma confermata. */
    private function open(): CintOutcomeService
    {
        $a = $this->args();

        return new class($a[0], $a[1], $a[2], $a[3]) extends CintOutcomeService {
            protected function redirectRecordingEnabled(): bool
            {
                return true;
            }
        };
    }

    private function row(int $id)
    {
        return DB::table('cint_exchange_invites')->where('id', $id)->first();
    }

    private function points(string $userId = 'U1'): int
    {
        return (int) DB::table('t_user_info')->where('user_id', $userId)->value('points');
    }

    private function assertUntouched(int $id): void
    {
        $r = $this->row($id);
        $this->assertNull($r->outcome);
        $this->assertNull($r->outcome_at);
        $this->assertSame(0, (int) $r->credit_status);
        $this->assertSame(1000, $this->points());
        $this->assertSame(0, DB::table('t_user_history')->count());
    }

    /*
    |--------------------------------------------------------------------------
    | Blocco finche' la firma non e' confermata
    |--------------------------------------------------------------------------
    */

    public function test_blocco_attivo_nessuna_scrittura_ne_accredito()
    {
        $this->assertFalse(CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED);
        $id = $this->invite();

        foreach ([$this->complete($id), $this->screenout($id), $this->url($id, 'quotafull', '40', '-1')] as $url) {
            $r = $this->blocked()->handleRedirect($url);
            $this->assertSame(CintOutcomeService::STATUS_BLOCKED, $r['status']);
            $this->assertSame(CintOutcomeClassifier::W_SIGNATURE_UNCONFIRMED, $r['reason']);
            $this->assertFalse($r['ok']);
            $this->assertNull($r['credit']);
        }
        $this->assertUntouched($id);
    }

    public function test_blocco_non_aggirabile_da_configurazione_o_ambiente()
    {
        $id = $this->invite();
        config(['cint_exchange.signature_scheme_confirmed' => true, 'cint_exchange.redirect_recording' => true, 'app.env' => 'local']);
        putenv('CINT_EXCHANGE_SIGNATURE_CONFIRMED=1');
        try {
            $r = $this->blocked()->handleRedirect($this->complete($id));
        } finally {
            putenv('CINT_EXCHANGE_SIGNATURE_CONFIRMED');
        }

        $this->assertSame(CintOutcomeService::STATUS_BLOCKED, $r['status']);
        $this->assertUntouched($id);

        // il servizio non legge configurazione o ambiente per il blocco
        $src = file_get_contents(app_path('Services/CintExchange/CintOutcomeService.php'));
        $this->assertDoesNotMatchRegularExpression('/\b(config|env|getenv|app)\s*\(|request\(|\$_(GET|POST|SERVER|ENV)/', $src);
    }

    public function test_bloccato_ma_valuta_comunque_validita_ed_esito()
    {
        $id = $this->invite();

        $r = $this->blocked()->handleRedirect($this->complete($id));
        $this->assertSame(CintOutcomeClassifier::COMPLETE, $r['category']);
        $this->assertSame(2, $r['outcome']);

        $this->assertSame(CintOutcomeService::STATUS_REJECTED, $this->blocked()->handleRedirect($this->complete($id, ['pid' => 'MB1_' . str_repeat('0', 64)]))['status']);
        $this->assertSame(CintOutcomeService::STATUS_UNRECOGNIZED, $this->blocked()->handleRedirect($this->url($id, 'complete', '3', '11'))['status']);
        $this->assertUntouched($id);
    }

    /*
    |--------------------------------------------------------------------------
    | Identificazione dell'invito (con blocco aperto: i rifiuti vengono prima)
    |--------------------------------------------------------------------------
    */

    public function test_redirect_non_verificato_rifiutato()
    {
        $id = $this->invite();
        $url = $this->complete($id);
        $tampered = str_replace('client_status=10', 'client_status=11', $url);

        $r = $this->open()->handleRedirect($tampered);
        $this->assertSame(CintOutcomeService::STATUS_REJECTED, $r['status']);
        $this->assertSame('redirect_signature_invalid', $r['reason']);

        $r = $this->open()->handleRedirect(substr($url, 0, strpos($url, '&hash=')));
        $this->assertSame('redirect_signature_missing', $r['reason']);
        $this->assertUntouched($id);
    }

    public function test_invito_inesistente_non_inviato_survey_o_pid_diversi()
    {
        $id = $this->invite();
        $unsent = $this->invite('U1', self::SURVEY + 1, ['sent_at' => null]);
        $other = $this->invite('U2');

        $cases = [
            'invite_not_found' => $this->complete(999999),
            'invite_not_sent'  => $this->complete($unsent, ['survey_id' => (string) (self::SURVEY + 1)]),
            'survey_mismatch'  => $this->complete($id, ['survey_id' => (string) (self::SURVEY + 1)]),
            'pid_mismatch'     => $this->complete($other),   // PID di U1 sull'invito di U2
        ];
        foreach ($cases as $reason => $url) {
            $r = $this->open()->handleRedirect($url);
            $this->assertSame(CintOutcomeService::STATUS_REJECTED, $r['status'], $reason);
            $this->assertSame($reason, $r['reason']);
            $this->assertNull($r['credit']);
        }
        foreach ([$id, $unsent, $other] as $i) {
            $this->assertNull($this->row($i)->outcome);
        }
        $this->assertSame(0, DB::table('t_user_history')->count());
    }

    public function test_chiave_pid_mancante_errore_senza_scrittura()
    {
        $id = $this->invite();
        $a = $this->args();
        $service = new class($a[0], $a[1], new CintInviteIdentity(''), $a[3]) extends CintOutcomeService {
            protected function redirectRecordingEnabled(): bool
            {
                return true;
            }
        };
        config(['cint_exchange.pid_key' => null]);

        $r = $service->handleRedirect($this->complete($id));
        $this->assertSame(CintOutcomeService::STATUS_ERROR, $r['status']);
        $this->assertSame('pid_key_unavailable', $r['reason']);
        $this->assertUntouched($id);
    }

    /*
    |--------------------------------------------------------------------------
    | Registrazione (blocco aperto)
    |--------------------------------------------------------------------------
    */

    public function test_esiti_registrati_con_la_numerazione_confermata()
    {
        $cases = [
            ['screenout', '23', '-1', 1],
            ['quotafull', '40', '-1', 3],
            ['screenout', '3', '30', 4],
            ['complete', '3', '70', 5],   // proof complete = altro
        ];
        foreach ($cases as $n => $c) {
            $id = $this->invite('U1', self::SURVEY + 10 + $n);
            $r = $this->open()->handleRedirect($this->url($id, $c[0], $c[1], $c[2]));
            $this->assertSame(CintOutcomeService::STATUS_RECORDED, $r['status'], implode('/', $c));
            $this->assertTrue($r['ok']);
            $this->assertSame($c[3], $r['outcome']);
            $this->assertNull($r['credit'], 'nessun accredito per esiti diversi dalla completa');
            $row = $this->row($id);
            $this->assertSame($c[3], (int) $row->outcome);
            $this->assertNotNull($row->outcome_at);
            $this->assertSame(0, (int) $row->credit_status);
        }
        $this->assertSame(1000, $this->points());
        $this->assertSame(0, DB::table('t_user_history')->count());
    }

    public function test_esito_non_riconosciuto_non_registrato()
    {
        $id = $this->invite();
        foreach ([$this->url($id, 'complete', '3', '11'), $this->url($id, 'complete', '23', '-1'), $this->url($id, 'screenout', '999', '-1')] as $url) {
            $r = $this->open()->handleRedirect($url);
            $this->assertSame(CintOutcomeService::STATUS_UNRECOGNIZED, $r['status']);
            $this->assertNull($r['outcome']);
        }
        $this->assertUntouched($id);
    }

    public function test_completa_registrata_e_accreditata()
    {
        $id = $this->invite();

        $r = $this->open()->handleRedirect($this->complete($id));

        $this->assertSame(CintOutcomeService::STATUS_RECORDED, $r['status']);
        $this->assertSame(2, (int) $this->row($id)->outcome);
        $this->assertSame(CintRewardService::RESULT_CREDITED, $r['credit']['result']);
        $this->assertSame(1260, $this->points());
        $this->assertSame(CintRewardService::STATUS_CREDITED, (int) $this->row($id)->credit_status);
        $this->assertSame(1, DB::table('t_user_history')->where('codice2', CintRewardService::historyKey($id))->count());
    }

    public function test_completa_duplicata_un_solo_accredito()
    {
        $id = $this->invite();
        $url = $this->complete($id);
        $this->open()->handleRedirect($url);
        $outcomeAt = $this->row($id)->outcome_at;

        $r = $this->open()->handleRedirect($url);

        $this->assertSame(CintOutcomeService::STATUS_DUPLICATE, $r['status']);
        $this->assertTrue($r['ok']);
        $this->assertSame(CintRewardService::RESULT_ALREADY_CREDITED, $r['credit']['result']);
        $this->assertSame(1260, $this->points());
        $this->assertSame(1, DB::table('t_user_history')->count());
        $this->assertSame($outcomeAt, $this->row($id)->outcome_at, 'outcome_at del primo esito conservato');
    }

    public function test_duplicato_riprende_un_accredito_mancato()
    {
        // completa gia' registrata ma accredito mai partito (es. processo interrotto tra i due passi)
        $id = $this->invite('U1', self::SURVEY, ['outcome' => 2, 'outcome_at' => CintClock::sql()]);

        $r = $this->open()->handleRedirect($this->complete($id));

        $this->assertSame(CintOutcomeService::STATUS_DUPLICATE, $r['status']);
        $this->assertSame(CintRewardService::RESULT_CREDITED, $r['credit']['result']);
        $this->assertSame(1260, $this->points());
    }

    public function test_duplicato_ritenta_l_accredito_solo_con_credit_status_zero()
    {
        $cases = [
            CintRewardService::STATUS_PROCESSING => [CintRewardService::RESULT_IN_PROGRESS, []],
            CintRewardService::STATUS_CREDITED   => [CintRewardService::RESULT_ALREADY_CREDITED, ['history_id' => 777001, 'credited_at' => CintClock::sql()]],
            CintRewardService::STATUS_REVIEW     => [CintRewardService::RESULT_NEEDS_REVIEW, []],
        ];
        $n = 0;
        foreach ($cases as $status => $c) {
            $survey = self::SURVEY + 20 + $n++;
            $id = $this->invite('U1', $survey, array_merge([
                'outcome' => 2, 'outcome_at' => CintClock::sql(), 'credit_status' => $status, 'credit_started_at' => CintClock::sql(),
            ], $c[1]));
            $before = $this->row($id);

            foreach ([1, 2] as $attempt) {
                $r = $this->open()->handleRedirect($this->complete($id));
                $this->assertSame(CintOutcomeService::STATUS_DUPLICATE, $r['status'], "credit_status $status");
                $this->assertSame($c[0], $r['credit']['result'], "credit_status $status, tentativo $attempt");
            }
            $after = $this->row($id);
            $this->assertSame($status, (int) $after->credit_status, 'stato di accredito invariato');
            $this->assertSame($before->credit_started_at, $after->credit_started_at);
            $this->assertSame($before->history_id, $after->history_id);
        }
        $this->assertSame(1000, $this->points(), 'nessun incremento del saldo');
        $this->assertSame(0, DB::table('t_user_history')->count());

        // controprova: con credit_status 0 il duplicato accredita, una sola volta
        $id = $this->invite('U1', self::SURVEY + 30, ['outcome' => 2, 'outcome_at' => CintClock::sql()]);
        $this->assertSame(CintRewardService::RESULT_CREDITED, $this->open()->handleRedirect($this->complete($id))['credit']['result']);
        $this->assertSame(CintRewardService::RESULT_ALREADY_CREDITED, $this->open()->handleRedirect($this->complete($id))['credit']['result']);
        $this->assertSame(1260, $this->points());
    }

    public function test_utente_bannato_completa_registrata_accredito_a_verifica()
    {
        DB::table('t_user_info')->insert(['user_id' => 'U1', 'points' => 1000, 'active' => CintRewardService::USER_BANNED]);
        $id = $this->invite();

        $r = $this->open()->handleRedirect($this->complete($id));

        $this->assertSame(CintOutcomeService::STATUS_RECORDED, $r['status']);
        $this->assertTrue($r['ok']);
        $this->assertSame(2, (int) $this->row($id)->outcome, 'completa registrata normalmente');
        $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $r['credit']['result']);
        $this->assertSame('user_banned', $r['credit']['reason']);
        $this->assertSame(CintRewardService::STATUS_REVIEW, (int) $this->row($id)->credit_status);
        $this->assertNotNull($this->row($id)->credit_started_at);
        $this->assertSame(1000, $this->points());
        $this->assertSame(0, DB::table('t_user_history')->count());

        // ripetizione: resta a verifica, nessun Byte
        $r = $this->open()->handleRedirect($this->complete($id));
        $this->assertSame(CintOutcomeService::STATUS_DUPLICATE, $r['status']);
        $this->assertSame('marked_for_review', $r['credit']['reason']);
        $this->assertSame(1000, $this->points());
        $this->assertCount(1, (new CintRewardService())->pendingReview());
    }

    public function test_esito_contrastante_non_sovrascritto_ne_stornato()
    {
        // completa accreditata, poi arriva uno screenout
        $id = $this->invite();
        $this->open()->handleRedirect($this->complete($id));

        $r = $this->open()->handleRedirect($this->screenout($id));
        $this->assertSame(CintOutcomeService::STATUS_CONFLICT, $r['status']);
        $this->assertFalse($r['ok']);
        $this->assertSame(1, $r['outcome']);
        $this->assertSame(2, $r['existing_outcome']);
        $this->assertSame(2, (int) $this->row($id)->outcome);
        $this->assertSame(CintRewardService::STATUS_CREDITED, (int) $this->row($id)->credit_status);
        $this->assertSame(1260, $this->points(), 'nessuno storno');

        // screenout registrato, poi arriva una completa: nessun accredito
        $id2 = $this->invite('U1', self::SURVEY + 2);
        $this->open()->handleRedirect($this->screenout($id2, ['survey_id' => (string) (self::SURVEY + 2)]));
        $r = $this->open()->handleRedirect($this->complete($id2, ['survey_id' => (string) (self::SURVEY + 2)]));
        $this->assertSame(CintOutcomeService::STATUS_CONFLICT, $r['status']);
        $this->assertNull($r['credit']);
        $this->assertSame(1, (int) $this->row($id2)->outcome);
        $this->assertSame(1260, $this->points());

        Log::shouldHaveReceived('warning')->with('Cint Exchange: esito contrastante non registrato', \Mockery::type('array'))->twice();
    }

    public function test_completa_senza_incentivo_registrata_e_a_verifica()
    {
        $id = $this->invite('U1', self::SURVEY, [], 0);

        $r = $this->open()->handleRedirect($this->complete($id));

        $this->assertSame(CintOutcomeService::STATUS_RECORDED, $r['status']);
        $this->assertSame(2, (int) $this->row($id)->outcome);
        $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $r['credit']['result']);
        $this->assertSame('incentive_not_found', $r['credit']['reason']);
        $this->assertSame(CintRewardService::STATUS_REVIEW, (int) $this->row($id)->credit_status);
        $this->assertSame(1000, $this->points());
        $this->assertSame(0, DB::table('t_user_history')->count());
        Log::shouldHaveReceived('warning')->with('Cint Exchange: completa registrata senza accredito', \Mockery::type('array'))->once();
    }

    public function test_rifiutato_dentro_una_transazione()
    {
        $id = $this->invite();
        DB::beginTransaction();
        try {
            $this->open()->handleRedirect($this->complete($id));
            $this->fail('attesa LogicException');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('transazione', $e->getMessage());
        } finally {
            DB::rollBack();
        }
        $this->assertUntouched($id);
    }

    public function test_log_senza_url_pid_user_id_o_chiavi()
    {
        $id = $this->invite();
        $url = $this->complete($id);
        $pid = (new CintInviteIdentity(self::PID_KEY))->pid('U1');
        $calls = [];
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical'] as $level) {
            Log::shouldReceive($level)->andReturnUsing(function (...$args) use (&$calls) {
                $calls[] = $args[0] . json_encode(isset($args[1]) ? $args[1] : []);
            });
        }

        $this->open()->handleRedirect($this->complete($id, ['survey_id' => '1']));   // rifiuto
        $this->open()->handleRedirect($this->url($id, 'complete', '3', '11'));       // non riconosciuto
        $this->open()->handleRedirect($url);
        $this->open()->handleRedirect($this->screenout($id));                         // conflitto

        $this->assertGreaterThanOrEqual(3, count($calls));
        foreach ($calls as $dump) {
            foreach ([$url, $pid, 'U1', self::HASH_KEY, self::PID_KEY, 'hash=', 'millebytes'] as $secret) {
                $this->assertStringNotContainsString($secret, $dump);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Concorrenza (processi separati, blocco aperto solo nel worker di test)
    |--------------------------------------------------------------------------
    */

    private function runWorkers(array $urlLists): array
    {
        $start = microtime(true) + 2.5;
        $procs = [];
        foreach ($urlLists as $urls) {
            $cmd = '"' . PHP_BINARY . '" "' . base_path(self::WORKER) . '" ' . self::SCHEMA . ' '
                . implode(',', array_map('base64_encode', $urls)) . ' ' . sprintf('%.6F', $start);
            $pipes = [];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), null, ['bypass_shell' => true]);
            $this->assertIsResource($p);
            $procs[] = [$p, $pipes];
        }
        $results = [];
        foreach ($procs as $i => $item) {
            list($p, $pipes) = $item;
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), "processo $i: $stderr");
            $decoded = json_decode($stdout, true);
            $this->assertIsArray($decoded, "processo $i: $stdout $stderr");
            foreach ($decoded as $r) {
                $results[] = $r;
            }
        }

        return $results;
    }

    public function test_concorrenza_stessa_completa_un_solo_accredito()
    {
        $id = $this->invite();
        $url = $this->complete($id);

        $results = $this->runWorkers(array_fill(0, 8, [$url, $url, $url]));

        $status = array_count_values(array_column($results, 'status'));
        $credit = array_count_values(array_filter(array_column($results, 'credit')));
        $this->assertSame(1, $status[CintOutcomeService::STATUS_RECORDED] ?? 0, json_encode($status));
        $this->assertSame(23, $status[CintOutcomeService::STATUS_DUPLICATE] ?? 0, json_encode($status));
        $this->assertSame(1, $credit[CintRewardService::RESULT_CREDITED] ?? 0, json_encode($credit));
        $this->assertArrayNotHasKey(CintRewardService::RESULT_NEEDS_REVIEW, $credit);
        $this->assertSame(1260, $this->points());
        $this->assertSame(1, DB::table('t_user_history')->count());
    }

    public function test_concorrenza_esiti_contrastanti_vince_il_primo_senza_sovrascritture()
    {
        $id = $this->invite();
        $complete = $this->complete($id);
        $screenout = $this->screenout($id);

        $lists = [];
        for ($i = 0; $i < 8; $i++) {
            $lists[] = $i % 2 ? [$complete, $screenout] : [$screenout, $complete];
        }
        $results = $this->runWorkers($lists);

        $status = array_count_values(array_column($results, 'status'));
        $this->assertSame(1, $status[CintOutcomeService::STATUS_RECORDED] ?? 0, json_encode($status));
        $this->assertArrayNotHasKey('exception', $status);
        $this->assertSame(16, array_sum($status));

        $winner = (int) $this->row($id)->outcome;
        $this->assertContains($winner, [1, 2]);
        foreach ($results as $r) {
            if ($r['status'] === CintOutcomeService::STATUS_DUPLICATE) {
                $this->assertSame($winner, $r['outcome']);
            } else {
                $this->assertNotSame($winner === 2 ? 1 : 2, $r['status'] === CintOutcomeService::STATUS_CONFLICT ? $winner : -1);
            }
        }
        $this->assertSame(8, ($status[CintOutcomeService::STATUS_CONFLICT] ?? 0), json_encode($status));
        $this->assertSame($winner === 2 ? 1260 : 1000, $this->points());
        $this->assertSame($winner === 2 ? 1 : 0, DB::table('t_user_history')->count());
    }
}
