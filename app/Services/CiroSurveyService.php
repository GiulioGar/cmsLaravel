<?php

namespace App\Services;

/**
 * Questionari programmati con Ciro Surveys.
 *
 * Riconoscimento: esiste una domanda con codice SYNTH. Si legge l'SDL locale (un solo file, nessuna rete);
 * la mappa delle domande dell'API Primis e' usata solo se l'SDL non e' disponibile.
 *
 * Rami (variabile "ciroint"): Ciro triplica ogni quota in base a SYNTH. Il ramo e' l'ultimo numero del nome in
 * t_quota_status, es. ciroq0x1_1_1 = quota 0, risposta 1, ramo 1:
 *   1 = intervista reale, 2 = sintetica (completamento quote), 3 = collaudo automatico.
 * Nel CMS contano le interviste reali; sintetiche e collaudo sono mostrate a parte, mai sommate.
 */
class CiroSurveyService
{
    const MARKER_CODE = 'SYNTH';
    const DEVICE_CODE = 'DEVICE';

    const LEG_VARIABLE = 'ciroint';
    const REAL_LEG = '1';

    const KIND_REAL = 'real';
    const KIND_SYNTHETIC = 'synthetic';
    const KIND_TEST = 'test';

    /** Opzioni della domanda SYNTH (indice salvato nel .sre) => tipo di intervista. */
    const SYNTH_OPTIONS = [0 => self::KIND_REAL, 1 => self::KIND_SYNTHETIC, 2 => self::KIND_TEST];

    /** Tipi mostrati a parte: etichetta (usata anche al posto del panel) e ramo delle quote. */
    const SPECIAL_KINDS = [
        self::KIND_SYNTHETIC => ['label' => 'Sintetiche', 'leg' => '2'],
        self::KIND_TEST      => ['label' => 'Collaudo', 'leg' => '3'],
    ];

    /** Opzioni della domanda DEVICE (indice salvato nel .sre) => bucket usati da FieldControl. */
    const DEVICE_OPTIONS = [
        0 => 'desktop',   // Computer
        1 => 'mobile',    // Smartphone
        2 => 'mobile',    // Tablet
        3 => 'altro',     // Non rilevato
    ];

    /** @var array risultati di inspect() gia' calcolati in questa richiesta */
    private $inspected = [];

    /**
     * @param array $questionMap mappa id => ['code' => ...] di Primis, riserva se manca l'SDL
     * @return array is_ciro (bool), synth_question_id e device_question_id (int|null)
     */
    public function inspect(string $prj, string $sid, array $questionMap = []): array
    {
        $key = $prj . '|' . $sid;

        if (!isset($this->inspected[$key])) {
            $path = $this->sdlPath($prj, $sid);
            $codes = $path !== null ? self::questionCodes((string) @file_get_contents($path)) : [];

            if (!$codes) {
                if (!$questionMap) {
                    return self::result([]);
                }
                foreach ($questionMap as $id => $question) {
                    $codes[(string) ($question['code'] ?? '')] = (int) $id;
                }
            }

            $this->inspected[$key] = self::result($codes);
        }

        return $this->inspected[$key];
    }

    /** Codice => ID delle domande dichiarate nell'SDL (le righe commentate non contano). */
    public static function questionCodes(string $sdl): array
    {
        preg_match_all(
            '/^[ \t]*\w+\s*=\s*new\s+question\s*\(\s*"[^"]*"\s*,\s*(\d+)\s*\)\s*;\s*\w+\.setProperty\s*\(\s*"code"\s*,\s*"([^"]*)"/m',
            $sdl,
            $matches,
            PREG_SET_ORDER
        );

        $codes = [];
        foreach ($matches as $m) {
            $codes[$m[2]] = (int) $m[1];
        }

        return $codes;
    }

    /**
     * Tipo di intervista e dispositivo dalle righe "choice;<id>;<numero opzioni>;<indice>" del .sre.
     * SYNTH e' la prima domanda: se manca (intervista appena aperta) l'intervista e' considerata reale.
     *
     * @param array $inspection risultato di inspect()
     * @return array kind, device (null se la domanda DEVICE non c'e')
     */
    public function readSre(string $file, array $inspection): array
    {
        $ids = array_filter([$inspection['synth_question_id'], $inspection['device_question_id']]);
        $answers = $this->choiceAnswers($file, $ids);

        $synth = $answers[$inspection['synth_question_id']] ?? null;
        $device = $answers[$inspection['device_question_id']] ?? null;

        return [
            'kind' => self::SYNTH_OPTIONS[$synth] ?? self::KIND_REAL,
            'device' => $device !== null ? (self::DEVICE_OPTIONS[$device] ?? 'altro') : null,
        ];
    }

    /** Solo i file .sre delle interviste reali; se il questionario non e' Ciro l'elenco non cambia. */
    public function realFiles(array $files, string $prj, string $sid): array
    {
        $inspection = $this->inspect($prj, $sid);

        if (!$inspection['is_ciro']) {
            return $files;
        }

        return array_values(array_filter($files, function ($file) use ($inspection) {
            return $this->readSre($file, $inspection)['kind'] === self::KIND_REAL;
        }));
    }

    /** Indice scelto per ogni domanda trovata (-1 = risposta non valida); si ferma quando le ha lette tutte. */
    private function choiceAnswers(string $file, array $ids): array
    {
        $handle = $ids ? @fopen($file, 'r') : false;
        if (!$handle) {
            return [];
        }

        $answers = [];
        fgets($handle);     // prima riga: dati di sistema

        while (count($answers) < count($ids) && ($line = fgets($handle)) !== false) {
            $parts = explode(';', trim($line));
            if ($parts[0] === 'choice' && in_array((int) ($parts[1] ?? 0), $ids, true)) {
                $answer = $parts[3] ?? '';
                $answers[(int) $parts[1]] = ctype_digit($answer) ? (int) $answer : -1;
            }
        }
        fclose($handle);

        return $answers;
    }

    /** Totale delle interviste reali nella sezione "quota" del config.json (null se non e' divisa per ciroint). */
    public static function realTotal($quota): ?int
    {
        $byLeg = is_array($quota) ? ($quota['total_by_leg'] ?? null) : null;

        return ($byLeg['variable_name'] ?? null) === self::LEG_VARIABLE && isset($byLeg['values'][self::REAL_LEG])
            ? (int) $byLeg['values'][self::REAL_LEG]
            : null;
    }

    /**
     * Cambia il totale delle reali lasciando invariati sintetiche e collaudo. Il totale complessivo resta la
     * somma dei rami, come lo scrive Ciro: se fosse piu' basso chiuderebbe il field prima dell'obiettivo.
     */
    public static function withRealTotal(array $quota, int $value): array
    {
        $quota['total_by_leg']['values'][self::REAL_LEG] = $value;
        $quota['total_interviews'] = (int) array_sum($quota['total_by_leg']['values']);

        return $quota;
    }

    /**
     * Quota aggiunta dal CMS, scritta come quelle generate da Ciro: con "leg" Primis conta il valore
     * separatamente per reali, sintetiche e collaudo. Fuori da Ciro la quota non cambia.
     */
    public static function withLeg(array $target, array $quota): array
    {
        if (self::realTotal($quota) === null) {
            return $target;
        }

        $leg = null;
        foreach ((array) ($quota['targets'] ?? []) as $existing) {
            if (($existing['leg']['variable_name'] ?? null) === self::LEG_VARIABLE) {
                $leg = $existing['leg'];
                break;
            }
        }

        $target['leg'] = $leg ?? [
            'variable_name' => self::LEG_VARIABLE,
            'value' => array_map('strval', array_keys($quota['total_by_leg']['values'])),
        ];

        // stesso ordine dei campi di Ciro
        $order = ['question_id', 'parameter_name', 'parameter_value', 'name', 'description', 'option_id', 'value', 'leg'];

        return array_merge(array_intersect_key(array_flip($order), $target), $target);
    }

    /**
     * Righe di t_quota_status di un solo ramo.
     * - total_interviews_<ramo> diventa il totale; il totale dei tre rami e gli altri rami spariscono;
     * - delle quote divise per ciroint resta il ramo richiesto;
     * - le altre (es. quote aggiunte a mano, senza rami) valgono solo per le interviste reali.
     * Se i rami non esistono: tutte le righe per le reali, nessuna per gli altri tipi.
     *
     * @param \Illuminate\Support\Collection $rows oggetti con proprieta' "quota" (target_name)
     * @param string[] $legTargets nomi in config.json divisi per ciroint
     */
    public function legRows($rows, array $legTargets, string $leg = self::REAL_LEG)
    {
        $total = 'total_interviews_' . $leg;

        if (!$rows->contains('quota', $total)) {
            return $leg === self::REAL_LEG ? $rows : $rows->take(0);
        }

        return $rows->filter(function ($row) use ($total, $legTargets, $leg) {
            $name = (string) $row->quota;

            if (strpos($name, 'total_interviews') === 0) {
                return $name === $total;
            }

            $parts = self::parseQuotaName($name, $legTargets);

            return $parts === null ? $leg === self::REAL_LEG : $parts['leg'] === $leg;
        })->values();
    }

    /**
     * Scompone "<quota>_<risposta>_<ramo>", o "<quota>_<ramo>" per le quote su un parametro (option null);
     * null se non e' una quota divisa per ciroint.
     *
     * @return array|null target, option (int|null), leg
     */
    public static function parseQuotaName(string $name, array $legTargets): ?array
    {
        if (preg_match('/^(.+)_(\d+)_(\d+)\z/', $name, $m)
            && (in_array($m[1], $legTargets, true) || preg_match('/^ciroq\d+x\d+\z/', $m[1]))) {
            return ['target' => $m[1], 'option' => (int) $m[2], 'leg' => $m[3]];
        }
        if (preg_match('/^(.+)_(\d+)\z/', $name, $m) && in_array($m[1], $legTargets, true)) {
            return ['target' => $m[1], 'option' => null, 'leg' => $m[2]];
        }

        return null;
    }

    private static function result(array $codes): array
    {
        $isCiro = isset($codes[self::MARKER_CODE]);

        return [
            'is_ciro' => $isCiro,
            'synth_question_id' => $isCiro ? $codes[self::MARKER_CODE] : null,
            'device_question_id' => $isCiro ? ($codes[self::DEVICE_CODE] ?? null) : null,
        ];
    }

    private function sdlPath(string $prj, string $sid): ?string
    {
        // prj e sid arrivano dalla query string: nessun percorso relativo
        if (!preg_match('/^[\w-]+\z/', $prj) || !preg_match('/^[\w-]+\z/', $sid)) {
            return null;
        }

        $relative = "var/imr/fields/{$prj}/{$sid}/{$sid}.sdl";

        foreach (['/' . $relative, base_path($relative)] as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }
}
