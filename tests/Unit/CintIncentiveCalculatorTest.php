<?php

namespace Tests\Unit;

use App\Services\CintExchange\IncentiveCalculator;
use Tests\TestCase;

/**
 * Incentivo Cint: soglie, arrotondamento per difetto a 10, tetto, aritmetica esatta e casi non validi.
 * I cambi usati sono valori di prova, non cambi reali.
 */
class CintIncentiveCalculatorTest extends TestCase
{
    private function calc(array $override = []): IncentiveCalculator
    {
        return new IncentiveCalculator(array_replace_recursive([
            'percent' => '25', 'bytes_per_euro' => 1000, 'rounding_step' => 10,
            'min_bytes' => 100, 'max_bytes' => 1000, 'eur_rates' => ['USD' => '0.5'],
        ], $override));
    }

    public function test_calcolo_base_in_euro()
    {
        $r = $this->calc()->calculate('1.500000000', 'EUR');
        $this->assertSame(IncentiveCalculator::OK, $r['status']);
        $this->assertTrue($r['eligible']);
        $this->assertSame('1.5', $r['rpi']);
        $this->assertSame('1', $r['rate'], 'EUR: cambio sempre 1');
        $this->assertSame(1.5, $r['rpi_eur']);
        $this->assertSame(375.0, $r['bytes_raw']);
        $this->assertSame(370, $r['bytes'], '375 arrotondato per difetto a multipli di 10');
        $this->assertSame(0.37, $r['cost_eur']);
        $this->assertSame(1.13, $r['margin_eur']);
        $this->assertFalse($r['capped']);
        $this->assertNull($r['message']);
    }

    public function test_conversione_usd_con_cambio_configurato()
    {
        // RPI reale a 9 decimali; cambio di prova 0,5
        $r = $this->calc()->calculate('4.409568160', 'usd');
        $this->assertSame('USD', $r['currency']);
        $this->assertSame('0.5', $r['rate']);
        $this->assertSame(2.20478408, $r['rpi_eur']);
        $this->assertSame(551.19602, $r['bytes_raw']);
        $this->assertSame(550, $r['bytes']);
        $this->assertSame(0.55, $r['cost_eur']);
        $this->assertSame(1.654784, $r['margin_eur']);
    }

    public function test_arrotondamento_per_difetto_a_multipli_di_10()
    {
        $c = $this->calc();
        $this->assertSame(500, $c->calculate('2.0399', 'EUR')['bytes']);     // 509,975
        $this->assertSame(500, $c->calculate('2.0', 'EUR')['bytes']);        // 500 esatti
        $this->assertSame(490, $c->calculate('1.99996', 'EUR')['bytes']);    // 499,99
        $this->assertSame(110, $c->calculate('0.44', 'EUR')['bytes']);       // 110 esatti
    }

    public function test_aritmetica_esatta_senza_errori_di_virgola_mobile()
    {
        // in float 1.16 * 0.25 * 1000 = 289.99999999999997 => 280: il calcolo esatto da' 290
        $this->assertSame(290, $this->calc()->calculate('1.16', 'EUR')['bytes']);
        // 0.4 * 0.25 * 1000 = 100 esatti: idonea, non 90
        $r = $this->calc()->calculate('0.4', 'EUR');
        $this->assertSame(100, $r['bytes']);
        $this->assertTrue($r['eligible']);
        // cambio a 6 decimali: 0.123456789 * 0.810001 = 0,1000001232 € => 25,0000308 Bytes => 20
        $this->assertSame(20, $this->calc(['eur_rates' => ['USD' => '0.810001']])->calculate('0.123456789', 'USD')['bytes']);
    }

    public function test_soglia_minima_100_bytes()
    {
        $c = $this->calc();

        $at = $c->calculate('0.40', 'EUR');                // 100
        $this->assertSame(IncentiveCalculator::OK, $at['status']);
        $this->assertTrue($at['eligible']);

        $below = $c->calculate('0.399999999', 'EUR');      // 99,99999975 => 90
        $this->assertSame(IncentiveCalculator::BELOW_MINIMUM, $below['status']);
        $this->assertFalse($below['eligible']);
        $this->assertSame(90, $below['bytes'], 'i Bytes restano visibili per consultazione');
        $this->assertSame(0.31, round($below['margin_eur'], 2));
        $this->assertStringContainsString('economicamente non idonea', $below['message']);

        $justBelow = $c->calculate('0.4399', 'EUR');       // 109,975 => 100
        $this->assertTrue($justBelow['eligible']);

        $zero = $c->calculate('0', 'EUR');
        $this->assertSame(IncentiveCalculator::BELOW_MINIMUM, $zero['status']);
        $this->assertSame(0, $zero['bytes']);
    }

    public function test_tetto_massimo_1000_bytes()
    {
        $c = $this->calc();

        $at = $c->calculate('4', 'EUR');                   // 1000 esatti
        $this->assertSame(1000, $at['bytes']);
        $this->assertFalse($at['capped']);
        $this->assertNull($at['message']);

        $over = $c->calculate('4.04', 'EUR');              // 1010 => 1000
        $this->assertSame(1000, $over['bytes']);
        $this->assertTrue($over['capped']);
        $this->assertTrue($over['eligible']);
        $this->assertSame(1.0, $over['cost_eur']);
        $this->assertSame(3.04, $over['margin_eur']);
        $this->assertStringContainsString('massimo', $over['message']);

        $high = $c->calculate('25.123456789', 'EUR');
        $this->assertSame(1000, $high['bytes']);
        $this->assertSame(24.123457, $high['margin_eur'], 'ricavo residuo arrotondato a 6 decimali');
    }

    public function test_rpi_mancante_o_non_valido()
    {
        $c = $this->calc();
        foreach ([null, '', '   '] as $missing) {
            $r = $c->calculate($missing, 'EUR');
            $this->assertSame(IncentiveCalculator::MISSING_RPI, $r['status']);
            $this->assertNull($r['bytes']);
            $this->assertFalse($r['eligible']);
        }
        foreach (['abc', '-1', '1e3', '1,5', '1.1234567891', '12345678', [], true] as $invalid) {
            $r = $c->calculate($invalid, 'EUR');
            $this->assertSame(IncentiveCalculator::INVALID_RPI, $r['status'], var_export($invalid, true));
            $this->assertNull($r['bytes']);
        }
        // numeri dal JSON accettati
        $this->assertSame(620, $c->calculate(2.5, 'EUR')['bytes']);
        $this->assertSame(500, $c->calculate(2, 'EUR')['bytes']);
    }

    public function test_valuta_non_supportata_o_assente()
    {
        $c = $this->calc();
        $gbp = $c->calculate('3', 'GBP');
        $this->assertSame(IncentiveCalculator::UNSUPPORTED_CURRENCY, $gbp['status']);
        $this->assertStringContainsString('GBP', $gbp['message']);
        $this->assertNull($gbp['bytes']);

        $this->assertSame(IncentiveCalculator::UNSUPPORTED_CURRENCY, $c->calculate('3', null)['status']);
        $this->assertSame(IncentiveCalculator::UNSUPPORTED_CURRENCY, $c->calculate('3', 'US')['status']);
    }

    public function test_cambio_non_configurato_o_non_valido()
    {
        foreach ([null, ''] as $missing) {
            $r = $this->calc(['eur_rates' => ['USD' => $missing]])->calculate('3', 'USD');
            $this->assertSame(IncentiveCalculator::MISSING_RATE, $r['status']);
            $this->assertStringContainsString('non configurato', $r['message']);
            $this->assertNull($r['bytes']);
        }
        foreach (['0', 'abc', '-0.9', '0.1234567'] as $invalid) {
            $this->assertSame(IncentiveCalculator::INVALID_RATE, $this->calc(['eur_rates' => ['USD' => $invalid]])->calculate('3', 'USD')['status'], $invalid);
        }
        // EUR non richiede alcun cambio configurato
        $this->assertSame(IncentiveCalculator::OK, (new IncentiveCalculator([
            'percent' => 25, 'bytes_per_euro' => 1000, 'rounding_step' => 10, 'min_bytes' => 100, 'max_bytes' => 1000,
        ]))->calculate('2', 'EUR')['status']);
    }

    public function test_parametri_non_validi()
    {
        foreach ([['percent' => '0'], ['percent' => '150'], ['percent' => '25.123'], ['min_bytes' => 2000], ['rounding_step' => 0], ['max_bytes' => 'x']] as $bad) {
            $r = $this->calc($bad)->calculate('2', 'EUR');
            $this->assertSame(IncentiveCalculator::INVALID_CONFIG, $r['status'], json_encode($bad));
            $this->assertNull($r['bytes']);
        }
    }

    public function test_parametri_modificabili_per_la_futura_configurazione()
    {
        $c = $this->calc(['percent' => '30', 'min_bytes' => 50, 'max_bytes' => 2000, 'rounding_step' => 5]);
        $this->assertSame(['percent' => '30', 'bytes_per_euro' => 1000, 'rounding_step' => 5, 'min_bytes' => 50, 'max_bytes' => 2000], $c->params());
        $this->assertSame(1500, $c->calculate('5', 'EUR')['bytes']);
        $this->assertSame(1515, $c->calculate('5.05', 'EUR')['bytes']);
        $this->assertSame(2000, $c->calculate('10', 'EUR')['bytes']);
    }

    public function test_dal_json_del_feed()
    {
        $c = $this->calc();
        $this->assertSame(310, $c->forOpportunity(['revenue_per_interview' => ['value' => '2.500000000', 'currency_code' => 'USD']])['bytes']);
        $this->assertSame(370, $c->forOpportunity(['revenue_per_interview' => '1.5', 'currency_code' => 'EUR'])['bytes']);
        $this->assertSame(IncentiveCalculator::MISSING_RPI, $c->forOpportunity([])['status']);
        $this->assertSame(IncentiveCalculator::MISSING_RPI, $c->forOpportunity(['revenue_per_interview' => ['currency_code' => 'USD']])['status']);
    }

    public function test_configurazione_predefinita()
    {
        config([
            'cint_exchange.incentive.eur_rates' => ['USD' => null],
            'cint_exchange.settings_path' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cintx_none_' . uniqid() . '.json',
        ]);
        $c = new IncentiveCalculator();
        $this->assertSame(['percent' => '25', 'bytes_per_euro' => 1000, 'rounding_step' => 10, 'min_bytes' => 100, 'max_bytes' => 1000], $c->params());
        $this->assertSame(IncentiveCalculator::MISSING_RATE, $c->calculate('2', 'USD')['status'], 'nessun cambio USD di default');
        $this->assertSame(500, $c->calculate('2', 'EUR')['bytes']);
    }
}
