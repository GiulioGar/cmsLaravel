<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintRewardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Accredito Bytes Cint Exchange (CintRewardService).
 *
 * Schema USA E GETTA con i motori della produzione: tabelle Cint InnoDB create dalle migration,
 * t_user_info e t_user_history MyISAM (t_user_history con la struttura reale di millebytesdb).
 * Gli errori parziali sono veri errori del database (tabelle mancanti, trigger con SIGNAL);
 * la concorrenza usa processi PHP separati che partono nello stesso istante.
 * Nessuna chiamata API, nessun accesso a millebytesdb.
 */
class CintExchangeRewardTest extends TestCase
{
    const SCHEMA = 'cms_cintx_reward_test';
    const WORKER = 'tests/cintExchange/reward_worker.php';
    const CHECK_SQL = 'tests/cintExchange/check_credit_columns_2026_12_17.sql';

    /** @var array survey_id => incentive_bytes */
    private $incentives = [];

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();

        $base = config('database.connections.mysql');
        try {
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
            DB::connection('mysql')->statement('CREATE DATABASE `' . self::SCHEMA . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }
        config(['database.connections.cintx_reward' => array_merge($base, ['database' => self::SCHEMA])]);
        config(['database.default' => 'cintx_reward']);
        DB::purge('cintx_reward');

        $this->migrate();

        // stessa struttura di millebytesdb (SHOW CREATE TABLE, 17/12/2026), stesso motore
        DB::statement("CREATE TABLE `t_user_history` (
              `user_id` varchar(10) NOT NULL,
              `event_date` datetime NOT NULL,
              `event_type` varchar(45) NOT NULL,
              `event_info` varchar(255) NOT NULL,
              `prev_level` int(11) NOT NULL,
              `new_level` int(11) NOT NULL,
              `pagato` int(11) NOT NULL DEFAULT 0,
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `codice` varchar(150) DEFAULT NULL,
              `giorno_paga` datetime DEFAULT NULL,
              `verifica` int(11) DEFAULT NULL,
              `ip` varchar(20) DEFAULT NULL,
              `codice2` varchar(150) DEFAULT NULL,
              PRIMARY KEY (`id`)
            ) ENGINE=MyISAM AUTO_INCREMENT=770694 DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci");
        DB::statement("CREATE TABLE `t_user_info` (
              `user_id` varchar(10) NOT NULL DEFAULT '0',
              `points` int(11) DEFAULT 0,
              `active` tinyint(4) NOT NULL DEFAULT 1,
              PRIMARY KEY (`user_id`)
            ) ENGINE=MyISAM DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci");
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('cintx_reward');
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
        } catch (\Throwable $e) {
            // schema mai creato
        }
        parent::tearDown();
    }

    private function migrate(): void
    {
        require_once base_path('database/migrations/2026_12_16_000001_create_cint_sample_tables.php');
        require_once base_path('database/migrations/2026_12_17_000001_rename_cint_invites_to_cint_exchange_invites.php');
        require_once base_path('database/migrations/2026_12_17_000002_add_credit_columns_to_cint_exchange_invites.php');
        (new \CreateCintSampleTables())->up();
        (new \RenameCintInvitesToCintExchangeInvites())->up();
        (new \AddCreditColumnsToCintExchangeInvites())->up();
    }

    // ------------------------------------------------------------------ dati

    private function user(string $id, $points = 1000): void
    {
        DB::table('t_user_info')->insert(['user_id' => $id, 'points' => $points]);
    }

    /** Incentivo della survey, applicato ai batch creati dopo da invite(). */
    private function surveyIncentive(int $surveyId, int $bytes = 260): void
    {
        $this->incentives[$surveyId] = $bytes;
    }

    private function batch(): int
    {
        return (int) DB::table('cint_sample_batches')->insertGetId([
            'status' => 3, 'expires_at' => CintClock::sql(), 'created_at' => CintClock::sql(), 'sent_at' => CintClock::sql(),
        ]);
    }

    private function batchSurvey(int $batchId, int $surveyId, int $bytes): void
    {
        DB::table('cint_sample_batch_surveys')->insert([
            'batch_id' => $batchId, 'survey_id' => $surveyId, 'revenue_per_interview' => 1.5, 'currency_code' => 'USD',
            'eur_exchange_rate' => 0.95, 'incentive_percent' => 25, 'incentive_bytes' => $bytes,
        ]);
    }

    /** Invito in un batch nuovo (UNIQUE batch_id+user_id), con l'incentivo della survey se definito. */
    private function invite(string $userId, int $surveyId, array $attrs = []): int
    {
        $batchId = isset($attrs['batch_id']) ? $attrs['batch_id'] : $this->batch();
        if (!isset($attrs['batch_id']) && isset($this->incentives[$surveyId])) {
            $this->batchSurvey($batchId, $surveyId, $this->incentives[$surveyId]);
        }

        return (int) DB::table('cint_exchange_invites')->insertGetId(array_merge([
            'batch_id' => $batchId, 'survey_id' => $surveyId, 'user_id' => $userId, 'created_at' => CintClock::sql(),
            'sent_at' => CintClock::sql(), 'outcome' => CintRewardService::OUTCOME_COMPLETE, 'outcome_at' => CintClock::sql(),
        ], $attrs));
    }

    /** Utente + incentivo + invito completato, pronti per l'accredito. */
    private function readyInvite(string $userId = 'U1', int $surveyId = 501, int $bytes = 260, $points = 1000): int
    {
        $this->user($userId, $points);
        $this->surveyIncentive($surveyId, $bytes);

        return $this->invite($userId, $surveyId);
    }

    private function service(): CintRewardService
    {
        return new CintRewardService();
    }

    private function points(string $userId)
    {
        $p = DB::table('t_user_info')->where('user_id', $userId)->value('points');

        return $p === null ? null : (int) $p;
    }

    private function inviteRow(int $id)
    {
        return DB::table('cint_exchange_invites')->where('id', $id)->first();
    }

    private function historyCount(): int
    {
        return (int) DB::table('t_user_history')->count();
    }

    private function trigger(string $sql): void
    {
        try {
            DB::unprepared($sql);
        } catch (\Throwable $e) {
            $this->markTestSkipped('Trigger non disponibili sul MySQL locale: ' . get_class($e));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Schema
    |--------------------------------------------------------------------------
    */

    public function test_motori_come_in_produzione()
    {
        $engines = collect(DB::select('SELECT TABLE_NAME t, ENGINE e FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [self::SCHEMA]))
            ->pluck('e', 't')->all();

        $this->assertSame('InnoDB', $engines['cint_exchange_invites']);
        $this->assertSame('InnoDB', $engines['cint_sample_batch_surveys']);
        $this->assertSame('MyISAM', $engines['t_user_info']);
        $this->assertSame('MyISAM', $engines['t_user_history']);
    }

    public function test_colonne_e_indici_di_accredito()
    {
        $cols = collect(DB::select('SHOW COLUMNS FROM cint_exchange_invites'))->keyBy('Field');

        $this->assertSame('tinyint(3) unsigned', $cols['credit_status']->Type);
        $this->assertSame('NO', $cols['credit_status']->Null);
        $this->assertSame('0', (string) $cols['credit_status']->Default);
        $this->assertSame('datetime', $cols['credit_started_at']->Type);
        $this->assertSame('YES', $cols['credit_started_at']->Null);
        $this->assertSame('datetime', $cols['credited_at']->Type);
        $this->assertSame('int(11)', $cols['history_id']->Type);
        $this->assertSame('YES', $cols['history_id']->Null);

        $idx = [];
        foreach (DB::select('SHOW INDEX FROM cint_exchange_invites') as $r) {
            $idx[$r->Key_name]['cols'][] = $r->Column_name;
            $idx[$r->Key_name]['unique'] = !$r->Non_unique;
        }
        $this->assertSame(['cols' => ['history_id'], 'unique' => true], $idx['cx_invites_history']);
        $this->assertSame(['cols' => ['credit_status', 'credit_started_at'], 'unique' => false], $idx['cx_invites_credit_status']);

        // inviti esistenti: non accreditati
        $id = $this->invite('U9', 1);
        $this->assertSame(0, (int) $this->inviteRow($id)->credit_status);
    }

    public function test_history_id_unico()
    {
        $this->invite('U1', 1, ['history_id' => 5]);

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->invite('U2', 2, ['history_id' => 5]);
    }

    public function test_migration_non_fa_nulla_se_le_colonne_esistono_gia_anche_con_altri_nomi_di_indice()
    {
        // schema come la produzione: colonne aggiunte a mano, indici con nomi diversi
        (new \AddCreditColumnsToCintExchangeInvites())->down();
        DB::statement('ALTER TABLE cint_exchange_invites
            ADD credit_status TINYINT UNSIGNED NOT NULL DEFAULT 0, ADD credit_started_at DATETIME NULL,
            ADD credited_at DATETIME NULL, ADD history_id INT NULL,
            ADD UNIQUE KEY uq_history (history_id), ADD KEY idx_credit (credit_status, credit_started_at)');
        $before = DB::select('SHOW CREATE TABLE cint_exchange_invites')[0]->{'Create Table'};

        (new \AddCreditColumnsToCintExchangeInvites())->up();

        $this->assertSame($before, DB::select('SHOW CREATE TABLE cint_exchange_invites')[0]->{'Create Table'});
        foreach ($this->checkSql() as $row) {
            $this->assertSame('OK', $row->esito, $row->controllo);
        }
    }

    public function test_migration_si_ferma_con_colonne_parziali()
    {
        (new \AddCreditColumnsToCintExchangeInvites())->down();
        DB::statement('ALTER TABLE cint_exchange_invites ADD credit_status TINYINT UNSIGNED NOT NULL DEFAULT 0');
        $before = DB::select('SHOW CREATE TABLE cint_exchange_invites')[0]->{'Create Table'};

        try {
            (new \AddCreditColumnsToCintExchangeInvites())->up();
            $this->fail('migration eseguita su schema parziale');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('credit_status', $e->getMessage());
        }
        $this->assertSame($before, DB::select('SHOW CREATE TABLE cint_exchange_invites')[0]->{'Create Table'});
    }

    public function test_sql_di_verifica_produzione()
    {
        $rows = $this->checkSql();
        $this->assertCount(7, $rows);
        foreach ($rows as $row) {
            $this->assertSame('OK', $row->esito, $row->controllo);
        }

        DB::statement('ALTER TABLE cint_exchange_invites DROP INDEX cx_invites_history');
        $esiti = collect($this->checkSql())->pluck('esito', 'controllo');
        $this->assertSame('MANCA', $esiti['indice UNIQUE solo su history_id']);
    }

    private function checkSql(): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', file_get_contents(base_path(self::CHECK_SQL)));

        return DB::select(trim(rtrim(trim($sql), ';')));
    }

    /*
    |--------------------------------------------------------------------------
    | Accredito corretto
    |--------------------------------------------------------------------------
    */

    public function test_accredito_corretto()
    {
        $id = $this->readyInvite('U1', 501, 260, 1000);
        $from = CintClock::sql();

        $r = $this->service()->credit($id);

        $this->assertTrue($r['ok']);
        $this->assertSame(CintRewardService::RESULT_CREDITED, $r['result']);
        $this->assertNull($r['reason']);
        $this->assertSame(260, $r['bytes']);
        $this->assertSame(1000, $r['prev_level']);
        $this->assertSame(1260, $r['new_level']);
        $this->assertSame(1260, $this->points('U1'));

        $h = DB::table('t_user_history')->where('id', $r['history_id'])->first();
        $this->assertSame('U1', $h->user_id);
        $this->assertSame('interview_complete_cint', $h->event_type);
        $this->assertSame('Interview Complete Cint Exchange', $h->event_info);
        $this->assertSame(1000, (int) $h->prev_level);
        $this->assertSame(1260, (int) $h->new_level);
        $this->assertSame(0, (int) $h->pagato);
        $this->assertSame('CINTX_SURVEY_501', $h->codice);
        $this->assertSame('CINTX_INVITE_' . $id, $h->codice2);
        $this->assertSame(CintRewardService::historyKey($id), $h->codice2);
        $this->assertNull($h->ip);
        $this->assertGreaterThanOrEqual($from, $h->event_date);
        $this->assertSame(1, $this->historyCount());

        $inv = $this->inviteRow($id);
        $this->assertSame(CintRewardService::STATUS_CREDITED, (int) $inv->credit_status);
        $this->assertSame($r['history_id'], (int) $inv->history_id);
        $this->assertNotNull($inv->credit_started_at);
        $this->assertNotNull($inv->credited_at);
        $this->assertGreaterThanOrEqual($inv->credit_started_at, $inv->credited_at);
        Log::shouldNotHaveReceived('error');
    }

    public function test_saldo_null_vale_zero()
    {
        $id = $this->readyInvite('U1', 501, 300, null);

        $r = $this->service()->credit($id);

        $this->assertSame([0, 300], [$r['prev_level'], $r['new_level']]);
        $this->assertSame(300, $this->points('U1'));
    }

    public function test_saldo_negativo_gestito()
    {
        $id = $this->readyInvite('U1', 501, 300, -500);

        $r = $this->service()->credit($id);

        $this->assertSame([-500, -200], [$r['prev_level'], $r['new_level']]);
        $this->assertSame(-200, $this->points('U1'));
    }

    public function test_incentivo_preso_dal_batch_dell_invito()
    {
        // stessa survey in due batch con incentivi diversi: vale quello del batch dell'invito
        $this->user('U1');
        $mine = $this->batch();
        $other = $this->batch();
        $this->batchSurvey($other, 501, 999);
        $this->batchSurvey($mine, 501, 260);
        $id = $this->invite('U1', 501, ['batch_id' => $mine]);

        $this->assertSame(260, $this->service()->credit($id)['bytes']);
        $this->assertSame(1260, $this->points('U1'));
    }

    public function test_tocca_solo_il_saldo_dell_utente_invitato()
    {
        $id = $this->readyInvite('U1');
        $this->user('U2', 5000);

        $this->service()->credit($id);

        $this->assertSame(5000, $this->points('U2'));
    }

    /*
    |--------------------------------------------------------------------------
    | Chiamate duplicate e stati
    |--------------------------------------------------------------------------
    */

    public function test_utente_bannato_a_verifica_senza_bytes()
    {
        DB::table('t_user_info')->insert(['user_id' => 'B1', 'points' => 500, 'active' => CintRewardService::USER_BANNED]);
        $this->surveyIncentive(501, 260);
        $id = $this->invite('B1', 501);
        $this->readyInvite('U1', 502, 300, 1000);   // un altro utente, non bannato, non toccato

        foreach ([1, 2, 3] as $attempt) {
            $r = $this->service()->credit($id);
            $this->assertFalse($r['ok']);
            $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $r['result']);
            $this->assertSame($attempt === 1 ? 'user_banned' : 'marked_for_review', $r['reason']);
        }
        $row = $this->inviteRow($id);
        $this->assertSame(CintRewardService::STATUS_REVIEW, (int) $row->credit_status);
        $this->assertNotNull($row->credit_started_at);
        $this->assertNull($row->history_id);
        $this->assertNull($row->credited_at);
        $this->assertSame(500, $this->points('B1'));
        $this->assertSame(1000, $this->points('U1'));
        $this->assertSame(0, $this->historyCount());
        Log::shouldHaveReceived('warning')->with('Cint Exchange: completa di utente bannato destinata a verifica manuale', \Mockery::type('array'))->once();
    }

    public function test_incentivo_non_configurato_a_verifica_senza_bytes()
    {
        $this->user('U1', 1000);
        $id = $this->invite('U1', 504);   // nessuna riga in cint_sample_batch_surveys per (batch, survey)

        foreach ([1, 2] as $attempt) {
            $r = $this->service()->credit($id);
            $this->assertFalse($r['ok']);
            $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $r['result']);
            $this->assertSame($attempt === 1 ? 'incentive_not_found' : 'marked_for_review', $r['reason']);
        }
        $row = $this->inviteRow($id);
        $this->assertSame(CintRewardService::STATUS_REVIEW, (int) $row->credit_status);
        $this->assertNotNull($row->credit_started_at);
        $this->assertNull($row->history_id);
        $this->assertSame(1000, $this->points('U1'));
        $this->assertSame(0, $this->historyCount());
        $this->assertCount(1, $this->service()->pendingReview());
        Log::shouldHaveReceived('warning')->with('Cint Exchange: completa senza incentivo configurato destinata a verifica manuale', \Mockery::type('array'))->once();
    }

    public function test_altri_valori_di_active_accreditati()
    {
        foreach ([0, 1, 9] as $i => $active) {
            DB::table('t_user_info')->insert(['user_id' => 'A' . $i, 'points' => 0, 'active' => $active]);
            $this->surveyIncentive(600 + $i, 100);
            $this->assertSame(CintRewardService::RESULT_CREDITED, $this->service()->credit($this->invite('A' . $i, 600 + $i))['result'], "active $active");
        }
    }

    public function test_chiamate_ripetute_accreditano_una_sola_volta()
    {
        $id = $this->readyInvite();
        $first = $this->service()->credit($id);

        for ($i = 0; $i < 5; $i++) {
            $r = $this->service()->credit($id);
            $this->assertTrue($r['ok']);
            $this->assertSame(CintRewardService::RESULT_ALREADY_CREDITED, $r['result']);
            $this->assertSame($first['history_id'], $r['history_id']);
        }

        $this->assertSame(1260, $this->points('U1'));
        $this->assertSame(1, $this->historyCount());
    }

    public function test_invito_in_elaborazione_o_da_verificare_non_viene_toccato()
    {
        $cases = [
            [CintRewardService::STATUS_PROCESSING, [], CintRewardService::RESULT_IN_PROGRESS, null],
            [CintRewardService::STATUS_REVIEW, [], CintRewardService::RESULT_NEEDS_REVIEW, 'marked_for_review'],
            [9, [], CintRewardService::RESULT_NEEDS_REVIEW, 'inconsistent_state'],
            [CintRewardService::STATUS_NONE, ['history_id' => 123], CintRewardService::RESULT_NEEDS_REVIEW, 'inconsistent_state'],
            [CintRewardService::STATUS_NONE, ['credited_at' => CintClock::sql()], CintRewardService::RESULT_NEEDS_REVIEW, 'inconsistent_state'],
        ];
        $this->user('U1');
        foreach ($cases as $i => $case) {
            list($status, $extra, $expected, $reason) = $case;
            $survey = 600 + $i;
            $this->surveyIncentive($survey);
            $id = $this->invite('U1', $survey, array_merge(['credit_status' => $status], $extra));
            $before = (array) $this->inviteRow($id);

            $r = $this->service()->credit($id);

            $this->assertFalse($r['ok'], "caso $i");
            $this->assertSame($expected, $r['result'], "caso $i");
            $this->assertSame($reason, $r['reason'], "caso $i");
            $this->assertSame($before, (array) $this->inviteRow($id), "caso $i");
        }
        $this->assertSame(1000, $this->points('U1'));
        $this->assertSame(0, $this->historyCount());
    }

    public function test_rifiuti_senza_alcuna_scrittura()
    {
        $this->user('U1');
        $this->surveyIncentive(501);
        $this->surveyIncentive(502, 0);
        $cases = [
            'invite_not_found'    => 999999,
            'invite_not_sent'     => $this->invite('U1', 501, ['sent_at' => null, 'outcome' => null]),
            'not_a_complete'      => $this->invite('U1', 503, ['outcome' => null]),
            'incentive_zero'      => $this->invite('U1', 502),
            'user_not_found'      => $this->invite('NOUSER', 501),
        ];
        foreach ([1, 3, 4, 9] as $outcome) {
            $this->surveyIncentive(700 + $outcome);
            $cases['not_a_complete ' . $outcome] = $this->invite('U1', 700 + $outcome, ['outcome' => $outcome]);
        }
        $snapshot = DB::table('cint_exchange_invites')->orderBy('id')->get()->map(function ($r) {
            return (array) $r;
        })->all();

        foreach ($cases as $reason => $id) {
            $r = $this->service()->credit($id);
            $this->assertFalse($r['ok'], $reason);
            $this->assertSame(CintRewardService::RESULT_REFUSED, $r['result'], $reason);
            $this->assertSame(explode(' ', $reason)[0], $r['reason'], $reason);
        }

        $this->assertSame($snapshot, DB::table('cint_exchange_invites')->orderBy('id')->get()->map(function ($r) {
            return (array) $r;
        })->all());
        $this->assertSame(1000, $this->points('U1'));
        $this->assertSame(0, $this->historyCount());
        Log::shouldNotHaveReceived('error');
    }

    public function test_rifiutato_dentro_una_transazione()
    {
        $id = $this->readyInvite();

        DB::beginTransaction();
        try {
            $this->service()->credit($id);
            $this->fail('accredito eseguito dentro una transazione');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('transazione', $e->getMessage());
        } finally {
            DB::rollBack();
        }

        $this->assertSame(0, (int) $this->inviteRow($id)->credit_status);
        $this->assertSame(1000, $this->points('U1'));
        $this->assertSame(0, $this->historyCount());
    }

    public function test_myisam_non_annullato_dal_rollback()
    {
        // promemoria del perche' il servizio non usa transazioni: il rollback lascia le scritture MyISAM
        $this->user('U1');
        DB::beginTransaction();
        DB::update('UPDATE t_user_info SET points = points + 1 WHERE user_id = ?', ['U1']);
        DB::rollBack();

        $this->assertSame(1001, $this->points('U1'));
    }

    /*
    |--------------------------------------------------------------------------
    | Concorrenza (processi separati)
    |--------------------------------------------------------------------------
    */

    /**
     * Avvia $workers processi che partono insieme; ognuno accredita gli inviti della sua lista.
     *
     * @return array esiti di tutti i processi
     */
    private function runWorkers(array $idLists): array
    {
        $start = microtime(true) + 2.5;
        $procs = [];
        foreach ($idLists as $ids) {
            $cmd = '"' . PHP_BINARY . '" "' . base_path(self::WORKER) . '" ' . self::SCHEMA . ' ' . implode(',', $ids) . ' ' . sprintf('%.6F', $start);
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
            $code = proc_close($p);
            $this->assertSame(0, $code, "processo $i: $stderr");
            $decoded = json_decode($stdout, true);
            $this->assertIsArray($decoded, "processo $i: $stdout $stderr");
            foreach ($decoded as $r) {
                $results[] = $r;
            }
        }

        return $results;
    }

    public function test_concorrenza_stesso_invito_accreditato_una_sola_volta()
    {
        $id = $this->readyInvite('U1', 501, 260, 1000);

        $results = $this->runWorkers(array_fill(0, 8, [$id, $id, $id]));

        $byResult = array_count_values(array_column($results, 'result'));
        $this->assertSame(1, $byResult[CintRewardService::RESULT_CREDITED] ?? 0, json_encode($byResult));
        $this->assertArrayNotHasKey('exception', $byResult);
        $this->assertArrayNotHasKey(CintRewardService::RESULT_NEEDS_REVIEW, $byResult);
        $this->assertArrayNotHasKey(CintRewardService::RESULT_REFUSED, $byResult);
        $this->assertSame(24, array_sum($byResult));

        $this->assertSame(1260, $this->points('U1'));
        $this->assertSame(1, $this->historyCount());
        $this->assertSame(CintRewardService::STATUS_CREDITED, (int) $this->inviteRow($id)->credit_status);
    }

    public function test_concorrenza_inviti_diversi_dello_stesso_utente_saldi_esatti()
    {
        // 16 survey per lo stesso utente, importi diversi, accreditati da 8 processi in parallelo
        $this->user('U1', 1000);
        $ids = [];
        $total = 0;
        for ($s = 1; $s <= 16; $s++) {
            $bytes = 100 + $s;
            $total += $bytes;
            $this->surveyIncentive(800 + $s, $bytes);
            $ids[] = $this->invite('U1', 800 + $s);
        }
        // ogni processo prova tutti gli inviti in un ordine diverso
        $lists = [];
        for ($w = 0; $w < 8; $w++) {
            $l = $ids;
            mt_srand($w + 1);
            shuffle($l);
            $lists[] = $l;
        }

        $results = $this->runWorkers($lists);

        $credited = array_values(array_filter($results, function ($r) {
            return $r['result'] === CintRewardService::RESULT_CREDITED;
        }));
        $this->assertCount(16, $credited);
        $this->assertSame(1000 + $total, $this->points('U1'));
        $this->assertSame(16, $this->historyCount());

        // saldi precedente/successivo esatti: le righe formano una catena senza buchi ne' sovrapposizioni
        $rows = DB::table('t_user_history')->orderBy('prev_level')->get();
        $level = 1000;
        foreach ($rows as $h) {
            $this->assertSame($level, (int) $h->prev_level);
            $level = (int) $h->new_level;
        }
        $this->assertSame(1000 + $total, $level);
        $this->assertSame(16, DB::table('t_user_history')->distinct()->count('codice2'));
        $this->assertSame(16, DB::table('cint_exchange_invites')->where('credit_status', CintRewardService::STATUS_CREDITED)->whereNotNull('history_id')->count());
    }

    public function test_acquisizione_salvata_prima_delle_scritture_myisam()
    {
        // trigger sull'UPDATE di t_user_info: registra lo stato dell'invito visto da un'altra lettura
        $id = $this->readyInvite();
        DB::statement('CREATE TABLE probe (credit_status INT, started_set INT) ENGINE=MyISAM');
        $this->trigger('CREATE TRIGGER probe_points BEFORE UPDATE ON t_user_info FOR EACH ROW
            INSERT INTO probe SELECT credit_status, credit_started_at IS NOT NULL FROM cint_exchange_invites WHERE id = ' . $id);

        $this->service()->credit($id);

        $this->assertSame(['credit_status' => 1, 'started_set' => 1], (array) DB::table('probe')->first());
    }

    /*
    |--------------------------------------------------------------------------
    | Errori parziali (veri errori del database)
    |--------------------------------------------------------------------------
    */

    public function test_errore_sul_saldo_porta_a_da_verificare_senza_accredito()
    {
        $id = $this->readyInvite();
        $this->trigger("CREATE TRIGGER fail_points BEFORE UPDATE ON t_user_info FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'guasto simulato saldo'");

        $r = $this->service()->credit($id);

        $this->assertFalse($r['ok']);
        $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $r['result']);
        $this->assertSame('points_update_uncertain', $r['reason']);
        $this->assertSame(1000, $this->points('U1'));
        $this->assertSame(0, $this->historyCount());
        $inv = $this->inviteRow($id);
        $this->assertSame(CintRewardService::STATUS_REVIEW, (int) $inv->credit_status);
        $this->assertNull($inv->history_id);
        $this->assertNull($inv->credited_at);
        Log::shouldHaveReceived('error')->withArgs(function ($msg, $ctx) use ($id) {
            return $ctx['reason'] === 'points_update_uncertain' && $ctx['invite_id'] === $id && $ctx['marked'] === true;
        });

        // anche dopo la riparazione nessun accredito automatico
        DB::unprepared('DROP TRIGGER fail_points');
        $again = $this->service()->credit($id);
        $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $again['result']);
        $this->assertSame(1000, $this->points('U1'));
    }

    public function test_errore_sullo_storico_dopo_il_saldo()
    {
        $id = $this->readyInvite();
        DB::statement('RENAME TABLE t_user_history TO t_user_history_off');

        $r = $this->service()->credit($id);

        $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $r['result']);
        $this->assertSame('history_insert_failed', $r['reason']);
        // il saldo MyISAM resta incrementato: va segnalato con i livelli per la correzione a mano
        $this->assertSame(1260, $this->points('U1'));
        $this->assertSame([1000, 1260], [$r['prev_level'], $r['new_level']]);
        $this->assertSame(CintRewardService::STATUS_REVIEW, (int) $this->inviteRow($id)->credit_status);
        Log::shouldHaveReceived('error')->withArgs(function ($msg, $ctx) use ($id) {
            return $ctx['reason'] === 'history_insert_failed' && $ctx['prev_level'] === 1000 && $ctx['new_level'] === 1260
                && $ctx['history_key'] === 'CINTX_INVITE_' . $id && $ctx['exception'] !== null;
        });

        DB::statement('RENAME TABLE t_user_history_off TO t_user_history');
        $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $this->service()->credit($id)['result']);
        $this->assertSame(1260, $this->points('U1'));
        $this->assertSame(0, $this->historyCount());
    }

    public function test_errore_sulla_chiusura_conserva_history_id()
    {
        $id = $this->readyInvite();
        $this->trigger("CREATE TRIGGER fail_finalize BEFORE UPDATE ON cint_exchange_invites FOR EACH ROW
            BEGIN IF NEW.credit_status = 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'guasto simulato chiusura'; END IF; END");

        $r = $this->service()->credit($id);

        $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $r['result']);
        $this->assertSame('finalize_failed', $r['reason']);
        $this->assertSame(1260, $this->points('U1'));
        $this->assertSame(1, $this->historyCount());
        $inv = $this->inviteRow($id);
        $this->assertSame(CintRewardService::STATUS_REVIEW, (int) $inv->credit_status);
        $this->assertSame($r['history_id'], (int) $inv->history_id);
        $this->assertNull($inv->credited_at);

        DB::unprepared('DROP TRIGGER fail_finalize');
        $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $this->service()->credit($id)['result']);
        $this->assertSame(1260, $this->points('U1'));
        $this->assertSame(1, $this->historyCount());
    }

    public function test_database_irraggiungibile_dopo_l_acquisizione_resta_in_elaborazione_poi_da_verificare()
    {
        // ogni UPDATE dell'invito gia' acquisito fallisce: ne' chiusura ne' marcatura riescono
        $id = $this->readyInvite();
        $this->trigger("CREATE TRIGGER fail_all BEFORE UPDATE ON cint_exchange_invites FOR EACH ROW
            BEGIN IF OLD.credit_status = 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'guasto simulato'; END IF; END");

        $r = $this->service()->credit($id);

        $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $r['result']);
        $this->assertSame(CintRewardService::STATUS_PROCESSING, (int) $this->inviteRow($id)->credit_status);
        Log::shouldHaveReceived('error')->withArgs(function ($msg, $ctx) {
            return $ctx['reason'] === 'finalize_failed' && $ctx['marked'] === false;
        });
        $this->assertSame(CintRewardService::RESULT_IN_PROGRESS, $this->service()->credit($id)['result']);
        $this->assertSame(1260, $this->points('U1'));

        DB::unprepared('DROP TRIGGER fail_all');
        // appena interrotto: non ancora scaduto
        $this->assertSame(0, $this->service()->markStaleAsReview(15));
        DB::table('cint_exchange_invites')->where('id', $id)->update(['credit_started_at' => CintClock::sql(time() - 16 * 60)]);
        $this->assertSame(1, $this->service()->markStaleAsReview(15));
        $this->assertSame(CintRewardService::STATUS_REVIEW, (int) $this->inviteRow($id)->credit_status);
        $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $this->service()->credit($id)['result']);
        $this->assertSame(1260, $this->points('U1'));
    }

    public function test_invito_portato_a_da_verificare_durante_l_accredito()
    {
        // simula markStaleAsReview che scatta tra storico e chiusura
        $id = $this->readyInvite();
        $this->trigger('CREATE TRIGGER sweep AFTER INSERT ON t_user_history FOR EACH ROW
            UPDATE cint_exchange_invites SET credit_status = 3 WHERE id = ' . $id);

        $r = $this->service()->credit($id);

        $this->assertSame(CintRewardService::RESULT_NEEDS_REVIEW, $r['result']);
        $this->assertSame('finalize_state_changed', $r['reason']);
        $inv = $this->inviteRow($id);
        $this->assertSame(CintRewardService::STATUS_REVIEW, (int) $inv->credit_status);
        $this->assertSame($r['history_id'], (int) $inv->history_id);
        $this->assertSame(1260, $this->points('U1'));
    }

    /*
    |--------------------------------------------------------------------------
    | Recupero
    |--------------------------------------------------------------------------
    */

    public function test_mark_stale_tocca_solo_gli_inviti_in_elaborazione_scaduti()
    {
        $this->user('U1');
        $old = CintClock::sql(time() - 3600);
        $recent = CintClock::sql(time() - 60);
        $stale = $this->invite('U1', 1, ['credit_status' => 1, 'credit_started_at' => $old]);
        $fresh = $this->invite('U1', 2, ['credit_status' => 1, 'credit_started_at' => $recent]);
        $done = $this->invite('U1', 3, ['credit_status' => 2, 'credit_started_at' => $old, 'credited_at' => $old, 'history_id' => 1]);
        $none = $this->invite('U1', 4);

        $this->assertSame(1, $this->service()->markStaleAsReview(15));

        $this->assertSame(3, (int) $this->inviteRow($stale)->credit_status);
        $this->assertSame(1, (int) $this->inviteRow($fresh)->credit_status);
        $this->assertSame(2, (int) $this->inviteRow($done)->credit_status);
        $this->assertSame(0, (int) $this->inviteRow($none)->credit_status);
        $this->assertSame([$stale], array_map(function ($r) {
            return (int) $r->id;
        }, $this->service()->pendingReview()));
        $this->assertSame(0, $this->service()->markStaleAsReview(15));
    }
}
