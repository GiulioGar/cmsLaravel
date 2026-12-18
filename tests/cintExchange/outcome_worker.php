<?php

/**
 * Processo separato per i test di concorrenza di CintOutcomeService (CintExchangeOutcomeTest).
 * Uso: php outcome_worker.php <schema di test> <URL in base64 separati da virgola> <istante di partenza (microtime)>
 * Lavora SOLO sullo schema di test indicato (prefisso cms_cintx_ obbligatorio), con chiavi di prova; log disattivati.
 * Il blocco della registrazione da redirect e' aperto solo qui, con una sottoclasse di test.
 * Stampa un JSON con l'esito di ogni redirect.
 */

use App\Services\CintExchange\CintEntryLinkSigner;
use App\Services\CintExchange\CintInviteIdentity;
use App\Services\CintExchange\CintOutcomeClassifier;
use App\Services\CintExchange\CintOutcomeService;
use App\Services\CintExchange\CintRedirectVerifier;
use App\Services\CintExchange\CintRewardService;
use Illuminate\Support\Facades\DB;

$schema = isset($argv[1]) ? $argv[1] : '';
if (!preg_match('/^cms_cintx_[a-z0-9_]+$/', $schema)) {
    fwrite(STDERR, "schema di test non valido\n");
    exit(2);
}
$urls = array_map('base64_decode', explode(',', isset($argv[2]) ? $argv[2] : ''));
$start = isset($argv[3]) ? (float) $argv[3] : 0.0;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

const OUTCOME_TEST_HASH_KEY = 'FAKE-HASH-KEY-456';
const OUTCOME_TEST_PID_KEY = 'pid-key-di-prova-0123456789abcdef';

config([
    'logging.default' => 'null',
    'cint_exchange.hash_key' => OUTCOME_TEST_HASH_KEY,
    'cint_exchange.pid_key' => OUTCOME_TEST_PID_KEY,
    'database.connections.cintx_worker' => array_merge(config('database.connections.mysql'), ['database' => $schema]),
    'database.default' => 'cintx_worker',
]);
DB::connection('cintx_worker')->getPdo(); // connessione aperta prima della partenza comune

$service = new class(
    new CintRedirectVerifier(new CintEntryLinkSigner(OUTCOME_TEST_HASH_KEY)),
    new CintOutcomeClassifier(),
    new CintInviteIdentity(OUTCOME_TEST_PID_KEY),
    new CintRewardService('cintx_worker'),
    'cintx_worker'
) extends CintOutcomeService {
    protected function redirectRecordingEnabled(): bool
    {
        return true;
    }
};

while (microtime(true) < $start) {
    usleep(500);
}

$out = [];
foreach ($urls as $url) {
    try {
        $r = $service->handleRedirect($url);
        $out[] = ['status' => $r['status'], 'outcome' => $r['outcome'], 'credit' => $r['credit'] ? $r['credit']['result'] : null];
    } catch (\Throwable $e) {
        $out[] = ['status' => 'exception', 'reason' => get_class($e)];
    }
}
echo json_encode($out);
