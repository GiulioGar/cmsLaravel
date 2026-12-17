<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintEntryLinkService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Cint Exchange - Entry Link (SupplierLinks GET / Create / Update).
 * Tutte le risposte sono simulate con Http::fake: nessuna chiamata reale, nessuna credenziale reale.
 * La struttura delle risposte ricalca quella reale ottenuta sulla survey 86470326 (17/12/2026),
 * con SID, dominio dei redirect e importi inventati.
 */
class CintExchangeEntryLinkTest extends TestCase
{
    const FAKE_KEY = 'FAKE-API-KEY-123';
    const SUPPLIER = '6942';
    const SURVEY = '12345678';
    const BASE = 'https://api.samplicio.us/Supply/v1/SupplierLinks/';
    const LIVE_SID = '11111111-aaaa-4bbb-8ccc-222222222222';
    const TEST_SID = '33333333-dddd-4eee-8fff-444444444444';

    /** @var array richieste ricevute dal finto server, in ordine */
    private $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'http://localhost']);
        \Illuminate\Support\Facades\URL::forceRootUrl('http://localhost');
        config([
            'cint_exchange.api_url'       => 'https://api.samplicio.us/',
            'cint_exchange.api_key'       => self::FAKE_KEY,
            'cint_exchange.supplier_code' => self::SUPPLIER,
            'cint_exchange.hash_key'      => 'FAKE-HASH-KEY-456',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Supporto
    |--------------------------------------------------------------------------
    */

    /**
     * Finto server: $routes mappa "METODO azione" (BySurveyNumber, Create, Update) a una risposta
     * o a una closure. Qualsiasi altra richiesta risponde 599, cosi' il test la vede.
     */
    private function fakeCint(array $routes)
    {
        $this->sent = [];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function (Request $request) use ($routes) {
            $this->sent[] = $request;
            $path = substr($request->url(), strlen(self::BASE));
            $action = explode('/', $path)[0];
            $key = $request->method() . ' ' . $action;
            if (!isset($routes[$key])) {
                return Http::response('richiesta non prevista', 599);
            }
            $r = $routes[$key];

            return $r instanceof \Closure ? $r($request) : $r;
        });
    }

    private function service(): CintEntryLinkService
    {
        return new CintEntryLinkService();
    }

    private function legacyRedirects(): array
    {
        $q = '?pid=[%PID%]&mid=[%MID%]&survey_id=[%RSFN%]';

        return [
            'SuccessLink'            => 'https://legacy.example.com/complete_it.php' . $q . '&rpi=[%REVENUE%]',
            'OverQuotaLink'          => 'https://legacy.example.com/quotafull_it.php' . $q,
            'FailureLink'            => 'https://legacy.example.com/screenout_it.php' . $q,
            'QualityTerminationLink' => 'https://legacy.example.com/screenout_it.php' . $q,
            'DefaultLink'            => 'https://legacy.example.com/screenout_it.php' . $q,
        ];
    }

    private function customRedirects(): array
    {
        $q = '?pid=[%PID%]&mid=[%MID%]&status=';

        return [
            'SuccessLink'            => 'https://new.example.it/cint/return' . $q . 'complete&rpi=[%REVENUE%]',
            'OverQuotaLink'          => 'https://new.example.it/cint/return' . $q . 'overquota',
            'FailureLink'            => 'https://new.example.it/cint/return' . $q . 'failure',
            'QualityTerminationLink' => 'https://new.example.it/cint/return' . $q . 'quality',
            'DefaultLink'            => 'https://new.example.it/cint/return' . $q . 'default',
        ];
    }

    private function linkBody(array $redirects = null, array $override = []): array
    {
        $link = array_merge([
            'SupplierLinkTypeCode' => 'OWS',
            'TrackingTypeCode'     => 'NONE',
        ], $redirects !== null ? $redirects : $this->legacyRedirects(), [
            'LiveLink' => 'https://www.samplicio.us/s/default.aspx?SID=' . self::LIVE_SID . '&PID=',
            'TestLink' => 'https://www.samplicio.us/s/default.aspx?SID=' . self::TEST_SID . '&FIRID=ABCD1234&SUMSTAT=1&PID=TEST',
            'RPI'      => ['value' => '0.42098000', 'currency_code' => 'USD'],
        ], $override);

        return [
            'SupplierLink'     => $link,
            'ApiAccount'       => 'Account di prova',
            'AccountCode'      => 'ACCOUNT-SEGRETO',
            'ApiMessages'      => ['API Message: Response initialized.', 'Supplier ' . self::SUPPLIER . ': ok'],
            'ApiResult'        => 0,
            'ApiResultCode'    => 0,
            'ApiAccountStatus' => 1,
            'ResultCount'      => 1,
            'AccountType'      => 2,
        ];
    }

    private function okLink(array $redirects = null, array $override = [])
    {
        return Http::response($this->linkBody($redirects, $override), 200);
    }

    private function absent()
    {
        return Http::response([
            'SupplierLink'  => null,
            'ApiMessages'   => ['API Message: Response initialized.', 'The SupplierLink for SurveyNumber ' . self::SURVEY . ' and SupplierCode ' . self::SUPPLIER . ' does not exist.'],
            'ApiResult'     => 2,
            'ApiResultCode' => 2,
            'ResultCount'   => 0,
        ], 404);
    }

    private function methods(): array
    {
        return array_map(function (Request $r) {
            return $r->method();
        }, $this->sent);
    }

    /*
    |--------------------------------------------------------------------------
    | Lettura
    |--------------------------------------------------------------------------
    */

    public function test_link_esistente_letto_e_validato()
    {
        $this->fakeCint(['GET BySurveyNumber' => $this->okLink()]);

        $r = $this->service()->getLink(self::SURVEY);

        $this->assertTrue($r['ok']);
        $this->assertSame(CintEntryLinkService::STATUS_FOUND, $r['status']);
        $this->assertSame(200, $r['http_status']);
        $this->assertSame(self::LIVE_SID, $r['link']['live_sid']);
        $this->assertSame(self::TEST_SID, $r['link']['test_sid']);
        $this->assertStringStartsWith('https://www.samplicio.us/s/default.aspx?SID=', $r['link']['live_link']);
        $this->assertSame('OWS', $r['link']['link_type_code']);
        $this->assertSame('NONE', $r['link']['tracking_type_code']);
        $this->assertSame(0.42098, $r['link']['rpi']);
        $this->assertSame('USD', $r['link']['rpi_currency']);
        $this->assertSame($this->legacyRedirects(), $r['link']['redirects']);
        $this->assertSame(['legacy.example.com'], $r['link']['redirect_hosts']);

        $this->assertCount(1, $this->sent);
        $req = $this->sent[0];
        $this->assertSame('GET', $req->method());
        $this->assertSame(self::BASE . 'BySurveyNumber/' . self::SURVEY . '/' . self::SUPPLIER, $req->url());
        $this->assertSame([self::FAKE_KEY], $req->header('Authorization'));
    }

    public function test_risultato_senza_credenziali_ne_dati_account()
    {
        $this->fakeCint(['GET BySurveyNumber' => $this->okLink()]);

        $json = json_encode($this->service()->getLink(self::SURVEY));

        $this->assertStringNotContainsString(self::FAKE_KEY, $json);
        $this->assertStringNotContainsString('FAKE-HASH-KEY', $json);
        $this->assertStringNotContainsString('ACCOUNT-SEGRETO', $json);
        $this->assertStringNotContainsString('Supplier ' . self::SUPPLIER, $json);
        $this->assertStringContainsString('Supplier {SupplierCode}: ok', $json);
    }

    public function test_link_assente_riconosciuto()
    {
        $this->fakeCint(['GET BySurveyNumber' => $this->absent()]);

        $r = $this->service()->getLink(self::SURVEY);

        $this->assertTrue($r['ok']);
        $this->assertSame(CintEntryLinkService::STATUS_ABSENT, $r['status']);
        $this->assertSame(404, $r['http_status']);
        $this->assertSame(2, $r['api_result']);
        $this->assertNull($r['link']);
    }

    public function test_404_senza_risposta_cint_e_errore_http_non_link_assente()
    {
        $this->fakeCint(['GET BySurveyNumber' => Http::response('<html>Not Found</html>', 404)]);

        $r = $this->service()->getLink(self::SURVEY);

        $this->assertFalse($r['ok']);
        $this->assertSame(CintEntryLinkService::STATUS_HTTP_ERROR, $r['status']);
        $this->assertSame(404, $r['http_status']);
    }

    public function test_404_cint_con_altro_messaggio_e_errore_http()
    {
        $this->fakeCint(['GET BySurveyNumber' => Http::response(['ApiResult' => 2, 'ApiResultCode' => 2, 'ApiMessages' => ['Survey not found']], 404)]);

        $this->assertSame(CintEntryLinkService::STATUS_HTTP_ERROR, $this->service()->getLink(self::SURVEY)['status']);
    }

    public function test_errori_http_403_429_500()
    {
        foreach ([403, 429, 500] as $code) {
            $this->fakeCint(['GET BySurveyNumber' => Http::response(['ApiResult' => 1, 'ApiResultCode' => 1, 'ApiMessages' => ['authorization_error']], $code)]);

            $r = $this->service()->getLink(self::SURVEY);

            $this->assertFalse($r['ok'], "HTTP $code");
            $this->assertSame(CintEntryLinkService::STATUS_HTTP_ERROR, $r['status'], "HTTP $code");
            $this->assertSame($code, $r['http_status']);
            $this->assertSame(['authorization_error'], $r['messages']);
        }
    }

    public function test_http_200_con_api_result_diverso_da_zero_e_errore_applicativo()
    {
        $body = $this->linkBody();
        $body['ApiResult'] = 1;
        $body['ApiResultCode'] = 7;
        $this->fakeCint(['GET BySurveyNumber' => Http::response($body, 200)]);

        $r = $this->service()->getLink(self::SURVEY);

        $this->assertFalse($r['ok']);
        $this->assertSame(CintEntryLinkService::STATUS_API_ERROR, $r['status']);
        $this->assertSame(1, $r['api_result']);
        $this->assertSame(7, $r['api_result_code']);
        $this->assertNull($r['link']);
    }

    public function test_risposta_non_json_e_non_valida()
    {
        $this->fakeCint(['GET BySurveyNumber' => Http::response('ok', 200)]);

        $this->assertSame(CintEntryLinkService::STATUS_INVALID_RESPONSE, $this->service()->getLink(self::SURVEY)['status']);
    }

    public function test_link_malformati_rifiutati()
    {
        $bad = [
            'host diverso'       => ['LiveLink' => 'https://evil.example.com/s/default.aspx?SID=' . self::LIVE_SID . '&PID='],
            'http in chiaro'     => ['LiveLink' => 'http://www.samplicio.us/s/default.aspx?SID=' . self::LIVE_SID . '&PID='],
            'path diverso'       => ['LiveLink' => 'https://www.samplicio.us/other.aspx?SID=' . self::LIVE_SID],
            'SID non GUID'       => ['LiveLink' => 'https://www.samplicio.us/s/default.aspx?SID=123&PID='],
            'SID mancante'       => ['TestLink' => 'https://www.samplicio.us/s/default.aspx?PID=TEST'],
            'SID doppio'         => ['LiveLink' => 'https://www.samplicio.us/s/default.aspx?SID=' . self::LIVE_SID . '&sid=' . self::TEST_SID],
            'TestLink vuoto'     => ['TestLink' => ''],
            'tipo link mancante' => ['SupplierLinkTypeCode' => null],
        ];
        foreach ($bad as $case => $override) {
            $this->fakeCint(['GET BySurveyNumber' => $this->okLink(null, $override)]);

            $r = $this->service()->getLink(self::SURVEY);

            $this->assertSame(CintEntryLinkService::STATUS_INVALID_RESPONSE, $r['status'], $case);
            $this->assertNull($r['link'], $case);
        }

        $this->fakeCint(['GET BySurveyNumber' => Http::response(['ApiResult' => 0, 'ApiResultCode' => 0, 'SupplierLink' => null], 200)]);
        $this->assertSame(CintEntryLinkService::STATUS_INVALID_RESPONSE, $this->service()->getLink(self::SURVEY)['status']);
    }

    public function test_errore_di_rete()
    {
        $this->fakeCint(['GET BySurveyNumber' => function () {
            throw new ConnectionException('cURL error 28: Operation timed out ' . self::FAKE_KEY);
        }]);
        Log::spy();

        $r = $this->service()->getLink(self::SURVEY);

        $this->assertFalse($r['ok']);
        $this->assertSame(CintEntryLinkService::STATUS_CONNECTION_ERROR, $r['status']);
        $this->assertNull($r['http_status']);
        $this->assertStringNotContainsString(self::FAKE_KEY, json_encode($r));
        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context) {
            return strpos(json_encode($context), self::FAKE_KEY) === false && $context['status'] === 'connection_error';
        });
    }

    public function test_numero_survey_e_supplier_code_validati_prima_della_chiamata()
    {
        $this->fakeCint([]);
        foreach (['', '0', '12a', '../1', '-5', ' ', null, 1.5] as $bad) {
            try {
                $this->service()->getLink($bad);
                $this->fail('accettato: ' . var_export($bad, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Numero survey non valido.', $e->getMessage());
            }
        }
        $this->assertSame(self::SURVEY, (new CintEntryLinkService())->getLink((int) self::SURVEY)['survey_number']);

        config(['cint_exchange.supplier_code' => '']);
        $this->expectException(\RuntimeException::class);
        (new CintEntryLinkService())->getLink(self::SURVEY);
    }

    /*
    |--------------------------------------------------------------------------
    | Creazione
    |--------------------------------------------------------------------------
    */

    public function test_creazione_senza_redirect_invia_solo_tipo_e_tracking()
    {
        $this->fakeCint(['POST Create' => $this->okLink()]);

        $r = $this->service()->createLink(self::SURVEY);

        $this->assertSame(CintEntryLinkService::STATUS_CREATED, $r['status']);
        $this->assertSame(self::LIVE_SID, $r['link']['live_sid']);
        // i redirect predefiniti dell'account sono segnalati, non nascosti
        $this->assertSame(['legacy.example.com'], $r['link']['redirect_hosts']);

        $this->assertSame(['POST'], $this->methods());
        $this->assertSame(self::BASE . 'Create/' . self::SURVEY . '/' . self::SUPPLIER, $this->sent[0]->url());
        $this->assertSame(['SupplierLinkTypeCode' => 'OWS', 'TrackingTypeCode' => 'NONE'], $this->sent[0]->data());
    }

    public function test_creazione_con_redirect_personalizzati()
    {
        $custom = $this->customRedirects();
        $this->fakeCint(['POST Create' => $this->okLink($custom)]);

        $r = $this->service()->createLink(self::SURVEY, array_reverse($custom, true));

        $this->assertSame(CintEntryLinkService::STATUS_CREATED, $r['status']);
        $this->assertSame(['new.example.it'], $r['link']['redirect_hosts']);
        $this->assertSame(array_merge(['SupplierLinkTypeCode' => 'OWS', 'TrackingTypeCode' => 'NONE'], $custom), $this->sent[0]->data());
    }

    public function test_creazione_rifiutata_da_cint()
    {
        $this->fakeCint(['POST Create' => Http::response(['ApiResult' => 1, 'ApiResultCode' => 3, 'ApiMessages' => ['SupplierLink already exists']], 200)]);

        $r = $this->service()->createLink(self::SURVEY);

        $this->assertFalse($r['ok']);
        $this->assertSame(CintEntryLinkService::STATUS_API_ERROR, $r['status']);
        $this->assertSame(['SupplierLink already exists'], $r['messages']);
    }

    public function test_ensure_link_esistente_non_crea_nulla()
    {
        $this->fakeCint(['GET BySurveyNumber' => $this->okLink()]);

        $r = $this->service()->ensureLink(self::SURVEY, $this->customRedirects());

        $this->assertSame(CintEntryLinkService::STATUS_FOUND, $r['status']);
        $this->assertSame(['GET'], $this->methods());
    }

    public function test_ensure_link_assente_crea_una_sola_volta()
    {
        $this->fakeCint(['GET BySurveyNumber' => $this->absent(), 'POST Create' => $this->okLink($this->customRedirects())]);

        $r = $this->service()->ensureLink(self::SURVEY, $this->customRedirects());

        $this->assertSame(CintEntryLinkService::STATUS_CREATED, $r['status']);
        $this->assertSame(['GET', 'POST'], $this->methods());
        $this->assertSame($this->customRedirects()['DefaultLink'], $this->sent[1]->data()['DefaultLink']);
    }

    public function test_ensure_link_non_crea_se_la_lettura_fallisce()
    {
        foreach ([Http::response('', 500), Http::response(['ApiResult' => 1, 'ApiResultCode' => 1], 200), Http::response('<html></html>', 404)] as $resp) {
            $this->fakeCint(['GET BySurveyNumber' => $resp, 'POST Create' => $this->okLink()]);

            $r = $this->service()->ensureLink(self::SURVEY);

            $this->assertFalse($r['ok']);
            $this->assertSame(['GET'], $this->methods());
        }
    }

    public function test_ensure_link_con_redirect_non_validi_non_chiama_le_api()
    {
        $this->fakeCint(['GET BySurveyNumber' => $this->absent(), 'POST Create' => $this->okLink()]);
        $redirects = $this->customRedirects();
        $redirects['SuccessLink'] = 'http://new.example.it/cint/return';

        try {
            $this->service()->ensureLink(self::SURVEY, $redirects);
            $this->fail('redirect http accettato');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('SuccessLink', $e->getMessage());
        }
        $this->assertSame([], $this->methods());
    }

    /*
    |--------------------------------------------------------------------------
    | Aggiornamento redirect
    |--------------------------------------------------------------------------
    */

    public function test_aggiornamento_redirect()
    {
        $custom = $this->customRedirects();
        $this->fakeCint(['GET BySurveyNumber' => $this->okLink(), 'PUT Update' => $this->okLink($custom)]);

        $r = $this->service()->updateRedirects(self::SURVEY, $custom);

        $this->assertTrue($r['ok']);
        $this->assertSame(CintEntryLinkService::STATUS_UPDATED, $r['status']);
        $this->assertTrue($r['redirects_match']);
        $this->assertSame(['new.example.it'], $r['link']['redirect_hosts']);

        $this->assertSame(['GET', 'PUT'], $this->methods());
        $this->assertSame(self::BASE . 'Update/' . self::SURVEY . '/' . self::SUPPLIER, $this->sent[1]->url());
        $this->assertSame(array_merge(['SupplierLinkTypeCode' => 'OWS', 'TrackingTypeCode' => 'NONE'], $custom), $this->sent[1]->data());
    }

    public function test_aggiornamento_conserva_tipo_e_tracking_esistenti()
    {
        $this->fakeCint([
            'GET BySurveyNumber' => $this->okLink(null, ['SupplierLinkTypeCode' => 'TS', 'TrackingTypeCode' => 'PIXEL']),
            'PUT Update'         => $this->okLink($this->customRedirects()),
        ]);

        $this->service()->updateRedirects(self::SURVEY, $this->customRedirects());

        $this->assertSame('TS', $this->sent[1]->data()['SupplierLinkTypeCode']);
        $this->assertSame('PIXEL', $this->sent[1]->data()['TrackingTypeCode']);
    }

    public function test_aggiornamento_segnala_redirect_diversi_da_quelli_inviati()
    {
        $this->fakeCint(['GET BySurveyNumber' => $this->okLink(), 'PUT Update' => $this->okLink()]);

        $r = $this->service()->updateRedirects(self::SURVEY, $this->customRedirects());

        $this->assertSame(CintEntryLinkService::STATUS_UPDATED, $r['status']);
        $this->assertFalse($r['redirects_match']);
    }

    public function test_aggiornamento_su_link_assente_o_lettura_fallita_non_esegue_put()
    {
        foreach ([$this->absent(), Http::response('', 503)] as $resp) {
            $this->fakeCint(['GET BySurveyNumber' => $resp, 'PUT Update' => $this->okLink()]);

            $r = $this->service()->updateRedirects(self::SURVEY, $this->customRedirects());

            $this->assertNotSame(CintEntryLinkService::STATUS_UPDATED, $r['status']);
            $this->assertSame(['GET'], $this->methods());
        }
    }

    public function test_aggiornamento_rifiutato_da_cint()
    {
        $this->fakeCint([
            'GET BySurveyNumber' => $this->okLink(),
            'PUT Update'         => Http::response(['ApiResult' => 2, 'ApiResultCode' => 2, 'ApiMessages' => ['Invalid DefaultLink']], 400),
        ]);

        $r = $this->service()->updateRedirects(self::SURVEY, $this->customRedirects());

        $this->assertSame(CintEntryLinkService::STATUS_HTTP_ERROR, $r['status']);
        $this->assertSame(400, $r['http_status']);
        $this->assertSame(['Invalid DefaultLink'], $r['messages']);
        $this->assertArrayNotHasKey('redirects_match', $r);
    }

    public function test_aggiornamento_con_404_cint_non_e_link_assente()
    {
        // "does not exist" vale come link assente solo sulla lettura
        $this->fakeCint(['GET BySurveyNumber' => $this->okLink(), 'PUT Update' => $this->absent()]);

        $this->assertSame(CintEntryLinkService::STATUS_HTTP_ERROR, $this->service()->updateRedirects(self::SURVEY, $this->customRedirects())['status']);
    }

    /*
    |--------------------------------------------------------------------------
    | Validazione
    |--------------------------------------------------------------------------
    */

    public function test_redirect_personalizzati_validati()
    {
        $ok = $this->customRedirects();
        $this->assertSame(CintEntryLinkService::REDIRECT_KEYS, array_keys(CintEntryLinkService::normalizeRedirects(array_reverse($ok, true))));

        $cases = [
            'chiave mancante'  => array_diff_key($ok, ['DefaultLink' => 1]),
            'chiave estranea'  => $ok + ['TestLink' => 'https://new.example.it/x'],
            'http'             => array_merge($ok, ['FailureLink' => 'http://new.example.it/x']),
            'relativo'         => array_merge($ok, ['FailureLink' => '/cint/return']),
            'spazi'            => array_merge($ok, ['FailureLink' => 'https://new.example.it/a b']),
            'a capo'           => array_merge($ok, ['FailureLink' => "https://new.example.it/a\n"]),
            'vuoto'            => array_merge($ok, ['FailureLink' => '']),
            'non stringa'      => array_merge($ok, ['FailureLink' => ['https://new.example.it']]),
            'credenziali'      => array_merge($ok, ['FailureLink' => 'https://user:pw@new.example.it/x']),
            'host senza punto' => array_merge($ok, ['FailureLink' => 'https://localhost/x']),
            'javascript'       => array_merge($ok, ['FailureLink' => 'javascript:alert(1)']),
            'troppo lungo'     => array_merge($ok, ['FailureLink' => 'https://new.example.it/?' . str_repeat('a', 2000)]),
        ];
        foreach ($cases as $case => $redirects) {
            try {
                CintEntryLinkService::normalizeRedirects($redirects);
                $this->fail("accettato: $case");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage(), $case);
            }
        }
    }

    public function test_parse_entry_link()
    {
        $live = CintEntryLinkService::parseEntryLink('https://www.samplicio.us/s/default.aspx?SID=' . self::LIVE_SID . '&PID=');
        $this->assertSame(['sid' => self::LIVE_SID, 'params' => ['SID' => self::LIVE_SID, 'PID' => '']], $live);

        $test = CintEntryLinkService::parseEntryLink('https://WWW.samplicio.us/S/Default.aspx?SID=' . self::TEST_SID . '&FIRID=ABCD1234&SUMSTAT=1&PID=TEST');
        $this->assertSame(self::TEST_SID, $test['sid']);
        $this->assertSame(['SID', 'FIRID', 'SUMSTAT', 'PID'], array_keys($test['params']));

        $this->assertNull(CintEntryLinkService::parseEntryLink(null));
        $this->assertNull(CintEntryLinkService::parseEntryLink('https://www.samplicio.us/s/default.aspx'));
        $this->assertNull(CintEntryLinkService::parseEntryLink('https://www.samplicio.us.evil.com/s/default.aspx?SID=' . self::LIVE_SID));
    }
}
