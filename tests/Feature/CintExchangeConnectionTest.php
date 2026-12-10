<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Cint Exchange - Configurazione e test connessione.
 * Tutte le chiamate sono simulate con Http::fake: nessuna credenziale reale.
 */
class CintExchangeConnectionTest extends TestCase
{
    const FAKE_KEY = 'FAKE-API-KEY-123';
    const FAKE_HASH = 'FAKE-HASH-KEY-456';
    const TEST_URL = 'https://api.samplicio.us/Lookup/v1/QuestionLibrary/AllQuestionOptions/13/43';

    protected function setUp(): void
    {
        parent::setUp();

        // APP_URL locale contiene /cmsLaravel: il client di test lo anteporrebbe a ogni path
        config(['app.url' => 'http://localhost']);
        \Illuminate\Support\Facades\URL::forceRootUrl('http://localhost');

        config([
            'cint_exchange.api_url' => 'https://api.samplicio.us/',
            'cint_exchange.api_key' => self::FAKE_KEY,
            'cint_exchange.supplier_code' => '6942',
            'cint_exchange.hash_key' => self::FAKE_HASH,
            'cint_exchange.country_language_id' => 13,
        ]);
    }

    /** Http::fake accumula gli stub: per simulare piu' risposte nello stesso test si riparte da zero. */
    private function fakeOnly($stub)
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake($stub);
    }

    private function postTest()
    {
        return $this->withSession(['user' => (object) ['id' => 1, 'name' => 'Test']])
            ->postJson('/cintExchange/configurazione/test');
    }

    public function test_route_protetta_da_login_csrf_e_throttle()
    {
        $middleware = Route::getRoutes()->getByName('cintExchange.testConnection')->gatherMiddleware();

        $this->assertContains('web', $middleware);          // include VerifyCsrfToken
        $this->assertContains('auth.custom', $middleware);
        $this->assertContains('throttle:6,1', $middleware);
        $this->assertContains('POST', Route::getRoutes()->getByName('cintExchange.testConnection')->methods());
    }

    public function test_utente_non_loggato_viene_rediretto_senza_chiamate()
    {
        Http::fake();

        $this->post('/cintExchange/configurazione/test')->assertRedirect(route('login'));

        Http::assertNothingSent();
    }

    public function test_connessione_riuscita_con_header_authorization_senza_bearer()
    {
        Http::fake([self::TEST_URL => Http::response(['ApiResult' => 0, 'ApiResultCode' => 0, 'QuestionOptions' => []], 200)]);

        $res = $this->postTest()->assertOk()->assertJson(['ok' => true, 'status' => 'ok', 'http_status' => 200]);

        Http::assertSent(function (Request $request) {
            return $request->url() === self::TEST_URL
                && $request->method() === 'GET'
                && $request->header('Authorization') === [self::FAKE_KEY];
        });
        $this->assertStringNotContainsString(self::FAKE_KEY, $res->getContent());
    }

    public function test_credenziali_mancanti_nessuna_chiamata()
    {
        config(['cint_exchange.api_key' => '']);
        Http::fake();

        $this->postTest()->assertOk()->assertJson(['ok' => false, 'status' => 'not_configured']);

        Http::assertNothingSent();
    }

    public function test_api_result_diverso_da_zero()
    {
        $this->fakeOnly([self::TEST_URL => Http::response(['ApiResult' => 1, 'ApiResultCode' => 0], 200)]);
        $this->postTest()->assertJson(['ok' => false, 'status' => 'api_error']);

        $this->fakeOnly([self::TEST_URL => Http::response(['ApiResult' => 0, 'ApiResultCode' => 7], 200)]);
        $this->postTest()->assertJson(['ok' => false, 'status' => 'api_error']);
    }

    public function test_campi_api_result_assenti_o_risposta_non_json()
    {
        $this->fakeOnly([self::TEST_URL => Http::response(['foo' => 'bar'], 200)]);
        $this->postTest()->assertJson(['ok' => false, 'status' => 'invalid_response']);

        $this->fakeOnly([self::TEST_URL => Http::response('<html>pagina</html>', 200)]);
        $this->postTest()->assertJson(['ok' => false, 'status' => 'invalid_response']);
    }

    public function test_errori_http()
    {
        $cases = [401 => 'Chiave API', 403 => 'Chiave API', 404 => 'API_URL', 429 => 'Troppe richieste', 503 => 'non sono al momento disponibili'];

        foreach ($cases as $status => $fragment) {
            $this->fakeOnly([self::TEST_URL => Http::response(['ApiResult' => 0, 'ApiResultCode' => 0], $status)]);

            $res = $this->postTest()->assertJson(['ok' => false, 'status' => 'http_error', 'http_status' => $status]);
            $this->assertStringContainsString($fragment, $res->json('message'), "HTTP $status");
        }
    }

    public function test_timeout_e_errore_ssl()
    {
        $this->fakeOnly(function () {
            throw new ConnectionException('cURL error 28: Operation timed out after 15000 milliseconds');
        });
        $this->postTest()->assertJson(['ok' => false, 'status' => 'timeout']);

        $this->fakeOnly(function () {
            throw new ConnectionException('cURL error 60: SSL certificate problem: unable to get local issuer certificate');
        });
        $this->postTest()->assertJson(['ok' => false, 'status' => 'ssl_error']);

        $this->fakeOnly(function () {
            throw new ConnectionException('cURL error 6: Could not resolve host: api.samplicio.us');
        });
        $this->postTest()->assertJson(['ok' => false, 'status' => 'connection_error']);
    }

    public function test_verifica_ssl_attiva()
    {
        // le opzioni Guzzle non sono esposte dal fake: si verifica il client direttamente
        $client = new \App\Services\CintExchange\CintExchangeClient(config('cint_exchange'));
        $ref = new \ReflectionMethod($client, 'http');
        $ref->setAccessible(true);
        $pending = $ref->invoke($client);
        $prop = new \ReflectionProperty($pending, 'options');
        $prop->setAccessible(true);

        $this->assertTrue($prop->getValue($pending)['verify']);
    }

    public function test_nessuna_chiave_nei_log()
    {
        Log::spy();
        Http::fake([self::TEST_URL => Http::response(['ApiResult' => 5, 'ApiResultCode' => 2], 401)]);

        $this->postTest();

        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context = []) {
            $dump = $message . json_encode($context);

            return strpos($dump, self::FAKE_KEY) === false && strpos($dump, self::FAKE_HASH) === false;
        });
    }

    public function test_pagina_configurazione_non_espone_le_chiavi()
    {
        $res = $this->withSession(['user' => (object) ['id' => 1, 'name' => 'Test']])
            ->get('/cintExchange/configurazione')
            ->assertOk()
            ->assertSee('6942')
            ->assertSee('Italia')
            ->assertSee('Configurata');

        $this->assertStringNotContainsString(self::FAKE_KEY, $res->getContent());
        $this->assertStringNotContainsString(self::FAKE_HASH, $res->getContent());
    }

    public function test_pagina_configurazione_con_chiavi_mancanti()
    {
        config(['cint_exchange.api_key' => null, 'cint_exchange.hash_key' => null]);

        $this->withSession(['user' => (object) ['id' => 1, 'name' => 'Test']])
            ->get('/cintExchange/configurazione')
            ->assertOk()
            ->assertSee('Da configurare')
            ->assertSee('CINT_EXCHANGE_API_KEY')
            ->assertDontSee('Configurata');
    }
}
