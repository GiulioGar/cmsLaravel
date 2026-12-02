{{-- Tooltip colonna Giorni. Solo div/span (niente <table>: il sanitizer di
     Bootstrap li rimuove). Stili: classi sv-cost-tooltip-* + sv-days-tooltip-*. --}}
<div class="sv-cost-tooltip-content sv-days-tooltip">
    <div class="sv-days-tooltip-title sv-days-tooltip-title--{{ $tone }}">{{ $title }}</div>
    <div class="sv-cost-tooltip-divider"></div>
    <div class="sv-days-tooltip-grid">
        @foreach ($rows as $r)
            <span class="sv-cost-tooltip-name">{{ $r[0] }}</span>
            <span class="sv-cost-tooltip-value">{{ $r[1] }}</span>
        @endforeach
    </div>
</div>
