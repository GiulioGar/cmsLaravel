<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\PrimisApiService;
use App\Services\PanoramicaService;
use App\Services\PanoramicaDigestService;
use App\Services\ExitFilterService;
use App\Services\ExitQuestionService;
use App\Services\MulticountryService;
use App\Services\CiroSurveyService;

class PanoramicaController extends Controller
{
    public function index(Request $request, PrimisApiService $primis, PanoramicaService $panoramica)
    {
        $prj = (string) $request->query('prj');
        $sid = (string) $request->query('sid');

        $panelData = DB::table('t_panel_control')->where('sur_id', $sid)->first();

        $ricercheInCorso = DB::table('t_panel_control')
            ->where('stato', 0)
            ->orderBy('description', 'asc')
            ->get(['sur_id', 'description', 'prj']);

        $multiCountry = MulticountryService::parse($panelData->paese ?? null);
        $country = (string) $request->query('country', '');
        if (!in_array($country, array_column($multiCountry['countries'] ?? [], 'code'), true)) {
            $country = '';
        }
        $panoramica->setCountry($country);
        $panoramica->setExcludedKinds((string) $request->query('exclude', ''));
        $kindCounts = $panoramica->getKindCounts($prj, $sid);

        $questions = $panoramica->getQuestionCatalog($primis, $prj, $sid);
        $summary = $panoramica->getSummary($prj, $sid);
        $panels = $panoramica->getPanelMap($prj, $sid);
        $digest = app(PanoramicaDigestService::class)->build($summary, $questions, app(ExitQuestionService::class)->order($prj, $sid));

        return view('panoramica', [
            'prj' => $prj,
            'sid' => $sid,
            'panelData' => $panelData,
            'ricercheInCorso' => $ricercheInCorso,
            'multiCountry' => $multiCountry,
            'country' => $country,
            'kindCounts' => $kindCounts,
            'excluded' => $kindCounts ? $panoramica->excludedKinds() : [],
            'questions' => $questions,
            'summary' => $summary,
            'digest' => $digest,
            'variableLabels' => $panoramica->getVariableLabels($prj, $sid, $summary, $questions),
            'hasMultiplePanels' => count($panels['complete_panels']) > 1,
        ]);
    }

    public function question(Request $request, PrimisApiService $primis, PanoramicaService $panoramica)
    {
        $prj = (string) $request->query('prj');
        $sid = (string) $request->query('sid');
        $questionId = (int) $request->query('question_id');

        if ($prj === '' || $sid === '' || $questionId <= 0) {
            return response()->json(['success' => false, 'message' => 'Parametri mancanti (prj, sid o question_id).']);
        }

        $panoramica->setCountry((string) $request->query('country', ''));
        $panoramica->setExcludedKinds((string) $request->query('exclude', ''));

        $catalog = $panoramica->getQuestionCatalog($primis, $prj, $sid);
        $question = $panoramica->findQuestion($catalog, $questionId);
        if ($question === null) {
            return response()->json(['success' => false, 'message' => 'Domanda non trovata.']);
        }

        $cross = null;
        $crossKey = trim((string) $request->query('cross', ''));
        if ($crossKey !== '') {
            $cross = $panoramica->resolveCross($prj, $sid, $crossKey, $catalog, $question);
            if ($cross === null) {
                return response()->json(['success' => false, 'message' => 'Incrocio non valido per questa domanda.']);
            }
        }

        // Quale risposta fa uscire: stesso ragionamento della Sintesi
        $summary = $panoramica->getSummary($prj, $sid);
        $exitFilters = [];
        foreach (ExitFilterService::FILTERS as $status) {
            $exitFilters[$status] = app(ExitFilterService::class)->explain($status, $questionId, $summary, $question);
        }

        return response()->json([
            'success' => true,
            'data' => $panoramica->analyzeQuestion($prj, $sid, $question, $cross) + ['exit_filters' => $exitFilters],
        ]);
    }

    /**
     * Export CSV delle risposte grezze di una domanda aperta (IID, UID,
     * stato, lingua, risposta), per la ricodifica manuale fuori sistema.
     */
    public function exportOpen(Request $request, PrimisApiService $primis, PanoramicaService $panoramica)
    {
        $prj = (string) $request->query('prj');
        $sid = (string) $request->query('sid');
        $questionId = (int) $request->query('question_id');

        if ($prj === '' || $sid === '' || $questionId <= 0) {
            abort(404);
        }

        $catalog = $panoramica->getQuestionCatalog($primis, $prj, $sid);
        $question = $panoramica->findQuestion($catalog, $questionId);
        if ($question === null || $question['type'] !== 'open') {
            abort(404);
        }

        $country = (string) $request->query('country', '');
        $panoramica->setCountry($country);
        $suffix = preg_match('/^[A-Z]{3}$/', $country) ? '_' . $country : '';

        $panoramica->setExcludedKinds((string) $request->query('exclude', ''));
        if ($panoramica->getKindCounts($prj, $sid)) {
            foreach ($panoramica->excludedKinds() as $kind) {
                $suffix .= '_senza_' . strtolower(CiroSurveyService::SPECIAL_KINDS[$kind]['label']);
            }
        }

        $filename = 'risposte_aperte_' . $sid . '_q' . $questionId . $suffix . '.csv';

        return response()->streamDownload(function () use ($panoramica, $prj, $sid, $question) {
            $panoramica->streamOpenAnswersCsv($prj, $sid, $question);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Vista aggregata di una famiglia loop (es. Q12p per tutti i personaggi):
     * una riga per domanda del ciclo, invece di aprirle una per una.
     */
    public function family(Request $request, PrimisApiService $primis, PanoramicaService $panoramica)
    {
        $prj = (string) $request->query('prj');
        $sid = (string) $request->query('sid');
        $prefix = (string) $request->query('prefix');

        if ($prj === '' || $sid === '' || $prefix === '') {
            return response()->json(['success' => false, 'message' => 'Parametri mancanti (prj, sid o prefix).']);
        }

        $panoramica->setCountry((string) $request->query('country', ''));
        $panoramica->setExcludedKinds((string) $request->query('exclude', ''));

        $catalog = $panoramica->getQuestionCatalog($primis, $prj, $sid);
        $members = array_values(array_filter($catalog, function ($q) use ($prefix) {
            return ($q['loop'] ?? null) === $prefix;
        }));

        if (count($members) < 2) {
            return response()->json(['success' => false, 'message' => 'Famiglia non trovata.']);
        }

        return response()->json([
            'success' => true,
            'data' => $panoramica->analyzeFamily($prj, $sid, $members),
        ]);
    }
}
