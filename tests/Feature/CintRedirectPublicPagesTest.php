<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintOutcomeService;
use App\Services\CintExchange\RedirectBridgeAuthenticator;
use Tests\TestCase;

/**
 * Pagine pubbliche sostitutive (tests/cintExchange/redirect_public): ricostruzione dell'URL, configurazione,
 * opzioni TLS, interpretazione delle risposte e pagina mostrata. Le risposte del CMS sono simulate; un test fa
 * passare la richiesta del client attraverso il vero endpoint Laravel (servizio esiti finto). Nessuna rete,
 * nessun database, nessuna credenziale reale.
 */
class CintRedirectPublicPagesTest extends TestCase
{
    const DIR = 'tests/cintExchange/redirect_public';
    const KEY = 'bridge-key-di-prova-0123456789abcdefXYZ';
    /** @var string|false */
    private $errorLog;

    const URI = '/complete_it.php?pid=MB1_abc&mid=CX1_5&survey_id=86470326&marketplace_status=3&client_status=10&x=a%2Bb%20c&hash=AbC-_';

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path(self::DIR . '/_bridge/MillebytesCintBridge.php');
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

    private function server(array $over = []): array
    {
        return array_merge(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => self::URI, 'HTTP_HOST' => 'evil.example'], $over);
    }

    /** Trasporto simulato: registra le opzioni e risponde con $http/$body. */
    private function transport(int $http, $body, &$calls = null): callable
    {
        $calls = [];

        return function (array $options) use ($http, $body, &$calls) {
            $calls[] = $options;

            return ['http' => $http, 'body' => is_array($body) ? json_encode($body) : $body, 'error' => null];
        };
    }

    private function handle($response, string $endpoint = 'complete', array $server = null): array
    {
        return \MillebytesCintBridge::handle($endpoint, $server ?: $this->server(), $this->config(),
            is_callable($response) ? $response : $this->transport($response[0], $response[1]));
    }

    /*
    |--------------------------------------------------------------------------
    | URL originale
    |--------------------------------------------------------------------------
    */

    public function test_url_originale_host_fisso_e_request_uri_grezzo()
    {
        $this->assertSame('https://cint.millebytes.com' . self::URI, \MillebytesCintBridge::originalUrl($this->server()));

        $raw = '/screenout_it.php?b=2&a=1&x=%7e%2F%2b+%25&e=';
        $this->assertSame('https://cint.millebytes.com' . $raw, \MillebytesCintBridge::originalUrl(['REQUEST_URI' => $raw, 'HTTP_HOST' => 'altro.it']));

        foreach ([null, '', 'complete_it.php?a=1', '//evil.example/x', "/a?b=1\r\nX: y", '/a b', "/a\x00", '/' . str_repeat('a', 4000)] as $bad) {
            $this->assertNull(\MillebytesCintBridge::originalUrl(['REQUEST_URI' => $bad]), var_export($bad, true));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Configurazione
    |--------------------------------------------------------------------------
    */

    public function test_configurazione_valida_solo_https_con_chiave_robusta()
    {
        $this->assertTrue(\MillebytesCintBridge::validConfig($this->config()));
        $bad = [
            null, [], ['endpoint' => 'https://x.it/a'],
            $this->config(['endpoint' => 'http://cms.example.invalid/api/cint-exchange/redirect']),
            $this->config(['endpoint' => 'https://user:pass@cms.example.invalid/a']),
            $this->config(['endpoint' => 'https://cms.example.invalid/a?x=1']),
            $this->config(['endpoint' => 'cms.example.invalid/a']),
            $this->config(['key' => 'corta']),
            $this->config(['key' => ' ' . self::KEY]),
            $this->config(['key' => 'INSERIRE-QUI-LA-CHIAVE-DEL-PONTE-XXXXXXXX']),
            $this->config(['key' => 123]),
        ];
        foreach ($bad as $i => $c) {
            $this->assertFalse(\MillebytesCintBridge::validConfig($c), "caso $i");
        }
    }

    public function test_caricamento_da_file_protetto_ed_esempio_rifiutato()
    {
        $file = tempnam(sys_get_temp_dir(), 'cxb');
        file_put_contents($file, '<?php return ' . var_export($this->config(), true) . ';');
        try {
            $this->assertSame($this->config(), \MillebytesCintBridge::loadConfig($file));
        } finally {
            unlink($file);
        }
        $this->assertNull(\MillebytesCintBridge::loadConfig(base_path(self::DIR . '/config.example.php')), 'l\'esempio non e\' utilizzabile');
        $this->assertNull(\MillebytesCintBridge::loadConfig(sys_get_temp_dir() . '/non-esiste-' . uniqid() . '.php'));
    }

    public function test_nessuna_chiave_o_credenziale_nel_codice()
    {
        foreach (array_filter(glob(base_path(self::DIR . '/{*,_bridge/*,_bridge/.htaccess}'), GLOB_BRACE), 'is_file') as $file) {
            // solo il codice: i commenti dichiarano proprio cio' che non si usa
            $src = '';
            foreach (token_get_all(file_get_contents($file)) as $t) {
                if (!is_array($t) || !in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $src .= is_array($t) ? $t[1] : $t;
                }
            }
            $this->assertDoesNotMatchRegularExpression('/mysqli|PDO|mysql_|t_respint|cint_invites|millebytesdb|password\s*=|\$pwd/i', $src, $file);
        }
        $this->assertStringContainsString('Require all denied', file_get_contents(base_path(self::DIR . '/_bridge/.htaccess')));
    }

    /*
    |--------------------------------------------------------------------------
    | Comunicazione
    |--------------------------------------------------------------------------
    */

    public function test_opzioni_curl_tls_timeout_e_niente_redirect()
    {
        $o = \MillebytesCintBridge::curlOptions($this->config(), 'https://cint.millebytes.com/x', 1766000000);

        $this->assertTrue($o[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $o[CURLOPT_SSL_VERIFYHOST]);
        $this->assertFalse($o[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(0, $o[CURLOPT_MAXREDIRS]);
        $this->assertSame(CURLPROTO_HTTPS, $o[CURLOPT_PROTOCOLS]);
        $this->assertSame(CURLPROTO_HTTPS, $o[CURLOPT_REDIR_PROTOCOLS]);
        $this->assertSame(8, $o[CURLOPT_TIMEOUT]);
        $this->assertSame(3, $o[CURLOPT_CONNECTTIMEOUT]);
        $this->assertTrue($o[CURLOPT_POST]);
        $this->assertSame('https://cint.millebytes.com/x', $o[CURLOPT_POSTFIELDS]);
        $this->assertContains('X-Cint-Bridge-Timestamp: 1766000000', $o[CURLOPT_HTTPHEADER]);

        // timeout fuori intervallo -> default
        $o = \MillebytesCintBridge::curlOptions($this->config(['timeout' => 0, 'connect_timeout' => 999]), 'x', 1);
        $this->assertSame(8, $o[CURLOPT_TIMEOUT]);
        $this->assertSame(3, $o[CURLOPT_CONNECTTIMEOUT]);
    }

    public function test_firma_compatibile_con_il_cms()
    {
        $body = 'https://cint.millebytes.com' . self::URI;
        $o = \MillebytesCintBridge::curlOptions($this->config(), $body, 1766000000);
        $headers = [];
        foreach ($o[CURLOPT_HTTPHEADER] as $line) {
            $p = explode(': ', $line, 2);
            if (count($p) === 2) {
                $headers[$p[0]] = $p[1];
            }
        }

        $this->assertSame(RedirectBridgeAuthenticator::signature(self::KEY, '1766000000', $body), $headers['X-Cint-Bridge-Signature']);
        $check = (new RedirectBridgeAuthenticator(self::KEY))->verify($headers['X-Cint-Bridge-Timestamp'], $headers['X-Cint-Bridge-Signature'], $body, 1766000010);
        $this->assertTrue($check['ok']);
    }

    public function test_attraverso_il_vero_endpoint_laravel()
    {
        config(['cint_exchange.redirect_bridge.key' => self::KEY]);
        $seen = new \ArrayObject();
        $credit = ['ok' => true, 'status' => 'recorded', 'reason' => null, 'invite_id' => '5', 'survey_id' => '86470326',
            'category' => 'complete', 'outcome' => 2, 'existing_outcome' => null,
            'credit' => ['result' => 'credited', 'reason' => null, 'bytes' => 260, 'new_level' => 1260]];
        $this->app->instance(CintOutcomeService::class, new class($seen, $credit) extends CintOutcomeService {
            private $seen;
            private $result;

            public function __construct($seen, $result)
            {
                $this->seen = $seen;
                $this->result = $result;
            }

            public function handleRedirect(string $url): array
            {
                $this->seen[] = $url;

                return $this->result;
            }
        });

        // trasporto: consegna al kernel Laravel la richiesta costruita dal client (URL, header, body)
        $test = $this;
        $transport = function (array $o) use ($test) {
            $server = ['CONTENT_TYPE' => 'text/plain; charset=utf-8'];
            foreach ($o[CURLOPT_HTTPHEADER] as $line) {
                $p = explode(': ', $line, 2);
                if (count($p) === 2) {
                    $server['HTTP_' . strtoupper(str_replace('-', '_', $p[0]))] = $p[1];
                }
            }
            $uri = str_replace('https://cms.example.invalid', 'https://localhost', $o[CURLOPT_URL]);
            $r = $test->call('POST', $uri, [], [], [], $server, $o[CURLOPT_POSTFIELDS]);

            return ['http' => $r->getStatusCode(), 'body' => $r->getContent(), 'error' => null];
        };

        $r = $this->handle($transport);

        $this->assertSame(['state' => 'credited', 'bytes' => 260, 'balance' => 1260], $r);
        $this->assertSame(['https://cint.millebytes.com' . self::URI], $seen->getArrayCopy(), 'URL arrivato al CMS byte per byte');

        // chiave diversa sul CMS: 401 -> nessun accredito dichiarato
        config(['cint_exchange.redirect_bridge.key' => strrev(self::KEY)]);
        $this->assertSame('unconfirmed', $this->handle($transport)['state']);
    }

    /*
    |--------------------------------------------------------------------------
    | Interpretazione delle risposte
    |--------------------------------------------------------------------------
    */

    public function test_stati_riconosciuti()
    {
        $this->assertSame(['state' => 'credited', 'bytes' => 260, 'balance' => 1260], $this->handle([200, ['status' => 'credited', 'bytes' => 260, 'balance' => 1260]]));
        foreach (['already_processed', 'no_incentive', 'review', 'blocked'] as $s) {
            // eventuali bytes/balance in una risposta non "credited" vengono ignorati
            $this->assertSame(['state' => $s, 'bytes' => null, 'balance' => null], $this->handle([200, ['status' => $s, 'bytes' => 260, 'balance' => 1260]]), $s);
        }
    }

    public function test_accredito_mai_dichiarato_senza_conferma_piena()
    {
        $cases = [
            'errore del CMS'            => [200, ['status' => 'error']],
            'credited con HTTP 500'     => [500, ['status' => 'credited', 'bytes' => 260, 'balance' => 1260]],
            'credited con HTTP 202'     => [202, ['status' => 'credited', 'bytes' => 260, 'balance' => 1260]],
            'credited senza bytes'      => [200, ['status' => 'credited', 'balance' => 1260]],
            'credited senza saldo'      => [200, ['status' => 'credited', 'bytes' => 260]],
            'bytes come stringa'        => [200, ['status' => 'credited', 'bytes' => '260', 'balance' => 1260]],
            'bytes zero'                => [200, ['status' => 'credited', 'bytes' => 0, 'balance' => 1000]],
            'bytes negativi'            => [200, ['status' => 'credited', 'bytes' => -5, 'balance' => 995]],
            'saldo decimale'            => [200, ['status' => 'credited', 'bytes' => 260, 'balance' => 1260.5]],
            'status sconosciuto'        => [200, ['status' => 'ok']],
            'status maiuscolo'          => [200, ['status' => 'CREDITED', 'bytes' => 260, 'balance' => 1260]],
            'json non valido'           => [200, '{"status":"credited"'],
            'html di errore'            => [502, '<html>Bad gateway</html>'],
            'body vuoto'                => [200, ''],
            'body enorme'               => [200, json_encode(['status' => 'credited', 'bytes' => 260, 'balance' => 1260, 'x' => str_repeat('a', 5000)])],
            '401 autenticazione'        => [401, ['status' => 'error']],
            '404 endpoint non attivo'   => [404, '<html>Not Found</html>'],
            '503 configurazione CMS'    => [503, ['status' => 'error']],
            'redirect HTTP'             => [302, ''],
        ];
        foreach ($cases as $case => $c) {
            $r = $this->handle($c);
            $this->assertSame('unconfirmed', $r['state'], $case);
            $this->assertNull($r['bytes'], $case);
            $this->assertNull($r['balance'], $case);
        }
    }

    public function test_errori_di_comunicazione()
    {
        $network = function () {
            return ['http' => 0, 'body' => null, 'error' => 'curl_28'];
        };
        $exception = function () {
            throw new \RuntimeException('dns');
        };
        foreach ([$network, $exception, function () {
            return null;
        }] as $t) {
            $this->assertSame('unconfirmed', $this->handle($t)['state']);
        }
    }

    public function test_nessun_inoltro_senza_get_configurazione_o_uri_validi()
    {
        $calls = null;
        $t = $this->transport(200, ['status' => 'credited', 'bytes' => 1, 'balance' => 1], $calls);

        foreach (['HEAD', 'POST', 'OPTIONS'] as $method) {
            $this->assertSame('unconfirmed', \MillebytesCintBridge::handle('complete', $this->server(['REQUEST_METHOD' => $method]), $this->config(), $t)['state']);
        }
        $this->assertSame('unconfirmed', \MillebytesCintBridge::handle('complete', $this->server(), null, $t)['state']);
        $this->assertSame('unconfirmed', \MillebytesCintBridge::handle('complete', $this->server(['REQUEST_URI' => 'x']), $this->config(), $t)['state']);
        $this->assertSame('unconfirmed', \MillebytesCintBridge::handle('altro', $this->server(), $this->config(), $t)['state']);
        $this->assertCount(0, $calls);

        \MillebytesCintBridge::handle('screenout', $this->server(), $this->config(), $t);
        $this->assertCount(1, $calls);
    }

    /*
    |--------------------------------------------------------------------------
    | Pagina
    |--------------------------------------------------------------------------
    */

    public function test_bytes_e_saldo_solo_con_accredito_confermato()
    {
        $html = \MillebytesCintBridge::render('complete', ['state' => 'credited', 'bytes' => 1260, 'balance' => 12345]);
        $this->assertStringContainsString('Bytes guadagnati', $html);
        $this->assertStringContainsString('+1.260', $html);
        $this->assertStringContainsString('12.345', $html);
        $this->assertStringContainsString('m272 236', $html, 'segno di spunta solo qui');

        foreach (['complete', 'screenout', 'quotafull'] as $endpoint) {
            foreach (['already_processed', 'no_incentive', 'review', 'blocked', 'unconfirmed'] as $state) {
                $html = \MillebytesCintBridge::render($endpoint, ['state' => $state, 'bytes' => null, 'balance' => null]);
                $text = strip_tags($html);
                $this->assertStringNotContainsString('Bytes guadagnati', $html, "$endpoint/$state");
                $this->assertStringNotContainsString('saldo', strtolower($text), "$endpoint/$state");
                $this->assertDoesNotMatchRegularExpression('/accreditat[io] sul tuo profilo|hai guadagnato/i', $text, "$endpoint/$state");
                $this->assertStringNotContainsString('m272 236', $html, "$endpoint/$state");
            }
        }
    }

    public function test_messaggi_per_stato()
    {
        $t = function ($endpoint, $state) {
            return \MillebytesCintBridge::texts($endpoint, ['state' => $state])[1];
        };
        $this->assertStringContainsString('già stato registrato', $t('complete', 'already_processed'));
        $this->assertStringContainsString('in verifica', $t('complete', 'review'));
        $this->assertStringContainsString('verificando', $t('complete', 'blocked'));
        $this->assertStringContainsString('Nessun accredito è stato confermato', $t('complete', 'unconfirmed'));
        $this->assertStringContainsString('non corrisponde', $t('screenout', 'no_incentive'));
        $this->assertStringContainsString('numero di partecipanti', $t('quotafull', 'no_incentive'));
    }

    public function test_pagina_senza_risorse_esterne_e_responsive()
    {
        $html = \MillebytesCintBridge::render('complete', ['state' => 'credited', 'bytes' => 1, 'balance' => 2]);

        $this->assertStringContainsString('<meta name="viewport" content="width=device-width, initial-scale=1">', $html);
        $this->assertStringContainsString('<meta name="referrer" content="no-referrer">', $html);
        $this->assertStringContainsString('@media (max-width:767px)', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<link', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertDoesNotMatchRegularExpression('/(src|action)\s*=/i', $html);
        $this->assertDoesNotMatchRegularExpression('/url\(\s*["\']?(https?:)?\/\//i', $html, 'font solo dalla stessa origine');
        preg_match_all('/href="([^"]+)"/', $html, $m);
        $this->assertSame(['https://millebytes.com/'], array_values(array_unique($m[1])));
        $this->assertStringContainsString('rel="noreferrer noopener"', $html);
    }

    /*
    |--------------------------------------------------------------------------
    | Script d'ingresso (processo separato, rete reale verso una porta chiusa)
    |--------------------------------------------------------------------------
    */

    private function runScript(string $script, $configFile): string
    {
        $code = '$_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["REQUEST_URI"]=' . var_export(self::URI, true) . ';'
            . ' $_SERVER["HTTP_HOST"]="evil.example"; require ' . var_export(base_path(self::DIR . '/' . $script), true) . ';';
        $env = array_merge(getenv(), ['MILLEBYTES_CINT_BRIDGE_CONFIG' => $configFile]);
        $p = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . sys_get_temp_dir() . '/cxb-test.log', '-d', 'display_errors=0', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($p), $err);

        return $out;
    }

    public function test_script_con_errore_di_rete_e_senza_configurazione()
    {
        $file = tempnam(sys_get_temp_dir(), 'cxb');
        // porta chiusa in locale: connessione rifiutata subito, nessun servizio esterno contattato
        file_put_contents($file, '<?php return ' . var_export($this->config(['endpoint' => 'https://127.0.0.1:9/api/cint-exchange/redirect', 'connect_timeout' => 2, 'timeout' => 3]), true) . ';');
        try {
            foreach (['complete_it.php', 'screenout_it.php', 'quotafull_it.php'] as $script) {
                foreach ([$file, $file . '.mancante'] as $config) {
                    $html = $this->runScript($script, $config);
                    $this->assertStringContainsString('<!DOCTYPE html>', $html, $script);
                    $this->assertStringContainsString('Nessun accredito è stato confermato', $html, $script);
                    $this->assertStringNotContainsString('Bytes guadagnati', $html, $script);
                    $this->assertStringNotContainsString('MB1_abc', $html, 'parametri del redirect mai ristampati');
                    $this->assertStringNotContainsString('evil.example', $html);
                }
            }
        } finally {
            unlink($file);
        }
    }
}
