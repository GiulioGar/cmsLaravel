<?php

/*
|--------------------------------------------------------------------------
| Cint Exchange (Feed API Cint / Lucid)
|--------------------------------------------------------------------------
| Nuova integrazione, indipendente dalla precedente integrazione Cint.
| Le chiavi arrivano solo da .env e non vanno mai mostrate o loggate.
| Autenticazione: header Authorization con la API Key, senza prefisso Bearer.
*/

return [

    'api_url' => env('CINT_EXCHANGE_API_URL', 'https://api.samplicio.us/'),

    'api_key' => env('CINT_EXCHANGE_API_KEY'),

    'supplier_code' => env('CINT_EXCHANGE_SUPPLIER_CODE'),

    // Chiave per firmare/verificare gli entry link (uso futuro)
    'hash_key' => env('CINT_EXCHANGE_HASH_KEY'),

    // 13 = Italia
    'country_language_id' => (int) env('CINT_EXCHANGE_COUNTRY_LANGUAGE_ID', 13),

    // Secondi
    'timeout' => 15,
    'connect_timeout' => 5,

    // Chiamata di sola lettura usata per il test connessione ({cl} = country_language_id)
    'test_path' => 'Lookup/v1/QuestionLibrary/AllQuestionOptions/{cl}/43',

    'markets' => [
        13 => 'Italia',
    ],

    /*
    | Webhook Feed (X-Lucid-Signature, ECDSA SHA-256). La Hash Key SHA-1 NON si usa qui.
    */
    'webhook' => [
        // Le chiavi pubbliche NON si configurano qui: arrivano dalla GET autenticata della
        // sottoscrizione e restano nella cache Laravel (WebhookKeyRing).

        // Eta' massima della firma (secondi). FAQ Cint: retry con back-off esponenziale fino a
        // 24 ore, poi la sottoscrizione viene cancellata. 25 ore per non rifiutare un retry
        // legittimo; un replay non fa danni perche' l'upsert ignora i messaggi non piu' recenti.
        'timestamp_tolerance' => 90000,

        // Tolleranza per orologi disallineati (firma "nel futuro").
        'future_skew' => 60,

        // Margine sopra subscription.payload_max_size_mb.
        'max_payload_mb' => 10,

        // Intervallo minimo (secondi) tra due aggiornamenti delle chiavi provocati dai webhook.
        'key_refresh_interval' => 300,

        // Una chiave non piu' restituita da Cint resta valida per questo tempo (rotazione + retry).
        'key_retention' => 90000,

        // URL pubblico HTTPS comunicato a Cint: il ponte cms_tr/webhook.php, MAI un indirizzo del CMS.
        // Obbligatorio per creare la sottoscrizione (nessun default).
        'callback_url' => env('CINT_EXCHANGE_CALLBACK_URL'),
    ],

    /*
    | Sottoscrizione Feed Opportunities (creata solo a mano: php artisan cint-exchange:subscription).
    */
    'subscription' => [
        // Formato locale del Feed (es. eng_us, eng_gb). ita_it da confermare al primo test reale.
        'country_language' => env('CINT_EXCHANGE_FEED_COUNTRY_LANGUAGE', 'ita_it'),

        // 5 MB (range Cint 4-32, default 8): resta sotto il post_max_size di default di PHP (8M).
        'payload_max_size_mb' => 5,

        // Range Cint 1000-10000, default 1000.
        'payload_max_survey_count' => 1000,

        // Range Cint 5-30, default 15: le variazioni si accumulano in meno messaggi.
        'send_interval_seconds' => 25,
    ],
];
