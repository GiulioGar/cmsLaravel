<?php

namespace App\Http\Controllers;

use App\Services\FieldControlSreService;
use App\Services\SimilarityReportService;
use Illuminate\Http\Request;

/** "Controlla duplicati" della pagina Controllo Qualita'. */
class SimilarityController extends Controller
{
    /** @var SimilarityReportService */
    private $report;
    /** @var FieldControlSreService */
    private $sre;

    public function __construct(SimilarityReportService $report, FieldControlSreService $sre)
    {
        $this->report = $report;
        $this->sre    = $sre;
    }

    public function check(Request $request)
    {
        ini_set('memory_limit', '512M');
        set_time_limit(0);
        list($prj, $sid) = $this->survey($request);

        return response()->json($this->report->report($this->directory($prj, $sid), $prj, $sid));
    }

    public function answers(Request $request)
    {
        list($prj, $sid) = $this->survey($request);
        $files = $request->validate(['files' => 'required|array|min:1|max:3000', 'files.*' => 'string|max:80'])['files'];

        return response()->json($this->report->compare($this->directory($prj, $sid), $files, $prj, $sid));
    }

    public function flags(Request $request)
    {
        list($prj, $sid) = $this->survey($request);
        $links = $this->report->links($prj, $sid);

        return response()->json(['flagged_uids' => array_map('strval', array_keys($links)), 'links' => (object) $links]);
    }

    public function flag(Request $request)
    {
        return $this->change($request, 'flag');
    }

    public function unflag(Request $request)
    {
        return $this->change($request, 'unflag');
    }

    private function change(Request $request, string $action)
    {
        list($prj, $sid) = $this->survey($request);
        $uids = $request->validate(['uids' => 'required|array|max:3000', 'uids.*' => 'string|max:120'])['uids'];
        $uids = array_values(array_unique(array_filter($uids, [SimilarityReportService::class, 'isFlaggable'])));
        if (count($uids) < 2) {
            return response()->json(['error' => 'Servono almeno 2 persone diverse del panel'], 422);
        }

        $this->report->{$action}($prj, $sid, $uids);

        return response()->json(['success' => true, 'count' => count($uids), 'links' => (object) $this->report->links($prj, $sid)]);
    }

    private function survey(Request $request): array
    {
        $data = $request->validate([
            'prj' => ['required', 'string', 'regex:/^[A-Za-z0-9_\-]+\z/'],
            'sid' => ['required', 'string', 'regex:/^[A-Za-z0-9_\-]+\z/'],
        ]);

        return [$data['prj'], $data['sid']];
    }

    private function directory(string $prj, string $sid): string
    {
        $directory = $this->sre->resolveResultsDirectory($prj, $sid);
        abort_if($directory === null, 404, 'Cartella dei risultati non trovata');

        return rtrim($directory, '/\\');
    }
}
