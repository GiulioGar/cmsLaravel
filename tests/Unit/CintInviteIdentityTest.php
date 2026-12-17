<?php

namespace Tests\Unit;

use App\Services\CintExchange\CintInviteIdentity;
use Tests\TestCase;

/**
 * PID e MID degli inviti Cint Exchange. Chiavi fittizie; nessun database, nessuna API.
 * I PID attesi non sono calcolati con PHP: sono stati ottenuti il 17/12/2026 con
 * System.Security.Cryptography.HMACSHA256 di .NET (UTF-8, esadecimale minuscolo).
 */
class CintInviteIdentityTest extends TestCase
{
    const KEY = 'pid-key-di-prova-0123456789abcdef';
    const OTHER_KEY = 'altra-chiave-pid-0123456789abcdefgh';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cint_exchange.pid_key' => self::KEY, 'cint_exchange.hash_key' => 'FAKE-HASH-KEY-456']);
    }

    private function identity(string $key = self::KEY): CintInviteIdentity
    {
        return new CintInviteIdentity($key);
    }

    /*
    |--------------------------------------------------------------------------
    | PID
    |--------------------------------------------------------------------------
    */

    public function test_pid_vettori_verificati_indipendentemente()
    {
        $id = $this->identity();

        $this->assertSame('MB1_e0636f465f805e304221fee1f19d4fbf837969790847789c0adc10df67857b6e', $id->pid('U12345'));
        $this->assertSame('MB1_3d1209dae60c0ff44d4025f72861bb75b87047172f62ee0cf072f3bb40880d0b', $id->pid('ABC'));
        $this->assertSame('MB1_0a8e7d261fab961d1c0a90d2c8c201b48ac268d98b64034aabacad08a5f0231d', $id->pid('9999999999'));
        $this->assertSame('MB1_6f6819fc5be5db2b078be07ffbf56bfbc60a92a76748884cd5fe38fc1b23027e', $this->identity(self::OTHER_KEY)->pid('U12345'));
    }

    public function test_pid_stabile_e_chiave_dalla_configurazione()
    {
        $a = $this->identity()->pid('U12345');

        $this->assertSame($a, $this->identity()->pid('U12345'));
        $this->assertSame($a, (new CintInviteIdentity())->pid('U12345'));
        $this->assertSame($this->identity()->pid('12345'), $this->identity()->pid(12345));
    }

    public function test_pid_segue_l_uguaglianza_mysql_sulle_maiuscole()
    {
        // latin1_swedish_ci: u12345 e U12345 sono lo stesso iscritto
        $this->assertSame($this->identity()->pid('U12345'), $this->identity()->pid('u12345'));
        $this->assertSame('U12345', CintInviteIdentity::normalizeUserId('u12345'));
    }

    public function test_pid_unici_su_molti_utenti()
    {
        $seen = [];
        $id = $this->identity();
        for ($i = 1; $i <= 20000; $i++) {
            $seen[$id->pid((string) $i)] = true;
            $seen[$id->pid('U' . $i)] = true;
        }
        $this->assertCount(40000, $seen);
    }

    public function test_pid_dipende_dalla_chiave()
    {
        $this->assertNotSame($this->identity()->pid('U12345'), $this->identity(self::OTHER_KEY)->pid('U12345'));
    }

    public function test_formato_e_lunghezza_pid()
    {
        $pid = $this->identity()->pid('U12345');

        $this->assertSame(CintInviteIdentity::PID_LENGTH, strlen($pid));
        $this->assertLessThanOrEqual(CintInviteIdentity::MAX_LENGTH, strlen($pid));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_]+$/', $pid);
        $this->assertTrue(CintInviteIdentity::isValidPid($pid));
        // pseudonimo: lo user_id non compare
        $this->assertStringNotContainsString('U12345', $pid);
    }

    public function test_verifica_pid()
    {
        $id = $this->identity();
        $pid = $id->pid('U12345');

        $this->assertTrue($id->verifyPid('U12345', $pid));
        $this->assertTrue($id->verifyPid('u12345', $pid));
        $this->assertFalse($id->verifyPid('U12346', $pid));
        $this->assertFalse($this->identity(self::OTHER_KEY)->verifyPid('U12345', $pid));
        foreach ([null, '', strtoupper($pid), substr($pid, 0, -1), $pid . '0', 'MB2_' . substr($pid, 4), ' ' . $pid, $pid . "\n", ['x']] as $bad) {
            $this->assertFalse($id->verifyPid('U12345', $bad), var_export($bad, true));
        }
        $this->assertFalse($id->verifyPid('utente non valido', $pid));
    }

    public function test_user_id_non_validi()
    {
        foreach (['', ' ', 'U1 ', ' U1', "U1\n", 'U 1', '12345678901', "U\u{E0}1", "U\x00", null, 1.5, [], true, -0.0] as $bad) {
            try {
                $this->identity()->pid($bad);
                $this->fail('accettato: ' . var_export($bad, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('user_id non valido per il PID.', $e->getMessage());
            }
        }
    }

    public function test_chiave_pid_mancante_corta_o_uguale_alla_hash_key()
    {
        $cases = [
            'mancante' => [null, 'non configurata'],
            'vuota'    => ['', 'non configurata'],
            'spazi'    => [str_repeat(' ', 40), 'non configurata'],
            'corta'    => [str_repeat('k', 31), 'troppo corta'],
            'hash key' => ['FAKE-HASH-KEY-456-lunga-abbastanza-0123', 'diversa dalla Hash Key'],
        ];
        foreach ($cases as $case => $item) {
            list($key, $message) = $item;
            config(['cint_exchange.pid_key' => $key]);
            if ($case === 'hash key') {
                config(['cint_exchange.hash_key' => $key]);
            }
            try {
                (new CintInviteIdentity())->pid('U12345');
                $this->fail("chiave accettata: $case");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $case);
                if (is_string($key) && trim($key) !== '') {
                    $this->assertStringNotContainsString($key, $e->getMessage());
                    $this->assertStringNotContainsString($key, $e->getTraceAsString());
                }
            }
        }
        $this->assertSame(32, strlen(str_repeat('k', 32)));
        $this->assertTrue(CintInviteIdentity::isValidPid((new CintInviteIdentity(str_repeat('k', 32)))->pid('U1')));
    }

    public function test_chiave_nascosta_nei_dump()
    {
        $id = $this->identity();
        ob_start();
        var_dump($id);
        $dump = ob_get_clean();

        $this->assertStringNotContainsString(self::KEY, $dump);
        $this->assertStringNotContainsString(self::KEY, print_r($id, true));
    }

    /*
    |--------------------------------------------------------------------------
    | MID
    |--------------------------------------------------------------------------
    */

    public function test_mid_e_decodifica()
    {
        $this->assertSame('CX1_1', CintInviteIdentity::mid(1));
        $this->assertSame('CX1_987654', CintInviteIdentity::mid(987654));
        $this->assertSame('CX1_987654', CintInviteIdentity::mid('987654'));
        $this->assertSame('987654', CintInviteIdentity::inviteIdFromMid('CX1_987654'));
        $this->assertSame('1', CintInviteIdentity::inviteIdFromMid(CintInviteIdentity::mid(1)));
        $this->assertTrue(CintInviteIdentity::isValidMid('CX1_42'));
    }

    public function test_mid_funziona_senza_chiave_pid()
    {
        config(['cint_exchange.pid_key' => null]);

        $this->assertSame('CX1_5', CintInviteIdentity::mid(5));
        $this->assertSame('5', CintInviteIdentity::inviteIdFromMid('CX1_5'));
    }

    public function test_mid_bigint_senza_perdita_di_precisione()
    {
        $max = '18446744073709551615';              // BIGINT UNSIGNED massimo, oltre PHP_INT_MAX
        $big = '9007199254740993';                  // 2^53 + 1: un float lo arrotonderebbe
        $phpMax = (string) PHP_INT_MAX;

        $this->assertSame('CX1_' . $max, CintInviteIdentity::mid($max));
        $this->assertSame($max, CintInviteIdentity::inviteIdFromMid('CX1_' . $max));
        $this->assertSame($big, CintInviteIdentity::inviteIdFromMid(CintInviteIdentity::mid($big)));
        $this->assertSame('CX1_' . $phpMax, CintInviteIdentity::mid(PHP_INT_MAX));
        $this->assertSame('9223372036854775808', CintInviteIdentity::inviteIdFromMid('CX1_9223372036854775808'));
        $this->assertIsString(CintInviteIdentity::inviteIdFromMid('CX1_7'));

        // oltre BIGINT UNSIGNED: rifiutato, anche se di 20 cifre
        $this->assertNull(CintInviteIdentity::inviteIdFromMid('CX1_18446744073709551616'));
        $this->assertNull(CintInviteIdentity::inviteIdFromMid('CX1_99999999999999999999'));
        $this->assertNull(CintInviteIdentity::inviteIdFromMid('CX1_100000000000000000000'));
        $this->assertLessThanOrEqual(CintInviteIdentity::MAX_LENGTH, strlen(CintInviteIdentity::mid($max)));
    }

    public function test_mid_univoci_e_reversibili()
    {
        $seen = [];
        for ($i = 1; $i <= 20000; $i++) {
            $mid = CintInviteIdentity::mid($i);
            $seen[$mid] = true;
            $this->assertSame((string) $i, CintInviteIdentity::inviteIdFromMid($mid));
        }
        $this->assertCount(20000, $seen);
    }

    public function test_formato_mid()
    {
        $mid = CintInviteIdentity::mid('18446744073709551615');

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_]+$/', $mid);
        $this->assertSame(24, strlen($mid));
    }

    public function test_mid_non_validi_in_decodifica()
    {
        $bad = [
            null, '', 'CX1_', 'CX1_0', 'CX1_00', 'CX1_012', 'CX1_-1', 'CX1_+1', 'CX1_1.0', 'CX1_1e3', 'CX1_0x1A',
            'CX1_ 1', 'CX1_1 ', ' CX1_1', "CX1_1\n", 'CX1_1a', 'cx1_1', 'CX2_1', 'CX1-1', 'CX11', '1', 'MB1_1',
            'CX1_' . str_repeat('9', 200), "CX1_\u{0661}", 1, 1.0, ['CX1_1'], true,
        ];
        foreach ($bad as $mid) {
            $this->assertNull(CintInviteIdentity::inviteIdFromMid($mid), var_export($mid, true));
            $this->assertFalse(CintInviteIdentity::isValidMid($mid), var_export($mid, true));
        }
    }

    public function test_id_invito_non_validi_in_codifica()
    {
        foreach ([0, -1, '0', '-1', '01', '1.5', 1.0, 1.5, '', ' 1', '1e3', '18446744073709551616', null, true, [], '１'] as $bad) {
            try {
                CintInviteIdentity::mid($bad);
                $this->fail('accettato: ' . var_export($bad, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('ID invito non valido per il MID.', $e->getMessage());
            }
        }
    }

    public function test_pid_e_mid_non_si_confondono()
    {
        $pid = $this->identity()->pid('U12345');

        $this->assertNull(CintInviteIdentity::inviteIdFromMid($pid));
        $this->assertFalse(CintInviteIdentity::isValidPid(CintInviteIdentity::mid(1)));
    }
}
