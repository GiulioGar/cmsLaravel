<?php

namespace Tests\Feature;

use App\Services\CintExchange\InviteExclusions;
use App\Services\CintExchange\InviteHistoryLoader;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * InviteHistoryLoader sulle tabelle reali dei campioni, create dalla migration in uno schema USA E GETTA
 * (le tabelle locali sono vuote e non vengono toccate). Solo lettura da parte del codice applicativo.
 */
class CintExchangeInviteHistoryTest extends TestCase
{
    const SCHEMA = 'cms_cintx_history_test';
    const NOW = 1797000000;

    protected function setUp(): void
    {
        parent::setUp();
        $base = config('database.connections.mysql');
        try {
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
            DB::connection('mysql')->statement('CREATE DATABASE `' . self::SCHEMA . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }
        config(['database.connections.cintx_history' => array_merge($base, ['database' => self::SCHEMA])]);
        config(['database.default' => 'cintx_history']);
        DB::purge('cintx_history');

        require_once base_path('database/migrations/2026_12_16_000001_create_cint_sample_tables.php');
        (new \CreateCintSampleTables())->up();
        require_once base_path('database/migrations/2026_12_17_000002_add_credit_columns_to_cint_exchange_invites.php');
        (new \AddCreditColumnsToCintExchangeInvites())->up();
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('cintx_history');
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
        } catch (\Throwable $e) {
            // schema mai creato
        }
        parent::tearDown();
    }

    private function hoursAgo(float $hoursAgo): string
    {
        return gmdate('Y-m-d H:i:s', (int) (self::NOW - $hoursAgo * 3600));
    }

    private function batch(int $status, float $expiresInHours = 1): int
    {
        return (int) DB::table('cint_sample_batches')->insertGetId([
            'status' => $status, 'expires_at' => $this->hoursAgo(-$expiresInHours), 'created_at' => $this->hoursAgo(2),
        ]);
    }

    private function invite(int $batch, int $survey, string $uid, $sentAt = null): void
    {
        DB::table('cint_exchange_invites')->insert(['batch_id' => $batch, 'survey_id' => $survey, 'user_id' => $uid, 'created_at' => $this->hoursAgo(3), 'sent_at' => $sentAt]);
    }

    private function seedHistory(): void
    {
        $prepared = $this->batch(1, 1);       // preparato, scade tra 1 h: attivo
        $expired = $this->batch(1, -1);       // preparato, scaduto 1 h fa: NON attivo
        $exported = $this->batch(2, -48);     // esportato: non scade
        $cancelled = $this->batch(8, 1);      // annullato con righe residue: NON attivo
        $sent = $this->batch(3, -100);        // inviato
        $sent2 = $this->batch(3, -100);       // altro campione inviato (un solo sondaggio per iscritto per campione)

        $this->invite($prepared, 500, 'RESPREP');
        $this->invite($expired, 500, 'EXPIRED');
        $this->invite($exported, 600, 'RESEXP');
        $this->invite($cancelled, 500, 'CANCEL');
        $this->invite($sent, 100, 'SENT1H', $this->hoursAgo(1));
        $this->invite($sent2, 200, 'SENT1H', $this->hoursAgo(2));     // 2 inviti nelle 24 h
        $this->invite($sent, 300, 'SENT30H', $this->hoursAgo(30));
        $this->invite($sent, 200, 'GRPUSER', $this->hoursAgo(50));

        // storico: 200 e 100 nel gruppo 7; 300 nel gruppo 9
        DB::table('cint_survey_groups')->insert([
            ['survey_group_id' => 7, 'survey_id' => 100], ['survey_group_id' => 7, 'survey_id' => 200],
            ['survey_group_id' => 9, 'survey_id' => 300],
        ]);
    }

    public function test_prenotazioni_attive_e_scadute_o_annullate()
    {
        $this->seedHistory();
        $ex = (new InviteHistoryLoader())->load([500 => [], 600 => []], 4, 2, self::NOW);
        $this->assertTrue($ex->historyAvailable());

        $s500 = $ex->forSurvey(500);
        $this->assertSame(InviteExclusions::RESERVED, $ex->reason('RESPREP', null, $s500), 'campione preparato non scaduto');
        $this->assertSame(InviteExclusions::RESERVED, $ex->reason('RESEXP', null, $s500), 'campione esportato in attesa di conferma');
        $this->assertNull($ex->reason('EXPIRED', null, $s500), 'prenotazione scaduta non attiva');
        $this->assertNull($ex->reason('CANCEL', null, $s500), 'campione annullato non attivo');
        $this->assertArrayNotHasKey('EXPIRED', $s500['same']);
        $this->assertArrayNotHasKey('CANCEL', $s500['same']);
        $this->assertNull($ex->reason('NUOVO', null, $s500), 'senza storico: ammesso');
    }

    public function test_intervallo_limite_24h_survey_e_gruppi_storici()
    {
        $this->seedHistory();
        $ex = (new InviteHistoryLoader())->load([100 => [], 300 => [], 999 => [9]], 4, 2, self::NOW);

        $s100 = $ex->forSurvey(100);
        $this->assertSame(InviteExclusions::SAME_SURVEY, $ex->reason('SENT1H', null, $s100));
        $this->assertSame(InviteExclusions::SURVEY_GROUP, $ex->reason('GRPUSER', null, $s100), 'survey 200 nello stesso gruppo storico 7');

        // 999 e' nel gruppo 9 solo secondo il Feed attuale: chi ha fatto la 300 (gruppo 9 storico) e' escluso
        $this->assertSame(InviteExclusions::SURVEY_GROUP, $ex->reason('SENT30H', null, $ex->forSurvey(999, [9])));

        // limite 24 h: SENT1H ha 2 inviti confermati nelle 24 ore
        $s300 = $ex->forSurvey(300);
        $this->assertSame(InviteExclusions::DAILY_LIMIT, $ex->reason('SENT1H', null, $s300));
        $ex3 = (new InviteHistoryLoader())->load([300 => []], 4, 3, self::NOW);
        $this->assertSame(InviteExclusions::INTERVAL, $ex3->reason('SENT1H', null, $ex3->forSurvey(300)), 'con limite 3 resta l\'intervallo (1 h fa)');
        $ex0 = (new InviteHistoryLoader())->load([300 => []], 0, 3, self::NOW);
        $this->assertNull($ex0->reason('SENT1H', null, $ex0->forSurvey(300)));

        // intervallo sulla data piu' recente tra CMS e Cint
        $this->assertSame(self::NOW - 3600, $ex->lastContact('SENT1H', $this->hoursAgo(10)));
        $this->assertNull($ex->reason('GRPUSER', $this->hoursAgo(5), $ex->forSurvey(300)), 'ultimo contatto 5 h fa, intervallo 4 h');
        $this->assertSame(InviteExclusions::INTERVAL, $ex->reason('GRPUSER', $this->hoursAgo(3), $ex->forSurvey(300)));
    }

    public function test_numero_di_query_fisso_per_molti_sondaggi()
    {
        $this->seedHistory();
        DB::enableQueryLog();
        (new InviteHistoryLoader())->load([100 => []], 4, 2, self::NOW);
        $one = count(DB::getQueryLog());
        DB::flushQueryLog();

        $many = [];
        for ($i = 1; $i <= 300; $i++) {
            $many[1000 + $i] = [$i % 5];
        }
        $many[100] = [];
        (new InviteHistoryLoader())->load($many, 4, 2, self::NOW);
        $this->assertSame($one, count(DB::getQueryLog()), 'stesse query per 1 o 301 sondaggi');
        DB::disableQueryLog();
    }

    public function test_statistiche_per_survey_per_il_fabbisogno()
    {
        $this->seedHistory();
        // un esito complete registrato: non e' piu' pendente
        DB::table('cint_exchange_invites')->where('survey_id', 200)->where('user_id', 'SENT1H')->update(['outcome' => 2, 'outcome_at' => $this->hoursAgo(1)]);

        DB::enableQueryLog();
        $stats = (new InviteHistoryLoader())->surveyStats([100, 200, 300, 500, 600, 999], 24, self::NOW);
        $data = array_filter(DB::getQueryLog(), function ($q) { return stripos($q['query'], 'from `cint_exchange_invites`') !== false; });
        $this->assertCount(1, $data, 'una query sui dati per tutte le survey (le altre sono i controlli di esistenza delle tabelle)');
        DB::disableQueryLog();

        $this->assertSame(['sent_total' => 1, 'last_sent' => self::NOW - 3600, 'pending_recent' => 1, 'reserved_active' => 0, 'completes_recorded' => 0], $stats[100]);
        $this->assertSame(['sent_total' => 2, 'last_sent' => self::NOW - 2 * 3600, 'pending_recent' => 0, 'reserved_active' => 0, 'completes_recorded' => 1], $stats[200]);
        $this->assertSame(0, $stats[300]['pending_recent'], 'invito di 30 ore fa fuori dalla finestra di 24 ore');
        $this->assertSame(1, $stats[500]['reserved_active'], 'solo la prenotazione attiva: scaduta e annullata escluse');
        $this->assertSame(0, $stats[500]['sent_total']);
        $this->assertSame(1, $stats[600]['reserved_active'], 'campione esportato');
        $this->assertArrayNotHasKey(999, $stats);

        (new \CreateCintSampleTables())->down();
        $this->assertNull((new InviteHistoryLoader())->surveyStats([100], 24, self::NOW));
    }

    public function test_tabelle_assenti_simulazione_senza_storico()
    {
        (new \CreateCintSampleTables())->down();
        $ex = (new InviteHistoryLoader())->load([100 => []], 4, 2, self::NOW);
        $this->assertFalse($ex->historyAvailable());
        $this->assertNull($ex->reason('U1', null, $ex->forSurvey(100)));
        $this->assertSame(InviteExclusions::INTERVAL, $ex->reason('U1', $this->hoursAgo(1), $ex->forSurvey(100)));
    }

    public function test_nessuna_scrittura()
    {
        $this->seedHistory();
        $before = [DB::table('cint_exchange_invites')->count(), DB::table('cint_sample_batches')->count(), DB::table('cint_survey_groups')->count()];
        DB::enableQueryLog();
        (new InviteHistoryLoader())->load([100 => [7], 500 => []], 4, 2, self::NOW);
        foreach (DB::getQueryLog() as $q) {
            $this->assertMatchesRegularExpression('/^\s*select/i', $q['query']);
        }
        DB::disableQueryLog();
        $this->assertSame($before, [DB::table('cint_exchange_invites')->count(), DB::table('cint_sample_batches')->count(), DB::table('cint_survey_groups')->count()]);
    }
}
