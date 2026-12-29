<?php

namespace Tests\Feature;

use App\Services\CintExchange\RespondentOutcomeKeyRing;
use App\Services\CintExchange\WebhookKeyRing;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\CintExchangeSigning;
use Tests\TestCase;

/** Comando manuale cint-exchange:outcomes-subscription: API Cint simulate, nessuna chiamata reale. */
class CintExchangeOutcomesSubscriptionCommandTest extends TestCase
{
    use CintExchangeSigning;

    const CALLBACK = 'https://stats.primisoft.com/cms_tr/webhook_outcomes.php';
    const SUB_URL = 'https://api.samplicio.us/supply/respondent-outcomes/v2/subscriptions/6942';

    /** @var string[] metodo e URL di ogni richiesta */
    private $calls = [];
    /** @var Request|null */
    private $post;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default'                                  => 'array',
            'app.url'                                        => 'https://stats.primisoft.com/cmsNew/public',
            'cint_exchange.api_url'                          => 'https://api.samplicio.us/',
            'cint_exchange.api_key'                          => 'CHIAVE-API-TEST',
            'cint_exchange.supplier_code'                    => '6942',
            'cint_exchange.webhook.callback_url'             => 'https://stats.primisoft.com/cms_tr/webhook.php',
            'cint_exchange.respondent_outcomes.callback_url' => self::CALLBACK,
        ]);
        Cache::flush();
        $this->fake([]);
    }

    /** Risposte in ordine: [stato, corpo] oppure 'down'. Una richiesta in piu' o fuori dal Feed fa fallire il test. */
    private function fake(array $responses): void
    {
        $this->calls = [];
        $this->post = null;
        Http::swap(new Factory());
        Http::fake(function (Request $request) use (&$responses) {
            $this->calls[] = $request->method() . ' ' . $request->url();
            if ($request->method() === 'POST') {
                $this->post = $request;
            }
            $next = array_shift($responses);
            if ($next === 'down') {
                throw new ConnectionException('timeout');
            }

            return $next === null ? Http::response('richiesta non prevista', 599) : Http::response($next[1], $next[0]);
        });
    }

    private function runCommand(string $action, bool $confirm = false): array
    {
        $code = Artisan::call('cint-exchange:outcomes-subscription', ['action' => $action] + ($confirm ? ['--confirm' => true] : []));

        return [$code, Artisan::output()];
    }

    private function subscription(string $callback = self::CALLBACK, string $outcomes = '[{}]', string $extra = ''): string
    {
        return '{"callback":"' . $callback . '","outcomes":' . $outcomes . ',"name":"6942"' . $extra . '}';
    }

    public function test_payload_con_tutti_gli_esiti_senza_chiamate()
    {
        list($code, $out) = $this->runCommand('payload');
        $this->assertSame(0, $code);
        $this->assertSame('{"callback":"' . self::CALLBACK . '","outcomes":[{}]}', json_encode(json_decode($out), JSON_UNESCAPED_SLASHES));
        $this->assertSame([], $this->calls);
    }

    public function test_show_distingue_presente_assente_e_non_riconosciuta()
    {
        $cases = [
            [200, $this->subscription('https://altro.example.it/esiti'), 0, 'Sottoscrizione presente'],
            [404, 'suppliercode not found', 0, 'Nessuna sottoscrizione presente'],   // confermata da Cint (10/12/2026)
            [404, '{"message":"not found"}', 0, 'Nessuna sottoscrizione presente'],
            [200, '{}', 0, 'Nessuna sottoscrizione presente'],
            [200, 'null', 0, 'Nessuna sottoscrizione presente'],
            [200, '', 1, 'non riconosciuta'],
            [200, 'OK', 1, 'non riconosciuta'],
            [200, '<html>login</html>', 1, 'non riconosciuta'],
            [200, '{"message":"inatteso"}', 1, 'non riconosciuta'],
            [401, '{}', 1, 'non riconosciuta'],
            [500, '', 1, 'non riconosciuta'],
        ];
        foreach ($cases as $n => list($status, $body, $expected, $text)) {
            $this->fake([[$status, $body]]);
            list($code, $out) = $this->runCommand('show');
            $this->assertSame($expected, $code, "caso $n: $out");
            $this->assertStringContainsString($text, $out, "caso $n");
            $this->assertStringNotContainsString('CHIAVE-API-TEST', $out);
            $this->assertSame(['GET ' . self::SUB_URL], $this->calls);
        }
        $this->fake(['down']);
        $this->assertSame(1, $this->runCommand('show')[0]);
    }

    public function test_show_mostra_il_filtro_come_ricevuto_e_non_tocca_le_cache()
    {
        $key = $this->makeEcKey();
        $this->fake([[200, $this->subscription(self::CALLBACK, '[{}]', ',"k":' . json_encode($key['public_pem']))]]);
        list(, $out) = $this->runCommand('show');
        $this->assertStringContainsString('{}', $out);
        $this->assertStringContainsString('riconosciute nella risposta: 1', $out);
        $this->assertSame([], (new RespondentOutcomeKeyRing())->summary());
        $this->assertSame([], (new WebhookKeyRing())->summary());
    }

    public function test_create_richiede_confirm_senza_alcuna_chiamata()
    {
        list($code, $out) = $this->runCommand('create');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--confirm', $out);
        $this->assertSame([], $this->calls);
    }

    public function test_create_solo_se_assente_con_rilettura()
    {
        foreach ([[404, ''], [200, '{}'], [200, '[]'], [200, 'null']] as $absent) {
            $this->fake([$absent, [200, 'OK'], [200, $this->subscription()]]);
            list($code, $out) = $this->runCommand('create', true);
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('creata e verificata', $out);
            $this->assertStringContainsString('Senza chiave pubblica', $out, 'chiave assente segnalata');
            $this->assertSame(['GET ' . self::SUB_URL, 'POST ' . self::SUB_URL, 'GET ' . self::SUB_URL], $this->calls);
            $this->assertSame(['callback' => self::CALLBACK, 'outcomes' => [[]]], json_decode($this->post->body(), true));
            $this->assertStringContainsString('"outcomes":[{}]', $this->post->body(), 'filtro inviato come oggetto vuoto');
            $this->assertSame(['CHIAVE-API-TEST'], $this->post->header('Authorization'));
            $this->assertStringNotContainsString('CHIAVE-API-TEST', $out);
        }
    }

    public function test_create_non_sostituisce_una_sottoscrizione_esistente()
    {
        foreach ([
            $this->subscription('https://legacy.example.it/esiti'),
            $this->subscription(self::CALLBACK, '[{"client_status":{"in":[11,26,28]}}]'),
            $this->subscription(self::CALLBACK, '[]'),
            '{"callback":"' . self::CALLBACK . '"}',
        ] as $existing) {
            $this->fake([[200, $existing]]);
            list($code, $out) = $this->runCommand('create', true);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('NON viene sostituita', $out);
            $this->assertStringContainsString(json_decode($existing)->callback, $out, 'sottoscrizione esistente mostrata');
            $this->assertSame(['GET ' . self::SUB_URL], $this->calls, 'nessuna POST');
        }

        // identica a quella richiesta: gia' attiva, nessuna POST
        $this->fake([[200, $this->subscription()]]);
        list($code, $out) = $this->runCommand('create', true);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('già attiva', $out);
        $this->assertSame(['GET ' . self::SUB_URL], $this->calls);
    }

    public function test_create_si_ferma_se_la_lettura_non_e_certa()
    {
        foreach ([[200, ''], [200, 'OK'], [200, '{"message":"x"}'], [204, ''], [401, '{}'], [403, ''], [429, ''], [500, ''], [503, 'null'], 'down'] as $n => $answer) {
            $this->fake([$answer]);
            list($code, $out) = $this->runCommand('create', true);
            $this->assertSame(1, $code, "caso $n");
            $this->assertStringContainsString('essuna POST inviata', $out, "caso $n");
            $this->assertSame(['GET ' . self::SUB_URL], $this->calls, "caso $n");
        }
    }

    public function test_create_con_post_rifiutata_incerta_o_non_confermata()
    {
        $cases = [
            [[[404, ''], [400, '{"error":"v09"}']], 'non ha accettato', 2],
            [[[404, ''], 'down'], 'potrebbe essere stata creata', 2],
            [[[404, ''], [200, 'OK'], [404, '']], 'la rilettura non conferma', 3],
            [[[404, ''], [200, 'OK'], [200, $this->subscription('https://altro.example.it/x')]], 'la rilettura non conferma', 3],
            [[[404, ''], [200, 'OK'], 'down'], 'la rilettura non conferma', 3],
        ];
        foreach ($cases as $n => list($responses, $text, $count)) {
            $this->fake($responses);
            list($code, $out) = $this->runCommand('create', true);
            $this->assertSame(1, $code, "caso $n");
            $this->assertStringContainsString($text, $out, "caso $n");
            $this->assertCount($count, $this->calls, "caso $n: nessun nuovo tentativo");
        }
    }

    public function test_indirizzi_non_ammessi_rifiutati_senza_chiamate()
    {
        foreach ([
            '',
            'http://stats.primisoft.com/cms_tr/webhook_outcomes.php',
            'https://stats.primisoft.com/cms_tr/webhook.php',
            'https://stats.primisoft.com/cmsNew/public/webhook_outcomes.php',
            'https://altro.example.it/api/cint-exchange/webhook_outcomes.php',
            'https://u:p@stats.primisoft.com/cms_tr/webhook_outcomes.php',
            self::CALLBACK . '?chiave=1',
        ] as $url) {
            config(['cint_exchange.respondent_outcomes.callback_url' => $url]);
            $this->assertSame(1, $this->runCommand('payload')[0], $url);
            $this->assertSame(1, $this->runCommand('create', true)[0], $url);
        }
        $this->assertSame([], $this->calls);
    }

    public function test_configurazione_incompleta_e_azioni_non_previste()
    {
        foreach (['delete', 'replace', 'keys'] as $action) {
            $this->assertSame(1, $this->runCommand($action, true)[0]);
        }
        foreach (['api_key' => 'CINT_EXCHANGE_API_KEY', 'supplier_code' => 'CINT_EXCHANGE_SUPPLIER_CODE'] as $key => $name) {
            $old = config('cint_exchange.' . $key);
            config(['cint_exchange.' . $key => '']);
            list($code, $out) = $this->runCommand('show');
            $this->assertSame(1, $code);
            $this->assertStringContainsString($name, $out);
            config(['cint_exchange.' . $key => $old]);
        }
        $this->assertSame([], $this->calls);
    }
}
