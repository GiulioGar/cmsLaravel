<?php

/**
 * Cint Exchange - webhook Feed Respondent Outcomes v2 (ponte pubblico), distinto da webhook.php (Opportunities).
 *
 * NON ancora pubblicato. Da caricare via FTP in /var/www/primistats/cms_tr/webhook_outcomes.php
 * Nessuna logica, credenziale o connessione al database: passa la richiesta al webhook Laravel tramite
 * App\Http\CintRespondentOutcomeBridge. Compatibile PHP 7.4.
 */

// Percorso del progetto Laravel (cartella sorella di cms_tr); in locale: variabile CINT_BRIDGE_LARAVEL_BASE.
$laravelBase = getenv('CINT_BRIDGE_LARAVEL_BASE') ?: dirname(__DIR__) . '/cmsNew';

try {
    require $laravelBase . '/vendor/autoload.php';
    $app = require $laravelBase . '/bootstrap/app.php';

    App\Http\CintRespondentOutcomeBridge::run($app);
} catch (Throwable $e) {
    // Nessun dettaglio verso l'esterno: Cint ritentera' la consegna (risposta non 2xx).
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json');
    }
    echo '{"status":"error"}';
    error_log('cms_tr/webhook_outcomes.php: ' . get_class($e));
}
