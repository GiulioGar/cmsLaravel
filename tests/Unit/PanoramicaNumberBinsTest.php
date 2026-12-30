<?php

namespace Tests\Unit;

use App\Services\PanoramicaService;
use PHPUnit\Framework\TestCase;

class PanoramicaNumberBinsTest extends TestCase
{
    public function test_pochi_valori_una_colonna_ciascuno()
    {
        $this->assertSame([
            ['from' => 1, 'to' => 1, 'n' => 2],
            ['from' => 2, 'to' => 2, 'n' => 0],
            ['from' => 3, 'to' => 3, 'n' => 1],
        ], PanoramicaService::numberBins([1, 1, 3]));
        $this->assertSame([], PanoramicaService::numberBins([5]));
    }

    public function test_eta_a_fasce_tonde_senza_perdere_nessuno()
    {
        $ages = range(19, 64);
        $bins = PanoramicaService::numberBins($ages);

        $this->assertLessThanOrEqual(12, count($bins));
        $this->assertSame(count($ages), array_sum(array_column($bins, 'n')));
        $this->assertSame(['from' => 20, 'to' => 24, 'n' => 5], $bins[1]);
    }

    public function test_un_valore_assurdo_non_schiaccia_il_grafico()
    {
        $values = array_merge(array_fill(0, 200, 20), array_fill(0, 200, 30), [99999]);
        $bins = PanoramicaService::numberBins($values);

        $this->assertNull(end($bins)['to']);
        $this->assertGreaterThan(3, count($bins));
        $this->assertSame(401, array_sum(array_column($bins, 'n')));
    }
}
