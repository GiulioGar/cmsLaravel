<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Schema dei campioni multipli Cint (cint_sample_batches, cint_exchange_invites, cint_survey_groups).
 * Lavora SOLO su due schemi USA E GETTA: uno creato dalla migration, uno dallo SQL di produzione,
 * confrontati su information_schema. Il database operativo non viene toccato.
 */
class CintExchangeSampleTablesTest extends TestCase
{
    const SCHEMA_MIGRATION = 'cms_cintx_samples_mig';
    const SCHEMA_SQL = 'cms_cintx_samples_sql';
    const MIGRATION = '2026_12_16_000001_create_cint_sample_tables';
    const RENAME_MIGRATION = '2026_12_17_000001_rename_cint_invites_to_cint_exchange_invites';
    const PRODUCTION_SQL = 'tests/cintExchange/create_cint_exchange_tables_2026_12_17.sql';
    const TABLES = ['cint_sample_batches', 'cint_sample_batch_surveys', 'cint_exchange_invites', 'cint_survey_groups'];

    protected function setUp(): void
    {
        parent::setUp();

        $base = config('database.connections.mysql');
        try {
            foreach ([self::SCHEMA_MIGRATION, self::SCHEMA_SQL] as $schema) {
                DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . $schema . '`');
                DB::connection('mysql')->statement('CREATE DATABASE `' . $schema . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            }
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }
        config(['database.connections.cintx_mig' => array_merge($base, ['database' => self::SCHEMA_MIGRATION])]);
        config(['database.connections.cintx_sql' => array_merge($base, ['database' => self::SCHEMA_SQL])]);
        config(['database.default' => 'cintx_mig']);
        DB::purge('cintx_mig');
        DB::purge('cintx_sql');
        $this->seedSqlSchema();

        require_once base_path('database/migrations/' . self::MIGRATION . '.php');
        (new \CreateCintSampleTables())->up();
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('cintx_mig');
            DB::purge('cintx_sql');
            foreach ([self::SCHEMA_MIGRATION, self::SCHEMA_SQL] as $schema) {
                DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . $schema . '`');
            }
        } catch (\Throwable $e) {
            // schema mai creato (test saltato)
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------- schema

    public function test_migration_creates_three_innodb_tables_with_expected_columns()
    {
        $tables = $this->tables(self::SCHEMA_MIGRATION);
        $this->assertSame(self::TABLES, array_values(array_intersect(self::TABLES, array_keys($tables))));
        foreach ($tables as $info) {
            $this->assertSame('InnoDB', $info['engine']);
            $this->assertSame('utf8mb4_unicode_ci', $info['collation']);
        }

        $invites = $this->columns(self::SCHEMA_MIGRATION, 'cint_exchange_invites');
        $this->assertSame(['id', 'batch_id', 'survey_id', 'user_id', 'created_at', 'sent_at', 'outcome', 'outcome_at'], array_keys($invites));
        $this->assertSame('int(10) unsigned', $invites['batch_id']['type']);
        $this->assertSame('bigint(20) unsigned', $invites['survey_id']['type']);
        $this->assertSame('varchar(10)', $invites['user_id']['type']);
        $this->assertSame('latin1_swedish_ci', $invites['user_id']['collation'], 'user_id allineato a t_user_info.user_id');
        $this->assertSame('NO', $invites['user_id']['nullable']);
        $this->assertSame('YES', $invites['sent_at']['nullable']);

        $batches = $this->columns(self::SCHEMA_MIGRATION, 'cint_sample_batches');
        $this->assertSame('int(10) unsigned', $batches['id']['type'], 'stesso tipo di cint_exchange_invites.batch_id (FK)');
        foreach (['created_at', 'expires_at', 'exported_at', 'sent_at', 'closed_at'] as $col) {
            $this->assertSame('datetime', $batches[$col]['type']);
        }
        $this->assertSame('4', trim((string) $batches['interval_hours']['default'], "'"));
        $this->assertSame('2', trim((string) $batches['max_invites_24h']['default'], "'"));
        $this->assertSame('1', trim((string) $batches['status']['default'], "'"));
    }

    public function test_migration_matches_production_sql()
    {
        $this->runProductionSql();

        foreach (self::TABLES as $table) {
            $this->assertEquals($this->columns(self::SCHEMA_MIGRATION, $table), $this->columns(self::SCHEMA_SQL, $table), "colonne $table");
            $this->assertEquals($this->indexes(self::SCHEMA_MIGRATION, $table), $this->indexes(self::SCHEMA_SQL, $table), "indici $table");
        }
        $this->assertEquals($this->tables(self::SCHEMA_MIGRATION), $this->tables(self::SCHEMA_SQL));
        $this->assertEquals($this->foreignKeys(self::SCHEMA_MIGRATION), $this->foreignKeys(self::SCHEMA_SQL));
        $this->assertNotEmpty($this->foreignKeys(self::SCHEMA_SQL));
    }

    public function test_production_sql_registers_both_migrations_once()
    {
        $this->runProductionSql();

        $conn = DB::connection('cintx_sql');
        $this->assertCount(1, $conn->table('migrations')->where('migration', self::MIGRATION)->get());
        $this->assertCount(1, $conn->table('migrations')->where('migration', self::RENAME_MIGRATION)->get());
        $this->assertFalse($this->tableExists(self::SCHEMA_SQL, 'cint_invites'), 'lo SQL non crea cint_invites');
    }

    public function test_production_sql_second_run_stops_loudly_and_changes_nothing()
    {
        $this->runProductionSql();
        $conn = DB::connection('cintx_sql');
        $conn->table('cint_sample_batches')->insert(['expires_at' => '2026-12-17 11:00:00', 'created_at' => '2026-12-17 10:00:00']);
        $before = [$this->tables(self::SCHEMA_SQL), $conn->table('migrations')->count(), $conn->table('cint_sample_batches')->count()];

        $this->assertProductionSqlStops('STOP_tabella_cint_exchange_gia_esistente');
        $conn = DB::connection('cintx_sql');
        $this->assertEquals($before, [$this->tables(self::SCHEMA_SQL), $conn->table('migrations')->count(), $conn->table('cint_sample_batches')->count()]);
    }

    public function test_production_sql_stops_if_any_single_table_already_exists()
    {
        foreach (self::TABLES as $table) {
            $this->resetSqlSchema();
            DB::connection('cintx_sql')->statement('CREATE TABLE `' . $table . '` (`x` INT) ENGINE=InnoDB');

            $this->assertProductionSqlStops('STOP_tabella_cint_exchange_gia_esistente');
            $this->assertSame([$table], array_keys($this->tables(self::SCHEMA_SQL)), "nessuna tabella creata con $table gia' presente");
            $this->assertSame(0, DB::connection('cintx_sql')->table('migrations')->count());
        }
    }

    public function test_production_sql_keeps_legacy_cint_invites_untouched()
    {
        $this->createLegacyCintInvites('cintx_sql');
        $before = $this->legacySnapshot(self::SCHEMA_SQL, 'cintx_sql');

        $this->runProductionSql();

        $this->assertEquals($before, $this->legacySnapshot(self::SCHEMA_SQL, 'cintx_sql'));
        foreach (self::TABLES as $table) {
            $this->assertEquals($this->columns(self::SCHEMA_MIGRATION, $table), $this->columns(self::SCHEMA_SQL, $table), "colonne $table");
        }
    }

    public function test_production_sql_stops_if_cint_invites_is_not_the_legacy_table()
    {
        // cint_invites con la struttura Cint Exchange (prima versione): non e' la tabella legacy
        DB::connection('cintx_sql')->statement('CREATE TABLE `cint_invites` (`id` BIGINT UNSIGNED NOT NULL PRIMARY KEY, `batch_id` INT UNSIGNED NOT NULL) ENGINE=InnoDB');

        $this->assertProductionSqlStops('STOP_cint_invites_non_e_la_tabella_legacy');
        $this->assertSame(['cint_invites'], array_keys($this->tables(self::SCHEMA_SQL)));
    }

    public function test_production_sql_stops_on_wrong_user_id_collation()
    {
        $conn = DB::connection('cintx_sql');
        $conn->statement('DROP TABLE `t_user_info`');
        $conn->statement('CREATE TABLE `t_user_info` (`user_id` VARCHAR(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL PRIMARY KEY) ENGINE=MyISAM');

        $this->assertProductionSqlStops('STOP_user_id_non_latin1_swedish_ci');
        $this->assertSame([], array_keys($this->tables(self::SCHEMA_SQL)));
    }

    public function test_production_sql_stops_without_t_user_info_or_migrations()
    {
        $conn = DB::connection('cintx_sql');
        $conn->statement('DROP TABLE `t_user_info`');
        $this->assertProductionSqlStops('STOP_database_errato_manca_t_user_info');

        $this->resetSqlSchema();
        DB::connection('cintx_sql')->statement('DROP TABLE `migrations`');
        $this->assertProductionSqlStops('STOP_manca_tabella_migrations');
        $this->assertSame([], array_keys($this->tables(self::SCHEMA_SQL)));
    }

    // ------------------------------------------------- migration di rinomina

    public function test_rename_migration_renames_first_version_table_keeping_data_indexes_and_fk()
    {
        // schema locale creato con la prima versione della migration (tabella cint_invites)
        DB::statement('RENAME TABLE `cint_exchange_invites` TO `cint_invites`');
        $b1 = $this->batch();
        DB::table('cint_invites')->insert(['batch_id' => $b1, 'survey_id' => 1001, 'user_id' => 'U000000001', 'created_at' => '2026-12-16 10:00:00']);
        $indexes = $this->indexes(self::SCHEMA_MIGRATION, 'cint_invites');
        $columns = $this->columns(self::SCHEMA_MIGRATION, 'cint_invites');

        $this->renameMigration()->up();

        $this->assertFalse($this->tableExists(self::SCHEMA_MIGRATION, 'cint_invites'));
        $this->assertSame(1, DB::table('cint_exchange_invites')->where('user_id', 'U000000001')->count());
        $this->assertEquals($indexes, $this->indexes(self::SCHEMA_MIGRATION, 'cint_exchange_invites'));
        $this->assertEquals($columns, $this->columns(self::SCHEMA_MIGRATION, 'cint_exchange_invites'));
        $fks = array_column($this->foreignKeys(self::SCHEMA_MIGRATION), 'TABLE_NAME', 'CONSTRAINT_NAME');
        $this->assertSame('cint_exchange_invites', $fks['cx_invites_batch_fk']);

        // seconda esecuzione: nulla da fare
        $this->renameMigration()->up();
        $this->assertSame(1, DB::table('cint_exchange_invites')->count());
    }

    public function test_rename_migration_ignores_legacy_cint_invites()
    {
        $this->createLegacyCintInvites('cintx_mig');
        $before = $this->legacySnapshot(self::SCHEMA_MIGRATION, 'cintx_mig');

        $this->renameMigration()->up();
        $this->renameMigration()->down();

        $this->assertEquals($before, $this->legacySnapshot(self::SCHEMA_MIGRATION, 'cintx_mig'));
        $this->assertTrue($this->tableExists(self::SCHEMA_MIGRATION, 'cint_exchange_invites'));
    }

    public function test_rename_migration_is_a_no_op_without_cint_invites()
    {
        $before = $this->tables(self::SCHEMA_MIGRATION);
        $this->renameMigration()->up();
        $this->assertEquals($before, $this->tables(self::SCHEMA_MIGRATION));
    }

    public function test_rename_migration_refuses_ambiguous_schemas()
    {
        // entrambe le tabelle Cint Exchange presenti
        DB::statement('CREATE TABLE `cint_invites` LIKE `cint_exchange_invites`');
        $this->assertRenameRefused('Esistono sia cint_invites');
        $this->assertTrue($this->tableExists(self::SCHEMA_MIGRATION, 'cint_invites'));
        $this->assertTrue($this->tableExists(self::SCHEMA_MIGRATION, 'cint_exchange_invites'));

        // struttura non riconosciuta
        DB::statement('DROP TABLE `cint_invites`');
        DB::statement('CREATE TABLE `cint_invites` (`id` INT NOT NULL PRIMARY KEY, `foo` INT NULL) ENGINE=InnoDB');
        $this->assertRenameRefused('struttura non riconosciuta');
        $this->assertSame(['id', 'foo'], array_keys($this->columns(self::SCHEMA_MIGRATION, 'cint_invites')));
    }

    public function test_rename_migration_classifies_columns()
    {
        $this->renameMigration();
        $this->assertSame('exchange', \RenameCintInvitesToCintExchangeInvites::classify(['outcome_at', 'outcome', 'sent_at', 'created_at', 'user_id', 'survey_id', 'batch_id', 'id']));
        $this->assertSame('legacy', \RenameCintInvitesToCintExchangeInvites::classify(['id', 'member_id', 'project_id', 'loi', 'ir', 'survey_url', 'date_to_send', 'expires', 'invio', 'inviti', 'scadenza']));
        $this->assertSame('unknown', \RenameCintInvitesToCintExchangeInvites::classify(['id', 'batch_id', 'survey_id', 'user_id']));
    }

    public function test_indexes_and_unique_constraints()
    {
        $idx = $this->indexes(self::SCHEMA_MIGRATION, 'cint_exchange_invites');
        $this->assertSame(['0', 'survey_id,user_id'], $idx['cx_invites_survey_user']);
        $this->assertSame(['0', 'batch_id,user_id'], $idx['cx_invites_batch_user']);
        $this->assertSame(['1', 'sent_at,user_id'], $idx['cx_invites_sent_user']);
        $this->assertSame(['1', 'user_id,sent_at'], $idx['cx_invites_user_sent']);
        $this->assertSame(['0', 'id'], $idx['PRIMARY']);

        $bs = $this->indexes(self::SCHEMA_MIGRATION, 'cint_sample_batch_surveys');
        $this->assertSame(['0', 'batch_id,survey_id'], $bs['PRIMARY']);
        $this->assertSame(['1', 'survey_id'], $bs['cx_batch_surveys_survey']);

        $fks = array_column($this->foreignKeys(self::SCHEMA_MIGRATION), 'DELETE_RULE', 'CONSTRAINT_NAME');
        ksort($fks);
        $this->assertSame(['cx_batch_surveys_batch_fk' => 'RESTRICT', 'cx_invites_batch_fk' => 'RESTRICT'], $fks);

        $groups = $this->indexes(self::SCHEMA_MIGRATION, 'cint_survey_groups');
        $this->assertSame(['0', 'survey_group_id,survey_id'], $groups['PRIMARY']);
        $this->assertSame(['1', 'survey_id'], $groups['cx_groups_survey']);
    }

    public function test_migration_down_drops_all_tables()
    {
        (new \CreateCintSampleTables())->down();
        $this->assertSame([], array_values(array_intersect(self::TABLES, array_keys($this->tables(self::SCHEMA_MIGRATION)))));
    }

    public function test_batch_surveys_columns_keep_original_economic_values()
    {
        $cols = $this->columns(self::SCHEMA_MIGRATION, 'cint_sample_batch_surveys');
        $this->assertSame([
            'batch_id' => 'int(10) unsigned', 'survey_id' => 'bigint(20) unsigned',
            'revenue_per_interview' => 'decimal(16,9)', 'revenue_per_click' => 'decimal(16,9)',
            'currency_code' => 'char(3)', 'length_of_interview' => 'decimal(8,2)', 'conversion' => 'decimal(8,6)',
            'eur_exchange_rate' => 'decimal(12,6)', 'incentive_percent' => 'decimal(5,2)', 'incentive_bytes' => 'smallint(5) unsigned',
        ], array_map(function ($c) {
            return $c['type'];
        }, $cols));
        $this->assertSame('YES', $cols['revenue_per_click']['nullable'], 'RPC 0 diverso da non disponibile');
        $this->assertSame('YES', $cols['conversion']['nullable']);
        $this->assertSame('NO', $cols['revenue_per_interview']['nullable']);
        $this->assertSame('NO', $cols['incentive_bytes']['nullable']);

        // RPI come arriva dal Feed (stringa a 9 decimali) conservato senza perdite
        $b1 = $this->batch();
        $this->batchSurvey($b1, 1001, ['revenue_per_interview' => '4.409568160', 'revenue_per_click' => '0.000000000', 'conversion' => '0.123456']);
        $row = DB::table('cint_sample_batch_surveys')->where('batch_id', $b1)->first();
        $this->assertSame('4.409568160', $row->revenue_per_interview);
        $this->assertSame('0.000000000', $row->revenue_per_click);
        $this->assertSame('0.123456', $row->conversion);
        $this->assertSame('0.920000', $row->eur_exchange_rate);
        $this->assertSame('25.00', $row->incentive_percent);
        $this->assertSame(1000, (int) $row->incentive_bytes);
    }

    public function test_batch_survey_pair_is_unique_and_requires_existing_batch()
    {
        $b1 = $this->batch();
        $this->batchSurvey($b1, 1001);
        $this->assertDuplicate(function () use ($b1) {
            $this->batchSurvey($b1, 1001);
        });
        // stessa survey in un altro campione: ammessa (storico per campione)
        $this->batchSurvey($this->batch(), 1001);
        $this->assertSame(2, DB::table('cint_sample_batch_surveys')->where('survey_id', 1001)->count());

        try {
            $this->batchSurvey(999999, 1002);
            $this->fail('Una survey senza campione non deve essere inseribile');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }
        try {
            DB::table('cint_sample_batches')->where('id', $b1)->delete();
            $this->fail('Un campione con lo storico economico non deve essere cancellabile');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }
    }

    // ---------------------------------------------------------------- vincoli

    public function test_same_user_cannot_be_invited_twice_to_the_same_survey()
    {
        $b1 = $this->batch();
        $b2 = $this->batch();
        $this->invite($b1, 1001, 'U000000001');

        $this->assertDuplicate(function () use ($b2) {
            $this->invite($b2, 1001, 'U000000001');
        });
        // stessa survey, utente diverso: ammesso
        $this->invite($b2, 1001, 'U000000002');
        $this->assertSame(2, DB::table('cint_exchange_invites')->count());
    }

    public function test_same_user_cannot_appear_twice_in_the_same_batch()
    {
        $b1 = $this->batch();
        $this->invite($b1, 1001, 'U000000001');

        $this->assertDuplicate(function () use ($b1) {
            $this->invite($b1, 1002, 'U000000001');
        });
        // stesso utente, altro batch e altra survey: ammesso
        $this->invite($this->batch(), 1002, 'U000000001');
        $this->assertSame(2, DB::table('cint_exchange_invites')->count());
    }

    public function test_user_id_uniqueness_follows_t_user_info_collation()
    {
        // latin1_swedish_ci come t_user_info.user_id: 'abc' e 'ABC' sono lo stesso utente
        $b1 = $this->batch();
        $this->invite($b1, 1001, '00ABCDEF12');
        $this->assertDuplicate(function () use ($b1) {
            $this->invite($b1, 1002, '00abcdef12');
        });
    }

    public function test_foreign_key_restricts_batch_deletion_and_orphan_invites()
    {
        $b1 = $this->batch();
        $this->invite($b1, 1001, 'U000000001');

        try {
            DB::table('cint_sample_batches')->where('id', $b1)->delete();
            $this->fail('Un batch con inviti non deve essere cancellabile');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }
        try {
            $this->invite(999999, 1002, 'U000000002');
            $this->fail('Un invito senza batch non deve essere inseribile');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }

        // annullamento: prima le prenotazioni, poi il batch resta come traccia
        DB::table('cint_exchange_invites')->where('batch_id', $b1)->whereNull('sent_at')->delete();
        DB::table('cint_sample_batches')->where('id', $b1)->update(['status' => 8, 'closed_at' => now()]);
        $this->assertSame(0, DB::table('cint_exchange_invites')->count());
        $this->assertSame(1, DB::table('cint_sample_batches')->count());
    }

    public function test_failed_preparation_rolls_back_whole_batch()
    {
        $existing = $this->batch();
        $this->invite($existing, 1001, 'U000000009');

        try {
            DB::transaction(function () {
                $id = $this->batch();
                foreach (range(2000, 2006) as $sid) {
                    $this->batchSurvey($id, $sid);
                }
                DB::table('cint_survey_groups')->insertOrIgnore([['survey_group_id' => 77, 'survey_id' => 1001]]);
                $rows = [];
                for ($i = 1; $i <= 1500; $i++) {
                    $rows[] = ['batch_id' => $id, 'survey_id' => 2000 + ($i % 7), 'user_id' => sprintf('R%09d', $i), 'created_at' => now()];
                }
                foreach (array_chunk($rows, 1000) as $chunk) {
                    DB::table('cint_exchange_invites')->insert($chunk);
                }
                // conflitto con un invito gia' esistente: deve annullare tutto
                DB::table('cint_exchange_invites')->insert(['batch_id' => $id, 'survey_id' => 1001, 'user_id' => 'U000000009', 'created_at' => now()]);
            });
            $this->fail('Il duplicato doveva interrompere la preparazione');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        }

        $this->assertSame(1, DB::table('cint_sample_batches')->count(), 'nessun batch parziale');
        $this->assertSame(1, DB::table('cint_exchange_invites')->count(), 'nessun invito parziale');
        $this->assertSame(0, DB::table('cint_survey_groups')->count());
        $this->assertSame(0, DB::table('cint_sample_batch_surveys')->count(), 'nessuno storico economico parziale');
    }

    public function test_survey_group_associations_are_kept_and_not_duplicated()
    {
        // un sondaggio in piu' gruppi; associazioni storiche aggiunte, mai sostituite
        DB::table('cint_survey_groups')->insertOrIgnore([
            ['survey_group_id' => 10, 'survey_id' => 1001],
            ['survey_group_id' => 11, 'survey_id' => 1001],
        ]);
        // nuova preparazione: il feed ora riporta solo il gruppo 11 (+ nuovo 12)
        $inserted = DB::table('cint_survey_groups')->insertOrIgnore([
            ['survey_group_id' => 11, 'survey_id' => 1001],
            ['survey_group_id' => 12, 'survey_id' => 1001],
        ]);
        $this->assertSame(1, $inserted);
        $this->assertSame([10, 11, 12], DB::table('cint_survey_groups')->where('survey_id', 1001)->orderBy('survey_group_id')->pluck('survey_group_id')->map(function ($v) {
            return (int) $v;
        })->all());

        $this->assertDuplicate(function () {
            DB::table('cint_survey_groups')->insert(['survey_group_id' => 10, 'survey_id' => 1001]);
        });
    }

    public function test_sent_and_reserved_invites_are_distinguishable_by_dates()
    {
        $b1 = $this->batch(['status' => 2, 'exported_at' => '2026-12-16 10:20:00', 'export_count' => 2]);
        $this->invite($b1, 1001, 'U000000001');
        $this->invite($b1, 1002, 'U000000002');
        $this->assertSame(2, DB::table('cint_exchange_invites')->whereNull('sent_at')->count(), 'prenotati');

        DB::transaction(function () use ($b1) {
            $batch = DB::table('cint_sample_batches')->where('id', $b1)->lockForUpdate()->first();
            $this->assertSame(2, (int) $batch->status);
            DB::table('cint_sample_batches')->where('id', $b1)->where('status', 2)->update(['status' => 3, 'sent_at' => '2026-12-16 11:00:00']);
            DB::table('cint_exchange_invites')->where('batch_id', $b1)->update(['sent_at' => '2026-12-16 11:00:00']);
        });

        $batch = DB::table('cint_sample_batches')->find($b1);
        $this->assertSame('2026-12-16 10:00:00', $batch->created_at);
        $this->assertSame('2026-12-16 10:20:00', $batch->exported_at);
        $this->assertSame('2026-12-16 11:00:00', $batch->sent_at);
        $this->assertSame(2, DB::table('cint_exchange_invites')->where('sent_at', '>=', '2026-12-16 07:00:00')->distinct()->count('user_id'));
    }

    // ---------------------------------------------------------------- helper

    private function batch(array $attrs = []): int
    {
        return (int) DB::table('cint_sample_batches')->insertGetId($attrs + [
            'expires_at' => '2026-12-16 11:00:00',
            'created_at' => '2026-12-16 10:00:00',
        ]);
    }

    private function batchSurvey(int $batchId, int $surveyId, array $attrs = []): void
    {
        DB::table('cint_sample_batch_surveys')->insert($attrs + [
            'batch_id' => $batchId, 'survey_id' => $surveyId,
            'revenue_per_interview' => '4.000000000', 'currency_code' => 'USD',
            'eur_exchange_rate' => '0.920000', 'incentive_percent' => '25.00', 'incentive_bytes' => 1000,
        ]);
    }

    private function invite(int $batchId, int $surveyId, string $userId): void
    {
        DB::table('cint_exchange_invites')->insert([
            'batch_id' => $batchId, 'survey_id' => $surveyId, 'user_id' => $userId, 'created_at' => '2026-12-16 10:00:00',
        ]);
    }

    private function assertDuplicate(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Atteso errore di vincolo UNIQUE');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
            $this->assertStringContainsString('Duplicate', $e->getMessage());
        }
    }

    /** schema SQL vuoto con le sole tabelle esistenti in produzione che lo script controlla */
    private function resetSqlSchema(): void
    {
        DB::purge('cintx_sql');
        DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA_SQL . '`');
        DB::connection('mysql')->statement('CREATE DATABASE `' . self::SCHEMA_SQL . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        DB::purge('cintx_sql');
        $this->seedSqlSchema();
    }

    private function seedSqlSchema(): void
    {
        $conn = DB::connection('cintx_sql');
        $conn->statement('CREATE TABLE `migrations` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `migration` VARCHAR(255) NOT NULL, `batch` INT NOT NULL)');
        $conn->statement('CREATE TABLE `t_user_info` (`user_id` VARCHAR(10) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL PRIMARY KEY) ENGINE=MyISAM');
    }

    private function assertProductionSqlStops(string $code): void
    {
        try {
            $this->runProductionSql();
            $this->fail("Lo SQL doveva fermarsi con $code");
        } catch (QueryException $e) {
            $this->assertStringContainsString("Duplicate entry '$code'", $e->getMessage());
        }
        DB::purge('cintx_sql');
    }

    private function tableExists(string $schema, string $table): bool
    {
        return (bool) DB::connection('mysql')->selectOne('SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$schema, $table])->n;
    }

    /** riproduce la cint_invites della vecchia integrazione (struttura di millebytesdb) */
    private function createLegacyCintInvites(string $connection): void
    {
        $conn = DB::connection($connection);
        $conn->statement("CREATE TABLE `cint_invites` (
            `id` varchar(999) NOT NULL, `member_id` varchar(45) NOT NULL, `project_id` varchar(45) NOT NULL,
            `loi` int(11) DEFAULT NULL, `ir` int(11) DEFAULT NULL, `survey_url` varchar(999) DEFAULT NULL,
            `date_to_send` datetime DEFAULT NULL, `expires` datetime DEFAULT NULL, `invio` int(11) DEFAULT 0,
            `inviti` int(11) DEFAULT 0, `scadenza` varchar(999) DEFAULT NULL,
            PRIMARY KEY (`id`)
        ) ENGINE=MyISAM DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci");
        $conn->table('cint_invites')->insert([
            ['id' => '52197177294', 'member_id' => 'Z4QJ9089W1', 'project_id' => '6467242', 'survey_url' => 'https://example.invalid/a', 'date_to_send' => '2024-10-24 12:15:23', 'inviti' => 1],
            ['id' => '52197177276', 'member_id' => '3C60PYXRLF', 'project_id' => '6467242', 'survey_url' => 'https://example.invalid/b', 'date_to_send' => '2024-10-24 12:15:23', 'inviti' => 1],
        ]);
    }

    private function legacySnapshot(string $schema, string $connection): array
    {
        $info = DB::connection('mysql')->selectOne('SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$schema, 'cint_invites']);

        return [
            (array) $info,
            $this->columns($schema, 'cint_invites'),
            $this->indexes($schema, 'cint_invites'),
            DB::connection($connection)->table('cint_invites')->orderBy('id')->get()->map(function ($r) {
                return (array) $r;
            })->all(),
        ];
    }

    private function renameMigration(): \RenameCintInvitesToCintExchangeInvites
    {
        require_once base_path('database/migrations/' . self::RENAME_MIGRATION . '.php');

        return new \RenameCintInvitesToCintExchangeInvites();
    }

    private function assertRenameRefused(string $message): void
    {
        try {
            $this->renameMigration()->up();
            $this->fail('La migration doveva rifiutare lo schema ambiguo');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    private function runProductionSql(): void
    {
        $conn = DB::connection('cintx_sql');

        $sql = file_get_contents(base_path(self::PRODUCTION_SQL));
        $lines = array_filter(preg_split('/\R/', $sql), function ($line) {
            return strpos(ltrim($line), '--') !== 0;
        });
        foreach (explode(';', implode("\n", $lines)) as $statement) {
            if (trim($statement) !== '') {
                $conn->statement($statement);
            }
        }
    }

    private function tables(string $schema): array
    {
        $out = [];
        foreach (DB::connection('mysql')->select('SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME LIKE ? ORDER BY TABLE_NAME', [$schema, 'cint\\_%']) as $r) {
            $out[$r->TABLE_NAME] = ['engine' => $r->ENGINE, 'collation' => $r->TABLE_COLLATION];
        }
        // ordine fisso per il confronto
        uksort($out, function ($a, $b) {
            return array_search($a, self::TABLES) <=> array_search($b, self::TABLES);
        });

        return $out;
    }

    private function columns(string $schema, string $table): array
    {
        $out = [];
        $rows = DB::connection('mysql')->select('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_SET_NAME, COLLATION_NAME, EXTRA
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$schema, $table]);
        foreach ($rows as $r) {
            $out[$r->COLUMN_NAME] = [
                'type' => $r->COLUMN_TYPE, 'nullable' => $r->IS_NULLABLE, 'default' => $r->COLUMN_DEFAULT,
                'charset' => $r->CHARACTER_SET_NAME, 'collation' => $r->COLLATION_NAME, 'extra' => $r->EXTRA,
            ];
        }

        return $out;
    }

    /** nome indice => [NON_UNIQUE, colonne in ordine] */
    private function indexes(string $schema, string $table): array
    {
        $out = [];
        $rows = DB::connection('mysql')->select('SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$schema, $table]);
        foreach ($rows as $r) {
            if (!isset($out[$r->INDEX_NAME])) {
                $out[$r->INDEX_NAME] = [(string) $r->NON_UNIQUE, $r->COLUMN_NAME];
            } else {
                $out[$r->INDEX_NAME][1] .= ',' . $r->COLUMN_NAME;
            }
        }
        ksort($out);

        return $out;
    }

    private function foreignKeys(string $schema): array
    {
        $rows = DB::connection('mysql')->select('SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
            WHERE k.TABLE_SCHEMA = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME', [$schema]);

        return array_map(function ($r) {
            return (array) $r;
        }, $rows);
    }
}
