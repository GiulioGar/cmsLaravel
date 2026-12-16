{{-- Tabella opportunita' Cint: $cards (OpportunityPresenter::card), $page (LengthAwarePaginator), $filters --}}
@php
    $num = function ($v, $dec = 0) { return number_format((float) $v, $dec, ',', '.'); };
    $min = function ($v) use ($num) { return $num($v, floor($v) == $v ? 0 : 1) . ' min'; };
    $pct = function ($v) use ($num) { return $num($v, $v < 10 ? 1 : 0) . '%'; }; // stessa regola di schede e modale
    // dettaglio del calcolo nel tooltip: RPI in euro, percentuale, Bytes, costo e ricavo residuo
    $incentiveTitle = function (array $inc) use ($num) {
        if ($inc['bytes'] === null) {
            return $inc['message'];
        }
        $parts = [
            'RPI ' . $num($inc['rpi_eur'], 4) . ' €' . ($inc['currency'] !== 'EUR' ? ' (cambio ' . str_replace('.', ',', $inc['rate']) . ')' : ''),
            str_replace('.', ',', $inc['percent']) . '% = ' . $num($inc['bytes_raw'], 1) . ' Bytes → ' . $num($inc['bytes']) . ' Bytes',
            'costo ' . $num($inc['cost_eur'], 2) . ' €, ricavo residuo ' . $num($inc['margin_eur'], 2) . ' € per complete',
        ];

        return implode(' · ', $parts) . ($inc['message'] ? '. ' . $inc['message'] : '');
    };
    $sortable = function ($key, $label, $align = 'end') use ($filters) {
        $active = $filters['ordina'] === $key;
        $icon = !$active ? 'bi-arrow-down-up' : ($filters['dir'] === 'asc' ? 'bi-sort-up' : 'bi-sort-down');
        $aria = !$active ? 'none' : ($filters['dir'] === 'asc' ? 'ascending' : 'descending');

        return '<th scope="col" class="text-' . $align . ' cxo-th-sort' . ($active ? ' is-sorted' : '') . '" aria-sort="' . $aria . '">'
            . '<button type="button" data-cxo-sort="' . e($key) . '">' . e($label) . ' <i class="bi ' . $icon . '"></i></button></th>';
    };
@endphp

@if(!count($cards))
    <div class="cx-section">
        <div class="cx-empty">
            <div class="cx-empty-icon"><i class="bi bi-inbox"></i></div>
            @if($page->total() === 0 && $page->currentPage() === 1)
                <strong>Nessuna opportunità corrisponde ai filtri</strong>
                <p>Modifica la ricerca o azzera i filtri. I sondaggi arrivano dal Feed Cint e vengono aggiornati automaticamente dal webhook.</p>
            @else
                <strong>Pagina vuota</strong>
                <p>Torna alla prima pagina dei risultati.</p>
            @endif
        </div>
    </div>
@else
    <div class="cx-section cxo-table-wrap">
        <div class="table-responsive">
            <table class="table table-sm align-middle cxo-table mb-0">
                <thead>
                    <tr>
                        <th scope="col" class="cxo-col-check">
                            <input type="checkbox" class="form-check-input" data-cxo-select-page aria-label="Seleziona tutti i sondaggi della pagina">
                        </th>
                        {!! $sortable('id', 'Survey ID', 'start') !!}
                        <th scope="col">Committente</th>
                        <th scope="col">Nome sondaggio</th>
                        <th scope="col">Target</th>
                        {!! $sortable('rpi', 'RPI') !!}
                        {!! $sortable('rpc', 'RPC') !!}
                        <th scope="col" class="text-end" title="Bytes previsti per l'iscritto e ricavo residuo per complete dopo il costo dei Bytes">Incentivo</th>
                        {!! $sortable('loi', 'LOI') !!}
                        {!! $sortable('ir', 'Incidenza') !!}
                        {!! $sortable('conversion', 'Conversione') !!}
                        {!! $sortable('remaining', 'Disponibilità') !!}
                        <th scope="col" class="text-center">Stato</th>
                        <th scope="col" class="text-end"><span class="visually-hidden">Dettaglio</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($cards as $c)
                        @php $t = $c['target']; @endphp
                        <tr class="{{ $c['live'] ? '' : 'is-closed' }}" data-cxo-row="{{ $c['id'] }}">
                            <td class="cxo-col-check">
                                <input type="checkbox" class="form-check-input cxo-select" data-cxo-select="{{ $c['id'] }}" aria-label="Seleziona il sondaggio {{ $c['id'] }}">
                            </td>
                            <td class="cxo-col-id">{{ $c['id'] }}</td>
                            <td class="cxo-col-account">{{ $c['account'] ?: '–' }}</td>
                            <td class="cxo-col-name">{{ $c['name'] ?: '–' }}</td>
                            <td class="cxo-col-target">
                                <span>{{ $t['age'] ?: 'Tutte le età' }}</span>
                                <span>{{ $t['gender'] ?: 'Entrambi i sessi' }}</span>
                                @if($t['area'])<span>{{ $t['area'] }}</span>@endif
                                @if($t['others'] > 0)<span class="cxo-muted">+{{ $t['others'] }} {{ $t['others'] === 1 ? 'criterio' : 'criteri' }}</span>@endif
                            </td>
                            <td class="text-end cxo-num cxo-col-rpi">
                                @if($c['rpi'] !== null)<strong>{{ $num($c['rpi'], 2) }}</strong> <small>{{ $c['currency'] }}</small>@else – @endif
                            </td>
                            <td class="text-end cxo-num cxo-col-rpc" title="Revenue Per Click: RPI × complete / ingressi (campo revenue_per_click del feed)">
                                @if($c['rpc'] !== null){{ $num($c['rpc'], 3) }} <small>{{ $c['currency'] }}</small>@else<span class="cxo-na">n.d.</span>@endif
                            </td>
                            @php $inc = $c['incentive']; @endphp
                            <td class="text-end cxo-num cxo-col-bytes" title="{{ $incentiveTitle($inc) }}">
                                @if($inc['bytes'] === null)
                                    <span class="cxo-na">n.d.</span>
                                @elseif($inc['eligible'])
                                    <strong>{{ $num($inc['bytes']) }}</strong> <small class="cxo-unit">B</small>
                                    <small class="cxo-margin">residuo {{ $num($inc['margin_eur'], 2) }} €</small>
                                @else
                                    <span class="cxo-bytes-low">{{ $num($inc['bytes']) }} B</span>
                                    <small class="cxo-econ-ko">non idonea</small>
                                @endif
                            </td>
                            <td class="text-end cxo-num" @if($c['loi_median'] !== null) title="Mediana reale: {{ $min($c['loi_median']) }}" @endif>
                                {{ $c['loi_bid'] !== null ? $min($c['loi_bid']) : '–' }}
                            </td>
                            <td class="text-end cxo-num" title="Incidenza dichiarata dal committente">{{ $c['ir_bid'] !== null ? $num($c['ir_bid'], 0) . '%' : '–' }}</td>
                            <td class="text-end cxo-num" title="Conversione globale misurata da Cint">{{ $c['conversion'] !== null ? $pct($c['conversion']) : '–' }}</td>
                            <td class="text-end cxo-num">
                                {{ $c['remaining'] !== null ? $num($c['remaining']) : '–' }}
                                <small class="cxo-calc cxo-calc--{{ $c['calc_type'] ?: 'na' }}"
                                       title="{{ $c['calc_type'] === 'prescreens' ? 'Conta gli ingressi nel questionario del cliente, non le complete' : ($c['calc_type'] === 'completes' ? 'Complete ancora disponibili' : 'Unità non indicata dal feed') }}">{{ $c['calc_label'] ?: 'n.d.' }}</small>
                            </td>
                            <td class="text-center">
                                @if($c['live'])
                                    <span class="cx-pill cx-pill--ok cxo-pill-xs">Attivo</span>
                                @else
                                    <span class="cx-pill cx-pill--muted cxo-pill-xs">Chiuso</span>
                                @endif
                            </td>
                            <td class="text-end">
                                <button type="button" class="cxo-btn-icon" data-cxo-detail="{{ $c['id'] }}" data-cxo-account="{{ $c['account'] }}"
                                        title="Dettagli e campione" aria-label="Dettagli e campione del sondaggio {{ $c['id'] }}">
                                    <i class="bi bi-layout-text-sidebar-reverse"></i>
                                </button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    @include('partials.cint-opportunity-pager', ['page' => $page])
@endif
