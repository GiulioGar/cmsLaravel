<?php

namespace Tests\Unit;

use App\Services\CintExchange\WebhookKeyRing;
use App\Services\CintExchange\WebhookSignatureVerifier;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\CintExchangeSigning;
use Tests\TestCase;

/** Chiavi pubbliche webhook: GET sottoscrizione, cache Laravel, limite agli aggiornamenti, rotazione. */
class CintExchangeWebhookKeyRingTest extends TestCase
{
    use CintExchangeSigning;

    private $body = '[{"survey_id":1}]';

    protected function setUp(): void
    {
        parent::setUp();
        // i test non scrivono mai nella cartella storage/logs reale
        config(['logging.channels.cint_exchange' => config('logging.channels.null')]);
        Cache::flush();
        Http::swap(new Factory());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function verify(WebhookKeyRing $ring, $privateKey, int $ts = null): array
    {
        $ts = $ts ?: time();
        $header = $this->lucidHeader($ts, ['abc12345' => $this->signLucid($this->body, $ts, $privateKey)]);

        return (new WebhookSignatureVerifier($ring, 90000, 60))->verify($header, $this->body, $ts);
    }

    public function test_estrae_chiavi_ec_a_qualunque_profondita_senza_assumere_nomi_di_campo()
    {
        $a = $this->makeEcKey();
        $b = $this->makeEcKey();
        $json = [
            'callback'  => 'https://example.test/api/cint-exchange/opportunities',
            'opportunities' => [['country_language' => ['eq' => 'ita_it']]],
            'x'         => ['y' => ['z' => $a['public_pem']]],
            'altro'     => [$b['public_der_b64'], rtrim(strtr($a['public_der_b64'], '+/', '-_'), '=')], // a ripetuta in base64url
            'rumore'    => [str_repeat('QUJD', 40), 'non una chiave', 12345, true, null],
        ];

        $found = WebhookKeyRing::extractKeys($json);

        $this->assertCount(2, $found);
        foreach ($found as $fingerprint => $pem) {
            $this->assertSame(64, strlen($fingerprint));
            $this->assertStringContainsString('BEGIN PUBLIC KEY', $pem);
        }
    }

    public function test_rotazione_chiave_nuova_recuperata_alla_prima_firma_sconosciuta()
    {
        $old = $this->makeEcKey();
        $new = $this->makeEcKey();
        $response = ['k' => $old['public_pem']];
        $fetches = 0;
        $ring = function () use (&$response, &$fetches) {
            return new WebhookKeyRing(function () use (&$response, &$fetches) {
                $fetches++;

                return $response;
            }, 300, 90000);
        };

        $this->assertTrue($this->verify($ring(), $old['private'])['ok']);

        // Cint ruota la chiave: la GET ora restituisce solo la nuova
        $response = ['k' => $new['public_pem']];
        $this->assertSame('invalid_signature', $this->verify($ring(), $new['private'])['reason'], 'aggiornamento bloccato dall\'intervallo minimo');
        $this->assertSame(1, $fetches);

        Cache::forget(WebhookKeyRing::LOCK_KEY); // intervallo trascorso
        $this->assertTrue($this->verify($ring(), $new['private'])['ok']);
        $this->assertSame(2, $fetches);

        // la vecchia resta valida per i retry ancora in volo
        $this->assertTrue($this->verify($ring(), $old['private'])['ok']);
        $this->assertSame(2, $fetches);
    }

    public function test_firme_non_valide_ripetute_una_sola_get_per_intervallo()
    {
        $key = $this->makeEcKey();
        $attacker = $this->makeEcKey();
        $fetches = 0;
        $fetcher = function () use ($key, &$fetches) {
            $fetches++;

            return ['k' => $key['public_pem']];
        };

        for ($i = 0; $i < 20; $i++) {
            $this->assertSame('invalid_signature', $this->verify(new WebhookKeyRing($fetcher, 300, 90000), $attacker['private'])['reason']);
        }

        $this->assertSame(1, $fetches);
    }

    public function test_get_fallita_o_senza_chiavi_non_svuota_la_cache()
    {
        $key = $this->makeEcKey();
        (new WebhookKeyRing(function () use ($key) {
            return ['k' => $key['public_pem']];
        }))->refresh(true);

        foreach ([
            function () {
                throw new \RuntimeException('rete');
            },
            function () {
                return null;
            },
            function () {
                return ['callback' => 'https://example.test', 'opportunities' => []];
            },
        ] as $failing) {
            $ring = new WebhookKeyRing($failing);
            $this->assertNotSame(WebhookKeyRing::REFRESHED, $ring->refresh(true)['status']);
            $this->assertTrue($this->verify($ring, $key['private'])['ok']);
        }
    }

    public function test_chiave_non_piu_restituita_scade_dopo_la_finestra_di_conservazione()
    {
        $old = $this->makeEcKey();
        $new = $this->makeEcKey();
        $t0 = Carbon::create(2026, 12, 11, 10, 0, 0);

        Carbon::setTestNow($t0);
        (new WebhookKeyRing(function () use ($old) {
            return ['k' => $old['public_pem']];
        }, 300, 90000))->refresh(true);

        $onlyNew = function () use ($new) {
            return ['k' => $new['public_pem']];
        };

        Carbon::setTestNow($t0->copy()->addHours(1));
        (new WebhookKeyRing($onlyNew, 300, 90000))->refresh(true);
        $this->assertCount(2, (new WebhookKeyRing($onlyNew))->summary());

        Carbon::setTestNow($t0->copy()->addHours(26));
        (new WebhookKeyRing($onlyNew, 300, 90000))->refresh(true);
        $summary = (new WebhookKeyRing($onlyNew))->summary();
        $this->assertCount(1, $summary);
        $this->assertSame([substr(array_keys(WebhookKeyRing::extractKeys(['k' => $new['public_pem']]))[0], 0, 16)], array_keys($summary));
    }

    public function test_get_reale_autenticata_verso_la_sottoscrizione()
    {
        config([
            'cint_exchange.api_url'       => 'https://api.samplicio.us/',
            'cint_exchange.api_key'       => 'CHIAVE-API-TEST',
            'cint_exchange.supplier_code' => '6942',
        ]);
        $key = $this->makeEcKey();
        Http::fake([
            'api.samplicio.us/supply/opportunities/v1/subscriptions/6942' => Http::response(['qualcosa' => ['chiave' => $key['public_der_b64']]], 200),
        ]);

        $result = (new WebhookKeyRing())->refresh(true);

        $this->assertSame(WebhookKeyRing::REFRESHED, $result['status']);
        $this->assertSame(1, $result['found']);
        Http::assertSent(function (Request $request) {
            return $request->method() === 'GET'
                && $request->url() === 'https://api.samplicio.us/supply/opportunities/v1/subscriptions/6942'
                && $request->header('Authorization') === ['CHIAVE-API-TEST'];
        });

        $summary = (new WebhookKeyRing())->summary();
        $this->assertCount(1, $summary);
        $this->assertStringNotContainsString('BEGIN', json_encode($summary));
    }

    public function test_get_reale_con_errore_http_nessuna_eccezione()
    {
        config(['cint_exchange.api_key' => 'X', 'cint_exchange.supplier_code' => '6942']);
        Http::fake(['*' => Http::response('Unauthorized', 401)]);

        $this->assertSame(WebhookKeyRing::FETCH_FAILED, (new WebhookKeyRing())->refresh(true)['status']);
        $this->assertTrue((new WebhookKeyRing())->isEmpty());
    }

    public function test_senza_supplier_code_nessuna_eccezione()
    {
        config(['cint_exchange.api_key' => 'X', 'cint_exchange.supplier_code' => null]);
        Http::fake();

        $this->assertSame(WebhookKeyRing::FETCH_FAILED, (new WebhookKeyRing())->refresh(true)['status']);
        Http::assertNothingSent();
    }
}
