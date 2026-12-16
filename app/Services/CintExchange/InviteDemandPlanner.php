<?php

namespace App\Services\CintExchange;

/**
 * Fabbisogno di inviti per le opportunita' Cint: quantita' teorica e consigliata per la nuova tranche,
 * con stime di clic, complete, ricavi e costo incentivi. STIME, non risultati garantiti.
 * Non assegna iscritti, non crea campioni o inviti: solo lettura.
 *
 * Catena: invito -> clic (click_rate, storico Millebytes) -> superamento del prescreener Cint
 * (prescreener_pass_rate) = ingresso nel questionario del cliente -> complete (conversione globale Cint,
 * che riguarda gli INGRESSI, non gli inviti).
 *   completes : fabbisogno = disponibilita' / (clic x prescreener x conversione)
 *   prescreens: fabbisogno = disponibilita' / (clic x prescreener)   (la disponibilita' conta gli ingressi)
 *
 * Disponibilita': solo quella a livello di survey (total_remaining, limitata dalla quota Total), mai
 * la somma di sottoquote sovrapposte; le sottoquote restano al motore di distribuzione.
 *
 * Storico Cint (conversione):
 *  measured    conversione > 0 con almeno min_reliable_entrants ingressi -> fabbisogno calcolato
 *  unreliable  ingressi presenti ma sotto la soglia -> campione esplorativo
 *  no_entrants nessun ingresso documentato -> campione esplorativo
 *  missing     conversione assente o non valida -> campione esplorativo
 *  zero        ingressi >= soglia e conversione 0 (o nessuna complete) -> scarsamente produttivo, 0 inviti
 *
 * Inviti precedenti alla stessa survey (ipotesi prudenziale in assenza di esiti):
 *  - confermati da meno di pending_window_hours senza esito e prenotazioni attive = ancora produttivi al
 *    100% della resa attesa: la loro resa si sottrae alla disponibilita';
 *  - confermati prima della finestra: gia' riflessi nella disponibilita' aggiornata dal Feed;
 *  - nessuna nuova tranche se l'ultima e' stata inviata da meno di tranche_interval_hours o se c'e'
 *    un campione aperto (prenotazioni attive) sulla stessa survey.
 */
class InviteDemandPlanner
{
    const PLAN = 'plan';
    const EXPLORATORY = 'exploratory';
    const LOW_PRODUCTIVITY = 'low_productivity';
    const WAITING = 'waiting';
    const EXCLUDED = 'excluded';

    /** @var array */
    private $p;
    /** @var SurveyMatcher */
    private $matcher;
    /** @var IncentiveCalculator */
    private $incentives;
    /** @var InviteHistoryLoader */
    private $history;

    public function __construct(array $params = null, SurveyMatcher $matcher = null, IncentiveCalculator $incentives = null, InviteHistoryLoader $history = null)
    {
        $p = $params !== null ? $params : (array) config('cint_exchange.demand', []);
        $this->p = [
            // tassi mai nulli: niente divisioni per zero
            'click_rate'             => self::positiveRate($p['click_rate'] ?? null, 0.075),
            'prescreener_pass_rate'  => self::positiveRate($p['prescreener_pass_rate'] ?? null, 0.80),
            'first_tranche_share'    => self::rate($p['first_tranche_share'] ?? 0.50),
            'next_tranche_share'     => self::rate($p['next_tranche_share'] ?? 1.00),
            'max_invites_per_survey' => max(0, (int) ($p['max_invites_per_survey'] ?? 1000)),
            'exploratory_invites'    => max(0, (int) ($p['exploratory_invites'] ?? 50)),
            'tranche_interval_hours' => max(0, (int) ($p['tranche_interval_hours'] ?? 4)),
            'min_reliable_entrants'  => max(1, (int) ($p['min_reliable_entrants'] ?? 20)),
            'pending_window_hours'   => max(0, (int) ($p['pending_window_hours'] ?? 24)),
        ];
        $this->matcher = $matcher ?: new SurveyMatcher();
        $this->incentives = $incentives ?: new IncentiveCalculator();
        $this->history = $history ?: new InviteHistoryLoader();
    }

    public function params(): array
    {
        return $this->p;
    }

    /**
     * Fabbisogno di piu' opportunita' con UNA lettura dello storico inviti.
     *
     * @param iterable $surveys JSON del Feed (array) per ogni opportunita'
     * @return array surveys[], totals, history_available, params
     */
    public function plan($surveys, int $now = null): array
    {
        $now = $now ?? time();
        $list = [];
        foreach ($surveys as $data) {
            if (is_array($data) && isset($data['survey_id'])) {
                $list[(int) $data['survey_id']] = $data;
            }
        }
        $stats = $this->history->surveyStats(array_keys($list), $this->p['pending_window_hours'], $now);

        $rows = [];
        foreach ($list as $surveyId => $data) {
            $rows[] = $this->planSurvey($data, $stats === null ? [] : ($stats[$surveyId] ?? []), $now);
        }

        return [
            'surveys'           => $rows,
            'totals'            => $this->totals($rows),
            'history_available' => $stats !== null,
            'params'            => $this->p,
        ];
    }

    /**
     * Fabbisogno di una opportunita' (nessuna query).
     *
     * @param array $stats statistiche inviti della survey (InviteHistoryLoader::surveyStats), [] se nessuna
     */
    public function planSurvey(array $data, array $stats, int $now): array
    {
        $calc = ($data['survey_quota_calc_type'] ?? null) === 'prescreens' ? 'prescreens' : 'completes';
        $remaining = $this->remaining($data);
        $conversion = self::fraction($data['conversion'] ?? null);
        $entrants = isset($data['total_client_entrants']) && is_numeric($data['total_client_entrants']) ? (int) $data['total_client_entrants'] : null;
        $completes = isset($data['overall_completes']) && is_numeric($data['overall_completes']) ? (int) $data['overall_completes'] : null;
        $incentive = $this->incentives->forOpportunity($data);
        $history = $this->historyClass($conversion, $entrants, $completes);

        $row = [
            'survey_id'      => (int) ($data['survey_id'] ?? 0),
            'status'         => null,
            'calc_type'      => $calc,
            'remaining'      => $remaining,
            'conversion'     => $conversion,
            'entrants'       => $entrants,
            'history'        => $history,
            'theoretical'    => null,
            'pending'        => (int) ($stats['pending_recent'] ?? 0) + (int) ($stats['reserved_active'] ?? 0),
            'pending_yield'  => null,
            'residual'       => null,
            'recommended'    => 0,
            'first_tranche'  => (int) ($stats['sent_total'] ?? 0) === 0 && (int) ($stats['reserved_active'] ?? 0) === 0,
            'limits'         => [],
            'bytes'          => $incentive['bytes'],
            'rpi_eur'        => $incentive['rpi_eur'],
            'cost_eur'       => $incentive['cost_eur'],
            'estimate'       => null,
        ];

        // esclusioni dei servizi esistenti
        $reasons = [];
        if (empty($data['is_live'])) {
            $reasons[] = $this->limit('closed', 'Opportunità chiusa.');
        }
        if ($remaining === null || $remaining <= 0) {
            $reasons[] = $this->limit('no_availability', 'Nessuna disponibilità residua.');
        }
        $analysis = $this->matcher->analyze($data);
        if (!$analysis['sampleable']) {
            $reasons[] = $this->limit('not_sampleable', 'Non campionabile in automatico: ' . implode(' ', array_slice($analysis['blockers'], 0, 2)));
        }
        if (!$incentive['eligible']) {
            $reasons[] = $this->limit('not_economic', $incentive['message'] ?: 'Economicamente non idonea.');
        }
        if ($reasons) {
            $row['status'] = self::EXCLUDED;
            $row['limits'] = $reasons;

            return $row;
        }

        if ($history === 'zero') {
            $row['status'] = self::LOW_PRODUCTIVITY;
            $row['limits'][] = $this->limit('low_productivity', number_format($entrants, 0, ',', '.') . ' ingressi documentati e nessuna complete: opportunità scarsamente produttiva.');
            $row['estimate'] = $this->estimate(0, $conversion, $incentive);

            return $row;
        }

        // resa attesa per invito, nell'unita' della disponibilita' (complete o ingressi)
        $entryRate = $this->p['click_rate'] * $this->p['prescreener_pass_rate'];
        // senza conversione affidabile anche i prescreen vanno in esplorazione: il ricavo arriva solo dalle complete
        $yield = $history === 'measured' ? ($calc === 'prescreens' ? $entryRate : $entryRate * $conversion) : null;
        $share = $row['first_tranche'] ? $this->p['first_tranche_share'] : $this->p['next_tranche_share'];

        if ($yield !== null && $yield > 0) {
            $row['theoretical'] = self::up($remaining / $yield);
            $row['pending_yield'] = round($row['pending'] * $yield, 2);
            $residual = max(0.0, $remaining - $row['pending'] * $yield);
            $row['residual'] = self::up($residual / $yield);
            $want = self::up($row['residual'] * $share);
            $row['status'] = self::PLAN;
        } else {
            // completes senza conversione affidabile: piccolo campione esplorativo, al netto degli inviti pendenti
            $row['status'] = self::EXPLORATORY;
            $row['limits'][] = $this->limit('exploratory', $this->historyMessage($history, $entrants) . ' Campione esplorativo di al massimo ' . $this->p['exploratory_invites'] . ' inviti.');
            $want = max(0, $this->p['exploratory_invites'] - $row['pending']);
        }

        if ($row['pending'] > 0) {
            $row['limits'][] = $this->limit('pending', number_format($row['pending'], 0, ',', '.') . ' inviti recenti o prenotati considerati ancora produttivi.');
        }
        if ($want > $this->p['max_invites_per_survey']) {
            $row['limits'][] = $this->limit('capped', 'Limitato a ' . number_format($this->p['max_invites_per_survey'], 0, ',', '.') . ' inviti per elaborazione (richiesti ' . number_format($want, 0, ',', '.') . ').');
            $want = $this->p['max_invites_per_survey'];
        }

        // attesa tra tranche: campione aperto o tranche troppo recente
        $last = $stats['last_sent'] ?? null;
        $waiting = null;
        if ((int) ($stats['reserved_active'] ?? 0) > 0) {
            $waiting = $this->limit('open_sample', 'Campione già aperto (preparato o esportato) su questa survey: attendere conferma o annullamento.');
        } elseif ($last !== null && $last > $now - $this->p['tranche_interval_hours'] * 3600) {
            $waiting = $this->limit('tranche_interval', 'Ultima tranche inviata da meno di ' . $this->p['tranche_interval_hours'] . ' ore.');
        }
        if ($waiting !== null) {
            $row['limits'][] = $waiting;
            $row['status'] = self::WAITING;
            $want = 0;
        }

        $row['recommended'] = $want;
        $row['estimate'] = $this->estimate($want, $conversion, $incentive);

        return $row;
    }

    /**
     * Ricavo residuo atteso per invito (EUR) di una riga di planSurvey(): solo per fabbisogni calcolati con
     * conversione misurata; 0 per esplorativi e altri stati (nessun rendimento inventato).
     */
    public function marginPerInvite(array $row): float
    {
        if ($row['status'] !== self::PLAN || $row['conversion'] === null || $row['rpi_eur'] === null || $row['cost_eur'] === null) {
            return 0.0;
        }

        return $this->p['click_rate'] * $this->p['prescreener_pass_rate'] * $row['conversion'] * ($row['rpi_eur'] - $row['cost_eur']);
    }

    /** Stime della riga per un numero diverso di inviti (es. quelli assegnati davvero). */
    public function estimateFor(array $row, int $invites): array
    {
        return $this->estimate($invites, $row['conversion'], ['rpi_eur' => $row['rpi_eur'], 'cost_eur' => $row['cost_eur']]);
    }

    /** Stime per $invites inviti: clic, ingressi, complete, ricavo lordo, costo incentivi, ricavo residuo (EUR). */
    private function estimate(int $invites, $conversion, array $incentive): array
    {
        $clicks = $invites * $this->p['click_rate'];
        $entries = $clicks * $this->p['prescreener_pass_rate'];
        $completes = $conversion !== null ? $entries * $conversion : null;
        $revenue = $completes !== null && $incentive['rpi_eur'] !== null ? $completes * $incentive['rpi_eur'] : null;
        $cost = $completes !== null && $incentive['cost_eur'] !== null ? $completes * $incentive['cost_eur'] : null;

        return [
            'invites'      => $invites,
            'clicks'       => round($clicks, 1),
            'entries'      => round($entries, 1),
            'completes'    => $completes !== null ? round($completes, 1) : null,
            'revenue_eur'  => $revenue !== null ? round($revenue, 2) : null,
            'incentive_eur' => $cost !== null ? round($cost, 2) : null,
            'margin_eur'   => $revenue !== null && $cost !== null ? round($revenue - $cost, 2) : null,
        ];
    }

    private function totals(array $rows): array
    {
        $t = ['surveys' => count($rows), 'by_status' => [], 'theoretical' => 0, 'recommended' => 0,
            'clicks' => 0.0, 'completes' => 0.0, 'revenue_eur' => 0.0, 'incentive_eur' => 0.0, 'margin_eur' => 0.0, 'completes_unknown' => 0];
        foreach ($rows as $r) {
            $t['by_status'][$r['status']] = ($t['by_status'][$r['status']] ?? 0) + 1;
            $t['theoretical'] += (int) $r['theoretical'];
            $t['recommended'] += $r['recommended'];
            if ($r['estimate']) {
                $t['clicks'] += $r['estimate']['clicks'];
                if ($r['estimate']['completes'] === null) {
                    $t['completes_unknown'] += $r['recommended'] > 0 ? 1 : 0;
                } else {
                    $t['completes'] += $r['estimate']['completes'];
                    $t['revenue_eur'] += (float) $r['estimate']['revenue_eur'];
                    $t['incentive_eur'] += (float) $r['estimate']['incentive_eur'];
                    $t['margin_eur'] += (float) $r['estimate']['margin_eur'];
                }
            }
        }
        foreach (['clicks', 'completes', 'revenue_eur', 'incentive_eur', 'margin_eur'] as $k) {
            $t[$k] = round($t[$k], 2);
        }

        return $t;
    }

    /** Disponibilita' a livello di survey: total_remaining, limitata dalla quota Total (nessuna somma di sottoquote). */
    private function remaining(array $data)
    {
        $values = [];
        if (isset($data['total_remaining']) && is_numeric($data['total_remaining'])) {
            $values[] = (int) $data['total_remaining'];
        }
        foreach ((array) ($data['survey_quotas'] ?? []) as $q) {
            if (is_array($q) && strcasecmp((string) ($q['survey_quota_type'] ?? ''), 'Total') === 0 && isset($q['number_of_respondents']) && is_numeric($q['number_of_respondents'])) {
                $values[] = (int) $q['number_of_respondents'];
            }
        }

        return $values ? min($values) : null;
    }

    private function historyClass($conversion, $entrants, $completes): string
    {
        if ($entrants !== null && $entrants >= $this->p['min_reliable_entrants'] && ($conversion === 0.0 || $completes === 0)) {
            return 'zero';
        }
        if ($conversion === null) {
            return 'missing';
        }
        if ($entrants === null || $entrants <= 0) {
            return 'no_entrants';
        }
        if ($entrants < $this->p['min_reliable_entrants'] || $conversion <= 0) {
            return 'unreliable';
        }

        return 'measured';
    }

    private function historyMessage(string $history, $entrants): string
    {
        switch ($history) {
            case 'missing':
                return 'Conversione Cint non disponibile.';
            case 'no_entrants':
                return 'Nessun ingresso documentato da Cint.';
            default:
                return 'Storico non affidabile (' . number_format((int) $entrants, 0, ',', '.') . ' ingressi, servono almeno ' . $this->p['min_reliable_entrants'] . ').';
        }
    }

    private function limit(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }

    /** Frazione 0-1 (null se mancante o non valida). */
    private static function fraction($value)
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        $f = (float) $value;

        return $f >= 0 && $f <= 1 ? $f : null;
    }

    /** Arrotondamento per eccesso che ignora gli errori di virgola mobile (2000.0000000000002 => 2000). */
    private static function up(float $value): int
    {
        return (int) ceil(round($value, 6));
    }

    private static function positiveRate($value, float $default): float
    {
        $f = is_numeric($value) ? (float) $value : 0.0;

        return $f > 0 && $f <= 1 ? $f : $default;
    }

    private static function rate($value): float
    {
        $f = is_numeric($value) ? (float) $value : 0.0;

        return max(0.0, min(1.0, $f));
    }
}
