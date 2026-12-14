<?php

namespace Tests\Unit;

use App\Services\PrimisLanguagesService;
use Tests\TestCase;

class PrimisLanguagesServiceTest extends TestCase
{
    private $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'primis_locale_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') as $f) {
            unlink($f);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function touchFiles(array $names): void
    {
        foreach ($names as $n) {
            file_put_contents($this->dir . DIRECTORY_SEPARATOR . $n, "a=b\n");
        }
    }

    public function test_lists_languages_from_file_names_with_default_first()
    {
        $this->touchFiles([
            'Resources.properties', 'Resources_it.properties', 'Resources_de.properties',
            'Resources_pt_BR.properties', 'Resources_xx.properties',
            'SysMessage.class', 'Resources_it.properties.bak', 'Other_fr.properties',
        ]);

        $r = (new PrimisLanguagesService())->languages($this->dir);

        $this->assertSame('ok', $r['status']);
        $codes = array_column($r['languages'], 'code');
        $this->assertSame('en', $codes[0]);
        $this->assertTrue($r['languages'][0]['is_default']);
        $this->assertEqualsCanonicalizing(['en', 'it', 'de', 'pt_BR', 'xx'], $codes);

        $byCode = array_column($r['languages'], null, 'code');
        $this->assertSame('Italiano', $byCode['it']['name']);
        $this->assertSame('it', $byCode['it']['flag']);
        $this->assertSame('gb', $byCode['en']['flag']);
        $this->assertSame('br', $byCode['pt_BR']['flag']);
        $this->assertSame('XX', $byCode['xx']['name']);
        $this->assertNull($byCode['xx']['flag']);
        $this->assertNotNull($r['updated_at']);

        $this->assertSame('latin', $byCode['it']['script']['key']);
        $this->assertSame('latin', $byCode['pt_BR']['script']['key']);
        $this->assertNull($byCode['xx']['script']);
    }

    public function test_script_summary_counts_and_rtl()
    {
        $this->touchFiles([
            'Resources.properties', 'Resources_it.properties', 'Resources_ru.properties',
            'Resources_uk.properties', 'Resources_ar.properties', 'Resources_xx.properties',
            'Resources_kk.properties', 'Resources_uz.properties',
        ]);

        $service = new PrimisLanguagesService();
        $summary = $service->scriptSummary($service->languages($this->dir)['languages']);
        $byKey = array_column($summary, null, 'key');

        $this->assertSame(['latin', 'cyrillic', 'arabic'], array_column($summary, 'key'));
        $this->assertSame(3, $byKey['latin']['count']);    // en, it, uz
        $this->assertSame(3, $byKey['cyrillic']['count']); // ru, uk, kk
        $this->assertTrue($byKey['arabic']['rtl']);
        $this->assertFalse($byKey['cyrillic']['rtl']);
    }

    public function test_missing_and_empty_folder()
    {
        $service = new PrimisLanguagesService();

        $this->assertSame('missing', $service->languages($this->dir . DIRECTORY_SEPARATOR . 'nope')['status']);

        $this->touchFiles(['SysMessage.class']);
        $this->assertSame('empty', $service->languages($this->dir)['status']);
    }
}
