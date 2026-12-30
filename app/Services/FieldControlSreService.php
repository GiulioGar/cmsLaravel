<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Models\PanelControlCost;

class FieldControlSreService
{
    /*
    |--------------------------------------------------------------------------
    | DIRECTORY + FILES
    |--------------------------------------------------------------------------
    */

    /**
     * Versione leggera di buildInterviewDataset()+summarizeInterviews(), senza
     * Primis (question map) ne' build di log/quote/filtrate: serve solo per
     * popolare le modali Download/Reset Bloccate su pagine diverse da
     * fieldControl (lista panel + conteggio bloccate).
     */
    public function getLightPanelSummary(string $prj, string $sid): array
    {
        $directory = $this->resolveResultsDirectory($prj, $sid);
        $files = $this->getSreFiles($directory);
        $interviews = $this->buildInterviewDataset($files, $prj, $sid);

        return $this->summarizeInterviews($interviews, count($files));
    }

    public function resolveResultsDirectory(string $prj, string $sid): ?string
    {
        $serverDirectory = "/var/imr/fields/{$prj}/{$sid}/results";
        if (is_dir($serverDirectory)) {
            return $serverDirectory;
        }

        $localDirectory = base_path("var/imr/fields/{$prj}/{$sid}/results");
        if (is_dir($localDirectory)) {
            return $localDirectory;
        }

        return null;
    }

    public function getSreFiles(?string $directory): array
    {
        if (!$directory || !is_dir($directory)) {
            return [];
        }

        $files = glob($directory . '/*.sre');

        return is_array($files) ? $files : [];
    }

    /**
     * File caricati dai rispondenti tramite domande "file_upload".
     *
     * Fonte autorevole: le righe `file_upload;<id domanda>;<nome1,nome2,...>` dei
     * file .sre (piu' file nella stessa risposta sono separati da virgola). Ogni
     * nome viene accettato solo se e' un semplice nome di file (niente percorsi)
     * presente in resources/ con dimensione > 0: i file da 0 byte sono upload
     * saltati o segnaposto della piattaforma. Sola lettura: non sposta ne' copia nulla.
     *
     * Formato nome: <uid>_<iid>_<codice domanda>_<nome originale>, es.
     * GUEST_102_Qfoto.2_spagetti.jpeg -> codice "Qfoto.2".
     *
     * @return array<int, array{name:string, code:string, size:int}>
     */
    public function getUploadedFiles(string $prj, string $sid): array
    {
        $resourcesDir = $this->resolveResourcesDirectory($prj, $sid);
        $sreFiles = $this->getSreFiles($this->resolveResultsDirectory($prj, $sid));

        if (!$resourcesDir || empty($sreFiles)) {
            return [];
        }

        $found = [];

        foreach ($sreFiles as $sreFile) {
            $handle = @fopen($sreFile, 'r');
            if (!$handle) {
                continue;
            }

            while (($line = fgets($handle)) !== false) {
                if (strncmp($line, 'file_upload;', 12) !== 0) {
                    continue;
                }

                $parts = explode(';', rtrim($line, "\r\n"), 3);
                if (!isset($parts[2]) || $parts[2] === '') {
                    continue;
                }

                $tokens = explode(',', $parts[2]);
                $count = count($tokens);

                for ($i = 0; $i < $count; $i++) {
                    // Un nome originale puo' contenere virgole: si prova a riunire
                    // fino a 5 pezzi finche' il file esiste davvero su disco.
                    for ($j = $i; $j < $count && $j < $i + 5; $j++) {
                        $candidate = implode(',', array_slice($tokens, $i, $j - $i + 1));
                        $size = $this->uploadedFileSize($resourcesDir, $candidate);

                        if ($size !== null) {
                            if (!isset($found[$candidate])) {
                                $code = 'Altro';
                                if (preg_match('/^[^_]+_\d+_([^_]+)_/', $candidate, $m)) {
                                    $code = $m[1];
                                }
                                $found[$candidate] = ['name' => $candidate, 'code' => $code, 'size' => $size];
                            }
                            $i = $j;
                            break;
                        }
                    }
                }
            }

            fclose($handle);
        }

        return array_values($found);
    }

    private function uploadedFileSize(string $resourcesDir, string $name): ?int
    {
        if ($name === '' || $name !== basename($name) || strpbrk($name, "/\\\0") !== false) {
            return null;
        }

        $path = $resourcesDir . '/' . $name;
        if (!is_file($path)) {
            return null;
        }

        $size = filesize($path);

        return ($size !== false && $size > 0) ? (int) $size : null;
    }

    public function resolveResourcesDirectory(string $prj, string $sid): ?string
    {
        $serverDirectory = "/var/imr/fields/{$prj}/{$sid}/resources";
        if (is_dir($serverDirectory)) {
            return $serverDirectory;
        }

        $localDirectory = base_path("var/imr/fields/{$prj}/{$sid}/resources");
        if (is_dir($localDirectory)) {
            return $localDirectory;
        }

        return null;
    }

    public function getConfigRedirectVariables(string $prj, string $sid, $panelCode): array
    {
        if ($panelCode === null || $panelCode === '') {
            return [];
        }

        $resourcesDirectory = $this->resolveResourcesDirectory($prj, $sid);
        if (!$resourcesDirectory) {
            return [];
        }

        $configPath = $resourcesDirectory . DIRECTORY_SEPARATOR . 'config.json';
        if (!is_file($configPath) || !is_readable($configPath)) {
            return [];
        }

        $content = @file_get_contents($configPath);
        if ($content === false || trim($content) === '') {
            return [];
        }

        $config = json_decode($content, true);
        if (!is_array($config)) {
            return [];
        }

        $redirections = $config['interview']['production']['redirections'] ?? [];
        if (!is_array($redirections)) {
            return [];
        }

        $variables = [];

        foreach ($redirections as $redirection) {
            if (!is_array($redirection)) {
                continue;
            }

            if (($redirection['parameter_name'] ?? null) !== 'pan') {
                continue;
            }

            if ((string) ($redirection['parameter_value'] ?? '') !== (string) $panelCode) {
                continue;
            }

            $redirectTo = (string) ($redirection['redirect_to'] ?? '');
            if ($redirectTo === '') {
                continue;
            }

            preg_match_all('/\$\(([^)]+)\)/', $redirectTo, $matches);

            foreach ($matches[1] as $variableName) {
                $variableName = trim((string) $variableName);

                if ($variableName === '') {
                    continue;
                }

                $variables[$variableName] = $variableName;
            }
        }

        return array_values($variables);
    }

    public function getRedirectionsList(string $prj, string $sid): array
    {
        $resourcesDirectory = $this->resolveResourcesDirectory($prj, $sid);
        if (!$resourcesDirectory) {
            return [];
        }

        $configPath = $resourcesDirectory . DIRECTORY_SEPARATOR . 'config.json';
        if (!is_file($configPath) || !is_readable($configPath)) {
            return [];
        }

        $content = @file_get_contents($configPath);
        if ($content === false || trim($content) === '') {
            return [];
        }

        $config = json_decode($content, true);
        if (!is_array($config)) {
            return [];
        }

        $redirections = $config['interview']['production']['redirections'] ?? [];
        if (!is_array($redirections)) {
            return [];
        }

        $statusMap = $this->getInterviewStatusMap();
        $list = [];

        foreach ($redirections as $rawIndex => $redirection) {
            if (!is_array($redirection)) {
                continue;
            }

            $parameterName = (string) ($redirection['parameter_name'] ?? '');
            if ($parameterName === 'test') {
                continue;
            }

            $redirectTo = (string) ($redirection['redirect_to'] ?? '');
            if ($redirectTo === '') {
                continue;
            }

            $exitCode = (int) ($redirection['exit_code'] ?? -1);

            $list[] = [
                'index' => (int) $rawIndex,
                'parameter_name' => $parameterName,
                'parameter_value' => (string) ($redirection['parameter_value'] ?? ''),
                'exit_code' => $exitCode,
                'exit_label' => $statusMap[$exitCode] ?? 'Sconosciuto',
                'redirect_to' => $redirectTo,
            ];
        }

        return $list;
    }

    /**
     * Elimina TUTTE le redirection di un panel (stesso parameter_name +
     * parameter_value), cosi' come vengono create in blocco: non ha senso
     * eliminare solo l'esito "Completa" di un panel e lasciare orfani gli
     * altri due (Non in target/Quotafull).
     */
    public function deleteRedirectionsGroup(string $prj, string $sid, string $parameterName, string $parameterValue): array
    {
        $resourcesDirectory = $this->resolveResourcesDirectory($prj, $sid);
        if (!$resourcesDirectory) {
            return ['success' => false, 'message' => 'Cartella resources non trovata per questa ricerca.'];
        }

        $configPath = $resourcesDirectory . DIRECTORY_SEPARATOR . 'config.json';

        return $this->withConfigJsonLock($configPath, function (array $config) use ($parameterName, $parameterValue) {
            if (!isset($config['interview']['production']['redirections']) || !is_array($config['interview']['production']['redirections'])) {
                return ['success' => false, 'message' => 'Struttura redirections non trovata nel config.json.'];
            }

            $original = $config['interview']['production']['redirections'];

            $filtered = array_values(array_filter($original, function ($entry) use ($parameterName, $parameterValue) {
                if (!is_array($entry)) {
                    return true;
                }

                $matches = (string) ($entry['parameter_name'] ?? '') === $parameterName
                    && (string) ($entry['parameter_value'] ?? '') === $parameterValue;

                return !$matches;
            }));

            $removedCount = count($original) - count($filtered);

            if ($removedCount === 0) {
                return ['success' => false, 'message' => 'Nessuna redirection trovata per questo panel.'];
            }

            $config['interview']['production']['redirections'] = $filtered;

            return ['success' => true, 'config' => $config, 'removed' => $removedCount];
        });
    }

    /**
     * Aggiorna in blocco il campo redirect_to di una o più redirection esistenti
     * nel config.json, individuate tramite l'indice originale nell'array
     * interview.production.redirections (quello restituito da getRedirectionsList()).
     * Legge e riscrive il file una sola volta per tutte le modifiche passate.
     *
     * @param array $updates lista di ['index' => int, 'redirect_to' => string]
     */
    public function updateRedirections(string $prj, string $sid, array $updates): array
    {
        if (empty($updates)) {
            return ['success' => false, 'message' => 'Nessuna modifica da salvare.'];
        }

        $resourcesDirectory = $this->resolveResourcesDirectory($prj, $sid);
        if (!$resourcesDirectory) {
            return ['success' => false, 'message' => 'Cartella resources non trovata per questa ricerca.'];
        }

        $configPath = $resourcesDirectory . DIRECTORY_SEPARATOR . 'config.json';

        return $this->withConfigJsonLock($configPath, function (array $config) use ($updates) {
            if (!isset($config['interview']['production']['redirections']) || !is_array($config['interview']['production']['redirections'])) {
                return ['success' => false, 'message' => 'Struttura redirections non trovata nel config.json.'];
            }

            $updatedCount = 0;

            foreach ($updates as $update) {
                if (!is_array($update)) {
                    continue;
                }

                $index = (int) ($update['index'] ?? -1);
                $redirectTo = trim((string) ($update['redirect_to'] ?? ''));

                if ($redirectTo === '') {
                    continue;
                }

                if (!isset($config['interview']['production']['redirections'][$index]) || !is_array($config['interview']['production']['redirections'][$index])) {
                    continue;
                }

                $config['interview']['production']['redirections'][$index]['redirect_to'] = $redirectTo;
                $updatedCount++;
            }

            if ($updatedCount === 0) {
                return ['success' => false, 'message' => 'Nessuna redirection valida da aggiornare.'];
            }

            return ['success' => true, 'config' => $config, 'updated' => $updatedCount];
        });
    }

    /**
     * Aggiunge nuove redirection in coda all'array interview.production.redirections
     * del config.json. Ogni elemento di $newEntries deve avere almeno
     * parameter_value, exit_code, redirect_to; parameter_name di default è "pan".
     */
    public function addRedirections(string $prj, string $sid, array $newEntries): array
    {
        if (empty($newEntries)) {
            return ['success' => false, 'message' => 'Nessuna redirection da aggiungere.'];
        }

        $resourcesDirectory = $this->resolveResourcesDirectory($prj, $sid);
        if (!$resourcesDirectory) {
            return ['success' => false, 'message' => 'Cartella resources non trovata per questa ricerca.'];
        }

        $configPath = $resourcesDirectory . DIRECTORY_SEPARATOR . 'config.json';

        return $this->withConfigJsonLock($configPath, function (array $config) use ($newEntries) {
            if (!isset($config['interview']['production']['redirections']) || !is_array($config['interview']['production']['redirections'])) {
                $config['interview']['production']['redirections'] = [];
            }

            $addedCount = 0;

            foreach ($newEntries as $entry) {
                if (!is_array($entry)) {
                    continue;
                }

                $parameterValue = trim((string) ($entry['parameter_value'] ?? ''));
                $exitCode = isset($entry['exit_code']) && $entry['exit_code'] !== '' ? (int) $entry['exit_code'] : null;
                $redirectTo = trim((string) ($entry['redirect_to'] ?? ''));
                $parameterName = trim((string) ($entry['parameter_name'] ?? 'pan'));

                if ($parameterValue === '' || $exitCode === null || $redirectTo === '') {
                    continue;
                }

                $config['interview']['production']['redirections'][] = [
                    'parameter_name' => $parameterName !== '' ? $parameterName : 'pan',
                    'parameter_value' => $parameterValue,
                    'exit_code' => $exitCode,
                    'redirect_to' => $redirectTo,
                ];
                $addedCount++;
            }

            if ($addedCount === 0) {
                return ['success' => false, 'message' => 'Nessuna redirection valida da aggiungere (controlla panel, esito e link).'];
            }

            return ['success' => true, 'config' => $config, 'added' => $addedCount];
        });
    }

    /**
     * Ritorna il contenuto grezzo (stringa) del config.json di una ricerca,
     * o null se la cartella/il file non esistono o non sono leggibili.
     * Usato per la pubblicazione su Primis (upload del file cosi' com'e'),
     * dove serve il contenuto raw e non l'array decodificato.
     */
    public function readConfigJsonRaw(string $prj, string $sid): ?string
    {
        $resourcesDirectory = $this->resolveResourcesDirectory($prj, $sid);
        if (!$resourcesDirectory) {
            return null;
        }

        $configPath = $resourcesDirectory . DIRECTORY_SEPARATOR . 'config.json';
        if (!is_file($configPath) || !is_readable($configPath)) {
            return null;
        }

        $content = @file_get_contents($configPath);

        return ($content !== false && trim($content) !== '') ? $content : null;
    }

    /**
     * Lista grezza delle quote (quota.targets) cosi' come definite nel
     * config.json, con l'indice originale nell'array (necessario per
     * modificarle/eliminarle in modo puntuale con updateQuotaTarget() e
     * deleteQuotaTarget()). total_interviews e' gestito a parte perche'
     * non e' un elemento dell'array targets ma un valore singolo. Con Ciro
     * total_interviews somma reali, sintetiche e collaudo: qui si restituisce
     * solo il totale delle reali (real_only = true).
     */
    public function getQuotaTargetsList(string $prj, string $sid): array
    {
        $empty = ['total_interviews' => null, 'real_only' => false, 'targets' => []];

        $resourcesDirectory = $this->resolveResourcesDirectory($prj, $sid);
        if (!$resourcesDirectory) {
            return $empty;
        }

        $configPath = $resourcesDirectory . DIRECTORY_SEPARATOR . 'config.json';
        if (!is_file($configPath) || !is_readable($configPath)) {
            return $empty;
        }

        $content = @file_get_contents($configPath);
        if ($content === false || trim($content) === '') {
            return $empty;
        }

        $config = json_decode($content, true);
        if (!is_array($config)) {
            return $empty;
        }

        $realTotal = CiroSurveyService::realTotal($config['quota'] ?? null);
        $totalInterviews = $realTotal ?? ($config['quota']['total_interviews'] ?? null);
        $targets = $config['quota']['targets'] ?? [];

        if (!is_array($targets)) {
            $targets = [];
        }

        $list = [];

        foreach ($targets as $rawIndex => $target) {
            if (!is_array($target)) {
                continue;
            }

            $list[] = [
                'index' => (int) $rawIndex,
                'name' => (string) ($target['name'] ?? ''),
                'description' => (string) ($target['description'] ?? ''),
                'question_id' => isset($target['question_id']) ? (int) $target['question_id'] : null,
                'option_id' => is_array($target['option_id'] ?? null) ? array_values($target['option_id']) : [],
                'parameter_name' => isset($target['parameter_name']) ? (string) $target['parameter_name'] : null,
                'parameter_value' => isset($target['parameter_value']) ? (string) $target['parameter_value'] : null,
                'value' => isset($target['value']) ? (int) $target['value'] : 0,
            ];
        }

        return [
            'total_interviews' => $totalInterviews !== null ? (int) $totalInterviews : null,
            'real_only' => $realTotal !== null,
            'targets' => $list,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | COSTI PANEL ESTERNI (t_panel_control_costs)
    |--------------------------------------------------------------------------
    */

    /**
     * Una riga per ogni panel ESTERNO coinvolto nella ricerca (esclude sempre
     * 'Interactive' e 'Da lista', che non sono panel a pagamento), con il
     * valore salvato (cpi o costo_totale, uno dei due) e l'altro calcolato
     * al volo dalle complete correnti di quel panel - mai persistito come
     * numero fisso, cosi' resta coerente anche quando arrivano nuove complete
     * dopo il salvataggio.
     */
    public function getPanelCostsList(string $prj, string $sid, array $panelCounts, ?array $countrySummary = null): array
    {
        $externalPanelNames = array_filter(
            array_keys($panelCounts),
            fn($name) => !in_array($name, ['Interactive', 'Da lista'], true)
        );

        if (empty($externalPanelNames)) {
            return [];
        }

        $savedByPanel = PanelControlCost::where('prj', $prj)
            ->where('sur_id', $sid)
            ->get()
            ->keyBy('panel_name');

        $rows = [];

        foreach ($externalPanelNames as $panelName) {
            foreach ($this->costEntries($panelName, $panelCounts, $savedByPanel, $countrySummary) as $entry) {
            $complete = $entry['complete'];
            $saved = $savedByPanel->get($entry['key']);

            $cpi = $saved && $saved->cpi !== null ? (float) $saved->cpi : null;
            $costoTotale = $saved && $saved->costo_totale !== null ? (float) $saved->costo_totale : null;

            $cpiIsDerived = false;
            $costoIsDerived = false;
            $cpiDisplay = $cpi;
            $costoDisplay = $costoTotale;

            if ($cpi !== null && $costoTotale === null) {
                $costoIsDerived = true;
                $costoDisplay = $complete > 0 ? round($cpi * $complete, 2) : null;
            } elseif ($costoTotale !== null && $cpi === null) {
                $cpiIsDerived = true;
                $cpiDisplay = $complete > 0 ? round($costoTotale / $complete, 2) : null;
            }

            $rows[] = [
                'panel_name' => $entry['key'],
                'panel_label' => $panelName,
                'country_code' => $entry['code'],
                'country_name' => $entry['code'] ? MulticountryService::COUNTRIES[$entry['code']][0] : null,
                'flag' => $entry['code'] ? MulticountryService::COUNTRIES[$entry['code']][1] : null,
                'undivided' => $entry['undivided'],
                'ignored' => $entry['ignored'],
                'complete' => $complete,
                'cpi' => $cpi,
                'costo_totale' => $costoTotale,
                'cpi_display' => $cpiDisplay,
                'costo_display' => $costoDisplay,
                'cpi_is_derived' => $cpiIsDerived,
                'costo_is_derived' => $costoIsDerived,
                'referente' => $saved->referente ?? null,
                'note' => $saved->note ?? null,
            ];
            }
        }

        return $rows;
    }

    /**
     * Voci di costo di un panel esterno: una sola nelle ricerche normali, una
     * per paese nelle multicountry (chiave "Panel|ISO3"). Le chiavi gia'
     * salvate restano sempre visibili, cosi' si possono correggere o eliminare.
     * Un costo unico precedente vale finche' non esistono costi per paese.
     */
    private function costEntries(string $panelName, array $panelCounts, $savedByPanel, ?array $countrySummary): array
    {
        $countries = [];

        foreach (($countrySummary['countries'] ?? []) as $country) {
            if (isset($country['panels'][$panelName])) {
                $countries[$country['code']] = (int) $country['panels'][$panelName]['complete'];
            }
        }

        $hasCountryCost = false;

        foreach ($savedByPanel->keys() as $key) {
            list($base, $code) = MulticountryService::splitCostKey((string) $key);

            if ($code !== null && $base === $panelName) {
                $hasCountryCost = true;
                $countries += [$code => 0];
            }
        }

        $single = [
            'key' => $panelName, 'code' => null, 'undivided' => false, 'ignored' => false,
            'complete' => (int) ($panelCounts[$panelName]['complete'] ?? 0),
        ];

        if (empty($countries)) {
            return [$single];
        }

        $entries = [];

        foreach ($countries as $code => $complete) {
            $entries[] = [
                'key' => MulticountryService::costKey($panelName, $code), 'code' => $code,
                'undivided' => false, 'ignored' => false, 'complete' => $complete,
            ];
        }

        if ($savedByPanel->has($panelName)) {
            $entries[] = array_merge($single, ['undivided' => true, 'ignored' => $hasCountryCost]);
        }

        return $entries;
    }

    /**
     * Crea/aggiorna il costo di un panel esterno per questa ricerca. cpi e
     * costo_totale sono mutuamente esclusivi (richiesta esplicita utente):
     * quello non fornito viene sempre azzerato nel DB, cosi' se l'utente
     * passa da un tipo di valore all'altro non resta un valore vecchio
     * "fantasma" usato per i calcoli.
     */
    public function savePanelCost(string $prj, string $sid, string $panelName, ?float $cpi, ?float $costoTotale, ?string $referente, ?string $note): array
    {
        if ($panelName === '') {
            return ['success' => false, 'message' => 'Panel non specificato.'];
        }

        if ($cpi !== null && $costoTotale !== null) {
            return ['success' => false, 'message' => 'Inserisci solo CPI oppure Costo totale, non entrambi.'];
        }

        if ($cpi === null && $costoTotale === null) {
            return ['success' => false, 'message' => 'Inserisci almeno un valore (CPI o Costo totale).'];
        }

        PanelControlCost::updateOrCreate(
            ['prj' => $prj, 'sur_id' => $sid, 'panel_name' => $panelName],
            [
                'cpi' => $cpi,
                'costo_totale' => $costoTotale,
                'referente' => $referente !== '' ? $referente : null,
                'note' => $note !== '' ? $note : null,
            ]
        );

        return ['success' => true];
    }

    /**
     * Dati per il box header "Costi totali" + il suo tooltip di dettaglio:
     * un valore per panel (CPI + totale), compreso Interactive (bytes/1000 *
     * complete, stessa formula di FieldControlController::updatePanelControl()
     * usata per popolare t_panel_control.costo - non e' "gratis"). Panel con
     * zero contatti non vengono proprio inclusi (niente righe a vuoto/zero
     * nel riepilogo). 'Da lista' non ha un costo applicabile per definizione.
     */
    public function buildHeaderPanelCosts($panelData, array $panelCounts, array $panelCosts): array
    {
        $panelCostsByName = collect($panelCosts)
            ->filter(function ($row) { return empty($row['ignored']); })
            ->groupBy(function ($row) { return $row['panel_label'] ?? $row['panel_name']; });
        $rows = [];

        foreach ($panelCounts as $pName => $pVal) {
            if ((int) ($pVal['contatti'] ?? 0) === 0) {
                continue;
            }

            if ($pName === 'Interactive') {
                $rows[] = [
                    'label' => $pName,
                    'cpi' => round(((float) ($panelData->bytes ?? 0)) / 1000, 2),
                    'value' => round((float) ($panelData->costo ?? 0), 2),
                    'applicable' => true,
                ];
                continue;
            }

            if ($pName === 'Da lista') {
                $rows[] = ['label' => $pName, 'cpi' => null, 'value' => null, 'applicable' => false];
                continue;
            }

            $costRows = $panelCostsByName->get($pName);

            if (!$costRows) {
                $rows[] = ['label' => $pName, 'cpi' => null, 'value' => null, 'applicable' => true];
                continue;
            }

            // una riga per panel, oppure una per paese nelle ricerche multicountry
            foreach ($costRows as $costRow) {
                $rows[] = [
                    'label' => MulticountryService::costLabel($costRow['panel_name']),
                    'cpi' => $costRow['cpi'] !== null ? $costRow['cpi'] : $costRow['cpi_display'],
                    'value' => $costRow['costo_totale'] !== null ? $costRow['costo_totale'] : $costRow['costo_display'],
                    'applicable' => true,
                ];
            }
        }

        $applicable = collect($rows)->where('applicable', true);

        return [
            'rows' => $rows,
            'total' => $applicable->sum('value'),
            'has_unconfigured' => $applicable->contains(fn($hc) => $hc['value'] === null),
        ];
    }

    public function deletePanelCost(string $prj, string $sid, string $panelName): array
    {
        $deleted = PanelControlCost::where('prj', $prj)
            ->where('sur_id', $sid)
            ->where('panel_name', $panelName)
            ->delete();

        if ($deleted === 0) {
            return ['success' => false, 'message' => 'Nessun costo salvato per questo panel.'];
        }

        return ['success' => true];
    }

    /**
     * Aggiunge una nuova quota in coda a quota.targets nel config.json.
     * Supporta le due forme viste nei config.json reali: quota legata a
     * domanda+opzioni (question_id + option_id[]) oppure quota legata a
     * un parametro (parameter_name + parameter_value, es. source_panel).
     */
    public function addQuotaTarget(string $prj, string $sid, array $entry): array
    {
        $resourcesDirectory = $this->resolveResourcesDirectory($prj, $sid);
        if (!$resourcesDirectory) {
            return ['success' => false, 'message' => 'Cartella resources non trovata per questa ricerca.'];
        }

        $configPath = $resourcesDirectory . DIRECTORY_SEPARATOR . 'config.json';

        return $this->withConfigJsonLock($configPath, function (array $config) use ($entry) {
            if (!isset($config['quota']) || !is_array($config['quota'])) {
                $config['quota'] = [];
            }
            if (!isset($config['quota']['targets']) || !is_array($config['quota']['targets'])) {
                $config['quota']['targets'] = [];
            }

            $name = trim((string) ($entry['name'] ?? ''));
            $description = trim((string) ($entry['description'] ?? ''));
            $value = (isset($entry['value']) && $entry['value'] !== '' && is_numeric($entry['value'])) ? (int) $entry['value'] : null;
            $questionId = (isset($entry['question_id']) && $entry['question_id'] !== '' && is_numeric($entry['question_id'])) ? (int) $entry['question_id'] : null;
            $optionIds = $entry['option_id'] ?? [];
            $parameterName = trim((string) ($entry['parameter_name'] ?? ''));
            $parameterValue = trim((string) ($entry['parameter_value'] ?? ''));

            if ($name === '' || $value === null) {
                return ['success' => false, 'message' => 'Nome e valore della quota sono obbligatori.'];
            }

            foreach ($config['quota']['targets'] as $existing) {
                if (is_array($existing) && (string) ($existing['name'] ?? '') === $name) {
                    return ['success' => false, 'message' => 'Esiste gia\' una quota con questo nome.'];
                }
            }

            $newTarget = [
                'name' => $name,
                'description' => $description !== '' ? $description : $name,
                'value' => $value,
            ];

            if ($questionId !== null && is_array($optionIds) && !empty($optionIds)) {
                $newTarget['question_id'] = $questionId;
                $newTarget['option_id'] = array_values(array_map('intval', $optionIds));
            } elseif ($parameterName !== '' && $parameterValue !== '') {
                $newTarget['parameter_name'] = $parameterName;
                $newTarget['parameter_value'] = $parameterValue;
            } else {
                return ['success' => false, 'message' => 'Specifica domanda + opzioni oppure parametro + valore per questa quota.'];
            }

            $newIndex = count($config['quota']['targets']);
            $config['quota']['targets'][] = CiroSurveyService::withLeg($newTarget, $config['quota']);

            // Stessa forma di getQuotaTargetsList(), cosi' il frontend puo'
            // aggiungere la riga in tabella senza ricaricare la pagina.
            return [
                'success' => true,
                'config' => $config,
                'target' => [
                    'index' => $newIndex,
                    'name' => $newTarget['name'],
                    'description' => $newTarget['description'],
                    'question_id' => $newTarget['question_id'] ?? null,
                    'option_id' => $newTarget['option_id'] ?? [],
                    'parameter_name' => $newTarget['parameter_name'] ?? null,
                    'parameter_value' => $newTarget['parameter_value'] ?? null,
                    'value' => $newTarget['value'],
                ],
            ];
        });
    }

    /**
     * Aggiorna una quota esistente in quota.targets, individuata tramite
     * l'indice originale nell'array (quello restituito da
     * getQuotaTargetsList()). Il nome non e' modificabile: e' la chiave
     * che lega la quota a t_quota_status.target_name, rinominarla
     * creerebbe una quota orfana lato Primis.
     */
    public function updateQuotaTarget(string $prj, string $sid, int $index, array $entry): array
    {
        $resourcesDirectory = $this->resolveResourcesDirectory($prj, $sid);
        if (!$resourcesDirectory) {
            return ['success' => false, 'message' => 'Cartella resources non trovata per questa ricerca.'];
        }

        $configPath = $resourcesDirectory . DIRECTORY_SEPARATOR . 'config.json';

        return $this->withConfigJsonLock($configPath, function (array $config) use ($index, $entry) {
            if (!isset($config['quota']['targets'][$index]) || !is_array($config['quota']['targets'][$index])) {
                return ['success' => false, 'message' => 'Quota non trovata nel config.json.'];
            }

            $target = $config['quota']['targets'][$index];

            if (array_key_exists('description', $entry)) {
                $description = trim((string) $entry['description']);
                if ($description !== '') {
                    $target['description'] = $description;
                }
            }

            if (array_key_exists('value', $entry) && $entry['value'] !== '' && is_numeric($entry['value'])) {
                $target['value'] = (int) $entry['value'];
            }

            if (array_key_exists('option_id', $entry) && is_array($entry['option_id']) && !empty($entry['option_id'])) {
                $target['option_id'] = array_values(array_map('intval', $entry['option_id']));
            }

            if (array_key_exists('parameter_value', $entry) && trim((string) $entry['parameter_value']) !== '') {
                $target['parameter_value'] = trim((string) $entry['parameter_value']);
            }

            $config['quota']['targets'][$index] = $target;

            return ['success' => true, 'config' => $config];
        });
    }

    /**
     * Elimina una quota da quota.targets tramite il suo indice originale
     * nell'array (quello restituito da getQuotaTargetsList()).
     */
    public function deleteQuotaTarget(string $prj, string $sid, int $index): array
    {
        $resourcesDirectory = $this->resolveResourcesDirectory($prj, $sid);
        if (!$resourcesDirectory) {
            return ['success' => false, 'message' => 'Cartella resources non trovata per questa ricerca.'];
        }

        $configPath = $resourcesDirectory . DIRECTORY_SEPARATOR . 'config.json';

        return $this->withConfigJsonLock($configPath, function (array $config) use ($index) {
            if (!isset($config['quota']['targets'][$index]) || !is_array($config['quota']['targets'][$index])) {
                return ['success' => false, 'message' => 'Quota non trovata nel config.json.'];
            }

            $removedName = $config['quota']['targets'][$index]['name'] ?? null;

            unset($config['quota']['targets'][$index]);
            $config['quota']['targets'] = array_values($config['quota']['targets']);

            return ['success' => true, 'config' => $config, 'removed_name' => $removedName];
        });
    }

    /**
     * Aggiorna quota.total_interviews (il totale complessivo, non legato a
     * una singola domanda/opzione/panel). Con Ciro $value e' il totale delle
     * interviste reali: vedi CiroSurveyService::withRealTotal().
     */
    public function updateQuotaTotalInterviews(string $prj, string $sid, int $value): array
    {
        $resourcesDirectory = $this->resolveResourcesDirectory($prj, $sid);
        if (!$resourcesDirectory) {
            return ['success' => false, 'message' => 'Cartella resources non trovata per questa ricerca.'];
        }

        $configPath = $resourcesDirectory . DIRECTORY_SEPARATOR . 'config.json';

        return $this->withConfigJsonLock($configPath, function (array $config) use ($value) {
            if (!isset($config['quota']) || !is_array($config['quota'])) {
                $config['quota'] = [];
            }

            $config['quota'] = CiroSurveyService::realTotal($config['quota']) !== null
                ? CiroSurveyService::withRealTotal($config['quota'], $value)
                : array_merge($config['quota'], ['total_interviews' => $value]);

            return ['success' => true, 'config' => $config];
        });
    }

    /**
     * Serializza le operazioni di lettura-modifica-scrittura su config.json
     * tra richieste concorrenti (es. "Aggiungi redirection" e "Salva quota"
     * quasi in contemporanea): senza lock, l'ultima scrittura sovrascriverebbe
     * silenziosamente le modifiche dell'altra ("lost update"), rischio piu'
     * concreto ora che le azioni rapide non ricaricano piu' la pagina tra
     * una richiesta e l'altra.
     *
     * Il lock e' su un file .lock dedicato accanto al config.json (non sul
     * config.json stesso), cosi' la scrittura finale resta un semplice
     * file temporaneo + rename (stesso pattern gia' usato per i .sre) senza
     * conflitti con l'handle di lock aperto - anche su filesystem Windows,
     * dove rename() su un file con handle aperti altrove puo' fallire.
     *
     * $mutator riceve l'array $config decodificato e deve restituire
     * ['success' => false, 'message' => ...] per annullare senza scrivere,
     * oppure ['success' => true, 'config' => array modificato, ...] - i campi
     * extra oltre 'config' vengono restituiti cosi' come sono al chiamante.
     */
    private function withConfigJsonLock(string $configPath, callable $mutator): array
    {
        if (!is_file($configPath) || !is_readable($configPath)) {
            return ['success' => false, 'message' => 'File config.json non trovato o non leggibile.'];
        }

        $lockHandle = @fopen($configPath . '.lock', 'c');
        if (!$lockHandle) {
            return ['success' => false, 'message' => 'Impossibile creare il lock su config.json.'];
        }
        // Allineato alla convenzione di permessi della cartella risorse
        // (file caricati via FTP/Primis a 664): senza questo, il file .lock
        // nasce con l'owner/permessi di default del processo PHP e puo'
        // restare non scrivibile da altri utenti del gruppo.
        @chmod($configPath . '.lock', 0664);

        if (!flock($lockHandle, LOCK_EX)) {
            fclose($lockHandle);
            return ['success' => false, 'message' => 'Impossibile ottenere il lock su config.json (riprova tra poco).'];
        }

        try {
            $content = @file_get_contents($configPath);
            if ($content === false || trim($content) === '') {
                return ['success' => false, 'message' => 'File config.json vuoto o illeggibile.'];
            }

            $config = json_decode($content, true);
            if (!is_array($config)) {
                return ['success' => false, 'message' => 'File config.json non valido.'];
            }

            // Decodifica "gemella" senza assoc=true, usata solo per sapere quali
            // contenitori vuoti erano oggetti JSON ({}) nel file originale: con
            // assoc=true un {} e un [] diventano entrambi un array PHP vuoto, e
            // in riscrittura json_encode() sceglierebbe sempre [] per entrambi,
            // corrompendo silenziosamente chiavi come "interview.development"
            // (vuota per design, mai toccata da nessun mutator qui sotto).
            $typedReference = json_decode($content);

            $result = $mutator($config);

            if (!is_array($result) || empty($result['success']) || !isset($result['config']) || !is_array($result['config'])) {
                return is_array($result) ? $result : ['success' => false, 'message' => 'Operazione non riuscita.'];
            }

            if (!is_writable($configPath)) {
                return ['success' => false, 'message' => 'File config.json non scrivibile.'];
            }

            $configToWrite = $result['config'];
            if ($typedReference !== null) {
                $configToWrite = $this->preserveEmptyObjectShapes($configToWrite, $typedReference);
            }

            $encoded = json_encode($configToWrite, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                return ['success' => false, 'message' => 'Errore durante la codifica del config.json.'];
            }

            $tmpFile = $configPath . '.tmp' . uniqid('', true);
            if (@file_put_contents($tmpFile, $encoded) === false) {
                @unlink($tmpFile);
                return ['success' => false, 'message' => 'Errore durante la scrittura del config.json.'];
            }

            if (!@rename($tmpFile, $configPath)) {
                @unlink($tmpFile);
                return ['success' => false, 'message' => 'Errore durante la sostituzione del config.json.'];
            }

            // Stessa ragione del chmod sul .lock qui sopra: rename() crea di
            // fatto un file nuovo con owner/permessi del processo PHP (es.
            // www-data:644), perdendo il 664 con cui gli altri file della
            // cartella sono caricati via FTP - il file diventava poi non
            // sovrascrivibile a mano dall'utente FTP.
            @chmod($configPath, 0664);

            unset($result['config']);
            return $result;
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /**
     * Ripristina ricorsivamente la forma "oggetto JSON" per i contenitori
     * rimasti vuoti dopo la mutazione, confrontando con $typedReference
     * (stesso contenuto decodificato senza assoc=true, dove un {} originale
     * resta uno stdClass invece di un array PHP). Tocca solo i rami rimasti
     * vuoti e invariati: una redirection list svuotata intenzionalmente da
     * un mutator resta comunque [], perche' nel $typedReference originale
     * non era mai uno stdClass.
     */
    private function preserveEmptyObjectShapes($value, $typedReference)
    {
        if (is_array($value) && empty($value) && $typedReference instanceof \stdClass) {
            return new \stdClass();
        }

        if (is_array($value) && $typedReference instanceof \stdClass) {
            foreach ($value as $key => $item) {
                if (property_exists($typedReference, $key)) {
                    $value[$key] = $this->preserveEmptyObjectShapes($item, $typedReference->$key);
                }
            }
            return $value;
        }

        if (is_array($value) && is_array($typedReference)) {
            foreach ($value as $key => $item) {
                if (array_key_exists($key, $typedReference)) {
                    $value[$key] = $this->preserveEmptyObjectShapes($item, $typedReference[$key]);
                }
            }
            return $value;
        }

        return $value;
    }

    /**
     * Analizza un testo incollato (tipicamente il testo di un'email di un
     * fornitore panel) e prova a riconoscere righe "Esito: URL" o "Esito\tURL",
     * convertendo eventuali placeholder (es. [transaction_id], [insert_value],
     * XXXX) nella sintassi $(nome_variabile) già usata nei redirect_to esistenti.
     * Il risultato è sempre da rivedere/confermare manualmente prima di scrivere
     * nel config.json: qui non scriviamo nulla, solo analisi.
     */
    public function parseRedirectionText(string $text): array
    {
        $statusMap = $this->getInterviewStatusMap();

        // Label -> exit_code per i casi non ambigui (il formato lo descrive
        // esplicitamente l'utente: 3=completa, 4=screenout, 5=quotafull).
        $certainLabels = [
            3 => ['complete', 'completes', 'completed', 'qualified'],
            4 => ['screenout', 'screen out', 'screened', 'termination', 'qualification termination', 'terminate', 'non in target'],
            5 => ['quotafull', 'quota full', 'overquota', 'over quota'],
        ];

        // Label che somigliano a un esito ma non sono riconducibili con certezza
        // a 3/4/5: le segnaliamo "da rivedere" senza indovinare l'exit_code.
        $ambiguousLabels = [
            'quality', 'quality check', 'quality checks',
            'dedupe', 'duplication', 'duplication/security termination', 'security termination',
        ];

        $reverse = [];
        foreach ($certainLabels as $code => $labels) {
            foreach ($labels as $label) {
                $reverse[$label] = $code;
            }
        }

        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = explode("\n", $text);
        $lineCount = count($lines);

        $results = [];

        for ($i = 0; $i < $lineCount; $i++) {
            $line = trim($lines[$i]);
            if ($line === '') {
                continue;
            }

            // Caso 1: label e URL sulla stessa riga (tabelle incollate da email,
            // separate da tab, "=" o uno o più ":" seguiti da spazi).
            if (preg_match('/^(.*?)[:=\t]+\s*(https?:\/\/\S+)\s*$/i', $line, $m)) {
                $rawLabel = trim($m[1]);
                $url = trim($m[2]);

                if ($rawLabel !== '' && !preg_match('/^https?:\/\//i', $rawLabel)) {
                    $results[] = $this->buildRedirectionCandidate($rawLabel, $url, $reverse, $ambiguousLabels, $statusMap);
                    continue;
                }
            }

            // Caso 2: riga di sola label (senza URL), con l'URL sulla riga
            // successiva non vuota.
            if (!preg_match('/https?:\/\//i', $line)) {
                $normalized = $this->normalizeRedirectionLabel($line);

                if (isset($reverse[$normalized]) || in_array($normalized, $ambiguousLabels, true)) {
                    $j = $i + 1;
                    while ($j < $lineCount && trim($lines[$j]) === '') {
                        $j++;
                    }

                    if ($j < $lineCount && preg_match('/(https?:\/\/\S+)/i', $lines[$j], $um)) {
                        $results[] = $this->buildRedirectionCandidate($line, trim($um[1]), $reverse, $ambiguousLabels, $statusMap);
                        $i = $j;
                    }
                }
            }
        }

        return $results;
    }

    private function normalizeRedirectionLabel(string $label): string
    {
        $label = strtolower(trim($label));
        $label = preg_replace('/\(.*?\)/', '', $label); // rimuove "(Qualified)", "(Terminate)" ecc.
        $label = rtrim($label, ": \t");
        $label = preg_replace('/\s+/', ' ', $label);

        return trim($label);
    }

    private function buildRedirectionCandidate(string $rawLabel, string $url, array $reverse, array $ambiguousLabels, array $statusMap): array
    {
        $normalized = $this->normalizeRedirectionLabel($rawLabel);
        $exitCode = $reverse[$normalized] ?? null;
        $isKnownAmbiguous = in_array($normalized, $ambiguousLabels, true);

        [$cleanUrl, $variables] = $this->extractRedirectionVariables($url);

        return [
            'raw_label' => $rawLabel,
            'exit_code' => $exitCode,
            'exit_label' => $exitCode !== null ? ($statusMap[$exitCode] ?? null) : null,
            'redirect_to' => $cleanUrl,
            'variables' => $variables,
            'needs_review' => $exitCode === null || $isKnownAmbiguous,
        ];
    }

    /**
     * Sostituisce i placeholder noti in un link di redirect con la sintassi
     * $(nome_variabile): [nome_esplicito] viene usato cosi' com'e', mentre
     * placeholder generici ([insert_value], XXXX, XXXXXX) vengono rinominati
     * in base al parametro della query string che li precede (es. RID=XXXX
     * diventa RID=$(rid)). Se non si riesce a risalire a un nome, il
     * placeholder viene lasciato invariato (andra' corretto a mano in fase di
     * revisione).
     */
    private function extractRedirectionVariables(string $url): array
    {
        $variables = [];
        $genericNames = ['insert_value', 'insertvalue', 'value', 'placeholder', 'insert_here', 'your_value', 'xxx'];

        // [nome] preceduto da "chiave=" direttamente attaccato
        $url = preg_replace_callback('/([a-zA-Z0-9_\.]+)=\[([a-zA-Z0-9_]+)\]/', function ($m) use (&$variables, $genericNames) {
            $key = $m[1];
            $bracketName = strtolower($m[2]);
            $varName = in_array($bracketName, $genericNames, true) ? strtolower($key) : $bracketName;
            $variables[$varName] = $varName;

            return $key . '=$(' . $varName . ')';
        }, $url);

        // [nome] isolato, non preceduto da "chiave="
        $url = preg_replace_callback('/\[([a-zA-Z0-9_]+)\]/', function ($m) use (&$variables) {
            $varName = strtolower($m[1]);
            $variables[$varName] = $varName;

            return '$(' . $varName . ')';
        }, $url);

        // XXXX / XXXXXX preceduto da "chiave=" (placeholder generico senza nome esplicito)
        $url = preg_replace_callback('/([a-zA-Z0-9_\.]+)=([Xx]{3,})(?=[&#\s]|$)/', function ($m) use (&$variables) {
            $varName = strtolower($m[1]);
            $variables[$varName] = $varName;

            return $m[1] . '=$(' . $varName . ')';
        }, $url);

        return [$url, array_values($variables)];
    }

    /*
    |--------------------------------------------------------------------------
    | PARSING
    |--------------------------------------------------------------------------
    */

    /**
     * @param array|null $ciro CiroSurveyService::inspect() se il questionario e' Ciro: tipo di intervista e
     *                         dispositivo si leggono dalle domande SYNTH e DEVICE (il tag device= non c'e' piu')
     * @param array|null $order ExitQuestionService::order(): se presente calcola anche exit_question_code
     */
    public function parseSreFile(string $file, ?array $ciro = null, ?array $order = null): array
    {
        $line = $this->readFirstLineFromSre($file);
        $data = $this->parseSreLine($line);

        if (empty($data)) {
            return [];
        }

        $columns = $this->getSreColumnMap($data);
        $ciroData = $ciro !== null
            ? app(CiroSurveyService::class)->readSre($file, $ciro)
            : ['kind' => CiroSurveyService::KIND_REAL, 'device' => null];

        $statusCode = (int) $this->getSreValue($data, $columns['status'], -1);
        $systemCode = (int) $this->getSreValue($data, $columns['last_question_code'], 0);
        $answered = $this->extractQuestionCodesFromFile($file);

        return [
            'file' => $file,
            'file_number' => $this->extractSreFileNumber($file),
            'raw' => $data,
            'iid' => $this->getSreValue($data, $columns['iid']),
            'uid' => $this->getSreValue($data, $columns['uid']),
            'start_date' => $this->getSreValue($data, $columns['start_date']),
            'end_date' => $this->getSreValue($data, $columns['end_date']),
            'duration' => (int) $this->getSreValue($data, $columns['duration'], 0),
            'status_code' => $statusCode,
            'last_question_code' => $systemCode,
            'last_file_question_code' => $answered ? end($answered) : 0,
            'exit_question_code' => $order === null ? $systemCode : app(ExitQuestionService::class)->resolve($statusCode, $systemCode, $answered, $order),
            'device' => $ciroData['device'] ?? $this->normalizeDevice($this->extractTaggedFieldValue($data, 'device')),
            'kind' => $ciroData['kind'],
        ];
    }

    /**
     * Il tag `device=` nella prima riga del .sre arriva da Primis come
     * stringa libera (visti finora solo "mobile"/"desktop"); normalizzato
     * a 3 bucket per il conteggio, con fallback "altro" per valori
     * mancanti/inattesi cosi' da non far sballare i totali.
     */
    private function normalizeDevice(string $rawDevice): string
    {
        $value = strtolower(trim($rawDevice));

        if ($value === 'mobile' || $value === 'desktop') {
            return $value;
        }

        return 'altro';
    }

    /*
    |--------------------------------------------------------------------------
    | CORE: BUILD DATASET (NUOVA LOGICA PANEL)
    |--------------------------------------------------------------------------
    */

    public function buildInterviewDataset(array $files, string $prj, string $sid, bool $keepRaw = false, ?string $splitVariable = null): array
    {
        $parsedList = [];
        $uidsToCheck = [];
        $ciro = app(CiroSurveyService::class)->inspect($prj, $sid);
        $ciro = $ciro['is_ciro'] ? $ciro : null;
        $order = app(ExitQuestionService::class)->order($prj, $sid);

        /*
        |--------------------------------------------------------------------------
        | 1° LOOP → PARSING + RACCOLTA UID
        |--------------------------------------------------------------------------
        */
        foreach ($files as $file) {
            $parsed = $this->parseSreFile($file, $ciro, $order);

            if (empty($parsed)) {
                continue;
            }

            $pan = $this->extractPanFromRaw($parsed['raw']);

            $uidInteractive = null;
            if ($pan === null) {
                $uidInteractive = $this->extractUidSafe($parsed);
                if ($uidInteractive !== null) {
                    $uidsToCheck[$uidInteractive] = true;
                }
            }

            // Ricerche multicountry: valore della variabile di split (confronto sul nome esatto)
            if ($splitVariable !== null) {
                $parsed['split_value'] = $this->extractExactVariable($parsed['raw'], $splitVariable);
            }

            if (!$keepRaw) {
                unset($parsed['raw']);
            }

            $parsed['pan'] = $pan;
            $parsed['_uid_interactive'] = $uidInteractive;
            $parsedList[] = $parsed;
        }

        /*
        |--------------------------------------------------------------------------
        | CACHE UID INTERACTIVE
        |--------------------------------------------------------------------------
        */
        $cacheKey = "fieldcontrol_valid_interactive_uids_{$prj}_{$sid}";

        $validInteractiveUids = Cache::remember($cacheKey, now()->addMinutes(10), function () use ($uidsToCheck) {

            if (empty($uidsToCheck)) {
                return [];
            }

            $valid = [];
            $uids = array_keys($uidsToCheck);

            foreach (array_chunk($uids, 1000) as $chunk) {
                $found = DB::table('t_user_info')
                    ->whereIn('user_id', $chunk)
                    ->pluck('user_id')
                    ->toArray();

                foreach ($found as $uid) {
                    $valid[(string)$uid] = true;
                }
            }

            return $valid;
        });

        /*
        |--------------------------------------------------------------------------
        | PANEL MAP (DB)
        |--------------------------------------------------------------------------
        */
        $panelNames = DB::table('t_fornitoripanel')
            ->pluck('name', 'panel_code')
            ->map(fn($v) => trim((string)$v))
            ->toArray();

        /*
        |--------------------------------------------------------------------------
        | 2° LOOP → CLASSIFICAZIONE
        |--------------------------------------------------------------------------
        */
        $interviews = [];

        foreach ($parsedList as $parsed) {

            $panel = null;

            // 1. pan presente
            if ($parsed['pan'] !== null) {
                $panel = $panelNames[$parsed['pan']] ?? 'Altro Panel';
            } else {
                // 2. fallback UID (già estratto nel 1° loop)
                $uid = $parsed['_uid_interactive'];

                if ($uid !== null && isset($validInteractiveUids[$uid])) {
                    $panel = 'Interactive';
                } else {
                    $panel = 'Da lista';
                }
            }

            // Ciro: sintetiche e collaudo non appartengono a nessun panel
            $panel = CiroSurveyService::SPECIAL_KINDS[$parsed['kind']]['label'] ?? $panel;

            unset($parsed['_uid_interactive']);
            $parsed['panel'] = $panel;

            $interviews[] = $parsed;
        }

        unset($parsedList, $validInteractiveUids);

        return $interviews;
    }

    /*
    |--------------------------------------------------------------------------
    | SUMMARY
    |--------------------------------------------------------------------------
    */

    /**
     * counts e panelCounts contengono solo le interviste reali (costi, stime e dati salvati si basano su questi);
     * sintetiche e collaudo dei questionari Ciro sono in specialCounts, con la stessa struttura di panelCounts.
     */
    public function summarizeInterviews(array $interviews, int $totalFiles): array
    {
        $special = array_filter($interviews, function ($interview) {
            return isset(CiroSurveyService::SPECIAL_KINDS[$interview['kind'] ?? '']);
        });

        if (!$special) {
            return $this->countInterviews($interviews, $totalFiles) + ['specialCounts' => []];
        }

        return $this->countInterviews(array_diff_key($interviews, $special), $totalFiles - count($special))
            + ['specialCounts' => $this->countInterviews($special, count($special))['panelCounts']];
    }

    private function countInterviews(array $interviews, int $totalFiles): array
    {
        $counts = [
            'complete' => 0,
            'non_target' => 0,
            'over_quota' => 0,
            'sospese' => 0,
            'bloccate' => 0,
            'bad_quality' => 0,
            'contatti' => $totalFiles,
            'device_mobile' => 0,
            'device_desktop' => 0,
            'device_altro' => 0,
            'last_complete_at' => null,
            'last_activity_at' => null,
        ];

        $panelCounts = [];

        foreach ($interviews as $interview) {

            $panel = $interview['panel'];

            if (!isset($panelCounts[$panel])) {
                $panelCounts[$panel] = [
                    'complete' => 0,
                    'non_target' => 0,
                    'over_quota' => 0,
                    'sospese' => 0,
                    'bloccate' => 0,
                    'bad_quality' => 0,
                    'contatti' => 0,
                    'redemption' => 0,
                    'device_mobile' => 0,
                    'device_desktop' => 0,
                    'device_altro' => 0,
                    'last_complete_at' => null,
                    'last_activity_at' => null,
                ];
            }

            $panelCounts[$panel]['contatti']++;

            $deviceKey = 'device_' . ($interview['device'] ?? 'altro');
            $counts[$deviceKey]++;
            $panelCounts[$panel][$deviceKey]++;

            // "Ultima attivita'": end_date se presente (intervista conclusa,
            // in un esito qualsiasi), altrimenti start_date per le sospese
            // ancora senza una data di fine.
            $activityAt = $this->parseDateToCarbon($interview['end_date'] ?? null)
                ?: $this->parseDateToCarbon($interview['start_date'] ?? null);

            if ($activityAt) {
                if (!$counts['last_activity_at'] || $activityAt->gt($counts['last_activity_at'])) {
                    $counts['last_activity_at'] = $activityAt;
                }
                if (!$panelCounts[$panel]['last_activity_at'] || $activityAt->gt($panelCounts[$panel]['last_activity_at'])) {
                    $panelCounts[$panel]['last_activity_at'] = $activityAt;
                }
            }

            switch ((int)$interview['status_code']) {
                case 3:
                    $counts['complete']++;
                    $panelCounts[$panel]['complete']++;

                    $completeAt = $this->parseDateToCarbon($interview['end_date'] ?? null);

                    if ($completeAt) {
                        if (!$counts['last_complete_at'] || $completeAt->gt($counts['last_complete_at'])) {
                            $counts['last_complete_at'] = $completeAt;
                        }
                        if (!$panelCounts[$panel]['last_complete_at'] || $completeAt->gt($panelCounts[$panel]['last_complete_at'])) {
                            $panelCounts[$panel]['last_complete_at'] = $completeAt;
                        }
                    }
                    break;
                case 4:
                    $counts['non_target']++;
                    $panelCounts[$panel]['non_target']++;
                    break;
                case 5:
                    $counts['over_quota']++;
                    $panelCounts[$panel]['over_quota']++;
                    break;
                case 0:
                    $counts['sospese']++;
                    $panelCounts[$panel]['sospese']++;
                    break;
                case 7:
                    $counts['bloccate']++;
                    $panelCounts[$panel]['bloccate']++;
                    break;
                case 10:
                    $counts['bad_quality']++;
                    $panelCounts[$panel]['bad_quality']++;
                    break;
            }
        }

        return compact('counts', 'panelCounts');
    }

    public function buildLogDataFromInterviews(array $interviews, array $questionMap, int $limit = 1000): array
{
    usort($interviews, function ($a, $b) {
        return $b['file_number'] <=> $a['file_number'];
    });

    $interviews = array_slice($interviews, 0, $limit);

    $statusMap = $this->getInterviewStatusMap();
    $logData = [];

    foreach ($interviews as $interview) {
        $systemQuestionHtml = $this->buildQuestionTooltipHtml(
            (int) $interview['last_question_code'],
            $questionMap,
            'Ultima domanda da sistema'
        );

        $lastFileQuestionCode = (int) ($interview['last_file_question_code'] ?? 0);
        $fileQuestionHtml = $lastFileQuestionCode > 0
            ? $this->buildQuestionTooltipHtml(
                $lastFileQuestionCode,
                $questionMap,
                'Ultima domanda nel File Dati'
            )
            : 'empty';

        $panelLabel = (string) ($interview['panel'] ?? 'Sconosciuto');
        $statoLabel = $statusMap[$interview['status_code']] ?? 'Sconosciuto';

        $logData[] = [
            'iid' => $interview['iid'],
            'uid' => $interview['uid'],
            'ultimo_update' => $this->formatLogUpdateHtml($interview['end_date']),
            'ultima_azione_sistema' => $systemQuestionHtml,
            'ultima_azione_file' => $fileQuestionHtml,
            'stato' => $statoLabel,
            'durata' => $this->formatDuration((int) $interview['duration']),
            'panel' => $panelLabel,
            'iid_tooltip' => $this->buildIidTooltipHtml($interview, $questionMap, $panelLabel, $statoLabel),
        ];
    }

    return $logData;
}

public function buildDataSummaryByDateFromInterviews(array $interviews): array
{
    $dataSummaryByPanel = [];

    foreach ($interviews as $interview) {
        $interviewDate = $interview['start_date'];

        if ($interviewDate === 'N/A' || empty($interviewDate)) {
            continue;
        }

        $carbon = $this->parseDateToCarbon($interviewDate);

        if (!$carbon) {
            continue;
        }

        $panel = $interview['panel'];

        $dayKey = $carbon->format('Y-m-d');
        $displayDate = $carbon->locale('it')->isoFormat('dddd D MMMM YYYY');

        if (!isset($dataSummaryByPanel[$panel])) {
            $dataSummaryByPanel[$panel] = [];
        }

        if (!isset($dataSummaryByPanel[$panel][$dayKey])) {
            $dataSummaryByPanel[$panel][$dayKey] = [
                'display_date' => $displayDate,
                'contatti' => 0,
                'complete' => 0,
                'non_target' => 0,
                'quotafull' => 0,
                'bloccate' => 0,
                'bad_quality' => 0,
                'total_duration' => 0,
            ];
        }

        $dataSummaryByPanel[$panel][$dayKey]['contatti']++;

        switch ((int) $interview['status_code']) {
            case 3:
                $dataSummaryByPanel[$panel][$dayKey]['complete']++;
                $dataSummaryByPanel[$panel][$dayKey]['total_duration'] += (int) $interview['duration'];
                break;
            case 4:
                $dataSummaryByPanel[$panel][$dayKey]['non_target']++;
                break;
            case 5:
                $dataSummaryByPanel[$panel][$dayKey]['quotafull']++;
                break;
            case 7:
                $dataSummaryByPanel[$panel][$dayKey]['bloccate']++;
                break;
            case 10:
                $dataSummaryByPanel[$panel][$dayKey]['bad_quality']++;
                break;
        }
    }

    foreach ($dataSummaryByPanel as &$summary) {
        krsort($summary);
    }

    return $dataSummaryByPanel;
}


    /*
    |--------------------------------------------------------------------------
    | FILTRATE (USA panel)
    |--------------------------------------------------------------------------
    */

    /**
     * Conteggio domande (per panel) su cui le interviste si sono fermate, per
     * ciascuno degli stati di uscita richiesti (default: screenout=4,
     * quotafull=5, bloccate/Stop Int=7, sospese/In Corso=0). Un solo
     * passaggio su $interviews per tutti gli stati, invece di una scansione
     * per stato, visto che $interviews puo' contenere migliaia di righe.
     *
     * $source distingue la fonte della "domanda di uscita" (stessa
     * distinzione gia' nota per il Log Attivita', vedi buildLogDataFromInterviews()):
     * - 'file': usa last_file_question_code ("ultima domanda nel
     *   File Dati", verificata scorrendo l'ultima riga del .sre), con
     *   fallback su last_question_code solo se il file non ha un valore valido.
     * - 'system': vista predefinita della card Uscite, usa exit_question_code: la domanda da sistema,
     *   corretta per le sospese (vedi ExitQuestionService).
     *
     * Ritorna [status_code => [panel => [label => count]]].
     */
    public function buildQuestionCountsByStatusFromInterviews(array $interviews, array $questionMap, array $statusCodes = [4, 5, 7, 0], string $source = 'file'): array
    {
        $countsByStatus = array_fill_keys($statusCodes, []);

        foreach ($interviews as $interview) {
            $statusCode = (int) $interview['status_code'];

            if (!array_key_exists($statusCode, $countsByStatus)) {
                continue;
            }

            $panel = $interview['panel'];

            if ($source === 'system') {
                $questionId = (int) ($interview['exit_question_code'] ?? $interview['last_question_code']);
            } else {
                $lastFileQuestionCode = (int) ($interview['last_file_question_code'] ?? 0);
                $questionId = $lastFileQuestionCode > 0 ? $lastFileQuestionCode : (int) $interview['last_question_code'];
            }

            if (!isset($countsByStatus[$statusCode][$panel])) {
                $countsByStatus[$statusCode][$panel] = [];
            }

            $question = $questionId > 0 && $questionMap
                ? ExitQuestionService::label($questionId, $questionMap)
                : ['code' => 'N/A', 'text' => 'Domanda non trovata'];

            $label = $question['code'] . ' - ' . $question['text'];

            $countsByStatus[$statusCode][$panel][$label] =
                ($countsByStatus[$statusCode][$panel][$label] ?? 0) + 1;
        }

        foreach ($countsByStatus as &$panels) {
            foreach ($panels as &$rows) {
                arsort($rows);
            }
        }

        return $countsByStatus;
    }

    /*
    |--------------------------------------------------------------------------
    | UTILS
    |--------------------------------------------------------------------------
    */

    private function extractPanFromRaw(array $data): ?int
    {
        foreach ($data as $element) {
            if (strpos($element, 'pan=') !== false) {
                return (int) str_replace('pan=', '', $element);
            }
        }
        return null;
    }

    private function extractUidSafe(array $parsed): ?string
    {
        $uid = $this->extractTaggedFieldValue($parsed['raw'], 'sysUID');

        if ($uid === 'N/A') {
            $uid = $parsed['uid'] ?? null;
        }

        if ($uid === null) {
            return null;
        }

        return trim((string)$uid);
    }

    public function extractTaggedFieldValue(array $data, string $fieldKey): string
    {
        for ($i = count($data) - 1; $i >= 0; $i--) {
            if (strpos($data[$i], $fieldKey . '=') !== false) {
                return str_replace($fieldKey . '=', '', $data[$i]);
            }
        }
        return 'N/A';
    }

    /** Valore di una variabile nella prima riga di un .sre (null se assente) */
    public function readSreVariable(string $file, string $name): ?string
    {
        return $this->extractExactVariable($this->parseSreLine($this->readFirstLineFromSre($file)), $name);
    }

    /**
     * Valore di "nome=valore" con corrispondenza esatta sul nome: cercando "lan"
     * non si intercettano campi come "plan=" (vedi extractTaggedFieldValue).
     */
    private function extractExactVariable(array $data, string $name): ?string
    {
        $prefix = $name . '=';

        for ($i = count($data) - 1; $i >= 0; $i--) {
            if (strncmp($data[$i], $prefix, strlen($prefix)) === 0) {
                return trim(substr($data[$i], strlen($prefix)));
            }
        }

        return null;
    }

    public function resolveDownloadFieldValue(array $interview, string $fieldKey, string $prj, string $sid): string
    {
        $value = $this->extractTaggedFieldValue($interview['raw'], $fieldKey);

        if ($value !== 'N/A') {
            return $value;
        }

        switch ($fieldKey) {
            case 'uid':
            case 'sysUID':
                return isset($interview['uid']) ? (string) $interview['uid'] : 'N/A';
            case 'iid':
                return isset($interview['iid']) ? (string) $interview['iid'] : 'N/A';
            case 'prj':
            case 'mioprj':
                return $prj;
            case 'sid':
            case 'miosid':
                return $sid;
            default:
                return 'N/A';
        }
    }

    /*
    |--------------------------------------------------------------------------
    | METODI ORIGINALI (NON TOCCATI)
    |--------------------------------------------------------------------------
    */

    public function getInterviewStatusMap(): array
    {
        return [
            0  => 'In Corso',
            3  => 'Completa',
            4  => 'Non in target',
            5  => 'Quotafull',
            7  => 'Stop Int',
            10 => 'Bad Quality',
        ];
    }

    public function getDownloadStatusMap(): array
    {
        return [
            0  => 'suspended',
            3  => 'complete',
            4  => 'screenout',
            5  => 'quotafull',
            7  => 'stopInt',
            10 => 'badQuality',
        ];
    }

    public function formatDuration(int $seconds): string
    {
        return $seconds < 60 ? $seconds . ' sec.' : round($seconds / 60, 1) . ' min.';
    }

    public function parseDateToCarbon($rawDate): ?Carbon
    {
        try {
            return Carbon::createFromFormat('d/m/Y H:i:s', str_replace([' CET', ' CEST'], '', trim($rawDate)), 'Europe/Rome');
        } catch (\Exception $e) {
            return null;
        }
    }

    private function readFirstLineFromSre(string $file): ?string
    {
        $handle = fopen($file, 'r');
        if (!$handle) return null;

        $line = fgets($handle);
        fclose($handle);

        return $line ? trim($line) : null;
    }

    private function parseSreLine(?string $line): array
    {
        return $line ? explode(';', $line) : [];
    }

    public function getSreColumnMap(array $data): array
    {
        $hasVersion = isset($data[0]) && $data[0] === '2.0';

        return [
            'prj' => $hasVersion ? 1 : 0,
            'sid' => $hasVersion ? 2 : 1,
            'iid' => $hasVersion ? 3 : 2,
            'uid' => $hasVersion ? 4 : 3,
            'start_date' => $hasVersion ? 5 : 4,
            'end_date' => $hasVersion ? 6 : 5,
            'duration' => $hasVersion ? 7 : 6,
            'status' => $hasVersion ? 8 : 7,
            'last_question_code' => $hasVersion ? 9 : 8,
        ];
    }

    private function getSreValue(array $data, ?int $index, $default = 'N/A')
    {
        return $index !== null ? ($data[$index] ?? $default) : $default;
    }

    /** ID delle domande con una riga nel File Dati, nell'ordine del file */
    private function extractQuestionCodesFromFile(string $file): array
    {
        if (!is_readable($file)) {
            return [];
        }

        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        $codes = [];
        foreach (is_array($lines) ? array_slice($lines, 1) : [] as $line) {
            $questionCode = trim(explode(';', trim((string) $line), 3)[1] ?? '');
            if ($questionCode !== '' && is_numeric($questionCode)) {
                $codes[] = (int) $questionCode;
            }
        }

        return $codes;
    }

    private function buildQuestionTooltipHtml(int $questionId, array $questionMap, string $tooltipPrefix): string
    {
        $questionDetails = $questionMap[$questionId] ?? [
            'code' => 'N/A',
            'text' => 'Domanda non trovata',
        ];

        $questionCode = e($questionDetails['code']);
        $questionText = e($questionDetails['text']);
        $tooltipTitle = '<div class="fc-question-tooltip-content">'
            . '<div class="fc-question-tooltip-label">' . e($tooltipPrefix) . '</div>'
            . '<div class="fc-question-tooltip-divider"></div>'
            . '<div class="fc-question-tooltip-text">' . $questionText . '</div>'
            . '</div>';

        return "<span data-bs-toggle='tooltip' data-bs-html='true' data-bs-custom-class='fc-question-tooltip' title='{$tooltipTitle}'>{$questionCode}</span>";
    }

    private function buildIidTooltipHtml(array $interview, array $questionMap, string $panelLabel, string $statoLabel): string
    {
        $sysCode = (int) ($interview['last_question_code'] ?? 0);
        $sysLabel = $questionMap[$sysCode]['code'] ?? 'N/A';

        $fileCode = (int) ($interview['last_file_question_code'] ?? 0);
        $fileLabel = $fileCode > 0 ? ($questionMap[$fileCode]['code'] ?? 'N/A') : '—';

        $rows = [
            ['Panel', $panelLabel],
            ['UID', (string) ($interview['uid'] ?? 'N/A')],
            ['Stato', $statoLabel],
            ['Inizio', (string) ($interview['start_date'] ?? 'N/A')],
            ['Fine', (string) ($interview['end_date'] ?? 'N/A')],
            ['Durata', $this->formatDuration((int) ($interview['duration'] ?? 0))],
            ['Ultima domanda (sistema)', (string) $sysLabel],
            ['Ultima domanda (file)', (string) $fileLabel],
        ];

        $html = '<div class="fc-iid-tooltip">';
        foreach ($rows as [$label, $value]) {
            $html .= '<div class="fc-iid-tooltip-row"><span class="fc-iid-tooltip-label">' . e($label) . '</span><span class="fc-iid-tooltip-value">' . e($value) . '</span></div>';
        }
        $html .= '</div>';

        return $html;
    }

    private function formatLogUpdateHtml($rawDate): string
    {
        $date = trim((string) $rawDate);

        if ($date === '' || strtoupper($date) === 'N/A') {
            return 'N/A';
        }

        $parsedDate = $this->parseDateToCarbon($date);

        if ($parsedDate instanceof Carbon) {
            return e($parsedDate->format('d/m/Y')) . '<br><small class="text-muted">' . e($parsedDate->format('H:i:s')) . '</small>';
        }

        $cleanDate = trim(str_replace(array(' CET', ' CEST'), '', $date));
        $parts = preg_split('/\s+/', $cleanDate);

        if (is_array($parts) && count($parts) >= 2) {
            $time = array_pop($parts);
            $onlyDate = implode(' ', $parts);

            return e($onlyDate) . '<br><small class="text-muted">' . e($time) . '</small>';
        }

        return e($cleanDate);
    }

    private function extractSreFileNumber(string $file): int
    {
        return (int) substr(pathinfo($file, PATHINFO_FILENAME), 3);
    }

    /*
    |--------------------------------------------------------------------------
    | WRITE — Bad Quality flag (scrittura sicura sul .sre)
    |--------------------------------------------------------------------------
    */

    /**
     * Trova il file .sre corrispondente a un IID in una directory, leggendo
     * solo la prima riga di ciascun file (stesso pattern di parseSreFile()).
     */
    public function locateSreFileByIid(string $directory, string $iid): ?string
    {
        foreach ($this->getSreFiles($directory) as $file) {
            $parsed = $this->parseSreFile($file);
            if (!empty($parsed) && (string) $parsed['iid'] === $iid) {
                return $file;
            }
        }

        return null;
    }

    /**
     * Aggiorna atomicamente lo status (campo 8/9 in prima riga, offset-aware) di un
     * file .sre, SOLO se lo stato corrente è $fromStatus. Preserva byte-per-byte tutto
     * il contenuto successivo alla prima riga (incluso il terminatore di riga originale),
     * fa backup non distruttivo in resBackup/ e scrive via file temporaneo + rename
     * (mai un file a metà scritto).
     *
     * @return array{success: bool, error: ?string, current_status: ?int, uid: ?string, iid: ?string}
     */
    public function writeSreStatus(string $file, int $fromStatus, int $toStatus): array
    {
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return ['success' => false, 'error' => 'read_failed', 'current_status' => null, 'uid' => null, 'iid' => null];
        }

        $pos = strpos($raw, "\n");
        if ($pos === false) {
            $firstLineRaw = $raw;
            $eol  = '';
            $rest = '';
        } elseif ($pos > 0 && $raw[$pos - 1] === "\r") {
            $firstLineRaw = substr($raw, 0, $pos - 1);
            $eol  = "\r\n";
            $rest = substr($raw, $pos + 1);
        } else {
            $firstLineRaw = substr($raw, 0, $pos);
            $eol  = "\n";
            $rest = substr($raw, $pos + 1);
        }

        $columns = explode(';', trim($firstLineRaw));
        $colMap  = $this->getSreColumnMap($columns);
        $idx     = $colMap['status'];

        if (!isset($columns[$idx])) {
            return ['success' => false, 'error' => 'status_index_missing', 'current_status' => null, 'uid' => null, 'iid' => null];
        }

        $current = (int) trim($columns[$idx]);
        $uid = (string) $this->getSreValue($columns, $colMap['uid']);
        $iid = (string) $this->getSreValue($columns, $colMap['iid']);

        if ($current !== $fromStatus) {
            return ['success' => false, 'error' => 'unexpected_status', 'current_status' => $current, 'uid' => $uid, 'iid' => $iid];
        }

        $columns[$idx] = (string) $toStatus;
        $newContent = implode(';', $columns) . $eol . $rest;

        $backupDir = dirname($file) . '/../resBackup';
        if (!is_dir($backupDir)) {
            @mkdir($backupDir, 0755, true);
        }
        $backupFile = $backupDir . '/' . basename($file);
        if (!file_exists($backupFile)) {
            @copy($file, $backupFile);
        }

        $tmpFile = $file . '.tmp' . uniqid('', true);
        if (@file_put_contents($tmpFile, $newContent, LOCK_EX) === false) {
            @unlink($tmpFile);
            return ['success' => false, 'error' => 'write_failed', 'current_status' => $current, 'uid' => $uid, 'iid' => $iid];
        }
        if (!@rename($tmpFile, $file)) {
            @unlink($tmpFile);
            return ['success' => false, 'error' => 'rename_failed', 'current_status' => $current, 'uid' => $uid, 'iid' => $iid];
        }

        return ['success' => true, 'error' => null, 'current_status' => $toStatus, 'uid' => $uid, 'iid' => $iid];
    }
}
