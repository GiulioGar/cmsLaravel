<?php

namespace Tests\Unit;

use App\Services\CintExchange\CintEntryLinkSigner;
use App\Services\CintExchange\CintInviteIdentity;
use App\Services\CintExchange\CintRedirectVerifier;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Verifica dei redirect Cint di ritorno. Chiavi, PID, MID e survey fittizi; nessun database, nessuna API.
 * Lo schema di firma e' quello documentato da Cint: la corrispondenza con gli esempi ufficiali e' verificata in
 * CintSha1OfficialExampleTest. Qui si controlla che sia applicato in modo rigoroso e che resti dichiarato non
 * confermato fino al collaudo di un redirect reale.
 * Il vettore di riferimento e' stato calcolato con .NET HMACSHA1 (17/12/2026); gli altri URL sono firmati
 * con CintEntryLinkSigner, gia' verificato indipendentemente in CintEntryLinkSignerTest.
 */
class CintRedirectVerifierTest extends TestCase
{
    const HASH_KEY = 'FAKE-HASH-KEY-456';
    const PID_KEY = 'pid-key-di-prova-0123456789abcdef';
    const PID = 'MB1_e0636f465f805e304221fee1f19d4fbf837969790847789c0adc10df67857b6e';   // U12345
    const BASE = 'https://cint.millebytes.com/complete_it.php';
    const QUERY = 'pid=MB1_e0636f465f805e304221fee1f19d4fbf837969790847789c0adc10df67857b6e&mid=CX1_987654&survey_id=86470326&marketplace_status=1&client_status=2&termed_qualification_id=&rpi=0.42098&42=30';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cint_exchange.hash_key' => self::HASH_KEY, 'cint_exchange.pid_key' => self::PID_KEY]);
        Log::spy();
    }

    private function verifier(): CintRedirectVerifier
    {
        return new CintRedirectVerifier(new CintEntryLinkSigner(self::HASH_KEY));
    }

    /** Firma come lo schema documentato: URL + "&" + hash=... */
    private function signed(string $url): string
    {
        return (new CintEntryLinkSigner(self::HASH_KEY))->sign($url);
    }

    private function valid(string $endpoint = 'complete_it.php', string $query = self::QUERY): string
    {
        return $this->signed('https://cint.millebytes.com/' . $endpoint . '?' . $query);
    }

    private function assertRejected(string $url, string $reason, string $message = '')
    {
        $r = $this->verifier()->verify($url);
        $this->assertFalse($r['ok'], $message);
        $this->assertSame($reason, $r['reason'], $message);
        $this->assertNull($r['data'], $message);

        return $r;
    }

    /*
    |--------------------------------------------------------------------------
    | Redirect valido
    |--------------------------------------------------------------------------
    */

    public function test_vettore_di_riferimento()
    {
        $url = self::BASE . '?' . self::QUERY . '&hash=-E9lNjwIR8JhlO0WI3tUx6NOP1Q';
        $this->assertSame($url, $this->valid());

        $r = $this->verifier()->verify($url);

        $this->assertTrue($r['ok']);
        $this->assertNull($r['reason']);
        $this->assertSame('complete', $r['endpoint']);
        $this->assertSame([
            'pid'                => self::PID,
            'mid'                => 'CX1_987654',
            'invite_id'          => '987654',
            'survey_id'          => '86470326',
            'marketplace_status' => '1',
            'client_status'      => '2',
        ], $r['data']);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_schema_di_firma_dichiarato_non_confermato()
    {
        $this->assertFalse(CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED);
        $this->assertFalse($this->verifier()->verify($this->valid())['signature_scheme_confirmed']);
        $this->assertFalse($this->verifier()->verify(self::BASE . '?x=1')['signature_scheme_confirmed']);
    }

    public function test_tre_endpoint_ammessi()
    {
        foreach (['complete_it.php' => 'complete', 'screenout_it.php' => 'screenout', 'quotafull_it.php' => 'quotafull'] as $file => $name) {
            $r = $this->verifier()->verify($this->valid($file));
            $this->assertTrue($r['ok'], $file);
            $this->assertSame($name, $r['endpoint']);
        }
    }

    public function test_parametri_in_qualsiasi_ordine_e_maiuscole()
    {
        $query = '42=30&Client_Status=2&SURVEY_ID=86470326&MID=CX1_5&marketplace_status=3&PID=' . self::PID;
        $r = $this->verifier()->verify($this->valid('quotafull_it.php', $query));

        $this->assertTrue($r['ok']);
        $this->assertSame('5', $r['data']['invite_id']);
        $this->assertSame('3', $r['data']['marketplace_status']);
    }

    public function test_stato_meno_uno_accettato()
    {
        // client_status -1 = "Never reached client" (documentazione Cint): normale per gli esiti del pre-screener
        $query = str_replace(['marketplace_status=1', 'client_status=2'], ['marketplace_status=23', 'client_status=-1'], self::QUERY);
        $r = $this->verifier()->verify($this->valid('screenout_it.php', $query));

        $this->assertTrue($r['ok']);
        $this->assertSame('-1', $r['data']['client_status']);
        $this->assertSame('23', $r['data']['marketplace_status']);

        $query = str_replace('marketplace_status=1', 'marketplace_status=-1', self::QUERY);
        $this->assertSame('-1', $this->verifier()->verify($this->valid('complete_it.php', $query))['data']['marketplace_status']);
    }

    public function test_mid_bigint_conservato_come_stringa()
    {
        $query = str_replace('CX1_987654', 'CX1_18446744073709551615', self::QUERY);
        $r = $this->verifier()->verify($this->valid('complete_it.php', $query));

        $this->assertSame('18446744073709551615', $r['data']['invite_id']);
    }

    public function test_url_verificato_cosi_come_ricevuto()
    {
        // stessa query riordinata o con codifica diversa: la firma dell'originale non vale piu'
        $url = $this->valid();
        $hash = substr($url, -27);
        $reordered = self::BASE . '?mid=CX1_987654&pid=' . self::PID . '&survey_id=86470326&marketplace_status=1&client_status=2&termed_qualification_id=&rpi=0.42098&42=30&hash=' . $hash;
        $encoded = str_replace('rpi=0.42098', 'rpi=0%2E42098', $url);
        $encodedName = str_replace('&42=30', '&%34%32=30', $url);

        $this->assertRejected($reordered, CintRedirectVerifier::R_SIGNATURE_INVALID, 'riordinato');
        $this->assertRejected($encoded, CintRedirectVerifier::R_SIGNATURE_INVALID, 'valore ricodificato');
        $this->assertRejected($encodedName, CintRedirectVerifier::R_SIGNATURE_INVALID, 'nome ricodificato');
    }

    public function test_verifica_del_pid_rispetto_all_invito()
    {
        $r = $this->verifier()->verify($this->valid());
        $identity = new CintInviteIdentity(self::PID_KEY);

        $this->assertTrue(CintRedirectVerifier::verifyPidForUser($r, $identity, 'U12345'));
        $this->assertTrue(CintRedirectVerifier::verifyPidForUser($r, $identity, 'u12345'));
        $this->assertFalse(CintRedirectVerifier::verifyPidForUser($r, $identity, 'U99999'));
        $this->assertFalse(CintRedirectVerifier::verifyPidForUser(['ok' => false, 'data' => null], $identity, 'U12345'));
    }

    /*
    |--------------------------------------------------------------------------
    | URL manipolati
    |--------------------------------------------------------------------------
    */

    public function test_parametri_manipolati_dopo_la_firma()
    {
        $url = $this->valid();
        $cases = [
            'mid cambiato'       => str_replace('mid=CX1_987654', 'mid=CX1_987655', $url),
            'pid cambiato'       => str_replace(self::PID, 'MB1_' . str_repeat('0', 64), $url),
            'survey cambiata'    => str_replace('survey_id=86470326', 'survey_id=86470327', $url),
            'stato cambiato'     => str_replace('marketplace_status=1', 'marketplace_status=2', $url),
            'rpi gonfiato'       => str_replace('rpi=0.42098', 'rpi=9.99', $url),
            'parametro aggiunto' => str_replace('&hash=', '&extra=1&hash=', $url),
            'parametro tolto'    => str_replace('&42=30', '', $url),
            'endpoint cambiato'  => str_replace('complete_it.php', 'screenout_it.php', $url),
            'firma cambiata'     => substr($url, 0, -1) . (substr($url, -1) === 'A' ? 'B' : 'A'),
            'firma maiuscola'    => substr($url, 0, -27) . strtoupper(substr($url, -27)),
        ];
        foreach ($cases as $case => $u) {
            if ($case === 'firma maiuscola' && $u === $url) {
                continue;
            }
            $this->assertRejected($u, CintRedirectVerifier::R_SIGNATURE_INVALID, $case);
        }
    }

    public function test_firma_con_altra_chiave()
    {
        $url = (new CintEntryLinkSigner('ALTRA-CHIAVE-HASH'))->sign(self::BASE . '?' . self::QUERY);

        $this->assertRejected($url, CintRedirectVerifier::R_SIGNATURE_INVALID);
    }

    public function test_endpoint_host_e_schema_non_ammessi()
    {
        $q = '?' . self::QUERY;
        $cases = [
            'http'               => 'http://cint.millebytes.com/complete_it.php' . $q,
            'host diverso'       => 'https://cint.millebytes.com.evil.example/complete_it.php' . $q,
            'host simile'        => 'https://cintmillebytes.com/complete_it.php' . $q,
            'sottodominio'       => 'https://x.cint.millebytes.com/complete_it.php' . $q,
            'host maiuscolo'     => 'https://CINT.millebytes.com/complete_it.php' . $q,
            'porta'              => 'https://cint.millebytes.com:443/complete_it.php' . $q,
            'credenziali'        => 'https://a@cint.millebytes.com/complete_it.php' . $q,
            'altro script'       => 'https://cint.millebytes.com/complete_final.php' . $q,
            'script legacy img'  => 'https://cint.millebytes.com/images/complete_it.php' . $q,
            'path maiuscolo'     => 'https://cint.millebytes.com/Complete_it.php' . $q,
            'path traversal'     => 'https://cint.millebytes.com/x/../complete_it.php' . $q,
            'doppia barra'       => 'https://cint.millebytes.com//complete_it.php' . $q,
            'path info'          => 'https://cint.millebytes.com/complete_it.php/x' . $q,
            'path codificato'    => 'https://cint.millebytes.com/complete%5Fit.php' . $q,
        ];
        // l'endpoint si controlla prima della firma: basta una firma ben formata qualsiasi
        foreach ($cases as $case => $u) {
            $this->assertRejected($u . '&hash=' . str_repeat('A', 27), CintRedirectVerifier::R_ENDPOINT, $case);
        }
    }

    public function test_url_malformati()
    {
        $url = $this->valid();
        $cases = [
            'vuoto'          => '',
            'senza query'    => self::BASE,
            'frammento'      => $url . '#x',
            'spazio'         => str_replace('rpi=', 'rpi= ', $url),
            'a capo'         => $url . "\n",
            'tab'            => "\t" . $url,
            'NUL'            => $url . "\x00",
            'non ASCII'      => str_replace('rpi=', "rpi=\u{E0}", $url),
        ];
        foreach ($cases as $case => $u) {
            $this->assertRejected($u, CintRedirectVerifier::R_INVALID_URL, $case);
        }
        $this->assertRejected(self::BASE . '?' . str_repeat('a', 4100), CintRedirectVerifier::R_TOO_LONG);
    }

    /*
    |--------------------------------------------------------------------------
    | Firme mancanti, duplicate, fuori posto
    |--------------------------------------------------------------------------
    */

    public function test_firma_mancante()
    {
        $this->assertRejected(self::BASE . '?' . self::QUERY, CintRedirectVerifier::R_SIGNATURE_MISSING);
        $this->assertRejected(self::BASE . '?' . self::QUERY . '&', CintRedirectVerifier::R_SIGNATURE_MISSING);
        $this->assertRejected(self::BASE . '?' . self::QUERY . '&hashx=abc', CintRedirectVerifier::R_SIGNATURE_MISSING);
    }

    public function test_firma_duplicata()
    {
        $url = $this->valid();
        $hash = substr($url, -27);

        $this->assertRejected($url . '&hash=' . $hash, CintRedirectVerifier::R_SIGNATURE_DUPLICATE, 'stessa firma due volte');
        $this->assertRejected(str_replace('?pid=', '?hash=' . $hash . '&pid=', $url), CintRedirectVerifier::R_SIGNATURE_DUPLICATE, 'firma anche in testa');
        $this->assertRejected(str_replace('&42=30', '&HASH=x&42=30', $url), CintRedirectVerifier::R_SIGNATURE_DUPLICATE, 'nome maiuscolo');
        $this->assertRejected(str_replace('&42=30', '&%68ash=x&42=30', $url), CintRedirectVerifier::R_SIGNATURE_DUPLICATE, 'nome codificato');
    }

    public function test_firma_non_in_ultima_posizione()
    {
        $url = $this->valid();
        $hash = substr($url, -27);

        $this->assertRejected($url . '&x=1', CintRedirectVerifier::R_SIGNATURE_NOT_LAST);
        $this->assertRejected($url . '&', CintRedirectVerifier::R_SIGNATURE_NOT_LAST);
        $this->assertRejected(self::BASE . '?hash=' . $hash, CintRedirectVerifier::R_SIGNATURE_NOT_LAST, 'nessun parametro firmato');
    }

    public function test_firma_malformata()
    {
        $base = self::BASE . '?' . self::QUERY . '&';
        foreach (['', 'abc', str_repeat('A', 26), str_repeat('A', 28), str_repeat('A', 26) . '=', str_repeat('A', 26) . '+',
                     str_repeat('A', 24) . '%2B', null] as $value) {
            $url = $value === null ? $base . 'hash' : $base . 'hash=' . $value;
            $this->assertRejected($url, CintRedirectVerifier::R_SIGNATURE_MALFORMED, var_export($value, true));
        }
        $this->assertRejected($base . 'HASH=' . str_repeat('A', 27), CintRedirectVerifier::R_SIGNATURE_MALFORMED, 'nome maiuscolo');
    }

    /*
    |--------------------------------------------------------------------------
    | Parametri identificativi
    |--------------------------------------------------------------------------
    */

    public function test_parametri_identificativi_duplicati_anche_se_firmati()
    {
        $cases = [
            'mid doppio'          => self::QUERY . '&mid=CX1_1',
            'pid doppio'          => self::QUERY . '&PID=' . self::PID,
            'survey doppia'       => self::QUERY . '&survey_id=86470326',
            'stato doppio'        => self::QUERY . '&marketplace_status=1',
            'client doppio'       => self::QUERY . '&Client_Status=2',
            'mid codificato'      => self::QUERY . '&%6Did=CX1_1',
        ];
        foreach ($cases as $case => $query) {
            $r = $this->assertRejected($this->valid('complete_it.php', $query), CintRedirectVerifier::R_PARAM_DUPLICATE, $case);
            $this->assertNotNull($r['param'], $case);
        }
        // parametri non identificativi ripetuti (qualificazioni multiple) ammessi
        $this->assertTrue($this->verifier()->verify($this->valid('complete_it.php', self::QUERY . '&639=1&639=3'))['ok']);
    }

    public function test_parametri_identificativi_mancanti()
    {
        foreach (['pid', 'mid', 'survey_id', 'marketplace_status', 'client_status'] as $name) {
            $query = preg_replace('/(^|&)' . $name . '=[^&]*/', '', self::QUERY);
            $query = ltrim($query, '&');
            $r = $this->assertRejected($this->valid('complete_it.php', $query), CintRedirectVerifier::R_PARAM_MISSING, $name);
            $this->assertSame($name, $r['param']);
        }
        // nome senza "=": presente ma senza valore
        $query = str_replace('client_status=2', 'client_status', self::QUERY);
        $this->assertSame('client_status', $this->assertRejected($this->valid('complete_it.php', $query), CintRedirectVerifier::R_PARAM_MISSING)['param']);
    }

    public function test_parametri_identificativi_non_validi()
    {
        $cases = [
            'pid'                => ['MB1_abc', 'MB1_' . strtoupper(substr(self::PID, 4)), 'MB1_' . str_repeat('0', 63) . '%30', '[%PID%]', ''],
            'mid'                => ['CX1_0', 'CX1_01', 'CX1_18446744073709551616', 'cx1_5', '5', '[%MID%]', 'CX1_%35', ''],
            'survey_id'          => ['0', '012', 'abc', '[%RSFN%]', '1.5', '-1', ''],
            'marketplace_status' => ['', 'abc', '[%InitialStatus%]', '-2', '-0', '--1', '-01', '+1', '1234567'],
            'client_status'      => ['', '[%ClientStatus%]', 'x1', '-2', '-10', '%2D1'],
        ];
        foreach ($cases as $name => $values) {
            foreach ($values as $value) {
                $query = preg_replace('/(^|&)' . $name . '=[^&]*/', '$1' . $name . '=' . str_replace('$', '\\$', $value), self::QUERY);
                $r = $this->assertRejected($this->valid('complete_it.php', $query), CintRedirectVerifier::R_PARAM_INVALID, "$name=$value");
                $this->assertSame($name, $r['param']);
            }
        }
    }

    public function test_dati_restituiti_solo_dopo_la_verifica()
    {
        $url = str_replace('&hash=', '&hash=X', $this->valid());   // firma malformata

        $r = $this->verifier()->verify($url);

        $this->assertNull($r['data']);
        $this->assertStringNotContainsString(self::PID, json_encode($r));
        $this->assertStringNotContainsString('CX1_', json_encode($r));
    }

    /*
    |--------------------------------------------------------------------------
    | Log e chiavi
    |--------------------------------------------------------------------------
    */

    public function test_log_senza_url_identificativi_ne_firma()
    {
        $url = str_replace('mid=CX1_987654', 'mid=CX1_987655', $this->valid());
        $hash = substr($url, -27);

        $this->verifier()->verify($url);

        Log::shouldHaveReceived('warning')->once()->withArgs(function ($message, $context) use ($hash, $url) {
            $json = json_encode([$message, $context]);

            return $context === ['reason' => 'signature_invalid', 'endpoint' => 'complete', 'url_length' => strlen($url)]
                && strpos($json, 'millebytes') === false && strpos($json, 'MB1_') === false && strpos($json, 'CX1_') === false
                && strpos($json, $hash) === false && strpos($json, self::HASH_KEY) === false;
        });
    }

    public function test_hash_key_mancante()
    {
        config(['cint_exchange.hash_key' => null]);

        $this->expectException(\RuntimeException::class);
        (new CintRedirectVerifier())->verify($this->valid());
    }

    public function test_hash_key_dalla_configurazione()
    {
        $this->assertTrue((new CintRedirectVerifier())->verify($this->valid())['ok']);
    }
}
