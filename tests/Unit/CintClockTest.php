<?php

namespace Tests\Unit;

use App\Services\CintExchange\CintClock;
use PHPUnit\Framework\TestCase;

/**
 * Convenzione temporale Cint: memorizzazione e confronti in UTC qualunque sia il fuso di PHP, visualizzazione
 * in Europe/Rome con ora legale.
 */
class CintClockTest extends TestCase
{
    private $tz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tz = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->tz);
        parent::tearDown();
    }

    public function test_memorizzazione_in_utc_indipendente_dal_fuso_di_php()
    {
        $ts = gmmktime(10, 0, 0, 7, 1, 2026);
        foreach (['UTC', 'Europe/Rome', 'America/New_York'] as $tz) {
            date_default_timezone_set($tz);
            $this->assertSame('2026-07-01 10:00:00', CintClock::sql($ts), $tz);
            $this->assertSame($ts, CintClock::timestamp('2026-07-01 10:00:00'), $tz);
        }
        $this->assertNull(CintClock::timestamp(null));
        $this->assertNull(CintClock::timestamp(''));
    }

    public function test_visualizzazione_in_ora_italiana_con_ora_legale()
    {
        $this->assertSame('16/12/2026 11:00', CintClock::display('2026-12-16 10:00:00'));      // ora solare: +1
        $this->assertSame('01/07/2026 12:00', CintClock::display('2026-07-01 10:00:00'));      // ora legale: +2
        // passaggio all'ora legale (29/03/2026 01:00 UTC): dalle 01:59:59 alle 03:00:00
        $this->assertSame('01:59:59', CintClock::display('2026-03-29 00:59:59', 'H:i:s'));
        $this->assertSame('03:00:00', CintClock::display('2026-03-29 01:00:00', 'H:i:s'));
        // ritorno all'ora solare (25/10/2026 01:00 UTC): le 02:30 italiane si ripetono
        $this->assertSame('02:30', CintClock::display('2026-10-25 00:30:00', 'H:i'));
        $this->assertSame('02:30', CintClock::display('2026-10-25 01:30:00', 'H:i'));
        $this->assertSame('11:00', CintClock::display(gmmktime(10, 0, 0, 12, 16, 2026), 'H:i'));
        $this->assertSame('', CintClock::display(null));
    }
}
