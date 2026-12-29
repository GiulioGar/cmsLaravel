<?php

namespace Tests\Unit;

use App\Services\CiroSurveyService;
use App\Services\FieldControlSreService;
use PHPUnit\Framework\TestCase;

/** Questionari Ciro: riconoscimento dall'SDL, dispositivo dal .sre, ramo delle interviste reali. */
class CiroSurveyServiceTest extends TestCase
{
    private function rows(array $names)
    {
        return collect(array_map(function ($name) {
            return (object) ['quota' => $name];
        }, $names));
    }

    private function names($rows): array
    {
        return $rows->pluck('quota')->all();
    }

    public function test_codici_delle_domande_dall_sdl()
    {
        $sdl = "qst = new question(\"choice\", 9);\r\nqst.setProperty(\"code\", \"SYNTH\");\r\n"
            . "    qst = new question(\"choice\", 8);\n    qst.setProperty(\"code\", \"DEVICE\");\n"
            . "// qst = new question(\"open\", 70);\n// qst.setProperty(\"code\", \"VECCHIA\");\n"
            . "// SYNTH: solo un commento\n";

        $this->assertSame(['SYNTH' => 9, 'DEVICE' => 8], CiroSurveyService::questionCodes($sdl));
        $this->assertSame([], CiroSurveyService::questionCodes("// SYNTH: solo un commento\nstring s = \"SYNTH\";"));
    }

    public function test_riserva_dalla_mappa_domande_e_percorsi_non_validi()
    {
        $service = new CiroSurveyService();
        $map = [9 => ['code' => 'SYNTH'], 12 => ['code' => 'DEVICE']];

        $this->assertSame(['is_ciro' => true, 'synth_question_id' => 9, 'device_question_id' => 12], $service->inspect('..', '../x', $map));
        $this->assertSame(['is_ciro' => false, 'synth_question_id' => null, 'device_question_id' => null], $service->inspect('..', 'y', []));
        // DEVICE senza SYNTH non e' un questionario Ciro
        $this->assertSame(['is_ciro' => false, 'synth_question_id' => null, 'device_question_id' => null], $service->inspect('..', 'z', [12 => ['code' => 'DEVICE']]));
    }

    public function test_tipo_e_dispositivo_dal_file_sre()
    {
        $service = new CiroSurveyService();
        $inspection = ['is_ciro' => true, 'synth_question_id' => 9, 'device_question_id' => 8];
        $file = tempnam(sys_get_temp_dir(), 'sre');
        $read = function (string $rows, array $with = []) use ($service, $file, $inspection) {
            file_put_contents($file, "2.0;FER;R1;1;UID\n" . $rows);

            return array_values($service->readSre($file, $with + $inspection));
        };

        try {
            foreach (['0' => 'desktop', '1' => 'mobile', '2' => 'mobile', '3' => 'altro', '9' => 'altro', '' => 'altro'] as $answer => $device) {
                $this->assertSame(['real', $device], $read("choice;80;4;0\nchoice;8;4;$answer\nchoice;9;3;0\n"), "risposta '$answer'");
            }
            $this->assertSame(['synthetic', 'desktop'], $read("choice;8;4;0\nchoice;9;3;1\n"));
            $this->assertSame(['test', 'mobile'], $read("choice;9;3;2\nchoice;8;4;1\n"));
            $this->assertSame(['real', null], $read("choice;80;4;1\n"), 'domande assenti');
            $this->assertSame(['test', null], $read("choice;9;3;2\n", ['device_question_id' => null]), 'questionario senza DEVICE');
        } finally {
            unlink($file);
        }
    }

    public function test_solo_ramo_reale()
    {
        $rows = $this->rows([
            'total_interviews', 'total_interviews_1', 'total_interviews_2', 'total_interviews_3',
            'ciroq0x0_0_1', 'ciroq0x0_0_2', 'ciroq0x0_0_3', 'ciroq0x1_1_1', 'ciroq0x1_1_2',
            'eta_0_1', 'eta_0_2', 'source_panel', 'manuale_2_3',
        ]);

        $service = new CiroSurveyService();
        $targets = ['ciroq0x0', 'ciroq0x1', 'eta'];

        $this->assertSame(
            ['total_interviews_1', 'ciroq0x0_0_1', 'ciroq0x1_1_1', 'eta_0_1', 'source_panel', 'manuale_2_3'],
            $this->names($service->legRows($rows, $targets))
        );
        $this->assertSame(['total_interviews_2', 'ciroq0x0_0_2', 'ciroq0x1_1_2', 'eta_0_2'], $this->names($service->legRows($rows, $targets, '2')));
        $this->assertSame(['total_interviews_3', 'ciroq0x0_0_3'], $this->names($service->legRows($rows, $targets, '3')));
    }

    public function test_senza_rami_le_righe_non_cambiano()
    {
        $names = ['total_interviews', 'sesso_0', 'gdo_muffin_2'];

        $this->assertSame($names, $this->names((new CiroSurveyService())->legRows($this->rows($names), [])));
        $this->assertSame([], $this->names((new CiroSurveyService())->legRows($this->rows($names), [], '2')));
    }

    public function test_sintetiche_e_collaudo_contate_a_parte()
    {
        $row = function (string $panel, string $kind, int $status) {
            return ['panel' => $panel, 'kind' => $kind, 'status_code' => $status, 'device' => 'mobile', 'start_date' => null, 'end_date' => null];
        };
        $summary = (new FieldControlSreService())->summarizeInterviews([
            $row('Interactive', 'real', 3), $row('Sintetiche', 'synthetic', 3), $row('Interactive', 'real', 4),
            $row('Collaudo', 'test', 3), $row('Collaudo', 'test', 5),
        ], 6);

        // 6 file, uno illeggibile: resta nei contatti reali come prima
        $this->assertSame([3, 1, 1], [$summary['counts']['contatti'], $summary['counts']['complete'], $summary['counts']['non_target']]);
        $this->assertSame(['Interactive'], array_keys($summary['panelCounts']));
        $this->assertSame(['Sintetiche', 'Collaudo'], array_keys($summary['specialCounts']));
        $this->assertSame([2, 1, 1], [$summary['specialCounts']['Collaudo']['contatti'], $summary['specialCounts']['Collaudo']['complete'], $summary['specialCounts']['Collaudo']['over_quota']]);
    }

    public function test_totale_delle_quote_solo_reali()
    {
        $quota = ['total_interviews' => 1800, 'total_by_leg' => ['variable_name' => 'ciroint', 'values' => ['1' => 600, '2' => 600, '3' => 600]], 'targets' => []];

        $this->assertSame(600, CiroSurveyService::realTotal($quota));

        $changed = CiroSurveyService::withRealTotal($quota, 750);
        $this->assertSame(750, CiroSurveyService::realTotal($changed));
        $this->assertSame(1950, $changed['total_interviews']);
        $this->assertSame('{"1":750,"2":600,"3":600}', json_encode($changed['total_by_leg']['values']));

        // ricerche non Ciro, anche divise per un'altra variabile
        $this->assertNull(CiroSurveyService::realTotal(['total_interviews' => 300]));
        $this->assertNull(CiroSurveyService::realTotal(['total_by_leg' => ['variable_name' => 'cella', 'values' => ['1' => 100]]]));
        $this->assertNull(CiroSurveyService::realTotal(null));
    }

    public function test_quota_aggiunta_come_quelle_di_ciro()
    {
        $leg = ['variable_name' => 'ciroint', 'value' => ['1', '2', '3']];
        $ciro = ['question_id' => 343, 'name' => 'ciroq0x0', 'description' => 'persSelez', 'option_id' => [0], 'value' => 150, 'leg' => $leg];
        $quota = ['total_by_leg' => ['variable_name' => 'ciroint', 'values' => ['1' => 600, '2' => 600, '3' => 600]], 'targets' => [$ciro]];
        $new = ['name' => 'uomini', 'description' => 'Uomini', 'value' => 100, 'question_id' => 20, 'option_id' => [0]];

        $added = CiroSurveyService::withLeg($new, $quota);
        $this->assertSame(array_keys($ciro), array_keys($added));
        $this->assertSame(['question_id' => 20, 'name' => 'uomini', 'description' => 'Uomini', 'option_id' => [0], 'value' => 100, 'leg' => $leg], $added);

        // nessuna quota esistente da cui copiare i rami
        $this->assertSame($leg, CiroSurveyService::withLeg($new, ['targets' => []] + $quota)['leg']);
        // ricerche non Ciro
        $this->assertSame($new, CiroSurveyService::withLeg($new, ['total_interviews' => 600, 'targets' => []]));
    }

    public function test_scomposizione_del_nome()
    {
        $this->assertSame(['target' => 'uomini', 'option' => 0, 'leg' => '1'], CiroSurveyService::parseQuotaName('uomini_0_1', ['uomini']));
        $this->assertSame(['target' => 'source_panel', 'option' => null, 'leg' => '2'], CiroSurveyService::parseQuotaName('source_panel_2', ['source_panel']));
        $this->assertSame(['target' => 'ciroq12x3', 'option' => 10, 'leg' => '2'], CiroSurveyService::parseQuotaName('ciroq12x3_10_2', []));
        $this->assertNull(CiroSurveyService::parseQuotaName('gdo_muffin_0', []));
        $this->assertNull(CiroSurveyService::parseQuotaName('auto_4_1', []));
    }
}
