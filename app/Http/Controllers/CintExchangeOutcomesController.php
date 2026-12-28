<?php

namespace App\Http\Controllers;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintOutcomeBrowser;
use App\Services\CintExchange\CintRespondentOutcomeStore;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

/**
 * Cint Exchange - Esiti e verifiche: consultazione delle sessioni e dei casi Respondent Outcomes.
 * Unica scrittura: overdue(), il passaggio di stato delle verifiche programmate scadute (nessun accredito, storno o
 * chiusura manuale). La pagina lo richiede in POST all'apertura e con "Aggiorna", mai a ogni filtro o cambio pagina.
 */
class CintExchangeOutcomesController extends Controller
{
    const TABS = ['esiti' => 'Esiti', 'verifiche' => 'Verifiche manuali'];

    /** Verifiche scadute per richiesta: la pagina ripete la chiamata finche' ne restano. */
    const OVERDUE_LIMIT = 200;

    const MYSQL_TABLE_MISSING = 1146;

    public function index(Request $request, CintOutcomeBrowser $browser)
    {
        $tab = $this->tab($request);
        $query = $request->query();

        return view('cintExchange-esiti', [
            'sections' => CintExchangeController::SECTIONS,
            'current'  => 'esiti',
            'tab'      => $tab,
            'tabs'     => self::TABS,
            'outcomes' => $browser->outcomeFilters($tab === 'esiti' ? $query : []),
            'reviews'  => $browser->reviewFilters($tab === 'verifiche' ? $query : []),
        ]);
    }

    /** AJAX: righe della scheda richiesta + contatori. Sola lettura. */
    public function data(Request $request, CintOutcomeBrowser $browser)
    {
        return $this->guarded(function () use ($request, $browser) {
            $tab = $this->tab($request);
            if ($tab === 'verifiche') {
                $filters = $browser->reviewFilters($request->query());
                $page = $browser->reviews($filters);
            } else {
                $filters = $browser->outcomeFilters($request->query());
                $page = $browser->sessions($filters);
            }

            return response()->json([
                'html'      => view($tab === 'verifiche' ? 'partials.cint-review-table' : 'partials.cint-outcome-table', ['page' => $page, 'filters' => $filters])->render(),
                'counters'  => $browser->counters(),
                'total'     => $page->total(),
                'page'      => $page->currentPage(),
                'loaded_at' => CintClock::display(time(), 'H:i:s'),
            ]);
        });
    }

    /** POST AJAX: complete programmate scadute -> chiuse se accreditate dal redirect, altrimenti da verificare. */
    public function overdue(CintRespondentOutcomeStore $store)
    {
        return $this->guarded(function () use ($store) {
            $r = $store->processDueReviews(self::OVERDUE_LIMIT);

            return response()->json($r + ['more' => $r['failed'] === 0 && $r['checked'] >= self::OVERDUE_LIMIT]);
        });
    }

    /** AJAX: sessione e comunicazioni ricevute, a partire da un evento. */
    public function detail(int $eventId, CintOutcomeBrowser $browser)
    {
        return $this->guarded(function () use ($eventId, $browser) {
            $d = $browser->detail($eventId);
            if (!$d) {
                return response()->json(['message' => 'Sessione non trovata.'], 404);
            }

            return response()->json(['html' => view('partials.cint-outcome-detail', ['d' => $d])->render()]);
        });
    }

    private function tab(Request $request): string
    {
        return $request->query('scheda') === 'verifiche' ? 'verifiche' : 'esiti';
    }

    /** Tabelle assenti (es. un database locale senza lo script SQL): messaggio chiaro invece di un errore generico. */
    private function guarded(callable $action)
    {
        try {
            return $action();
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) !== self::MYSQL_TABLE_MISSING) {
                throw $e;
            }

            return response()->json(['message' => 'In questo database non ci sono le tabelle Cint necessarie (docs/sql/cint_exchange_respondent_outcomes.sql).'], 503);
        }
    }
}
