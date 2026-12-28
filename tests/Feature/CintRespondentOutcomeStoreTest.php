<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintInviteIdentity;
use App\Services\CintExchange\CintRespondentOutcomeService as S;
use App\Services\CintExchange\CintRespondentOutcomeStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * CintRespondentOutcomeStore su uno schema usa e getta, con le tabelle create dallo script SQL approvato
 * (docs/sql/cint_exchange_respondent_outcomes.sql, nome dello schema sostituito).
 */
class CintRespondentOutcomeStoreTest extends TestCase
{
    const SCHEMA = 'cms_cintx_ro_store_test';
    const PID_KEY = 'pid-key-di-prova-0123456789abcdef';
    const SURVEY = 86470326;
    const NOW = 1797584400;
    const WORKER = 'tests/cintExchange/respondent_outcomes/store_worker.php';

    /** @var string[] */
    private $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cint_exchange.pid_key' => self::PID_KEY]);
        config(['logging.channels.cint_exchange' => ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class]]);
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
        config(['database.connections.cintx_ro_store' => array_merge($base, ['database' => self::SCHEMA])]);
        config(['database.default' => 'cintx_ro_store']);
        DB::purge('cintx_ro_store');
        require_once base_path('database/migrations/2026_12_16_000001_create_cint_sample_tables.php');
        require_once base_path('database/migrations/2026_12_17_000002_add_credit_columns_to_cint_exchange_invites.php');
        (new \CreateCintSampleTables())->up();
        (new \AddCreditColumnsToCintExchangeInvites())->up();

        $sql = file_get_contents(base_path('docs/sql/cint_exchange_respondent_outcomes.sql'));
        $this->assertSame(2, preg_match_all('/^CREATE TABLE `millebytesdb`\..*?^  COMMENT=[^;]*;/ms', $sql, $m));
        foreach ($m[0] as $create) {
            $create = str_replace('`millebytesdb`', '`' . self::SCHEMA . '`', $create);
            $this->assertStringNotContainsString('millebytesdb', $create);
            DB::unprepared($create);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
        try {
            DB::purge('cintx_ro_store');
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
        } catch (\Throwable $e) {
            // schema mai creato
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ supporto

    private function invite(string $userId = 'U1', array $attrs = [], int $surveyId = self::SURVEY): string
    {
        $batchId = (int) DB::table('cint_sample_batches')->insertGetId(['status' => 3, 'expires_at' => CintClock::sql(),
            'created_at' => CintClock::sql(), 'sent_at' => CintClock::sql()]);

        return (string) DB::table('cint_exchange_invites')->insertGetId(array_merge(['batch_id' => $batchId, 'survey_id' => $surveyId,
            'user_id' => $userId, 'created_at' => CintClock::sql(), 'sent_at' => CintClock::sql()], $attrs));
    }

    private function message(string $inviteId = null, array $over = [], string $userId = 'U1'): array
    {
        $m = json_decode(file_get_contents(base_path('tests/cintExchange/respondent_outcomes/respondent_v2.json')), true);
        $m['panelist_id'] = (new CintInviteIdentity())->pid($userId);
        $m['session_id'] = $inviteId !== null ? CintInviteIdentity::mid($inviteId) : '';

        return array_merge($m, $over);
    }

    private function store(array $messages, int $now = self::NOW): array
    {
        return (new CintRespondentOutcomeStore())->storeBody(json_encode($messages), $now);
    }

    private function events(): array
    {
        return DB::table('cint_exchange_outcome_events')->orderBy('id')->get()->all();
    }

    private function sessionRow(string $rid = '8F2C1A7E-0B44-4D2B-9A61-3C5E7D9F1B20')
    {
        return DB::table('cint_exchange_sessions')->where('respondent_id', $rid)->first();
    }

    private function invites(): array
    {
        return DB::table('cint_exchange_invites')->orderBy('id')->get()->map(function ($r) {
            return (array) $r;
        })->all();
    }

    /** Query di controllo 3.2 dello script SQL, piu' i conteggi del registro. */
    private function assertCoherent(): void
    {
        $bad = DB::select('SELECT s.respondent_id FROM cint_exchange_sessions s
            LEFT JOIN cint_exchange_outcome_events e ON e.respondent_id = s.respondent_id
            GROUP BY s.respondent_id, s.unresolved_review_count, s.event_count, s.out_of_order_count, s.first_event_id, s.last_event_id
            HAVING s.unresolved_review_count <> SUM(e.review_status IN (1, 2)) OR s.event_count <> COUNT(e.id)
                OR s.out_of_order_count <> SUM(e.out_of_order) OR s.first_event_id <> MIN(e.id) OR s.last_event_id <> MAX(e.id)
                OR COUNT(e.id) = 0');
        $this->assertSame([], $bad);
    }

    // ------------------------------------------------------------------ salvataggio

    public function test_primo_messaggio_registro_e_sessione()
    {
        $id = $this->invite();
        $before = $this->invites();
        $r = $this->store([$this->message($id)]);

        $this->assertSame([true, null, 1, 1, 0, 0, 0, 1], [$r['ok'], $r['reason'], $r['received'], $r['stored'], $r['duplicates'],
            $r['invalid'], $r['failed'], $r['reviews']]);
        $e = $this->events()[0];
        $this->assertSame((int) $e->id, $r['messages'][0]['event_id']);
        $this->assertSame([S::ID_MATCHED, $id, $id, 'complete', 2, 1, 'new', S::D_COMPLETE_REVIEW, S::REVIEW_SCHEDULED],
            [$e->identity_status, (string) $e->invite_id, (string) $e->claimed_invite_id, $e->category, (int) $e->outcome, (int) $e->is_final,
                $e->event, $e->decision, (int) $e->review_status]);
        $this->assertSame(CintClock::sql(self::NOW) . '.000000', $e->received_at);
        $this->assertSame(CintClock::sql(self::NOW + 600) . '.000000', $e->review_due_at);
        $this->assertSame('2026-12-18 09:12:31.418000', $e->entry_date);

        $s = $this->sessionRow();
        $this->assertSame([$id, 1, 1, (int) $e->id, (int) $e->id, (int) $e->id, $e->last_date],
            [(string) $s->invite_id, (int) $s->event_count, (int) $s->unresolved_review_count, (int) $s->first_event_id,
                (int) $s->last_event_id, (int) $s->last_review_event_id, $s->max_last_date]);
        $this->assertSame($before, $this->invites(), 'inviti mai modificati');
        $this->assertCoherent();
    }

    public function test_nessun_dato_personale_salvato()
    {
        $id = $this->invite('UTENTE9');
        $m = $this->message($id, ['email' => 'x@example.com'], 'UTENTE9');
        $this->store([$m]);
        $dump = json_encode([$this->events(), $this->sessionRow()]);
        foreach (['UTENTE9', 'x@example.com', $m['panelist_id']] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
        $this->assertSame('unknown_fields:email', $this->events()[0]->warnings);
        $this->assertTrue(json_decode($this->events()[0]->payload, true)['pid_present']);
    }

    public function test_duplicati_contati_senza_toccare_sessione_e_casi()
    {
        $id = $this->invite();
        $first = $this->message($id, ['client_status' => 20]);
        $second = $this->message($id, ['client_status' => 40, 'last_date' => '2026-12-18T10:00:00.000Z']);
        $r = $this->store([$first, $first, $second]);   // duplicato nello stesso corpo
        $this->assertSame(['stored', 'duplicate', 'stored'], array_column($r['messages'], 'status'));
        $session = $this->sessionRow();

        $r = $this->store([$first], self::NOW + 60);     // retry di un messaggio che non e' l'ultimo
        $this->assertSame([true, 0, 1, 0], [$r['ok'], $r['stored'], $r['duplicates'], $r['reviews']]);
        $this->store([$first], self::NOW - 60);          // ricezione con orologio precedente

        $e = $this->events();
        $this->assertSame([4, 1], [(int) $e[0]->receive_count, (int) $e[1]->receive_count]);
        $this->assertSame([CintClock::sql(self::NOW) . '.000000', CintClock::sql(self::NOW + 60) . '.000000'], [$e[0]->received_at, $e[0]->last_received_at]);
        $this->assertEquals($session, $this->sessionRow());
        $this->assertCoherent();
    }

    public function test_stesse_decisioni_del_servizio_tra_corpi_diversi()
    {
        $id = $this->invite();
        $messages = [
            $this->message($id, ['marketplace_status' => 3, 'client_status' => 1, 'last_date' => '2026-12-18T09:10:00.000Z']),    // in corso
            $this->message($id, ['last_date' => '2026-12-18T09:27:00.000100Z']),                                                // completa
            $this->message($id, ['client_status' => 20, 'last_date' => '2026-12-18T09:27:00.000050Z']),                          // fuori ordine di 50 microsecondi
            $this->message($id, ['client_status' => 11, 'last_date' => '2026-12-20T09:00:00.000Z']),                             // positiva
            $this->message($id, ['client_status' => 26, 'last_date' => '2026-12-21T09:00:00.000Z', 'reconciliation_reason_description' => 'Speeder']),
            $this->message($id, ['client_status' => 40, 'last_date' => '2026-12-22T09:00:00.000Z']),
        ];
        $expected = (new S())->processBody(json_encode($messages), null, self::NOW)['results'];
        foreach ($messages as $m) {
            $this->assertTrue($this->store([$m])['ok']);
        }
        $e = $this->events();
        foreach (['event', 'decision', 'reconciliation'] as $k) {
            $this->assertSame(array_column($expected, $k), array_column($e, $k), $k);
        }
        $this->assertSame(S::EV_OUT_OF_ORDER, $e[2]->event);
        $s = $this->sessionRow();
        $this->assertSame([6, 1, 40, 'negative'], [(int) $s->event_count, (int) $s->out_of_order_count, (int) $s->client_status, $s->reconciliation]);
        // casi: completa, fuori ordine, positiva, negativa; nessuno chiuso o sostituito dai successivi
        $this->assertSame([4, (int) $e[4]->id], [(int) $s->unresolved_review_count, (int) $s->last_review_event_id]);
        $this->assertSame([0, 1, 2, 2, 2, 0], array_map('intval', array_column($e, 'review_status')));
        $this->assertCoherent();
    }

    public function test_messaggi_senza_identificazione_e_sessioni_miste()
    {
        $id = $this->invite();
        $r = $this->store([
            $this->message($id, ['respondent_id' => 'R-A']),
            $this->message(null, ['respondent_id' => 'R-B', 'panelist_id' => '', 'marketplace_status' => 236, 'client_status' => -1]),
            $this->message($id, ['respondent_id' => 'R-C'], 'ALTRO'),
            $this->message($id, ['respondent_id' => 'R-A', 'client_status' => 26]),
            $this->message($id, ['respondent_id' => 12345, 'client_status' => 20]),
            $this->message($id, ['respondent_id' => 'r-a', 'client_status' => 20]),   // maiuscole distinte
        ]);
        $this->assertTrue($r['ok']);
        $this->assertSame([0, 1, 2, 3, 4, 5], array_keys($r['messages']));
        $this->assertSame([S::D_COMPLETE_REVIEW, S::D_STATS_ONLY, S::D_STATS_ONLY, S::D_REVERSAL_REVIEW, S::D_RECORD, S::D_RECORD],
            array_column($r['messages'], 'decision'));
        $this->assertSame([null, S::ID_ANONYMOUS_DOCUMENTED], [$this->sessionRow('R-B')->invite_id, $this->sessionRow('R-B')->identity_status]);
        $c = DB::table('cint_exchange_outcome_events')->where('respondent_id', 'R-C')->first();
        $this->assertSame([null, $id, S::ID_PID_MISMATCH], [$c->invite_id, (string) $c->claimed_invite_id, $c->identity_status]);
        $this->assertSame(5, DB::table('cint_exchange_sessions')->count());
        $this->assertCoherent();
    }

    // ------------------------------------------------------------------ rettifiche non identificate su sessioni accreditate

    /** Sessione $rid con una completa certa e invito nello stato di accredito indicato. */
    private function creditedSession(string $rid, string $user, int $credit = 2): string
    {
        $id = $this->invite($user, ['outcome' => 2, 'outcome_at' => CintClock::sql(), 'credit_status' => $credit]);
        $this->store([$this->message($id, ['respondent_id' => $rid], $user)]);

        return $id;
    }

    private function lastEvent(string $rid)
    {
        return DB::table('cint_exchange_outcome_events')->where('respondent_id', $rid)->orderByDesc('id')->first();
    }

    public function test_rettifica_non_identificata_su_sessione_accreditata_apre_una_verifica()
    {
        $other = $this->invite('ALTRO', ['outcome' => 2, 'credit_status' => 2]);
        $variants = [
            S::ID_ANONYMOUS_UNEXPECTED => ['panelist_id' => '', 'session_id' => ''],
            S::ID_PID_ONLY             => ['session_id' => ''],
            S::ID_PID_MISSING          => ['panelist_id' => ''],
            S::ID_FOREIGN              => ['panelist_id' => 'estraneo', 'session_id' => 'estraneo'],
            S::ID_INVITE_NOT_FOUND     => ['session_id' => CintInviteIdentity::mid('999999')],
            S::ID_SURVEY_MISMATCH      => ['survey_id' => 111],
            S::ID_PID_MISMATCH         => ['session_id' => CintInviteIdentity::mid($other)],   // MID di un altro invito accreditato
        ];
        $n = 0;
        foreach ($variants as $status => $over) {
            foreach ([26, 28, 38] as $code) {
                $rid = 'R-' . ++$n;
                $id = $this->creditedSession($rid, "U$n");
                $before = $this->invites();
                $message = $this->message($id, array_merge(['respondent_id' => $rid, 'client_status' => $code, 'last_date' => '2026-12-20T09:00:00Z'], $over), "U$n");
                $r = $this->store([$message]);
                $this->assertSame([1, 1, S::D_REVERSAL_REVIEW], [$r['stored'], $r['reviews'], $r['messages'][0]['decision']], "$status $code");
                $e = $this->lastEvent($rid);
                $this->assertSame([$status, null, 'negative', S::D_REVERSAL_REVIEW, S::REVIEW_OPEN],
                    [$e->identity_status, $e->invite_id, $e->reconciliation, $e->review_type, (int) $e->review_status], "$status $code");
                $this->assertSame([null, $status], [$this->sessionRow($rid)->invite_id, $this->sessionRow($rid)->identity_status]);
                $this->assertSame($id, (string) (new S())->creditedHistory($rid)->id, 'storico: mai l\'invito indicato dal MID');
                $this->assertSame($before, $this->invites());

                // stesso messaggio inviato di nuovo: nessun secondo caso
                $this->assertSame([1, 0], [$this->store([$message])['duplicates'], $this->store([$message])['reviews']]);
            }
        }
        $this->assertSame($n, DB::table('cint_exchange_outcome_events')->where('review_type', S::D_REVERSAL_REVIEW)->count());

        $e = $this->lastEvent('R-1');
        $store = new CintRespondentOutcomeStore();
        $this->assertSame('not_credited', $store->closeReview((int) $e->id, 1, 'credit_already_done', 'x'), 'nessun invito sul messaggio');
        $this->assertSame('closed', $store->closeReview((int) $e->id, 1, 'other', 'x'));
        $this->assertCoherent();
    }

    public function test_rettifica_non_identificata_nello_stesso_invio_della_completa()
    {
        $id = $this->invite('U1', ['outcome' => 2, 'credit_status' => 2]);
        $r = $this->store([$this->message($id), $this->message(null, ['panelist_id' => '', 'client_status' => 26])]);
        $this->assertSame([S::D_CONFIRMED, S::D_REVERSAL_REVIEW], array_column($r['messages'], 'decision'));
        $this->assertCoherent();
    }

    public function test_anonimizzazione_per_privacy_mai_ricondotta_all_iscritto()
    {
        $anonymous = ['panelist_id' => '', 'session_id' => ''];
        $n = 0;
        foreach ([236, 237] as $code) {
            foreach ([$anonymous, ['session_id' => ''], ['panelist_id' => 'x', 'session_id' => 'x']] as $over) {
                $rid = 'P-' . ++$n;
                $id = $this->creditedSession($rid, "U$n");
                $this->store([$this->message($id, array_merge(['respondent_id' => $rid, 'marketplace_status' => $code, 'client_status' => -1], $over), "U$n")]);
                $this->assertSame([S::D_STATS_ONLY, null, 0], [$this->lastEvent($rid)->decision, $this->lastEvent($rid)->invite_id, (int) $this->lastEvent($rid)->review_status]);

                // anche i messaggi successivi della sessione anonimizzata restano solo statistiche
                $this->store([$this->message(null, array_merge($anonymous, ['respondent_id' => $rid, 'client_status' => 26]))]);
                $this->assertSame([S::D_STATS_ONLY, 0], [$this->lastEvent($rid)->decision, (int) $this->lastEvent($rid)->review_status]);
                $this->assertNull((new S())->creditedHistory($rid));
            }
        }
        $this->assertCoherent();
    }

    public function test_rettifica_non_identificata_senza_storico_certo_univoco_e_accreditato()
    {
        $anonymous = ['panelist_id' => '', 'session_id' => '', 'client_status' => 26];
        foreach ([0, 1, 3] as $credit) {
            $this->creditedSession("C-$credit", "U$credit", $credit);
        }
        // due inviti accreditati nella stessa sessione: associazione non univoca
        $this->creditedSession('C-DUE', 'U5');
        $this->creditedSession('C-DUE', 'U6');
        // storico mai certo: il MID indica un invito accreditato, ma il PID e' di un altro
        $id = $this->invite('U7', ['outcome' => 2, 'credit_status' => 2]);
        $this->store([$this->message($id, ['respondent_id' => 'C-INCERTO'], 'ALTRO')]);
        // la completa accreditata e' di un'altra sessione
        $this->creditedSession('C-ALTRA', 'U8');
        foreach (['C-0', 'C-1', 'C-3', 'C-DUE', 'C-INCERTO', 'C-NUOVA', 'c-altra'] as $rid) {
            $this->store([$this->message(null, ['respondent_id' => $rid] + $anonymous)]);
            $e = $this->lastEvent($rid);
            $this->assertSame([S::D_STATS_ONLY, null, 0], [$e->decision, $e->invite_id, (int) $e->review_status], $rid);
        }
        // messaggi non identificati che non sono rettifiche negative: completa e sessione in corso
        foreach ([['client_status' => 11], ['marketplace_status' => 1, 'client_status' => -1]] as $over) {
            $this->store([$this->message(null, $over + ['respondent_id' => 'C-ALTRA'] + $anonymous)]);
            $this->assertSame([S::D_STATS_ONLY, 0], [$this->lastEvent('C-ALTRA')->decision, (int) $this->lastEvent('C-ALTRA')->review_status]);
        }
        $this->assertCoherent();
    }

    public function test_valori_oltre_i_limiti_delle_colonne()
    {
        $id = $this->invite();
        $r = $this->store([
            $this->message($id, ['buyer_id' => 5000000000, 'revenue_per_interview' => ['value' => 123456789, 'currency_code' => 'EUR']]),
            $this->message($id, ['respondent_id' => 'R2', 'client_status' => 3000000000]),
            $this->message($id, ['respondent_id' => 'R3', 'last_date' => '0000-01-01T00:00:00Z']),
            'testo',
        ]);
        $this->assertSame([true, 1, 3], [$r['ok'], $r['stored'], $r['invalid']], 'nessun retry inutile');
        $e = $this->events()[0];
        $this->assertSame([null, null, null, 'revenue_out_of_range;buyer_id_out_of_range'],
            [$e->buyer_id, $e->revenue_value, $e->revenue_currency, $e->warnings]);
        $this->assertSame(5000000000, json_decode($e->payload, true)['buyer_id']);
        $this->assertSame(1, DB::table('cint_exchange_sessions')->count());
    }

    public function test_corpo_non_valido_non_scrive()
    {
        foreach (['' => 'body_size', 'x' => 'json_invalid', '[]' => 'message_count'] as $body => $reason) {
            $r = (new CintRespondentOutcomeStore())->storeBody((string) $body);
            $this->assertSame([false, $reason, 0], [$r['ok'], $r['reason'], $r['received']]);
        }
        $this->assertSame([], $this->events());
    }

    // ------------------------------------------------------------------ errori

    public function test_errore_annulla_solo_la_sessione_e_il_retry_completa()
    {
        $id = $this->invite();
        DB::unprepared("CREATE TRIGGER ro_fail BEFORE UPDATE ON cint_exchange_sessions FOR EACH ROW
            BEGIN IF NEW.respondent_id = 'R-KO' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'errore di prova'; END IF; END");
        $logged = [];
        Log::listen(function ($m) use (&$logged) {
            $logged[] = json_encode([$m->message, $m->context]);
        });
        $body = [$this->message($id, ['respondent_id' => 'R-1']), $this->message($id, ['respondent_id' => 'R-KO']),
            $this->message($id, ['respondent_id' => 'R-2'])];
        $r = $this->store($body);
        $this->assertSame([false, 'storage', 2, 1], [$r['ok'], $r['reason'], $r['stored'], $r['failed']]);
        $this->assertSame(['stored', 'failed', 'stored'], array_column($r['messages'], 'status'));
        $this->assertSame(0, DB::table('cint_exchange_outcome_events')->where('respondent_id', 'R-KO')->count(), 'evento annullato');
        $this->assertNull($this->sessionRow('R-KO'), 'segnaposto annullato');
        $this->assertSame(0, DB::transactionLevel());
        $this->assertCount(1, $logged);
        $this->assertStringNotContainsString($body[1]['panelist_id'], $logged[0]);
        $this->assertStringNotContainsString($body[1]['session_id'], $logged[0]);

        DB::unprepared('DROP TRIGGER ro_fail');
        $r = $this->store($body);
        $this->assertSame([true, 1, 2], [$r['ok'], $r['stored'], $r['duplicates']]);
        $this->assertCoherent();
    }

    public function test_interruzione_dopo_troppi_errori()
    {
        $id = $this->invite();
        DB::unprepared("CREATE TRIGGER ro_fail BEFORE INSERT ON cint_exchange_outcome_events FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'errore di prova'");
        $errors = 0;
        Log::listen(function () use (&$errors) {
            $errors++;
        });
        $body = [];
        for ($i = 0; $i < 9; $i++) {
            $body[] = $this->message($id, ['respondent_id' => "R-$i"]);
        }
        $r = $this->store($body);
        $this->assertSame([false, 9, CintRespondentOutcomeStore::MAX_FAILURES], [$r['ok'], $r['failed'], $errors]);
        $this->assertSame(0, DB::table('cint_exchange_sessions')->count());
    }

    public function test_eventi_senza_sessione_segnalati()
    {
        $id = $this->invite();
        $this->store([$this->message($id)]);
        DB::table('cint_exchange_sessions')->delete();
        $r = $this->store([$this->message($id)]);
        $this->assertSame([false, 1], [$r['ok'], $r['failed']]);
        $this->assertNull($this->sessionRow());
        $this->assertSame(1, (int) $this->events()[0]->receive_count);
    }

    public function test_rifiuta_una_transazione_aperta()
    {
        foreach (['storeBody' => ['[]'], 'processDueReviews' => []] as $method => $args) {
            DB::beginTransaction();
            try {
                (new CintRespondentOutcomeStore())->$method(...$args);
                $this->fail($method);
            } catch (\LogicException $e) {
                $this->assertStringContainsString('transazione', $e->getMessage());
            } finally {
                DB::rollBack();
            }
        }
    }

    // ------------------------------------------------------------------ verifiche programmate

    public function test_complete_programmate_scadute()
    {
        $credited = $this->invite('U1');
        $open = $this->invite('U2', [], 601);
        $later = $this->invite('U3', [], 602);
        $this->store([$this->message($credited, ['respondent_id' => 'R1']),
            $this->message($open, ['respondent_id' => 'R2', 'survey_id' => 601], 'U2')]);
        $this->store([$this->message($later, ['respondent_id' => 'R3', 'survey_id' => 602], 'U3')], self::NOW + 100);
        DB::table('cint_exchange_invites')->where('id', $credited)
            ->update(['outcome' => 2, 'outcome_at' => CintClock::sql(), 'credit_status' => 2, 'credited_at' => CintClock::sql(), 'history_id' => 5]);
        $before = $this->invites();
        $store = new CintRespondentOutcomeStore();

        $this->assertSame(['checked' => 0, 'opened' => 0, 'closed' => 0, 'failed' => 0], $store->processDueReviews(500, self::NOW + 599));
        $this->assertSame(['checked' => 2, 'opened' => 1, 'closed' => 1, 'failed' => 0], $store->processDueReviews(500, self::NOW + 600));
        $this->assertSame(0, $store->processDueReviews(500, self::NOW + 600)['checked'], 'ripetibile');

        $e = $this->events();
        $this->assertSame([S::REVIEW_AUTO_CLOSED, S::REVIEW_OPEN, S::REVIEW_SCHEDULED], array_map('intval', array_column($e, 'review_status')));
        $this->assertSame(['redirect_credited', null, null], array_column($e, 'review_resolution'));
        $this->assertSame([CintClock::sql(self::NOW + 600) . '.000000', null, null], array_column($e, 'reviewed_at'));
        $this->assertSame([null, null, null], array_column($e, 'reviewed_by'));
        $this->assertSame([0, 1, 1], [(int) $this->sessionRow('R1')->unresolved_review_count,
            (int) $this->sessionRow('R2')->unresolved_review_count, (int) $this->sessionRow('R3')->unresolved_review_count]);
        $this->assertSame($before, $this->invites());
        $this->assertCoherent();
    }

    // ------------------------------------------------------------------ chiusura manuale

    public function test_chiusura_manuale_una_sola_volta_senza_toccare_altro()
    {
        $id = $this->invite();
        $store = new CintRespondentOutcomeStore();
        // S1: completa programmata + rettifica negativa da verificare (due casi irrisolti)
        $this->store([$this->message($id, ['respondent_id' => 'S1'])]);
        $negative = $this->message($id, ['respondent_id' => 'S1', 'client_status' => 26, 'last_date' => '2026-12-20T09:00:00.000Z']);
        $this->store([$negative]);
        $before = $this->events();
        $invites = $this->invites();
        list($scheduled, $open) = [(int) $before[0]->id, (int) $before[1]->id];
        $this->assertSame(2, (int) $this->sessionRow('S1')->unresolved_review_count);

        $this->assertSame('scheduled', $store->closeReview($scheduled, 7, 'other', 'x', self::NOW + 60));
        $this->assertSame('not_found', $store->closeReview(999999, 7, 'other', 'x', self::NOW + 60));
        $this->assertSame('closed', $store->closeReview($open, 7, 'credit_not_due', "  Speeder confermato\nda Cint ", self::NOW + 60));
        $this->assertSame('already_closed', $store->closeReview($open, 8, 'other', 'altra nota', self::NOW + 90));

        $after = $this->events();
        $this->assertEquals($before[0], $after[0], 'altro caso invariato');
        $review = ['review_status' => 3, 'reviewed_at' => CintClock::sql(self::NOW + 60) . '.000000', 'reviewed_by' => 7,
            'review_resolution' => 'credit_not_due', 'review_note' => "Speeder confermato\nda Cint"];
        $this->assertEquals(array_merge((array) $before[1], $review), (array) $after[1], 'cambiano solo i campi della chiusura');
        $this->assertSame(1, (int) $this->sessionRow('S1')->unresolved_review_count);
        $this->assertSame($invites, $this->invites());
        $this->assertCoherent();

        // nuovo invio dello stesso messaggio: il caso resta chiuso
        $this->store([$negative]);
        $this->assertSame(3, (int) $this->events()[1]->review_status);
        $this->assertSame(1, (int) $this->sessionRow('S1')->unresolved_review_count);

        foreach ([[0, 'other', 'x'], [7, 'redirect_credited', 'x'], [7, 'other', " \n "], [7, 'other', "\u{00A0}\u{200B}"], [7, 'other', str_repeat('è', 1001)]] as $bad) {
            try {
                $store->closeReview($open, ...$bad);
                $this->fail('dati non validi accettati: ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_accredito_gia_effettuato_solo_se_accreditato()
    {
        $id = $this->invite();
        $store = new CintRespondentOutcomeStore();
        $this->store([$this->message($id, ['respondent_id' => 'S1', 'client_status' => 26])]);
        $event = (int) $this->events()[0]->id;
        $before = $this->events();
        foreach ([0, 1, 3] as $status) {
            DB::table('cint_exchange_invites')->where('id', $id)->update(['credit_status' => $status]);
            $this->assertSame('not_credited', $store->closeReview($event, 7, 'credit_already_done', 'x'), "credit_status $status");
        }
        $this->assertEquals($before, $this->events());
        DB::table('cint_exchange_invites')->where('id', $id)->update(['credit_status' => 2]);
        $this->assertSame('closed', $store->closeReview($event, 7, 'credit_already_done', 'x'));
        $this->assertCoherent();
    }

    public function test_chiusura_annullata_se_il_contatore_non_si_aggiorna()
    {
        $id = $this->invite();
        $this->store([$this->message($id, ['respondent_id' => 'S1']), $this->message($id, ['respondent_id' => 'S1', 'client_status' => 26, 'last_date' => '2026-12-20T09:00:00.000Z'])]);
        $before = $this->events();
        DB::table('cint_exchange_sessions')->update(['unresolved_review_count' => 0]);   // incoerente: 0 - 1 non ammesso
        $this->assertSame('failed', (new CintRespondentOutcomeStore())->closeReview((int) $before[1]->id, 7, 'other', 'x'));
        $this->assertEquals($before, $this->events(), 'transazione annullata per intero');
    }

    // ------------------------------------------------------------------ concorrenza (processi separati)

    private function runWorkers(array $jobs): array
    {
        $start = microtime(true) + 2.5;
        $procs = [];
        foreach ($jobs as list($mode, $input)) {
            if ($mode === 'store') {
                $this->files[] = $file = tempnam(sys_get_temp_dir(), 'cxro');
                file_put_contents($file, json_encode($input));
                $input = $file;
            }
            $cmd = '"' . PHP_BINARY . '" "' . base_path(self::WORKER) . '" ' . self::SCHEMA . " $mode \"$input\" " . sprintf('%.6F', $start);
            $pipes = [];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), null, ['bypass_shell' => true]);
            $this->assertIsResource($p);
            $procs[] = [$p, $pipes];
        }
        $results = [];
        foreach ($procs as $i => list($p, $pipes)) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($p), "processo $i: $stderr");
            $decoded = json_decode($stdout, true);
            $this->assertIsArray($decoded, "processo $i: $stdout $stderr");
            $results = array_merge($results, $decoded);
        }

        return $results;
    }

    public function test_concorrenza_stessi_messaggi_e_messaggi_diversi()
    {
        $id = $this->invite();
        $jobs = [];
        for ($w = 0; $w < 6; $w++) {
            $bodies = [];
            for ($i = 0; $i < 10; $i++) {
                // sessione nuova contesa da tutti: un messaggio identico e uno diverso per processo
                $bodies[] = json_encode([
                    $this->message($id, ['respondent_id' => "S-$i"]),
                    $this->message($id, ['respondent_id' => "S-$i", 'client_status' => 20, 'last_date' => "2026-12-19T09:00:0$w.000Z"]),
                ]);
            }
            $jobs[] = ['store', $bodies];
        }
        $r = $this->runWorkers($jobs);

        $this->assertSame([true], array_values(array_unique(array_column($r, 'ok'))));
        $this->assertSame([70, 50], [array_sum(array_column($r, 'stored')), array_sum(array_column($r, 'duplicates'))]);
        $this->assertSame(70, DB::table('cint_exchange_outcome_events')->count());
        $this->assertSame(120, (int) DB::table('cint_exchange_outcome_events')->sum('receive_count'));
        $this->assertSame([10, 70], [DB::table('cint_exchange_sessions')->count(), (int) DB::table('cint_exchange_sessions')->sum('event_count')]);
        $this->assertSame(10, DB::table('cint_exchange_outcome_events')->where('event', 'new')->count(), 'un solo primo messaggio per sessione');
        $this->assertCoherent();
    }

    public function test_concorrenza_chiusure_dello_stesso_caso()
    {
        $id = $this->invite();
        $this->store([$this->message($id, ['respondent_id' => 'S1'])]);
        $this->store([$this->message($id, ['respondent_id' => 'S1', 'client_status' => 26, 'last_date' => '2026-12-20T09:00:00.000Z'])]);
        $event = (int) $this->events()[1]->id;
        $jobs = [['store', [json_encode($this->message($id, ['respondent_id' => 'S1', 'client_status' => 28, 'last_date' => '2026-12-21T09:00:00.000Z']))]]];
        for ($operator = 1; $operator <= 5; $operator++) {
            $jobs[] = ['close', "$event:$operator"];
        }
        $results = [];
        foreach ($this->runWorkers($jobs) as $r) {
            if (!isset($r['ok'])) {
                $results[key($r)] = current($r);
            }
        }
        $this->assertEquals(['closed' => 1, 'already_closed' => 4], array_count_values($results));
        $winner = array_search('closed', $results, true);
        $row = $this->events()[1];
        $this->assertSame([3, $winner, "nota di $winner"], [(int) $row->review_status, (int) $row->reviewed_by, $row->review_note]);
        $this->assertCoherent();
    }

    public function test_concorrenza_scadenze_e_nuovi_messaggi()
    {
        $id = $this->invite();
        $body = [];
        $updates = [];
        for ($i = 0; $i < 20; $i++) {
            $body[] = $this->message($id, ['respondent_id' => "D-$i"]);
            $updates[] = json_encode($this->message($id, ['respondent_id' => "D-$i", 'client_status' => 26, 'last_date' => '2026-12-20T09:00:00.000Z']));
        }
        $this->store($body);
        $due = (string) (self::NOW + 600);
        $r = $this->runWorkers([['due', $due], ['due', $due], ['due', $due], ['store', $updates]]);

        $this->assertSame([20, 0], [array_sum(array_column($r, 'opened')), array_sum(array_column($r, 'failed'))]);
        $this->assertSame(40, DB::table('cint_exchange_outcome_events')->where('review_status', S::REVIEW_OPEN)->count());
        $this->assertSame(40, (int) DB::table('cint_exchange_sessions')->sum('unresolved_review_count'));
        $this->assertCoherent();
    }
}
