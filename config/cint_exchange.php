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

    // Chiave dedicata per il PID pseudonimo degli iscritti (CintInviteIdentity): diversa dalla Hash Key,
    // permanente (cambiarla cambia tutti i PID), almeno 32 caratteri
    'pid_key' => env('CINT_EXCHANGE_PID_KEY'),

    // Chiave dedicata per firmare i link pubblici individuali degli inviti (CintInviteAccessLink,
    // https://cint.millebytes.com/start.php?token=...): almeno 32 caratteri, diversa da Hash Key, chiave PID,
    // chiave del ponte e API Key. Cambiarla invalida tutti i link gia' esportati.
    'access_link_key' => env('CINT_EXCHANGE_ACCESS_LINK_KEY'),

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

    // Esclusioni per frequenza degli inviti (SurveyMatcher / InviteExclusions)
    'sampling' => [
        // ore minime dall'ultimo contatto (t_user_invites.updated_at o cint_exchange_invites.sent_at), 0-720
        'interval_hours'  => (int) env('CINT_EXCHANGE_INTERVAL_HOURS', 4),
        // inviti Cint confermati ammessi nelle ultime 24 ore, almeno 1
        'max_invites_24h' => (int) env('CINT_EXCHANGE_MAX_INVITES_24H', 2),
        // durata della prenotazione di un campione preparato e non ancora esportato (minuti)
        'reservation_minutes' => (int) env('CINT_EXCHANGE_RESERVATION_MINUTES', 60),
    ],

    // Fabbisogno di inviti per opportunita' (InviteDemandPlanner): stime, non risultati garantiti
    'demand' => [
        // inviti -> clic sul link (storico Millebytes): NON e' la conversione Cint
        'click_rate'             => (float) env('CINT_EXCHANGE_CLICK_RATE', 0.075),
        // clic -> superamento del prescreener Cint (ingresso nel questionario del cliente)
        'prescreener_pass_rate'  => (float) env('CINT_EXCHANGE_PRESCREENER_PASS_RATE', 0.80),
        // quota del fabbisogno per la prima tranche e per le successive (sul residuo)
        'first_tranche_share'    => (float) env('CINT_EXCHANGE_FIRST_TRANCHE_SHARE', 0.50),
        'next_tranche_share'     => (float) env('CINT_EXCHANGE_NEXT_TRANCHE_SHARE', 1.00),
        // tetti per survey e per elaborazione
        'max_invites_per_survey' => (int) env('CINT_EXCHANGE_MAX_INVITES_PER_SURVEY', 1000),
        'exploratory_invites'    => (int) env('CINT_EXCHANGE_EXPLORATORY_INVITES', 50),
        // ore minime tra due tranche dello stesso sondaggio
        'tranche_interval_hours' => (int) env('CINT_EXCHANGE_TRANCHE_INTERVAL_HOURS', 4),
        // ingressi Cint minimi perche' la conversione sia considerata affidabile
        'min_reliable_entrants'  => (int) env('CINT_EXCHANGE_MIN_RELIABLE_ENTRANTS', 20),
        // inviti confermati senza esito considerati ancora produttivi (ore)
        'pending_window_hours'   => (int) env('CINT_EXCHANGE_PENDING_WINDOW_HOURS', 24),
        // ricavo residuo atteso minimo (EUR ogni 1.000 inviti, dopo i Bytes) per la distribuzione; 0 = disattivata.
        // Modificabile dalla Configurazione (IncentiveSettings). Non si applica ai campioni esplorativi.
        'min_margin_per_1000'    => (float) env('CINT_EXCHANGE_MIN_MARGIN_PER_1000', 2),
    ],

    // Parametri economici salvati dalla pagina Configurazione (IncentiveSettings): fuori da public/.
    'settings_path' => storage_path('app/cint_exchange/settings.json'),

    /*
    | Incentivo agli iscritti (IncentiveCalculator). Valori di partenza da .env: percentuale, cambio,
    | minimo e massimo salvati dalla pagina Configurazione (settings_path) prevalgono su questi. Bytes = RPI in euro x percent% x bytes_per_euro,
    | arrotondati per difetto a multipli di rounding_step, poi limitati a max_bytes; sotto min_bytes
    | l'opportunita' e' economicamente non idonea.
    */
    'incentive' => [
        'percent'        => env('CINT_EXCHANGE_INCENTIVE_PERCENT', '25'),
        'bytes_per_euro' => 1000,
        'rounding_step'  => 10,
        'min_bytes'      => (int) env('CINT_EXCHANGE_INCENTIVE_MIN_BYTES', 100),
        'max_bytes'      => (int) env('CINT_EXCHANGE_INCENTIVE_MAX_BYTES', 1000),

        // Cambio verso EUR: euro per 1 unita' di valuta, max 6 decimali. Nessun default: senza cambio
        // configurato le opportunita' in quella valuta non sono valutabili. EUR vale sempre 1.
        'eur_rates' => [
            'USD' => env('CINT_EXCHANGE_RATE_USD_EUR'),
        ],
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
    | Webhook Feed Respondent Outcomes v2: sottoscrizione distinta da Opportunities, con ponte
    | (cms_tr/webhook_outcomes.php), chiavi in cache, tolleranze e limiti propri. Valori e motivi come in "webhook";
    | un replay entro la tolleranza e' riconosciuto come duplicato (impronta del messaggio).
    */
    'respondent_outcomes' => [
        // indirizzo pubblico del ponte cms_tr/webhook_outcomes.php (comando cint-exchange:outcomes-subscription)
        'callback_url'         => env('CINT_EXCHANGE_OUTCOMES_CALLBACK_URL'),
        'timestamp_tolerance'  => 90000,
        'future_skew'          => 60,
        'max_payload_mb'       => 10,
        'key_refresh_interval' => 300,
        'key_retention'        => 90000,
    ],

    // ruoli di t_users.roles che possono chiudere le verifiche manuali, separati da virgola (vuoto = nessuno)
    'review_close_roles' => 'admin',

    /*
    | Ponte dei redirect: gli script pubblici su cint.millebytes.com inoltrano al CMS, in POST HTTPS,
    | l'URL originale del redirect firmato con HMAC-SHA256 (RedirectBridgeAuthenticator).
    | Chiave dedicata, almeno 32 caratteri, diversa da Hash Key e chiave PID. Senza chiave l'endpoint
    | risponde 404 (disattivato).
    */
    'redirect_bridge' => [
        'key' => env('CINT_EXCHANGE_REDIRECT_BRIDGE_KEY'),
        // scarto massimo (secondi) tra il timestamp della richiesta e l'ora del CMS
        'max_skew' => 300,
    ],

    /*
    | Accesso al sondaggio da start.php (CintInviteStartService, POST /api/cint-exchange/start): stessa chiave
    | del ponte dei redirect, firma distinta ("v1-start"). Validita' dell'invito in ore dall'invio (1-2160).
    */
    'start' => [
        'invite_valid_hours' => (int) env('CINT_EXCHANGE_INVITE_VALID_HOURS', 168),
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
