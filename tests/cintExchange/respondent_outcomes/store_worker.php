<?php

/**
 * Processo separato per i test di concorrenza di CintRespondentOutcomeStore (CintRespondentOutcomeStoreTest).
 * Uso: php store_worker.php <schema di test> <store|due|close> <file JSON con la lista dei corpi, timestamp per due, evento:operatore per close> <partenza (microtime)>
 * Lavora SOLO sullo schema di test indicato (prefisso cms_cintx_ obbligatorio), con chiavi di prova; log disattivati.
 */

use App\Services\CintExchange\CintRespondentOutcomeStore;
use Illuminate\Support\Facades\DB;

$schema = isset($argv[1]) ? $argv[1] : '';
if (!preg_match('/^cms_cintx_[a-z0-9_]+$/', $schema)) {
    fwrite(STDERR, "schema di test non valido\n");
    exit(2);
}
$mode = isset($argv[2]) ? $argv[2] : '';
$input = isset($argv[3]) ? $argv[3] : '';
$start = isset($argv[4]) ? (float) $argv[4] : 0.0;

require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

config([
    'logging.default' => 'null',
    'cint_exchange.pid_key' => 'pid-key-di-prova-0123456789abcdef',
    'database.connections.cintx_worker' => array_merge(config('database.connections.mysql'), ['database' => $schema]),
    'database.default' => 'cintx_worker',
]);
DB::connection()->getPdo(); // connessione aperta prima della partenza comune

$store = new CintRespondentOutcomeStore();
$bodies = $mode === 'store' ? json_decode(file_get_contents($input), true) : [];
while (microtime(true) < $start) {
    usleep(500);
}

$out = [];
if ($mode === 'due') {
    $out[] = $store->processDueReviews(500, (int) $input);
}
if ($mode === 'close') {
    list($event, $operator) = explode(':', $input);
    $out[] = [$operator => $store->closeReview((int) $event, (int) $operator, 'other', 'nota di ' . $operator)];
}
foreach ($bodies as $body) {
    $r = $store->storeBody($body);
    unset($r['messages']);
    $out[] = $r;
}
echo json_encode($out);
