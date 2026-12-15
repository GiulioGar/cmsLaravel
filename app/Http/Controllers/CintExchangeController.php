<?php

namespace App\Http\Controllers;

use App\Services\CintExchange\CintExchangeClient;
use App\Services\CintExchange\OpportunityBrowser;
use App\Services\CintExchange\OpportunityPresenter;
use App\Services\CintExchange\SurveyMatcher;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Cint Exchange (Feed API Cint) - macro area Partnership.
 *
 * Disponibili: Dashboard (solo struttura), Opportunita' (sondaggi ricevuti dal Feed,
 * sola lettura dal DB) e Configurazione (riepilogo .env + test connessione).
 * Indipendente dalla precedente integrazione Cint.
 */
class CintExchangeController extends Controller
{
    /** Sottosezioni previste; 'route' = null => non ancora disponibile. */
    const SECTIONS = [
        'dashboard'      => ['label' => 'Dashboard',      'icon' => 'bi-speedometer2',     'route' => 'cintExchange.index'],
        'opportunita'    => ['label' => 'Opportunità',    'icon' => 'bi-lightning-charge', 'route' => 'cintExchange.opportunita'],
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

    /*
    |--------------------------------------------------------------------------
    | Opportunita' (sola lettura da cint_exchange_surveys, popolata dal webhook)
    |--------------------------------------------------------------------------
    */

    public function opportunita(Request $request, OpportunityBrowser $browser)
    {
        return view('cintExchange-opportunita', [
            'sections' => self::SECTIONS,
            'current'  => 'opportunita',
            'filters'  => $browser->filters($request->query()),
            'clients'  => $browser->clients(),
            'sorts'    => OpportunityBrowser::SORTS,
            'states'   => OpportunityBrowser::STATES,
            'perPage'  => OpportunityBrowser::PER_PAGE_OPTIONS,
        ]);
    }

    /** AJAX: schede + indicatori. "Aggiorna sondaggi" rilegge solo il database, mai le API. */
    public function opportunitaLista(Request $request, OpportunityBrowser $browser, OpportunityPresenter $presenter)
    {
        $filters = $browser->filters($request->query());
        $page = $browser->paginate($filters);
        $cards = [];
        foreach ($page->items() as $row) {
            $cards[] = $presenter->card($row);
        }

        $partial = $filters['vista'] === 'schede' ? 'partials.cint-opportunity-cards' : 'partials.cint-opportunity-table';

        return response()->json([
            'html'      => view($partial, ['cards' => $cards, 'page' => $page, 'filters' => $filters])->render(),
            'kpis'      => $this->formatKpis($browser->kpis()),
            'clients'   => $browser->clients(),
            'total'     => $page->total(),
            'page'      => $page->currentPage(),
            'loaded_at' => now()->format('H:i:s'),
        ]);
    }

    /** AJAX: ID di tutti i risultati filtrati, per "seleziona tutti i risultati" su piu' pagine. */
    public function opportunitaIds(Request $request, OpportunityBrowser $browser)
    {
        return response()->json($browser->ids($browser->filters($request->query())));
    }

    /** AJAX: contenuto della modale (tab Dettagli e Campione). */
    public function opportunitaDettaglio(int $surveyId, OpportunityBrowser $browser, OpportunityPresenter $presenter, SurveyMatcher $matcher)
    {
        $row = $browser->find($surveyId);
        if (!$row) {
            return response()->json(['message' => 'Sondaggio non trovato.'], 404);
        }
        $survey = $presenter->detail($row);

        return response()->json([
            'title' => $survey['name'] ?: 'Sondaggio ' . $survey['id'],
            'html'  => view('partials.cint-opportunity-detail', [
                's'        => $survey,
                'sampling' => $matcher->analyze($presenter->rawData($row)), // solo JSON: nessuna query sugli iscritti
                'interval' => SurveyMatcher::DEFAULT_INTERVAL_HOURS,
            ])->render(),
        ]);
    }

    /**
     * AJAX, solo su richiesta dal tab Campione: simulazione del campione sugli iscritti.
     * Sola lettura: nessun campione, link o invito viene creato.
     */
    public function opportunitaCampione(Request $request, int $surveyId, OpportunityBrowser $browser, OpportunityPresenter $presenter, SurveyMatcher $matcher)
    {
        $row = $browser->find($surveyId);
        if (!$row) {
            return response()->json(['message' => 'Sondaggio non trovato.'], 404);
        }
        $hours = $request->query('ore', SurveyMatcher::DEFAULT_INTERVAL_HOURS);
        if (!is_numeric($hours) || (int) $hours < 0 || (int) $hours > SurveyMatcher::MAX_INTERVAL_HOURS) {
            return response()->json(['message' => 'Intervallo non valido: indicare un numero di ore tra 0 e ' . SurveyMatcher::MAX_INTERVAL_HOURS . '.'], 422);
        }

        $started = microtime(true);
        $out = $matcher->match($presenter->rawData($row), (int) $hours);
        $out['duration_ms'] = (int) round((microtime(true) - $started) * 1000);
        $out['computed_at'] = now()->format('d/m/Y H:i:s');

        return response()->json($out);
    }

    private function formatKpis(array $k): array
    {
        $last = $k['last_update'] ? Carbon::parse($k['last_update']) : null;

        return [
            'live'      => number_format($k['live'], 0, ',', '.'),
            'live_note' => 'su ' . number_format($k['total'], 0, ',', '.') . ' ricevuti dal feed',
            'avg_rpi'   => $k['avg_rpi'] !== null ? number_format($k['avg_rpi'], 2, ',', '.') . ($k['currency'] ? ' ' . $k['currency'] : '') : '–',
            'avg_loi'   => $k['avg_loi'] !== null ? number_format($k['avg_loi'], 1, ',', '.') . ' min' : '–',
            'last_date' => $last ? $last->format('d/m/Y') : '–',
            'last_time' => $last ? $last->format('H:i:s') : '',
        ];
    }
}
