<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\PrimisApiService;
use App\Services\FieldControlSreService;
use App\Services\CiroSurveyService;
use App\Services\InterviewScoreService;
use App\Services\InterviewSimilarityService;
use Illuminate\Support\Facades\Log;
use App\Models\UserQuality;

class FieldQualityController extends Controller
{
    public function index(Request $request, PrimisApiService $primis, FieldControlSreService $sreService)
    {
        ini_set('memory_limit', '512M');
        set_time_limit(0);

        $prj = $request->query('prj');
        $sid = $request->query('sid');

        // Dati leggeri per le modali condivise Download/Reset Bloccate (toolbar in alto)
        $toolbarSummary = $sreService->getLightPanelSummary($prj, $sid);
        $panelCounts = $toolbarSummary['panelCounts'];
        $counts = $toolbarSummary['counts'];

        $directory = base_path("var/imr/fields/{$prj}/{$sid}/results");
        if (!is_dir($directory)) {
            $directory = "/var/imr/fields/{$prj}/{$sid}/results";
        }

        // 1) Parsing file .sre — singolo pass per file
        $parsed             = $this->parseSreFiles($directory, (string) $prj, (string) $sid);
        $completeInterviews = $parsed['interviews'];
        $loiData            = $parsed['loiData'];
        $openQuestionsData  = $parsed['openQuestions'];

        // 2) Singola chiamata API Primis (riusata per questionMap e questionsFromApi)
        $apiResponse      = $primis->listQuestions($prj, $sid);
        $questionsFromApi = $apiResponse['questions'] ?? [];
        $questionMap      = $this->buildQuestionMap($apiResponse);

        // 3) Arricchimento dati con codici domanda e flag fake
        $this->populateOpenQuestionsDetails($openQuestionsData, $questionMap);
        $this->sortOpenQuestions($openQuestionsData);

        // Pre-calcola open rows per la view: fake prima (per IID), poi non-fake (per IID).
        // Cap a 1500 per evitare HTML/browser OOM quando ci sono molte interviste.
        $openTotalCount = count($openQuestionsData);
        $sortedOpen = $openQuestionsData;
        usort($sortedOpen, function ($a, $b) {
            $fa = !empty($a['isFake']) ? 0 : 1;
            $fb = !empty($b['isFake']) ? 0 : 1;
            return $fa !== $fb ? $fa - $fb : ((int) $a['iid'] <=> (int) $b['iid']);
        });
        $allOpenRows  = array_slice($sortedOpen, 0, 1500);
        $fakeOpenRows = array_values(array_filter($allOpenRows, fn ($r) => !empty($r['isFake'])));
        unset($sortedOpen);

        // 4) Voto di qualità: parte da 100 e perde punti per durata, aperte e griglie
        $this->countSuspiciousOpen($completeInterviews, $openQuestionsData);
        $this->applyScores($completeInterviews, $directory, (string) $prj, (string) $sid);

        // 5) Salva i voti in t_user_quality (aggiorna quelli già presenti)
        $this->persistQualityScores($completeInterviews, $prj, $sid);

        // 7) Statistiche e classificazione — su TUTTE le interviste (incluse le Bad Quality):
        //    restano comunque interviste complete con una valutazione reale, quindi vanno
        //    considerate nella media/percentuali, ma il conteggio le distingue (badQualityCount).
        $badQualityCount = count(array_filter($completeInterviews, fn ($iv) => ($iv['status'] ?? 3) === 10));

        $stats          = $this->computeScoreStats($completeInterviews);
        $classification = $this->computeQualityClassification($completeInterviews);

        // 7b) Ledger Bad Quality: la fonte di verità dello stato resta il campo 'status' letto
        //     dal .sre; questo batch join serve solo per arricchire la UI (chi/quando ha flaggato).
        $ivIids = array_column($completeInterviews, 'iid');
        $ledgerByIid = DB::table('t_interview_quality_flag')
            ->where('prj', $prj)->where('sid', $sid)
            ->whereIn('iid', $ivIids)
            ->where('is_active', 1)
            ->get()
            ->keyBy('iid');

        foreach ($completeInterviews as &$iv) {
            $iv['is_bad_quality'] = ($iv['status'] ?? 3) === 10;
            $iv['flag_meta']      = $ledgerByIid->get($iv['iid']);
        }
        unset($iv);

        // 8b) Nome/email per UID (batch whereIn, evita N+1 su centinaia/migliaia di righe)
        $ivUids = array_unique(array_column($completeInterviews, 'uid'));
        $userInfoByUid = DB::table('t_user_info')
            ->whereIn('user_id', $ivUids)
            ->select('user_id', 'first_name', 'second_name', 'email')
            ->get()
            ->keyBy('user_id');

        // 9) Dati DB (navbar e panel)
        $ricercheInCorso = DB::table('t_panel_control')
            ->where('stato', 0)
            ->orderBy('description', 'asc')
            ->get(['sur_id', 'description', 'prj']);
        $panelData = DB::table('t_panel_control')->where('sur_id', $sid)->first();

        return view('fieldQuality', array_merge([
            'prj'                => $prj,
            'sid'                => $sid,
            'panelData'          => $panelData,
            'panelCounts'        => $panelCounts,
            'counts'             => $counts,
            'ricercheInCorso'    => $ricercheInCorso,
            'averageScore'       => $stats['average'],
            'maxScore'           => $stats['max'],
            'minScore'           => $stats['min'],
            'completeInterviews' => $completeInterviews,
            'badQualityCount'    => $badQualityCount,
            'loiData'            => $loiData,
            'openQuestionsData'  => $openQuestionsData,
            'questionMap'        => $questionMap,
            'questionsFromApi'   => $questionsFromApi,
            'allOpenRows'        => $allOpenRows,
            'fakeOpenRows'       => $fakeOpenRows,
            'openTotalCount'     => $openTotalCount,
            'userInfoByUid'      => $userInfoByUid,
        ], $classification));
    }

    // =========================================================================
    // SIMILARITY CHECK
    // =========================================================================

    public function questionsMeta(Request $request)
    {
        $prj = (string) $request->input('prj', '');
        $sid = (string) $request->input('sid', '');

        if ($prj === '' || $sid === '') {
            return response()->json(['error' => 'PRJ e SID obbligatori'], 422);
        }

        $directory = base_path("var/imr/fields/{$prj}/{$sid}/results");
        if (!is_dir($directory)) {
            $directory = "/var/imr/fields/{$prj}/{$sid}/results";
        }
        if (!is_dir($directory)) {
            return response()->json(['error' => 'Directory non trovata'], 404);
        }

        $choiceMeta  = []; // qid => ['nOptions' => N, 'multi' => bool]
        $openQids    = []; // qid => true
        $filesScanned = 0;

        foreach ($this->interviewFiles($directory, $prj, $sid) as $file) {
            $handle = fopen($file, 'r');
            if (!$handle) {
                continue;
            }
            $firstRaw = fgets($handle);
            if (!$firstRaw) {
                fclose($handle);
                continue;
            }
            $data   = explode(';', trim($firstRaw));
            $offset = (isset($data[0]) && $data[0] === '2.0') ? 0 : -1;
            $status = isset($data[8 + $offset]) ? (int) $data[8 + $offset] : null;
            if ($status !== 3) {
                fclose($handle);
                continue;
            }

            while (($line = fgets($handle)) !== false) {
                $fields = explode(';', rtrim($line));
                $type   = $fields[0] ?? '';
                if ($type === 'choice') {
                    $qid    = (int) ($fields[1] ?? 0);
                    $nOpt   = (int) ($fields[2] ?? 0);
                    $answer = $fields[3] ?? '';
                    if ($qid > 0 && $nOpt > 0) {
                        $isMulti = (strlen($answer) === $nOpt);
                        if (!isset($choiceMeta[$qid])) {
                            $choiceMeta[$qid] = ['nOptions' => $nOpt, 'multi' => $isMulti];
                        } elseif ($isMulti) {
                            // Se almeno una risposta è bitmask, è multi
                            $choiceMeta[$qid]['multi'] = true;
                        }
                    }
                } elseif ($type === 'open') {
                    $qid  = (int) ($fields[1] ?? 0);
                    $text = trim($fields[2] ?? '');
                    if ($qid > 0 && mb_strlen($text) >= 1) {
                        $openQids[$qid] = true;
                    }
                }
            }
            fclose($handle);

            // Scansiona fino a 30 file per catturare domande condizionali
            if (++$filesScanned >= 30) {
                break;
            }
        }

        // Esclude le domande a risposta multipla (bitmask): creano falsi ponti transitivi
        $choiceMeta = array_filter($choiceMeta, fn ($m) => !($m['multi'] ?? false));
        ksort($choiceMeta);

        // Restituisce solo nOptions (il flag multi è già filtrato via)
        $choiceOut = [];
        foreach ($choiceMeta as $qid => $m) {
            $choiceOut[$qid] = $m['nOptions'];
        }

        return response()->json([
            'choice' => $choiceOut,
            'open'   => array_keys($openQids),
        ]);
    }

    // =========================================================================
    // BAD QUALITY FLAG (reversibile, scrive fisicamente sul .sre)
    // =========================================================================

    public function flagBadQuality(Request $request, FieldControlSreService $sreService)
    {
        $prj = (string) $request->input('prj', '');
        $sid = (string) $request->input('sid', '');
        $iid = (string) $request->input('iid', '');

        if ($prj === '' || $sid === '' || $iid === '') {
            return response()->json(['success' => false, 'error' => 'PRJ, SID e IID richiesti'], 422);
        }

        $result = $this->performBadQualityToggle($prj, $sid, $iid, $sreService, 3, 10, 'PREMIO REVOCATO');
        $status = $result['http_status'];
        unset($result['http_status']);

        return response()->json($result, $status);
    }

    public function unflagBadQuality(Request $request, FieldControlSreService $sreService)
    {
        $prj = (string) $request->input('prj', '');
        $sid = (string) $request->input('sid', '');
        $iid = (string) $request->input('iid', '');

        if ($prj === '' || $sid === '' || $iid === '') {
            return response()->json(['success' => false, 'error' => 'PRJ, SID e IID richiesti'], 422);
        }

        $result = $this->performBadQualityToggle($prj, $sid, $iid, $sreService, 10, 3, 'PREMIO RIPRISTINATO');
        $status = $result['http_status'];
        unset($result['http_status']);

        return response()->json($result, $status);
    }

    public function flagBadQualityBulk(Request $request, FieldControlSreService $sreService)
    {
        $prj  = (string) $request->input('prj', '');
        $sid  = (string) $request->input('sid', '');
        $iids = $request->input('iids', []);

        if ($prj === '' || $sid === '' || !is_array($iids) || count($iids) < 1) {
            return response()->json(['success' => false, 'error' => 'PRJ, SID e almeno un IID richiesti'], 422);
        }

        $iids = array_values(array_unique(array_map('strval', array_filter($iids, fn ($v) => $v !== null && $v !== ''))));

        $results = [];
        $flagged = 0;
        $failed  = 0;

        foreach ($iids as $iid) {
            $r = $this->performBadQualityToggle($prj, $sid, $iid, $sreService, 3, 10, 'PREMIO REVOCATO');
            $results[] = ['iid' => $iid, 'success' => $r['success'], 'error' => $r['error']];
            if ($r['success']) {
                $flagged++;
            } else {
                $failed++;
            }
        }

        return response()->json([
            'success'  => $failed === 0,
            'flagged'  => $flagged,
            'failed'   => $failed,
            'results'  => $results,
        ]);
    }

    private function performBadQualityToggle(
        string $prj,
        string $sid,
        string $iid,
        FieldControlSreService $sreService,
        int $fromStatus,
        int $toStatus,
        string $historyEventType
    ): array {
        $directory = $sreService->resolveResultsDirectory($prj, $sid);
        if (!$directory) {
            return ['success' => false, 'error' => 'Directory risultati non trovata', 'http_status' => 404];
        }

        $file = $sreService->locateSreFileByIid($directory, $iid);
        if (!$file) {
            return ['success' => false, 'error' => 'Intervista non trovata', 'http_status' => 404];
        }

        $lockKey = "qflag:{$prj}:{$sid}:{$iid}";
        $gotLock = (int) DB::selectOne('SELECT GET_LOCK(?, 5) AS ok', [$lockKey])->ok;
        if ($gotLock !== 1) {
            return ['success' => false, 'error' => 'Operazione già in corso su questa intervista, riprova.', 'http_status' => 409];
        }

        $fileWritten = false;

        try {
            $writeResult = $sreService->writeSreStatus($file, $fromStatus, $toStatus);
            if (!$writeResult['success']) {
                $msg = $writeResult['error'] === 'unexpected_status'
                    ? 'Stato intervista non compatibile con l\'operazione (attuale: ' . $writeResult['current_status'] . ').'
                    : 'Impossibile scrivere il file dell\'intervista (' . $writeResult['error'] . ').';

                return ['success' => false, 'error' => $msg, 'http_status' => 409];
            }
            $fileWritten = true;
            $uid = $writeResult['uid'];

            $result = DB::transaction(function () use ($prj, $sid, $iid, $uid, $toStatus, $historyEventType) {
                $user = DB::table('t_user_info')->where('user_id', $uid)->lockForUpdate()->first();
                if (!$user) {
                    throw new \RuntimeException('user_not_found');
                }

                $ledger = DB::table('t_interview_quality_flag')
                    ->where('prj', $prj)->where('sid', $sid)->where('iid', $iid)
                    ->lockForUpdate()->first();

                $prevPoints = (int) $user->points;
                $now = now()->format('Y-m-d H:i:s');
                $who = session('user_name');

                if ($toStatus === 10) {
                    // ---- FLAG: decurta punti = bytes ricerca, floor a 0, snapshot del delta reale ----
                    $panelData = DB::table('t_panel_control')->where('sur_id', $sid)->first();
                    $bytes = (int) ($panelData->bytes ?? 0);
                    $newPoints = max(0, $prevPoints - $bytes);
                    $actualRevoked = $prevPoints - $newPoints;

                    DB::table('t_user_info')->where('user_id', $uid)->update(['points' => $newPoints]);

                    $ledgerData = [
                        'points_revoked' => $actualRevoked,
                        'flagged_by'     => $who,
                        'flagged_at'     => $now,
                        'unflagged_by'   => null,
                        'unflagged_at'   => null,
                        'is_active'      => true,
                    ];
                    if ($ledger) {
                        DB::table('t_interview_quality_flag')->where('id', $ledger->id)->update($ledgerData);
                    } else {
                        DB::table('t_interview_quality_flag')->insert(array_merge($ledgerData, [
                            'prj' => $prj, 'sid' => $sid, 'iid' => $iid, 'uid' => $uid,
                        ]));
                    }

                    DB::table('t_user_history')->insert([
                        'user_id'    => $uid,
                        'event_date' => now(),
                        'event_type' => $historyEventType,
                        'event_info' => "({$iid},{$sid},{$prj})",
                        'prev_level' => $prevPoints,
                        'new_level'  => $newPoints,
                    ]);

                    return ['points' => $newPoints, 'points_revoked' => $actualRevoked];
                }

                // ---- UNFLAG: ripristina esattamente points_revoked della riga ledger ----
                $revoked = $ledger ? (int) $ledger->points_revoked : 0;
                $newPoints = $prevPoints + $revoked;

                DB::table('t_user_info')->where('user_id', $uid)->update(['points' => $newPoints]);

                if ($ledger) {
                    DB::table('t_interview_quality_flag')->where('id', $ledger->id)->update([
                        'is_active'    => false,
                        'unflagged_by' => $who,
                        'unflagged_at' => $now,
                    ]);
                }

                if (!$ledger) {
                    Log::warning("BadQuality unflag: nessuna riga ledger trovata, punti non ripristinati. prj={$prj} sid={$sid} iid={$iid} uid={$uid}");
                }

                DB::table('t_user_history')->insert([
                    'user_id'    => $uid,
                    'event_date' => now(),
                    'event_type' => $historyEventType,
                    'event_info' => "({$iid},{$sid},{$prj})",
                    'prev_level' => $prevPoints,
                    'new_level'  => $newPoints,
                ]);

                return ['points' => $newPoints, 'points_revoked' => $revoked];
            });

            return array_merge(['success' => true, 'error' => null, 'http_status' => 200], $result);
        } catch (\Throwable $e) {
            if ($fileWritten) {
                $revert = $sreService->writeSreStatus($file, $toStatus, $fromStatus);
                if ($revert['success']) {
                    Log::warning("BadQuality toggle: DB fallito dopo scrittura file, file ripristinato. prj={$prj} sid={$sid} iid={$iid}: " . $e->getMessage());
                    return ['success' => false, 'error' => 'Operazione fallita, riprova.', 'http_status' => 500];
                }
                Log::critical("BadQuality toggle: file={$toStatus} ma DB non aggiornato e rollback file fallito. RICHIEDE INTERVENTO MANUALE (backup in resBackup). prj={$prj} sid={$sid} iid={$iid} file={$file}: " . $e->getMessage());
                return ['success' => false, 'error' => 'Errore critico, contattare il supporto tecnico.', 'http_status' => 500];
            }
            Log::error('BadQuality toggle error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Errore durante l\'operazione.', 'http_status' => 500];
        } finally {
            DB::select('SELECT RELEASE_LOCK(?)', [$lockKey]);
        }
    }

    // =========================================================================
    // PARSING
    // =========================================================================

    /** File .sre da valutare: con Ciro mai le interviste sintetiche e di collaudo */
    private function interviewFiles(string $directory, string $prj, string $sid): array
    {
        return app(CiroSurveyService::class)->realFiles(glob($directory . '/*.sre') ?: [], $prj, $sid);
    }

    private function parseSreFiles(string $directory, string $prj, string $sid): array
    {
        $completeInterviews = [];
        $loiData            = [];
        $openQuestionsData  = [];

        if (!is_dir($directory)) {
            return [
                'interviews'    => $completeInterviews,
                'loiData'       => $loiData,
                'openQuestions' => $openQuestionsData,
            ];
        }

        foreach ($this->interviewFiles($directory, $prj, $sid) as $file) {
            $handle = fopen($file, 'r');
            if (!$handle) {
                continue;
            }

            // Prima riga: header — status, iid, uid, loiSec, panel
            $firstRaw = fgets($handle);
            if (!$firstRaw) {
                fclose($handle);
                continue;
            }

            $data   = explode(";", trim($firstRaw));
            $offset = (isset($data[0]) && $data[0] === '2.0') ? 0 : -1;

            $status = isset($data[8 + $offset]) ? (int) $data[8 + $offset] : null;
            if ($status !== 3 && $status !== 10) {
                fclose($handle);
                continue;
            }

            $iid       = $data[3 + $offset] ?? 'N/A';
            $uid       = $data[4 + $offset] ?? 'N/A';
            $loiSec    = isset($data[7 + $offset]) ? (int) $data[7 + $offset] : 0;
            $panelUsed = $this->detectPanel($data);

            // Lettura singola di tutte le righe rimanenti
            $questionIds = [];

            while (($line = fgets($handle)) !== false) {
                $trimmed = rtrim($line);
                if ($trimmed === '') {
                    continue;
                }

                $fields = explode(';', $trimmed);
                $type   = $fields[0] ?? '';

                // Raccoglie question IDs per questionsAnswered / pathSignature
                $qid = isset($fields[1]) ? trim($fields[1]) : '';
                if ($qid !== '' && ctype_digit($qid) && (int) $qid > 0) {
                    $questionIds[] = (int) $qid;
                }

                if ($type === 'open') {
                    $openResponse = $fields[2] ?? '';
                    if (!is_numeric($openResponse)) {
                        $openQuestionsData[] = [
                            'iid'          => $iid,
                            'uid'          => $uid,
                            'panel'        => $panelUsed,
                            'questionId'   => (int) $qid,
                            'openResponse' => $openResponse,
                        ];
                    }
                } elseif ($type === 'choice') {
                    $questionId = (int) ($fields[1] ?? 0);
                    if ($questionId > 0) {
                        for ($i = 5; $i < count($fields); $i++) {
                            $part = trim($fields[$i]);
                            if ($part === '') {
                                continue;
                            }
                            if (!preg_match('/^(comp(\d+)):(.+)$/i', $part, $m)) {
                                continue;
                            }
                            $answer = trim($m[3]);
                            if ($answer === '' || is_numeric($answer)) {
                                continue;
                            }
                            $openQuestionsData[] = [
                                'iid'             => $iid,
                                'uid'             => $uid,
                                'panel'           => $panelUsed,
                                'questionId'      => $questionId,
                                'openResponse'    => $answer,
                                'question_type'   => 'choice_open',
                                'component'       => $m[1],
                                'component_index' => (int) $m[2],
                            ];
                        }
                    }
                }
            }

            fclose($handle);

            sort($questionIds);
            $uniqueIds         = array_unique($questionIds);
            $questionsAnswered = max(1, count($uniqueIds));
            $pathSignature     = implode(',', $questionIds);

            $completeInterviews[] = [
                'iid'                => $iid,
                'uid'                => $uid,
                'panel'              => $panelUsed,
                'status'             => $status,
                'loiSec'             => $loiSec,
                'questionsAnswered'  => $questionsAnswered,
                'pathSignature'      => $pathSignature,
                'score'              => null,
            ];

            $loiData[] = [
                'iid'               => $iid,
                'uid'               => $uid,
                'panel'             => $panelUsed,
                'loi'               => $this->formatLoiSec($loiSec),
                'questionsAnswered' => $questionsAnswered,
            ];
        }

        // detectPanel() etichetta "Interactive" per default quando il .sre non
        // contiene il campo pan= (vale per i veri panelisti Interactive, ma anche,
        // erroneamente, per alcuni panel esterni che non scrivono quel campo).
        // Corretto qui con un'unica query batch su tutti gli array, cosi' la
        // pagina live e t_user_quality vedono sempre la stessa etichetta - prima
        // la correzione avveniva solo al momento di persistere (persistQualityScores),
        // quando la pagina aveva gia' mostrato "Interactive" per errore.
        $this->correctMislabeledInteractivePanel($completeInterviews, $loiData, $openQuestionsData);

        return [
            'interviews'    => $completeInterviews,
            'loiData'       => $loiData,
            'openQuestions' => $openQuestionsData,
        ];
    }

    /**
     * Un uid reale Interactive esiste sempre in t_user_info (user_id
     * varchar(10), niente GUID esterni può starci): lo usiamo come verifica
     * per correggere le righe erroneamente etichettate "Interactive" da
     * detectPanel() quando il .sre non contiene pan=.
     */
    private function correctMislabeledInteractivePanel(array &$completeInterviews, array &$loiData, array &$openQuestionsData): void
    {
        $interactiveUids = [];
        foreach ($completeInterviews as $iv) {
            if (($iv['panel'] ?? '') === 'Interactive') {
                $interactiveUids[(string) ($iv['uid'] ?? '')] = true;
            }
        }

        if (empty($interactiveUids)) {
            return;
        }

        $realInteractiveUids = DB::table('t_user_info')
            ->whereIn('user_id', array_keys($interactiveUids))
            ->pluck('user_id')
            ->flip();

        $fix = function (array &$rows) use ($realInteractiveUids) {
            foreach ($rows as &$row) {
                if (($row['panel'] ?? '') === 'Interactive' && !$realInteractiveUids->has((string) ($row['uid'] ?? ''))) {
                    $row['panel'] = 'Sconosciuto';
                }
            }
            unset($row);
        };

        $fix($completeInterviews);
        $fix($loiData);
        $fix($openQuestionsData);
    }

    private function formatSeconds(int $seconds): string
    {
        if ($seconds <= 0) {
            return '00:00';
        }
        $h = (int) floor($seconds / 3600);
        $m = (int) floor(($seconds % 3600) / 60);
        $s = $seconds % 60;
        if ($h > 0) {
            return sprintf('%02d:%02d:%02d', $h, $m, $s);
        }
        return sprintf('%02d:%02d', $m, $s);
    }

    private function formatLoiSec(float $loiSec): string
    {
        return $this->formatSeconds((int) $loiSec);
    }

    private function sortOpenQuestions(array &$data): void
    {
        usort($data, function ($a, $b) {
            $aFake = $a['isFake'] ? 1 : 0;
            $bFake = $b['isFake'] ? 1 : 0;
            if ($aFake !== $bFake) {
                return $bFake - $aFake;
            }
            if ($a['uid'] !== $b['uid']) {
                return $a['uid'] <=> $b['uid'];
            }
            return $a['iid'] <=> $b['iid'];
        });
    }

    // =========================================================================
    // STATISTICHE
    // =========================================================================

    private function computeScoreStats(array $interviews): array
    {
        $validScores = array_values(
            array_filter(array_column($interviews, 'score'), fn($s) => $s !== null)
        );

        if (empty($validScores)) {
            return ['average' => null, 'max' => null, 'min' => null];
        }

        return [
            'average' => round(array_sum($validScores) / count($validScores), 1),
            'max'     => round(max($validScores), 1),
            'min'     => round(min($validScores), 1),
        ];
    }

    private function computeQualityClassification(array $interviews): array
    {
        $total     = count($interviews);
        $evaluable = array_values(
            array_filter($interviews, fn($iv) => $iv['score'] !== null)
        );
        $evaluableCount = count($evaluable);
        $notEvaluable   = $total - $evaluableCount;

        $high   = count(array_filter($evaluable, fn($iv) => $iv['score'] >= 70));
        $accept = count(array_filter($evaluable, fn($iv) => $iv['score'] >= 50 && $iv['score'] < 70));
        $low    = $evaluableCount - $high - $accept;

        if ($evaluableCount > 0) {
            $pctHigh   = round($high   / $evaluableCount * 100);
            $pctAccept = round($accept / $evaluableCount * 100);
            $pctLow    = 100 - $pctHigh - $pctAccept;
        } else {
            $pctHigh = $pctAccept = $pctLow = 0;
        }

        $pctNotEvaluable = $total > 0 ? round($notEvaluable / $total * 100) : 0;

        return [
            'totalInterviews'        => $total,
            'evaluableInterviews'    => $evaluableCount,
            'notEvaluableInterviews' => $notEvaluable,
            'pctHigh'                => $pctHigh,
            'pctAccept'              => $pctAccept,
            'pctLow'                 => $pctLow,
            'pctNotEvaluable'        => $pctNotEvaluable,
        ];
    }

    // =========================================================================
    // QUESTION MAP (Primis API)
    // =========================================================================

    private function buildQuestionMap(array $apiResponse): array
    {
        if (!isset($apiResponse['questions']) || !is_array($apiResponse['questions'])) {
            return [];
        }

        $questionMap = [];
        foreach ($apiResponse['questions'] as $q) {
            if (isset($q['id'])) {
                $id = (int) $q['id'];
                $questionMap[$id] = [
                    'code' => $q['code'] ?? 'N/A',
                    'text' => $q['text'] ?? 'No text',
                ];
            }
        }

        return $questionMap;
    }

    // =========================================================================
    // ESTRAZIONE DATI DA FILE .SRE
    // =========================================================================

    private function extractOpenQuestions(string $filePath, string $iid, string $uid, string $panelUsed, array &$openQuestionsData): void
    {
        $handle = fopen($filePath, 'r');
        if (!$handle) {
            return;
        }

        while (($line = fgets($handle)) !== false) {
            $line   = trim($line);
            $fields = explode(";", $line);

            if (!isset($fields[0]) || $fields[0] !== 'open') {
                continue;
            }

            $questionId   = $fields[1] ?? null;
            $openResponse = $fields[2] ?? '';

            if (is_numeric($openResponse)) {
                continue;
            }

            $openQuestionsData[] = [
                'iid'          => $iid,
                'uid'          => $uid,
                'panel'        => $panelUsed,
                'questionId'   => (int) $questionId,
                'openResponse' => $openResponse,
            ];
        }

        fclose($handle);
    }

    private function extractChoiceOpenComponents(string $filePath, string $iid, string $uid, string $panelUsed, array &$openQuestionsData): void
    {
        $handle = fopen($filePath, 'r');
        if (!$handle) {
            return;
        }

        while (($line = fgets($handle)) !== false) {
            $line   = trim($line);
            $fields = explode(';', $line);

            if (($fields[0] ?? '') !== 'choice') {
                continue;
            }

            $questionId = isset($fields[1]) ? (int) $fields[1] : null;
            if ($questionId === null) {
                continue;
            }

            // fields[0..4]: type, questionId, ?, ?, ?
            // fields[5..]: compX:testo (posizione e numerazione non garantite)
            for ($i = 5; $i < count($fields); $i++) {
                $part = trim($fields[$i]);
                if ($part === '') {
                    continue;
                }

                if (!preg_match('/^(comp(\d+)):(.+)$/i', $part, $m)) {
                    continue;
                }

                $component      = $m[1];        // "comp0"
                $componentIndex = (int) $m[2];  // 0
                $answer         = trim($m[3]);   // "Palette occhi"

                if ($answer === '' || is_numeric($answer)) {
                    continue;
                }

                $openQuestionsData[] = [
                    'iid'             => $iid,
                    'uid'             => $uid,
                    'panel'           => $panelUsed,
                    'questionId'      => $questionId,
                    'openResponse'    => $answer,
                    'question_type'   => 'choice_open',
                    'component'       => $component,
                    'component_index' => $componentIndex,
                ];
            }
        }

        fclose($handle);
    }

    // =========================================================================
    // ARRICCHIMENTO CON QUESTION MAP
    // =========================================================================

    private function populateOpenQuestionsDetails(array &$openData, array $questionMap): void
    {
        $whiteList = $this->loadWhiteList();
        $blackList = $this->loadBlackList();

        foreach ($openData as &$row) {
            $id             = $row['questionId'];
            $isChoiceOpen   = ($row['question_type'] ?? '') === 'choice_open';
            $qCode          = $questionMap[$id]['code'] ?? null;
            $qText          = $questionMap[$id]['text'] ?? 'Domanda non presente';

            if ($isChoiceOpen) {
                $row['tipologia']  = 'Specifica';
                $row['codice']     = $qCode ?? "Domanda {$id}";
                $row['tooltip']    = $qText;
            } else {
                $row['tipologia']  = 'Open';
                $row['codice']     = $qCode ?? 'unknown';
                $row['tooltip']    = $qText;
            }

            $classification   = $this->classifyOpenResponse($row['openResponse'], $whiteList, $blackList);
            $row['isFake']    = $classification['is_fake'];
            $row['is_severe'] = $classification['is_severe'];
            $row['reason']    = $classification['reason'];
            $row['category']  = $classification['category'];
        }
        unset($row);
    }

    // =========================================================================
    // CRITERI DI PUNTEGGIO
    // =========================================================================

    /** Risposte aperte sospette per intervista, usate dal voto. */
    private function countSuspiciousOpen(array &$interviews, array $openQuestionsData): void
    {
        $counts = [];
        foreach ($openQuestionsData as $open) {
            $iid             = $open['iid'];
            $counts[$iid][0] = ($counts[$iid][0] ?? 0) + 1;
            $counts[$iid][1] = ($counts[$iid][1] ?? 0) + (!empty($open['isFake']) ? 1 : 0);
        }
        foreach ($interviews as &$iv) {
            $iv['open_total']      = $counts[$iv['iid']][0] ?? 0;
            $iv['open_suspicious'] = $counts[$iv['iid']][1] ?? 0;
        }
        unset($iv);
    }

    private function applyScores(array &$interviews, string $directory, string $prj, string $sid): void
    {
        // Anche le Bad Quality (stato 10): segnalarle non deve cambiare il voto
        $read   = app(InterviewSimilarityService::class)->readInterviews($this->interviewFiles($directory, $prj, $sid), [3, 10]);
        $scores = app(InterviewScoreService::class)->score($interviews, $read);

        foreach ($interviews as &$iv) {
            $iv                 = $scores[(string) $iv['iid']] + $iv;
            $iv['rating_label'] = InterviewScoreService::LABELS[$iv['tier']];
        }
        unset($iv);
    }

    // =========================================================================
    // LOI — FUNZIONI DI RIFERIMENTO NORMALIZZATO
    // =========================================================================

    private function persistQualityScores(array $interviews, string $prj, string $sid): void
    {
        if (empty($interviews) || empty($prj) || empty($sid)) {
            return;
        }

        $now  = now()->toDateTimeString();
        $rows = [];

        // Nota: il panel "Interactive" già arriva corretto qui (vedi
        // correctMislabeledInteractivePanel(), applicata in parseSreFiles()
        // prima che $interviews raggiunga sia la view che questo metodo).
        foreach ($interviews as $iv) {
            $iid   = (string) ($iv['iid'] ?? '');
            $score = $iv['score'] ?? null;

            if ($iid === '' || $score === null) {
                continue;
            }

            $uid  = (string) ($iv['uid'] ?? '');

            $rows[] = [
                'prj'                => $prj,
                'sid'                => $sid,
                'iid'                => $iid,
                'uid'                => $uid,
                'panel'              => $iv['panel'] ?? null,
                'quality_score'      => (int) $score,
                'quality_tier'       => $iv['tier'],
                'quality_risk_total' => 100 - (int) $score,
                'cap_applied'        => 0, // i tetti massimi non esistono più
                'computed_at'        => $now,
                'created_at'         => $now,
                'updated_at'         => $now,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            UserQuality::upsert(
                $chunk,
                ['prj', 'sid', 'iid'],
                ['panel', 'quality_score', 'quality_tier', 'quality_risk_total', 'cap_applied', 'updated_at']
            );
        }
    }

    // =========================================================================
    // FAKE DETECTION
    // =========================================================================

    /**
     * Classifica una risposta aperta restituendo is_fake, is_severe e reason.
     *
     * Criteri severe (segnali forti e deterministici):
     *   blacklist, excess_repeats, random_alphanumeric, illegal_sequence
     *   (illegal_sequence: solo sequenze da tastiera riconoscibili — qwerty, asdfgh, zxcvbn, abcdef, 123456…)
     *
     * Criteri normali (segnali più deboli, potrebbero includere falsi positivi):
     *   too_short, contains_url, suspicious_consonants
     */
    private function classifyOpenResponse(string $resp, array $whiteList, array $blackList): array
    {
        $respTrim       = trim($resp);
        $respLower      = mb_strtolower($respTrim);
        $whiteListLower = array_map('mb_strtolower', $whiteList);
        $blackListLower = array_map('mb_strtolower', $blackList);

        // 1. Whitelist → valida
        if (in_array($respLower, $whiteListLower, true)) {
            return ['is_fake' => false, 'is_severe' => false, 'reason' => null, 'category' => null];
        }

        // 2. Blacklist → fake grave (match esplicito su risposta nota come spazzatura)
        if (in_array($respLower, $blackListLower, true)) {
            return ['is_fake' => true, 'is_severe' => true, 'reason' => 'blacklist', 'category' => 'strong'];
        }

        // 3. Troppo corta → fake debole (potrebbe essere "ok", "sì", ecc.)
        if (mb_strlen($respTrim) < 3) {
            return ['is_fake' => true, 'is_severe' => false, 'reason' => 'too_short', 'category' => 'weak'];
        }

        // 4. Contiene URL o dominio reale → fake debole
        // Richiede un prefisso alfanumerico prima del TLD per evitare FP su testo inglese
        // ("I did it. It was" non ha .[tld] preceduto da chars di dominio validi)
        if (preg_match('/https?:\/\/|www\.|\b[a-zA-Z0-9][a-zA-Z0-9-]*\.(com|it)(\/|\s|$)/i', $respTrim)) {
            return ['is_fake' => true, 'is_severe' => false, 'reason' => 'contains_url', 'category' => 'weak'];
        }

        // 5. Caratteri ripetuti in eccesso → fake forte ("aaaaaaa", "!!!!!!")
        if ($this->hasExcessRepeats($respTrim)) {
            return ['is_fake' => true, 'is_severe' => true, 'reason' => 'excess_repeats', 'category' => 'strong'];
        }

        // 6. Tutte le parole combinano lettere e numeri casualmente → fake forte ("abc123 xyz456")
        if ($this->allWordsHaveRandomLetterNumberCombo($respTrim)) {
            return ['is_fake' => true, 'is_severe' => true, 'reason' => 'random_alphanumeric', 'category' => 'strong'];
        }

        // 7. Parola singola con sequenza deterministica da tastiera → fake forte
        // (qwerty, asdfgh, zxcvbn, abcdef, 123456 e sottostringhe di almeno 4 caratteri)
        if ($this->isSingleWordWithIllegalSequence($respTrim)) {
            return ['is_fake' => true, 'is_severe' => true, 'reason' => 'illegal_sequence', 'category' => 'strong'];
        }

        // 8. Tutte le parole hanno pattern consonantici sospetti → fake medio
        // (copertura ampia: potrebbe includere abbreviazioni o typo)
        if ($this->hasOnlySuspiciousWords($respTrim)) {
            return ['is_fake' => true, 'is_severe' => false, 'reason' => 'suspicious_consonants', 'category' => 'medium'];
        }

        return ['is_fake' => false, 'is_severe' => false, 'reason' => null, 'category' => null];
    }

    private function hasExcessRepeats(string $resp, int $threshold = 5): bool
    {
        return (bool) preg_match('/(.)\1{' . ($threshold - 1) . ',}/u', $resp);
    }

    private function allWordsHaveRandomLetterNumberCombo(string $resp): bool
    {
        $words = preg_split('/\s+/', $resp);
        foreach ($words as $word) {
            if (!preg_match('/[A-Za-z]+[0-9]+|[0-9]+[A-Za-z]+/', $word)) {
                return false;
            }
        }
        return true;
    }

    private function hasOnlySuspiciousWords(string $resp): bool
    {
        $words = preg_split('/\s+/', $resp);
        foreach ($words as $word) {
            if (
                !$this->isClearlyRandomWord($word) &&
                !preg_match('/[bcdfghjklmnpqrstvwxyz]{5,}/i', $word) &&
                !$this->isShortWordWithoutVowels($word) &&
                !$this->isShortSuspiciousWord($word)
            ) {
                return false;
            }
        }
        return true;
    }

    private function isShortWordWithoutVowels(string $word): bool
    {
        $word = trim(mb_strtolower($word));
        return mb_strlen($word) >= 3 && mb_strlen($word) <= 5 && !preg_match('/[aeiou]/i', $word);
    }

    private function isShortSuspiciousWord(string $word): bool
    {
        $word = mb_strtolower(trim($word));
        return mb_strlen($word) >= 2 && mb_strlen($word) <= 3 && !preg_match('/[aeiou]/i', $word);
    }

    private function isSingleWordWithIllegalSequence(string $resp): bool
    {
        $resp  = mb_strtolower(trim($resp));
        $words = preg_split('/\s+/', $resp);

        if (count($words) !== 1) {
            return false;
        }

        // Solo sequenze deterministiche da tastiera o alfabetiche (soglia: 4 char consecutivi)
        $references = [
            'qwertyuiop', 'poiuytrewq',
            'asdfghjkl',  'lkjhgfdsa',
            'zxcvbnm',    'mnbvcxz',
            'abcdefghijklmnopqrstuvwxyz', 'zyxwvutsrqponmlkjihgfedcba',
            '0123456789', '9876543210',
        ];

        foreach ($references as $ref) {
            $refLen = mb_strlen($ref);
            for ($start = 0; $start <= $refLen - 4; $start++) {
                if (mb_strpos($resp, mb_substr($ref, $start, 4)) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isClearlyRandomWord(string $word): bool
    {
        $word = mb_strtolower(trim($word));
        if (mb_strlen($word) < 6) {
            return false;
        }
        if (preg_match('/[aeiou]{4,}/i', $word)) {
            return true;
        }
        if (preg_match('/([jkqwxy][aeiou]){3,}/i', $word)) {
            return true;
        }
        return false;
    }

    // =========================================================================
    // WHITELIST / BLACKLIST
    // =========================================================================

    private function loadWhiteList(): array
    {
        $path = public_path('json/whitelist.json');
        if (!file_exists($path)) {
            return [];
        }
        return json_decode(file_get_contents($path), true) ?? [];
    }

    private function loadBlackList(): array
    {
        $path = public_path('json/blacklist.json');
        if (!file_exists($path)) {
            return [];
        }
        return json_decode(file_get_contents($path), true) ?? [];
    }

    // =========================================================================
    // UTILITY
    // =========================================================================

    private function readFirstLine(string $filePath): ?string
    {
        $handle = fopen($filePath, 'r');
        if (!$handle) {
            return null;
        }
        $line = fgets($handle);
        fclose($handle);
        return $line ?: null;
    }

    private ?array $panelNamesCache = null;

    private function detectPanel(array $data, ?int $dbPanelValue = null): string
    {
        if ($this->panelNamesCache === null) {
            // Fonte autorevole: t_fornitoripanel (usata anche da PanelQualityController).
            // Una mappa hardcoded qui andrebbe facilmente fuori sincrono con la tabella.
            $this->panelNamesCache = DB::table('t_fornitoripanel')->pluck('name', 'panel_code')->all();
        }

        foreach ($data as $element) {
            if (strpos($element, 'pan=') !== false) {
                $val = (int) str_replace('pan=', '', $element);
                return $this->panelNamesCache[$val] ?? 'Altro Panel';
            }
        }

        return 'Interactive';
    }

    // =========================================================================
    // ENDPOINT PUBBLICI
    // =========================================================================

    public function addToWhiteList(Request $request)
    {
        $text = trim($request->input('text', ''));
        if ($text === '') {
            return response()->json(['success' => false, 'message' => 'Testo vuoto o non fornito.'], 400);
        }

        $path      = public_path('json/whitelist.json');
        $list      = file_exists($path) ? (json_decode(file_get_contents($path), true) ?? []) : [];
        $lowerList = array_map('mb_strtolower', $list);

        if (!in_array(mb_strtolower($text), $lowerList, true)) {
            $list[] = $text;
            file_put_contents($path, json_encode($list, JSON_PRETTY_PRINT));
        }

        return response()->json(['success' => true]);
    }

    public function addToBlackList(Request $request)
    {
        $text = trim($request->input('text', ''));
        if ($text === '') {
            return response()->json(['success' => false, 'message' => 'Testo vuoto o non fornito.'], 400);
        }

        $path      = public_path('json/blacklist.json');
        $list      = file_exists($path) ? (json_decode(file_get_contents($path), true) ?? []) : [];
        $lowerList = array_map('mb_strtolower', $list);

        if (!in_array(mb_strtolower($text), $lowerList, true)) {
            $list[] = $text;
            file_put_contents($path, json_encode($list, JSON_PRETTY_PRINT));
        }

        return response()->json(['success' => true]);
    }

    public function saveFilter(Request $request)
    {
        $question1       = $request->input('question1');
        $operator1       = $request->input('operator1');
        $answer1         = $request->input('answer1');
        $logicalOperator = $request->input('logicalOperator');
        $question2       = $request->input('question2');
        $operator2       = $request->input('operator2');
        $answer2         = $request->input('answer2');

        Log::info("Salvataggio Filtro: ", compact(
            'question1', 'operator1', 'answer1', 'logicalOperator', 'question2', 'operator2', 'answer2'
        ));

        return response()->json(['success' => true]);
    }
}
