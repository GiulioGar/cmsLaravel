<?php

namespace Tests\Unit;

use App\Services\QualityPageService;
use PHPUnit\Framework\TestCase;

class QualityPageServiceTest extends TestCase
{
    private function interview(array $over = []): array
    {
        return $over + [
            'iid' => '7', 'uid' => 'ABC', 'panel' => 'Interactive', 'status' => 3, 'score' => 60, 'tier' => 'incerta',
            'losses' => [['area' => 'Durata', 'points' => 40, 'text' => 'Troppo veloce']],
            'checks' => ['speed' => true, 'open' => false, 'grid' => true],
            'speed' => ['expected' => 600.4, 'ratio' => 0.4], 'grid' => ['counted' => 4, 'same' => 1, 'answers' => [12 => '1']],
            'loiSec' => 240, 'questionsAnswered' => 30, 'open_suspicious' => 0, 'open_total' => 0, 'endedAt' => '2026-12-28 17:22',
        ];
    }

    private function open(string $iid, bool $fake, string $answer = 'x'): array
    {
        return ['iid' => $iid, 'codice' => 'D1', 'tooltip' => '<b>Perch&eacute;?</b>', 'openResponse' => $answer,
                'isFake' => $fake, 'reason' => $fake ? 'too_short' : null];
    }

    public function test_intervista_con_utente_e_codici_domanda()
    {
        $user = (object) ['first_name' => 'Ada', 'second_name' => 'Rossi', 'email' => 'ada@example.com'];
        $row  = (new QualityPageService())->payload([$this->interview()], [], [12 => ['code' => 'Q12', 'text' => '<p>Quanto?</p>', 'cols' => ['Poco', 'Molto'], 'rows' => [1, 2, 3, 4]]], ['ABC' => $user], [], ['ABC' => ['status' => 'nuovo']]);
        $this->assertEquals((object) [12 => ['c' => 'Q12', 't' => 'Quanto?', 'o' => ['Poco', 'Molto'], 'r' => 4]], $row['questions']);
        $row = $row['interviews'][0];
        $this->assertSame('nuovo', $row['h']['status']);

        $this->assertSame('Ada Rossi', $row['n']);
        $this->assertSame(1, $row['r']);
        $this->assertSame(600, $row['x']);
        $this->assertSame([1, 4, [[12, '1']]], $row['g']);
        $this->assertSame(['speed', 'grid'], $row['c']);
        $this->assertSame([['Durata', 40, 'Troppo veloce']], $row['l']);
        $this->assertSame(0, $row['b']);
    }

    public function test_intervista_senza_utente_e_senza_controlli()
    {
        $iv  = $this->interview(['status' => 10, 'score' => null, 'tier' => 'nessuno', 'losses' => [], 'speed' => null, 'grid' => null, 'panel' => '']);
        $row = (new QualityPageService())->payload([$iv], [], [], [], ['7' => (object) ['flagged_by' => 'Admin']])['interviews'][0];

        $this->assertSame(0, $row['r']);
        $this->assertNull($row['s']);
        $this->assertNull($row['x']);
        $this->assertNull($row['g']);
        $this->assertSame('N/D', $row['p']);
        $this->assertSame([1, 'Admin'], [$row['b'], $row['by']]);
    }

    public function test_aperte_sospette_prima_e_totale_vero_oltre_il_limite()
    {
        $open   = array_fill(0, QualityPageService::OPEN_ROWS, $this->open('1', false));
        $open[] = $this->open('9', true, 'a');
        $data   = (new QualityPageService())->payload([], $open, [], [], []);

        $this->assertCount(QualityPageService::OPEN_ROWS, $data['open']);
        $this->assertSame(QualityPageService::OPEN_ROWS + 1, $data['openTotal']);
        $this->assertSame(['i' => '9', 'q' => 'D1', 't' => 'Perché?', 'a' => 'a', 'f' => 1, 'w' => 'Troppo corta'], $data['open'][0]);
    }

    public function test_data_di_fine()
    {
        $this->assertSame('2026-12-28 17:22', QualityPageService::endedAt('28/12/2026 17:22:02 CET', '28/12/2026 17:20:35 CET'));
        $this->assertSame('2026-12-28 17:20', QualityPageService::endedAt('<unknown>', '28/12/2026 17:20:35 CET'));
        $this->assertNull(QualityPageService::endedAt(null, ''));
    }
}
