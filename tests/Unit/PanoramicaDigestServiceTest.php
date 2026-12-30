<?php

namespace Tests\Unit;

use App\Services\ExitFilterService;
use App\Services\PanoramicaDigestService;
use PHPUnit\Framework\TestCase;

class PanoramicaDigestServiceTest extends TestCase
{
    private function build(array $summary, array $ids): array
    {
        $catalog = array_map(function ($id) {
            return ['id' => $id, 'code' => 'Q' . $id, 'text' => 'Testo', 'type' => 'choice', 'options' => ['Si', 'No']];
        }, $ids);

        return (new PanoramicaDigestService(new ExitFilterService()))->build($summary, $catalog);
    }

    public function test_le_tappe_seguono_il_questionario_e_i_conti_tornano()
    {
        $d = $this->build([
            'files' => 1000, 'complete' => 600, 'screenout' => 300, 'quotafull' => 60, 'sospese' => 40,
            'per_question' => [
                20 => ['reached' => 1000, 'screenout' => 100, 'sospese' => 10],
                10 => ['reached' => 890, 'screenout' => 200],
                15 => ['reached' => 690, 'quotafull' => 60], // pagina non nel menu, dopo la 10
                30 => ['reached' => 630],
            ],
            'answer_counts' => [10 => [0 => 690, 1 => 200]],
            'exit_answers' => ['screenout' => [10 => [1 => 200]]],
        ], [20, 10, 30]);

        $this->assertSame(['screenout', 'quotafull', 'sospese'], array_keys($d['statuses']));
        $out = $d['statuses']['screenout'];
        $this->assertSame([20, 10], array_column($out['stops'], 'qid'));
        $this->assertSame([200, 0], array_column($out['stops'], 'left'));
        $this->assertSame([false, true], array_column($out['stops'], 'top'));
        $this->assertSame([['labels' => ['No'], 'n' => 200, 'hot' => true, 'share' => 1]], $out['stops'][1]['filter']['rows']);
        $this->assertSame(15, $d['statuses']['quotafull']['stops'][0]['qid']);
        $this->assertSame([0, 0, 30], array_column($d['statuses'], 'unplaced')); // 40 sospese, 10 con una domanda
    }

    public function test_articolo_davanti_alla_percentuale()
    {
        $this->assertSame(['il <b>37%</b>', 'l\'<b>8%</b>', 'l\'<b>81%</b>', '<b>meno dell\'1%</b>'], array_map([PanoramicaDigestService::class, 'about'], [0.371, 0.08, 0.81, 0.001]));
    }

    public function test_le_figure_sono_sempre_cento()
    {
        foreach ([[1, 1, 1], [997, 2, 1], [333, 333, 335], [1, 0, 0]] as $c) {
            $d = $this->build(['files' => array_sum($c), 'complete' => $c[0], 'screenout' => $c[1], 'sospese' => $c[2]], [1]);
            $this->assertSame(100, array_sum($d['figures']));
        }
        $this->assertSame([], $this->build(['files' => 0], [])['figures']);
    }

    public function test_percentuali_leggibili()
    {
        $this->assertSame(['100%', '99,9%', '0,1%', '0%', '12,3%', '40%'], array_map([PanoramicaDigestService::class, 'pct'], [1, 0.9999, 0.0001, 0, 0.1234, 0.4]));
    }
}
