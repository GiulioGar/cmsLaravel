<?php

namespace App\Http\Controllers;

use App\Services\CintExchange\CintClock;
use App\Services\CintExchange\CintManualCreditService;
use App\Services\CintExchange\CintOutcomeBrowser;
use App\Services\CintExchange\CintRespondentOutcomeStore;
use App\Services\CintExchange\CintReviewPermission;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

/**
 * Cint Exchange - Esiti e verifiche: consultazione delle sessioni e dei casi Respondent Outcomes.
 * Scritture:
 * - overdue(): verifiche programmate scadute; la pagina lo richiede all'apertura e con "Aggiorna", non a ogni filtro;
 * - close(): chiusura manuale di un caso, solo per gli operatori autorizzati (CintReviewPermission);
 * - credit(): accredito manuale e chiusura del caso, solo admin (CintManualCreditService).
 */
class CintExchangeOutcomesController extends Controller
{
    const TABS = ['esiti' => 'Esiti', 'verifiche' => 'Verifiche manuali'];

    /** Verifiche scadute per richiesta: la pagina ripete la chiamata finche' ne restano. */
    const OVERDUE_LIMIT = 200;

    const MYSQL_TABLE_MISSING = 1146;

    public function index(Request $request, CintOutcomeBrowser $browser, CintReviewPermission $permission, CintManualCreditService $credit)
    {
        $tab = $this->tab($request);
        $query = $request->query();

        return view('cintExchange-esiti', [
            'sections' => CintExchangeController::SECTIONS,
            'current'  => 'esiti',
            'tab'      => $tab,
            'tabs'     => self::TABS,
            'canClose' => $permission->operatorId(session('user')) !== null,
            'canCredit' => $credit->enabled() && $permission->operatorId(session('user'), CintReviewPermission::CREDIT_ROLES) !== null,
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
    public function detail(int $eventId, CintOutcomeBrowser $browser, CintReviewPermission $permission, CintManualCreditService $credit)
    {
        return $this->guarded(function () use ($eventId, $browser, $permission, $credit) {
            $d = $browser->detail($eventId);
            if (!$d) {
                return response()->json(['message' => 'Sessione non trovata.'], 404);
            }

            // casi aperti per cui l'accredito e' previsto: condizioni gia' verificate, da ripetere all'autorizzazione
            $credits = [];
            if ($permission->operatorId(session('user'), CintReviewPermission::CREDIT_ROLES) !== null) {
                foreach ($d['events'] as $e) {
                    if ((int) $e->review_status === 2 && in_array($e->review_type, CintManualCreditService::TYPES, true)) {
                        $credits[$e->id] = $credit->check((int) $e->id);
                    }
                }
            }

            return response()->json(['html' => view('partials.cint-outcome-detail', [
                'd' => $d, 'credits' => $credits, 'canClose' => $permission->operatorId(session('user')) !== null])->render()]);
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
        if (!is_string($resolution) || !array_key_exists($resolution, CintRespondentOutcomeStore::RESOLUTIONS)) {
            return response()->json(['message' => 'Scegli una motivazione.'], 422);
        }
        $note = $this->note($request);
        if ($note['error'] !== null) {
            return response()->json(['message' => $note['error']], 422);
        }
        $note = $note['text'];

        return $this->guarded(function () use ($store, $eventId, $operator, $resolution, $note) {
            $answers = [
                'closed'         => [200, 'Verifica #' . $eventId . ' chiusa.'],
                'not_found'      => [404, 'Caso di verifica non trovato.'],
                'scheduled'      => [409, 'Il caso è ancora in attesa del redirect: potrai chiuderlo se risulterà da verificare.'],
                'already_closed' => [409, 'Il caso è già stato chiuso: nessuna modifica effettuata.'],
                'not_credited'   => [422, '«Accredito già effettuato» si può usare solo se i Bytes risultano accreditati.'],
                'note_too_long'  => [422, 'Su questo caso va conservata anche la nota dell\'autorizzazione: la nota di chiusura può avere al massimo '
                    . CintRespondentOutcomeStore::NOTE_MAX_AFTER_AUTHORIZATION . ' caratteri.'],
                'busy'           => [409, 'Un altro operatore sta lavorando su questo caso.'],
                'failed'         => [503, 'Chiusura non registrata: riprova tra poco.'],
            ];
            list($code, $message) = $answers[$store->closeReview($eventId, $operator, $resolution, $note)];

            return response()->json(['message' => $message], $code);
        });
    }

    /** POST AJAX: accredita i Bytes concordati di una completa Cint e chiude il caso. Conferma esplicita e nota obbligatorie. */
    public function credit(Request $request, int $eventId, CintManualCreditService $credit, CintReviewPermission $permission)
    {
        $operator = $permission->operatorId(session('user'), CintReviewPermission::CREDIT_ROLES);
        if ($operator === null) {
            return response()->json(['message' => 'Solo un amministratore può autorizzare un accredito.'], 403);
        }
        if (!$credit->enabled()) {
            return response()->json(['message' => CintManualCreditService::REASONS['disabled']], 403);
        }
        if ($request->input('conferma') !== true) {
            return response()->json(['message' => 'Conferma l\'accredito per procedere.'], 422);
        }
        $note = $this->note($request, CintRespondentOutcomeStore::NOTE_MAX_AUTHORIZATION);
        if ($note['error'] !== null) {
            return response()->json(['message' => $note['error']], 422);
        }

        return $this->guarded(function () use ($credit, $eventId, $operator, $note) {
            $r = $credit->authorize($eventId, $operator, $note['text']);
            $code = $r['status'] === CintManualCreditService::CREDITED ? 200 : ($r['reason'] === 'not_found' ? 404 : 409);

            return response()->json(['status' => $r['status'], 'message' => $r['message']], $code);
        });
    }

    /** @return array text, error (null se valida) */
    private function note(Request $request, int $max = CintRespondentOutcomeStore::NOTE_MAX): array
    {
        $note = $request->input('nota');
        $note = is_string($note) ? trim($note) : '';
        $error = CintRespondentOutcomeStore::validNote($note, $max) ? null
            : (mb_strlen($note) > $max ? 'La nota può avere al massimo ' . $max . ' caratteri.' : 'La nota è obbligatoria.');

        return ['text' => $note, 'error' => $error];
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
