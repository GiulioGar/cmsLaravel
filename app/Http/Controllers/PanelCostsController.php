<?php

namespace App\Http\Controllers;

use App\Services\PanelCostsReportService;
use Illuminate\Http\Request;

class PanelCostsController extends Controller
{
    private $report;

    public function __construct(PanelCostsReportService $report)
    {
        $this->report = $report;
    }

    public function index(Request $request)
    {
        $year = $this->report->normalizeYear($request->query('anno', date('Y')));

        return view('panelCosts', [
            'years'  => $this->report->years(),
            'year'   => $year,
            'report' => $this->report->build($year),
        ]);
    }

    /** Dati di un anno per il cambio dalla tendina, senza ricaricare la pagina */
    public function data(Request $request)
    {
        $year = $this->report->normalizeYear($request->query('anno'));

        return response()->json(['success' => true, 'report' => $this->report->build($year)]);
    }
}
