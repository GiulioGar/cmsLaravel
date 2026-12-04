{{-- Niente tag <table>/<tr>/<td>: il sanitizer HTML di default di Bootstrap
     per i tooltip (data-bs-html="true") non li ammette e li rimuove in
     silenzio - vedi memoria feedback_bootstrap_tooltip_no_table_tags.
     Stessa griglia usata in FieldControl (field-panel-costs-tooltip.blade.php),
     qui con classi "sv-" dedicate alla pagina Ricerche.
     Valori con "~" = stimati: con un solo panel esterno si ricavano dalle
     complete esterne della ricerca (totale = CPI x complete, CPI = totale / complete). --}}
@php
    $fmt = function ($v) { return '€ ' . number_format($v, 2, ',', '.'); };
@endphp
<div class="sv-cost-tooltip-content">
    <div class="sv-cost-tooltip-label">Costi per panel</div>
    <div class="sv-cost-tooltip-divider"></div>
    <div class="sv-cost-tooltip-grid">
        <span class="sv-cost-tooltip-head">Panel</span>
        <span class="sv-cost-tooltip-head">CPI</span>
        <span class="sv-cost-tooltip-head">Totale</span>
        @foreach ($rows as $hc)
            <span class="sv-cost-tooltip-name">{{ $hc['label'] }}</span>
            <span class="sv-cost-tooltip-value">
                @if ($hc['cpi'] === null)
                    —
                @else
                    {{ !empty($hc['cpi_estimated']) ? '~ ' : '' }}{{ $fmt($hc['cpi']) }}
                @endif
            </span>
            <span class="sv-cost-tooltip-value">
                @if ($hc['value'] === null)
                    Da calcolare
                @else
                    {{ !empty($hc['value_estimated']) ? '~ ' : '' }}{{ $fmt($hc['value']) }}
                @endif
            </span>
        @endforeach
    </div>
    @if (!empty($hasEstimated) || collect($rows)->contains(function ($r) { return !empty($r['cpi_estimated']); }))
        <div class="sv-cost-tooltip-note">I valori con ~ sono stimati dalle {{ number_format($completeExt, 0, ',', '.') }} complete esterne della ricerca.</div>
    @endif
    @if($hasPartial)
        <div class="sv-cost-tooltip-note">Per alcuni panel è impostato solo il CPI: il totale non è calcolabile qui perché la ricerca usa più panel esterni o più paesi.</div>
    @endif
    @if (!empty($hasExternal))
        <div class="sv-cost-tooltip-note sv-cost-tooltip-note--info"><i class="fas fa-circle-info me-1"></i>I costi specifici di ogni panel sono consultabili all'interno della ricerca (Azioni rapide › Costi).</div>
    @endif
</div>
