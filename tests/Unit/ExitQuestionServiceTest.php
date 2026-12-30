<?php

namespace Tests\Unit;

use App\Services\ExitQuestionService;
use App\Services\PrimisApiService;
use PHPUnit\Framework\TestCase;

class ExitQuestionServiceTest extends TestCase
{
    const SOSPESA = 0;
    const SCREENOUT = 4;
    const QUOTAFULL = 5;
    const BLOCCATA = 7;

    private function resolve(int $status, int $system, array $answered, ?array $order = null): int
    {
        return (new ExitQuestionService($this->createMock(PrimisApiService::class)))->resolve($status, $system, $answered, $order ?? $this->order());
    }

    /** Come R2607123: la 21 viene dopo la 110, poi un ciclo di tre personaggi e la 135 */
    private function order(): array
    {
        $questions = [];
        foreach ([10 => 'q10', 50 => 'q40rec', 110 => 'Q9', 21 => 'q10des'] as $id => $code) {
            $questions[] = ['id' => $id, 'code' => $code];
        }
        foreach ([0, 1, 2] as $p) {
            $questions[] = ['id' => 1000 + 100 * $p + 3, 'code' => 'q11pers' . $p];
            $questions[] = ['id' => 1000 + 100 * $p + 5, 'code' => 'q11apers' . $p];
            $questions[] = ['id' => 1000 + 100 * $p + 30, 'code' => 'q11fpers' . $p];
        }
        $questions[] = ['id' => 135, 'code' => 'persSelez'];

        return ExitQuestionService::buildOrder($questions);
    }

    public function test_screenout_quota_e_bloccate_seguono_il_sistema()
    {
        $this->assertSame(50, $this->resolve(self::SCREENOUT, 50, [10, 21, 50]));
        $this->assertSame(1130, $this->resolve(self::QUOTAFULL, 1130, [10, 1103, 1130, 1203, 1230]));
        $this->assertSame(21, $this->resolve(self::BLOCCATA, 21, [10, 50, 110])); // vista, senza risposta
    }

    public function test_sospesa_vale_la_risposta_piu_avanti_nel_questionario()
    {
        $this->assertSame(110, $this->resolve(self::SOSPESA, 50, [10, 50, 110]));
        $this->assertSame(21, $this->resolve(self::SOSPESA, 50, [10, 21, 50, 110])); // non l'ultima riga
        $this->assertSame(135, $this->resolve(self::SOSPESA, 135, [10, 135, 1003, 1030]));
        $this->assertSame(50, $this->resolve(self::SOSPESA, 50, []));
    }

    public function test_sospesa_in_un_ciclo_casuale_vale_il_giro_rimasto_a_meta()
    {
        $this->assertSame(1105, $this->resolve(self::SOSPESA, 50, [50, 1003, 1030, 1103, 1105, 1203, 1230]));
        // Pagina 1109 non elencata: sta nel giro 1
        $this->assertSame(1109, $this->resolve(self::SOSPESA, 50, [50, 1003, 1030, 1103, 1105, 1109, 1203, 1230]));
        // Tutti i giri conclusi: non si sa quale fosse l'ultimo, resta la domanda finale del giro
        $this->assertSame(1230, $this->resolve(self::SOSPESA, 50, [50, 1003, 1030, 1203, 1230]));
    }

    public function test_senza_dato_di_sistema_o_senza_elenco()
    {
        $this->assertSame(21, $this->resolve(self::QUOTAFULL, 0, [10, 21, 110]));
        $this->assertSame(0, $this->resolve(self::QUOTAFULL, 0, []));
        $this->assertSame(50, $this->resolve(self::SOSPESA, 50, [50, 110], []));
        $this->assertSame(110, $this->resolve(self::QUOTAFULL, 0, [50, 110], []));
    }
}
