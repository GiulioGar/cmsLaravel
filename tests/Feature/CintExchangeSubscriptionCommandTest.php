<?php

namespace Tests\Feature;

use App\Services\CintExchange\WebhookKeyRing;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\CintExchangeSigning;
use Tests\TestCase;

/** Comando manuale cint-exchange:subscription: nessuna chiamata reale (Http::fake). */
class CintExchangeSubscriptionCommandTest extends TestCase
{
    use CintExchangeSigning;

    const CALLBACK = 'https://stats.primisoft.com/cms_tr/webhook.php';
    const SUB_URL = 'https://api.samplicio.us/supply/opportunities/v1/subscriptions/6942';

    private $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::swap(new Factory());

        $this->logFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cintx-cmd-' . uniqid('', true) . '.log';
        config([
            'cint_exchange.api_url'              => 'https://api.samplicio.us/',
            'cint_exchange.api_key'              => 'CHIAVE-API-TEST',
            'cint_exchange.supplier_code'        => '6942',
            'cint_exchange.webhook.callback_url' => self::CALLBACK,
            'logging.channels.cint_exchange'     => ['driver' => 'single', 'path' => $this->logFile, 'level' => 'info'],
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->logFile);
        parent::tearDown();
    }

    private function runCommand(array $args): array
    {
        $code = Artisan::call('cint-exchange:subscription', $args);

        return [$code, Artisan::output()];
    }

    public function test_payload_solo_mercato_italiano_con_quote_senza_chiamate()
    {
        Http::fake();
        list($code, $out) = $this->runCommand(['action' => 'payload']);

        $this->assertSame(0, $code);
        $body = json_decode($out, true);
        $this->assertSame([
            'callback'                 => self::CALLBACK,
            'include_quotas'           => true,
            'payload_max_size_mb'      => 5,
            'payload_max_survey_count' => 1000,
            'send_interval_seconds'    => 25,
            'opportunities'            => [['country_language' => ['eq' => 'ita_it']]],
        ], $body);
        Http::assertNothingSent();
    }

    public function test_callback_non_https_rifiutato()
    {
        Http::fake();
        config(['cint_exchange.webhook.callback_url' => 'http://cms.example.it/api/cint-exchange/opportunities']);

        $this->assertSame(1, $this->runCommand(['action' => 'create', '--confirm' => true])[0]);
        Http::assertNothingSent();
    }

    public function test_callback_mancante_o_verso_il_cms_rifiutato()
    {
        Http::fake();
        config(['app.url' => 'https://stats.primisoft.com/cmsNew/public']);

        foreach ([
            '',
            'https://stats.primisoft.com/cmsNew/public/api/cint-exchange/opportunities',
            'https://altro.example.it/api/cint-exchange/opportunities',
        ] as $url) {
            config(['cint_exchange.webhook.callback_url' => $url]);
            $this->assertSame(1, $this->runCommand(['action' => 'payload'])[0], $url);
            $this->assertSame(1, $this->runCommand(['action' => 'create', '--confirm' => true])[0], $url);
        }
        Http::assertNothingSent();

        config(['cint_exchange.webhook.callback_url' => self::CALLBACK]);
        $this->assertSame(0, $this->runCommand(['action' => 'payload'])[0]);
    }

    public function test_create_e_delete_richiedono_confirm()
    {
        Http::fake();

        foreach (['create', 'delete'] as $action) {
            list($code, $out) = $this->runCommand(['action' => $action]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('--confirm', $out);
        }
        Http::assertNothingSent();
    }

    public function test_create_invia_il_body_e_salva_le_chiavi()
    {
        $key = $this->makeEcKey();
        Http::fake([
            self::SUB_URL => Http::sequence()
                ->push('OK', 200)                                                    // POST (esempio doc: "OK")
                ->push(['struttura_ignota' => ['k' => $key['public_pem']]], 200),    // GET successiva
        ]);

        list($code, $out) = $this->runCommand(['action' => 'create', '--confirm' => true]);

        $this->assertSame(0, $code, $out);
        Http::assertSent(function (Request $request) {
            return $request->method() === 'POST'
                && $request->url() === self::SUB_URL
                && $request->header('Authorization') === ['CHIAVE-API-TEST']
                && $request['include_quotas'] === true
                && $request['callback'] === self::CALLBACK
                && $request['opportunities'] === [['country_language' => ['eq' => 'ita_it']]];
        });
        $this->assertCount(1, (new WebhookKeyRing())->summary());
        $this->assertStringNotContainsString('CHIAVE-API-TEST', $out);
    }

    public function test_create_con_errore_cint_non_aggiorna_le_chiavi()
    {
        Http::fake([self::SUB_URL => Http::response(['error' => 'invalid'], 400)]);

        $this->assertSame(1, $this->runCommand(['action' => 'create', '--confirm' => true])[0]);
        Http::assertSentCount(1);
        $this->assertTrue((new WebhookKeyRing())->isEmpty());
    }

    public function test_show_stampa_la_risposta_grezza_senza_toccare_la_cache()
    {
        $key = $this->makeEcKey();
        Http::fake([self::SUB_URL => Http::response(['callback' => self::CALLBACK, 'misterioso' => $key['public_der_b64']], 200)]);

        list($code, $out) = $this->runCommand(['action' => 'show']);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('"misterioso"', $out);
        $this->assertStringContainsString('riconosciute nella risposta: 1', $out);
        $this->assertTrue((new WebhookKeyRing())->isEmpty());
    }

    public function test_keys_aggiorna_la_cache_anche_entro_l_intervallo()
    {
        $key = $this->makeEcKey();
        Http::fake([self::SUB_URL => Http::response(['k' => $key['public_pem']], 200)]);
        Cache::put(WebhookKeyRing::LOCK_KEY, 1, 300);

        list($code, $out) = $this->runCommand(['action' => 'keys']);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('refreshed', $out);
        $this->assertCount(1, (new WebhookKeyRing())->summary());
    }

    public function test_delete_con_confirm()
    {
        Http::fake([self::SUB_URL => Http::response('OK', 200)]);

        $this->assertSame(0, $this->runCommand(['action' => 'delete', '--confirm' => true])[0]);
        Http::assertSent(function (Request $request) {
            return $request->method() === 'DELETE' && $request->url() === self::SUB_URL;
        });
    }

    public function test_configurazione_incompleta()
    {
        Http::fake();
        config(['cint_exchange.api_key' => null]);

        list($code, $out) = $this->runCommand(['action' => 'show']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('CINT_EXCHANGE_API_KEY', $out);
        Http::assertNothingSent();
    }
}
