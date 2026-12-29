{{-- Riga di "Controllo Quote": $quota, $totaleContatti, $isTotal, $position (ritardo dell'animazione) --}}
@php
    $totale = (int) $quota->totale;
    $entrate = (int) $quota->entrate;
    $missing = max(0, (int) $quota->missing);
    $quotaPct = $totale > 0 ? round($entrate / $totale * 100, 1) : 0;
    $quotaIr = $totaleContatti > 0 ? round($entrate / $totaleContatti * 100, 1) : 0;
@endphp
<div class="cq-row {{ $isTotal ? 'cq-total' : 'cq-item' }} {{ $missing === 0 ? 'is-done' : '' }}" role="row" style="--i: {{ $position }}">
    <div class="cq-name" role="cell">
        <div class="cq-label">
            <span data-bs-toggle="tooltip" data-bs-html="true" data-bs-custom-class="quota-tooltip"
                  title="{{ view('partials.field-quota-tooltip', ['info' => $quota->quota_info] + compact('quota', 'fmtIt', 'entrate', 'totale', 'missing', 'quotaPct', 'quotaIr'))->render() }}">
                {{ $quota->quota }}<span class="quota-name-help"><i class="fa-solid fa-circle-info"></i></span>
            </span>
        </div>
        <div class="cq-progress">
            <div class="cq-track"><div class="cq-fill" style="width: {{ min(100, $quotaPct) }}%"></div></div>
            <span class="cq-pct">{{ $fmtIt($quotaPct, 1) }}%</span>
        </div>
    </div>
    <div class="cq-num" role="cell"><b data-fcount="{{ $entrate }}">{{ $fmtIt($entrate) }}</b><span> / {{ $fmtIt($totale) }}</span></div>
    <div class="cq-ir" role="cell">{{ $fmtIt($quotaIr, 1) }}%</div>
    <div class="cq-missing" role="cell">
        @if($missing > 0)
            <span class="cq-pill">{{ $fmtIt($missing) }}</span>
        @else
            <span class="cq-pill is-ok"><i class="fas fa-check"></i>0</span>
        @endif
    </div>
</div>
