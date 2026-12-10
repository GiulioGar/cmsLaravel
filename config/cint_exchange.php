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
        // Chiavi pubbliche restituite dalla creazione della sottoscrizione (prossima fase).
        // Formato: [['id' => '<ID chiave completo>', 'public_key' => '<PEM o DER base64>'], ...]
        // Durante una rotazione restano configurate entrambe. Vuoto => ogni webhook viene rifiutato.
        'public_keys' => [],

        // Eta' massima della firma (secondi). Cint non documenta la cadenza dei retry:
        // finestra ampia, la protezione dai replay e' data anche dal vincolo di unicita'.
        'timestamp_tolerance' => 900,

        // Tolleranza per orologi disallineati (firma "nel futuro").
        'future_skew' => 60,

        // Allineare a payload_max_size_mb della sottoscrizione (default Cint 8 MB) + margine.
        'max_payload_mb' => 10,
    ],
];
