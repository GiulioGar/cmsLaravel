<?php

namespace Tests\Unit;

use App\Services\CintExchange\CintEntryLinkSigner;
use App\Services\CintExchange\CintManualCreditService;
use App\Services\CintExchange\CintRedirectVerifier;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Riferimento indipendente per la firma SHA-1: esempi ufficiali pubblici di Cint, letti il 29/12/2026 su
 * https://help.cint.com/docs/fr/sha-1-hashing (chiave d'esempio pubblicata da Cint, non e' una chiave reale).
 *
 * Tutti i valori attesi sono letterali: quelli ufficiali copiati dalla pagina e ricontrollati con
 * `openssl dgst -sha1 -hmac`, quello del nostro redirect calcolato solo con openssl. Nessuno e' prodotto
 * dal codice sotto test.
 */
class CintSha1OfficialExampleTest extends TestCase
{
    const KEY = 'ZZ6VkORqV25iSWOVb5cwZ03zpns';

    /** Sezione "Generazione" (Entry Link). */
    const ENTRY_URL = 'https://www.samplicio.us/s/default.aspx?SID=12345dca-a691-4496-a2fa-12345b99ec29&PID=1234&';
    const ENTRY_HASH = 'AkcqWn69FGzQQNT0IMAC8ZAiLs0';

    /** Sezione "Verifica" (redirect di ritorno al fornitore). */
    const RETURN_URL = 'https://www.abc.com/ex.aspx?abc=def&vid=123&';
    const RETURN_SIGNATURE = 'dYQuf4tCr1l07nDRpzO+PLSBNTQ=';
    const RETURN_HASH = 'dYQuf4tCr1l07nDRpzO-PLSBNTQ';

    /** Redirect Millebytes fittizio, firmato con openssl: t4fPW9sbU1l71+ahX2g/FEt0dho= (contiene sia + sia /). */
    const OUR_URL = 'https://cint.millebytes.com/complete_it.php?pid=MB1_e0636f465f805e304221fee1f19d4fbf837969790847789c0adc10df67857b6e&mid=CX1_28&survey_id=86470326&marketplace_status=3&client_status=10&';
    const OUR_HASH = 't4fPW9sbU1l71-ahX2g_FEt0dho';
    /** Stesso URL firmato senza la & finale: iVVvX6gzpxrtXLbYSDdlDTif2Rk= */
    const OUR_HASH_WITHOUT_AMP = 'iVVvX6gzpxrtXLbYSDdlDTif2Rk';

    private function signer(): CintEntryLinkSigner
    {
        return new CintEntryLinkSigner(self::KEY);
    }

    private function verify(string $url): array
    {
        Log::spy();

        return (new CintRedirectVerifier($this->signer()))->verify($url);
    }

    public function test_entry_link_ufficiale()
    {
        $expected = self::ENTRY_URL . 'hash=' . self::ENTRY_HASH;

        $this->assertSame($expected, $this->signer()->sign(self::ENTRY_URL));
        $this->assertSame($expected, $this->signer()->sign(rtrim(self::ENTRY_URL, '&')), '& finale aggiunta');
    }

    public function test_redirect_ufficiale()
    {
        $this->assertSame(self::RETURN_HASH, $this->signer()->hash(self::RETURN_URL));
        $this->assertSame(self::RETURN_HASH, strtr(self::RETURN_SIGNATURE, ['+' => '-', '/' => '_', '=' => '']), 'sostituzioni documentate');
        $this->assertNotSame(self::RETURN_HASH, $this->signer()->hash(rtrim(self::RETURN_URL, '&')), 'la & e\' parte del messaggio');

        // il verificatore accetta solo i nostri endpoint, anche con una firma ufficiale corretta
        $r = $this->verify(self::RETURN_URL . 'hash=' . self::RETURN_HASH);
        $this->assertSame(CintRedirectVerifier::R_ENDPOINT, $r['reason']);
    }

    public function test_verificatore_accetta_lo_schema_ufficiale_su_un_nostro_redirect()
    {
        $r = $this->verify(self::OUR_URL . 'hash=' . self::OUR_HASH);

        $this->assertTrue($r['ok'], (string) $r['reason']);
        $this->assertSame('28', $r['data']['invite_id']);
        $this->assertSame('86470326', $r['data']['survey_id']);
    }

    public function test_verificatore_rifiuta_varianti_della_firma()
    {
        $cases = [
            'senza la & nel messaggio' => [self::OUR_HASH_WITHOUT_AMP, CintRedirectVerifier::R_SIGNATURE_INVALID],
            'firma di un altro URL'    => [self::RETURN_HASH, CintRedirectVerifier::R_SIGNATURE_INVALID],
            'Base64 non URL-safe'      => ['t4fPW9sbU1l71+ahX2g/FEt0dho', CintRedirectVerifier::R_SIGNATURE_MALFORMED],
            'con padding'              => [self::OUR_HASH . '=', CintRedirectVerifier::R_SIGNATURE_MALFORMED],
        ];
        foreach ($cases as $case => list($hash, $reason)) {
            $r = $this->verify(self::OUR_URL . 'hash=' . $hash);
            $this->assertFalse($r['ok'], $case);
            $this->assertSame($reason, $r['reason'], $case);
        }

        $tampered = str_replace('client_status=10', 'client_status=11', self::OUR_URL);
        $this->assertSame(CintRedirectVerifier::R_SIGNATURE_INVALID, $this->verify($tampered . 'hash=' . self::OUR_HASH)['reason']);
    }

    /** L'esempio ufficiale non basta ad aprire i blocchi: serve il collaudo di un redirect effettivo. */
    public function test_accrediti_e_accesso_reale_restano_disattivati()
    {
        $this->assertFalse(CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED);
        $this->assertFalse(CintManualCreditService::ENABLED);
        $this->assertFalse($this->verify(self::OUR_URL . 'hash=' . self::OUR_HASH)['signature_scheme_confirmed']);
    }
}
