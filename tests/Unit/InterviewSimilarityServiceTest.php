<?php

namespace Tests\Unit;

use App\Services\InterviewSimilarityService;
use PHPUnit\Framework\TestCase;

class InterviewSimilarityServiceTest extends TestCase
{
    private function lines(int $iid, array $body, int $status = 3, string $start = '01/12/2026 10:00:00 CET', string $uid = ''): array
    {
        $uid = $uid ?: 'UID' . $iid;

        return array_merge(["2.0;PRJ;SID;{$iid};{$uid};{$start};01/12/2026 10:10:00 CET;600;{$status};999;"], $body);
    }

    /** Risposte varie e ripetibili: 30 domande singole da 7 opzioni. */
    private function choices(int $seed, int $from = 1, int $to = 30): array
    {
        $body = [];
        for ($q = $from; $q <= $to; $q++) {
            $body[] = "choice;{$q};7;" . (crc32("{$seed}-{$q}") % 7);
        }

        return $body;
    }

    private function scales(int $seed, int $grids = 4): array
    {
        $body = [];
        for ($g = 0; $g < $grids; $g++) {
            $row = [];
            for ($i = 0; $i < 8; $i++) {
                $row[] = crc32("s{$seed}-{$g}-{$i}") % 5;
            }
            $body[] = 'scale;' . (100 + $g) . ';8;5;' . implode(';', $row);
        }

        return $body;
    }

    private function analyze(array $list, array $profile = []): array
    {
        $service = new InterviewSimilarityService();
        $parsed  = [];
        foreach ($list as $lines) {
            $parsed[] = $service->parseInterview($lines);
        }

        return $service->analyze(array_values(array_filter($parsed)), $profile);
    }

    private function crowd(int $n = 40): array
    {
        $list = [];
        for ($i = 1; $i <= $n; $i++) {
            $list[] = $this->lines($i, array_merge($this->choices($i), $this->scales($i)));
        }

        return $list;
    }

    private function iids(array $group): array
    {
        return array_column($group['members'], 'iid');
    }

    public function test_risposte_normali_non_creano_gruppi()
    {
        $r = $this->analyze($this->crowd());

        $this->assertSame([], $r['clones']);
        $this->assertSame([], $r['profiles']);
        $this->assertLessThan(40, $r['normal_pct']);
    }

    public function test_due_interviste_quasi_identiche_sono_cloni()
    {
        $list = $this->crowd();
        $body = array_merge($this->choices(500), $this->scales(500), ['open;200;Mi piace perche costa poco ed e buono']);
        $list[] = $this->lines(501, $body);
        $body[0] = 'choice;1;7;' . ((crc32('500-1') + 1) % 7);
        $body[count($body) - 1] = 'open;200;MI PIACE  perche costa poco ed e buono';
        $list[] = $this->lines(502, $body, 3, '01/12/2026 10:12:00 CET');

        $r = $this->analyze($list);

        $this->assertCount(1, $r['clones']);
        $g = $r['clones'][0];
        $this->assertSame(['501', '502'], $this->iids($g));
        $this->assertSame(98, $g['pct']); // 61 su 62, arrotondato per difetto
        $this->assertSame($g['compared'] - 1, $g['same']);
        $this->assertSame(100, $g['scale_pct']);
        $this->assertSame(12, $g['minutes']);
        $this->assertTrue($g['close_in_time']);
        $this->assertSame(2, $g['same_texts'][0]['count']);
    }

    public function test_ogni_membro_deve_somigliare_a_tutti_gli_altri()
    {
        // B differisce da A in 4 risposte e da C in altre 4: A e C differiscono in 8 su 60
        $base = $this->choices(700, 1, 60);
        $edit = function (array $body, int $from, int $to) {
            for ($q = $from; $q <= $to; $q++) {
                $body[$q - 1] = "choice;{$q};7;" . ((crc32("700-{$q}") + 3) % 7);
            }
            return $body;
        };
        $list = [];
        for ($i = 1; $i <= 40; $i++) {
            $list[] = $this->lines($i, $this->choices($i, 1, 60));
        }
        $list[] = $this->lines(701, $base);
        $list[] = $this->lines(702, $edit($base, 1, 4));
        $list[] = $this->lines(703, $edit($base, 1, 8));

        $r = $this->analyze($list);

        $this->assertCount(1, $r['clones']);
        $this->assertSame(2, $r['clones'][0]['size']);
    }

    public function test_chi_risponde_sempre_uguale_alle_scale_non_e_un_clone()
    {
        $list = $this->crowd();
        $flat = [];
        for ($g = 0; $g < 12; $g++) {
            $flat[] = 'scale;' . (100 + $g) . ';8;5;3;3;3;3;3;3;3;3';
        }
        // Stesse griglie piatte (96 righe), ma il resto dell'intervista e' diverso
        $list[] = $this->lines(801, array_merge($this->choices(801, 1, 8), $flat));
        $list[] = $this->lines(802, array_merge($this->choices(802, 1, 8), $flat));

        $this->assertSame([], $this->analyze($list)['clones']);
    }

    public function test_risposte_comuni_a_tutti_non_contano()
    {
        $list = [];
        $all  = [];
        for ($q = 300; $q < 400; $q++) {
            $all[] = "choice;{$q};7;2";
        }
        for ($i = 1; $i <= 30; $i++) {
            $list[] = $this->lines($i, array_merge($this->choices($i, 1, 20), $all));
        }
        $r = $this->analyze($list);

        $this->assertSame([], $r['clones']);
        $this->assertSame(20, $r['questions_used']);
    }

    public function test_poche_risposte_in_comune_non_bastano()
    {
        $list = [];
        for ($i = 1; $i <= 30; $i++) {
            $list[] = $this->lines($i, $this->choices($i % 10, 1, 10));
        }

        $this->assertSame([], $this->analyze($list)['clones']);
    }

    public function test_solo_interviste_complete()
    {
        $list   = $this->crowd();
        $list[] = $this->lines(900, $this->choices(900), 5);
        $list[] = $this->lines(901, $this->choices(900));

        $r = $this->analyze($list);

        $this->assertSame(40 + 1, $r['total_interviews']);
        $this->assertSame([], $r['clones']);
    }

    /** Gruppo da 10 con stesso profilo; le scale coincidono in parte (sospetto) oppure no. */
    private function profileGroup(bool $similarScales): array
    {
        $list = $this->crowd(80);
        for ($i = 0; $i < 10; $i++) {
            $body = array_merge($this->choices(1000), ['open;50;36']);
            foreach ($this->scales(2000 + $i) as $g => $own) {
                $body[] = $similarScales && $g < 2 ? $this->scales(3000)[$g] : $own;
            }
            $list[] = $this->lines(1000 + $i, $body);
        }

        return $list;
    }

    public function test_profilo_ripetuto_confermato_dalle_scale()
    {
        $r = $this->analyze($this->profileGroup(true));

        $this->assertCount(1, $r['profiles']);
        $g = $r['profiles'][0];
        $this->assertSame(10, $g['size']);
        $this->assertGreaterThan($g['check_normal_pct'], $g['check_pct']);
        $this->assertNotEmpty($g['signature']);
        $this->assertSame(['weak' => 0, 'unverifiable' => 0, 'below' => []], $r['discarded']);
    }

    public function test_profilo_ripetuto_senza_conferma_viene_scartato()
    {
        $r = $this->analyze($this->profileGroup(false));

        $this->assertSame([], $r['profiles']);
        $this->assertSame(1, $r['discarded']['weak']);
    }

    /** 200 interviste con eta' e regione varie, piu' $n persone di 36 anni della regione 19. */
    private function ageRegion(int $n, int $sameAnswers): array
    {
        $list = [];
        for ($i = 1; $i <= 200; $i++) {
            $list[] = $this->lines($i, array_merge($this->choices($i), ['open;50;' . (20 + crc32("e{$i}") % 40), 'choice;51;20;' . (crc32("r{$i}") % 20)]));
        }
        for ($i = 0; $i < $n; $i++) {
            $body   = array_merge($this->choices(5000, 1, $sameAnswers), $this->choices(6000 + $i, $sameAnswers + 1, 30));
            $list[] = $this->lines(1000 + $i, array_merge($body, ['open;50;36', 'choice;51;20;19', 'choice;52;4;3']));
        }

        return $list;
    }

    private $ageRegionKeys = ['age' => 'n50', 'regions' => ['c51']];

    public function test_stessa_eta_e_regione_oltre_il_caso()
    {
        $r = $this->analyze($this->ageRegion(12, 20), $this->ageRegionKeys);

        $this->assertSame('age_region', $r['profile_mode']);
        $this->assertCount(1, $r['profiles']);
        $g = $r['profiles'][0];
        $this->assertSame('36', $g['combo']['age']);
        $this->assertSame('19', $g['combo']['region']);
        $this->assertGreaterThanOrEqual(12, $g['combo']['people']);
        $this->assertLessThan(4, $g['combo']['expected']);
        $this->assertGreaterThanOrEqual(50, $g['pct']);
        // Eta' e regione sono gia' mostrate a parte
        $this->assertNotContains(50, array_column($g['signature'], 'question_id'));
        $this->assertNotContains(51, array_column($g['signature'], 'question_id'));
    }

    public function test_stessa_eta_e_regione_ma_risposte_diverse()
    {
        $r = $this->analyze($this->ageRegion(12, 4), $this->ageRegionKeys);

        $this->assertSame([], $r['profiles']);
        $this->assertSame('36', $r['discarded']['below'][0]['age']);
    }

    public function test_opinioni_uguali_non_bastano_se_eta_e_regione_sono_varie()
    {
        $list = $this->ageRegion(0, 0);
        for ($i = 0; $i < 12; $i++) {
            $list[] = $this->lines(1000 + $i, array_merge($this->choices(5000, 1, 22), $this->choices(6000 + $i, 23, 30), ['open;50;' . (22 + $i), 'choice;51;20;' . $i]));
        }

        $this->assertSame([], $this->analyze($list, $this->ageRegionKeys)['profiles']);
    }

    public function test_chi_somiglia_poco_resta_fuori_dal_gruppo()
    {
        $list = $this->ageRegion(10, 24);
        for ($i = 0; $i < 6; $i++) {
            $list[] = $this->lines(2000 + $i, array_merge($this->choices(7000 + $i), ['open;50;36', 'choice;51;20;19']));
        }
        $g = $this->analyze($list, $this->ageRegionKeys)['profiles'][0];

        $outside = array_filter($g['members'], function ($m) {
            return !$m['core'];
        });
        $this->assertSame($g['size'] + count($outside), count($g['members']));
        $this->assertNotEmpty($outside);
        foreach ($outside as $m) {
            $this->assertLessThan(50, $m['degree']);
        }
    }

    public function test_lettura_del_file()
    {
        $iv = (new InterviewSimilarityService())->parseInterview($this->lines(7, [
            'choice;1;7;4',
            'choice;2;5;01010;1',
            'choice;3;5;00000;-1',
            'scale;4;4;5;2;2;2;-1',
            'open;5;36',
            'open;6;Un testo libero',
        ]));

        $this->assertSame(['c1' => '4', 'm2' => '01010', 's4.0' => '2', 's4.1' => '2', 's4.2' => '2', 'n5' => '36'], $iv['answers']);
        $this->assertSame([4 => '2'], $iv['flat']);
        $this->assertSame([6 => 'Un testo libero'], $iv['texts']);
    }

    public function test_prima_riga_senza_versione()
    {
        $lines = $this->lines(7, ['choice;1;7;4']);
        $lines[0] = substr($lines[0], 4);
        $iv = (new InterviewSimilarityService())->parseInterview($lines);

        $this->assertSame('7', $iv['iid']);
        $this->assertSame('UID7', $iv['uid']);
        $this->assertSame(600, $iv['loi']);
    }

    public function test_nessuna_intervista()
    {
        $this->assertSame(0, $this->analyze([])['total_interviews']);
    }
}
