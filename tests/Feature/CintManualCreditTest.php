<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintEntryLinkSigner;
use App\Services\CintExchange\CintInviteAccessLink;
use App\Services\CintExchange\CintInviteIdentity;
use App\Services\CintExchange\CintInviteStartService;
use App\Services\CintExchange\CintManualCreditService as Credit;
use App\Services\CintExchange\CintOutcomeClassifier;
use App\Services\CintExchange\CintOutcomeService;
use App\Services\CintExchange\CintRedirectVerifier;
use App\Services\CintExchange\CintRespondentOutcomeStore;
use App\Services\CintExchange\CintRewardService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** "Autorizza accredito" (CintManualCreditService) su uno schema usa e getta; t_user_info e t_user_history MyISAM come in produzione. */
class CintManualCreditTest extends TestCase
{
    const SCHEMA = 'cms_cintx_manual_credit_test';
    const PID_KEY = 'pid-key-di-prova-0123456789abcdef';
    const HASH_KEY = 'FAKE-HASH-KEY-456';
    const WORKER = 'tests/cintExchange/respondent_outcomes/credit_worker.php';
    const SURVEY = 501;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'cache.default' => 'array', 'cint_exchange.pid_key' => self::PID_KEY, 'cint_exchange.hash_key' => self::HASH_KEY,
            'cint_exchange.access_link_key' => 'access-key-di-prova-0123456789abcdefgh', 'logging.default' => 'null',
            'logging.channels.cint_exchange' => ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class]]);
        URL::forceRootUrl('http://localhost');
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
        config(['database.connections.cintx_mcredit' => array_merge($base, ['database' => self::SCHEMA]), 'database.default' => 'cintx_mcredit']);
        DB::purge('cintx_mcredit');
        foreach (['2026_12_10_000001_create_cint_exchange_surveys_table' => 'CreateCintExchangeSurveysTable',
            '2026_12_16_000001_create_cint_sample_tables' => 'CreateCintSampleTables',
            '2026_12_17_000002_add_credit_columns_to_cint_exchange_invites' => 'AddCreditColumnsToCintExchangeInvites'] as $file => $class) {
            require_once base_path("database/migrations/$file.php");
            (new $class())->up();
        }
        preg_match_all('/^CREATE TABLE `millebytesdb`\..*?^  COMMENT=[^;]*;/ms', file_get_contents(base_path('docs/sql/cint_exchange_respondent_outcomes.sql')), $m);
        foreach ($m[0] as $create) {
            DB::unprepared(str_replace('`millebytesdb`', '`' . self::SCHEMA . '`', $create));
        }
        DB::statement('CREATE TABLE t_users (id INT(11) NOT NULL PRIMARY KEY, name VARCHAR(50) NOT NULL, password VARCHAR(50) NOT NULL, roles VARCHAR(255) NULL)');
        DB::table('t_users')->insert([['id' => 1, 'name' => 'capo', 'password' => '', 'roles' => 'admin'], ['id' => 2, 'name' => 'altro', 'password' => '', 'roles' => 'editor']]);
        DB::statement("CREATE TABLE `t_user_history` (
              `user_id` varchar(10) NOT NULL, `event_date` datetime NOT NULL, `event_type` varchar(45) NOT NULL,
              `event_info` varchar(255) NOT NULL, `prev_level` int(11) NOT NULL, `new_level` int(11) NOT NULL,
              `pagato` int(11) NOT NULL DEFAULT 0, `id` int(11) NOT NULL AUTO_INCREMENT, `codice` varchar(150) DEFAULT NULL,
              `giorno_paga` datetime DEFAULT NULL, `verifica` int(11) DEFAULT NULL, `ip` varchar(20) DEFAULT NULL,
              `codice2` varchar(150) DEFAULT NULL, PRIMARY KEY (`id`)
            ) ENGINE=MyISAM DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci");
        DB::statement("CREATE TABLE `t_user_info` (`user_id` varchar(10) NOT NULL DEFAULT '0', `points` int(11) DEFAULT 0, `active` tinyint(4) NOT NULL DEFAULT 1,
              PRIMARY KEY (`user_id`)) ENGINE=MyISAM DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci");
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('cintx_mcredit');
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
        } catch (\Throwable $e) {
            // schema mai creato
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ supporto

    private function invite(string $userId = 'U1', array $attrs = [], int $bytes = 370): int
    {
        DB::table('t_user_info')->insertOrIgnore(['user_id' => $userId, 'points' => 1000]);
        $now = CintClock::sql();
        $batchId = DB::table('cint_sample_batches')->insertGetId(['status' => 3, 'expires_at' => $now, 'created_at' => $now, 'sent_at' => $now]);
        DB::table('cint_sample_batch_surveys')->insert(['batch_id' => $batchId, 'survey_id' => self::SURVEY, 'revenue_per_interview' => 1.5,
            'currency_code' => 'USD', 'eur_exchange_rate' => 0.9, 'incentive_percent' => 25, 'incentive_bytes' => $bytes]);

        return (int) DB::table('cint_exchange_invites')->insertGetId($attrs + ['batch_id' => $batchId, 'survey_id' => self::SURVEY,
            'user_id' => $userId, 'created_at' => $now, 'sent_at' => $now]);
    }

    private function send(int $inviteId, array $over = [], int $ago = 700): void
    {
        $user = DB::table('cint_exchange_invites')->where('id', $inviteId)->value('user_id');
        $m = array_merge(json_decode(file_get_contents(base_path('tests/cintExchange/respondent_outcomes/respondent_v2.json')), true), [
            'respondent_id' => "S-$inviteId", 'panelist_id' => (new CintInviteIdentity())->pid($user), 'session_id' => CintInviteIdentity::mid($inviteId),
            'survey_id' => self::SURVEY, 'last_date' => '2026-12-18T09:00:00Z'], $over);
        $r = (new CintRespondentOutcomeStore())->storeBody(json_encode($m), time() - $ago);
        $this->assertSame([true, 1], [$r['ok'], $r['stored']]);
    }

    /** Completa senza redirect, con l'attesa gia' scaduta. @return int ID del caso da verificare */
    private function completeCase(int $inviteId): int
    {
        $this->send($inviteId);
        (new CintRespondentOutcomeStore())->processDueReviews();

        return $this->caseOf($inviteId);
    }

    /** Screenout registrato dal redirect, poi rettificato da Cint in completa. */
    private function positiveCase(int $inviteId): int
    {
        $this->send($inviteId, ['client_status' => 20]);
        $this->send($inviteId, ['client_status' => 11, 'last_date' => '2026-12-19T09:00:00Z']);

        return $this->caseOf($inviteId);
    }

    private function caseOf(int $inviteId): int
    {
        return (int) DB::table('cint_exchange_outcome_events')->where('respondent_id', "S-$inviteId")->where('review_status', 2)->max('id');
    }

    private function row(string $table, $id): array
    {
        return (array) DB::table($table)->where($table === 'cint_exchange_sessions' ? 'respondent_id' : 'id', $id)->first();
    }

    private function snapshot(): array
    {
        return array_map(function ($t) {
            return DB::table($t)->get()->map(function ($r) {
                return (array) $r;
            })->all();
        }, ['cint_exchange_invites', 'cint_exchange_outcome_events', 'cint_exchange_sessions', 't_user_info', 't_user_history']);
    }

    private function points(string $userId = 'U1'): int
    {
        return (int) DB::table('t_user_info')->where('user_id', $userId)->value('points');
    }

    /** Servizio con il blocco dell'accredito manuale aperto (solo nei test). */
    private function service(CintRewardService $reward = null): Credit
    {
        return new class(null, $reward) extends Credit {
            public function enabled(): bool
            {
                return true;
            }
        };
    }

    private function authorize(int $event): string
    {
        return $this->service()->authorize($event, 1, 'Verificato con Cint')['status'];
    }

    private function assertCountersCoherent(): void
    {
        foreach (DB::table('cint_exchange_sessions')->get() as $s) {
            $this->assertSame(DB::table('cint_exchange_outcome_events')->where('respondent_id', $s->respondent_id)->whereIn('review_status', [1, 2])->count(), (int) $s->unresolved_review_count);
        }
    }

    // ------------------------------------------------------------------ accredito riuscito

    public function test_completa_senza_redirect_accreditata_e_poi_chiusa()
    {
        $id = $this->invite();
        $event = $this->completeCase($id);
        $before = [$this->row('cint_exchange_outcome_events', $event), $this->row('cint_exchange_sessions', "S-$id"), $this->row('cint_exchange_invites', $id)];
        $r = $this->service()->authorize($event, 1, " Verificato\ncon Cint ");
        $this->assertSame([Credit::CREDITED, 370, 'U1'], [$r['status'], $r['bytes'], $r['user_id']]);

        $invite = $this->row('cint_exchange_invites', $id);
        $this->assertSame([2, null, null], [(int) $invite['credit_status'], $invite['outcome'], $invite['outcome_at']], 'esito originale (nessuno) conservato');
        $this->assertSame(1370, $this->points());
        $history = DB::table('t_user_history')->get();
        $this->assertCount(1, $history);
        $this->assertSame([(int) $invite['history_id'], 1000, 1370, "CINTX_INVITE_$id", 'interview_complete_cint'],
            [(int) $history[0]->id, (int) $history[0]->prev_level, (int) $history[0]->new_level, $history[0]->codice2, $history[0]->event_type]);

        $after = $this->row('cint_exchange_outcome_events', $event);
        $this->assertSame([3, 1, 'credit_authorized', "Verificato\ncon Cint"], [(int) $after['review_status'], (int) $after['reviewed_by'], $after['review_resolution'], $after['review_note']]);
        $changed = array_keys(array_diff_assoc(array_map('strval', $after), array_map('strval', $before[0])));
        $this->assertEqualsCanonicalizing(['review_status', 'reviewed_at', 'reviewed_by', 'review_resolution', 'review_note'], $changed);
        $this->assertEqualsCanonicalizing(['unresolved_review_count', 'updated_at'],
            array_keys(array_diff_assoc(array_map('strval', $this->row('cint_exchange_sessions', "S-$id")), array_map('strval', $before[1]))));
        $this->assertCountersCoherent();

        $snapshot = $this->snapshot();
        $this->assertSame(Credit::REFUSED, $this->authorize($event));
        $this->assertSame($snapshot, $this->snapshot(), 'seconda autorizzazione senza effetti');
    }

    public function test_riconciliazione_positiva_conserva_esito_originale()
    {
        $id = $this->invite('U1', ['outcome' => 1, 'outcome_at' => '2026-12-18 09:00:00']);
        $event = $this->positiveCase($id);
        $this->assertSame(['credit_review', 'positive'], [$this->row('cint_exchange_outcome_events', $event)['review_type'], $this->row('cint_exchange_outcome_events', $event)['reconciliation']]);
        $this->assertSame(Credit::CREDITED, $this->authorize($event));
        $invite = $this->row('cint_exchange_invites', $id);
        $this->assertSame([1, '2026-12-18 09:00:00', 2], [(int) $invite['outcome'], $invite['outcome_at'], (int) $invite['credit_status']]);
        $this->assertSame(['positive', 'positive'], [$this->row('cint_exchange_outcome_events', $event)['reconciliation'], $this->row('cint_exchange_sessions', "S-$id")['reconciliation']]);
        $this->assertSame([1370, 1], [$this->points(), DB::table('t_user_history')->count()]);
        $this->assertCountersCoherent();
    }

    public function test_completa_registrata_dal_redirect_ma_non_accreditata()
    {
        $id = $this->invite('U1', ['outcome' => 2, 'outcome_at' => '2026-12-18 09:00:00']);
        $event = $this->completeCase($id);
        $this->assertSame(Credit::CREDITED, $this->authorize($event));
        $invite = $this->row('cint_exchange_invites', $id);
        $this->assertSame([2, '2026-12-18 09:00:00', 2], [(int) $invite['outcome'], $invite['outcome_at'], (int) $invite['credit_status']]);
        $this->assertSame([1370, 1], [$this->points(), DB::table('t_user_history')->count()]);

        // senza la conferma di Cint nessun accredito, anche se il redirect dice completa
        $other = $this->invite('U2', ['outcome' => 2, 'outcome_at' => '2026-12-18 09:00:00']);
        $case = $this->completeCase($other);
        $this->send($other, ['client_status' => 28, 'last_date' => '2026-12-20T09:00:00Z']);
        $this->assertSame([Credit::REFUSED, 1000], [$this->authorize($case), $this->points('U2')]);
    }

    // ------------------------------------------------------------------ blocco fino al collaudo

    public function test_accredito_manuale_disabilitato_di_default()
    {
        $this->assertFalse(Credit::ENABLED);
        $event = $this->completeCase($this->invite());
        $before = $this->snapshot();
        config(['cint_exchange.manual_credit' => true, 'cint_exchange.manual_credit_enabled' => true]);   // nessuna configurazione lo apre
        $r = (new Credit())->authorize($event, 1, 'x');
        $this->assertSame([Credit::REFUSED, 'disabled'], [$r['status'], $r['reason']]);
        $this->withSession(['user' => 1]);
        $this->postJson("/cintExchange/esiti/verifiche/$event/accredita", ['conferma' => true, 'nota' => 'x', 'enabled' => true])->assertForbidden();
        $html = $this->getJson("/cintExchange/esiti/comunicazioni/$event")->assertOk()['html'];
        $this->assertStringContainsString('non è ancora abilitato', $html);
        $this->assertStringNotContainsString('data-cxe-credit-box', $html);
        $this->get('/cintExchange/esiti?scheda=verifiche')->assertOk()->assertSee('non è ancora abilitato');
        $this->assertSame($before, $this->snapshot());
    }

    // ------------------------------------------------------------------ rettifiche negative

    public function test_rettifica_registrata_dopo_la_verifica_ma_prima_della_presa_in_carico()
    {
        $id = $this->invite();
        $event = $this->completeCase($id);
        // la rettifica arriva quando check() e' gia' passato, subito prima dell'acquisizione
        $reward = new class extends CintRewardService {
            public $before;

            public function creditAuthorized(int $inviteId, ?int $outcome, string $respondentId, int $lastEventId): array
            {
                ($this->before)();

                return parent::creditAuthorized($inviteId, $outcome, $respondentId, $lastEventId);
            }
        };
        $reward->before = function () use ($id) {
            $this->send($id, ['client_status' => 26, 'last_date' => '2026-12-20T09:00:00Z']);
        };
        $this->assertSame(Credit::NOT_CREDITED, $this->service($reward)->authorize($event, 1, 'x')['status']);
        $this->assertSame([0, 1000, 0], [(int) $this->row('cint_exchange_invites', $id)['credit_status'], $this->points(), DB::table('t_user_history')->count()]);
        $e = $this->row('cint_exchange_outcome_events', $event);
        $this->assertSame([2, null, null, null, null], [(int) $e['review_status'], $e['reviewed_by'], $e['reviewed_at'], $e['review_resolution'], $e['review_note']], 'nessun accredito: nessuna autorizzazione sul caso');
        $this->assertSame('reversal_review', $this->row('cint_exchange_outcome_events', $this->caseOf($id))['review_type']);
        $this->assertCountersCoherent();
    }

    public function test_rettifica_in_corso_di_salvataggio_ferma_la_presa_in_carico()
    {
        $id = $this->invite();
        $event = $this->completeCase($id);
        // altra connessione: la transazione del webhook ha gia' cambiato la sessione, ma non e' ancora confermata
        config(['database.connections.cintx_webhook' => config('database.connections.cintx_mcredit')]);
        $webhook = DB::connection('cintx_webhook');
        $webhook->beginTransaction();
        $webhook->table('cint_exchange_sessions')->where('respondent_id', "S-$id")->update(['category' => 'quality_termination', 'last_event_id' => 999]);
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            // la verifica legge ancora la completa: l'acquisizione deve attendere il webhook, non accreditare
            $this->assertTrue($this->service()->check($event)['ok']);
            $this->assertSame(Credit::FAILED, $this->authorize($event));
            $this->assertSame([0, 1000, 0], [(int) $this->row('cint_exchange_invites', $id)['credit_status'], $this->points(), DB::table('t_user_history')->count()]);
        } finally {
            $webhook->commit();
            DB::purge('cintx_webhook');
        }
        $this->assertSame([Credit::REFUSED, 1000], [$this->authorize($event), $this->points()]);
    }

    public function test_rettifiche_successive_aprono_una_verifica_senza_storno()
    {
        foreach ([26, 28, 38, 20] as $n => $code) {
            foreach (['complete', 'positive'] as $kind) {
                $user = "U$n" . $kind[0];
                $id = $this->invite($user, $kind === 'positive' ? ['outcome' => 1, 'outcome_at' => CintClock::sql()] : []);
                $event = $kind === 'positive' ? $this->positiveCase($id) : $this->completeCase($id);
                $this->assertSame(Credit::CREDITED, $this->authorize($event));
                $invite = $this->row('cint_exchange_invites', $id);
                $this->send($id, ['client_status' => $code, 'last_date' => '2026-12-21T09:00:00Z'], 0);

                $case = $this->row('cint_exchange_outcome_events', $this->caseOf($id));
                $this->assertSame(['reversal_review', 'negative', 2], [$case['review_type'], $case['reconciliation'], (int) $case['review_status']], "$kind $code");
                $this->assertSame($invite, $this->row('cint_exchange_invites', $id));
                $this->assertSame(1370, $this->points($user));
                $this->assertSame('credit_authorized', $this->row('cint_exchange_outcome_events', $event)['review_resolution']);
            }
        }
        $this->assertSame(8, DB::table('t_user_history')->count());
        $this->assertCountersCoherent();
    }

    public function test_concorrenza_con_rettifiche_dal_webhook()
    {
        $invites = [];
        $events = [];
        for ($i = 0; $i < 12; $i++) {
            $invites[] = $id = $this->invite("U$i");
            $events[] = $this->completeCase($id);
        }
        $r = $this->runWorkers([['authorize', 1, $events], ['negative', 0, $invites], ['authorize', 3, array_reverse($events)]]);
        $this->assertStringNotContainsString('exception', json_encode($r));
        foreach ($invites as $i => $id) {
            $credited = (int) ($r[0]['results'][$events[$i]] === Credit::CREDITED) + (int) ($r[2]['results'][$events[$i]] === Credit::CREDITED);
            $this->assertLessThanOrEqual(1, $credited);
            $this->assertSame([1000 + 370 * $credited, $credited ? 2 : 0], [$this->points("U$i"), (int) $this->row('cint_exchange_invites', $id)['credit_status']]);
            $this->assertSame(1, DB::table('cint_exchange_outcome_events')->where('invite_id', $id)->where('review_type', 'reversal_review')->where('review_status', 2)->count());
            $e = $this->row('cint_exchange_outcome_events', $events[$i]);
            $this->assertSame($credited ? [3, 'credit_authorized'] : [2, null], [(int) $e['review_status'], $e['review_resolution']]);
        }
        $this->assertCountersCoherent();
    }

    // ------------------------------------------------------------------ condizioni

    public function test_condizioni_non_rispettate_nessuna_scrittura()
    {
        $invites = 'cint_exchange_invites';
        $sessions = 'cint_exchange_sessions';
        $events = 'cint_exchange_outcome_events';
        // [motivo atteso, tabella, valori alterati]
        $cases = [
            ['credit_processing', $invites, ['credit_status' => 1]],
            ['already_credited', $invites, ['credit_status' => 2]],
            ['credit_to_check', $invites, ['credit_status' => 3]],
            ['credit_inconsistent', $invites, ['history_id' => 999]],
            ['credit_inconsistent', $invites, ['credited_at' => '2026-12-18 09:00:00']],
            ['invite_uncertain', $invites, ['sent_at' => null]],
            ['redirect_present', $invites, ['outcome' => 1]],
            ['redirect_present', $invites, ['outcome' => 3]],
            ['invite_uncertain', $events, ['invite_id' => null]],
            ['invite_uncertain', $events, ['identity_status' => 'pid_mismatch']],
            ['invite_uncertain', $events, ['survey_id' => 999]],
            ['invite_uncertain', $sessions, ['invite_id' => null, 'identity_status' => 'pid_only']],
            ['invite_uncertain', $sessions, ['invite_id' => 987654]],
            ['complete_not_valid', $sessions, ['category' => 'quality_termination']],
            ['complete_not_valid', $sessions, ['is_final' => 0]],
            ['complete_not_valid', $events, ['category' => 'screenout']],
            ['order_uncertain', $sessions, ['max_last_date' => '2027-01-01 00:00:00.000000']],
            ['review_not_open', $events, ['review_status' => 1]],
            ['review_not_open', $events, ['review_status' => 3]],
            ['review_not_open', $events, ['review_status' => 4]],
            ['not_found', $events, ['review_status' => 0]],
            ['type_not_allowed', $events, ['review_type' => 'outcome_conflict']],
            ['type_not_allowed', $events, ['review_type' => 'reversal_review']],
            ['type_not_allowed', $events, ['review_type' => 'order_review']],
            ['incentive_missing', 'cint_sample_batch_surveys', ['incentive_bytes' => 0]],
            ['user_banned', 't_user_info', ['active' => 8]],
            ['user_not_found', 't_user_info', ['user_id' => 'ALTRO']],
        ];
        $id = $this->invite();
        $event = $this->completeCase($id);
        foreach ($cases as list($reason, $table, $set)) {
            $original = (array) DB::table($table)->first(array_keys($set));
            $original = array_intersect_key($original, $set);
            DB::table($table)->when($table === $events, function ($q) use ($event) {
                $q->where('id', $event);
            })->update($set);
            $before = $this->snapshot();
            $r = $this->service()->authorize($event, 1, 'x');
            $this->assertSame([Credit::REFUSED, $reason], [$r['status'], $r['reason']], json_encode($set));
            $this->assertSame($before, $this->snapshot(), json_encode($set));
            DB::table($table)->when($table === $events, function ($q) use ($event) {
                $q->where('id', $event);
            })->update($original);
        }
        DB::table('cint_sample_batch_surveys')->delete();
        $this->assertSame('incentive_missing', $this->service()->check($event)['reason']);
        $this->assertSame('not_found', $this->service()->check(999999)['reason']);
        foreach ([[0, 'x'], [1, '  '], [1, str_repeat('a', 501)]] as list($operator, $note)) {
            try {
                $this->service()->authorize($event, $operator, $note);
                $this->fail('dati non validi accettati');
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_completa_poi_rettificata_negativamente_non_accreditabile()
    {
        $id = $this->invite();
        $event = $this->completeCase($id);
        $this->send($id, ['client_status' => 26, 'last_date' => '2026-12-20T09:00:00Z']);
        $this->assertSame('complete_not_valid', $this->service()->check($event)['reason']);
        // completa arrivata in ritardo dopo la rettifica: esito attuale incerto
        $this->send($id, ['client_status' => 10, 'last_date' => '2026-12-19T09:00:00Z']);
        $this->assertSame('order_uncertain', $this->service()->check($event)['reason']);
        $this->assertSame(1000, $this->points());
    }

    // ------------------------------------------------------------------ errori

    public function test_accredito_non_riuscito_caso_aperto_e_nessun_ritentativo()
    {
        $id = $this->invite();
        $event = $this->completeCase($id);
        DB::statement('RENAME TABLE t_user_history TO t_user_history_off');
        $this->assertSame(Credit::NOT_CREDITED, $this->authorize($event));
        DB::statement('RENAME TABLE t_user_history_off TO t_user_history');
        $this->assertSame([3, 2], [(int) $this->row('cint_exchange_invites', $id)['credit_status'], (int) $this->row('cint_exchange_outcome_events', $event)['review_status']]);
        $points = $this->points();
        $e = $this->row('cint_exchange_outcome_events', $event);
        $this->assertSame([1, 'credit_authorized', 'Verificato con Cint'], [(int) $e['reviewed_by'], $e['review_resolution'], $e['review_note']], 'autorizzazione conservata');

        $this->assertSame(Credit::REFUSED, $this->authorize($event));
        $this->assertSame([$points, 0], [$this->points(), DB::table('t_user_history')->count()]);
        $this->assertCountersCoherent();
    }

    public function test_accredito_riuscito_ma_chiusura_fallita()
    {
        $id = $this->invite();
        $event = $this->completeCase($id);
        DB::table('cint_exchange_sessions')->update(['unresolved_review_count' => 0]);   // la chiusura fallisce e si annulla
        $this->assertSame(Credit::CREDITED_NOT_CLOSED, $this->authorize($event));
        $this->assertSame([2, 2, 1370], [(int) $this->row('cint_exchange_invites', $id)['credit_status'], (int) $this->row('cint_exchange_outcome_events', $event)['review_status'], $this->points()]);
        DB::table('cint_exchange_sessions')->update(['unresolved_review_count' => 1]);
        $this->assertSame(Credit::REFUSED, $this->authorize($event));
        // l'autorizzazione resta sul caso aperto, visibile nel dettaglio
        $e = $this->row('cint_exchange_outcome_events', $event);
        $this->assertSame([1, 'credit_authorized', 'Verificato con Cint'], [(int) $e['reviewed_by'], $e['review_resolution'], $e['review_note']]);
        $this->assertNotNull($e['reviewed_at']);
        $html = $this->withSession(['user' => 1])->getJson("/cintExchange/esiti/comunicazioni/$event")['html'];
        $this->assertStringContainsString('Accredito autorizzato da <strong>capo</strong>', $html);

        // chiusura di un altro operatore: restano entrambi
        $store = new CintRespondentOutcomeStore();
        $this->assertSame('note_too_long', $store->closeReview($event, 5, 'credit_already_done', str_repeat('a', 401)));
        $this->assertSame('closed', $store->closeReview($event, 5, 'credit_already_done', str_repeat('è', 400)));
        $closed = $this->row('cint_exchange_outcome_events', $event);
        $this->assertSame([3, 5, 'credit_already_done'], [(int) $closed['review_status'], (int) $closed['reviewed_by'], $closed['review_resolution']]);
        $this->assertSame("Accredito autorizzato dall'operatore 1 il " . CintClock::display($e['reviewed_at']) . ": Verificato con Cint\nChiusura: " . str_repeat('è', 400), $closed['review_note']);
        $this->assertSame([1370, 1], [$this->points(), DB::table('t_user_history')->count()]);
        $this->assertCountersCoherent();
    }

    public function test_autorizzazione_tracciata_anche_se_il_processo_si_interrompe()
    {
        $id = $this->invite();
        $event = $this->completeCase($id);
        $reward = new class extends CintRewardService {
            public function creditAuthorized(int $inviteId, ?int $outcome, string $respondentId, int $lastEventId): array
            {
                parent::creditAuthorized($inviteId, $outcome, $respondentId, $lastEventId);
                throw new \RuntimeException('interrotto dopo l\'accredito');
            }
        };
        $this->assertSame(Credit::FAILED, $this->service($reward)->authorize($event, 1, str_repeat('n', 500))['status']);
        $e = $this->row('cint_exchange_outcome_events', $event);
        $this->assertSame([2, 1, 'credit_authorized', str_repeat('n', 500)], [(int) $e['review_status'], (int) $e['reviewed_by'], $e['review_resolution'], $e['review_note']]);
        $this->assertSame('closed', (new CintRespondentOutcomeStore())->closeReview($event, 2147483647, 'credit_already_done', str_repeat('m', 400)));
        $note = $this->row('cint_exchange_outcome_events', $event)['review_note'];
        $this->assertStringContainsString(str_repeat('n', 500), $note);
        $this->assertStringEndsWith(str_repeat('m', 400), $note);
        $this->assertSame([1370, 1], [$this->points(), DB::table('t_user_history')->count()]);
    }

    public function test_senza_traccia_nessun_accredito()
    {
        $id = $this->invite();
        $event = $this->completeCase($id);
        DB::unprepared("CREATE TRIGGER cx_no_trace BEFORE UPDATE ON cint_exchange_outcome_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'prova'");
        $before = $this->snapshot();
        $this->assertSame(Credit::NOT_CREDITED, $this->authorize($event));
        $this->assertSame($before, $this->snapshot());
    }

    // ------------------------------------------------------------------ redirect e start.php

    public function test_dopo_l_accredito_manuale_ne_redirect_ne_start_riaprono_l_invito()
    {
        $this->assertFalse(CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED, 'blocco di produzione invariato');
        $id = $this->invite();
        $event = $this->completeCase($id);
        $token = (new CintInviteAccessLink())->token(DB::table('cint_exchange_invites')->where('id', $id)->first());
        $this->assertNotSame('used', (new CintInviteStartService())->check($token)['status']);
        $this->assertSame(Credit::CREDITED, $this->authorize($event));

        $open = new class extends CintInviteStartService {
            protected function accessEnabled(): bool
            {
                return true;
            }
        };
        foreach ([(new CintInviteStartService())->check($token), $open->start($token)] as $r) {
            $this->assertSame(['used', 'credit_recorded'], [$r['status'], $r['reason']]);
        }

        // redirect arrivato in ritardo (blocco aperto solo nel test): esito registrato, nessun secondo accredito
        $signer = new CintEntryLinkSigner(self::HASH_KEY);
        $service = new class(new CintRedirectVerifier($signer), new CintOutcomeClassifier(), new CintInviteIdentity(self::PID_KEY)) extends CintOutcomeService {
            protected function redirectRecordingEnabled(): bool
            {
                return true;
            }
        };
        $r = $service->handleRedirect($signer->sign('https://cint.millebytes.com/complete_it.php?pid=' . (new CintInviteIdentity())->pid('U1')
            . '&mid=' . CintInviteIdentity::mid($id) . '&survey_id=' . self::SURVEY . '&marketplace_status=3&client_status=10'));
        $this->assertSame(['recorded', 'already_credited'], [$r['status'], $r['credit']['result']]);
        $this->assertSame([1370, 1], [$this->points(), DB::table('t_user_history')->count()]);
    }

    // ------------------------------------------------------------------ concorrenza (processi separati)

    private function runWorkers(array $jobs): array
    {
        $start = microtime(true) + 2.5;
        $procs = [];
        foreach ($jobs as list($mode, $operator, $ids)) {
            $cmd = '"' . PHP_BINARY . '" "' . base_path(self::WORKER) . '" ' . self::SCHEMA . " $mode $operator " . implode(',', $ids) . sprintf(' %.6F', $start);
            $pipes = [];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), null, ['bypass_shell' => true]);
            $this->assertIsResource($p);
            $procs[] = [$p, $pipes];
        }
        $out = [];
        foreach ($procs as list($p, $pipes)) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), $stderr);
            $out[] = json_decode($stdout, true);
        }

        return $out;
    }

    public function test_concorrenza_tra_operatori_e_redirect_un_solo_accredito()
    {
        $invites = [];
        $events = [];
        for ($i = 0; $i < 12; $i++) {
            $invites[] = $id = $this->invite("U$i");
            $events[] = $this->completeCase($id);
        }
        $r = $this->runWorkers([['authorize', 1, $events], ['authorize', 3, $events], ['authorize', 4, array_reverse($events)], ['redirect', 0, $invites], ['redirect', 0, array_reverse($invites)]]);
        $this->assertStringNotContainsString('exception', json_encode($r));
        foreach ($invites as $i => $id) {
            $this->assertSame(1370, $this->points("U$i"), "invito $id: " . json_encode($r));
            $this->assertSame(1, DB::table('t_user_history')->where('codice2', "CINTX_INVITE_$id")->count());
            $this->assertSame(2, (int) $this->row('cint_exchange_invites', $id)['credit_status']);
            // caso chiuso se e solo se l'accredito e' di un'autorizzazione
            $authorized = 0;
            foreach ($r as $w) {
                $authorized += (int) ($w['mode'] === 'authorize' && $w['results'][$events[$i]] === Credit::CREDITED);
            }
            $e = $this->row('cint_exchange_outcome_events', $events[$i]);
            $this->assertSame($authorized ? [3, 'credit_authorized'] : [2, null], [(int) $e['review_status'], $e['review_resolution']]);
            $this->assertLessThanOrEqual(1, $authorized);
        }
        $this->assertCountersCoherent();
    }

    public function test_concorrenza_con_chiudi_verifica_mai_accreditato_e_chiuso_come_non_dovuto()
    {
        $events = [];
        for ($i = 0; $i < 12; $i++) {
            $events["U$i"] = $this->completeCase($this->invite("U$i"));
        }
        $list = array_values($events);
        $r = $this->runWorkers([['authorize', 1, $list], ['close', 3, $list], ['authorize', 4, array_reverse($list)], ['close', 5, array_reverse($list)]]);
        $this->assertStringNotContainsString('exception', json_encode($r));
        foreach ($events as $user => $event) {
            $e = $this->row('cint_exchange_outcome_events', $event);
            $this->assertSame(3, (int) $e['review_status']);
            $this->assertSame($e['review_resolution'] === 'credit_authorized' ? 1370 : 1000, $this->points($user), $e['review_resolution']);
        }
        $this->assertCountersCoherent();
    }

    // ------------------------------------------------------------------ rotta e pagina

    public function test_rotta_solo_admin_con_conferma_e_nota()
    {
        $this->app->instance(Credit::class, $this->service());
        $event = $this->completeCase($this->invite());
        $url = "/cintExchange/esiti/verifiche/$event/accredita";
        $detail = "/cintExchange/esiti/comunicazioni/$event";
        $ok = ['conferma' => true, 'nota' => 'Verificato'];
        $this->post($url)->assertRedirect(route('login'));
        config(['cint_exchange.review_close_roles' => 'admin,editor']);   // la chiusura puo' essere ampliata, l'accredito no
        $before = $this->snapshot();
        $this->withSession(['user' => 2]);
        $this->postJson($url, $ok)->assertForbidden();
        $this->assertStringNotContainsString('data-cxe-credit-box', $this->getJson($detail)->assertOk()['html']);
        $this->withSession(['user' => 1]);
        foreach ([[], ['nota' => 'x'], ['conferma' => false, 'nota' => 'x'], ['conferma' => 'no', 'nota' => 'x'], ['conferma' => true], ['conferma' => true, 'nota' => ' ']] as $bad) {
            $this->postJson($url, $bad)->assertStatus(422);
        }
        $this->assertSame($before, $this->snapshot());

        $html = $this->getJson($detail)['html'];
        $this->assertStringContainsString("data-cxe-credit-box=\"$event\"", $html);
        $this->assertStringContainsString('370 Bytes', $html);
        $this->postJson('/cintExchange/esiti/verifiche/999999/accredita', $ok)->assertNotFound();
        $this->postJson($url, $ok)->assertOk()->assertJson(['status' => 'credited']);
        $this->postJson($url, $ok)->assertStatus(409);
        $this->assertSame(1370, $this->points());

        $html = $this->getJson($detail)['html'];
        $this->assertStringContainsString('Accredito autorizzato', $html);
        $this->assertStringNotContainsString('data-cxe-review-form', $html);
    }

    public function test_dettaglio_spiega_perche_non_autorizzabile()
    {
        $this->app->instance(Credit::class, $this->service());
        $id = $this->invite();
        $event = $this->completeCase($id);
        DB::table('cint_exchange_invites')->where('id', $id)->update(['credit_status' => 3]);
        $html = $this->withSession(['user' => 1])->getJson("/cintExchange/esiti/comunicazioni/$event")['html'];
        $this->assertStringContainsString('Accredito non autorizzabile', $html);
        $this->assertStringContainsString('nessun nuovo tentativo', $html);
        $this->assertStringNotContainsString('data-cxe-credit-box', $html);
    }
}
