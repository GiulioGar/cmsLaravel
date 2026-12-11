<?php

/**
 * Cint Exchange - webhook Feed Opportunities (ponte pubblico).
 *
 * Da caricare via FTP in /var/www/primistats/cms_tr/webhook.php
 * URL comunicato a Cint: https://stats.primisoft.com/cms_tr/webhook.php
 *
 * Nessuna logica qui: carica il progetto Laravel di cmsNew e passa la richiesta al webhook
 * esistente tramite App\Http\CintExchangeBridge (firma, salvataggio, log, codici HTTP).
 * Nessuna credenziale, nessuna connessione al database, nessun redirect.
 * Compatibile PHP 7.4.
 */

// Percorso del progetto Laravel (cartella sorella di cms_tr). In locale si puo' sovrascrivere
// con la variabile d'ambiente CINT_BRIDGE_LARAVEL_BASE.
$laravelBase = getenv('CINT_BRIDGE_LARAVEL_BASE') ?: dirname(__DIR__) . '/cmsNew';

try {
    require $laravelBase . '/vendor/autoload.php';
    $app = require $laravelBase . '/bootstrap/app.php';

    App\Http\CintExchangeBridge::run($app);
} catch (Throwable $e) {
    // Nessun dettaglio verso l'esterno: Cint ritentera' la consegna (risposta non 2xx).
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json');
    }
    echo '{"status":"error"}';
    error_log('cms_tr/webhook.php: ' . get_class($e));
}
