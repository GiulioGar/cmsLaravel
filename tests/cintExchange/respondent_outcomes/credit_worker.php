<?php

/**
 * Processo separato per i test di concorrenza di CintManualCreditService (CintManualCreditTest).
 * Uso: php credit_worker.php <schema di test> <authorize|close|redirect|negative> <operatore> <ID evento, o invito per redirect e negative, separati da virgola> <partenza (microtime)>
 * Lavora SOLO sullo schema di test indicato (prefisso cms_cintx_ obbligatorio), con chiavi di prova; log disattivati.
 * authorize: con il blocco dell'accredito manuale aperto solo qui. negative: rettifica negativa dal webhook.
 * redirect: completa firmata, con il blocco della registrazione aperto solo qui da una sottoclasse di test.
 */

use App\Services\CintExchange\CintEntryLinkSigner;
use App\Services\CintExchange\CintInviteIdentity;
use App\Services\CintExchange\CintManualCreditService;
use App\Services\CintExchange\CintOutcomeClassifier;
use App\Services\CintExchange\CintOutcomeService;
use App\Services\CintExchange\CintRedirectVerifier;
use App\Services\CintExchange\CintRespondentOutcomeStore;
use Illuminate\Support\Facades\DB;

list(, $schema, $mode, $operator, $ids, $start) = array_pad($argv, 6, '');
if (!preg_match('/^cms_cintx_[a-z0-9_]+$/', $schema)) {
    fwrite(STDERR, "schema di test non valido\n");
    exit(2);
}

require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$pidKey = 'pid-key-di-prova-0123456789abcdef';
$hashKey = 'FAKE-HASH-KEY-456';
config([
    'logging.default' => 'null',
    'logging.channels.cint_exchange' => ['driver' => 'monolog', 'handler' => Monolog\Handler\NullHandler::class],
    'cint_exchange.pid_key' => $pidKey,
    'cint_exchange.hash_key' => $hashKey,
    'database.connections.cintx_worker' => array_merge(config('database.connections.mysql'), ['database' => $schema]),
    'database.default' => 'cintx_worker',
]);
DB::connection()->getPdo();

$identity = new CintInviteIdentity($pidKey);
$signer = new CintEntryLinkSigner($hashKey);
$redirects = new class(new CintRedirectVerifier($signer), new CintOutcomeClassifier(), $identity) extends CintOutcomeService {
    protected function redirectRecordingEnabled(): bool
    {
        return true;
    }
};
$credits = new class extends CintManualCreditService {
    public function enabled(): bool
    {
        return true;
    }
};
$ids = array_map('intval', explode(',', $ids));
$bodies = [];
if ($mode === 'negative') {
    foreach ($ids as $id) {
        $i = DB::table('cint_exchange_invites')->where('id', $id)->first();
        $bodies[$id] = json_encode(array_merge(json_decode(file_get_contents(__DIR__ . '/respondent_v2.json'), true), ['respondent_id' => "S-$id",
            'panelist_id' => $identity->pid($i->user_id), 'session_id' => CintInviteIdentity::mid($id), 'survey_id' => (int) $i->survey_id,
            'client_status' => 26, 'last_date' => '2026-12-20T09:00:00Z']));
    }
}
$urls = [];
if ($mode === 'redirect') {
    foreach ($ids as $id) {
        $i = DB::table('cint_exchange_invites')->where('id', $id)->first();
        $urls[$id] = $signer->sign('https://cint.millebytes.com/complete_it.php?pid=' . $identity->pid($i->user_id) . '&mid=' . CintInviteIdentity::mid($id)
            . '&survey_id=' . $i->survey_id . '&marketplace_status=3&client_status=10');
    }
}
while (microtime(true) < (float) $start) {
    usleep(500);
}

$out = [];
foreach ($ids as $id) {
    try {
        if ($mode === 'authorize') {
            $out[$id] = $credits->authorize($id, (int) $operator, 'autorizzato da ' . $operator)['status'];
        } elseif ($mode === 'close') {
            $out[$id] = (new CintRespondentOutcomeStore())->closeReview($id, (int) $operator, 'credit_not_due', 'chiuso da ' . $operator);
        } elseif ($mode === 'negative') {
            $out[$id] = (new CintRespondentOutcomeStore())->storeBody($bodies[$id])['stored'];
        } else {
            $r = $redirects->handleRedirect($urls[$id]);
            $out[$id] = $r['status'] . ':' . ($r['credit']['result'] ?? '');
        }
    } catch (\Throwable $e) {
        $out[$id] = 'exception:' . get_class($e);
    }
}
echo json_encode(['mode' => $mode, 'results' => $out]);
