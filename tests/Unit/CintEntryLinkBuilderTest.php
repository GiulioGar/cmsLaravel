<?php

namespace Tests\Unit;

use App\Services\CintExchange\CintEntryLinkBuilder;
use App\Services\CintExchange\CintEntryLinkSigner;
use App\Services\CintExchange\CintInviteIdentity;
use App\Services\CintExchange\SurveyMatcher;
use Tests\TestCase;

/**
 * Entry Link individuale Cint Exchange. Chiavi, SID, email e ID fittizi; nessun database, nessuna API.
 *
 * Valori attesi non calcolati con PHP (17/12/2026):
 * - example@cint.com -> a4bb8623... e' l'esempio ufficiale della documentazione Cint (generating-api-entry-links);
 * - gli altri hash SHA-256 e le firme HMAC-SHA1 dei link completi sono stati calcolati con .NET
 *   (System.Security.Cryptography) sulle stringhe gia' composte a mano.
 */
class CintEntryLinkBuilderTest extends TestCase
{
    const PID_KEY = 'pid-key-di-prova-0123456789abcdef';
    const HASH_KEY = 'FAKE-HASH-KEY-456';
    const SID = '11111111-aaaa-4bbb-8ccc-222222222222';
    const LIVE = 'https://www.samplicio.us/s/default.aspx?SID=11111111-aaaa-4bbb-8ccc-222222222222&PID=';
    const PID = 'MB1_e0636f465f805e304221fee1f19d4fbf837969790847789c0adc10df67857b6e';   // U12345 con PID_KEY

    const EXAMPLE_HASH = 'a4bb8623dbdffc92d3115bc1edd93d57b56528e11b91bb8890759abfce467625';
    const GOOGLEMAIL_HASH = 'b1dd4aa5ffe1507d6883708fdf4f7a88d176b107097b541c6975a70e2b8ffbb8';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cint_exchange.pid_key' => self::PID_KEY, 'cint_exchange.hash_key' => self::HASH_KEY]);
    }

    private function builder(): CintEntryLinkBuilder
    {
        return new CintEntryLinkBuilder(new CintInviteIdentity(self::PID_KEY), new CintEntryLinkSigner(self::HASH_KEY));
    }

    /*
    |--------------------------------------------------------------------------
    | Link completo
    |--------------------------------------------------------------------------
    */

    public function test_link_completo_con_qualificazioni()
    {
        $link = $this->builder()->build(self::LIVE, 'U12345', 987654, ' John.Smith+promo@GoogleMail.com ',
            [43 => '2', 12429 => '9', 42 => '30', 12423 => 4]);

        $this->assertSame('https://www.samplicio.us/s/default.aspx?SID=' . self::SID
            . '&PID=' . self::PID . '&MID=CX1_987654&cint_email=' . self::GOOGLEMAIL_HASH
            . '&42=30&43=2&12423=4&12429=9&hash=v_DUtMUR6gn-F9M27yzt3y4xxrM', $link);
    }

    public function test_link_senza_qualificazioni_con_mid_bigint()
    {
        $link = $this->builder()->build(self::LIVE, 'u12345', '18446744073709551615', 'Example@Cint.com');

        $this->assertSame('https://www.samplicio.us/s/default.aspx?SID=' . self::SID
            . '&PID=' . self::PID . '&MID=CX1_18446744073709551615&cint_email=' . self::EXAMPLE_HASH
            . '&hash=sdcfLjmZAaVLi5PHIKitD_dhRv8', $link);
    }

    public function test_struttura_del_link()
    {
        $link = $this->builder()->build(self::LIVE, 'U12345', 5, 'mario.rossi@libero.it', [42 => '30', 43 => '1']);
        $query = parse_url($link, PHP_URL_QUERY);
        $names = array_map(function ($p) {
            return explode('=', $p, 2)[0];
        }, explode('&', $query));

        $this->assertSame(['SID', 'PID', 'MID', 'cint_email', '42', '43', 'hash'], $names);
        $this->assertSame(1, substr_count($link, 'PID='), 'il PID vuoto del LiveLink e\' sostituito, non duplicato');
        $this->assertStringEndsWith('&hash=' . substr($link, -27), $link);
        $this->assertStringNotContainsString('@', $link);
        $this->assertStringNotContainsString('mario', $link);
        $this->assertStringNotContainsString('U12345', $link);
        $this->assertLessThanOrEqual(CintEntryLinkBuilder::MAX_LENGTH, strlen($link));
    }

    public function test_firma_verificabile_sul_link_senza_hash()
    {
        $link = $this->builder()->build(self::LIVE, 'U12345', 5, 'a@b.it');
        $pos = strrpos($link, '&hash=');

        $signer = new CintEntryLinkSigner(self::HASH_KEY);
        $this->assertSame(substr($link, $pos + 6), $signer->hash(substr($link, 0, $pos + 1)));
    }

    public function test_deterministico_e_diverso_per_invito_e_utente()
    {
        $a = $this->builder()->build(self::LIVE, 'U12345', 5, 'a@b.it', [42 => '30']);

        $this->assertSame($a, $this->builder()->build(self::LIVE, 'U12345', 5, 'a@b.it', [42 => '30']));
        $this->assertNotSame($a, $this->builder()->build(self::LIVE, 'U12345', 6, 'a@b.it', [42 => '30']));
        $this->assertNotSame($a, $this->builder()->build(self::LIVE, 'U12346', 5, 'a@b.it', [42 => '30']));
    }

    public function test_chiavi_dalla_configurazione()
    {
        $this->assertSame(
            $this->builder()->build(self::LIVE, 'U12345', 987654, 'johnsmith@googlemail.com', [42 => '30', 43 => '2', 12423 => '4', 12429 => '9']),
            (new CintEntryLinkBuilder())->build(self::LIVE, 'U12345', 987654, 'johnsmith@googlemail.com', [42 => '30', 43 => '2', 12423 => '4', 12429 => '9'])
        );
    }

    public function test_da_risultato_di_cint_entry_link_service()
    {
        $result = ['ok' => true, 'status' => 'found', 'link' => ['live_link' => self::LIVE, 'live_sid' => self::SID]];

        $this->assertSame(
            $this->builder()->build(self::LIVE, 'U12345', 5, 'a@b.it'),
            $this->builder()->buildFromLinkResult($result, 'U12345', 5, 'a@b.it')
        );
        foreach ([['ok' => false, 'status' => 'absent', 'link' => null], ['ok' => true, 'link' => []], []] as $bad) {
            try {
                $this->builder()->buildFromLinkResult($bad, 'U12345', 5, 'a@b.it');
                $this->fail('risultato senza link accettato');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Risultato senza LiveLink valido.', $e->getMessage());
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | cint_email
    |--------------------------------------------------------------------------
    */

    public function test_esempi_ufficiali_cint_email()
    {
        foreach (['example@cint.com', 'ExaMplE@Cint.com', ' example@cint.com '] as $email) {
            $this->assertSame(self::EXAMPLE_HASH, CintEntryLinkBuilder::hashEmail($email), $email);
        }
    }

    public function test_regole_gmail()
    {
        $this->assertSame('johnsmith@gmail.com', CintEntryLinkBuilder::normalizeEmail('John.Smith@Gmail.com'));
        $this->assertSame('johnsmith@gmail.com', CintEntryLinkBuilder::normalizeEmail('j.o.h.n.smith+lista+2@gmail.com'));
        $this->assertSame('johnsmith@googlemail.com', CintEntryLinkBuilder::normalizeEmail(' John.Smith+promo@GoogleMail.com '));
        $this->assertSame('3586de92bb3636d0885a12eff961429a32e4ebd764b96f50d85d016f9338d586', CintEntryLinkBuilder::hashEmail('John.Smith+x@gmail.com'));
        $this->assertSame(self::GOOGLEMAIL_HASH, CintEntryLinkBuilder::hashEmail('johnsmith@googlemail.com'));
        // googlemail.com non diventa gmail.com: la specifica non lo prevede
        $this->assertNotSame(CintEntryLinkBuilder::hashEmail('johnsmith@gmail.com'), CintEntryLinkBuilder::hashEmail('johnsmith@googlemail.com'));
    }

    public function test_regole_gmail_solo_sui_domini_gmail()
    {
        $this->assertSame('mario.rossi+news@libero.it', CintEntryLinkBuilder::normalizeEmail('Mario.Rossi+News@Libero.it'));
        $this->assertSame('3d11124b291f4df9e0e9217cb3c5deef6025d834cf31cd87da26d163c56ea6ad', CintEntryLinkBuilder::hashEmail('Mario.Rossi+News@Libero.it'));
        $this->assertSame('john.smith@gmail.com.example.it', CintEntryLinkBuilder::normalizeEmail('John.Smith@gmail.com.example.it'));
        $this->assertSame('john.smith@notgmail.com', CintEntryLinkBuilder::normalizeEmail('John.Smith@notgmail.com'));
    }

    public function test_email_utf8()
    {
        $email = "Jos\u{C9}.P\u{C9}rez@Exempl\u{C9}.it";

        $this->assertSame("jos\u{E9}.p\u{E9}rez@exempl\u{E9}.it", CintEntryLinkBuilder::normalizeEmail($email));
        $this->assertSame('996b9e4649ed580957ab072053a49f6b89bb7d80acbc816f9a39c8863f18e9ec', CintEntryLinkBuilder::hashEmail($email));
    }

    public function test_email_non_valide()
    {
        $bad = ['', '   ', 'senzachiocciola', 'a@@b.it', 'a@b@c.it', '@b.it', 'a@', 'a@localhost', 'a@.b.it', 'a@b.it.', 'a@b..it',
            'a b@c.it', "a@b.it\x00", "a\t@b.it", "a@b\u{00A0}.it", "\xC3\x28@b.it", '+promo@gmail.com', '...@gmail.com', '.+x@googlemail.com'];
        foreach ($bad as $email) {
            try {
                CintEntryLinkBuilder::hashEmail($email);
                $this->fail('accettata: ' . json_encode($email));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Email non valida per cint_email.', $e->getMessage());
            }
        }
    }

    public function test_formato_hash_email()
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', CintEntryLinkBuilder::hashEmail('Qualcuno@Example.it'));
    }

    /*
    |--------------------------------------------------------------------------
    | Qualificazioni
    |--------------------------------------------------------------------------
    */

    public function test_qualificazioni_ordinate_multiple_e_senza_duplicati()
    {
        $this->assertSame(
            ['42=30', '43=2', '12425=7', '12425=8', '12429=9'],
            CintEntryLinkBuilder::qualificationParams(['12429' => '9', 12425 => ['7', '8', '7'], 43 => 2, 42 => '30'])
        );
    }

    public function test_valori_mancanti_omessi_non_inventati()
    {
        $this->assertSame(['42=30'], CintEntryLinkBuilder::qualificationParams([42 => '30', 43 => null, 12423 => '', 12425 => [], 12429 => [null]]));
        $this->assertSame([], CintEntryLinkBuilder::qualificationParams([]));

        $link = $this->builder()->build(self::LIVE, 'U12345', 5, 'a@b.it', [42 => '30', 43 => null]);
        $this->assertStringContainsString('&42=30&hash=', $link);
        $this->assertStringNotContainsString('43=', $link);
    }

    public function test_valori_di_survey_matcher_accettati_cosi_come_sono()
    {
        // stessa forma di SurveyMatcher::profileValues(): question_id => stringa o null
        $values = [SurveyMatcher::QUESTION_AGE => '45', SurveyMatcher::QUESTION_GENDER => null,
            12423 => '4', 12429 => '1', 12425 => null];

        $this->assertSame(['42=45', '12423=4', '12429=1'], CintEntryLinkBuilder::qualificationParams($values));
    }

    public function test_qualificazioni_non_mappate_o_non_valide()
    {
        $cases = [
            'domanda non mappata'  => [639 => '1'],
            'domanda SEL'          => [199411 => '1'],
            'nome invece di id'    => ['AGE' => '30'],
            'id con zero iniziale' => ['042' => '30'],
            'id negativo'          => [-42 => '30'],
            'precode testo'        => [42 => 'trenta'],
            'precode negativo'     => [42 => '-1'],
            'precode decimale'     => [42 => '30.5'],
            'precode float'        => [42 => 30.0],
            'precode con &'        => [42 => '30&hash=x'],
            'precode con spazio'   => [42 => '30 '],
            'precode booleano'     => [43 => true],
            'precode annidato'     => [43 => [['1']]],
            'troppi valori'        => [12425 => array_map('strval', range(1, 51))],
        ];
        foreach ($cases as $case => $q) {
            try {
                CintEntryLinkBuilder::qualificationParams($q);
                $this->fail("accettata: $case");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage(), $case);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | LiveLink, identificativi e lunghezza
    |--------------------------------------------------------------------------
    */

    public function test_live_link_non_validi()
    {
        $cases = [
            'host diverso'       => 'https://evil.example.com/s/default.aspx?SID=' . self::SID . '&PID=',
            'http'               => 'http://www.samplicio.us/s/default.aspx?SID=' . self::SID . '&PID=',
            'senza SID'          => 'https://www.samplicio.us/s/default.aspx?PID=',
            'SID non GUID'       => 'https://www.samplicio.us/s/default.aspx?SID=123&PID=',
            'PID gia presente'   => self::LIVE . 'ALTRO',
            'MID gia presente'   => self::LIVE . '&MID=x',
            'email presente'     => self::LIVE . '&cint_email=x',
            'hash presente'      => self::LIVE . '&hash=x',
            'HASH maiuscolo'     => self::LIVE . '&HASH=x',
            'MAID presente'      => self::LIVE . '&MAID=x',
            'qualificazione'     => self::LIVE . '&42=30',
            'TestLink'           => 'https://www.samplicio.us/s/default.aspx?SID=' . self::SID . '&FIRID=ABCD1234&SUMSTAT=1&PID=TEST',
        ];
        foreach ($cases as $case => $live) {
            try {
                $this->builder()->build($live, 'U12345', 5, 'a@b.it');
                $this->fail("accettato: $case");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('LiveLink non valido', $e->getMessage(), $case);
            }
        }
    }

    public function test_live_link_senza_pid_vuoto_e_altri_parametri_cint_conservati()
    {
        $link = $this->builder()->build('https://www.samplicio.us/s/default.aspx?SID=' . self::SID . '&ABC=1', 'U12345', 5, 'a@b.it');

        $this->assertStringStartsWith('https://www.samplicio.us/s/default.aspx?SID=' . self::SID . '&ABC=1&PID=' . self::PID . '&MID=CX1_5&', $link);
    }

    public function test_identificativi_non_validi()
    {
        foreach ([['U 1', 5], ['', 5], ['U12345', 0], ['U12345', '01'], ['U12345', '18446744073709551616']] as $case) {
            try {
                $this->builder()->build(self::LIVE, $case[0], $case[1], 'a@b.it');
                $this->fail('accettato: ' . json_encode($case));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringNotContainsString('a@b.it', $e->getMessage());
            }
        }
    }

    public function test_chiavi_mancanti()
    {
        config(['cint_exchange.pid_key' => null]);
        try {
            (new CintEntryLinkBuilder(null, new CintEntryLinkSigner(self::HASH_KEY)))->build(self::LIVE, 'U12345', 5, 'a@b.it');
            $this->fail('PID senza chiave');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('CINT_EXCHANGE_PID_KEY', $e->getMessage());
        }

        config(['cint_exchange.pid_key' => self::PID_KEY, 'cint_exchange.hash_key' => null]);
        $this->expectException(\RuntimeException::class);
        (new CintEntryLinkBuilder(new CintInviteIdentity(self::PID_KEY)))->build(self::LIVE, 'U12345', 5, 'a@b.it');
    }

    public function test_limite_1999_caratteri()
    {
        // parametro extra del LiveLink usato per riempire lo spazio fino al limite esatto
        $live = function ($n) {
            return 'https://www.samplicio.us/s/default.aspx?SID=' . self::SID . '&X=' . str_repeat('a', $n) . '&PID=';
        };
        $q = [42 => '30', 43 => '2', 12425 => ['7', '8']];
        $base = strlen($this->builder()->build($live(0), 'U12345', 5, 'a@b.it', $q));
        $n = CintEntryLinkBuilder::MAX_LENGTH - $base;

        $this->assertSame(1999, strlen($this->builder()->build($live($n), 'U12345', 5, 'a@b.it', $q)));

        try {
            $this->builder()->build($live($n + 1), 'U12345', 5, 'a@b.it', $q);
            $this->fail('link di 2000 caratteri accettato');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Entry Link troppo lungo: oltre 1999 caratteri.', $e->getMessage());
        }
    }

    public function test_link_entro_1999_anche_con_tutte_le_qualificazioni_reali()
    {
        $link = $this->builder()->build(self::LIVE, 'U12345', '18446744073709551615', 'un.indirizzo.molto.lungo@dominio-lungo.example.it',
            [42 => '99', 43 => '2', 12423 => '5', 12429 => '21', 12425 => '107']);

        $this->assertLessThan(400, strlen($link));
    }
}
