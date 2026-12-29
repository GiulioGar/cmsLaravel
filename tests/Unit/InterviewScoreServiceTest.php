<?php

namespace Tests\Unit;

use App\Services\InterviewScoreService;
use PHPUnit\Framework\TestCase;

class InterviewScoreServiceTest extends TestCase
{
    private function interview(string $iid, int $seconds, int $questions = 50, array $open = []): array
    {
        return ['iid' => $iid, 'uid' => 'U' . $iid, 'panel' => 'Interactive', 'score' => 100, 'loiSec' => $seconds,
            'questionsAnswered' => $questions] + $open;
    }

    /** 40 interviste normali da 10 minuti piu' quella da provare. */
    private function one(array $interview, array $read = []): array
    {
        $list = [$interview];
        for ($i = 1; $i <= 40; $i++) {
            $list[] = $this->interview('n' . $i, 600);
        }

        return (new InterviewScoreService())->score($list, $read)[$interview['iid']];
    }

    private function open(int $bad, int $total): array
    {
        return ['open_suspicious' => $bad, 'open_total' => $total];
    }

    /** @dataProvider durations */
    public function test_durata(int $seconds, int $score)
    {
        $this->assertSame($score, $this->one($this->interview('x', $seconds))['score']);
    }

    public function durations(): array
    {
        // Tempo tipico: 10 minuti
        return ['normale' => [600, 100], 'lentissima' => [9000, 100], '9 minuti' => [540, 100], '8 minuti' => [480, 95], '7 minuti' => [420, 87],
            '5 minuti' => [300, 70], '4 minuti' => [240, 60], '3 minuti' => [180, 50], '2 minuti' => [120, 40], 'sotto il minuto' => [50, 40]];
    }

    public function test_un_percorso_lungo_non_fa_da_riferimento_per_gli_altri()
    {
        $list = [];
        for ($i = 0; $i < 60; $i++) {
            $list[] = $this->interview('a' . $i, 600, 50);
            $list[] = $this->interview('b' . $i, 300, 100);
        }
        $scores = (new InterviewScoreService())->score($list, []);

        $this->assertSame([100], array_values(array_unique(array_column($scores, 'score'))));
    }

    public function test_senza_nessun_controllo_non_c_e_voto()
    {
        $r = $this->one($this->interview('x', 0));

        $this->assertNull($r['score']);
        $this->assertSame('nessuno', $r['tier']);
        $this->assertSame(100, $this->one($this->interview('x', 0, 50, $this->open(0, 4)))['score']);
    }

    public function test_risposte_aperte()
    {
        $this->assertSame(90, $this->one($this->interview('x', 600, 50, $this->open(1, 1)))['score']);
        $this->assertSame(94, $this->one($this->interview('x', 600, 50, $this->open(1, 10)))['score']);
        $this->assertSame(45, $this->one($this->interview('x', 600, 50, $this->open(4, 4)))['score']);
        $this->assertSame(100, $this->one($this->interview('x', 600, 50, $this->open(0, 4)))['score']);
    }

    public function test_griglie_solo_dove_di_solito_si_risponde_in_modo_vario()
    {
        $grid = function (string $iid, bool $flat): array {
            $answers = [];
            for ($q = 1; $q <= 3; $q++) {
                for ($row = 0; $row < 5; $row++) {
                    $answers["s{$q}.{$row}"] = $flat ? '3' : (string) ($row % 3);
                }
            }
            return ['iid' => $iid, 'answers' => $answers];
        };
        $varied = $same = [$grid('x', true)];
        for ($i = 1; $i <= 10; $i++) {
            $varied[] = $grid('n' . $i, false);
            $same[]   = $grid('n' . $i, true);
        }

        $this->assertSame(80, $this->one($this->interview('x', 600), $varied)['score']);
        $both = $this->one($this->interview('x', 240), $varied);
        $this->assertSame(40, $both['score']);
        $this->assertSame(['Durata', 'Griglie'], array_column($both['losses'], 'area'));
        $this->assertSame(100, $this->one($this->interview('x', 600), $same)['score']);
    }


}
