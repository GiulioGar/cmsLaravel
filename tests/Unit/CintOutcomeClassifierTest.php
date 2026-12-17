<?php

namespace Tests\Unit;

use App\Services\CintExchange\CintEntryLinkSigner;
use App\Services\CintExchange\CintOutcomeClassifier;
use App\Services\CintExchange\CintRedirectVerifier;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Classificazione degli esiti Cint Exchange (colonna Standalone delle tabelle ufficiali, lette il 17/12/2026:
 * cint-exchange-response-codes, client-response-codes-2, collecting-data-from-redirects).
 * Nessun database, nessuna API.
 */
class CintOutcomeClassifierTest extends TestCase
{
    const PID = 'MB1_e0636f465f805e304221fee1f19d4fbf837969790847789c0adc10df67857b6e';

    private function classifier(): CintOutcomeClassifier
    {
        return new CintOutcomeClassifier();
    }

    private function assertCategory(string $category, array $r, string $message = '')
    {
        $this->assertSame($category, $r['category'], $message . ' ' . json_encode($r));
    }

    /*
    |--------------------------------------------------------------------------
    | Completa
    |--------------------------------------------------------------------------
    */

    public function test_completa_coerente()
    {
        $r = $this->classifier()->classify('complete', '3', '10');

        $this->assertCategory(CintOutcomeClassifier::COMPLETE, $r);
        $this->assertSame(2, $r['outcome']);
        $this->assertSame(CintOutcomeClassifier::OUTCOME_COMPLETE, $r['outcome']);
        $this->assertTrue($r['consistent']);
        $this->assertSame('client', $r['source']);
        $this->assertSame('success', $r['standalone']);
        $this->assertTrue($r['credit_eligible']);
    }

    public function test_accredito_da_redirect_disabilitato_finche_la_firma_non_e_confermata()
    {
        $this->assertFalse(CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED);

        $r = $this->classifier()->classify('complete', 3, 10);

        $this->assertTrue($r['credit_eligible']);
        $this->assertFalse($r['credit_authorized']);
        $this->assertSame(CintOutcomeClassifier::W_SIGNATURE_UNCONFIRMED, $r['reason']);
    }

    public function test_complete_it_da_solo_non_basta()
    {
        $cases = [
            'pre-screener term su complete'  => ['23', '-1'],
            'quality term su complete'       => ['3', '30'],
            'screenout cliente su complete'  => ['3', '20'],
            'quota piena su complete'        => ['40', '-1'],
            'in screener'                    => ['1', '-1'],
            'in client survey senza esito'   => ['3', '1'],
            'never reached client'           => ['3', '-1'],
            'adjusted to complete'           => ['3', '11'],
            'proof complete'                 => ['3', '70'],
            'errore -1'                      => ['-1', '-1'],
            'stati sconosciuti'              => ['999', '-1'],
            'completa senza survey cliente'  => ['23', '10'],
        ];
        foreach ($cases as $case => $s) {
            $r = $this->classifier()->classify('complete', $s[0], $s[1]);
            $this->assertNotSame(CintOutcomeClassifier::COMPLETE, $r['category'], $case);
            $this->assertFalse($r['credit_eligible'], $case);
            $this->assertFalse($r['credit_authorized'], $case);
        }
    }

    public function test_completa_su_endpoint_diverso_e_incoerente()
    {
        foreach (['screenout', 'quotafull'] as $endpoint) {
            $r = $this->classifier()->classify($endpoint, '3', '10');
            $this->assertCategory(CintOutcomeClassifier::UNKNOWN, $r, $endpoint);
            $this->assertSame(CintOutcomeClassifier::W_ENDPOINT_MISMATCH, $r['reason']);
            $this->assertNull($r['outcome']);
            $this->assertFalse($r['credit_eligible']);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Esiti del pre-screener (marketplace_status, client_status -1)
    |--------------------------------------------------------------------------
    */

    public function test_esiti_pre_screener()
    {
        $cases = [
            // codice => [endpoint, categoria, redirect Standalone]
            21  => ['screenout', CintOutcomeClassifier::SCREENOUT, 'failure'],
            23  => ['screenout', CintOutcomeClassifier::SCREENOUT, 'failure'],
            24  => ['screenout', CintOutcomeClassifier::SCREENOUT, 'failure'],
            126 => ['screenout', CintOutcomeClassifier::SCREENOUT, 'failure'],
            30  => ['screenout', CintOutcomeClassifier::QUALITY_TERMINATION, 'quality_termination'],
            32  => ['screenout', CintOutcomeClassifier::QUALITY_TERMINATION, 'quality_termination'],
            37  => ['screenout', CintOutcomeClassifier::QUALITY_TERMINATION, 'quality_termination'],
            134 => ['screenout', CintOutcomeClassifier::QUALITY_TERMINATION, 'default'],
            243 => ['screenout', CintOutcomeClassifier::QUALITY_TERMINATION, 'quality_termination'],
            40  => ['quotafull', CintOutcomeClassifier::QUOTA_FULL, 'over_quota'],
            41  => ['quotafull', CintOutcomeClassifier::QUOTA_FULL, 'over_quota'],
            42  => ['quotafull', CintOutcomeClassifier::QUOTA_FULL, 'over_quota'],
        ];
        foreach ($cases as $code => $c) {
            $r = $this->classifier()->classify($c[0], (string) $code, '-1');
            $this->assertCategory($c[1], $r, "marketplace $code");
            $this->assertSame($c[2], $r['standalone'], "marketplace $code");
            $this->assertSame('marketplace', $r['source']);
            $this->assertSame(CintOutcomeClassifier::OUTCOMES[$c[1]], $r['outcome']);
            $this->assertTrue($r['consistent']);
            $this->assertFalse($r['credit_eligible']);
            $this->assertNull($r['reason']);
        }
    }

    public function test_pre_screener_con_client_status_diverso_da_meno_uno_e_incoerente()
    {
        foreach (['10', '20', '1', '0'] as $cs) {
            $r = $this->classifier()->classify('screenout', '23', $cs);
            $this->assertCategory(CintOutcomeClassifier::UNKNOWN, $r, "client $cs");
            $this->assertSame(CintOutcomeClassifier::W_CLIENT_WITHOUT_SURVEY, $r['reason']);
        }
    }

    public function test_codice_meno_uno()
    {
        // marketplace -1 = Error (nessun redirect): un redirect con questo stato non e' spiegabile
        foreach (['complete', 'screenout', 'quotafull'] as $endpoint) {
            $r = $this->classifier()->classify($endpoint, '-1', '-1');
            $this->assertCategory(CintOutcomeClassifier::UNKNOWN, $r, $endpoint);
            $this->assertSame(CintOutcomeClassifier::W_NO_REDIRECT_EXPECTED, $r['reason']);
        }
        // client -1 = Never reached client: normale con un esito del pre-screener, incoerente con marketplace 3
        $this->assertCategory(CintOutcomeClassifier::SCREENOUT, $this->classifier()->classify('screenout', '23', '-1'));
        $this->assertCategory(CintOutcomeClassifier::UNKNOWN, $this->classifier()->classify('screenout', '3', '-1'));
        $this->assertSame(-1, $this->classifier()->classify('screenout', '23', -1)['client_status']);
    }

    /*
    |--------------------------------------------------------------------------
    | Esiti nella survey del cliente (marketplace_status 3)
    |--------------------------------------------------------------------------
    */

    public function test_esiti_survey_cliente()
    {
        $cases = [
            20  => ['screenout', CintOutcomeClassifier::SCREENOUT, 'failure'],
            30  => ['screenout', CintOutcomeClassifier::QUALITY_TERMINATION, 'quality_termination'],
            33  => ['screenout', CintOutcomeClassifier::QUALITY_TERMINATION, 'quality_termination'],
            34  => ['screenout', CintOutcomeClassifier::QUALITY_TERMINATION, 'quality_termination'],
            35  => ['screenout', CintOutcomeClassifier::QUALITY_TERMINATION, 'quality_termination'],
            38  => ['screenout', CintOutcomeClassifier::QUALITY_TERMINATION, 'quality_termination'],
            134 => ['screenout', CintOutcomeClassifier::QUALITY_TERMINATION, 'quality_termination'],
            335 => ['screenout', CintOutcomeClassifier::QUALITY_TERMINATION, 'quality_termination'],
            40  => ['quotafull', CintOutcomeClassifier::QUOTA_FULL, 'over_quota'],
            70  => ['complete', CintOutcomeClassifier::OTHER, 'success'],
        ];
        foreach ($cases as $code => $c) {
            $r = $this->classifier()->classify($c[0], '3', (string) $code);
            $this->assertCategory($c[1], $r, "client $code");
            $this->assertSame($c[2], $r['standalone'], "client $code");
            $this->assertSame('client', $r['source']);
            $this->assertFalse($r['credit_eligible'], "client $code");
        }
    }

    public function test_proof_complete_non_e_una_completa()
    {
        $r = $this->classifier()->classify('complete', '3', '70');

        $this->assertCategory(CintOutcomeClassifier::OTHER, $r);
        $this->assertSame(CintOutcomeClassifier::OUTCOME_OTHER, $r['outcome']);
        $this->assertFalse($r['credit_eligible']);
    }

    public function test_codici_senza_redirect_standalone_sono_incoerenti_se_arrivano_su_un_redirect()
    {
        $client = [-1, 1, 11, 26, 28, 60, 62, 66, 80, 91, 301, 302];
        foreach ($client as $code) {
            foreach (['complete', 'screenout', 'quotafull'] as $endpoint) {
                $r = $this->classifier()->classify($endpoint, '3', (string) $code);
                $this->assertCategory(CintOutcomeClassifier::UNKNOWN, $r, "client $code su $endpoint");
                $this->assertSame(CintOutcomeClassifier::W_NO_REDIRECT_EXPECTED, $r['reason'], "client $code");
            }
        }
        $marketplace = [-1, 1, 50, 98, 120, 122, 123, 124, 125, 301, 302, 303];
        foreach ($marketplace as $code) {
            $r = $this->classifier()->classify('screenout', (string) $code, '-1');
            $this->assertCategory(CintOutcomeClassifier::UNKNOWN, $r, "marketplace $code");
            $this->assertSame(CintOutcomeClassifier::W_NO_REDIRECT_EXPECTED, $r['reason'], "marketplace $code");
        }
    }

    public function test_endpoint_incoerenti()
    {
        $cases = [
            ['quotafull', '23', '-1'],   // screenout del pre-screener su quotafull
            ['complete', '40', '-1'],    // quota piena su complete
            ['screenout', '41', '-1'],   // quota piena su screenout
            ['quotafull', '3', '30'],    // quality term su quotafull
            ['complete', '3', '20'],     // term del cliente su complete
            ['screenout', '3', '40'],    // quota cliente su screenout
            ['quotafull', '3', '70'],    // proof complete fuori da Success
        ];
        foreach ($cases as $c) {
            $r = $this->classifier()->classify($c[0], $c[1], $c[2]);
            $this->assertCategory(CintOutcomeClassifier::UNKNOWN, $r, implode('/', $c));
            $this->assertSame(CintOutcomeClassifier::W_ENDPOINT_MISMATCH, $r['reason'], implode('/', $c));
            $this->assertFalse($r['credit_eligible']);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Stati sconosciuti o malformati
    |--------------------------------------------------------------------------
    */

    public function test_codici_sconosciuti()
    {
        $r = $this->classifier()->classify('screenout', '999', '-1');
        $this->assertCategory(CintOutcomeClassifier::UNKNOWN, $r);
        $this->assertSame(CintOutcomeClassifier::W_UNKNOWN_MARKETPLACE, $r['reason']);

        $r = $this->classifier()->classify('complete', '3', '12');
        $this->assertCategory(CintOutcomeClassifier::UNKNOWN, $r);
        $this->assertSame(CintOutcomeClassifier::W_UNKNOWN_CLIENT, $r['reason']);

        // 2 e 0 non sono codici documentati
        $this->assertSame(CintOutcomeClassifier::W_UNKNOWN_MARKETPLACE, $this->classifier()->classify('screenout', '2', '-1')['reason']);
        $this->assertSame(CintOutcomeClassifier::W_UNKNOWN_MARKETPLACE, $this->classifier()->classify('screenout', '0', '-1')['reason']);
    }

    public function test_valori_di_stato_non_validi()
    {
        foreach (['', '01', '-2', '-0', '+3', '3.0', ' 3', '3 ', 'abc', '[%InitialStatus%]', null, 3.0, true, '1234567'] as $bad) {
            $r = $this->classifier()->classify('complete', $bad, '10');
            $this->assertCategory(CintOutcomeClassifier::UNKNOWN, $r, var_export($bad, true));
            $this->assertSame(CintOutcomeClassifier::W_INVALID_STATUS, $r['reason'], var_export($bad, true));

            $r = $this->classifier()->classify('complete', '3', $bad);
            $this->assertSame(CintOutcomeClassifier::W_INVALID_STATUS, $r['reason'], var_export($bad, true));
        }
    }

    public function test_endpoint_sconosciuto()
    {
        foreach (['', 'success', 'complete_it.php', 'COMPLETE'] as $endpoint) {
            $r = $this->classifier()->classify($endpoint, '3', '10');
            $this->assertSame(CintOutcomeClassifier::W_UNKNOWN_ENDPOINT, $r['reason'], $endpoint);
            $this->assertFalse($r['credit_eligible']);
        }
    }

    public function test_tutte_le_combinazioni_solo_una_e_accreditabile()
    {
        $eligible = [];
        $codes = array_merge(array_keys(CintOutcomeClassifier::MARKETPLACE_CODES), [3, 0, 2, 999]);
        $clientCodes = array_merge(array_keys(CintOutcomeClassifier::CLIENT_CODES), [0, 12, 999]);
        foreach (['complete', 'screenout', 'quotafull'] as $endpoint) {
            foreach ($codes as $ms) {
                foreach ($clientCodes as $cs) {
                    $r = $this->classifier()->classify($endpoint, (string) $ms, (string) $cs);
                    if ($r['credit_eligible']) {
                        $eligible[] = "$endpoint/$ms/$cs";
                    }
                    $this->assertFalse($r['credit_authorized']);
                    if ($r['category'] === CintOutcomeClassifier::UNKNOWN) {
                        $this->assertNull($r['outcome']);
                        $this->assertFalse($r['consistent']);
                    }
                }
            }
        }
        $this->assertSame(['complete/3/10'], $eligible);
    }

    public function test_numerazione_outcome_interni()
    {
        $this->assertSame(2, CintOutcomeClassifier::OUTCOME_COMPLETE, 'gia\' usato da CintRewardService');
        $this->assertSame(\App\Services\CintExchange\CintRewardService::OUTCOME_COMPLETE, CintOutcomeClassifier::OUTCOME_COMPLETE);
        $values = array_values(CintOutcomeClassifier::OUTCOMES);
        $this->assertSame(count($values), count(array_unique($values)));
        foreach ($values as $v) {
            $this->assertGreaterThanOrEqual(1, $v);
            $this->assertLessThanOrEqual(255, $v, 'cint_exchange_invites.outcome e\' TINYINT UNSIGNED');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Integrazione con CintRedirectVerifier
    |--------------------------------------------------------------------------
    */

    private function verified(string $endpointFile, string $ms, string $cs, string $survey = '86470326'): array
    {
        Log::spy();
        $url = (new CintEntryLinkSigner('FAKE-HASH-KEY-456'))->sign('https://cint.millebytes.com/' . $endpointFile
            . '?pid=' . self::PID . '&mid=CX1_5&survey_id=' . $survey . '&marketplace_status=' . $ms . '&client_status=' . $cs);

        return (new CintRedirectVerifier(new CintEntryLinkSigner('FAKE-HASH-KEY-456')))->verify($url);
    }

    public function test_redirect_verificato_completa()
    {
        $r = $this->classifier()->classifyVerified($this->verified('complete_it.php', '3', '10'), '86470326');

        $this->assertCategory(CintOutcomeClassifier::COMPLETE, $r);
        $this->assertTrue($r['credit_eligible']);
        $this->assertFalse($r['credit_authorized']);
    }

    public function test_redirect_verificato_screenout_con_meno_uno()
    {
        $r = $this->classifier()->classifyVerified($this->verified('screenout_it.php', '23', '-1'), 86470326);

        $this->assertCategory(CintOutcomeClassifier::SCREENOUT, $r);
        $this->assertSame(-1, $r['client_status']);
    }

    public function test_survey_diversa_da_quella_dell_invito()
    {
        $r = $this->classifier()->classifyVerified($this->verified('complete_it.php', '3', '10', '86470327'), '86470326');

        $this->assertCategory(CintOutcomeClassifier::UNKNOWN, $r);
        $this->assertSame(CintOutcomeClassifier::W_SURVEY_MISMATCH, $r['reason']);
        $this->assertFalse($r['credit_eligible']);
    }

    public function test_redirect_non_verificato()
    {
        foreach ([[], ['ok' => false, 'reason' => 'signature_invalid', 'endpoint' => 'complete', 'data' => null]] as $v) {
            $r = $this->classifier()->classifyVerified($v);
            $this->assertCategory(CintOutcomeClassifier::UNKNOWN, $r);
            $this->assertSame(CintOutcomeClassifier::W_NOT_VERIFIED, $r['reason']);
        }
    }

    public function test_firma_dichiarata_confermata_non_basta_se_il_codice_dice_il_contrario()
    {
        // un risultato costruito a mano con signature_scheme_confirmed = true non autorizza nulla
        $fake = ['ok' => true, 'endpoint' => 'complete', 'signature_scheme_confirmed' => true,
            'data' => ['survey_id' => '1', 'marketplace_status' => '3', 'client_status' => '10']];

        $this->assertFalse($this->classifier()->classifyVerified($fake)['credit_authorized']);
    }
}
