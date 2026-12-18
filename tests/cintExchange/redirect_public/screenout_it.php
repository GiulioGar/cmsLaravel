<?php

/**
 * Pagina di ritorno Cint Exchange: https://cint.millebytes.com/screenout_it.php (URL configurato su Cint).
 * Tutta la logica sta in _bridge/MillebytesCintBridge.php: inoltro autenticato al CMS e pagina dell'esito.
 * Nessun accesso al database. PHP 7.4.
 */
require __DIR__ . '/_bridge/MillebytesCintBridge.php';

MillebytesCintBridge::run('screenout');
