<?php

/**
 * Processo separato per i test di concorrenza di CintRewardService (CintExchangeRewardTest).
 * Uso: php reward_worker.php <schema di test> <id inviti separati da virgola> <istante di partenza (microtime)>
 * Lavora SOLO sullo schema di test indicato (prefisso cms_cintx_ obbligatorio); log disattivati.
 * Stampa un JSON con l'esito di ogni accredito.
 */

use App\Services\CintExchange\CintRewardService;
use Illuminate\Support\Facades\DB;

$schema = isset($argv[1]) ? $argv[1] : '';
if (!preg_match('/^cms_cintx_[a-z0-9_]+$/', $schema)) {
    fwrite(STDERR, "schema di test non valido\n");
    exit(2);
}
$ids = array_map('intval', explode(',', isset($argv[2]) ? $argv[2] : ''));
$start = isset($argv[3]) ? (float) $argv[3] : 0.0;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

config([
    'logging.default' => 'null',
    'database.connections.cintx_worker' => array_merge(config('database.connections.mysql'), ['database' => $schema]),
    'database.default' => 'cintx_worker',
]);
DB::connection('cintx_worker')->getPdo(); // connessione aperta prima della partenza comune

while (microtime(true) < $start) {
    usleep(500);
}

$service = new CintRewardService('cintx_worker');
$out = [];
foreach ($ids as $id) {
    try {
        $out[] = $service->credit($id);
    } catch (\Throwable $e) {
        $out[] = ['invite_id' => $id, 'result' => 'exception', 'reason' => get_class($e)];
    }
}
echo json_encode($out);
