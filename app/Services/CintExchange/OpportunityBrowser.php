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
    const PER_PAGE = 12;

    const SORTS = [
        'rpi'        => 'Compenso (RPI) più alto',
        'loi'        => 'Durata più breve',
        'conversion' => 'Conversione più alta',
        'remaining'  => 'Disponibilità più alta',
    ];

    const STATES = [
        'attivi' => 'Attivi',
        'chiusi' => 'Chiusi',
        'tutti'  => 'Tutti',
    ];

    /** Colonne della lista: il JSON serve per target, conversione e disponibilita' delle schede. */
    const LIST_COLUMNS = [
        'survey_id', 'survey_name', 'account_name', 'is_live', 'message_reason', 'revenue_per_interview',
        'currency_code', 'bid_length_of_interview', 'bid_incidence', 'total_remaining', 'data', 'updated_at',
    ];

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

        return [
            'q'       => mb_substr($q, 0, 100),
            'cliente' => isset($input['cliente']) && is_scalar($input['cliente']) ? mb_substr(trim((string) $input['cliente']), 0, 255) : '',
            'stato'   => $state,
            'rpi_min' => $this->positive($input['rpi_min'] ?? null),
            'loi_max' => $this->positive($input['loi_max'] ?? null),
            'ordina'  => $sort,
            'page'    => max(1, (int) ($input['page'] ?? 1)),
        ];
    }

    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = $this->filtered($filters);
        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($filters['page'], $lastPage);

        $this->applySort($query, $filters['ordina']);
        $rows = $query->select(self::LIST_COLUMNS)
            ->forPage($page, self::PER_PAGE)
            ->get();

        return new LengthAwarePaginator($rows, $total, self::PER_PAGE, $page);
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

        return $query;
    }

    private function applySort($query, string $sort)
    {
        // valori mancanti sempre in fondo, poi survey_id per un ordine stabile tra le pagine
        switch ($sort) {
            case 'loi':
                $query->orderByRaw('bid_length_of_interview IS NULL')->orderBy('bid_length_of_interview');
                break;
            case 'conversion':
                // la conversione non ha una colonna dedicata: si legge dal JSON salvato dal feed
                $expr = "CAST(JSON_UNQUOTE(JSON_EXTRACT(`data`, '$.conversion')) AS DECIMAL(12,6))";
                $query->orderByRaw($expr . ' IS NULL')->orderByRaw($expr . ' DESC');
                break;
            case 'remaining':
                $query->orderByRaw('total_remaining IS NULL')->orderByDesc('total_remaining');
                break;
            default:
                $query->orderByRaw('revenue_per_interview IS NULL')->orderByDesc('revenue_per_interview');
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
