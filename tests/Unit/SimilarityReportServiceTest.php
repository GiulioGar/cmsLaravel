<?php

namespace Tests\Unit;

use App\Services\InterviewSimilarityService;
use App\Services\SimilarityReportService;
use PHPUnit\Framework\TestCase;

class SimilarityReportServiceTest extends TestCase
{
    private function person(array $change = []): array
    {
        return array_merge(['name' => null, 'city' => null, 'bytes' => 0, 'active' => 1, 'malus' => 0, 'warned' => false, 'quality' => null, 'flags' => []], $change);
    }

    private function service(): SimilarityReportService
    {
        return (new \ReflectionClass(SimilarityReportService::class))->newInstanceWithoutConstructor();
    }

    public function test_accessi_segnalabili()
    {
        $this->assertTrue(SimilarityReportService::isFlaggable('ABCD12EF3G'));
        $this->assertFalse(SimilarityReportService::isFlaggable('GUEST'));
        $this->assertFalse(SimilarityReportService::isFlaggable('N/A'));
        $this->assertFalse(SimilarityReportService::isFlaggable(''));
        $this->assertFalse(SimilarityReportService::isFlaggable('AA;BB'));
        // Piu' lungo della colonna uid: verrebbe salvato troncato
        $this->assertFalse(SimilarityReportService::isFlaggable('00000000-0000-0000-0000-000000000000'));
    }

    public function test_precedenti_distinguono_chi_e_stato_segnalato_insieme()
    {
        $history = [
            'A' => $this->person(['flags' => [['sid' => 'X', 'with' => ['B', 'Z']]]]),
            'B' => $this->person(['active' => 8, 'malus' => 2]),
            'C' => $this->person(),
        ];
        $r = SimilarityReportService::precedents(['A', 'B', 'C', 'C'], $history);

        $this->assertSame(2, $r['people']);
        $this->assertSame(['together', 'ban', 'malus'], array_column($r['reasons'], 'type'));
        $this->assertStringStartsWith('2 persone su 3', $r['reasons'][0]['title']);
    }

    public function test_segnalato_con_persone_esterne_al_gruppo()
    {
        $history = ['A' => $this->person(['flags' => [['sid' => 'X', 'with' => ['Z']]]]), 'C' => $this->person()];

        $this->assertSame(['flag'], array_column(SimilarityReportService::precedents(['A', 'C'], $history)['reasons'], 'type'));
        $this->assertSame([], SimilarityReportService::precedents(['C'], $history)['reasons']);
    }

    public function test_stesso_nome_su_account_diversi()
    {
        $history = [
            'A' => $this->person(['name' => 'Mario Rossi']),
            'B' => $this->person(['name' => 'rossi  MARIO']),
            'C' => $this->person(['name' => 'Maria']),
            'D' => $this->person(['name' => 'Maria']),
        ];
        $r = SimilarityReportService::sameNames(['A', 'B', 'C', 'D'], $history);

        $this->assertCount(1, $r);
        $this->assertSame('Stesso nome e cognome su 2 account diversi', $r[0]['title']);
        $this->assertSame([], SimilarityReportService::sameNames(['A', 'A', 'C'], $history));
    }

    public function test_domande_personali_e_di_opinione()
    {
        $topic = function (string $text, array $options = []) {
            return SimilarityReportService::topic(['text' => $text, 'options' => $options]);
        };

        $this->assertSame('age', $topic('Quanti anni hai?'));
        $this->assertSame('age', $topic('Età in anni compiuti:'));
        $this->assertSame('age', $topic('Age last birthday:'));
        $this->assertSame('region', $topic('In quale regione vivi?'));
        $this->assertSame('region', $topic('Which region do you live in?'));
        $this->assertSame('gender', $topic('Sei…?', ['Uomo', 'Donna']));
        $this->assertSame('children', $topic('Per favore, indica se hai figli'));
        $this->assertNull($topic('Quanto ti senti vicino a questi personaggi?', ['Per nulla', 'Molto']));
        $this->assertNull($topic('Quando sei in vacanza, quale di queste frasi ti rappresenta meglio?'));
        $this->assertNull($topic('Quanti anni di esperienza hai nel tuo campo attuale?'));
    }

    public function test_riconosce_eta_e_regione_dalle_risposte()
    {
        $questions = [
            1 => ['code' => 'Q2', 'text' => 'Quanti anni hai?', 'options' => []],
            2 => ['code' => 'area', 'text' => 'In quale regione vive?', 'options' => []],
            3 => ['code' => 'reg', 'text' => 'In quale regione vivi?', 'options' => []],
        ];
        $interviews = [];
        for ($i = 0; $i < 40; $i++) {
            $interviews[] = ['answers' => ['n1' => (string) (20 + $i), 'c2' => (string) ($i % 4), 'c3' => (string) ($i % 20)]];
        }

        $this->assertSame(['age' => 'n1', 'regions' => ['c3', 'c2']], SimilarityReportService::profileKeys($interviews, $questions));
        $this->assertSame(['age' => null, 'regions' => []], SimilarityReportService::profileKeys($interviews, []));
    }

    public function test_prima_gli_attivi_poi_i_piu_simili()
    {
        $row = function (string $iid, ?int $active, int $degree, bool $core = true) {
            return ['iid' => $iid, 'active' => $active, 'degree' => $degree, 'core' => $core];
        };
        $sorted = SimilarityReportService::sortMembers([$row('1', 8, 90), $row('2', 1, 55), $row('3', 1, 70), $row('4', 1, 40, false), $row('5', null, 80)]);

        $this->assertSame(['3', '2', '5', '1', '4'], array_column($sorted, 'iid'));
    }

    public function test_risposte_in_chiaro()
    {
        $parser = new InterviewSimilarityService();
        $make   = function (int $iid, array $body) use ($parser) {
            return $parser->parseInterview(array_merge(["2.0;P;S;{$iid};U{$iid};01/12/2026 10:00:00 CET;01/12/2026 10:10:00 CET;600;3;9;"], $body));
        };
        $questions = [
            1 => ['code' => 'Q1', 'text' => 'Colore?', 'options' => ['Rosso', 'Verde', 'Blu'], 'rows' => [], 'cols' => []],
            2 => ['code' => 'Q2', 'text' => 'Quali?', 'options' => ['A', 'B', 'C'], 'rows' => [], 'cols' => []],
            3 => ['code' => 'Q3', 'text' => 'Quanto?', 'options' => [], 'rows' => ['Marca X', 'Marca Y'], 'cols' => ['Poco', 'Molto']],
        ];
        $r = $this->service()->compareInterviews([
            $make(1, ['choice;1;3;2', 'choice;2;3;101;0', 'scale;3;2;2;1;0', 'open;4;Buono']),
            $make(2, ['choice;1;3;2', 'choice;2;3;010;1', 'scale;3;2;2;1;1', 'open;4;buono ']),
        ], $questions);

        $rows = $r['rows'];
        $this->assertSame(['1', '2'], $r['iids']);
        $this->assertSame(['Q1', 'Q2', 'Q3', 'Q3', 'Q4'], array_column($rows, 'code'));
        $this->assertSame([true, false, true, false, true], array_column($rows, 'equal'));
        $this->assertSame('Blu', $rows[0]['values'][0]['text']);
        $this->assertSame('A · C', $rows[1]['values'][0]['text']);
        $this->assertSame('Marca Y', $rows[3]['item']);
        $this->assertSame(['Poco', 'Molto'], array_column($rows[3]['values'], 'text'));
    }

    public function test_testo_domanda_ripulito()
    {
        $this->assertSame('Quanti anni hai?', SimilarityReportService::plain('<p>Quanti&nbsp;anni</p><b>hai?</b><script>x()</script> $(document).ready(function() {});'));
        $this->assertSame('Ti mostriamo vari aggettivi', SimilarityReportService::plain('$(window).load(function() {barColor(); });Ti mostriamo vari aggettivi'));
        $code = '$(document).ready(function() { $(\'.x\').fancybox();});';
        $this->assertSame('Quanto ti piace?', SimilarityReportService::plain($code . 'Quanto ti piace?' . $code . '$(window).load(function() {barMinus(); });'));
        $this->assertSame('Costa $ 5 (circa)', SimilarityReportService::plain('Costa $ 5 (circa)'));
    }
}
