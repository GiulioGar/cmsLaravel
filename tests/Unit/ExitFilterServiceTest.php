<?php

namespace Tests\Unit;

use App\Services\ExitFilterService;
use PHPUnit\Framework\TestCase;

class ExitFilterServiceTest extends TestCase
{
    /** $exit e $pass: scelte per opzione fra chi esce e chi prosegue */
    private function explain(array $exit, int $exitN, array $pass, int $passN, string $type = 'choice', array $other = [], int $otherN = 0): ?array
    {
        $all = [];
        foreach ([$exit, $pass, $other] as $counts) {
            foreach ($counts as $i => $n) {
                $all[$i] = ($all[$i] ?? 0) + $n;
            }
        }

        return (new ExitFilterService())->explain('screenout', 7, [
            'per_question'  => [7 => ['reached' => $exitN + $passN + $otherN, 'screenout' => $exitN, 'quotafull' => 0, 'sospese' => $otherN, 'bloccate' => 0]],
            'answer_counts' => [7 => $all],
            'exit_answers'  => ['screenout' => [7 => $exit], 'sospese' => [7 => $other]],
        ], ['type' => $type, 'options' => ['Si', 'No', 'Non so', 'Altro']]);
    }

    private function labels(array $result): array
    {
        return array_column($result['answers'], 'label');
    }

    public function test_esce_chi_sceglie_una_risposta()
    {
        $r = $this->explain([1 => 100], 100, [0 => 300], 300);
        $this->assertSame('chosen', $r['kind']);
        $this->assertSame(['No'], $this->labels($r));
        $this->assertSame([100, 300], [$r['exit_n'], $r['pass_n']]);
        $this->assertEquals([1, 0], [$r['answers'][0]['exit'], $r['answers'][0]['pass']]);
    }

    public function test_piu_risposte_fanno_uscire_dalla_piu_frequente()
    {
        $r = $this->explain([1 => 40, 2 => 60], 100, [0 => 300], 300);
        $this->assertSame('chosen', $r['kind']);
        $this->assertSame(['Non so', 'No'], $this->labels($r));
    }

    public function test_esce_chi_non_sceglie_la_risposta_richiesta()
    {
        // Multipla: tutti scelgono anche altro, chi prosegue ha sempre "Si"
        $r = $this->explain([1 => 80, 2 => 70], 100, [0 => 300, 1 => 250, 2 => 200], 300);
        $this->assertSame('missing', $r['kind']);
        $this->assertSame(['Si'], $this->labels($r));
    }

    public function test_la_piu_frequente_non_e_un_filtro_se_la_sceglie_anche_chi_prosegue()
    {
        $r = $this->explain([0 => 60, 1 => 40], 100, [0 => 180, 1 => 120], 300);
        $this->assertSame('unclear', $r['kind']);
        $this->assertSame(['Si'], $this->labels($r));
    }

    public function test_chi_si_ferma_per_altri_motivi_non_conta_come_chi_prosegue()
    {
        $r = $this->explain([1 => 100], 100, [0 => 300], 300, 'choice', [1 => 50], 50);
        $this->assertSame(300, $r['pass_n']);
        $this->assertEquals(0, $r['answers'][0]['pass']);
    }

    public function test_eta_fuori_dall_intervallo_di_chi_prosegue()
    {
        $pass = array_fill(35, 31, 10); // da 35 a 65 anni
        $pass[20] = 1;                  // un'eccezione non sposta il limite
        $exit = [22 => 120, 34 => 20, 70 => 60];
        $all = $pass;
        foreach ($exit as $age => $n) {
            $all[$age] = ($all[$age] ?? 0) + $n;
        }
        $summary = [
            'per_question'  => [7 => ['reached' => 511, 'screenout' => 200]],
            'number_counts' => [7 => $all],
            'exit_numbers'  => ['screenout' => [7 => $exit]],
        ];
        $r = (new ExitFilterService())->explain('screenout', 7, $summary, ['type' => 'open', 'options' => []]);
        $this->assertSame('chosen', $r['kind']);
        $this->assertSame(['Meno di 35', 'Più di 65'], $this->labels($r));
        $this->assertSame([140, 60], array_column($r['answers'], 'n'));

        $summary['exit_numbers']['screenout'][7][50] = 5;
        $summary['per_question'][7] = ['reached' => 516, 'screenout' => 205];
        $summary['number_counts'][7][50] += 5;
        $r = (new ExitFilterService())->explain('screenout', 7, $summary, ['type' => 'open', 'options' => []]);
        $this->assertSame([['Meno di 35', 140, true], ['Più di 65', 60, true], ['Da 35 a 65', 5, false]], $this->table($r));

        // Se escono anche eta' dentro l'intervallo non e' un filtro di eta'
        $summary['exit_numbers']['screenout'][7] = [50 => 200];
        $summary['number_counts'][7] = $pass;
        $summary['number_counts'][7][50] += 200;
        $this->assertSame('unclear', (new ExitFilterService())->explain('screenout', 7, $summary, ['type' => 'open', 'options' => []])['kind']);
    }

    /** [etichetta, persone, evidenziata]; le intestazioni restano testo */
    private function table(array $result): array
    {
        return array_map(function ($r) {
            return $r['head'] ?? [implode('+', $r['labels']), $r['n'], $r['hot']];
        }, $result['rows']);
    }

    public function test_le_righe_elencano_tutte_le_risposte()
    {
        // Singola, un'uscita senza risposta
        $r = $this->explain([0 => 60, 1 => 39], 100, [0 => 180, 1 => 120], 300);
        $this->assertSame([['Si', 60, false], ['No', 39, false], ['Senza risposta registrata', 1, false]], $this->table($r));

        // Multipla: chi non ha scelto "Si", poi cosa ha scelto
        $r = $this->explain([1 => 80, 2 => 70], 100, [0 => 300, 1 => 250, 2 => 200], 300);
        $this->assertSame([['Si', 100, true], 'Hanno scelto invece', ['No', 80, false], ['Non so', 70, false]], $this->table($r));
        $this->assertNotSame('', $r['note']);
    }

    public function test_senza_confronto_non_indica_una_risposta()
    {
        $this->assertSame('few', $this->explain([1 => 4], 4, [0 => 300], 300)['kind']);
        $this->assertSame('end', $this->explain([1 => 100], 100, [], 0)['kind']);
        $this->assertSame('type', $this->explain([], 100, [], 300, 'scale')['kind']);
        $this->assertNull($this->explain([], 0, [0 => 300], 300));
    }
}
