<?php

/**
 * ESEMPIO di configurazione del ponte dei redirect (nessun valore reale).
 *
 * Copiare FUORI dalla document root di cint.millebytes.com, ad esempio nella cartella che la contiene,
 * con il nome cint_bridge.config.php, oppure indicare il percorso nella variabile d'ambiente
 * MILLEBYTES_CINT_BRIDGE_CONFIG. Permessi: leggibile solo dall'utente del web server.
 * Non versionare il file reale.
 */
return [
    // endpoint HTTPS del CMS
    'endpoint'        => 'https://cms.example.invalid/api/cint-exchange/redirect',
    // stesso valore di CINT_EXCHANGE_REDIRECT_BRIDGE_KEY nel .env del CMS (almeno 32 caratteri casuali)
    'key'             => 'INSERIRE-QUI-LA-CHIAVE-DEL-PONTE',
    // secondi
    'timeout'         => 8,
    'connect_timeout' => 3,
    // facoltativo: bundle CA se il sistema non ne ha uno aggiornato
    // 'ca_file'      => '/percorso/cacert.pem',
];
