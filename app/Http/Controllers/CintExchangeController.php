<?php

namespace App\Http\Controllers;

use App\Services\CintExchange\CintExchangeClient;

/**
 * Cint Exchange (Feed API Cint) - macro area Partnership.
 *
 * Disponibili: Dashboard (solo struttura) e Configurazione (riepilogo
 * impostazioni da .env + test connessione). Nessun webhook, sottoscrizione
 * o tabella. Indipendente dalla precedente integrazione Cint.
 */
class CintExchangeController extends Controller
{
    /** Sottosezioni previste; 'route' = null => non ancora disponibile. */
    const SECTIONS = [
        'dashboard'      => ['label' => 'Dashboard',      'icon' => 'bi-speedometer2',     'route' => 'cintExchange.index'],
        'opportunita'    => ['label' => 'Opportunità',    'icon' => 'bi-lightning-charge', 'route' => null],
        'partecipazioni' => ['label' => 'Partecipazioni', 'icon' => 'bi-people',           'route' => null],
        'qualificazioni' => ['label' => 'Qualificazioni', 'icon' => 'bi-funnel',           'route' => null],
        'configurazione' => ['label' => 'Configurazione', 'icon' => 'bi-gear',             'route' => 'cintExchange.configurazione'],
        'log'            => ['label' => 'Log API',        'icon' => 'bi-terminal',         'route' => null],
    ];

    const KPIS = [
        ['label' => 'Sondaggi attivi',     'icon' => 'bi-broadcast',       'caption' => 'Opportunità aperte dal feed'],
        ['label' => 'Interviste complete', 'icon' => 'bi-check2-circle',   'caption' => 'Esiti complete dai panelisti'],
        ['label' => 'Ricavi',              'icon' => 'bi-currency-euro',   'caption' => 'Compensi maturati su Cint'],
        ['label' => 'Conversion rate',     'icon' => 'bi-graph-up-arrow',  'caption' => 'Complete su ingressi'],
    ];

    const INTEGRATION = [
        ['label' => 'Connessione API',      'icon' => 'bi-plug',            'description' => 'Autenticazione verso le Feed API di Cint'],
        ['label' => 'Opportunities Feed',   'icon' => 'bi-rss',             'description' => 'Ricezione delle nuove opportunità di sondaggio'],
        ['label' => 'Respondent Outcomes',  'icon' => 'bi-clipboard-check', 'description' => 'Esiti dei panelisti: complete, screenout, quotafull'],
        ['label' => 'Entry Links',          'icon' => 'bi-link-45deg',      'description' => 'Link di ingresso da inviare ai nostri panel'],
    ];

    public function index()
    {
        return view('cintExchange', [
            'sections'    => self::SECTIONS,
            'current'     => 'dashboard',
            'kpis'        => self::KPIS,
            'integration' => self::INTEGRATION,
        ]);
    }

    public function configurazione(CintExchangeClient $client)
    {
        return view('cintExchange-configurazione', [
            'sections' => self::SECTIONS,
            'current'  => 'configurazione',
            'settings' => $client->summary(),
            'missing'  => $client->missingSettings(),
        ]);
    }

    /** POST AJAX (login + CSRF + throttle da rotta): nessuna credenziale nella risposta. */
    public function testConnection(CintExchangeClient $client)
    {
        return response()->json($client->testConnection());
    }
}
