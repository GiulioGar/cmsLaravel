<?php

namespace App\Services\CintExchange;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Lettura delle opportunita' salvate dal webhook (cint_exchange_surveys): filtri, ordinamento,
 * paginazione e indicatori di riepilogo. Sola lettura: nessuna chiamata API, nessuna scrittura.
 */
class OpportunityBrowser
{
    const PER_PAGE_OPTIONS = [25, 50, 100];
    const PER_PAGE_DEFAULT = 50;

    /** Tetto di sicurezza per "seleziona tutti i risultati filtrati". */
    const MAX_SELECTION = 5000;

    /** Ordinamenti: etichetta + direzione predefinita (le intestazioni della tabella la invertono). */
    const SORTS = [
        'rpi'        => 'Compenso (RPI)',
        'loi'        => 'Durata (LOI)',
        'ir'         => 'Incidenza dichiarata',
        'conversion' => 'Conversione Cint',
        'rpc'        => 'RPC (ricavo per click)',
        'remaining'  => 'Disponibilità',
        'id'         => 'Survey ID',
    ];
    const DEFAULT_DIRECTIONS = [
        'rpi' => 'desc', 'loi' => 'asc', 'ir' => 'desc', 'conversion' => 'desc', 'rpc' => 'desc', 'remaining' => 'desc', 'id' => 'desc',
    ];

    const STATES = [
        'attivi' => 'Attivi',
        'chiusi' => 'Chiusi',
        'tutti'  => 'Tutti',
    ];

    const VIEWS = ['tabella', 'schede'];

    /** Colonne della lista: il JSON serve per target, conversione e disponibilita'. */
    const LIST_COLUMNS = [
        'survey_id', 'survey_name', 'account_name', 'is_live', 'message_reason', 'revenue_per_interview',
        'currency_code', 'bid_length_of_interview', 'bid_incidence', 'total_remaining', 'data', 'updated_at',
    ];

    /**
     * Campi numerici senza colonna dedicata, letti dal JSON salvato dal feed.
     * NULLIF: un valore null nel JSON diventerebbe 0 con il solo CAST (e non finirebbe in fondo);
     * uno 0 reale resta 0 e viene distinto da "non disponibile".
     */
    const CONVERSION_SQL = "CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(`data`, '$.conversion')), 'null') AS DECIMAL(12,6))";
    const RPC_SQL = "CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(`data`, '$.revenue_per_click')), 'null') AS DECIMAL(14,6))";

    /** @var string|null */
    private $connection;

    public function __construct(string $connection = null)
    {
        $this->connection = $connection;
    }

    /** Filtri normalizzati (valori fuori dominio scartati). */
    public function filters(array $input): array
    {
        $q = isset($input['q']) && is_scalar($input['q']) ? trim((string) $input['q']) : '';
        $state = isset($input['stato']) && isset(self::STATES[$input['stato']]) ? $input['stato'] : 'attivi';
        $sort = isset($input['ordina']) && isset(self::SORTS[$input['ordina']]) ? $input['ordina'] : 'rpi';
        $dir = isset($input['dir']) && in_array($input['dir'], ['asc', 'desc'], true) ? $input['dir'] : self::DEFAULT_DIRECTIONS[$sort];
        $perPage = (int) ($input['per_pagina'] ?? 0);

        return [
            'q'          => mb_substr($q, 0, 100),
            'cliente'    => isset($input['cliente']) && is_scalar($input['cliente']) ? mb_substr(trim((string) $input['cliente']), 0, 255) : '',
            'stato'      => $state,
            'rpi_min'    => $this->positive($input['rpi_min'] ?? null),
            'loi_max'    => $this->positive($input['loi_max'] ?? null),
            'ir_min'     => $this->positive($input['ir_min'] ?? null),
            'conv_min'   => $this->positive($input['conv_min'] ?? null),   // in percentuale (5 = 5%)
            'rem_min'    => $this->positive($input['rem_min'] ?? null),
            'rpc_min'    => $this->positive($input['rpc_min'] ?? null),
            'ordina'     => $sort,
            'dir'        => $dir,
            'per_pagina' => in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : self::PER_PAGE_DEFAULT,
            'vista'      => isset($input['vista']) && in_array($input['vista'], self::VIEWS, true) ? $input['vista'] : 'tabella',
            'page'       => max(1, (int) ($input['page'] ?? 1)),
        ];
    }

    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = $this->filtered($filters);
        $perPage = $filters['per_pagina'];
        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($filters['page'], $lastPage);

        $this->applySort($query, $filters['ordina'], $filters['dir']);
        $rows = $query->select(self::LIST_COLUMNS)
            ->forPage($page, $perPage)
            ->get();

        return new LengthAwarePaginator($rows, $total, $perPage, $page);
    }

    /**
     * ID di tutti i risultati filtrati (selezione su piu' pagine), stesso ordine della lista.
     *
     * @return array ids, total, truncated
     */
    public function ids(array $filters): array
    {
        $query = $this->filtered($filters);
        $total = (clone $query)->count();
        $this->applySort($query, $filters['ordina'], $filters['dir']);
        $ids = $query->limit(self::MAX_SELECTION)->pluck('survey_id')->map(function ($id) {
            return (int) $id;
        })->all();

        return ['ids' => $ids, 'total' => $total, 'truncated' => $total > count($ids)];
    }

    /** Indicatori in testata, calcolati sui soli sondaggi attivi (ultimo aggiornamento: su tutti). */
    public function kpis(): array
    {
        $live = $this->table()->where('is_live', 1)
            ->selectRaw('COUNT(*) AS n, AVG(revenue_per_interview) AS rpi, AVG(bid_length_of_interview) AS loi')
            ->first();
        $all = $this->table()->selectRaw('COUNT(*) AS n, MAX(updated_at) AS last_update')->first();
        $currency = $this->table()->where('is_live', 1)->whereNotNull('currency_code')
            ->groupBy('currency_code')->orderByRaw('COUNT(*) DESC')->value('currency_code');

        return [
            'live'        => (int) ($live->n ?? 0),
            'total'       => (int) ($all->n ?? 0),
            'avg_rpi'     => isset($live->rpi) ? (float) $live->rpi : null,
            'avg_loi'     => isset($live->loi) ? (float) $live->loi : null,
            'currency'    => $currency ?: null,
            'last_update' => $all->last_update ?? null,
        ];
    }

    /** Committenti presenti (per il filtro cliente). */
    public function clients(): array
    {
        return $this->table()->whereNotNull('account_name')
            ->distinct()->orderBy('account_name')->pluck('account_name')->all();
    }

    public function find(int $surveyId)
    {
        return $this->table()->where('survey_id', $surveyId)->first();
    }

    private function filtered(array $f)
    {
        $query = $this->table();

        if ($f['stato'] === 'attivi') {
            $query->where('is_live', 1);
        } elseif ($f['stato'] === 'chiusi') {
            $query->where('is_live', 0);
        }

        if ($f['q'] !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f['q']) . '%';
            $query->where(function ($w) use ($f, $like) {
                if (ctype_digit($f['q'])) {
                    $w->where('survey_id', (int) $f['q']);
                }
                $w->orWhere('survey_name', 'like', $like)->orWhere('account_name', 'like', $like);
            });
        }

        if ($f['cliente'] !== '') {
            $query->where('account_name', $f['cliente']);
        }
        if ($f['rpi_min'] !== null) {
            $query->where('revenue_per_interview', '>=', $f['rpi_min']);
        }
        if ($f['loi_max'] !== null) {
            $query->where('bid_length_of_interview', '<=', $f['loi_max']);
        }
        if ($f['ir_min'] !== null) {
            $query->where('bid_incidence', '>=', $f['ir_min']);
        }
        if ($f['conv_min'] !== null) {
            // il feed invia la conversione come frazione (0.39 = 39%)
            $query->whereRaw(self::CONVERSION_SQL . ' >= ?', [$f['conv_min'] / 100]);
        }
        if ($f['rem_min'] !== null) {
            $query->where('total_remaining', '>=', $f['rem_min']);
        }
        if ($f['rpc_min'] !== null) {
            $query->whereRaw(self::RPC_SQL . ' >= ?', [$f['rpc_min']]);
        }

        return $query;
    }

    private function applySort($query, string $sort, string $dir)
    {
        $columns = [
            'rpi'       => 'revenue_per_interview',
            'loi'       => 'bid_length_of_interview',
            'ir'        => 'bid_incidence',
            'remaining' => 'total_remaining',
        ];
        $direction = $dir === 'asc' ? 'ASC' : 'DESC';

        // valori mancanti sempre in fondo, poi survey_id per un ordine stabile tra le pagine
        $jsonSorts = ['conversion' => self::CONVERSION_SQL, 'rpc' => self::RPC_SQL];
        if (isset($jsonSorts[$sort])) {
            $query->orderByRaw($jsonSorts[$sort] . ' IS NULL')->orderByRaw($jsonSorts[$sort] . ' ' . $direction);
        } elseif (isset($columns[$sort])) {
            $query->orderByRaw($columns[$sort] . ' IS NULL')->orderBy($columns[$sort], $direction);
        } else {
            $query->orderBy('survey_id', $direction);

            return;
        }
        $query->orderByDesc('survey_id');
    }

    private function positive($value)
    {
        if (!is_scalar($value)) {
            return null;
        }
        $value = str_replace(',', '.', trim((string) $value));

        return is_numeric($value) && (float) $value >= 0 ? (float) $value : null;
    }

    private function table()
    {
        return DB::connection($this->connection)->table(OpportunityStore::TABLE);
    }
}
