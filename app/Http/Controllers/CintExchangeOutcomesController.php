<?php

namespace App\Http\Controllers;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintOutcomeBrowser;
use App\Services\CintExchange\CintRespondentOutcomeStore;
use App\Services\CintExchange\CintReviewPermission;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

/**
 * Cint Exchange - Esiti e verifiche: consultazione delle sessioni e dei casi Respondent Outcomes.
 * Scritture, solo sullo stato dei casi e mai su accrediti o inviti:
 * - overdue(): verifiche programmate scadute; la pagina lo richiede all'apertura e con "Aggiorna", non a ogni filtro;
 * - close(): chiusura manuale di un caso, solo per gli operatori autorizzati (CintReviewPermission).
 */
class CintExchangeOutcomesController extends Controller
{
    const TABS = ['esiti' => 'Esiti', 'verifiche' => 'Verifiche manuali'];

    /** Verifiche scadute per richiesta: la pagina ripete la chiamata finche' ne restano. */
    const OVERDUE_LIMIT = 200;

    const MYSQL_TABLE_MISSING = 1146;

    public function index(Request $request, CintOutcomeBrowser $browser, CintReviewPermission $permission)
    {
        $tab = $this->tab($request);
        $query = $request->query();

        return view('cintExchange-esiti', [
            'sections' => CintExchangeController::SECTIONS,
            'current'  => 'esiti',
            'tab'      => $tab,
            'tabs'     => self::TABS,
            'canClose' => $permission->operatorId(session('user')) !== null,
            'outcomes' => $browser->outcomeFilters($tab === 'esiti' ? $query : []),
            'reviews'  => $browser->reviewFilters($tab === 'verifiche' ? $query : []),
        ]);
    }

    /** AJAX: righe della scheda richiesta + contatori. Sola lettura. */
    public function data(Request $request, CintOutcomeBrowser $browser, CintReviewPermission $permission)
    {
        return $this->guarded(function () use ($request, $browser, $permission) {
            $tab = $this->tab($request);
            if ($tab === 'verifiche') {
                $filters = $browser->reviewFilters($request->query());
                $page = $browser->reviews($filters);
            } else {
                $filters = $browser->outcomeFilters($request->query());
                $page = $browser->sessions($filters);
            }

            return response()->json([
                'html'      => view($tab === 'verifiche' ? 'partials.cint-review-table' : 'partials.cint-outcome-table', [
                    'page' => $page, 'filters' => $filters, 'canClose' => $tab === 'verifiche' && $permission->operatorId(session('user')) !== null])->render(),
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
    public function detail(int $eventId, CintOutcomeBrowser $browser, CintReviewPermission $permission)
    {
        return $this->guarded(function () use ($eventId, $browser, $permission) {
            $d = $browser->detail($eventId);
            if (!$d) {
                return response()->json(['message' => 'Sessione non trovata.'], 404);
            }

            return response()->json(['html' => view('partials.cint-outcome-detail', [
                'd' => $d, 'canClose' => $permission->operatorId(session('user')) !== null])->render()]);
        });
    }

    /** POST AJAX: chiude un caso "da verificare" con motivazione e nota obbligatorie. */
    public function close(Request $request, int $eventId, CintRespondentOutcomeStore $store, CintReviewPermission $permission)
    {
        $operator = $permission->operatorId(session('user'));
        if ($operator === null) {
            return response()->json(['message' => 'Non sei autorizzato a chiudere le verifiche.'], 403);
        }
        $resolution = $request->input('motivazione');
        $note = $request->input('nota');
        $note = is_string($note) ? trim($note) : '';
        if (!is_string($resolution) || !array_key_exists($resolution, CintRespondentOutcomeStore::RESOLUTIONS)) {
            return response()->json(['message' => 'Scegli una motivazione.'], 422);
        }
        if (!CintRespondentOutcomeStore::validNote($note)) {
            return response()->json(['message' => mb_strlen($note) > CintRespondentOutcomeStore::NOTE_MAX
                ? 'La nota può avere al massimo ' . CintRespondentOutcomeStore::NOTE_MAX . ' caratteri.' : 'La nota è obbligatoria.'], 422);
        }

        return $this->guarded(function () use ($store, $eventId, $operator, $resolution, $note) {
            $answers = [
                'closed'         => [200, 'Verifica #' . $eventId . ' chiusa.'],
                'not_found'      => [404, 'Caso di verifica non trovato.'],
                'scheduled'      => [409, 'Il caso è ancora in attesa del redirect: potrai chiuderlo se risulterà da verificare.'],
                'already_closed' => [409, 'Il caso è già stato chiuso: nessuna modifica effettuata.'],
                'not_credited'   => [422, '«Accredito già effettuato» si può usare solo se i Bytes risultano accreditati.'],
                'failed'         => [503, 'Chiusura non registrata: riprova tra poco.'],
            ];
            list($code, $message) = $answers[$store->closeReview($eventId, $operator, $resolution, $note)];

            return response()->json(['message' => $message], $code);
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
