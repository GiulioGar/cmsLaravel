<?php

namespace Tests\Feature;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintInviteAccessLink;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Link pubblici individuali degli inviti (CintInviteAccessLink): validita', stabilita' e resistenza alla manomissione.
 * Schema usa e getta con le tabelle Cint delle migration; nessuna chiamata API, nessun accesso a millebytesdb.
 */
class CintInviteAccessLinkTest extends TestCase
{
    const SCHEMA = 'cms_cintx_access_test';
    const KEY = 'access-link-key-di-prova-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cint_exchange.access_link_key' => self::KEY,
            'cint_exchange.hash_key' => 'FAKE-HASH-KEY-456',
            'cint_exchange.pid_key' => 'pid-key-di-prova-0123456789abcdef',
            'cint_exchange.redirect_bridge.key' => 'bridge-key-di-prova-0123456789abcdefXYZ',
            'cint_exchange.api_key' => 'FAKE-API-KEY',
        ]);
        $base = config('database.connections.mysql');
        try {
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
            DB::connection('mysql')->statement('CREATE DATABASE `' . self::SCHEMA . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            $this->markTestSkipped('MySQL locale non disponibile per lo schema di test: ' . get_class($e));
        }
        config(['database.connections.cintx_access' => array_merge($base, ['database' => self::SCHEMA])]);
        config(['database.default' => 'cintx_access']);
        DB::purge('cintx_access');

        require_once base_path('database/migrations/2026_12_16_000001_create_cint_sample_tables.php');
        require_once base_path('database/migrations/2026_12_17_000001_rename_cint_invites_to_cint_exchange_invites.php');
        require_once base_path('database/migrations/2026_12_17_000002_add_credit_columns_to_cint_exchange_invites.php');
        (new \CreateCintSampleTables())->up();
        (new \RenameCintInvitesToCintExchangeInvites())->up();
        (new \AddCreditColumnsToCintExchangeInvites())->up();
    }

    protected function tearDown(): void
    {
        try {
            DB::purge('cintx_access');
            DB::connection('mysql')->statement('DROP DATABASE IF EXISTS `' . self::SCHEMA . '`');
        } catch (\Throwable $e) {
            // schema mai creato
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ supporto

    private function links(string $key = self::KEY): CintInviteAccessLink
    {
        return new CintInviteAccessLink($key);
    }

    private function invite(string $userId = 'U1', int $surveyId = 86470326, array $attrs = []): string
    {
        $batchId = (int) DB::table('cint_sample_batches')->insertGetId([
            'status' => 3, 'expires_at' => CintClock::sql(), 'created_at' => CintClock::sql(), 'sent_at' => CintClock::sql(),
        ]);
        $row = array_merge(['batch_id' => $batchId, 'survey_id' => $surveyId, 'user_id' => $userId,
            'created_at' => '2026-12-18 10:00:00', 'sent_at' => null], $attrs);
        DB::table('cint_exchange_invites')->insert($row);

        return isset($attrs['id']) ? (string) $attrs['id'] : (string) DB::table('cint_exchange_invites')->max('id');
    }

    private function row(string $id)
    {
        return DB::table('cint_exchange_invites')->where('id', $id)->first();
    }

    private function token(string $id): string
    {
        return $this->links()->token($this->row($id));
    }

    private function snapshot(): array
    {
        return DB::table('cint_exchange_invites')->orderBy('id')->get()->map(function ($r) {
            return (array) $r;
        })->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Formato e contenuto
    |--------------------------------------------------------------------------
    */

    public function test_formato_del_link_e_nessun_dato_personale()
    {
        $id = $this->invite('ABC123XYZ9', 86470326);
        $url = $this->links()->url($this->row($id));

        $this->assertStringStartsWith('https://cint.millebytes.com/start.php?token=cxa1.' . $id . '.', $url);
        $token = substr($url, strlen('https://cint.millebytes.com/start.php?token='));
        $this->assertMatchesRegularExpression('/^cxa1\.[1-9][0-9]*\.[A-Za-z0-9_-]{43}\z/', $token);
        $this->assertSame(rawurlencode($token), $token, 'nessuna codifica necessaria nel link');
        foreach (['ABC123XYZ9', 'abc123xyz9', '86470326', '2026-12-18', self::KEY] as $secret) {
            $this->assertStringNotContainsString($secret, $url);
        }
        $this->assertSame($id, CintInviteAccessLink::parse($token));
    }

    public function test_firma_di_riferimento()
    {
        $id = $this->invite('U1', 555);
        $r = $this->row($id);
        $message = 'cxa1|' . $id . '|' . $r->batch_id . '|555|U1|2026-12-18 10:00:00';
        $expected = 'cxa1.' . $id . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', $message, self::KEY, true)), '+/', '-_'), '=');

        $this->assertSame($expected, $this->token($id));
    }

    /*
    |--------------------------------------------------------------------------
    | Validita'
    |--------------------------------------------------------------------------
    */

    public function test_validazione_restituisce_l_invito_senza_scrivere()
    {
        $id = $this->invite();
        $this->invite('U2');
        $before = $this->snapshot();

        $r = $this->links()->validate($this->token($id));

        $this->assertTrue($r['ok']);
        $this->assertNull($r['reason']);
        $this->assertSame($id, (string) $r['invite']->id);
        $this->assertSame('U1', $r['invite']->user_id);
        $this->assertNull($r['invite']->sent_at, 'stato di invio non toccato');
        $this->assertSame($before, $this->snapshot());

        $this->assertTrue($this->links()->validateUrl($this->links()->url($this->row($id)))['ok']);
    }

    public function test_link_di_un_invito_inesistente_o_cancellato()
    {
        $id = $this->invite();
        $token = $this->token($id);
        DB::table('cint_exchange_invites')->where('id', $id)->delete();

        $this->assertSame(CintInviteAccessLink::R_NOT_FOUND, $this->links()->validate($token)['reason']);
        $this->assertNull($this->links()->urlFor($id));
    }

    public function test_id_riassegnato_a_un_altro_invito_non_valida_il_vecchio_link()
    {
        $id = $this->invite('U1', 100);
        $token = $this->token($id);
        DB::table('cint_exchange_invites')->where('id', $id)->delete();
        $this->invite('U2', 100, ['id' => $id]);   // stesso ID, altro utente

        $r = $this->links()->validate($token);
        $this->assertFalse($r['ok']);
        $this->assertSame(CintInviteAccessLink::R_SIGNATURE, $r['reason']);
        $this->assertNotSame($token, $this->token($id));
    }

    public function test_id_bigint_senza_perdita_di_precisione()
    {
        $big = '9007199254740993';   // oltre la precisione dei float
        $this->invite('U1', 100, ['id' => $big]);

        $token = $this->token($big);
        $this->assertStringStartsWith('cxa1.' . $big . '.', $token);
        $r = $this->links()->validate($token);
        $this->assertTrue($r['ok']);
        $this->assertSame($big, (string) $r['invite']->id);
        $this->assertSame([$big => $this->links()->url($this->row($big))], $this->links()->urlsFor([$big]));
    }

    /*
    |--------------------------------------------------------------------------
    | Stabilita'
    |--------------------------------------------------------------------------
    */

    public function test_stesso_invito_stesso_link_anche_dopo_invio_esito_e_accredito()
    {
        $id = $this->invite();
        $first = $this->links()->url($this->row($id));

        $this->assertSame($first, $this->links()->url($this->row($id)), 'seconda esportazione');
        $this->assertSame($first, (new CintInviteAccessLink())->url($this->row($id)), 'nuova istanza, chiave da config');
        $this->assertSame($first, $this->links()->urlFor($id));
        $this->assertSame($first, $this->links()->urlFor((int) $id));

        DB::table('cint_exchange_invites')->where('id', $id)->update([
            'sent_at' => CintClock::sql(), 'outcome' => 2, 'outcome_at' => CintClock::sql(), 'credit_status' => 2,
        ]);
        $this->assertSame($first, $this->links()->url($this->row($id)));
        $this->assertTrue($this->links()->validateUrl($first)['ok']);
    }

    public function test_inviti_diversi_link_diversi()
    {
        $ids = [$this->invite('U1', 100), $this->invite('U1', 101), $this->invite('U2', 100)];
        $urls = array_map(function ($id) {
            return $this->links()->url($this->row($id));
        }, $ids);

        $this->assertCount(3, array_unique($urls));
        $this->assertCount(3, array_unique(array_map(function ($u) {
            return substr($u, -43);
        }, $urls)), 'anche le firme sono diverse');
    }

    public function test_link_in_blocco_per_le_esportazioni()
    {
        $a = $this->invite('U1', 100);
        $b = $this->invite('U2', 100);
        $c = $this->invite('U3', 100);

        $urls = $this->links()->urlsFor([$c, $a, 'x', '0', 999999, $a, (int) $b]);

        $this->assertSame([$c, $a, $b], array_map('strval', array_keys($urls)), 'ordine della richiesta, duplicati e non validi ignorati');
        foreach ($urls as $id => $url) {
            $this->assertSame($this->links()->url($this->row((string) $id)), $url);
        }
        $this->assertSame([], $this->links()->urlsFor([]));
    }

    /*
    |--------------------------------------------------------------------------
    | Manomissione
    |--------------------------------------------------------------------------
    */

    public function test_token_manomessi_rifiutati()
    {
        $id = $this->invite('U1', 100);
        $other = $this->invite('U2', 100);
        $token = $this->token($id);
        $sig = substr($token, -43);
        $flip = function ($s, $pos) {
            $s[$pos] = $s[$pos] === 'A' ? 'B' : 'A';

            return $s;
        };

        $cases = [
            'firma con un carattere cambiato'  => [$flip($token, strlen($token) - 1), CintInviteAccessLink::R_SIGNATURE],
            'firma con il primo carattere'     => [$flip($token, strlen($token) - 43), CintInviteAccessLink::R_SIGNATURE],
            'firma di un altro invito'         => ['cxa1.' . $id . '.' . substr($this->token($other), -43), CintInviteAccessLink::R_SIGNATURE],
            'id di un altro invito'            => ['cxa1.' . $other . '.' . $sig, CintInviteAccessLink::R_SIGNATURE],
            'firma maiuscola'                  => ['cxa1.' . $id . '.' . strtoupper($sig), null],
            'firma troncata'                   => [substr($token, 0, -1), CintInviteAccessLink::R_MALFORMED],
            'firma allungata'                  => [$token . 'A', CintInviteAccessLink::R_MALFORMED],
            'versione diversa'                 => ['cxa2.' . $id . '.' . $sig, CintInviteAccessLink::R_MALFORMED],
            'versione maiuscola'               => ['CXA1.' . $id . '.' . $sig, CintInviteAccessLink::R_MALFORMED],
            'id con zero iniziale'             => ['cxa1.0' . $id . '.' . $sig, CintInviteAccessLink::R_MALFORMED],
            'id con segno'                     => ['cxa1.+' . $id . '.' . $sig, CintInviteAccessLink::R_MALFORMED],
            'id zero'                          => ['cxa1.0.' . $sig, CintInviteAccessLink::R_MALFORMED],
            'id oltre BIGINT'                  => ['cxa1.18446744073709551616.' . $sig, CintInviteAccessLink::R_MALFORMED],
            'id inesistente'                   => ['cxa1.999999.' . $sig, CintInviteAccessLink::R_NOT_FOUND],
            'spazio finale'                    => [$token . ' ', CintInviteAccessLink::R_MALFORMED],
            'a capo finale'                    => [$token . "\n", CintInviteAccessLink::R_MALFORMED],
            'padding Base64'                   => [$token . '=', CintInviteAccessLink::R_MALFORMED],
            'Base64 standard'                  => ['cxa1.' . $id . '.' . strtr($sig, '-_', '+/'), null],
            'codificato nell\'URL'             => [rawurlencode('cxa1.' . $id) . '%2E' . $sig, CintInviteAccessLink::R_MALFORMED],
            'vuoto'                            => ['', CintInviteAccessLink::R_MALFORMED],
            'enorme'                           => [str_repeat('a', 10000), CintInviteAccessLink::R_MALFORMED],
            'unicode'                          => ['cxa1.' . $id . '.' . substr($sig, 0, 42) . 'é', CintInviteAccessLink::R_MALFORMED],
        ];
        foreach ($cases as $name => list($tampered, $reason)) {
            if ($tampered === $token) {
                continue;   // la mutazione non ha cambiato nulla (es. firma gia' maiuscola)
            }
            $r = $this->links()->validate($tampered);
            $this->assertFalse($r['ok'], $name);
            $this->assertNull($r['invite'], $name);
            if ($reason !== null) {
                $this->assertSame($reason, $r['reason'], $name);
            }
        }
        foreach ([null, 123, ['cxa1'], true, 1.5] as $bad) {
            $this->assertSame(CintInviteAccessLink::R_MALFORMED, $this->links()->validate($bad)['reason'], var_export($bad, true));
        }
        $this->assertTrue($this->links()->validate($token)['ok'], 'l\'originale resta valido');
    }

    public function test_campi_firmati_modificati_invalidano_il_link()
    {
        foreach (['user_id' => 'U9', 'survey_id' => 999, 'created_at' => '2026-12-18 10:00:01'] as $column => $value) {
            $id = $this->invite('U' . strlen($column), 200 + strlen($column));
            $token = $this->token($id);
            DB::table('cint_exchange_invites')->where('id', $id)->update([$column => $value]);
            $this->assertSame(CintInviteAccessLink::R_SIGNATURE, $this->links()->validate($token)['reason'], $column);
        }
        $id = $this->invite('UB', 300);
        $token = $this->token($id);
        $otherBatch = (int) DB::table('cint_sample_batches')->insertGetId(['status' => 3, 'expires_at' => CintClock::sql(), 'created_at' => CintClock::sql()]);
        DB::table('cint_exchange_invites')->where('id', $id)->update(['batch_id' => $otherBatch]);
        $this->assertSame(CintInviteAccessLink::R_SIGNATURE, $this->links()->validate($token)['reason'], 'batch_id');
    }

    public function test_url_completo_solo_nella_forma_esatta()
    {
        $id = $this->invite();
        $token = $this->token($id);
        $base = 'https://cint.millebytes.com/start.php?token=';

        foreach ([
            'http://cint.millebytes.com/start.php?token=' . $token,
            'https://CINT.millebytes.com/start.php?token=' . $token,
            'https://cint.millebytes.com.evil.example/start.php?token=' . $token,
            'https://cint.millebytes.com/complete_it.php?token=' . $token,
            'https://cint.millebytes.com/start.php?x=1&token=' . $token,
            $base . $token . '&token=' . $token,
            $base . $token . '&x=1',
            $base . $token . '#frammento',
            'https://cint.millebytes.com/start.php?TOKEN=' . $token,
            $token,
            null,
        ] as $url) {
            $this->assertFalse($this->links()->validateUrl($url)['ok'], var_export($url, true));
        }
        $this->assertTrue($this->links()->validateUrl($base . $token)['ok']);
    }

    /*
    |--------------------------------------------------------------------------
    | Chiave
    |--------------------------------------------------------------------------
    */

    public function test_altra_chiave_link_non_valido()
    {
        $id = $this->invite();
        $token = $this->token($id);

        $other = $this->links(strrev(self::KEY));
        $this->assertSame(CintInviteAccessLink::R_SIGNATURE, $other->validate($token)['reason']);
        $this->assertNotSame($token, $other->token($this->row($id)));
    }

    public function test_chiave_mancante_debole_o_condivisa_rifiutata_senza_esporla()
    {
        $id = $this->invite();
        $row = $this->row($id);
        $shared = [
            'Hash Key'     => ['cint_exchange.hash_key', str_repeat('h', 40)],
            'chiave PID'   => ['cint_exchange.pid_key', str_repeat('p', 40)],
            'chiave ponte' => ['cint_exchange.redirect_bridge.key', str_repeat('b', 40)],
            'API Key'      => ['cint_exchange.api_key', str_repeat('a', 40)],
        ];
        $keys = ['' => null, 'breve' => 'k3y-7x', 'spazi' => ' ' . self::KEY];
        foreach ($shared as $name => list($config, $value)) {
            config([$config => $value]);
            $keys[$name] = $value;
        }
        foreach ($keys as $name => $key) {
            $links = new CintInviteAccessLink($key);
            foreach (['token' => function () use ($links, $row) {
                $links->token($row);
            }, 'validate' => function () use ($links) {
                $links->validate('cxa1.1.' . str_repeat('A', 43));
            }, 'urlsFor' => function () use ($links, $id) {
                $links->urlsFor([$id]);
            }] as $op => $call) {
                try {
                    $call();
                    $this->fail("$name/$op: attesa RuntimeException");
                } catch (\RuntimeException $e) {
                    if (is_string($key) && $key !== '') {
                        $this->assertStringNotContainsString($key, $e->getMessage(), "$name/$op");
                    }
                }
            }
        }
        $this->assertStringNotContainsString(self::KEY, print_r($this->links(), true));
    }

    public function test_invito_incompleto_rifiutato()
    {
        foreach ([
            ['id' => 1, 'batch_id' => 1, 'survey_id' => 1, 'user_id' => 'U1'],
            ['id' => 1, 'batch_id' => 1, 'survey_id' => 1, 'user_id' => '', 'created_at' => '2026-12-18 10:00:00'],
            ['id' => 1, 'batch_id' => 1, 'survey_id' => 1, 'user_id' => 'U|1', 'created_at' => '2026-12-18 10:00:00'],
            ['id' => 0, 'batch_id' => 1, 'survey_id' => 1, 'user_id' => 'U1', 'created_at' => '2026-12-18 10:00:00'],
            ['id' => 1, 'batch_id' => 1, 'survey_id' => 1, 'user_id' => 'U1', 'created_at' => '18/12/2026'],
            'non un invito',
        ] as $i => $bad) {
            try {
                $this->links()->token($bad);
                $this->fail("caso $i: attesa InvalidArgumentException");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringNotContainsString('U1', $e->getMessage());
            }
        }
    }
}
