<?php
// Esegue docs/sql/cint_exchange_respondent_outcomes.sql SOLO in uno schema usa e getta (millebytesdb sostituito), verifica
// tabelle, colonne, indici, DATETIME(6), UNIQUE e ripetizione delle CREATE, poi elimina lo schema. Mai su millebytesdb.
// Uso: php tests/cintExchange/respondent_outcomes/check_sql_isolated.php
$base = dirname(__DIR__, 3);
$schema = 'cms_cintx_ro_sqlcheck';
if (stripos($schema, 'millebytes') !== false) exit("schema non ammesso\n");

require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$c = config('database.connections.mysql');
$pdo = new PDO("mysql:host={$c['host']};port={$c['port']};charset=utf8mb4", $c['username'], $c['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$q = function ($sql, $p = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(); };

echo "VERSION: " . $q('SELECT VERSION() v')[0]['v'] . "\n";
echo "version_comment: " . $q("SHOW VARIABLES LIKE 'version_comment'")[0]['Value'] . "\n";
echo "innodb_version: " . (($r = $q("SHOW VARIABLES LIKE 'innodb_version'")) ? $r[0]['Value'] : '-') . "\n";
echo "sql_mode: " . $q('SELECT @@SESSION.sql_mode m')[0]['m'] . "\n";

if ($q('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$schema])) {
    // residuo vuoto del primo tentativo (creato da questo script): si elimina solo se senza tabelle
    if ($q('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$schema])) exit("lo schema $schema esiste e contiene tabelle: fermo\n");
    $pdo->exec("DROP DATABASE `$schema`");
    echo "residuo vuoto $schema eliminato\n";
}
$pdo->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `$schema`");

$sql = file_get_contents($base . '/docs/sql/cint_exchange_respondent_outcomes.sql');
$n = substr_count($sql, 'millebytesdb');
$sql = str_replace(['`millebytesdb`', "'millebytesdb'"], ["`$schema`", "'$schema'"], $sql);
echo "sostituzioni millebytesdb: $n\n";

$lines = array_filter(preg_split('/\R/', $sql), function ($l) { return strpos(ltrim($l), '--') !== 0; });
$stmts = array_values(array_filter(array_map('trim', preg_split('/;\s*$/m', implode("\n", $lines)))));
if (stripos(implode("\n", $stmts), 'millebytes') !== false) { $pdo->exec("DROP DATABASE `$schema`"); exit("millebytesdb ancora nelle istruzioni\n"); }
echo "istruzioni: " . count($stmts) . "\n";
try {
    foreach ($stmts as $i => $st) {
        $head = preg_replace('/\s+/', ' ', substr($st, 0, 90));
        echo "\n[" . ($i + 1) . "] $head\n";
        if (stripos($st, 'SELECT') === 0) {
            $rows = $q($st);
            echo "  righe: " . count($rows) . "\n";
            foreach ($rows as $r) echo "  " . json_encode($r) . "\n";
        } else {
            $pdo->exec($st);
            echo "  OK\n";
        }
    }

    echo "\n=== TABELLE\n";
    foreach ($q('SELECT TABLE_NAME, ENGINE, ROW_FORMAT, TABLE_COLLATION, TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME', [$schema]) as $r) echo json_encode($r) . "\n";
    echo "\n=== COLONNE\n";
    foreach ($q('SELECT TABLE_NAME t, COLUMN_NAME c, COLUMN_TYPE ty, IS_NULLABLE n, COLUMN_DEFAULT d, CHARACTER_SET_NAME cs, COLLATION_NAME co, DATETIME_PRECISION dp, EXTRA x FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION', [$schema]) as $r) echo json_encode($r) . "\n";
    echo "\n=== INDICI\n";
    foreach ($q("SELECT TABLE_NAME t, INDEX_NAME i, NON_UNIQUE nu, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) cols FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE ORDER BY TABLE_NAME, INDEX_NAME", [$schema]) as $r) echo json_encode($r) . "\n";

    echo "\n=== PROVA MICROSECONDI\n";
    $pdo->exec("INSERT INTO cint_exchange_outcome_events (respondent_id, fingerprint, received_at, last_received_at, identity_status, marketplace_status, client_status, category, event, decision, payload, last_date)
        VALUES ('r1', REPEAT('a',64), '2026-12-18 09:27:05.002000', '2026-12-18 09:27:05.002000', 'no_match', 3, 10, 'complete', 'new', 'stats_only', '{}', '2026-12-18 09:27:05.123456')");
    echo json_encode($q('SELECT received_at, last_date FROM cint_exchange_outcome_events')[0]) . "\n";
    try {
        $pdo->exec("INSERT INTO cint_exchange_outcome_events (respondent_id, fingerprint, received_at, last_received_at, identity_status, marketplace_status, client_status, category, event, decision, payload)
            VALUES ('r1', REPEAT('a',64), NOW(6), NOW(6), 'no_match', 3, 10, 'complete', 'new', 'stats_only', '{}')");
        echo "UNIQUE NON rispettato\n";
    } catch (PDOException $e) { echo "UNIQUE rispettato: " . $e->errorInfo[1] . "\n"; }
    echo "\n=== RIPETIZIONE CREATE (deve fallire)\n";
    foreach ($stmts as $st) if (stripos($st, 'CREATE TABLE') === 0) {
        try { $pdo->exec($st); echo "NON fallita\n"; } catch (PDOException $e) { echo "fallita come atteso: " . $e->errorInfo[1] . " " . $e->errorInfo[2] . "\n"; }
    }
} finally {
    $pdo->exec("DROP DATABASE IF EXISTS `$schema`");
    echo "\nschema $schema eliminato\n";
}
