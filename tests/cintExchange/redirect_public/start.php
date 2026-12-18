<?php

/**
 * Accesso al sondaggio dal link individuale dell'invito: https://cint.millebytes.com/start.php?token=...
 * GET mostra solo il pulsante "Partecipa al sondaggio" (verifica in sola lettura); l'accesso a Cint parte
 * dal POST del pulsante. Logica in _bridge/MillebytesCintStart.php; configurazione del ponte condivisa.
 * Nessun accesso al database. PHP 7.4.
 */
require __DIR__ . '/_bridge/MillebytesCintStart.php';

MillebytesCintStart::run();
