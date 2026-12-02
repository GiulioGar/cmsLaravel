{{-- Tooltip colonna Panel (singolo e multi-panel, stesso stile). Solo div/span:
     il sanitizer di Bootstrap rimuove <table>. --}}
<div class="sv-cost-tooltip-content sv-panels-tooltip">
    <div class="sv-cost-tooltip-label">{{ $title }}</div>
    @if (count($names))
        <div class="sv-cost-tooltip-divider"></div>
        @foreach ($names as $n)
            <div class="sv-panels-tooltip-item">{{ $n }}</div>
        @endforeach
    @endif
</div>
