<?php

namespace App\Services\CintExchange;

use Illuminate\Support\Facades\DB;

/**
 * Simulazione massiva dalla pagina Opportunita': carica le opportunita', chiama SampleDistributor e
 * restituisce SOLO riepiloghi e conteggi (nessun UID o dato anagrafico). Sola lettura.
 *
 *  auto      tutte le opportunita' attive, indipendentemente da filtri, pagine e selezione
 *  selezione solo gli ID indicati; quelli non trovati o non piu' attivi sono segnalati e ignorati
 */
class SimulationService
{
    const MODES = ['auto', 'selezione'];
    const MAX_SELECTION = OpportunityBrowser::MAX_SELECTION;

    const REASONS = [
        'few_eligible'    => 'Compatibili insufficienti nel panel',
        'taken_by_others' => 'Compatibili già assegnati a opportunità più redditizie',
        'quota_caps'      => 'Sottoquote al limite',
    ];

    const STATUS_LABELS = [
        InviteDemandPlanner::EXCLUDED         => 'Esclusa',
        InviteDemandPlanner::LOW_PRODUCTIVITY => 'Scarsamente produttiva',
        InviteDemandPlanner::WAITING          => 'In attesa tra tranche',
        InviteDemandPlanner::PLAN             => 'Fabbisogno già coperto',
        InviteDemandPlanner::EXPLORATORY      => 'Fabbisogno già coperto',
    ];

    /** @var SampleDistributor */
    private $distributor;

    public function __construct(SampleDistributor $distributor = null)
    {
        $this->distributor = $distributor ?: new SampleDistributor();
    }

    /**
     * @param array $ids survey_id (solo per la modalita' selezione)
     * @return array riepilogo per la modale; 'error' se non c'e' nulla da simulare
     */
    public function run(string $mode, array $ids = []): array
    {
        $computed = $this->compute($mode, $ids);

        return isset($computed['error']) ? $computed : $this->summary($computed);
    }

    /**
     * Calcolo completo, con le assegnazioni (uid => survey) che restano SOLO lato server
     * (usate da CintSampleBatchService per il salvataggio).
     *
     * @return array mode, out (SampleDistributor::simulate), surveys (JSON), names, unavailable, started; oppure error
     */
    public function compute(string $mode, array $ids = []): array
    {
        $started = microtime(true);
        $query = DB::table(OpportunityStore::TABLE)->select('survey_id', 'survey_name', 'account_name', 'is_live', 'data');
        $unavailable = [];
        if ($mode === 'selezione') {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            $query->whereIn('survey_id', $ids);
        } else {
            $query->where('is_live', 1);
        }

        $surveys = [];
        $names = [];
        $found = [];
        foreach ($query->cursor() as $row) {
            $id = (int) $row->survey_id;
            $found[$id] = true;
            if (!$row->is_live) {
                $unavailable[] = ['survey_id' => $id, 'reason' => 'Opportunità chiusa dal Feed.'];
                continue;
            }
            $data = json_decode((string) $row->data, true);
            if (!is_array($data)) {
                $unavailable[] = ['survey_id' => $id, 'reason' => 'Dati del Feed non leggibili.'];
                continue;
            }
            $surveys[$id] = $data;
            $names[$id] = ['name' => $row->survey_name, 'account' => $row->account_name];
        }
        if ($mode === 'selezione') {
            foreach ($ids as $id) {
                if (!isset($found[$id])) {
                    $unavailable[] = ['survey_id' => $id, 'reason' => 'Opportunità non più presente.'];
                }
            }
        }
        if (!$surveys) {
            return ['error' => $mode === 'selezione'
                ? 'Nessuna delle opportunità selezionate è ancora attiva.'
                : 'Nessuna opportunità attiva da simulare.', 'unavailable' => $unavailable];
        }

        $out = $this->distributor->simulate(array_values($surveys));

        return compact('mode', 'out', 'surveys', 'names', 'unavailable', 'started');
    }

    /**
     * Impronta del risultato rilevante: opportunita' con fabbisogno, assegnati e valore per invito, iscritti
     * assegnati e parametri. Se cambia tra simulazione e preparazione il campione non viene salvato.
     */
    public static function fingerprint(array $out): string
    {
        $surveys = [];
        foreach ($out['surveys'] as $r) {
            $surveys[$r['survey_id']] = [$r['recommended'], $r['assigned'], round($r['value_per_invite'], 4), $r['status']];
        }
        ksort($surveys);

        return sha1(json_encode([$surveys, $out['users']['assigned'], $out['params'] ?? null, $out['min_margin_per_1000'] ?? null,
            SurveyMatcher::defaultIntervalHours(), SurveyMatcher::defaultMaxInvites24h(), (new IncentiveSettings())->incentiveParams()]));
    }

    /** Riepilogo per la modale (nessun UID). */
    public function summary(array $computed): array
    {
        $mode = $computed['mode'];
        $out = $computed['out'];
        $names = $computed['names'];
        $unavailable = $computed['unavailable'];
        $started = $computed['started'];
        $t = $out['totals'];
        $rows = [];
        foreach ($out['surveys'] as $r) {
            $measured = !$r['indicative'];
            $reasons = [];
            foreach ($r['shortfall_reasons'] as $code) {
                $reasons[] = self::REASONS[$code] ?? $code;
            }
            $rows[] = $this->row($r['survey_id'], $names, [
                'outcome'     => $r['assigned'] > 0 ? 'used' : 'unused',
                'kind'        => $measured ? 'plan' : 'exploratory',
                'recommended' => $r['recommended'],
                'compatible'  => $r['eligible'],
                'achievable'  => $r['demand']['achievable'],
                'assigned'    => $r['assigned'],
                'per_1000'    => $measured ? round($r['value_per_invite'] * 1000, 2) : null,
                'completes'   => $measured ? $r['estimate']['completes'] : null,
                'margin'      => $measured ? $r['estimate']['margin_eur'] : null,
                'note'        => $reasons ? implode(' · ', $reasons) : null,
            ]);
        }
        foreach ($out['not_distributed'] as $x) {
            $rows[] = $this->row($x['survey_id'], $names, [
                'outcome' => 'excluded', 'kind' => 'plan', 'recommended' => $x['recommended'],
                'per_1000' => $x['value_per_1000'] ?? null, 'note' => $x['message'],
                'label'   => $x['reason'] === 'below_min_margin' ? 'Sotto soglia di rendimento' : 'Vincoli non verificabili',
            ]);
        }
        foreach ($out['plan_excluded'] as $x) {
            $rows[] = $this->row($x['survey_id'], $names, [
                'outcome' => 'excluded', 'kind' => 'none', 'recommended' => 0, 'note' => $x['message'],
                'label'   => self::STATUS_LABELS[$x['status']] ?? 'Esclusa',
            ]);
        }
        // utilizzate per ricavo residuo, poi esplorative, poi non utilizzate ed escluse
        $rank = ['used' => 0, 'unused' => 1, 'excluded' => 2];
        usort($rows, function ($a, $b) use ($rank) {
            if ($rank[$a['outcome']] !== $rank[$b['outcome']]) {
                return $rank[$a['outcome']] <=> $rank[$b['outcome']];
            }
            if (($a['kind'] === 'exploratory') !== ($b['kind'] === 'exploratory')) {
                return $a['kind'] === 'exploratory' ? 1 : -1;
            }

            return [$b['margin'] ?? -1, $b['assigned']] <=> [$a['margin'] ?? -1, $a['assigned']];
        });

        $exploratory = array_filter($out['surveys'], function ($r) { return $r['indicative'] && $r['assigned'] > 0; });

        return [
            'mode'        => $mode,
            'analyzed'    => count($names),
            'used'        => $t['used'],
            'candidates'  => $t['candidates'],
            'excluded'    => count($out['not_distributed']) + count($out['plan_excluded']),
            'unavailable' => $unavailable,
            'users'       => $out['users'],
            'measured'    => [
                'invites'       => $t['assigned'] - $t['assigned_exploratory'],
                'completes'     => $t['completes'],
                'revenue_eur'   => $t['revenue_eur'],
                'incentive_eur' => $t['incentive_eur'],
                'margin_eur'    => $t['margin_eur'],
                'per_1000'      => $t['margin_per_1000_measured'],
            ],
            'exploratory' => [
                'invites'   => $t['assigned_exploratory'],
                'surveys'   => count($exploratory),
                'completes' => $t['exploratory_completes_indicative'],
            ],
            'duplicates'  => $out['duplicates'],
            'fingerprint' => self::fingerprint($out),
            'ids'         => $mode === 'selezione' ? array_keys($names) : [],
            'can_prepare' => $out['users']['assigned'] > 0 && CintSampleBatchService::tablesExist(),
            'tables_ready' => CintSampleBatchService::tablesExist(),
            'rows'        => $rows,
            'params'      => $this->params($out),
            'history_available' => $out['history_available'],
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'memory_mb'   => round(memory_get_peak_usage(true) / 1048576, 1),
            'computed_at' => CintClock::display(time(), 'd/m/Y H:i:s'),
        ];
    }

    private function row(int $id, array $names, array $values): array
    {
        return $values + [
            'survey_id' => $id,
            'name'      => $names[$id]['name'] ?? null,
            'account'   => $names[$id]['account'] ?? null,
            'label'     => null,
            'compatible' => null, 'achievable' => null, 'assigned' => 0,
            'per_1000'  => null, 'completes' => null, 'margin' => null, 'note' => null,
        ];
    }

    /** Parametri effettivi, da mostrare in sola lettura. */
    private function params(array $out): array
    {
        $incentive = (new IncentiveSettings())->current();
        $p = $out['params'];

        return [
            'incentive_percent'  => $incentive['percent'],
            'usd_eur_rate'       => $incentive['usd_eur_rate'],
            'min_bytes'          => $incentive['min_bytes'],
            'max_bytes'          => $incentive['max_bytes'],
            'min_margin_per_1000' => $out['min_margin_per_1000'],
            'interval_hours'     => SurveyMatcher::defaultIntervalHours(),
            'max_invites_24h'    => SurveyMatcher::defaultMaxInvites24h(),
            'click_rate'         => $p['click_rate'],
            'prescreener_pass_rate' => $p['prescreener_pass_rate'],
            'first_tranche_share' => $p['first_tranche_share'],
            'next_tranche_share' => $p['next_tranche_share'],
            'max_invites_per_survey' => $p['max_invites_per_survey'],
            'exploratory_invites' => $p['exploratory_invites'],
        ];
    }
}
