{{-- Dettaglio aggregato per sondaggio: $d (CintSampleBatchService::detail). Nessun UID. --}}
@php
    $num = function ($v, $dec = 0) { return number_format((float) $v, $dec, ',', '.'); };
    $b = $d['batch'];
@endphp
<div class="cxb-detail">
    <div class="cxs-params">
        <span class="cxs-params-title">Campione #{{ $b['id'] }}</span>
        <span>Intervallo {{ $b['interval_hours'] }} h</span>
        <span>Max {{ $b['max_invites_24h'] }} inviti Cint in 24 h</span>
        @if(!$b['open'] && $b['status'] !== 3)<span>Prenotazioni liberate: il numero per sondaggio non è più disponibile</span>@endif
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle cxo-table cxs-table mb-0">
            <thead>
                <tr>
                    <th scope="col">Sondaggio</th>
                    <th scope="col" class="text-end">Iscritti</th>
                    <th scope="col" class="text-end">RPI</th>
                    <th scope="col" class="text-end">Incentivo concordato</th>
                    <th scope="col" class="text-end">Conversione</th>
                    <th scope="col" class="text-end">Complete stimate</th>
                    <th scope="col" class="text-end">Residuo stimato</th>
                </tr>
            </thead>
            <tbody>
                @foreach($d['surveys'] as $s)
                    <tr>
                        <td class="cxs-survey">
                            <strong>{{ $s['survey_id'] }}</strong>
                            <small>{{ $s['account'] ?: '–' }}{{ $s['name'] ? ' · ' . $s['name'] : '' }}{{ $s['live'] === false ? ' · chiusa' : '' }}</small>
                        </td>
                        <td class="text-end cxo-num">{{ $num($s['invites']) }}</td>
                        <td class="text-end cxo-num">{{ $num($s['rpi'], 2) }} <small>{{ $s['currency'] }}</small></td>
                        <td class="text-end cxo-num" title="{{ str_replace('.', ',', rtrim(rtrim($s['percent'], '0'), '.')) }}% dell'RPI al cambio {{ str_replace('.', ',', rtrim(rtrim($s['rate'], '0'), '.')) }}">{{ $num($s['bytes']) }} Bytes</td>
                        <td class="text-end cxo-num">{{ $s['conversion'] !== null ? $num($s['conversion'] * 100, 1) . '%' : 'n.d.' }}</td>
                        <td class="text-end cxo-num">{{ $s['completes'] !== null ? $num($s['completes'], 1) : '–' }}</td>
                        <td class="text-end cxo-num">{{ $s['margin'] !== null ? $num($s['margin'], 2) . ' €' : '–' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
