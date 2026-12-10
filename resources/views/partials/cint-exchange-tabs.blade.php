{{-- Navigazione sottosezioni Cint Exchange: $sections (CintExchangeController::SECTIONS), $current --}}
<nav class="cx-tabs" aria-label="Sezioni Cint Exchange">
    @foreach($sections as $key => $s)
        @if($s['route'])
            <a class="cx-tab {{ $key === $current ? 'is-active' : '' }}" href="{{ route($s['route']) }}" @if($key === $current) aria-current="page" @endif>
                <i class="bi {{ $s['icon'] }}"></i> {{ $s['label'] }}
            </a>
        @else
            <span class="cx-tab is-disabled" aria-disabled="true" title="Sezione non ancora disponibile">
                <i class="bi {{ $s['icon'] }}"></i> {{ $s['label'] }}
                <small>Presto disponibile</small>
            </span>
        @endif
    @endforeach
</nav>
