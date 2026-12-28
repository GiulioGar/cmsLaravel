<?php

/**
 * Durata del webhook Respondent Outcomes con messaggi simulati: ponte, firma, kernel e store su uno schema usa e getta.
 * Uso: php benchmark_webhook.php [numero di messaggi ...] (default: 100 1000). Nessuna chiamata HTTP, mai millebytesdb.
 * Per ogni dimensione: primo invio (sessioni nuove), nuovo invio identico (duplicati), aggiornamento delle stesse sessioni.
 */

use App\Http\CintRespondentOutcomeBridge;
use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintInviteIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$base = dirname(__DIR__, 3);
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();

$schema = 'cms_cintx_ro_bench';
$sizes = array_map('intval', array_slice($argv, 1)) ?: [100, 1000];
$signer = new class {
    use Tests\CintExchangeSigning {
        makeEcKey as public;
        signLucid as public;
        lucidHeader as public;
    }
};
$key = $signer->makeEcKey();

DB::connection('mysql')->statement("DROP DATABASE IF EXISTS `$schema`");
DB::connection('mysql')->statement("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(function () use ($schema) {
    DB::connection('mysql')->statement("DROP DATABASE IF EXISTS `$schema`");
});
config([
    'database.connections.cintx_bench' => array_merge(config('database.connections.mysql'), ['database' => $schema]),
    'database.default' => 'cintx_bench',
    'cache.default' => 'array',
    'cint_exchange.pid_key' => 'pid-key-di-prova-0123456789abcdef',
    'cint_exchange.api_key' => 'CHIAVE-API-TEST',
    'cint_exchange.supplier_code' => '6942',
    'logging.channels.cint_exchange' => ['driver' => 'monolog', 'handler' => Monolog\Handler\NullHandler::class],
]);
Http::fake(['*/supply/respondent-outcomes/v2/subscriptions/6942' => Http::response(['k' => $key['public_pem']], 200), '*' => Http::response('', 599)]);
require_once $base . '/database/migrations/2026_12_16_000001_create_cint_sample_tables.php';
require_once $base . '/database/migrations/2026_12_17_000002_add_credit_columns_to_cint_exchange_invites.php';
(new CreateCintSampleTables())->up();
(new AddCreditColumnsToCintExchangeInvites())->up();
preg_match_all('/^CREATE TABLE `millebytesdb`\..*?^  COMMENT=[^;]*;/ms', file_get_contents($base . '/docs/sql/cint_exchange_respondent_outcomes.sql'), $m);
foreach ($m[0] as $create) {
    DB::unprepared(str_replace('`millebytesdb`', "`$schema`", $create));
}

echo 'PHP ' . PHP_VERSION . ', DB ' . DB::selectOne('SELECT VERSION() v')->v
    . ', innodb_flush_log_at_trx_commit=' . DB::selectOne('SELECT @@innodb_flush_log_at_trx_commit v')->v . "\n";

$fixture = json_decode(file_get_contents(__DIR__ . '/respondent_v2.json'), true);
$identity = new CintInviteIdentity();
$user = 0;
$send = function (string $label, array $messages) use ($kernel, $signer, $key) {
    $body = json_encode($messages);
    $ts = time();
    $request = CintRespondentOutcomeBridge::makeRequest(['REMOTE_ADDR' => '203.0.113.10', 'CONTENT_TYPE' => 'application/json',
        'HTTP_X_LUCID_SIGNATURE' => $signer->lucidHeader($ts, ['6ffbb59a' => $signer->signLucid($body, $ts, $key['private'])])], $body);
    $start = microtime(true);
    $response = $kernel->handle($request);
    printf("  %-22s %6d ms  HTTP %d  %s\n", $label, (microtime(true) - $start) * 1000, $response->getStatusCode(), $response->getContent());
};

foreach ($sizes as $n) {
    $batch = DB::table('cint_sample_batches')->insertGetId(['status' => 3, 'expires_at' => CintClock::sql(), 'created_at' => CintClock::sql(), 'sent_at' => CintClock::sql()]);
    $first = [];
    $update = [];
    for ($i = 0; $i < $n; $i++) {
        $userId = 'B' . (++$user);
        $invite = DB::table('cint_exchange_invites')->insertGetId(['batch_id' => $batch, 'survey_id' => $fixture['survey_id'], 'user_id' => $userId,
            'created_at' => CintClock::sql(), 'sent_at' => CintClock::sql()]);
        $msg = array_merge($fixture, ['respondent_id' => sprintf('BENCH-%05d-%06d', $n, $i), 'panelist_id' => $identity->pid($userId),
            'session_id' => CintInviteIdentity::mid($invite)]);
        $first[] = $msg;
        $update[] = array_merge($msg, ['client_status' => 26, 'last_date' => '2027-01-10T09:00:00.000Z']);
    }
    echo "$n messaggi (" . round(strlen(json_encode($first)) / 1024) . " KB)\n";
    $send('nuovi', $first);
    $send('nuovo invio identico', $first);
    $send('aggiornamenti', $update);
}
printf("memoria di picco %d MB\n", memory_get_peak_usage(true) / 1048576);
