<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintInviteIdentity;
use App\Services\CintExchange\CintOutcomeClassifier;
use App\Services\CintExchange\CintRespondentOutcomeService as S;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Feed Respondent Outcomes v2, prima fase (CintRespondentOutcomeService): validazione, normalizzazione,
 * identificazione, classificazione, duplicati, aggiornamenti, riconciliazioni e messaggi senza PID/MID.
 * Fixture simulata (tests/cintExchange/respondent_outcomes), schema usa e getta; nessuna scrittura attesa,
 * nessuna chiamata HTTP.
 */
class CintRespondentOutcomeTest extends TestCase
{
    const SCHEMA = 'cms_cintx_ro_test';
    const PID_KEY = 'pid-key-di-prova-0123456789abcdef';
    const SURVEY = 86470326;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cint_exchange.pid_key' => self::PID_KEY, 'cint_exchange.hash_key' => 'FAKE-HASH-KEY-456']);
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
        config(['database.connections.cintx_ro' => array_merge($base, ['database' => self::SCHEMA])]);
        config(['database.default' => 'cintx_ro']);
        DB::purge('cintx_ro');
        require_once base_path('database/migrations/2026_12_16_000001_create_cint_sample_tables.php');
        require_once base_path('database/migrations/2026_12_17_000002_add_credit_columns_to_cint_exchange_invites.php');
        (new \CreateCintSampleTables())->up();
        (new \AddCreditColumnsToCintExchangeInvites())->up();
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('cintx_ro');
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

    /** Messaggio dalla fixture con PID/MID dell'invito e campi sostituiti (null = campo rimosso). */
    private function message(string $inviteId = null, array $over = [], string $userId = 'U1'): array
    {
        $json = file_get_contents(base_path('tests/cintExchange/respondent_outcomes/respondent_v2.json'));
        $m = json_decode($json, true);
        $m['panelist_id'] = (new CintInviteIdentity())->pid($userId);
        $m['session_id'] = $inviteId !== null ? CintInviteIdentity::mid($inviteId) : '';
        foreach ($over as $k => $v) {
            if ($v === null) {
                unset($m[$k]);
            } else {
                $m[$k] = $v;
            }
        }

        return $m;
    }

    private function snapshot(): array
    {
        return [DB::table('cint_exchange_invites')->orderBy('id')->get()->map(function ($r) {
            return (array) $r;
        })->all(), DB::table('cint_sample_batches')->count()];
    }

    private function service(): S
    {
        return new S();
    }

    /*
    |--------------------------------------------------------------------------
    | Classificazione dai codici
    |--------------------------------------------------------------------------
    */

    public function test_classificazione_dai_soli_codici_di_stato()
    {
        $c = new CintOutcomeClassifier();
        $cases = [
            'completa'               => [3, 10, 'complete', true, false],
            'adjusted to complete'   => [3, 11, 'complete', true, true],
            'post survey terminate'  => [3, 26, 'quality_termination', true, true],
            'post survey term'       => [3, 28, 'screenout', true, true],
            'post survey quality'    => [3, 38, 'quality_termination', true, true],
            'term nel cliente'       => [3, 20, 'screenout', true, false],
            'quota cliente'          => [3, 40, 'quota_full', true, false],
            'proof complete'         => [3, 70, 'other', true, false],
            'term qualificazione'    => [23, -1, 'screenout', true, false],
            'survey chiusa'          => [42, -1, 'quota_full', true, false],
            'consenso negato'        => [236, -1, 'quality_termination', true, false],
            'in screener'            => [1, -1, 'unknown', false, false],
            'in survey'              => [3, 1, 'unknown', false, false],
            'codice ignoto'          => [999, -1, 'unknown', false, false],
            'client ignoto'          => [3, 999, 'unknown', false, false],
            'client senza survey'    => [23, 10, 'unknown', false, false],
            'stringhe numeriche'     => ['3', '10', 'complete', true, false],
            'non numerico'           => ['x', 10, 'unknown', false, false],
        ];
        foreach ($cases as $name => list($ms, $cs, $category, $final, $rec)) {
            $r = $c->classifyStatus($ms, $cs);
            $this->assertSame([$category, $final, $rec, false], [$r['category'], $r['final'], $r['reconciliation_code'], $r['credit_authorized']], $name);
            $this->assertSame($category === 'complete', $r['credit_eligible'], $name);
        }
        $this->assertSame(2, $c->classifyStatus(3, 11)['outcome']);
        $this->assertNull($c->classifyStatus(1, -1)['outcome']);
        $this->assertSame('status_not_final', $c->classifyStatus(1, -1)['reason']);
        // i redirect continuano a classificarsi come prima
        $this->assertSame('complete', $c->classify('complete', '3', '10')['category']);
        $this->assertSame('unknown', $c->classify('complete', '3', '11')['category'], 'client 11 non ha redirect');
    }

    /*
    |--------------------------------------------------------------------------
    | Corpo e normalizzazione
    |--------------------------------------------------------------------------
    */

    public function test_corpo_oggetto_singolo_o_lista()
    {
        $s = $this->service();
        $one = $this->message('1');
        $this->assertCount(1, $s->parse(json_encode($one))['messages']);
        $this->assertCount(2, $s->parse(json_encode([$one, $one]))['messages']);
        foreach (['' => 'body_size', 'non json' => 'json_invalid', '"testo"' => 'json_invalid', '[]' => 'message_count'] as $body => $reason) {
            $this->assertSame($reason, $s->parse((string) $body)['reason'], (string) $body);
        }
        $this->assertSame('message_count', $s->parse(json_encode(array_fill(0, S::MAX_MESSAGES + 1, ['respondent_id' => 'x'])))['reason']);
    }

    public function test_normalizzazione_della_fixture()
    {
        $n = $this->service()->normalize($this->message('42'));

        $this->assertTrue($n['ok'], json_encode($n['errors']));
        $d = $n['data'];
        $this->assertSame('8F2C1A7E-0B44-4D2B-9A61-3C5E7D9F1B20', $d['respondent_id']);
        $this->assertSame('CX1_42', $d['session_id']);
        $this->assertSame([3, 10, self::SURVEY, 109, 'adhoc'], [$d['marketplace_status'], $d['client_status'], $d['survey_id'], $d['buyer_id'], $d['study_type']]);
        $this->assertSame('2026-12-18 09:12:31.418000', $d['entry_date']);
        $this->assertSame('2026-12-18 09:27:05.002000', $d['last_date']);
        $this->assertSame(['value' => '1.25', 'currency_code' => 'USD'], $d['revenue_per_interview']);
        $this->assertNull($d['reconciliation_reason_description']);
        $this->assertSame([], $n['warnings']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}\z/', $n['fingerprint']);
    }

    public function test_normalizzazione_varianti_ed_errori()
    {
        $s = $this->service();
        $base = $this->message('42');

        // fuso orario convertito in UTC; RPI numerico; motivo pulito; campi ignoti segnalati
        $n = $s->normalize(array_merge($base, ['last_date' => '2026-12-18T10:27:05+01:00', 'revenue_per_interview' => ['value' => 1.25, 'currency_code' => 'USD'],
            'reconciliation_reason_description' => "  Speeder\n\t", 'nuovo_campo' => 1]));
        $this->assertSame('2026-12-18 09:27:05.000000', $n['data']['last_date']);
        $this->assertSame('1.25', $n['data']['revenue_per_interview']['value']);
        $this->assertSame('Speeder', $n['data']['reconciliation_reason_description']);
        $this->assertSame(['unknown_fields:nuovo_campo'], $n['warnings']);

        // termine prima dell'assegnazione: survey, RPI, study_type e buyer assenti; PID/MID vuoti
        $n = $s->normalize(['respondent_id' => 'R-1', 'panelist_id' => '', 'session_id' => '', 'marketplace_status' => 236, 'client_status' => -1,
            'entry_date' => '2026-12-18T09:00:00.000Z', 'last_date' => '2026-12-18T09:00:10.000Z']);
        $this->assertTrue($n['ok']);
        $this->assertSame([null, null, null, null], [$n['data']['panelist_id'], $n['data']['session_id'], $n['data']['survey_id'], $n['data']['revenue_per_interview']]);

        foreach ([
            'respondent_id'      => ['respondent_id' => null],
            'respondent_id '     => ['respondent_id' => "con spazio "],
            'marketplace_status' => ['marketplace_status' => null],
            'client_status'      => ['client_status' => 'dieci'],
            'last_date'          => ['last_date' => '18/12/2026'],
            'survey_id'          => ['survey_id' => 0],
            'revenue_per_interview' => ['revenue_per_interview' => ['value' => '-1', 'currency_code' => 'USD']],
            'session_id'         => ['session_id' => str_repeat('x', 200)],
        ] as $field => $over) {
            $n = $s->normalize(array_merge($base, array_filter($over, function ($v) {
                return $v !== null;
            })) + []);
            if (in_array(null, $over, true)) {
                $m = $base;
                unset($m[key($over)]);
                $n = $s->normalize($m);
            }
            $this->assertFalse($n['ok'], $field);
            $this->assertContains(trim($field), $n['errors'], $field);
        }
        $this->assertSame(['last_date_missing'], $s->normalize(array_diff_key($base, ['last_date' => 1]))['warnings']);
    }

    public function test_impronta_stabile_e_sensibile_al_contenuto()
    {
        $s = $this->service();
        $m = $this->message('42');
        $reordered = array_reverse($m, true);

        $this->assertSame($s->normalize($m)['fingerprint'], $s->normalize($reordered)['fingerprint'], 'ordine delle chiavi ininfluente');
        $this->assertSame($s->normalize($m)['fingerprint'], $s->normalize(array_merge($m, ['last_date' => '2026-12-18T09:27:05.002000Z']))['fingerprint'], 'stessa data, altra precisione');
        $this->assertNotSame($s->normalize($m)['fingerprint'], $s->normalize(array_merge($m, ['client_status' => 26]))['fingerprint']);
    }

    /*
    |--------------------------------------------------------------------------
    | Identificazione
    |--------------------------------------------------------------------------
    */

    public function test_identificazione_dal_mid_con_verifica_di_pid_e_survey()
    {
        $id = $this->invite('U1');
        $notSent = $this->invite('U2', ['sent_at' => null], 111);
        $s = $this->service();
        $status = function (array $m) use ($s) {
            return $s->identify($s->normalize($m)['data'])['status'];
        };

        $r = $s->identify($s->normalize($this->message($id))['data']);
        $this->assertSame([S::ID_MATCHED, $id, self::SURVEY, true, true], [$r['status'], $r['invite_id'], $r['survey_id'], $r['pid_present'], $r['mid_present']]);
        $this->assertSame(S::ID_PID_MISMATCH, $status($this->message($id, [], 'ALTRO')));
        $this->assertSame(S::ID_SURVEY_MISMATCH, $status($this->message($id, ['survey_id' => 999])));
        $this->assertSame(S::ID_MATCHED, $status($this->message($id, ['survey_id' => null])), 'survey assente: si usa quella dell\'invito');
        $this->assertSame(S::ID_INVITE_NOT_FOUND, $status($this->message('999999')));
        $this->assertSame(S::ID_INVITE_NOT_SENT, $status($this->message($notSent, ['survey_id' => 111], 'U2')));
        $this->assertSame(S::ID_PID_MISSING, $status($this->message($id, ['panelist_id' => ''])));
        $this->assertSame(S::ID_FOREIGN, $status($this->message($id, ['panelist_id' => 'U1'])), 'PID della vecchia integrazione');
        $this->assertSame(S::ID_FOREIGN, $status($this->message(null, ['session_id' => 'abc-123'])));

        // nessuna associazione forzata: l'invito indicato dal MID resta solo "dichiarato"
        foreach ([[$this->message($id, [], 'ALTRO'), $id], [$this->message($id, ['survey_id' => 999]), $id], [$this->message('999999'), '999999'],
            [$this->message($id, ['panelist_id' => '']), $id]] as list($m, $claimed)) {
            $r = $s->identify($s->normalize($m)['data']);
            $this->assertSame([null, $claimed, null], [$r['invite_id'], $r['claimed_invite_id'], $r['invite']], $r['status']);
        }
        $this->assertSame(S::D_STATS_ONLY, $s->process($this->message($id, [], 'ALTRO'))['decision']);
        $this->assertSame(2, $s->process($this->message($id, [], 'ALTRO'))['proposed_outcome'], 'esito comunque utilizzabile per le statistiche');
    }

    public function test_messaggi_senza_pid_o_mid()
    {
        $id = $this->invite('U1');
        $s = $this->service();
        $status = function (array $m) use ($s) {
            return $s->identify($s->normalize($m)['data'])['status'];
        };

        foreach ([236, 237] as $ms) {
            $this->assertSame(S::ID_ANONYMOUS_DOCUMENTED, $status(['respondent_id' => 'R' . $ms, 'panelist_id' => '', 'session_id' => '',
                'marketplace_status' => $ms, 'client_status' => -1, 'last_date' => '2026-12-18T09:00:00Z']), (string) $ms);
        }
        $this->assertSame(S::ID_ANONYMOUS_UNEXPECTED, $status(['respondent_id' => 'R1', 'marketplace_status' => 23, 'client_status' => -1]));
        // MID mancante: il solo PID (anche valido, con survey e invito corrispondenti) non associa
        foreach ([$this->message(null), $this->message(null, ['survey_id' => null]), $this->message(null, [], 'NESSUNO')] as $m) {
            $r = $s->identify($s->normalize($m)['data']);
            $this->assertSame([S::ID_PID_ONLY, null, null, null], [$r['status'], $r['invite_id'], $r['claimed_invite_id'], $r['invite']]);
        }
        $r = $s->process($this->message(null));
        $this->assertSame([S::D_STATS_ONLY, 2, null], [$r['decision'], $r['proposed_outcome'], $r['review']]);

        $r = $s->process(['respondent_id' => 'R236', 'panelist_id' => '', 'session_id' => '', 'marketplace_status' => 236, 'client_status' => -1]);
        $this->assertSame([true, S::D_STATS_ONLY, 'quality_termination', 4, null], [$r['ok'], $r['decision'], $r['classification']['category'],
            $r['proposed_outcome'], $r['review']]);
    }

    /*
    |--------------------------------------------------------------------------
    | Sequenze: duplicati, aggiornamenti, riconciliazioni
    |--------------------------------------------------------------------------
    */

    public function test_sequenza_di_una_sessione_con_duplicati()
    {
        $id = $this->invite('U1');
        $t = function ($min) {
            return '2026-12-18T09:' . sprintf('%02d', $min) . ':00.000Z';
        };
        $body = json_encode([
            $this->message($id, ['marketplace_status' => 1, 'client_status' => -1, 'last_date' => $t(10)]),   // nel pre-screener
            $this->message($id, ['marketplace_status' => 3, 'client_status' => 1, 'last_date' => $t(12)]),    // nella survey
            $this->message($id, ['last_date' => $t(27)]),                                                     // completa
            $this->message($id, ['last_date' => $t(27)]),                                                     // retry identico
            $this->message($id, ['marketplace_status' => 3, 'client_status' => 1, 'last_date' => $t(12)]),    // retry ritardato di un messaggio gia' ricevuto
        ]);
        $before = $this->snapshot();

        $r = $this->service()->processBody($body, null, 1766050000)['results'];

        $this->assertSame([S::EV_NEW, S::EV_UPDATE, S::EV_UPDATE, S::EV_DUPLICATE, S::EV_DUPLICATE], array_column($r, 'event'));
        $this->assertSame([S::D_PENDING, S::D_PENDING, S::D_COMPLETE_REVIEW, S::D_IGNORE, S::D_IGNORE], array_column($r, 'decision'));
        $this->assertSame([null, null, null, null, null], array_column($r, 'reconciliation'), 'da in corso a completa: progressione normale');
        $this->assertSame([true, true, true, false, false], array_column($r, 'applied'));
        $this->assertArrayNotHasKey('panelist_id', $r[2]['data'], 'PID mai nei risultati');
        $this->assertTrue($r[2]['data']['pid_present']);
        $this->assertSame($before, $this->snapshot(), 'nessuna scrittura');
        Http::assertNothingSent();
    }

    public function test_completa_dal_solo_webhook_in_verifica_dopo_dieci_minuti()
    {
        $now = 1766050000;
        $s = $this->service();
        $open = $this->invite('U1');
        $r = $s->process($this->message($open), null, $now);
        $this->assertSame([S::D_COMPLETE_REVIEW, 2, false], [$r['decision'], $r['proposed_outcome'], $r['classification']['credit_authorized']]);
        $this->assertSame(['type' => S::D_COMPLETE_REVIEW, 'status' => S::REVIEW_SCHEDULED, 'due_at' => CintClock::sql($now + 600) . '.000000'], $r['review']);

        // allo scadere: chiusa se il redirect ha accreditato nel frattempo, altrimenti aperta
        $row = function ($id) {
            return DB::table('cint_exchange_invites')->where('id', $id)->first();
        };
        $this->assertSame(S::REVIEW_OPEN, S::deferredCompleteStatus($row($open)));
        DB::table('cint_exchange_invites')->where('id', $open)->update(['outcome' => 2, 'outcome_at' => CintClock::sql()]);
        $this->assertSame(S::REVIEW_OPEN, S::deferredCompleteStatus($row($open)), 'esito registrato ma non accreditato');
        DB::table('cint_exchange_invites')->where('id', $open)->update(['credit_status' => 2, 'credited_at' => CintClock::sql(), 'history_id' => 5]);
        $this->assertSame(S::REVIEW_AUTO_CLOSED, S::deferredCompleteStatus($row($open)));
        $this->assertSame(S::REVIEW_OPEN, S::deferredCompleteStatus(null));

        // gia' accreditata tramite redirect all'arrivo del messaggio: confermata, nessun caso
        $r = $s->process($this->message($open), null, $now);
        $this->assertSame([S::D_CONFIRMED, null], [$r['decision'], $r['review']]);

        // in elaborazione o "da verificare" lato accredito: resta in attesa di verifica
        $processing = $this->invite('U2', ['outcome' => 2, 'outcome_at' => CintClock::sql(), 'credit_status' => 1], 601);
        $this->assertSame(S::D_COMPLETE_REVIEW, $s->process($this->message($processing, ['survey_id' => 601], 'U2'))['decision']);
    }

    public function test_aggiornamento_fuori_ordine_conservato_e_segnalato()
    {
        $id = $this->invite('U1');
        $r = $this->service()->processBody(json_encode([
            $this->message($id, ['last_date' => '2026-12-18T09:27:00.000Z']),                                           // completa
            $this->message($id, ['client_status' => 20, 'last_date' => '2026-12-18T09:20:00.000Z']),                     // piu' vecchio, diverso
            $this->message($id, ['client_status' => 40, 'last_date' => '2026-12-18T09:25:00.000Z']),                     // ancora prima del massimo
            $this->message($id, ['client_status' => 20, 'last_date' => '2026-12-18T09:30:00.000Z']),                     // di nuovo in ordine
        ]))['results'];

        $this->assertSame([S::EV_NEW, S::EV_OUT_OF_ORDER, S::EV_OUT_OF_ORDER, S::EV_UPDATE], array_column($r, 'event'));
        $this->assertSame([false, true, true, false], array_column($r, 'out_of_order'));
        $this->assertSame([true, true, true, true], array_column($r, 'applied'), 'nessuno scarto automatico per last_date');
        $this->assertSame([S::D_COMPLETE_REVIEW, S::D_ORDER_REVIEW, S::D_ORDER_REVIEW, S::D_RECORD], array_column($r, 'decision'));
        $this->assertSame(S::REVIEW_OPEN, $r[1]['review']['status']);
        $this->assertSame([S::REC_NEGATIVE, null, null], [$r[1]['reconciliation'], $r[2]['reconciliation'], $r[3]['reconciliation']]);

        // lo stato della sessione segue l'ultimo ricevuto, il massimo di last_date resta il piu' recente
        $session = null;
        foreach ($r as $x) {
            $session = S::advance($session, $x);
        }
        $this->assertSame([20, '2026-12-18 09:30:00.000000', 4], [$session['last']['classification']['client_status'], $session['max_last_date'], count($session['fingerprints'])]);
    }

    public function test_ultimo_ricevuto_vince_a_parita_di_data()
    {
        $id = $this->invite('U1');
        $r = $this->service()->processBody(json_encode([
            $this->message($id, ['marketplace_status' => 3, 'client_status' => 20]),
            $this->message($id),   // stessa last_date, contenuto diverso: aggiornamento
        ]))['results'];
        $this->assertSame([S::EV_NEW, S::EV_UPDATE], array_column($r, 'event'));
        $this->assertSame([S::REC_POSITIVE, S::D_CREDIT_REVIEW], [$r[1]['reconciliation'], $r[1]['decision']]);
    }

    public function test_riconciliazione_negativa_sempre_in_verifica()
    {
        $id = $this->invite('U1', ['outcome' => 2, 'outcome_at' => CintClock::sql(), 'credit_status' => 2, 'credited_at' => CintClock::sql(), 'history_id' => 77]);
        $s = $this->service();
        $complete = $s->process($this->message($id));
        $this->assertSame(S::D_CONFIRMED, $complete['decision']);
        $session = S::advance(null, $complete);
        $before = $this->snapshot();

        foreach ([26 => 'quality_termination', 28 => 'screenout', 38 => 'quality_termination'] as $cs => $category) {
            $r = $s->process($this->message($id, ['client_status' => $cs, 'last_date' => '2026-12-20T08:00:00.000Z',
                'reconciliation_reason_description' => 'Speeder']), $session);
            $this->assertSame([S::EV_UPDATE, S::REC_NEGATIVE, S::D_REVERSAL_REVIEW, $category, S::REVIEW_OPEN],
                [$r['event'], $r['reconciliation'], $r['decision'], $r['classification']['category'], $r['review']['status']], (string) $cs);
            $this->assertSame('Speeder', $r['data']['reconciliation_reason_description']);
        }
        // anche su un invito senza esito registrato (riconciliazione senza storico locale)
        $fresh = $this->invite('U2', [], 501);
        $r = $s->process($this->message($fresh, ['survey_id' => 501, 'client_status' => 26, 'reconciliation_reason_description' => 'Open end'], 'U2'));
        $this->assertSame([S::EV_NEW, S::REC_NEGATIVE, S::D_REVERSAL_REVIEW, 4], [$r['event'], $r['reconciliation'], $r['decision'], $r['proposed_outcome']]);
        // motivo presente anche con codice non di riconciliazione
        $r = $s->process($this->message($fresh, ['survey_id' => 501, 'client_status' => 30, 'reconciliation_reason_description' => 'Straightliner'], 'U2'));
        $this->assertSame(S::D_REVERSAL_REVIEW, $r['decision']);
        $this->assertSame(0, (int) DB::table('cint_exchange_invites')->where('id', $id)->value('credit_status') - 2, 'accredito invariato');
        $this->assertSame(count($before[0]) + 1, count($this->snapshot()[0]));
    }

    public function test_riconciliazione_positiva_sempre_in_verifica()
    {
        $id = $this->invite('U1', ['outcome' => 1, 'outcome_at' => CintClock::sql()]);
        $s = $this->service();
        $term = $s->process($this->message($id, ['client_status' => 20]));
        $this->assertSame(S::D_CONFIRMED, $term['decision']);

        $r = $s->process($this->message($id, ['client_status' => 11, 'last_date' => '2026-12-21T08:00:00.000Z']), S::advance(null, $term));
        $this->assertSame([S::REC_POSITIVE, S::D_CREDIT_REVIEW, 2, S::REVIEW_OPEN], [$r['reconciliation'], $r['decision'], $r['proposed_outcome'], $r['review']['status']]);
        $this->assertFalse($r['classification']['credit_authorized']);

        // senza storico locale: client 11 e' di per se' una riconciliazione positiva, anche su invito senza esito
        $fresh = $this->invite('U2', [], 502);
        $r = $s->process($this->message($fresh, ['survey_id' => 502, 'client_status' => 11], 'U2'));
        $this->assertSame([S::REC_POSITIVE, S::D_CREDIT_REVIEW], [$r['reconciliation'], $r['decision']]);
        $this->assertSame([1, 0], [(int) DB::table('cint_exchange_invites')->where('id', $id)->value('outcome'),
            (int) DB::table('cint_exchange_invites')->where('id', $id)->value('credit_status')]);
    }

    public function test_esiti_registrabili_confermati_e_conflitti()
    {
        $s = $this->service();
        $rec = $this->invite('U1', [], 501);
        $r = $s->process($this->message($rec, ['survey_id' => 501, 'client_status' => 20]));
        $this->assertSame([S::D_RECORD, 1, null], [$r['decision'], $r['proposed_outcome'], $r['review']]);

        $conf = $this->invite('U3', ['outcome' => 3, 'outcome_at' => CintClock::sql()], 503);
        $r = $s->process($this->message($conf, ['survey_id' => 503, 'client_status' => 20], 'U3'));
        $this->assertSame([S::REC_NONE, S::D_CONFLICT, 1, S::REVIEW_OPEN], [$r['reconciliation'], $r['decision'], $r['proposed_outcome'], $r['review']['status']]);
        // completa dal webhook su un invito registrato come non completo
        $this->assertSame(S::D_CONFLICT, $s->process($this->message($conf, ['survey_id' => 503], 'U3'))['decision']);

        $rev = $this->invite('U4', ['outcome' => 2, 'outcome_at' => CintClock::sql(), 'credit_status' => 2], 504);
        $this->assertSame(S::D_REVERSAL_REVIEW, $s->process($this->message($rev, ['survey_id' => 504, 'client_status' => 20], 'U4'))['decision']);
        $same = $this->invite('U5', ['outcome' => 3, 'outcome_at' => CintClock::sql()], 505);
        $this->assertSame(S::D_CONFIRMED, $s->process($this->message($same, ['survey_id' => 505, 'client_status' => 40], 'U5'))['decision']);
    }

    public function test_messaggi_non_validi_o_non_attribuibili()
    {
        $id = $this->invite('U1');
        $r = $this->service()->processBody(json_encode([
            ['respondent_id' => 'R1'],                                                          // stati mancanti
            'stringa',                                                                          // non un oggetto
            $this->message('999999'),                                                           // invito sconosciuto
            $this->message($id, [], 'ALTRO'),                                                   // PID di un altro utente
            $this->message($id, ['marketplace_status' => 999, 'client_status' => -1]),          // codice ignoto
        ]))['results'];

        $this->assertSame([S::D_INVALID, S::D_INVALID, S::D_STATS_ONLY, S::D_STATS_ONLY, S::D_PENDING], array_column($r, 'decision'));
        $this->assertSame([null, null, null, null, null], array_column($r, 'review'));
        $this->assertSame(['marketplace_status', 'client_status'], $r[0]['errors']);
        $this->assertSame('unknown_marketplace_status', $r[4]['classification']['reason']);
        $this->assertStringNotContainsString(self::PID_KEY, json_encode($r));
        $this->assertStringNotContainsString((new CintInviteIdentity())->pid('U1'), json_encode(array_map(function ($x) {
            return array_diff_key($x, ['identity' => 1]);
        }, $r)));
    }
    public function test_payload_solo_con_i_campi_necessari()
    {
        $id = $this->invite('U1');
        $r = $this->service()->process($this->message($id, ['reconciliation_reason_description' => 'Speeder', 'email' => 'x@example.com',
            'proof_cost_per_interview' => '0.5']));
        $payload = json_decode(S::payload($r), true);

        $this->assertSame(array_merge(S::PAYLOAD_FIELDS, ['pid_present']), array_keys($payload));
        $this->assertSame(['CX1_' . $id, 3, 10, 'Speeder', true, '0.5'], [$payload['session_id'], $payload['marketplace_status'], $payload['client_status'],
            $payload['reconciliation_reason_description'], $payload['pid_present'], $payload['proof_cost_per_interview']]);
        $json = S::payload($r);
        foreach (['panelist_id', 'user_id', 'email', 'x@example.com', 'U1', (new CintInviteIdentity())->pid('U1')] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $json, $forbidden);
        }
        $this->assertContains('unknown_fields:email', $r['warnings'], 'campo ignoto segnalato ma non conservato');
        $this->assertNull(S::payload($this->service()->process(['respondent_id' => 'R1'])));
    }

    public function test_segnalazioni_irrisolte_non_scompaiono()
    {
        $now = 1766050000;
        $credited = (object) ['outcome' => 2, 'credit_status' => 2];
        $plain = (object) ['outcome' => null, 'credit_status' => 0];
        $due = CintClock::sql($now - 1);

        // solo la completa programmata e scaduta cambia stato
        $this->assertSame(S::REVIEW_AUTO_CLOSED, S::dueReviewStatus(S::REVIEW_SCHEDULED, S::D_COMPLETE_REVIEW, $due, $credited, $now));
        $this->assertSame(S::REVIEW_OPEN, S::dueReviewStatus(S::REVIEW_SCHEDULED, S::D_COMPLETE_REVIEW, $due, $plain, $now));
        $this->assertSame(S::REVIEW_SCHEDULED, S::dueReviewStatus(S::REVIEW_SCHEDULED, S::D_COMPLETE_REVIEW, CintClock::sql($now + 60), $credited, $now), 'non ancora scaduta');
        // casi aperti o risolti: invariati anche se nel frattempo l'invito e' stato accreditato
        foreach ([S::REVIEW_OPEN, S::REVIEW_RESOLVED, S::REVIEW_AUTO_CLOSED, S::REVIEW_NONE] as $status) {
            foreach ([S::D_COMPLETE_REVIEW, S::D_REVERSAL_REVIEW, S::D_CREDIT_REVIEW, S::D_ORDER_REVIEW] as $type) {
                $this->assertSame($status, S::dueReviewStatus($status, $type, $due, $credited, $now), "$status $type");
            }
        }
        $this->assertSame(S::REVIEW_SCHEDULED, S::dueReviewStatus(S::REVIEW_SCHEDULED, S::D_REVERSAL_REVIEW, $due, $credited, $now));
        $this->assertFalse(defined(S::class . '::REVIEW_SUPERSEDED'), 'nessuno stato "sostituito"');

        // un messaggio successivo apre un proprio caso: il risultato non contiene istruzioni sui casi precedenti
        $id = $this->invite('U1', ['outcome' => 2, 'outcome_at' => CintClock::sql(), 'credit_status' => 2]);
        $s = $this->service();
        $first = $s->process($this->message($id, ['client_status' => 26, 'last_date' => '2026-12-20T08:00:00.000Z']), null, $now);
        $second = $s->process($this->message($id, ['client_status' => 10, 'last_date' => '2026-12-21T08:00:00.000Z']), S::advance(null, $first), $now);
        $this->assertSame([S::D_REVERSAL_REVIEW, S::D_CREDIT_REVIEW], [$first['decision'], $second['decision']]);
        $this->assertSame(['type', 'status', 'due_at'], array_keys($second['review']));
    }
    public function test_date_con_microsecondi()
    {
        $s = $this->service();
        $base = $this->message('42');
        $date = function ($v) use ($s, $base) {
            $n = $s->normalize(array_merge($base, ['last_date' => $v]));

            return $n['ok'] ? $n['data']['last_date'] : null;
        };
        $this->assertSame('2026-12-18 09:27:05.002000', $date('2026-12-18T09:27:05.002Z'));
        $this->assertSame('2026-12-18 09:27:05.123456', $date('2026-12-18T09:27:05.123456789Z'), 'troncata, non arrotondata');
        $this->assertSame('2026-12-18 09:27:05.999999', $date('2026-12-18T09:27:05.9999999Z'));
        $this->assertSame('2026-12-18 08:27:05.500000', $date('2026-12-18T10:27:05.5+02:00'));
        $this->assertSame('2026-12-18 09:27:05.000000', $date('2026-12-18 09:27:05'));
        $this->assertSame('2026-12-31 23:30:00.250000', $date('2027-01-01T00:30:00.25+01:00'), 'cambio di giorno e anno');
        foreach (['2026-02-31T09:00:00Z', '2026-12-18T25:00:00Z', '2026-12-18T09:27:05.Z', '2026-12-18T09:27:05.0000000000Z'] as $bad) {
            $this->assertNull($date($bad), $bad);
        }
        // ordine al microsecondo: due messaggi nello stesso secondo
        $id = $this->invite('U1');
        $r = $s->processBody(json_encode([
            $this->message($id, ['client_status' => 20, 'last_date' => '2026-12-18T09:27:05.500Z']),
            $this->message($id, ['last_date' => '2026-12-18T09:27:05.499Z']),
        ]))['results'];
        $this->assertSame([S::EV_NEW, S::EV_OUT_OF_ORDER], array_column($r, 'event'));
        $this->assertSame('2026-12-18 09:00:00.000000', S::micro('2026-12-18 09:00:00'));
        $this->assertSame(S::REVIEW_OPEN, S::dueReviewStatus(S::REVIEW_SCHEDULED, S::D_COMPLETE_REVIEW, '2026-12-18 09:00:00.000000',
            null, (int) gmmktime(9, 0, 0, 12, 18, 2026)), 'scadenza esatta al secondo');
    }

    public function test_impronta_distingue_pid_diversi_senza_conservarli()
    {
        Log::spy();
        $s = $this->service();
        $pidA = (new CintInviteIdentity())->pid('U1');
        $pidB = (new CintInviteIdentity())->pid('U2');
        $a = $s->process($this->message('42', [], 'U1'));
        $b = $s->process($this->message('42', [], 'U2'));
        $none = $s->process($this->message('42', ['panelist_id' => '']));

        $this->assertNotSame($a['fingerprint'], $b['fingerprint']);
        $this->assertNotSame($a['fingerprint'], $none['fingerprint']);
        $this->assertSame(S::payload($a), S::payload($b), 'payload identico: il PID non vi compare');
        $this->assertSame(S::EV_UPDATE, $s->compare($s->normalize($this->message('42', [], 'U2'))['data'], $b['fingerprint'],
            $b['classification'], S::advance(null, $a))['event'], 'PID diverso: non e\' un duplicato');
        foreach ([$a, $b] as $r) {
            $json = json_encode(array_diff_key($r, ['identity' => 1])) . S::payload($r);
            $this->assertStringNotContainsString($pidA, $json);
            $this->assertStringNotContainsString($pidB, $json);
        }
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    }

    public function test_contatore_dei_casi_irrisolti()
    {
        $cases = [
            [S::REVIEW_NONE, S::REVIEW_SCHEDULED, 1], [S::REVIEW_NONE, S::REVIEW_OPEN, 1], [S::REVIEW_SCHEDULED, S::REVIEW_OPEN, 0],
            [S::REVIEW_SCHEDULED, S::REVIEW_AUTO_CLOSED, -1], [S::REVIEW_OPEN, S::REVIEW_RESOLVED, -1], [S::REVIEW_RESOLVED, S::REVIEW_OPEN, 1],
            [S::REVIEW_OPEN, S::REVIEW_OPEN, 0], [S::REVIEW_NONE, S::REVIEW_NONE, 0],
        ];
        foreach ($cases as list($from, $to, $delta)) {
            $this->assertSame($delta, S::unresolvedDelta($from, $to), "$from -> $to");
        }
    }

    public function test_script_sql_di_produzione()
    {
        $sql = file_get_contents(base_path('docs/sql/cint_exchange_respondent_outcomes.sql'));

        // tabelle qualificate con lo schema di produzione; nessun riferimento allo schema isolato dei test
        $this->assertSame(1, substr_count($sql, 'CREATE TABLE `millebytesdb`.`cint_exchange_outcome_events`'));
        $this->assertSame(1, substr_count($sql, 'CREATE TABLE `millebytesdb`.`cint_exchange_sessions`'));
        $this->assertSame(0, preg_match('/^\s*CREATE\s+TABLE\s+(?!`millebytesdb`\.)/mi', $sql), 'ogni CREATE TABLE qualificata');
        $this->assertSame(2, preg_match_all('/^\s*CREATE\s+TABLE\b/mi', $sql));
        $this->assertStringNotContainsString(self::SCHEMA, $sql);
        $this->assertDoesNotMatchRegularExpression('/^\s*CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS/mi', $sql);
        $this->assertDoesNotMatchRegularExpression('/^\s*(DROP|ALTER|INSERT|UPDATE|DELETE|TRUNCATE)\b/mi', $sql);
        // verifiche preventive di esistenza
        $this->assertStringContainsString("TABLE_SCHEMA = 'millebytesdb'", $sql);
        $this->assertStringContainsString("TABLE_NAME IN ('cint_exchange_outcome_events', 'cint_exchange_sessions')", $sql);
        // date sempre con microsecondi
        preg_match_all('/`\w+`\s+DATETIME(\(\d\))?/', $sql, $m);
        $this->assertCount(11, $m[0]);   // 6 nel registro, 5 nelle sessioni
        $this->assertSame(array_fill(0, 11, '(6)'), $m[1]);
        // i test usano solo lo schema isolato
        $this->assertSame(self::SCHEMA, DB::connection()->getDatabaseName());
    }
}
