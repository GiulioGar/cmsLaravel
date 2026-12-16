<?php

namespace Tests\Unit;

use App\Services\CintExchange\IncentiveCalculator;
use App\Services\CintExchange\IncentiveSettings;
use Tests\TestCase;

/**
 * Parametri dell'incentivo salvati dal CMS: file JSON temporaneo (mai quello reale in storage/app).
 * I cambi sono valori di prova.
 */
class CintIncentiveSettingsTest extends TestCase
{
    /** @var string */
    private $dir;
    /** @var string */
    private $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cintx_settings_' . uniqid();
        $this->path = $this->dir . DIRECTORY_SEPARATOR . 'settings.json';
        config([
            'cint_exchange.settings_path' => $this->path,
            'cint_exchange.incentive' => [
                'percent' => '25', 'bytes_per_euro' => 1000, 'rounding_step' => 10,
                'min_bytes' => 100, 'max_bytes' => 1000, 'eur_rates' => ['USD' => null],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function valid(array $override = []): array
    {
        return $override + ['percent' => '30', 'usd_eur_rate' => '0,5', 'min_bytes' => '50', 'max_bytes' => '1.500'];
    }

    public function test_senza_file_usa_i_valori_di_env()
    {
        $s = new IncentiveSettings();
        $this->assertSame('25', $s->incentiveParams()['percent']);
        $this->assertNull($s->incentiveParams()['eur_rates']['USD']);
        $current = $s->current();
        $this->assertSame('env', $current['source']['percent']);
        $this->assertSame('env', $current['source']['usd_eur_rate']);
        $this->assertNull($current['updated_at']);
        $this->assertSame(IncentiveCalculator::MISSING_RATE, (new IncentiveCalculator())->calculate('2', 'USD')['status']);
    }

    public function test_salvataggio_prevale_su_env_e_vale_subito_per_il_calcolo()
    {
        $s = new IncentiveSettings();
        list($values, $errors) = $s->validate($this->valid());
        $this->assertSame([], $errors);
        $this->assertSame(['percent' => '30', 'usd_eur_rate' => '0.5', 'min_bytes' => 50, 'max_bytes' => 1500], $values);
        $s->save($values, 'mario');

        $current = (new IncentiveSettings())->current();
        $this->assertSame('30', $current['percent']);
        $this->assertSame('0.5', $current['usd_eur_rate']);
        $this->assertSame(50, $current['min_bytes']);
        $this->assertSame(1500, $current['max_bytes']);
        // la soglia non inviata viene salvata con il valore attuale (predefinito 2)
        $this->assertSame(['percent' => 'cms', 'usd_eur_rate' => 'cms', 'min_bytes' => 'cms', 'max_bytes' => 'cms', 'min_margin_per_1000' => 'cms'], $current['source']);
        $this->assertSame('2', $current['min_margin_per_1000']);
        $this->assertSame('mario', $current['updated_by']);
        $this->assertNotNull($current['updated_at']);
        $this->assertSame(1000, $current['bytes_per_euro'], 'regole fisse non modificabili');
        $this->assertSame(10, $current['rounding_step']);

        // calcolatore senza parametri espliciti: 2,5 USD x 0,5 = 1,25 EUR x 30% = 375 => 370
        $r = (new IncentiveCalculator())->calculate('2.5', 'USD');
        $this->assertSame(370, $r['bytes']);
        $this->assertSame('30', $r['percent']);
        // nuovo minimo 50: 0,20 EUR x 30% = 60 Bytes => idonea
        $this->assertTrue((new IncentiveCalculator())->calculate('0.20', 'EUR')['eligible']);

        // nessun file temporaneo o parziale lasciato
        $this->assertSame([], glob($this->dir . DIRECTORY_SEPARATOR . '*.tmp'));
        $this->assertSame('30', json_decode(file_get_contents($this->path), true)['incentive']['percent']);
    }

    public function test_validazione()
    {
        $s = new IncentiveSettings();
        $cases = [
            ['percent' => '0'] + ['field' => 'percent'],
            ['percent' => '150'] + ['field' => 'percent'],
            ['percent' => '25,123'] + ['field' => 'percent'],
            ['percent' => 'abc'] + ['field' => 'percent'],
            ['usd_eur_rate' => ''] + ['field' => 'usd_eur_rate'],
            ['usd_eur_rate' => '0'] + ['field' => 'usd_eur_rate'],
            ['usd_eur_rate' => '0,1234567'] + ['field' => 'usd_eur_rate'],
            ['usd_eur_rate' => '-1'] + ['field' => 'usd_eur_rate'],
            ['min_bytes' => '95'] + ['field' => 'min_bytes'],           // non multiplo di 10
            ['min_bytes' => '-10'] + ['field' => 'min_bytes'],
            ['max_bytes' => '0'] + ['field' => 'max_bytes'],
            ['max_bytes' => '70000'] + ['field' => 'max_bytes'],        // oltre SMALLINT UNSIGNED
            ['min_bytes' => '2000', 'max_bytes' => '1000'] + ['field' => 'max_bytes'],
        ];
        foreach ($cases as $case) {
            $field = $case['field'];
            unset($case['field']);
            list(, $errors) = $s->validate($this->valid($case));
            $this->assertArrayHasKey($field, $errors, json_encode($case));
        }

        // virgola decimale e zeri superflui normalizzati
        list($values, $errors) = $s->validate($this->valid(['percent' => '27,50', 'usd_eur_rate' => '0,920000', 'min_bytes' => '0']));
        $this->assertSame([], $errors);
        $this->assertSame('27.5', $values['percent']);
        $this->assertSame('0.92', $values['usd_eur_rate']);
        $this->assertSame(0, $values['min_bytes']);
    }

    public function test_soglia_di_rendimento_della_distribuzione()
    {
        $s = new IncentiveSettings();
        config(['cint_exchange.demand.min_margin_per_1000' => 2.0]);
        $this->assertSame(2.0, $s->minMarginPer1000(), 'predefinito 2 EUR ogni 1.000 inviti');
        $this->assertSame('env', $s->current()['source']['min_margin_per_1000']);

        foreach (['-1', 'abc', '1001', '1,234', ''] as $bad) {
            list(, $errors) = $s->validate($this->valid(['min_margin_per_1000' => $bad]));
            $this->assertArrayHasKey('min_margin_per_1000', $errors, $bad);
        }
        list($values, $errors) = $s->validate($this->valid(['min_margin_per_1000' => '1,50']));
        $this->assertSame([], $errors);
        $this->assertSame('1.5', $values['min_margin_per_1000']);
        $s->save($values, 'mario');
        $this->assertSame(1.5, (new IncentiveSettings())->minMarginPer1000());
        $this->assertSame('cms', (new IncentiveSettings())->current()['source']['min_margin_per_1000']);

        // 0 = soglia disattivata (valore valido, salvato)
        list($values) = $s->validate($this->valid(['min_margin_per_1000' => '0']));
        $s->save($values, 'mario');
        $this->assertSame(0.0, (new IncentiveSettings())->minMarginPer1000());
        $this->assertSame('0', (new IncentiveSettings())->current()['min_margin_per_1000']);

        // campo assente nell'input: resta il valore salvato
        list($values) = $s->validate($this->valid());
        $this->assertArrayNotHasKey('min_margin_per_1000', $values);
        $s->save($values, 'mario');
        $this->assertSame(0.0, (new IncentiveSettings())->minMarginPer1000());
    }

    public function test_file_illeggibile_torna_ai_valori_di_env()
    {
        @mkdir($this->dir, 0775, true);
        file_put_contents($this->path, '{non json');
        $s = new IncentiveSettings();
        $this->assertSame('25', $s->incentiveParams()['percent']);
        $this->assertSame('env', $s->current()['source']['percent']);
    }
}
