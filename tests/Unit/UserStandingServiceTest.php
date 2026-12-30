<?php

namespace Tests\Unit;

use App\Services\UserStandingService;
use PHPUnit\Framework\TestCase;

class UserStandingServiceTest extends TestCase
{
    /** @dataProvider situations */
    public function test_vale_la_situazione_piu_grave(string $expected, int $active, array $facts)
    {
        $this->assertSame($expected, UserStandingService::status($facts + UserStandingService::blank($active)));
    }

    public function situations(): array
    {
        $good = ['count' => 3, 'average' => 90];

        return [
            'ban prima di tutto'      => ['bannato', 8, ['malus' => 2, 'anomalous' => 1] + $good],
            'eliminato'               => ['eliminato', 9, $good],
            'malus'                   => ['ammonito', 1, ['malus' => 1, 'similar' => 1] + $good],
            'ammonito per duplicati'  => ['ammonito', 1, ['warned' => 1]],
            'segnalato come doppione' => ['precedenti', 1, ['similar' => 1] + $good],
            'bad quality altrove'     => ['precedenti', 1, ['flagged' => 1]],
            'un\'anomala altrove'     => ['precedenti', 1, ['anomalous' => 1] + $good],
            'inattivo'                => ['inattivo', 0, $good],
            'prima valutazione'       => ['nuovo', 1, []],
            'media bassa'             => ['seguire', 1, ['count' => 2, 'average' => 69]],
            'una sola altra'          => ['regolare', 1, ['count' => 1, 'average' => 70]],
            'affidabile'              => ['affidabile', 1, ['count' => 2, 'average' => 70]],
        ];
    }

    public function test_data_di_iscrizione()
    {
        $this->assertSame('2022-05-30', UserStandingService::blank(1, '2022-05-30 16:44:19')['registered']);
        $this->assertNull(UserStandingService::blank(1, 'boh')['registered']);
    }
}
