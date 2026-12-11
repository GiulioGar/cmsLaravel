<?php

namespace Tests\Unit;

use App\Services\CintExchange\WebhookKeyRing;
use App\Services\CintExchange\WebhookSignatureVerifier;
use Illuminate\Support\Facades\Cache;
use Tests\CintExchangeSigning;
use Tests\TestCase;

/**
 * Verifica X-Lucid-Signature con chiavi ECDSA generate nei test.
 * Le chiavi arrivano da una finta "GET sottoscrizione" (fetcher) con campi dai nomi arbitrari:
 * la struttura reale della risposta Cint non e' documentata.
 */
class CintExchangeWebhookSignatureTest extends TestCase
{
    use CintExchangeSigning;

    const NOW = 1765370000;

    private $key;
    private $body = '{"survey_id":12345678,"survey_name":"Café test","revenue_per_interview":{"value":1.35}}';

    /** @var int chiamate alla finta GET della sottoscrizione */
    private $fetches = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // i test non scrivono mai nella cartella storage/logs reale
        config(['logging.channels.cint_exchange' => config('logging.channels.null')]);
        Cache::flush();
        $this->key = $this->makeEcKey();
        $this->fetches = 0;
    }

    /** Verifier le cui chiavi arrivano da una risposta che contiene $publicKeys. */
    private function verifier(array $publicKeys, int $tolerance = 90000, int $skew = 60): WebhookSignatureVerifier
    {
        $fetcher = function () use ($publicKeys) {
            $this->fetches++;

            return ['callback' => 'https://example.test/cb', 'campo_non_documentato' => ['valori' => $publicKeys]];
        };

        return new WebhookSignatureVerifier(new WebhookKeyRing($fetcher, 300, 90000), $tolerance, $skew);
    }

    private function ring(): array
    {
        return [$this->key['public_pem']];
    }

    private function header(int $ts, string $kid = '6ffbb59a', $privateKey = null): string
    {
        return $this->lucidHeader($ts, [$kid => $this->signLucid($this->body, $ts, $privateKey ?: $this->key['private'])]);
    }

    public function test_firma_valida_chiavi_recuperate_alla_prima_consegna()
    {
        $r = $this->verifier($this->ring())->verify($this->header(self::NOW), $this->body, self::NOW);

        $this->assertTrue($r['ok']);
        $this->assertSame('6ffbb59a', $r['key_id']);
        $this->assertSame('v1', $r['version']);
        $this->assertSame(self::NOW, $r['timestamp']);
        $this->assertSame(16, strlen($r['key_fingerprint']));
        $this->assertSame(1, $this->fetches);
    }

    public function test_chiavi_in_cache_nessuna_nuova_get()
    {
        $v = $this->verifier($this->ring());
        $v->verify($this->header(self::NOW), $this->body, self::NOW);
        $v->verify($this->header(self::NOW + 5), $this->body, self::NOW + 5);
        $this->verifier($this->ring())->verify($this->header(self::NOW + 9), $this->body, self::NOW + 9);

        $this->assertSame(1, $this->fetches);
    }

    public function test_id_chiave_dell_header_non_vincolante()
    {
        // l'ID e' solo registrato: lunghezza 7 come nell'esempio della doc, o qualunque altro valore
        foreach (['6ffbb59', 'e21612e', 'x'] as $kid) {
            $this->assertTrue($this->verifier($this->ring())->verify($this->header(self::NOW, $kid), $this->body, self::NOW)['ok'], $kid);
        }
    }

    public function test_chiave_pubblica_in_der_base64()
    {
        $this->assertTrue($this->verifier([$this->key['public_der_b64']])->verify($this->header(self::NOW), $this->body, self::NOW)['ok']);
    }

    public function test_firma_in_base64_standard_con_padding()
    {
        openssl_sign(self::NOW . '.' . $this->body, $der, $this->key['private'], OPENSSL_ALGO_SHA256);
        $r = $this->verifier($this->ring())->verify($this->lucidHeader(self::NOW, ['6ffbb59a' => base64_encode($der)]), $this->body, self::NOW);

        $this->assertTrue($r['ok']);
    }

    public function test_header_mancante_o_malformato()
    {
        $v = $this->verifier($this->ring());

        $this->assertSame('missing_signature', $v->verify(null, $this->body, self::NOW)['reason']);
        $this->assertSame('missing_signature', $v->verify('', $this->body, self::NOW)['reason']);
        $this->assertSame('malformed_signature', $v->verify('v1:6ffbb59a:abc', $this->body, self::NOW)['reason']);
        $this->assertSame('malformed_signature', $v->verify('t:' . self::NOW, $this->body, self::NOW)['reason']);
        $this->assertSame('malformed_signature', $v->verify('t:12ab,v1:6ffbb59a:abc', $this->body, self::NOW)['reason']);
        $this->assertSame('malformed_signature', $v->verify('t:1,t:2,v1:6ffbb59a:abc', $this->body, self::NOW)['reason']);
        $this->assertSame('malformed_signature', $v->verify('t:' . self::NOW . ',garbage', $this->body, self::NOW)['reason']);
        $this->assertSame(0, $this->fetches, 'header non valido: nessuna GET verso Cint');
    }

    public function test_body_alterato_anche_di_un_solo_spazio()
    {
        $header = $this->header(self::NOW);
        $v = $this->verifier($this->ring());

        $this->assertSame('invalid_signature', $v->verify($header, str_replace('1.35', '9.35', $this->body), self::NOW)['reason']);
        // JSON ricodificato (stesso contenuto, byte diversi) non deve passare
        $this->assertSame('invalid_signature', $v->verify($header, json_encode(json_decode($this->body)), self::NOW)['reason']);
        $this->assertSame('invalid_signature', $v->verify($header, $this->body . ' ', self::NOW)['reason']);
    }

    public function test_timestamp_alterato_invalida_la_firma()
    {
        $sig = $this->signLucid($this->body, self::NOW, $this->key['private']);
        $r = $this->verifier($this->ring())->verify($this->lucidHeader(self::NOW + 1, ['6ffbb59a' => $sig]), $this->body, self::NOW);

        $this->assertSame('invalid_signature', $r['reason']);
    }

    public function test_firma_di_altra_chiave_o_corrotta()
    {
        $other = $this->makeEcKey();
        $v = $this->verifier($this->ring());

        $this->assertSame('invalid_signature', $v->verify($this->header(self::NOW, '6ffbb59a', $other['private']), $this->body, self::NOW)['reason']);
        $this->assertSame('invalid_signature', $v->verify($this->lucidHeader(self::NOW, ['6ffbb59a' => '!!!non-base64!!!']), $this->body, self::NOW)['reason']);
    }

    public function test_risposta_senza_chiavi_rifiuta()
    {
        $r = $this->verifier(['non-e-una-chiave', str_repeat('A', 120)])->verify($this->header(self::NOW), $this->body, self::NOW);

        $this->assertFalse($r['ok']);
        $this->assertSame('no_public_keys', $r['reason']);
    }

    public function test_timestamp_scaduto_e_nel_futuro()
    {
        $v = $this->verifier($this->ring(), 90000, 60);

        $old = self::NOW - 90001;
        $this->assertSame('timestamp_expired', $v->verify($this->header($old), $this->body, self::NOW)['reason']);

        $future = self::NOW + 61;
        $this->assertSame('timestamp_in_future', $v->verify($this->header($future), $this->body, self::NOW)['reason']);

        // retry Cint dopo 24 ore (back-off esponenziale) con la firma originale => valido
        $retry = self::NOW - 86400;
        $this->assertTrue($v->verify($this->header($retry), $this->body, self::NOW)['ok']);
        $this->assertSame(1, $this->fetches, 'timestamp fuori finestra: nessuna GET verso Cint');
    }

    public function test_tolleranza_di_default_copre_i_retry_di_24_ore()
    {
        $this->assertGreaterThan(86400, (int) config('cint_exchange.webhook.timestamp_tolerance'));
        $this->assertGreaterThanOrEqual((int) config('cint_exchange.webhook.timestamp_tolerance'), (int) config('cint_exchange.webhook.key_retention'));
    }

    public function test_rotazione_firme_multiple_basta_una_chiave_nota()
    {
        $old = $this->makeEcKey();
        $header = $this->lucidHeader(self::NOW, [
            'e21612ec' => $this->signLucid($this->body, self::NOW, $old['private']),
            '6ffbb59a' => $this->signLucid($this->body, self::NOW, $this->key['private']),
        ]);

        $r = $this->verifier($this->ring())->verify($header, $this->body, self::NOW);
        $this->assertTrue($r['ok']);
        $this->assertSame(2, $r['signature_count']);
        $this->assertSame('6ffbb59a', $r['key_id']);
    }

    public function test_versione_schema_sconosciuta_ignorata()
    {
        $sig = $this->signLucid($this->body, self::NOW, $this->key['private']);
        $header = 't:' . self::NOW . ',v2:6ffbb59a:' . $sig;

        $this->assertSame('unsupported_version', $this->verifier($this->ring())->verify($header, $this->body, self::NOW)['reason']);
        $this->assertSame(0, $this->fetches);
    }

    public function test_firma_kms_digest_hash_singolo_accettata()
    {
        // KMS MessageType=DIGEST: il mittente calcola SHA256(t.body) e KMS firma quel digest senza
        // ri-hasharlo. Equivale a ECDSA su SHA256(testo), cioe' openssl_sign(testo, SHA256).
        $signed = self::NOW . '.' . $this->body;
        openssl_sign($signed, $der, $this->key['private'], OPENSSL_ALGO_SHA256);
        $this->assertSame(1, openssl_verify($signed, $der, $this->key['public_pem'], OPENSSL_ALGO_SHA256));

        $sig = rtrim(strtr(base64_encode($der), '+/', '-_'), '=');
        $r = $this->verifier($this->ring())->verify($this->lucidHeader(self::NOW, ['6ffbb59a' => $sig]), $this->body, self::NOW);

        $this->assertTrue($r['ok']);
    }

    public function test_doppio_hash_rifiutato_con_motivo_diagnostico()
    {
        // Firma su SHA256(SHA256(testo)): schema non conforme alla doc, mai accettato.
        $digest = hash('sha256', self::NOW . '.' . $this->body, true);
        openssl_sign($digest, $der, $this->key['private'], OPENSSL_ALGO_SHA256);
        $sig = rtrim(strtr(base64_encode($der), '+/', '-_'), '=');

        $r = $this->verifier($this->ring())->verify($this->lucidHeader(self::NOW, ['6ffbb59a' => $sig]), $this->body, self::NOW);

        $this->assertFalse($r['ok']);
        $this->assertSame('invalid_signature_double_hash', $r['reason']);
        $this->assertNull($r['key_id']);
    }
}
