{{-- Questionari Ciro: interviste considerate e interruttori "Escludi" ($kindCounts, $excluded). Aggiornato da panoramica.js --}}
@php
    $kindLabels = ['real' => 'Reali', 'synthetic' => 'Sintetiche', 'test' => 'Collaudi'];
    $kindIcons = ['real' => 'fas fa-user-check', 'synthetic' => 'fas fa-robot', 'test' => 'fas fa-flask'];
    $excludedNames = array_map(function ($kind) use ($kindLabels) {
        return mb_strtolower($kindLabels[$kind]);
    }, $excluded);

    if (!$excluded) {
        $kindsNote = 'Stai valutando tutte le interviste';
    } elseif (count($excluded) === 2) {
        $kindsNote = 'Stai valutando solo le interviste reali';
    } else {
        $kindsNote = 'Stai valutando tutte le interviste tranne: ' . implode(', ', $excludedNames);
    }
@endphp
<div class="pn-kinds {{ $excluded ? 'is-filtered' : '' }}" id="pnKinds">
    <div class="pn-kinds-info">
        <div class="pn-kinds-note" aria-live="polite">{{ $kindsNote }}</div>
        <div class="pn-kinds-list">
            @foreach($kindLabels as $kind => $label)
                <span class="pn-kind pn-kind--{{ $kind }} {{ in_array($kind, $excluded, true) ? 'is-off' : '' }}">
                    <i class="{{ $kindIcons[$kind] }}"></i>{{ $label }} <b>{{ number_format($kindCounts[$kind], 0, ',', '.') }}</b>
                </span>
            @endforeach
        </div>
    </div>
    <div class="pn-kinds-switches">
        @foreach(['synthetic', 'test'] as $kind)
            @php
                $isOff = in_array($kind, $excluded, true);
                $isEmpty = $kindCounts[$kind] === 0 && !$isOff;
            @endphp
            <button type="button" class="pn-switch" role="switch" data-pn-exclude="{{ $kind }}"
                    aria-checked="{{ $isOff ? 'true' : 'false' }}" {{ $isEmpty ? 'disabled' : '' }}
                    @if($isEmpty) title="Nessuna intervista di questo tipo" @endif>
                <span class="pn-switch-track" aria-hidden="true"></span>Escludi {{ mb_strtolower($kindLabels[$kind]) }}
            </button>
        @endforeach
    </div>
</div>
