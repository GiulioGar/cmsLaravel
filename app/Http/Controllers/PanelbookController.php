<?php

namespace App\Http\Controllers;

use App\Services\PanelbookIconService;
use App\Services\PanelbookService;
use Illuminate\Http\Request;

class PanelbookController extends Controller
{
    private $panelbook;
    private $icons;

    public function __construct(PanelbookService $panelbook, PanelbookIconService $icons)
    {
        $this->panelbook = $panelbook;
        $this->icons = $icons;
    }

    public function index()
    {
        return view('panelbook', [
            'overview' => $this->panelbook->breakdown(),
            'targets'  => $this->icons->decorate($this->panelbook->targets()),
            'icons'    => $this->icons->catalog(),
        ]);
    }

    public function target(int $id)
    {
        $target = $this->panelbook->findTarget($id);

        if (!$target) {
            return response()->json(['success' => false, 'message' => 'Target non trovato.'], 404);
        }

        $data = $this->panelbook->breakdown($id);
        $panelTotal = $this->panelTotal();

        return response()->json([
            'success' => true,
            'target'  => [
                'id'         => (int) $target->id,
                'name'       => trim($target->tag),
                'assigned'   => $this->panelbook->assignedCount($id),
                'panelTotal' => $panelTotal,
                'sharePct'   => $panelTotal > 0 ? round($data['total'] * 100 / $panelTotal, 2) : 0,
            ],
            'data'    => $data,
        ]);
    }

    public function saveIcon(Request $request, int $id)
    {
        $request->validate([
            'icon' => 'required|string|in:' . implode(',', array_keys(PanelbookIconService::ICONS)),
        ]);

        if (!$this->panelbook->findTarget($id)) {
            return response()->json(['success' => false, 'message' => 'Target non trovato.'], 404);
        }

        $key = $request->input('icon');
        $this->icons->save($id, $key);

        return response()->json([
            'success'   => true,
            'icon'      => $key,
            'iconClass' => PanelbookIconService::ICONS[$key][0],
        ]);
    }

    /** Report A4 da salvare come PDF col browser: panoramica, o target se passato ?target=ID. */
    public function report(Request $request)
    {
        $targets = $this->icons->decorate($this->panelbook->targets());
        $target = null;
        $targetId = null;

        if ($request->filled('target')) {
            $targetId = (int) $request->input('target');
            $target = collect($targets)->firstWhere('id', $targetId);
            abort_if(!$target, 404, 'Target non trovato.');
        }

        $data = $this->panelbook->breakdown($targetId);

        if ($target) {
            $target['panelTotal'] = $this->panelTotal();
            $target['sharePct'] = $target['panelTotal'] > 0 ? $data['total'] * 100 / $target['panelTotal'] : 0;
        }

        return view('panelbook-report', compact('data', 'target', 'targets'));
    }

    private function panelTotal(): int
    {
        return \App\Models\UserInfo::query()->attiviEConfermati()->count();
    }
}
