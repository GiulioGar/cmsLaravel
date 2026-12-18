<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintInviteStartService;
use App\Services\CintExchange\RedirectBridgeAuthenticator;
use Tests\TestCase;

/**
 * start.php (tests/cintExchange/redirect_public): due passi GET (verifica, pulsante) e POST (accesso), firma
 * "v1-start" con la configurazione del ponte, controllo dell'Entry Link restituito, messaggi per stato.
 * Risposte del CMS simulate; un test passa dal vero endpoint Laravel con un servizio finto.
 * Nessuna rete esterna, nessun database, nessuna credenziale reale.
 */
class CintStartPublicPageTest extends TestCase
{
    const DIR = 'tests/cintExchange/redirect_public';
    const KEY = 'bridge-key-di-prova-0123456789abcdefXYZ';
    const TOKEN = 'cxa1.42.AbCdEfGhIjKlMnOpQrStUvWxYz0123456789-_AbCdE';
    const ENTRY = 'https://www.samplicio.us/s/default.aspx?SID=11111111-aaaa-4bbb-8ccc-222222222222&PID=MB1_x&MID=CX1_42&hash=abc';

    /** @var string|false */
    private $errorLog;

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path(self::DIR . '/_bridge/MillebytesCintStart.php');
        $this->errorLog = ini_set('error_log', sys_get_temp_dir() . '/cxb-test.log');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->errorLog);
        parent::tearDown();
    }

    private function config(array $over = []): array
    {
        return array_merge(['endpoint' => 'https://cms.example.invalid/api/cint-exchange/redirect', 'key' => self::KEY,
            'timeout' => 8, 'connect_timeout' => 3], $over);
    }

    private function transport(int $http, $body, &$calls = null): callable
    {
        $calls = [];

        return function (array $options) use ($http, $body, &$calls) {
            $calls[] = $options;

            return ['http' => $http, 'body' => is_array($body) ? json_encode($body) : $body, 'error' => null];
        };
    }

    private function visit($transport, array $query = ['token' => self::TOKEN], array $config = null): array
    {
        return \MillebytesCintStart::handle(['REQUEST_METHOD' => 'GET'], $query, [], $config ?: $this->config(), $transport);
    }

    private function click($transport, array $post = ['token' => self::TOKEN], array $config = null): array
    {
        return \MillebytesCintStart::handle(['REQUEST_METHOD' => 'POST'], [], $post, $config ?: $this->config(), $transport);
    }

    private function headers(array $options): array
    {
        $h = [];
        foreach ($options[CURLOPT_HTTPHEADER] as $line) {
            $p = explode(': ', $line, 2);
            if (count($p) === 2) {
                $h[$p[0]] = $p[1];
            }
        }

        return $h;
    }

    /*
    |--------------------------------------------------------------------------
    | Due passi
    |--------------------------------------------------------------------------
    */

    public function test_get_verifica_e_mostra_il_pulsante_senza_avviare_la_sessione()
    {
        $r = $this->visit($this->transport(200, ['status' => 'ready'], $calls));

        $this->assertSame(['state' => 'ready', 'url' => null, 'token' => self::TOKEN], $r);
        $this->assertCount(1, $calls);
        $this->assertSame(['action' => 'check', 'token' => self::TOKEN], json_decode($calls[0][CURLOPT_POSTFIELDS], true));
        $this->assertSame('https://cms.example.invalid/api/cint-exchange/start', $calls[0][CURLOPT_URL]);

        $html = \MillebytesCintStart::render($r);
        $this->assertStringContainsString('<form method="post" action="start.php">', $html);
        $this->assertStringContainsString('<input type="hidden" name="token" value="' . self::TOKEN . '">', $html);
        $this->assertStringContainsString('<button class="button" type="submit">Partecipa al sondaggio', $html);
        $this->assertStringNotContainsString('samplicio', $html, 'nessun link a Cint prima del click');
        $this->assertStringNotContainsString('<script', $html);
    }

    public function test_click_avvia_l_accesso_con_entry_link_valido()
    {
        $r = $this->click($this->transport(200, ['status' => 'redirect', 'url' => self::ENTRY], $calls));

        $this->assertSame(['state' => 'redirect', 'url' => self::ENTRY, 'token' => null], $r);
        $this->assertSame(['action' => 'start', 'token' => self::TOKEN], json_decode($calls[0][CURLOPT_POSTFIELDS], true));
    }

    public function test_firma_start_distinta_e_compatibile_con_il_cms()
    {
        $this->visit($this->transport(200, ['status' => 'ready'], $calls), ['token' => self::TOKEN]);
        $o = $calls[0];
        $h = $this->headers($o);
        $ts = $h['X-Cint-Bridge-Timestamp'];

        $this->assertSame(RedirectBridgeAuthenticator::signature(self::KEY, $ts, $o[CURLOPT_POSTFIELDS], 'start'), $h['X-Cint-Bridge-Signature']);
        $this->assertNotSame(RedirectBridgeAuthenticator::signature(self::KEY, $ts, $o[CURLOPT_POSTFIELDS], 'redirect'), $h['X-Cint-Bridge-Signature']);
        $this->assertTrue((new RedirectBridgeAuthenticator(self::KEY))->verify($ts, $h['X-Cint-Bridge-Signature'], $o[CURLOPT_POSTFIELDS], null, 'start')['ok']);
        $this->assertFalse((new RedirectBridgeAuthenticator(self::KEY))->verify($ts, $h['X-Cint-Bridge-Signature'], $o[CURLOPT_POSTFIELDS])['ok']);
        $this->assertSame('Content-Type: application/json', $o[CURLOPT_HTTPHEADER][0]);
        // stesse garanzie TLS del ponte dei redirect
        $this->assertTrue($o[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $o[CURLOPT_SSL_VERIFYHOST]);
        $this->assertFalse($o[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(CURLPROTO_HTTPS, $o[CURLOPT_PROTOCOLS]);

        // i redirect continuano a usare la firma "v1" invariata
        $redirect = \MillebytesCintBridge::curlOptions($this->config(), 'body', 1766000000);
        $this->assertSame('https://cms.example.invalid/api/cint-exchange/redirect', $redirect[CURLOPT_URL]);
        $this->assertSame('X-Cint-Bridge-Signature: v1=' . hash_hmac('sha256', "v1\n1766000000\nbody", self::KEY), $redirect[CURLOPT_HTTPHEADER][3]);
    }

    public function test_endpoint_ricavato_dalla_configurazione_del_ponte()
    {
        $this->assertSame('https://cms.example.invalid/api/cint-exchange/start', \MillebytesCintBridge::startEndpoint($this->config()));
        $this->assertSame('https://cms.example.invalid/cms/api/cint-exchange/start',
            \MillebytesCintBridge::startEndpoint($this->config(['endpoint' => 'https://cms.example.invalid/cms/api/cint-exchange/redirect'])));
        $this->assertSame('https://altro.example.invalid/api/cint-exchange/start',
            \MillebytesCintBridge::startEndpoint($this->config(['start_endpoint' => 'https://altro.example.invalid/api/cint-exchange/start'])));
        $this->assertNull(\MillebytesCintBridge::startEndpoint($this->config(['start_endpoint' => 'http://altro.example.invalid/start'])));
        $this->assertNull(\MillebytesCintBridge::startEndpoint($this->config(['endpoint' => 'https://cms.example.invalid/api/altro'])));

        $this->assertSame('error', $this->visit($this->transport(200, ['status' => 'ready'], $calls), ['token' => self::TOKEN],
            $this->config(['endpoint' => 'https://cms.example.invalid/api/altro']))['state']);
        $this->assertSame([], $calls);
    }

    /*
    |--------------------------------------------------------------------------
    | Stati e risposte
    |--------------------------------------------------------------------------
    */

    public function test_stati_dedicati()
    {
        foreach (['invalid', 'expired', 'used', 'unavailable'] as $status) {
            $this->assertSame($status, $this->visit($this->transport(200, ['status' => $status]))['state'], "check $status");
            $this->assertSame($status, $this->click($this->transport(200, ['status' => $status]))['state'], "start $status");
        }
        // bloccato, errori del CMS, risposte inattese: errore temporaneo
        foreach ([
            'bloccato'               => [200, ['status' => 'blocked']],
            'errore'                 => [200, ['status' => 'error']],
            '503'                    => [503, ['status' => 'error']],
            '401'                    => [401, ['status' => 'error']],
            'http 500 con ready'     => [500, ['status' => 'ready']],
            'stato ignoto'           => [200, ['status' => 'ok']],
            'non json'               => [200, '<html>'],
            'vuota'                  => [200, ''],
            'enorme'                 => [200, str_repeat('x', 9000)],
        ] as $name => list($http, $body)) {
            $this->assertSame('error', $this->visit($this->transport($http, $body))['state'], $name);
            $this->assertSame('error', $this->click($this->transport($http, $body))['state'], $name);
        }
        $network = function () {
            return ['http' => 0, 'body' => null, 'error' => 'curl_7'];
        };
        $this->assertSame('error', $this->click($network)['state']);
        $throw = function () {
            throw new \RuntimeException('boom');
        };
        $this->assertSame('error', $this->click($throw)['state']);
        $this->assertSame('error', \MillebytesCintStart::handle(['REQUEST_METHOD' => 'GET'], ['token' => self::TOKEN], [], null)['state'], 'configurazione mancante');
    }

    public function test_risposte_fuori_dal_passo_rifiutate()
    {
        $this->assertSame('error', $this->visit($this->transport(200, ['status' => 'redirect', 'url' => self::ENTRY]))['state'], 'redirect alla sola verifica');
        $this->assertSame('error', $this->click($this->transport(200, ['status' => 'ready']))['state'], 'ready al click');
    }

    public function test_entry_link_restituito_verificato()
    {
        $sid = 'SID=11111111-aaaa-4bbb-8ccc-222222222222';
        foreach ([
            'host diverso'   => 'https://evil.example/s/default.aspx?' . $sid,
            'host simile'    => 'https://www.samplicio.us.evil.example/s/default.aspx?' . $sid,
            'http'           => 'http://www.samplicio.us/s/default.aspx?' . $sid,
            'porta'          => 'https://www.samplicio.us:8443/s/default.aspx?' . $sid,
            'utente'         => 'https://x@www.samplicio.us/s/default.aspx?' . $sid,
            'path'           => 'https://www.samplicio.us/altro.aspx?' . $sid,
            'senza query'    => 'https://www.samplicio.us/s/default.aspx',
            'frammento'      => self::ENTRY . '#x',
            'a capo'         => self::ENTRY . "\r\nSet-Cookie: x=1",
            'spazio'         => self::ENTRY . ' x',
            'troppo lungo'   => self::ENTRY . str_repeat('a', 2000),
            'javascript'     => 'javascript:alert(1)',
            'non stringa'    => ['x'],
            'assente'        => null,
        ] as $name => $url) {
            $this->assertSame('error', $this->click($this->transport(200, ['status' => 'redirect', 'url' => $url]))['state'], $name);
        }
        $this->assertTrue(\MillebytesCintStart::validEntryLink('https://samplicio.us/s/default.aspx?' . $sid));
    }

    public function test_nessun_contatto_con_il_cms_senza_token_valido_o_con_altri_metodi()
    {
        $t = $this->transport(200, ['status' => 'ready'], $calls);
        foreach ([[], ['token' => ''], ['token' => ['x']], ['token' => 'abc'], ['token' => self::TOKEN . ' '], ['token' => 'cxa1.042.' . str_repeat('A', 43)],
            ['token' => 'cxa2.42.' . str_repeat('A', 43)], ['token' => self::TOKEN . "\n"]] as $query) {
            $this->assertSame('invalid', $this->visit($t, $query)['state'], json_encode($query));
            $this->assertSame('invalid', $this->click($t, $query)['state'], json_encode($query));
        }
        // il token del click arriva solo dal modulo (POST), non dalla query
        $this->assertSame('invalid', \MillebytesCintStart::handle(['REQUEST_METHOD' => 'POST'], ['token' => self::TOKEN], [], $this->config(), $t)['state']);
        foreach (['HEAD', 'OPTIONS', 'PUT', ''] as $method) {
            $this->assertSame('invalid', \MillebytesCintStart::handle(['REQUEST_METHOD' => $method], ['token' => self::TOKEN], ['token' => self::TOKEN], $this->config(), $t)['state'], $method);
        }
        $this->assertSame([], $calls);
    }

    /*
    |--------------------------------------------------------------------------
    | Pagina
    |--------------------------------------------------------------------------
    */

    public function test_messaggi_per_stato_e_pagina_senza_risorse_esterne()
    {
        $titles = [];
        foreach (['ready', 'invalid', 'expired', 'used', 'unavailable', 'error'] as $state) {
            $html = \MillebytesCintStart::render(['state' => $state, 'url' => null, 'token' => $state === 'ready' ? self::TOKEN : null]);
            $titles[$state] = \MillebytesCintStart::texts($state)[0];
            $this->assertStringContainsString('<h1>' . htmlspecialchars($titles[$state]) . '</h1>', $html, $state);
            $this->assertStringContainsString('<span class="brand">Millebytes.com</span>', $html);
            $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
            $this->assertStringContainsString('@media (max-width:767px)', $html);
            foreach (['<script', '<link', '<img', '<iframe', 'samplicio'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $html, "$state: $forbidden");
            }
            $this->assertDoesNotMatchRegularExpression('/url\(\s*["\']?(https?:)?\/\//i', $html);
            if ($state === 'ready') {
                $this->assertStringContainsString('Partecipa al sondaggio', $html);
                $this->assertStringNotContainsString('Vai alla Dashboard', $html);
            } else {
                $this->assertStringNotContainsString('<form', $html, $state);
                $this->assertStringNotContainsString(self::TOKEN, $html, $state);
                $this->assertStringContainsString('href="https://millebytes.com/"', $html);
            }
        }
        $this->assertSame(['Un nuovo sondaggio ti aspetta', 'Invito non valido', 'Invito scaduto', 'Invito già utilizzato', 'Sondaggio non disponibile', 'Errore temporaneo'], array_values($titles));
        $this->assertSame('Errore temporaneo', \MillebytesCintStart::texts('blocked')[0]);

        // un token non conforme non entra mai nella pagina
        $html = \MillebytesCintStart::render(['state' => 'ready', 'url' => null, 'token' => '"><script>x</script>']);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    /*
    |--------------------------------------------------------------------------
    | Attraverso il vero endpoint Laravel
    |--------------------------------------------------------------------------
    */

    public function test_attraverso_il_vero_endpoint_laravel()
    {
        config(['cint_exchange.redirect_bridge.key' => self::KEY]);
        $seen = new \ArrayObject();
        $this->app->instance(CintInviteStartService::class, new class($seen) extends CintInviteStartService {
            private $seen;

            public function __construct($seen)
            {
                $this->seen = $seen;
            }

            public function check($token, int $now = null): array
            {
                $this->seen[] = ['check', $token];

                return ['status' => 'ready', 'reason' => null, 'invite_id' => '42', 'survey_id' => '1'];
            }

            public function start($token, int $now = null): array
            {
                $this->seen[] = ['start', $token];

                return ['status' => 'redirect', 'reason' => null, 'invite_id' => '42', 'survey_id' => '1', 'url' => CintStartPublicPageTest::ENTRY];
            }
        });
        $test = $this;
        $transport = function (array $o) use ($test) {
            $server = [];
            foreach ($test->headersOf($o) as $name => $value) {
                $server[$name === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
            }
            $uri = str_replace('https://cms.example.invalid', 'https://localhost', $o[CURLOPT_URL]);
            $r = $test->call('POST', $uri, [], [], [], $server, $o[CURLOPT_POSTFIELDS]);

            return ['http' => $r->getStatusCode(), 'body' => $r->getContent(), 'error' => null];
        };

        $this->assertSame('ready', $this->visit($transport)['state']);
        $this->assertSame(['state' => 'redirect', 'url' => self::ENTRY, 'token' => null], $this->click($transport));
        $this->assertSame([['check', self::TOKEN], ['start', self::TOKEN]], $seen->getArrayCopy());

        // chiave diversa sul CMS: 401 -> errore temporaneo, nessun accesso
        config(['cint_exchange.redirect_bridge.key' => strrev(self::KEY)]);
        $this->assertSame('error', $this->click($transport)['state']);
        $this->assertCount(2, $seen);
    }

    /** @internal per il trasporto del test precedente */
    public function headersOf(array $options): array
    {
        return $this->headers($options);
    }

    public function test_script_senza_configurazione_mostra_errore_temporaneo()
    {
        $code = '$_SERVER["REQUEST_METHOD"]="GET"; $_GET=["token"=>' . var_export(self::TOKEN, true) . '];'
            . ' require ' . var_export(base_path(self::DIR . '/start.php'), true) . ';';
        $env = array_merge(getenv(), ['MILLEBYTES_CINT_BRIDGE_CONFIG' => sys_get_temp_dir() . '/cxb-mancante.php']);
        $p = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . sys_get_temp_dir() . '/cxb-test.log', '-d', 'display_errors=0', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($p), $err);

        $this->assertStringContainsString('<h1>Errore temporaneo</h1>', $out);
        $this->assertStringNotContainsString(self::TOKEN, $out);
        $this->assertStringNotContainsString('<form', $out);
    }
}
