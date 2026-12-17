<?php

namespace Tests\Unit;

use App\Services\CintExchange\CintEntryLinkSigner;
use Tests\TestCase;

/**
 * Firma degli Entry Link Cint (HMAC-SHA1, Base64 URL-safe senza padding, hash come ultimo parametro).
 *
 * Chiavi fittizie. I valori attesi NON sono calcolati con PHP: sono stati ottenuti il 17/12/2026
 * con due strumenti indipendenti, System.Security.Cryptography.HMACSHA1 di .NET e
 * `openssl dgst -sha1 -mac HMAC`, entrambi seguiti da Base64 con + -> -, / -> _ e = rimosso.
 * Il primo vettore e' anche quello pubblicato di HMAC-SHA1 (key / "The quick brown fox...",
 * de7c9b85b8b78aa6bc8a7a36f70a90701c9db4d9).
 */
class CintEntryLinkSignerTest extends TestCase
{
    const KEY = 'chiave-di-prova';
    const SID = '11111111-aaaa-4bbb-8ccc-222222222222';
    const BASE = 'https://www.samplicio.us/s/default.aspx?SID=11111111-aaaa-4bbb-8ccc-222222222222';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cint_exchange.hash_key' => self::KEY]);
    }

    private function signer(string $key = self::KEY): CintEntryLinkSigner
    {
        return new CintEntryLinkSigner($key);
    }

    /*
    |--------------------------------------------------------------------------
    | Vettori verificati indipendentemente
    |--------------------------------------------------------------------------
    */

    public function test_vettore_pubblicato_hmac_sha1()
    {
        $this->assertSame('3nybhbi3iqa8ino29wqQcBydtNk', $this->signer('key')->hash('The quick brown fox jumps over the lazy dog'));
    }

    public function test_url_con_e_commerciale_finale()
    {
        $url = self::BASE . '&PID=abc123&MID=987&';

        $this->assertSame($url . 'hash=B6MlY1e_0_xdSdzZjhNhvPUw7Po', $this->signer('FAKE-HASH-KEY-456')->sign($url));
    }

    public function test_e_commerciale_finale_aggiunta_e_inclusa_nella_firma()
    {
        $signed = $this->signer()->sign(self::BASE . '&PID=XyZ');

        $this->assertSame(self::BASE . '&PID=XyZ&hash=rOEUV3VhWV8123DK0acXJJaKhKo', $signed);
        // stesso URL firmato SENZA &: firma diversa, quella che non va usata
        $this->assertSame('OS4aCam8GzEX9wDgypnesL_dRkY', $this->signer()->hash(self::BASE . '&PID=XyZ'));
        $this->assertStringNotContainsString('OS4aCam8GzEX9wDgypnesL_dRkY', $signed);
    }

    public function test_url_e_chiave_utf8()
    {
        $key = "k\u{20AC}y-\u{F9}tf8";
        $url = self::BASE . "&citt\u{E0}=Forl\u{EC}&";

        $this->assertSame($url . 'hash=GQfkkrxdUgJ3mUq3IjGyZRv7yXM', $this->signer($key)->sign($url));
    }

    /*
    |--------------------------------------------------------------------------
    | Forma del risultato
    |--------------------------------------------------------------------------
    */

    public function test_hash_ultimo_parametro_url_safe_senza_padding()
    {
        $signed = $this->signer()->sign(self::BASE . '&PID=XyZ&MID=1');
        parse_str(parse_url($signed, PHP_URL_QUERY), $params);

        $this->assertSame(['SID', 'PID', 'MID', 'hash'], array_keys($params));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{27}$/', $params['hash']);
        $this->assertSame(CintEntryLinkSigner::HASH_LENGTH, strlen($params['hash']));
        $this->assertStringEndsWith('&hash=' . $params['hash'], $signed);
    }

    public function test_url_safe_su_molte_firme()
    {
        $signer = $this->signer();
        for ($i = 0; $i < 300; $i++) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{27}$/', $signer->hash('m' . $i));
        }
    }

    public function test_deterministica_e_dipendente_da_chiave_e_url()
    {
        $url = self::BASE . '&PID=XyZ&';

        $this->assertSame($this->signer()->sign($url), $this->signer()->sign($url));
        $this->assertNotSame($this->signer()->sign($url), $this->signer('altra-chiave')->sign($url));
        $this->assertNotSame($this->signer()->sign($url), $this->signer()->sign(self::BASE . '&PID=XyA&'));
    }

    public function test_chiave_dalla_configurazione_laravel()
    {
        $url = self::BASE . '&PID=XyZ';

        $this->assertSame($this->signer()->sign($url), (new CintEntryLinkSigner())->sign($url));
        $this->assertStringEndsWith('hash=rOEUV3VhWV8123DK0acXJJaKhKo', (new CintEntryLinkSigner())->sign($url));
    }

    /*
    |--------------------------------------------------------------------------
    | Rifiuti
    |--------------------------------------------------------------------------
    */

    public function test_chiave_mancante()
    {
        foreach ([null, '', '   '] as $value) {
            config(['cint_exchange.hash_key' => $value]);
            try {
                new CintEntryLinkSigner();
                $this->fail('chiave accettata: ' . var_export($value, true));
            } catch (\RuntimeException $e) {
                $this->assertSame('Hash Key Cint non configurata (CINT_EXCHANGE_HASH_KEY).', $e->getMessage());
            }
        }

        $this->expectException(\RuntimeException::class);
        new CintEntryLinkSigner('');
    }

    public function test_url_non_validi()
    {
        $cases = [
            'vuoto'                 => '',
            'relativo'              => '/s/default.aspx?SID=' . self::SID,
            'http'                  => 'http://www.samplicio.us/s/default.aspx?SID=' . self::SID,
            'schema diverso'        => 'ftp://www.samplicio.us/s/default.aspx?SID=' . self::SID,
            'senza parametri'       => 'https://www.samplicio.us/s/default.aspx',
            'solo ?'                => 'https://www.samplicio.us/s/default.aspx?',
            'solo &'                => 'https://www.samplicio.us/s/default.aspx?&',
            'parametro vuoto'       => self::BASE . '&&PID=1',
            'doppia & finale'       => self::BASE . '&&',
            'nome vuoto'            => self::BASE . '&=1',
            'frammento'             => self::BASE . '&PID=1#x',
            'spazio'                => self::BASE . '&PID=a b',
            'a capo finale'         => self::BASE . "&PID=1\n",
            'tab'                   => self::BASE . "&PID=1\t",
            'carattere di controllo' => self::BASE . "&PID=1\x00",
            'spazio Unicode'        => self::BASE . "&PID=1\u{00A0}",
            'UTF-8 non valido'      => self::BASE . "&PID=\xC3\x28",
            'credenziali'           => 'https://user:pw@www.samplicio.us/s/default.aspx?SID=' . self::SID,
            'senza host'            => 'https:///s/default.aspx?SID=' . self::SID,
        ];
        foreach ($cases as $case => $url) {
            try {
                $this->signer()->sign($url);
                $this->fail("accettato: $case");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('URL non valido', $e->getMessage(), $case);
            }
        }
    }

    public function test_url_gia_firmati()
    {
        $cases = [
            self::BASE . '&PID=1&hash=abc',
            self::BASE . '&hash=abc&PID=1',
            self::BASE . '&HASH=abc&',
            self::BASE . '&%68ash=abc',
            'https://www.samplicio.us/s/default.aspx?hash=abc&SID=' . self::SID,
            self::BASE . '&hash',
            $this->signer()->sign(self::BASE . '&PID=1'),
        ];
        foreach ($cases as $url) {
            try {
                $this->signer()->sign($url);
                $this->fail("accettato: $url");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('URL gia\' firmato: contiene il parametro hash.', $e->getMessage());
            }
        }

        // parametri che contengono "hash" nel nome o nel valore non sono una firma
        $this->assertStringEndsWith('&hash=' . $this->signer()->hash(self::BASE . '&hashtag=hash&'), $this->signer()->sign(self::BASE . '&hashtag=hash'));
    }

    public function test_url_troppo_lunghi()
    {
        $prefix = self::BASE . '&PID=';
        // URL firmato = URL + '&' + 'hash=' + 27 caratteri
        $fits = CintEntryLinkSigner::MAX_URL_LENGTH - 1 - 5 - CintEntryLinkSigner::HASH_LENGTH;
        $url = $prefix . str_repeat('a', $fits - strlen($prefix));

        $signed = $this->signer()->sign($url);
        $this->assertSame(CintEntryLinkSigner::MAX_URL_LENGTH, strlen($signed));

        foreach ([$url . 'a', $prefix . str_repeat('a', CintEntryLinkSigner::MAX_URL_LENGTH)] as $tooLong) {
            try {
                $this->signer()->sign($tooLong);
                $this->fail('URL troppo lungo accettato (' . strlen($tooLong) . ')');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('URL troppo lungo', $e->getMessage());
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Nessuna esposizione della chiave
    |--------------------------------------------------------------------------
    */

    public function test_chiave_assente_da_eccezioni_e_stack_trace()
    {
        $key = 'CHIAVE-SEGRETA-XYZ';
        $signer = $this->signer($key);
        $bad = ['http://x.example.com/?a=1', self::BASE . '&hash=1', self::BASE . '&PID=' . str_repeat('a', 3000), self::BASE . ' '];

        foreach ($bad as $url) {
            try {
                $signer->sign($url);
                $this->fail('accettato');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringNotContainsString($key, $e->getMessage());
                $this->assertStringNotContainsString($key, $e->getTraceAsString());
                $this->assertStringNotContainsString($key, print_r($e->getTrace(), true));
                // nemmeno l'URL, che puo' contenere dati dell'iscritto
                $this->assertStringNotContainsString('PID=', $e->getMessage());
            }
        }
    }

    public function test_chiave_nascosta_nei_dump()
    {
        $signer = $this->signer('CHIAVE-SEGRETA-XYZ');

        ob_start();
        var_dump($signer);
        $dump = ob_get_clean();

        $this->assertStringNotContainsString('CHIAVE-SEGRETA-XYZ', $dump);
        $this->assertStringNotContainsString('CHIAVE-SEGRETA-XYZ', print_r($signer, true));
        $this->assertStringContainsString('***', $dump);
    }
}
