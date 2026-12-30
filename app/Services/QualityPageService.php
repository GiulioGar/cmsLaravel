<?php

namespace App\Services;

/**
 * Dati della pagina Controllo Qualita' in forma compatta, disegnati da public/js/fieldQuality.js.
 *
 * Le chiavi delle interviste sono di una lettera perche' una ricerca puo' averne migliaia.
 * Nessuna query e nessun salvataggio: riceve tutto da FieldQualityController.
 */
class QualityPageService
{
    // Oltre questo numero le risposte aperte appesantirebbero troppo la pagina
    const OPEN_ROWS = 1500;

    const REASONS = [
        'blacklist'             => 'È nella blacklist',
        'too_short'             => 'Troppo corta',
        'contains_url'          => 'Contiene un link',
        'excess_repeats'        => 'Caratteri ripetuti',
        'random_alphanumeric'   => 'Lettere e numeri a caso',
        'illegal_sequence'      => 'Tasti premuti in sequenza',
        'suspicious_consonants' => 'Parole senza senso',
    ];

    /**
     * @param array              $interviews  interviste con voto, stato e somme delle aperte
     * @param array              $open        risposte aperte gia' classificate
     * @param array              $questionMap id domanda => ['code', 'text']
     * @param array|\ArrayAccess $users       righe di t_user_info indicizzate per user_id
     * @param array|\ArrayAccess $flags       segnalazioni Bad Quality attive indicizzate per iid
     * @param array              $standing    uid => situazione dell'utente (UserStandingService)
     */
    public function payload(array $interviews, array $open, array $questionMap, $users, $flags, array $standing = []): array
    {
        return [
            'rules'      => self::rules(),
            'questions'  => (object) $this->gridQuestions($interviews, $questionMap),
            'interviews' => array_map(function ($iv) use ($users, $flags, $standing) {
                return $this->interview($iv, $users[$iv['uid']] ?? null, $flags[$iv['iid']] ?? null, $standing[$iv['uid']] ?? null);
            }, array_values($interviews)),
            'open'       => $this->openRows($open),
            'openTotal'  => count($open),
        ];
    }

    private function interview(array $iv, $user, $flag, ?array $standing): array
    {
        $grid = $iv['grid'] ?? null;

        return [
            'i'  => (string) $iv['iid'],
            'u'  => (string) $iv['uid'],
            'n'  => $user ? trim(($user->first_name ?? '') . ' ' . ($user->second_name ?? '')) : '',
            'e'  => $user->email ?? '',
            // Senza scheda utente non ci sono premi da revocare: la segnalazione fallirebbe
            'r'  => $user ? 1 : 0,
            'p'  => $iv['panel'] ?: 'N/D',
            's'  => $iv['score'],
            't'  => $iv['tier'],
            'l'  => array_map(function ($loss) {
                return [$loss['area'], $loss['points'], $loss['text']];
            }, $iv['losses']),
            'c'  => array_keys(array_filter($iv['checks'])),
            'd'  => (int) $iv['loiSec'],
            'x'  => isset($iv['speed']) ? (int) round($iv['speed']['expected']) : null,
            'q'  => (int) $iv['questionsAnswered'],
            // Uguali, valutate, coppie [domanda, risposta data a tutte le righe]
            'g'  => $grid ? [$grid['same'], $grid['counted'], array_map(null, array_keys($grid['answers']), array_values($grid['answers']))] : null,
            'h'  => $standing,
            'o'  => [(int) $iv['open_suspicious'], (int) $iv['open_total']],
            'w'  => $iv['endedAt'] ?? null,
            'b'  => (int) $iv['status'] === 10 ? 1 : 0,
            'by' => $flag->flagged_by ?? null,
        ];
    }

    /** Le regole del voto, per spiegarle nella pagina senza riscriverle a mano. */
    private static function rules(): array
    {
        return [
            'speed'       => InterviewScoreService::SPEED_CURVE,
            'grid'        => InterviewScoreService::GRID_CURVE,
            'open'        => InterviewScoreService::OPEN_CURVE,
            'openSingle'  => InterviewScoreService::OPEN_SINGLE_POINTS,
            'short'       => [InterviewScoreService::SHORT_SECONDS, InterviewScoreService::SHORT_SURVEY, InterviewScoreService::SHORT_POINTS],
            'regular'     => InterviewScoreService::REGULAR_MIN,
            'check'       => InterviewScoreService::CHECK_MIN,
        ];
    }

    /** Testo e colonne delle sole griglie compilate con una risposta sola da qualcuno. */
    private function gridQuestions(array $interviews, array $questionMap): array
    {
        $questions = [];
        foreach ($interviews as $iv) {
            foreach (array_keys($iv['grid']['answers'] ?? []) as $id) {
                if (!isset($questions[$id])) {
                    $q              = $questionMap[$id] ?? [];
                    $questions[$id] = [
                        'c' => $q['code'] ?? (string) $id,
                        't' => SimilarityReportService::plain($q['text'] ?? ''),
                        'o' => array_map([SimilarityReportService::class, 'plain'], array_values((array) ($q['cols'] ?? []))),
                        'r' => count((array) ($q['rows'] ?? [])),
                    ];
                }
            }
        }

        return $questions;
    }

    /** Prima le sospette, poi per intervista; oltre il limite si perdono solo quelle in fondo. */
    private function openRows(array $open): array
    {
        usort($open, function ($a, $b) {
            return [empty($a['isFake']), (int) $a['iid']] <=> [empty($b['isFake']), (int) $b['iid']];
        });

        return array_map(function ($row) {
            return [
                'i' => (string) $row['iid'],
                'q' => $row['codice'],
                't' => SimilarityReportService::plain($row['tooltip']),
                'a' => (string) $row['openResponse'],
                'f' => empty($row['isFake']) ? 0 : 1,
                'w' => self::REASONS[$row['reason'] ?? ''] ?? '',
            ];
        }, array_slice($open, 0, self::OPEN_ROWS));
    }

    /** "28/12/2026 17:22:02 CET" => "2026-12-28 17:22"; se manca la fine usa l'inizio, altrimenti null. */
    public static function endedAt(?string $end, ?string $start): ?string
    {
        foreach ([$end, $start] as $value) {
            if (preg_match('~^(\d{2})/(\d{2})/(\d{4}) (\d{2}:\d{2})~', trim((string) $value), $m)) {
                return "{$m[3]}-{$m[2]}-{$m[1]} {$m[4]}";
            }
        }

        return null;
    }
}
