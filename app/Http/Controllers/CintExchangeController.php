<?php

namespace App\Http\Controllers;

use App\Services\CintExchange\CintExchangeClient;
use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintSampleBatchService;
use App\Services\CintExchange\CintSampleExportService;
use App\Services\CintExchange\IncentiveCalculator;
use App\Services\CintExchange\IncentiveSettings;
use App\Services\CintExchange\OpportunityBrowser;
use App\Services\CintExchange\OpportunityPresenter;
use App\Services\CintExchange\SimulationService;
use App\Services\CintExchange\SurveyMatcher;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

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
        'esiti'          => ['label' => 'Esiti e verifiche', 'icon' => 'bi-clipboard-check', 'route' => 'cintExchange.esiti'],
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

    /** RPI di esempio (USD) per l'anteprima dell'incentivo nella Configurazione. */
    const INCENTIVE_EXAMPLES = ['0.50', '1.00', '2.50', '5.00'];

    public function configurazione(CintExchangeClient $client, IncentiveSettings $incentive)
    {
        return view('cintExchange-configurazione', [
            'sections'  => self::SECTIONS,
            'current'   => 'configurazione',
            'settings'  => $client->summary(),
            'missing'   => $client->missingSettings(),
            'incentive' => $incentive->current(),
            'examples'  => $this->incentiveExamples($incentive),
        ]);
    }

    /** POST AJAX: salva percentuale, cambio USD/EUR, minimo e massimo Bytes e rendimento minimo della distribuzione. */
    public function saveIncentive(Request $request, IncentiveSettings $incentive)
    {
        list($values, $errors) = $incentive->validate($request->only(['percent', 'usd_eur_rate', 'min_bytes', 'max_bytes', 'min_margin_per_1000']));
        if ($errors) {
            return response()->json(['ok' => false, 'message' => 'Controlla i valori evidenziati.', 'errors' => $errors], 422);
        }

        try {
            $incentive->save($values, session('user_name') ?: 'staff');
        } catch (\RuntimeException $e) {
            Log::warning('cintExchange: salvataggio parametri incentivo non riuscito - ' . $e->getMessage());

            return response()->json(['ok' => false, 'message' => 'Salvataggio non riuscito: verifica i permessi di scrittura su storage/app.'], 500);
        }

        $current = $incentive->current();

        return response()->json([
            'ok'            => true,
            'message'       => 'Parametri salvati: valgono da subito per le opportunità. I campioni già preparati conservano l\'incentivo concordato.',
            'incentive'     => $current,
            'meta_text'     => 'Ultima modifica il ' . CintClock::display($current['updated_at'], 'd/m/Y H:i') . ($current['updated_by'] ? ' da ' . $current['updated_by'] : ''),
            'examples_html' => view('partials.cint-incentive-examples', ['examples' => $this->incentiveExamples($incentive)])->render(),
        ]);
    }

    private function incentiveExamples(IncentiveSettings $incentive): array
    {
        $calculator = new IncentiveCalculator($incentive->incentiveParams());
        $out = [];
        foreach (self::INCENTIVE_EXAMPLES as $rpi) {
            $r = $calculator->calculate($rpi, 'USD');
            $out[] = [
                'rpi'      => number_format((float) $rpi, 2, ',', '.') . ' USD',
                'rpi_eur'  => $r['rpi_eur'] !== null ? number_format($r['rpi_eur'], 2, ',', '.') . ' €' : null,
                'bytes'    => $r['bytes'] !== null ? number_format($r['bytes'], 0, ',', '.') : null,
                'margin'   => $r['margin_eur'] !== null ? number_format($r['margin_eur'], 2, ',', '.') . ' €' : null,
                'eligible' => $r['eligible'],
                'capped'   => $r['capped'],
                'message'  => $r['message'],
            ];
        }

        return $out;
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
            'sorts'    => OpportunityBrowser::SORTS,
            'sampling' => OpportunityBrowser::SAMPLING,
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
            'total'     => $page->total(),
            'page'      => $page->currentPage(),
            'loaded_at' => CintClock::display(time(), 'H:i:s'),
        ]);
    }

    /**
     * POST AJAX: simulazione massiva (automatica su tutte le attive, oppure sulla selezione). SOLA LETTURA:
     * nessun campione, link o invito; nella risposta solo riepiloghi e conteggi, mai UID.
     */
    public function opportunitaSimula(Request $request, SimulationService $simulation)
    {
        $mode = (string) $request->input('modalita', 'auto');
        if (!in_array($mode, SimulationService::MODES, true)) {
            return response()->json(['message' => 'Modalità di simulazione non valida.'], 422);
        }
        $ids = [];
        if ($mode === 'selezione') {
            foreach ((array) $request->input('ids', []) as $id) {
                if (is_scalar($id) && ctype_digit((string) $id)) {
                    $ids[] = (int) $id;
                }
            }
            if (!$ids) {
                return response()->json(['message' => 'Nessuna opportunità selezionata.'], 422);
            }
            if (count($ids) > SimulationService::MAX_SELECTION) {
                return response()->json(['message' => 'Selezione troppo ampia: massimo ' . SimulationService::MAX_SELECTION . ' opportunità.'], 422);
            }
        }

        // una simulazione alla volta: evita richieste duplicate e carichi sovrapposti
        $lock = Cache::lock('cint_exchange.simulation', 300);
        if (!$lock->get()) {
            return response()->json(['message' => 'Una simulazione è già in corso: attendi qualche secondo e riprova.'], 409);
        }
        try {
            $summary = $simulation->run($mode, $ids);
        } catch (\Throwable $e) {
            Log::warning('cintExchange: simulazione non riuscita - ' . get_class($e) . ': ' . $e->getMessage());

            return response()->json(['message' => 'Simulazione non riuscita: riprova; se il problema persiste verifica il log del CMS.'], 500);
        } finally {
            $lock->release();
        }
        if (isset($summary['error'])) {
            return response()->json(['message' => $summary['error'], 'unavailable' => $summary['unavailable']], 422);
        }

        return response()->json([
            'html'    => view('partials.cint-simulation-result', ['r' => $summary])->render(),
            'summary' => array_diff_key($summary, ['rows' => true]),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Campioni (prenotazione degli iscritti, esportazione CSV / Copia; nessun invio)
    |--------------------------------------------------------------------------
    */

    /**
     * POST AJAX: prepara il campione della simulazione vista dall'operatore. La distribuzione viene ricalcolata
     * lato server; se e' cambiata (impronta diversa) nulla viene salvato e si restituisce il riepilogo aggiornato.
     */
    public function campionePrepara(Request $request, CintSampleBatchService $batches)
    {
        $mode = (string) $request->input('modalita', 'auto');
        $fingerprint = (string) $request->input('impronta', '');
        if (!in_array($mode, SimulationService::MODES, true) || !preg_match('/^[0-9a-f]{40}$/', $fingerprint)) {
            return response()->json(['message' => 'Richiesta non valida: esegui di nuovo la simulazione.'], 422);
        }
        $ids = [];
        if ($mode === 'selezione') {
            foreach ((array) $request->input('ids', []) as $id) {
                if (is_scalar($id) && ctype_digit((string) $id)) {
                    $ids[] = (int) $id;
                }
            }
            if (!$ids || count($ids) > SimulationService::MAX_SELECTION) {
                return response()->json(['message' => 'Selezione non valida: esegui di nuovo la simulazione.'], 422);
            }
        }

        try {
            $result = $batches->prepare($mode, $ids, $fingerprint, $this->currentUserId());
        } catch (\Throwable $e) {
            Log::warning('cintExchange: preparazione campione non riuscita (rollback) - ' . get_class($e) . ': ' . $e->getMessage());

            return response()->json(['message' => 'Preparazione non riuscita: nessun dato salvato. Riprova; se il problema persiste verifica il log del CMS.'], 500);
        }

        switch ($result['status']) {
            case 'created':
                return response()->json([
                    'message' => 'Campione #' . $result['batch']['id'] . ' preparato.',
                    'batch'   => $result['batch'],
                    'html'    => view('partials.cint-sample-created', ['b' => $result['batch'], 'minutes' => CintSampleBatchService::reservationMinutes()])->render(),
                ], 201);
            case 'stale':
                return response()->json([
                    'message' => $result['message'],
                    'html'    => view('partials.cint-simulation-result', ['r' => $result['summary'], 'stale' => $result['message']])->render(),
                    'summary' => array_diff_key($result['summary'], ['rows' => true]),
                ], 409);
            case 'busy':
                return response()->json(['message' => $result['message']], 423);
            default:
                return response()->json(['message' => $result['message']], 422);
        }
    }

    /** AJAX: elenco compatto dei campioni (pulizia lazy delle prenotazioni scadute). */
    public function campioni(CintSampleBatchService $batches)
    {
        $ready = CintSampleBatchService::tablesExist();

        return response()->json([
            'html' => view('partials.cint-sample-list', ['batches' => $ready ? $batches->recent() : [], 'ready' => $ready])->render(),
        ]);
    }

    /** AJAX: dettaglio aggregato per sondaggio di un campione (nessun UID). */
    public function campioneDettaglio(int $batchId, CintSampleBatchService $batches)
    {
        $detail = $batches->detail($batchId);
        if (!$detail) {
            return response()->json(['message' => 'Campione non trovato.'], 404);
        }

        return response()->json(['html' => view('partials.cint-sample-detail', ['d' => $detail])->render()]);
    }

    /** POST AJAX: annulla un campione preparato e libera le prenotazioni; lo storico resta. */
    public function campioneAnnulla(int $batchId, CintSampleBatchService $batches)
    {
        $result = $batches->cancel($batchId);
        if ($result['status'] !== 'cancelled') {
            return response()->json(['message' => $result['message']], $result['status'] === 'not_found' ? 404 : 422);
        }

        return response()->json([
            'message'  => 'Campione #' . $batchId . ' annullato: ' . number_format($result['released'], 0, ',', '.') . ' prenotazioni liberate.',
            'released' => $result['released'],
        ]);
    }

    /**
     * POST AJAX: CSV e Copia di un campione (stesso contenuto). Verifica prima i Supplier Link e i redirect di ogni
     * survey; con un problema nessun file e nessun cambio di stato. Nessuna email, nessun sent_at.
     */
    public function campioneEsporta(int $batchId, CintSampleExportService $export)
    {
        try {
            $result = $export->export($batchId);
        } catch (\Throwable $e) {
            Log::warning('cintExchange: esportazione campione non riuscita - ' . get_class($e));

            return response()->json(['message' => 'Esportazione non riuscita: nessun file prodotto. Riprova; se il problema persiste verifica il log del CMS.'], 500);
        }
        if ($result['status'] !== 'exported') {
            return response()->json(['message' => $result['message']], $result['status'] === 'not_found' ? 404 : 422);
        }

        return response()->json([
            'message'    => 'Campione #' . $batchId . ' esportato: ' . number_format($result['rows'], 0, ',', '.') . ' iscritti su '
                . $result['surveys'] . ($result['surveys'] === 1 ? ' sondaggio' : ' sondaggi') . '. Nessuna email inviata.',
            'rows'       => $result['rows'],
            'filename'   => $result['filename'],
            'csv_text'   => $result['csv_text'],
            'csv_base64' => base64_encode($result['csv_text']),
            'batch'      => $result['batch'],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * POST AJAX: conferma dell'operatore, immediatamente prima di inviare con il mailer le email di un campione esportato.
     * Abilita gli inviti (sent_at, stato "Inviato"), non invia email. Serve la conferma esplicita dell'operatore.
     */
    public function campioneConfermaInvio(Request $request, int $batchId, CintSampleBatchService $batches)
    {
        if (!in_array($request->input('conferma'), [true, 1, '1'], true)) {
            return response()->json(['message' => 'Spunta la conferma prima di procedere.'], 422);
        }
        try {
            $result = $batches->confirmSent($batchId);
        } catch (\Throwable $e) {
            Log::warning('cintExchange: conferma invio campione #' . $batchId . ' non riuscita (rollback) - ' . get_class($e));

            return response()->json(['message' => 'Conferma non riuscita: nessun dato modificato. Riprova; se il problema persiste verifica il log del CMS.'], 500);
        }
        if ($result['status'] !== 'sent') {
            $codes = ['not_found' => 404, 'already' => 409];

            return response()->json(['message' => $result['message']], $codes[$result['status']] ?? 422);
        }
        // nessuna colonna per l'operatore: la traccia di chi ha confermato e' solo nel log
        Log::info('cintExchange: invio campione #' . $batchId . ' confermato, inviti ' . $result['invites'] . ', operatore ' . ($this->currentUserId() ?? 'n.d.'));

        return response()->json([
            'message' => 'Invio del campione #' . $batchId . ' confermato: ' . number_format($result['invites'], 0, ',', '.')
                . ($result['invites'] === 1 ? ' invito abilitato' : ' inviti abilitati') . '. Ora invia subito le email con il mailer: il CMS non le invia.',
            'invites' => $result['invites'],
            'batch'   => $result['batch'],
        ]);
    }

    /** ID dell'operatore (t_users.id) dalla sessione del CMS. */
    private function currentUserId()
    {
        $user = session('user');
        if (is_object($user)) {
            $user = $user->id ?? null;
        }

        return is_numeric($user) ? (int) $user : null;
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
                'interval' => SurveyMatcher::defaultIntervalHours(),
                'maxInvites24h' => SurveyMatcher::defaultMaxInvites24h(),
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
        $hours = $request->query('ore', SurveyMatcher::defaultIntervalHours());
        if (!is_numeric($hours) || (int) $hours < 0 || (int) $hours > SurveyMatcher::MAX_INTERVAL_HOURS) {
            return response()->json(['message' => 'Intervallo non valido: indicare un numero di ore tra 0 e ' . SurveyMatcher::MAX_INTERVAL_HOURS . '.'], 422);
        }

        $max24 = $request->query('max24', SurveyMatcher::defaultMaxInvites24h());
        if (!is_numeric($max24) || (int) $max24 != $max24 || (int) $max24 < 1 || (int) $max24 > SurveyMatcher::MAX_INVITES_24H_LIMIT) {
            return response()->json(['message' => 'Limite non valido: indicare un numero di inviti nelle 24 ore tra 1 e ' . SurveyMatcher::MAX_INVITES_24H_LIMIT . '.'], 422);
        }

        $started = microtime(true);
        $out = $matcher->match($presenter->rawData($row), (int) $hours, (int) $max24);
        $out['duration_ms'] = (int) round((microtime(true) - $started) * 1000);
        $out['computed_at'] = CintClock::display(time(), 'd/m/Y H:i:s');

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
            'last_date' => $last ? CintClock::display($last, 'd/m/Y') : '–',
            'last_time' => $last ? CintClock::display($last, 'H:i:s') : '',
        ];
    }
}
