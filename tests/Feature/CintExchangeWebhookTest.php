<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\CintExchangeSigning;
use Tests\TestCase;

/**
 * Webhook Opportunities: firma ECDSA simulata + salvataggio reale su MySQL.
 *
 * Usa uno schema USA E GETTA (cms_cintx_test) sullo stesso server MySQL, creato e
 * distrutto dal test: il database operativo non viene toccato e nessuna migration
 * viene eseguita su di esso.
 */
class CintExchangeWebhookTest extends TestCase
{
    use CintExchangeSigning;

    const TEST_SCHEMA = 'cms_cintx_test';
    const KEY_ID = '6ffbb59a-1111-2222-3333-444455556666';
    const URI = '/api/cint-exchange/opportunities';

    private $key;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        URL::forceRootUrl('http://localhost');

        $this->key = $this->makeEcKey();
        config(['cint_exchange.webhook.public_keys' => [['id' => self::KEY_ID, 'public_key' => $this->key['public_pem']]]]);

        $base = config('database.connections.mysql');
        try {
            DB::connection('mysql')->statement('CREATE DATABASE IF NOT EXISTS `' . self::TEST_SCHEMA . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }

        config(['database.connections.cintx_test' => array_merge($base, ['database' => self::TEST_SCHEMA])]);
        config(['database.default' => 'cintx_test']);
        DB::purge('cintx_test');

        require_once base_path('database/migrations/2026_12_10_000001_create_cint_exchange_webhook_messages_table.php');
        $migration = new \CreateCintExchangeWebhookMessagesTable();
        $migration->down();
        $migration->up();
    }

    protected function tearDown(): void
    {
        try {
            DB::connection('cintx_test')->statement('DROP DATABASE IF EXISTS `' . self::TEST_SCHEMA . '`');
            DB::purge('cintx_test');
        } catch (\Throwable $e) {
            // schema mai creato (test saltato)
        }

        parent::tearDown();
    }

    private function payload(array $extra = []): string
    {
        // spaziatura e ordine "non canonici": devono restare identici byte per byte
        return '[ {"survey_id": 12345678, "survey_name": "Café è test", "is_live": true, '
            . '"revenue_per_interview": {"value": 1.35, "currency_code": "USD"}, "message_reason": "new"'
            . ($extra ? ', ' . substr(json_encode($extra), 1, -1) : '') . '},'
            . ' {"survey_id": 22222222, "is_live": false, "message_reason": "deactivated"} ]';
    }

    private function send(string $body, string $header = null)
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($header !== null) {
            $server['HTTP_X_LUCID_SIGNATURE'] = $header;
        }

        return $this->call('POST', self::URI, [], [], [], $server, $body);
    }

    private function signed(string $body, int $ts = null): string
    {
        $ts = $ts !== null ? $ts : time();

        return $this->lucidHeader($ts, ['6ffbb59a' => $this->signLucid($body, $ts, $this->key['private'])]);
    }

    private function rows()
    {
        return DB::table('cint_exchange_webhook_messages')->get();
    }

    public function test_rotta_senza_sessione_csrf_e_login()
    {
        $route = Route::getRoutes()->getByName('cintExchange.webhook.opportunities');
        $middleware = $route->gatherMiddleware();

        $this->assertSame(['POST'], array_values(array_diff($route->methods(), ['HEAD'])));
        $this->assertContains('api', $middleware);
        $this->assertNotContains('web', $middleware);
        $this->assertNotContains('auth.custom', $middleware);
        // le rotte del CMS restano protette
        $this->assertContains('web', Route::getRoutes()->getByName('cintExchange.testConnection')->gatherMiddleware());
    }

    public function test_firma_valida_salva_payload_originale()
    {
        $body = $this->payload();
        $ts = time();

        $this->send($body, $this->signed($body, $ts))->assertOk()->assertExactJson(['status' => 'stored']);

        $row = $this->rows()->first();
        $this->assertSame($body, $row->payload);
        $this->assertSame(hash('sha256', $body), $row->payload_hash);
        $this->assertSame('opportunities', $row->feed_type);
        $this->assertSame($ts, (int) $row->signature_timestamp);
        $this->assertSame(self::KEY_ID, $row->signature_key_id);
        $this->assertSame('v1', $row->signature_version);
        $this->assertSame(strlen($body), (int) $row->payload_bytes);
        $this->assertSame(2, (int) $row->item_count);
        $this->assertSame('received', $row->status);
        $this->assertSame(1, (int) $row->delivery_count);
        $this->assertNotNull($row->received_at);
    }

    public function test_firma_mancante()
    {
        $this->send($this->payload())->assertStatus(401)->assertExactJson(['status' => 'invalid_signature']);
        $this->assertCount(0, $this->rows());
    }

    public function test_payload_alterato()
    {
        $body = $this->payload();
        $header = $this->signed($body);

        $this->send(str_replace('1.35', '9.99', $body), $header)->assertStatus(401);
        $this->assertCount(0, $this->rows());
    }

    public function test_chiave_sconosciuta_e_nessuna_chiave_configurata()
    {
        $body = $this->payload();
        $ts = time();
        $header = $this->lucidHeader($ts, ['abcdef12' => $this->signLucid($body, $ts, $this->key['private'])]);
        $this->send($body, $header)->assertStatus(401);

        config(['cint_exchange.webhook.public_keys' => []]);
        $this->send($body, $this->signed($body))->assertStatus(401);

        $this->assertCount(0, $this->rows());
    }

    public function test_timestamp_scaduto_e_futuro()
    {
        $body = $this->payload();

        $this->send($body, $this->signed($body, time() - 3600))->assertStatus(401);
        $this->send($body, $this->signed($body, time() + 3600))->assertStatus(401);
        $this->assertCount(0, $this->rows());
    }

    public function test_rotazione_con_firme_multiple()
    {
        $old = $this->makeEcKey();
        $body = $this->payload();
        $ts = time();
        $header = $this->lucidHeader($ts, [
            'e21612ec' => $this->signLucid($body, $ts, $old['private']),
            '6ffbb59a' => $this->signLucid($body, $ts, $this->key['private']),
        ]);

        $this->send($body, $header)->assertOk();
        $this->assertSame(2, (int) $this->rows()->first()->signature_count);
    }

    public function test_consegna_duplicata_riconosciuta_senza_nuova_riga()
    {
        $body = $this->payload();
        $header = $this->signed($body);

        $this->send($body, $header)->assertOk()->assertExactJson(['status' => 'stored']);
        $this->send($body, $header)->assertOk()->assertExactJson(['status' => 'duplicate']);
        $this->send($body, $header)->assertOk()->assertExactJson(['status' => 'duplicate']);

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(3, (int) $rows->first()->delivery_count);
    }

    public function test_aggiornamenti_legittimi_non_vengono_persi()
    {
        $first = $this->payload();
        $update = $this->payload(['total_remaining' => 10]);
        $ts = time() - 30;

        $this->send($first, $this->signed($first, $ts))->assertOk();
        $this->send($update, $this->signed($update, $ts + 15))->assertOk()->assertExactJson(['status' => 'stored']);
        // stesso contenuto del primo, inviato di nuovo piu' tardi (es. ritorno allo stato iniziale)
        $this->send($first, $this->signed($first, $ts + 30))->assertOk()->assertExactJson(['status' => 'stored']);

        $this->assertCount(3, $this->rows());
    }

    public function test_json_non_valido_anche_se_firmato()
    {
        foreach (['{"survey_id": 1,', '"solo una stringa"', ''] as $body) {
            $this->send($body, $this->signed($body))->assertStatus(400)->assertExactJson(['status' => 'invalid_json']);
        }
        $this->assertCount(0, $this->rows());
    }

    public function test_errore_di_persistenza_nessun_2xx()
    {
        DB::statement('DROP TABLE cint_exchange_webhook_messages');
        $body = $this->payload();

        $this->send($body, $this->signed($body))->assertStatus(500)->assertExactJson(['status' => 'storage_error']);
    }

    public function test_payload_oltre_il_limite_configurato()
    {
        config(['cint_exchange.webhook.max_payload_mb' => 1]);
        $body = '[' . str_repeat('{"survey_id":1},', 70000) . '{"survey_id":2}]';

        $this->send($body, $this->signed($body))->assertStatus(413);
        $this->assertCount(0, $this->rows());
    }

    public function test_nei_log_nessun_payload_firma_o_chiave()
    {
        Log::spy();
        $marker = 'MARCATORE-PAYLOAD-RISERVATO';
        $body = $this->payload(['survey_name' => $marker]);
        $header = $this->signed($body);

        $this->send($body, $header)->assertOk();
        $this->send(str_replace('1.35', '2.00', $body), $header)->assertStatus(401);
        DB::statement('DROP TABLE cint_exchange_webhook_messages');
        $this->send($body, $this->signed($body, time() - 5))->assertStatus(500);

        $signature = explode(':', $header)[3];
        foreach (['info', 'warning', 'error'] as $level) {
            Log::shouldHaveReceived($level)->withArgs(function ($message, $context = []) use ($marker, $signature) {
                $dump = $message . json_encode($context);

                return strpos($dump, $marker) === false
                    && strpos($dump, $signature) === false
                    && strpos($dump, 'BEGIN PUBLIC KEY') === false;
            });
        }
    }

    /**
     * Payload da 8 MB (default Cint). Dipende dalla configurazione MySQL:
     * - max_allowed_packet sufficiente => deve essere salvato (200);
     * - insufficiente (es. XAMPP locale, 1 MB) => mai un 2xx: 500, Cint ritentera'.
     */
    public function test_payload_8_mb_dipende_dai_limiti_mysql()
    {
        $packet = (int) DB::selectOne("SHOW VARIABLES LIKE 'max_allowed_packet'")->Value;
        $item = '{"survey_id":12345678,"survey_name":"' . str_repeat('x', 900) . '"},';
        $body = '[' . str_repeat($item, (int) floor(8 * 1024 * 1024 / strlen($item)) - 1) . '{"survey_id":1}]';

        $response = $this->send($body, $this->signed($body));

        if ($packet > strlen($body) * 1.1) {
            $response->assertOk();
            $this->assertSame(hash('sha256', $body), $this->rows()->first()->payload_hash);
        } else {
            $response->assertStatus(500);
            fwrite(STDERR, "\n[info] max_allowed_packet=" . $packet . ' byte < payload ' . strlen($body) . ": 8 MB non salvabili su questo server (atteso 500).\n");
        }
    }
}
