<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\UidGeneratorService;
use App\Services\FieldControlSreService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class AbilitaUidController extends Controller
{
    private const HISTORY_RESETTABLE_EVENT_TYPES = [
        'interview_complete',
        'interview_complete_cint',
        'interview_screenout',
        'interview_quotafull',
        'withdraw',
    ];

    /** sid/prj finiscono nei percorsi su disco: solo lettere, numeri, _ e - */
    private const IDENTIFIER_PATTERN = '/^[A-Za-z0-9_-]+$/';

    private function hasInvalidIdentifiers($sid, $prj): bool
    {
        return !preg_match(self::IDENTIFIER_PATTERN, (string) $sid)
            || !preg_match(self::IDENTIFIER_PATTERN, (string) $prj);
    }

    private function invalidIdentifiersResponse()
    {
        return response()->json([
            'success' => false,
            'message' => 'SID o progetto non validi.'
        ], 400);
    }

    public function index()
    {
        $surveys = DB::table('t_surveys')
            ->select('sid', 'prj_name')
            ->where('status', 2)
            ->orderByRaw("
                CASE
                    WHEN sid REGEXP '^R[0-9]+' THEN 1
                    ELSE 0
                END DESC
            ")
            ->orderByRaw("
                CASE
                    WHEN sid REGEXP '^R[0-9]+' THEN CAST(SUBSTRING(sid, 2) AS UNSIGNED)
                    ELSE NULL
                END DESC
            ")
            ->orderBy('sid', 'desc')
            ->get();

        $panels = DB::table('t_fornitoripanel')
            ->select('id', 'panel_code', 'name', 'red_3', 'red_4', 'red_5', 'complete', 'spesa')
            ->orderBy('panel_code', 'asc')
            ->get();

                return view('abilitaUid', [
                    'surveys' => $surveys,
                    'panels' => $panels,
                    'generatedLinks' => [],
                    'successMessage' => null,
                    'formData' => [
                        'sid' => '',
                        'prj' => '',
                        'panel_code' => '',
                        'num_links' => '',
                        'extra_vars' => '',
                        'include_uid' => false,
                    ],
                ]);
    }

public function store(Request $request)
{

Log::info('ABILITA UID STORE START', [
    'sid' => $request->sid,
    'panel_code' => $request->panel_code,
    'num_links' => $request->num_links,
    'extra_vars' => $request->input('extra_vars'),
    'time' => now()->format('Y-m-d H:i:s.u'),
]);

    $request->validate([
        'sid' => ['required', 'string', 'regex:' . self::IDENTIFIER_PATTERN, 'exists:t_surveys,sid'],
        'prj' => ['required', 'string', 'regex:' . self::IDENTIFIER_PATTERN],
        'panel_code' => 'required|integer|exists:t_fornitoripanel,panel_code',
        'num_links' => 'required|integer|min:1|max:100000',
        'extra_vars' => 'nullable|string',
        'include_uid' => 'nullable|boolean',
    ]);

    $sid = $request->sid;
    $prj = strtoupper(trim($request->prj));
    $extraVarsRaw = trim((string) $request->input('extra_vars'));
    $extraVarsString = '';
    $includeUid = $request->boolean('include_uid');
    $extraColumns = []; // nome variabile => valore, esportate come colonne CSV

    if ($extraVarsRaw !== '') {
        $pairs = explode(';', $extraVarsRaw);

        $formatted = [];

        foreach ($pairs as $pair) {
            $pair = trim($pair);

            // accetto solo key=value validi
            if ($pair !== '' && strpos($pair, '=') !== false) {
                $formatted[] = $pair;

                [$name, $value] = explode('=', $pair, 2);

                if (trim($name) !== '') {
                    $extraColumns[trim($name)] = trim($value);
                }
            }
        }

        if (!empty($formatted)) {
            $extraVarsString = '&' . implode('&', $formatted);
        }
    }

    $panel = DB::table('t_fornitoripanel')
        ->where('panel_code', $request->panel_code)
        ->first();

    if (!$panel) {
        return back()->withErrors(['panel_code' => 'Panel non trovato']);
    }

    $generator = new UidGeneratorService();
    $uids = $generator->generateBatch($panel->name, (int) $request->num_links);

    $previewLinks = [];
    $previewLimit = 200;
    $rowsToInsert = [];

    $exportDir = storage_path('app/abilita_uid_exports');

    if (!File::exists($exportDir)) {
        File::makeDirectory($exportDir, 0755, true);
    }

    $exportToken = uniqid('abilita_uid_', true);
    $exportFilename = "links_{$panel->panel_code}_{$sid}_" . date('Ymd_His') . ".csv";
    $exportPath = $exportDir . DIRECTORY_SEPARATOR . $exportToken . '.csv';

    $handle = fopen($exportPath, 'w');

    if ($handle === false) {
        return back()->withErrors(['export' => 'Impossibile creare il file CSV di esportazione.']);
    }

    // intestazione CSV
    // di default solo il link; UID e variabili aggiuntive solo se richiesti
    $header = $includeUid ? ['Url', 'Code'] : ['Url'];
    fputcsv($handle, array_merge($header, array_keys($extraColumns)), ';');

    foreach ($uids as $index => $uid) {
        $link = "https://www.primisoft.com/primis/run.do?sid={$sid}&prj={$prj}&uid={$uid}&pan={$panel->panel_code}{$extraVarsString}";

        if ($index < $previewLimit) {
            $previewLinks[] = [
                'link' => $link,
                'uid' => $uid,
            ];
        }

        $csvRow = $includeUid ? [$link, $uid] : [$link];
        fputcsv($handle, array_merge($csvRow, array_values($extraColumns)), ';');

        $rowsToInsert[] = [
            'sid' => $sid,
            'uid' => $uid,
            'status' => 0,
            'iid' => -1,
            'prj_name' => $prj,
        ];
    }

    fclose($handle);

    foreach (array_chunk($rowsToInsert, 1000) as $chunk) {
        DB::table('t_respint')->insert($chunk);
    }

    $surveys = DB::table('t_surveys')
        ->select('sid', 'prj_name')
        ->where('status', 2)
        ->orderByRaw("
            CASE
                WHEN sid REGEXP '^R[0-9]+' THEN 1
                ELSE 0
            END DESC
        ")
        ->orderByRaw("
            CASE
                WHEN sid REGEXP '^R[0-9]+' THEN CAST(SUBSTRING(sid, 2) AS UNSIGNED)
                ELSE NULL
            END DESC
        ")
        ->orderBy('sid', 'desc')
        ->get();

    $panels = DB::table('t_fornitoripanel')
        ->select('id', 'panel_code', 'name', 'red_3', 'red_4', 'red_5', 'complete', 'spesa')
        ->orderBy('name', 'asc')
        ->get();

        $formData = [
            'sid' => $sid,
            'prj' => $prj,
            'panel_code' => $panel->panel_code,
            'num_links' => (string) $request->input('num_links'),
            'extra_vars' => $extraVarsRaw,
            'include_uid' => $includeUid,
        ];

    return view('abilitaUid', [
        'surveys' => $surveys,
        'panels' => $panels,
        'generatedLinks' => $previewLinks,
        'successMessage' => count($uids) . ' UID generati e salvati correttamente.',
        'totalGeneratedLinks' => count($uids),
        'previewLimit' => $previewLimit,
        'exportToken' => $exportToken,
        'exportFilename' => $exportFilename,
           'formData' => $formData,
    ]);
}

    // === GESTIONE PANEL (AJAX) ===

    public function storePanel(Request $request)
    {
        $request->validate([
            'panel_code' => 'required|integer|unique:t_fornitoripanel,panel_code',
            'name' => 'required|string|max:100',
            'red_3' => 'nullable|url',
            'red_4' => 'nullable|url',
            'red_5' => 'nullable|url',
            'complete' => 'nullable|integer',
            'spesa' => 'nullable|numeric',
        ]);

        DB::table('t_fornitoripanel')->insert([
            'panel_code' => $request->panel_code,
            'name' => $request->name,
            'red_3' => $request->red_3,
            'red_4' => $request->red_4,
            'red_5' => $request->red_5,
            'complete' => $request->complete ?? 0,
            'spesa' => $request->spesa ?? 0.00,
        ]);

        return response()->json(['success' => true]);
    }

    public function updatePanel(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|exists:t_fornitoripanel,id',
            'name' => 'required|string|max:100',
            'red_3' => 'nullable|url',
            'red_4' => 'nullable|url',
            'red_5' => 'nullable|url',
            'complete' => 'nullable|integer',
            'spesa' => 'nullable|numeric',
        ]);

        DB::table('t_fornitoripanel')->where('id', $request->id)->update([
            'name' => $request->name,
            'red_3' => $request->red_3,
            'red_4' => $request->red_4,
            'red_5' => $request->red_5,
            'complete' => $request->complete ?? 0,
            'spesa' => $request->spesa ?? 0.00,
        ]);

        return response()->json(['success' => true]);
    }

    public function deletePanel($id)
    {
        DB::table('t_fornitoripanel')->where('id', $id)->delete();
        return response()->json(['success' => true]);
    }


    /**
     * AJAX: restituisce conteggi file .sre e status t_respint
     */
public function showRightPanelData(Request $request)
{
    $sid = $request->input('sid');
    $prj = $request->input('prj');

    if (!$sid || !$prj) {
        return response()->json(['success' => false, 'message' => 'Parametri mancanti.'], 400);
    }

    if ($this->hasInvalidIdentifiers($sid, $prj)) {
        return $this->invalidIdentifiersResponse();
    }

        // Percorso della directory dei file .sre
        $directory = base_path("var/imr/fields/{$prj}/{$sid}/results");

        if (!is_dir($directory)) {
            $directory = "/var/imr/fields/{$prj}/{$sid}/results";
        }


    $totalFiles = 0;
    $lastFile = '—';

    // Status counts presi dai file .sre (status è in 8ª posizione -> index 7)
    $statusCounts = []; // es: [0=>123, 1=>4, ...]
    for ($i = 0; $i <= 7; $i++) $statusCounts[$i] = 0;
    $statusCounts[10] = 0; // Bad Quality

    if (is_dir($directory)) {
        $files = glob($directory . "/*.sre");
        $totalFiles = is_array($files) ? count($files) : 0;

        if ($totalFiles > 0) {

            // ========= (A) ULTIMO FILE: per IID numerico nel nome res12345.sre =========
            // Se tutti i nomi sono res{IID}.sre, prendiamo il max IID.
            // Se qualche file non matcha, fallback su filemtime.
            $bestByIid = null;     // ['iid'=>12345,'file'=>path]
            $bestByMtime = null;   // ['mtime'=>...,'file'=>path]

            foreach ($files as $f) {
                $base = basename($f);

                // match res12567.sre oppure res_12567.sre (se vuoi anche underscore)
                if (preg_match('/^res_?(\d+)\.sre$/i', $base, $m)) {
                    $iid = (int)$m[1];
                    if (!$bestByIid || $iid > $bestByIid['iid']) {
                        $bestByIid = ['iid' => $iid, 'file' => $f];
                    }
                } else {
                    $mt = @filemtime($f) ?: 0;
                    if (!$bestByMtime || $mt > $bestByMtime['mtime']) {
                        $bestByMtime = ['mtime' => $mt, 'file' => $f];
                    }
                }

                // ========= (B) STATUS: leggo SOLO la prima riga del file =========
                $fh = @fopen($f, 'r');
                if ($fh) {
                    $line = fgets($fh); // prima riga
                    fclose($fh);

                    if ($line !== false) {
                        $line = trim($line);
                        if ($line !== '') {
                            $parts = explode(';', $line);

                        // 9ª posizione => index 8
                        if (isset($parts[8])) {
                            $st = trim($parts[8]);

                                // conta solo 0..7 e 10 (Bad Quality), altrimenti ignoriamo
                                if ($st !== '' && ctype_digit($st)) {
                                    $stInt = (int)$st;
                                    if (($stInt >= 0 && $stInt <= 7) || $stInt === 10) {
                                        $statusCounts[$stInt]++;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // scegli ultimo file
            if ($bestByIid) {
                $lastFile = basename($bestByIid['file']);
            } elseif ($bestByMtime) {
                $lastFile = basename($bestByMtime['file']);
            } else {
                // fallback estremo: primo della lista
                $lastFile = basename($files[0]);
            }
        }
    }

    $detailRows = DB::table('t_respint')
        ->select('iid', 'uid', 'status')
        ->where('sid', $sid)
        ->where('prj_name', $prj)
        ->orderBy('iid', 'desc')
        ->limit(100)
        ->get();

    return response()->json([
        'success' => true,
        'totalFiles' => $totalFiles,
        'lastFile' => $lastFile,
        'statusCounts' => $statusCounts,
        'detailRows' => $detailRows,
    ]);
}

    /**
     * Abilita una lista di UID (inserisce in t_respint)
     */
public function enableUids(Request $request)
{
    $sid = $request->input('sid');
    $prj = $request->input('prj');
    $uidsRaw = trim((string) $request->input('uids'));

    if (!$sid || !$prj || !$uidsRaw) {
        return response()->json([
            'success' => false,
            'message' => 'Parametri mancanti.'
        ], 400);
    }

    if ($this->hasInvalidIdentifiers($sid, $prj)) {
        return $this->invalidIdentifiersResponse();
    }

    $uids = preg_split('/\r\n|\r|\n/', $uidsRaw);
    $uids = array_map('trim', $uids);
    $uids = array_filter($uids, function ($v) {
        return $v !== '';
    });
    $uids = array_values(array_unique($uids));

    if (empty($uids)) {
        return response()->json([
            'success' => false,
            'message' => 'Nessun UID valido da abilitare.'
        ], 400);
    }

    $insertedCount = 0;
    $log = [];
    $chunks = array_chunk($uids, 1000);

    foreach ($chunks as $uidsChunk) {
        $existing = DB::table('t_respint')
            ->where('sid', $sid)
            ->where('prj_name', $prj)
            ->whereIn('uid', $uidsChunk)
            ->pluck('uid')
            ->all();

        $existingMap = array_flip($existing);
        $toInsert = [];

        foreach ($uidsChunk as $uid) {
            if (isset($existingMap[$uid])) {
                continue;
            }

            $toInsert[] = [
                'sid' => $sid,
                'uid' => $uid,
                'status' => 0,
                'iid' => -1,
                'prj_name' => $prj,
            ];

            $insertedCount++;
            $log[] = "UID {$uid} abilitato";
        }

        if (!empty($toInsert)) {
            DB::table('t_respint')->insert($toInsert);
        }
    }

    return response()->json([
        'success' => true,
        'count' => $insertedCount,
        'actions' => array_slice($log, -5)
    ]);
}

public function previewResetIids(Request $request, FieldControlSreService $sreService)
{
    $sid = $request->input('sid');
    $prj = $request->input('prj');
    $iidsRaw = trim((string) $request->input('iids'));

    if (!$sid || !$prj || !$iidsRaw) {
        return response()->json([
            'success' => false,
            'message' => 'Parametri mancanti.'
        ], 400);
    }

    if ($this->hasInvalidIdentifiers($sid, $prj)) {
        return $this->invalidIdentifiersResponse();
    }

    $lines = preg_split('/\r\n|\r|\n/', $iidsRaw);
    $lines = array_map('trim', $lines);
    $lines = array_values(array_unique(array_filter($lines, fn($v) => $v !== '')));

    if (empty($lines)) {
        return response()->json([
            'success' => false,
            'message' => 'Nessun UID/IID valido.'
        ], 400);
    }

    $resolved = $this->resolveResetTargets($sid, $prj, $lines, $sreService);
    $iids = $resolved['iids'];

    if (empty($iids)) {
        return response()->json([
            'success' => false,
            'message' => 'Nessun UID/IID risolvibile.'
        ], 400);
    }

        // Percorso della directory dei file .sre
        $directory = base_path("var/imr/fields/{$prj}/{$sid}/results");

        if (!is_dir($directory)) {
            $directory = "/var/imr/fields/{$prj}/{$sid}/results";
        }

    $files = [];

if (is_dir($directory)) {
    foreach ($iids as $iid) {
        $matchedFiles = $this->findSreFilesByIid($directory, (string) $iid);

        foreach ($matchedFiles as $file) {
            $files[] = basename($file);
        }
    }
}

    $files = array_values(array_unique($files));
    sort($files);

    $historyRows = $this->findHistoryRowsForReset($sid, $prj, $resolved['uids']);

    return response()->json([
        'success' => true,
        'iids' => $iids,
        'unresolved' => $resolved['unresolved'],
        'files' => $files,
        'files_count' => count($files),
        'history_rows' => array_map(fn($row) => [
            'id' => $row->id,
            'event_type' => $row->event_type,
            'event_date' => $row->event_date,
        ], $historyRows),
        'history_count' => count($historyRows),
    ]);
}

public function resetIids(Request $request, FieldControlSreService $sreService)
{
    $sid = $request->input('sid');
    $prj = $request->input('prj');
    $iidsRaw = trim((string) $request->input('iids'));

    if (!$sid || !$prj || !$iidsRaw) {
        return response()->json([
            'success' => false,
            'message' => 'Parametri mancanti.'
        ], 400);
    }

    if ($this->hasInvalidIdentifiers($sid, $prj)) {
        return $this->invalidIdentifiersResponse();
    }

    // 1. split, trim, deduplica
    $lines = preg_split('/\r\n|\r|\n/', $iidsRaw);
    $lines = array_map('trim', $lines);
    $lines = array_values(array_unique(array_filter($lines, fn($v) => $v !== '')));

    $resolved = $this->resolveResetTargets($sid, $prj, $lines, $sreService);
    $iids = $resolved['iids'];

    if (empty($iids)) {
        return response()->json([
            'success' => false,
            'message' => 'Nessun UID/IID risolvibile da resettare.'
        ], 400);
    }


    $directory = base_path("var/imr/fields/{$prj}/{$sid}/results");
    if (!is_dir($directory)) {
        $directory = "/var/imr/fields/{$prj}/{$sid}/results";
    }

    $updated = 0;
    $deleted = 0;
    $log = [];

    // 2. update unico su DB: per IID e anche per UID, perche' una riga
    //    risolta tramite file .sre puo' avere ancora iid = -1
    $resetUids = $resolved['uids'];
    $updated = DB::table('t_respint')
        ->where('sid', $sid)
        ->where('prj_name', $prj)
        ->where(function ($q) use ($iids, $resetUids) {
            $q->whereIn('iid', $iids);
            if (!empty($resetUids)) {
                $q->orWhereIn('uid', $resetUids);
            }
        })
        ->update([
            'status' => 0,
            'iid' => -1
        ]);

    foreach ($iids as $iid) {
        $log[] = "IID {$iid} resettato";
    }

    // 3. cancellazione file come prima
if (is_dir($directory)) {
    foreach ($iids as $iid) {
        $matchedFiles = $this->findSreFilesByIid($directory, (string) $iid);

        foreach ($matchedFiles as $file) {
            if (File::exists($file)) {
                File::delete($file);
                $deleted++;
                $log[] = "File eliminato: " . basename($file);
            }
        }
    }
}

    // 4. pulizia storico t_user_history (solo esiti intervista, stesso sid/prj)
    $historyRows = $this->findHistoryRowsForReset($sid, $prj, $resolved['uids']);
    $historyDeleted = 0;

    if (!empty($historyRows)) {
        $historyIds = array_map(fn($row) => $row->id, $historyRows);
        $historyDeleted = DB::table('t_user_history')->whereIn('id', $historyIds)->delete();

        foreach ($historyRows as $row) {
            $log[] = "Storico eliminato: {$row->event_type} del {$row->event_date}";
        }
    }

    return response()->json([
        'success' => true,
        'updated' => $updated,
        'deleted' => $deleted,
        'history_deleted' => $historyDeleted,
        'unresolved' => $resolved['unresolved'],
        'actions' => array_slice($log, -5)
    ]);
}

/**
 * Risolve un elenco misto di UID/IID in una lista di IID su cui operare
 * (stesso IID usato oggi da findSreFilesByIid/update t_respint), piu' la
 * lista di UID noti (per la pulizia storico) e le righe non risolvibili.
 *
 * Il fallback su file .sre serve perche' t_respint.iid puo' restare -1
 * anche quando il file e' gia' presente su disco (scrittura esterna in
 * ritardo, vedi memoria abilitauid_reset_uid_attempt).
 */
private function resolveResetTargets(string $sid, string $prj, array $lines, FieldControlSreService $sreService): array
{
    $iids = [];
    $uidsByIid = [];
    $unresolved = [];

    $directory = null;

    foreach ($lines as $line) {
        $row = DB::table('t_respint')->select('iid', 'uid')
            ->where('sid', $sid)->where('prj_name', $prj)->where('uid', $line)->first();

        // Un valore numerico puo' essere un IID oppure un UID numerico
        // (es. panel Interactive): si sceglie in base a cosa esiste davvero.
        if (ctype_digit($line)) {
            $iid = (int) $line;
            $byIid = DB::table('t_respint')->select('uid')
                ->where('sid', $sid)->where('prj_name', $prj)->where('iid', $iid)->first();

            if ($directory === null) {
                $directory = (string) $sreService->resolveResultsDirectory($prj, $sid);
            }
            $iidExists = $byIid || ($directory !== '' && !empty($this->findSreFilesByIid($directory, $line)));
            $sameRow = $byIid && $row && $byIid->uid === $row->uid;

            if ($iidExists && $row && !$sameRow) {
                $unresolved[] = "{$line} (ambiguo: esiste sia come IID sia come UID)";
                continue;
            }

            if (!$row || $sameRow) {
                // trattato come IID (comportamento precedente)
                $iids[] = $iid;
                if ($byIid && $byIid->uid) {
                    $uidsByIid[$iid] = $byIid->uid;
                }
                continue;
            }
            // altrimenti esiste solo come UID: prosegue sotto
        }

        $iid = $row->iid ?? null;

        if ($iid === null || (int) $iid === -1) {
            $directory = $sreService->resolveResultsDirectory($prj, $sid);
            $foundIid = null;

            foreach ($sreService->getSreFiles($directory) as $file) {
                $parsed = $sreService->parseSreFile($file);

                if (!empty($parsed) && ($parsed['uid'] ?? null) === $line) {
                    $foundIid = $parsed['iid'] ?? null;
                    break;
                }
            }

            if ($foundIid !== null && ctype_digit((string) $foundIid)) {
                $iid = (int) $foundIid;
            }
        }

        if ($iid === null || (int) $iid === -1) {
            $unresolved[] = $line;
            continue;
        }

        $iid = (int) $iid;
        $iids[] = $iid;
        $uidsByIid[$iid] = $line;
    }

    return [
        'iids' => array_values(array_unique($iids)),
        'uids' => array_values(array_unique($uidsByIid)),
        'unresolved' => array_values(array_unique($unresolved)),
    ];
}

/**
 * Righe di t_user_history candidate alla cancellazione per un reset:
 * stesso uid, stesso sid/prj ricavati da event_info "(iid,sid,prj)",
 * solo per gli event_type di esito intervista.
 */
private function findHistoryRowsForReset(string $sid, string $prj, array $uids): array
{
    if (empty($uids)) {
        return [];
    }

    $rows = DB::table('t_user_history')
        ->select('id', 'user_id', 'event_type', 'event_date', 'event_info')
        ->whereIn('user_id', $uids)
        ->whereIn('event_type', self::HISTORY_RESETTABLE_EVENT_TYPES)
        ->get();

    $matched = [];

    foreach ($rows as $row) {
        $info = [];

        if (strpos($row->event_info, ',') !== false) {
            $info = explode(',', $row->event_info);
        } elseif (strpos($row->event_info, '|') !== false) {
            $info = explode('|', $row->event_info);
        }

        $rowSid = trim($info[1] ?? '');
        $rowPrj = trim(str_replace(['(', ')'], '', $info[2] ?? ''));

        if ($rowSid === $sid && $rowPrj === $prj) {
            $matched[] = $row;
        }
    }

    return $matched;
}

private function findSreFilesByIid(string $directory, string $iid): array
{
    if (!is_dir($directory) || $iid === '' || !ctype_digit($iid)) {
        return [];
    }

    $matches = [];
    $files = glob($directory . '/res*.sre');

    if (!is_array($files)) {
        return [];
    }

    foreach ($files as $file) {
        $base = basename($file);

        // Match esatto:
        // iid=4  => res4.sre oppure res0004.sre
        // iid=44 => res44.sre oppure res0044.sre
        // ma iid=4 NON deve matchare res0044.sre
        if (preg_match('/^res0*' . preg_quote($iid, '/') . '\.sre$/i', $base)) {
            $matches[] = $file;
        }
    }

    return array_values(array_unique($matches));
}


public function searchRespintRecords(Request $request)
{
    $sid = trim((string) $request->input('sid'));
    $term = trim((string) $request->input('term'));

    if ($sid === '' || $term === '') {
        return response()->json([
            'success' => false,
            'message' => 'Parametri mancanti.'
        ], 400);
    }

    $q = DB::table('t_respint')
        ->select('iid', 'uid', 'status', 'prj_name')
        ->where('sid', $sid);

    if (ctype_digit($term)) {
        $q->where('iid', (int) $term);
    } else {
        $q->where('uid', $term);
    }

    $rows = $q
        ->orderBy('iid', 'desc')
        ->limit(50)
        ->get();

    return response()->json([
        'success' => true,
        'rows' => $rows,
        'count' => $rows->count(),
        'search_type' => ctype_digit($term) ? 'iid' : 'uid',
    ]);
}

public function downloadGeneratedLinksCsv($token, Request $request)
{
    $filename = $request->query('filename', 'links_export.csv');
    $path = storage_path('app/abilita_uid_exports/' . $token . '.csv');

    if (!File::exists($path)) {
        abort(404, 'File export non trovato.');
    }

    return response()->download($path, $filename, [
        'Content-Type' => 'text/csv; charset=UTF-8',
    ]);
}

public function copyGeneratedLinksText($token)
{
    $path = storage_path('app/abilita_uid_exports/' . $token . '.csv');

    if (!File::exists($path)) {
        return response()->json([
            'success' => false,
            'message' => 'File export non trovato.'
        ], 404);
    }

    $handle = fopen($path, 'r');

    if ($handle === false) {
        return response()->json([
            'success' => false,
            'message' => 'Impossibile leggere il file export.'
        ], 500);
    }

    $lines = [];
    $isFirstRow = true;

    while (($row = fgetcsv($handle, 0, ';')) !== false) {
        if ($isFirstRow) {
            $isFirstRow = false;
            continue; // salto intestazione
        }

        if (isset($row[0]) && trim($row[0]) !== '') {
            $lines[] = $row[0];
        }
    }

    fclose($handle);

    return response(implode("\n", $lines), 200)
        ->header('Content-Type', 'text/plain; charset=UTF-8');
}

}
