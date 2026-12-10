<?php

namespace Tests\Unit;

use App\Services\CintExchange\WebhookKeyRing;
use App\Services\CintExchange\WebhookSignatureVerifier;
use Tests\CintExchangeSigning;
use Tests\TestCase;

/** Verifica X-Lucid-Signature con chiavi ECDSA generate nei test. */
class CintExchangeWebhookSignatureTest extends TestCase
{
    use CintExchangeSigning;

    const NOW = 1765370000;
    const KEY_ID = '6ffbb59a-1111-2222-3333-444455556666';
    const OLD_KEY_ID = 'e21612ec-aaaa-bbbb-cccc-ddddeeeeffff';

    private $key;
    private $body = '{"survey_id":12345678,"survey_name":"Café test","revenue_per_interview":{"value":1.35}}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = $this->makeEcKey();
    }

    private function verifier(array $keys, int $tolerance = 900, int $skew = 60): WebhookSignatureVerifier
    {
        return new WebhookSignatureVerifier(new WebhookKeyRing($keys), $tolerance, $skew);
    }

    private function ring(): array
    {
        return [['id' => self::KEY_ID, 'public_key' => $this->key['public_pem']]];
    }

    public function test_firma_valida_con_id_chiave_di_8_caratteri()
    {
        $sig = $this->signLucid($this->body, self::NOW, $this->key['private']);
        $r = $this->verifier($this->ring())->verify($this->lucidHeader(self::NOW, ['6ffbb59a' => $sig]), $this->body, self::NOW);

        $this->assertTrue($r['ok']);
        $this->assertSame(self::KEY_ID, $r['key_id']);
        $this->assertSame('v1', $r['version']);
        $this->assertSame(self::NOW, $r['timestamp']);
    }

    public function test_id_chiave_di_7_caratteri_come_esempio_documentazione()
    {
        $sig = $this->signLucid($this->body, self::NOW, $this->key['private']);
        $r = $this->verifier($this->ring())->verify($this->lucidHeader(self::NOW, ['6ffbb59' => $sig]), $this->body, self::NOW);

        $this->assertTrue($r['ok']);
    }

    public function test_chiave_pubblica_in_der_base64()
    {
        $sig = $this->signLucid($this->body, self::NOW, $this->key['private']);
        $ring = [['id' => self::KEY_ID, 'public_key' => $this->key['public_der_b64']]];

        $this->assertTrue($this->verifier($ring)->verify($this->lucidHeader(self::NOW, ['6ffbb59a' => $sig]), $this->body, self::NOW)['ok']);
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
    }

    public function test_body_alterato_anche_di_un_solo_spazio()
    {
        $sig = $this->signLucid($this->body, self::NOW, $this->key['private']);
        $header = $this->lucidHeader(self::NOW, ['6ffbb59a' => $sig]);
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

        $foreign = $this->signLucid($this->body, self::NOW, $other['private']);
        $this->assertSame('invalid_signature', $v->verify($this->lucidHeader(self::NOW, ['6ffbb59a' => $foreign]), $this->body, self::NOW)['reason']);
        $this->assertSame('invalid_signature', $v->verify($this->lucidHeader(self::NOW, ['6ffbb59a' => '!!!non-base64!!!']), $this->body, self::NOW)['reason']);
    }

    public function test_chiave_sconosciuta_o_id_troppo_corto()
    {
        $sig = $this->signLucid($this->body, self::NOW, $this->key['private']);
        $v = $this->verifier($this->ring());

        $this->assertSame('unknown_key', $v->verify($this->lucidHeader(self::NOW, ['abcdef12' => $sig]), $this->body, self::NOW)['reason']);
        $this->assertSame('unknown_key', $v->verify($this->lucidHeader(self::NOW, ['6ff' => $sig]), $this->body, self::NOW)['reason']);
    }

    public function test_nessuna_chiave_pubblica_configurata_rifiuta()
    {
        $sig = $this->signLucid($this->body, self::NOW, $this->key['private']);
        $r = $this->verifier([])->verify($this->lucidHeader(self::NOW, ['6ffbb59a' => $sig]), $this->body, self::NOW);

        $this->assertFalse($r['ok']);
        $this->assertSame('no_public_keys', $r['reason']);
    }

    public function test_chiave_configurata_non_valida_e_ignorata()
    {
        $sig = $this->signLucid($this->body, self::NOW, $this->key['private']);
        $ring = [['id' => self::KEY_ID, 'public_key' => 'non-e-una-chiave']];

        $this->assertSame('unknown_key', $this->verifier($ring)->verify($this->lucidHeader(self::NOW, ['6ffbb59a' => $sig]), $this->body, self::NOW)['reason']);
    }

    public function test_timestamp_scaduto_e_nel_futuro()
    {
        $v = $this->verifier($this->ring(), 900, 60);

        $old = self::NOW - 901;
        $r = $v->verify($this->lucidHeader($old, ['6ffbb59a' => $this->signLucid($this->body, $old, $this->key['private'])]), $this->body, self::NOW);
        $this->assertSame('timestamp_expired', $r['reason']);

        $future = self::NOW + 61;
        $r = $v->verify($this->lucidHeader($future, ['6ffbb59a' => $this->signLucid($this->body, $future, $this->key['private'])]), $this->body, self::NOW);
        $this->assertSame('timestamp_in_future', $r['reason']);

        // dentro la finestra (retry dopo 14 minuti) => valida
        $retry = self::NOW - 840;
        $r = $v->verify($this->lucidHeader($retry, ['6ffbb59a' => $this->signLucid($this->body, $retry, $this->key['private'])]), $this->body, self::NOW);
        $this->assertTrue($r['ok']);
    }

    public function test_rotazione_chiave_vecchia_non_piu_configurata_nuova_valida()
    {
        $old = $this->makeEcKey();
        $header = $this->lucidHeader(self::NOW, [
            'e21612ec' => $this->signLucid($this->body, self::NOW, $old['private']),
            '6ffbb59a' => $this->signLucid($this->body, self::NOW, $this->key['private']),
        ]);

        $r = $this->verifier($this->ring())->verify($header, $this->body, self::NOW);
        $this->assertTrue($r['ok']);
        $this->assertSame(2, $r['signature_count']);
        $this->assertSame(self::KEY_ID, $r['key_id']);
    }

    public function test_rotazione_solo_chiave_vecchia_ancora_configurata()
    {
        $new = $this->makeEcKey();
        $header = $this->lucidHeader(self::NOW, [
            'e21612ec' => $this->signLucid($this->body, self::NOW, $this->key['private']),
            '6ffbb59a' => $this->signLucid($this->body, self::NOW, $new['private']),
        ]);
        $ring = [['id' => self::OLD_KEY_ID, 'public_key' => $this->key['public_pem']]];

        $r = $this->verifier($ring)->verify($header, $this->body, self::NOW);
        $this->assertTrue($r['ok']);
        $this->assertSame(self::OLD_KEY_ID, $r['key_id']);
    }

    public function test_versione_schema_sconosciuta_ignorata()
    {
        $sig = $this->signLucid($this->body, self::NOW, $this->key['private']);
        $header = 't:' . self::NOW . ',v2:6ffbb59a:' . $sig;

        $this->assertSame('unknown_key', $this->verifier($this->ring())->verify($header, $this->body, self::NOW)['reason']);
    }
}
