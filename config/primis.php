<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Primis (Tomcat) - risorse lette in sola lettura dal CMS
    |--------------------------------------------------------------------------
    |
    | Cartella dei ResourceBundle di Primis: ogni file Resources_xx.properties
    | e' una lingua disponibile, Resources.properties e' la lingua predefinita.
    | Stesso percorso in produzione e in locale (su Windows diventa C:\opt\...).
    |
    */

    'locale_path' => env('PRIMIS_LOCALE_PATH', '/opt/tomcat/webapps/primis/WEB-INF/classes/com/primisoft/locale'),

    // Lingua del file Resources.properties (senza suffisso)
    'default_language' => 'en',

];
