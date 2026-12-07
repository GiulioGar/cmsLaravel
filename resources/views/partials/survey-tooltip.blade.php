{{-- Tooltip unico della pagina Ricerche (IR, Field, Panel, Costo).
     Solo div/span senza attributi style: il sanitizer HTML di Bootstrap
     rimuove <table> e gli stili inline. Grafica in surveys.css (.sv-tip-*).

     Parametri:
       $icon     classe Font Awesome dell'icona di intestazione
       $title    titolo
       $subtitle (opz.) riga sotto il titolo
       $tone     green | amber | red | blue | violet | slate
       $rows     (opz.) [[etichetta, valore, tono valore opz.], ...]
       $list     (opz.) elenco semplice di voci
       $notes    (opz.) note in fondo; ['text' => ..., 'info' => true] per la nota informativa
       $slot     (opz.) HTML gia' pronto da inserire dopo le righe --}}
@php
    $tone = $tone ?? 'slate';
    $rows = $rows ?? [];
    $list = $list ?? [];
    $notes = $notes ?? [];
@endphp
<div class="sv-tip-card">
    <div class="sv-tip-head">
        <span class="sv-tip-icon sv-tip-icon--{{ $tone }}"><i class="{{ $icon }}"></i></span>
        <span class="sv-tip-heading">
            <span class="sv-tip-title">{{ $title }}</span>
            @if (!empty($subtitle))
                <span class="sv-tip-subtitle">{{ $subtitle }}</span>
            @endif
        </span>
    </div>

    @if (count($rows))
        <div class="sv-tip-rows">
            @foreach ($rows as $r)
                <span class="sv-tip-label">{{ $r[0] }}</span>
                <span class="sv-tip-value{{ !empty($r[2]) ? ' sv-tip-value--' . $r[2] : '' }}">{{ $r[1] }}</span>
            @endforeach
        </div>
    @endif

    @if (count($list))
        <div class="sv-tip-list">
            @foreach ($list as $item)
                <span class="sv-tip-list-item"><i class="fas fa-circle"></i>{{ $item }}</span>
            @endforeach
        </div>
    @endif

    @if (!empty($slot))
        {!! $slot !!}
    @endif

    @foreach ($notes as $n)
        @php $n = is_array($n) ? $n : ['text' => $n]; @endphp
        <div class="sv-tip-note{{ !empty($n['info']) ? ' sv-tip-note--info' : '' }}">
            @if (!empty($n['info']))<i class="fas fa-circle-info"></i>@endif
            <span>{{ $n['text'] }}</span>
        </div>
    @endforeach
</div>
