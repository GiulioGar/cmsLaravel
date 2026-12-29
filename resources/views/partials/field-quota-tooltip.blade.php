{{-- Tooltip di una riga di "Controllo Quote". Solo div/span/b con classi: Bootstrap toglie table e style --}}
<div class="qt-card">
    <div class="qt-head">
        <div class="qt-kicker">{{ !empty($info['answer']) ? 'Risposta' : 'Quota' }}</div>
        <div class="qt-answer">{{ $info['answer'] ?? $quota->quota }}</div>
    </div>
    @if(!empty($info['code']) || !empty($info['question']))
        <div class="qt-question">
            @if(!empty($info['code']))<div class="qt-code">{{ $info['code'] }}</div>@endif
            @if(!empty($info['question']) && $info['question'] !== ($info['code'] ?? ''))<div class="qt-text">{{ $info['question'] }}</div>@endif
        </div>
    @elseif(!empty($info['description']))
        <div class="qt-question"><div class="qt-text">{{ $info['description'] }}</div></div>
    @endif
    <div class="qt-metrics">
        <div class="qt-metric"><b>{{ $fmtIt($entrate) }} / {{ $fmtIt($totale) }}</b><span>Entrate</span></div>
        <div class="qt-metric is-done"><b>{{ $fmtIt($quotaPct, 1) }}%</b><span>Completato</span></div>
        <div class="qt-metric {{ $missing > 0 ? 'is-left' : 'is-done' }}"><b>{{ $fmtIt($missing) }}</b><span>Mancanti</span></div>
        <div class="qt-metric"><b>{{ $fmtIt($quotaIr, 1) }}%</b><span>IR</span></div>
    </div>
    <div class="qt-foot">Nome su Primis: {{ $quota->quota_raw }}</div>
</div>
