{{-- Niente tag <table>/<tr>/<td>: il sanitizer HTML di default di Bootstrap
     per i tooltip (data-bs-html="true") non li ammette e li rimuove in
     silenzio - vedi memoria feedback_bootstrap_tooltip_no_table_tags.
     Stessa griglia usata in FieldControl (field-panel-costs-tooltip.blade.php),
     qui con classi "sv-" dedicate alla pagina Ricerche. --}}
<div class="sv-cost-tooltip-content">
    <div class="sv-cost-tooltip-label">Costi per panel</div>
    <div class="sv-cost-tooltip-divider"></div>
    <div class="sv-cost-tooltip-grid">
        <span class="sv-cost-tooltip-head">Panel</span>
        <span class="sv-cost-tooltip-head">CPI</span>
        <span class="sv-cost-tooltip-head">Totale</span>
        @foreach ($rows as $hc)
            <span class="sv-cost-tooltip-name">{{ $hc['label'] }}</span>
            <span class="sv-cost-tooltip-value">{{ $hc['cpi'] !== null ? '€ ' . number_format($hc['cpi'], 2, ',', '.') : '—' }}</span>
            <span class="sv-cost-tooltip-value">{{ $hc['value'] !== null ? '€ ' . number_format($hc['value'], 2, ',', '.') : 'Da calcolare' }}</span>
        @endforeach
    </div>
    @if($hasPartial)
        <div class="sv-cost-tooltip-note">Per alcuni panel è impostato solo il CPI: il totale si completerà quando sarà nota la stima dei completi.</div>
    @endif
</div>
