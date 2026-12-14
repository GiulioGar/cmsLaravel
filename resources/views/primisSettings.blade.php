@extends('layouts.main')

@section('page-subtitle', 'Primis Settings · impostazioni della piattaforma Primis')

@section('head')
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/flag-icons/7.2.3/css/flag-icons.min.css">
<link rel="stylesheet" href="{{ asset('css/primisSettings.css') }}?v={{ @filemtime(public_path('css/primisSettings.css')) }}">
@endsection

@section('content')
@php
    $langs = $locales['languages'];
    $fmtDate = function ($ts) { return $ts ? \Carbon\Carbon::createFromTimestamp($ts)->format('d/m/Y') : '—'; };
    $fmtTime = function ($ts) { return $ts ? \Carbon\Carbon::createFromTimestamp($ts)->format('H:i') : ''; };
    $mosaic = collect($langs)->filter(function ($l) { return !empty($l['flag']); })->take(7);
    $default = collect($langs)->firstWhere('is_default', true);
    $statusMessages = [
        'missing'    => ['bi-folder-x', 'Cartella non trovata', 'La cartella delle lingue di Primis non esiste su questo server.'],
        'unreadable' => ['bi-shield-lock', 'Accesso negato', 'La cartella esiste ma PHP non può leggerla: verificare i permessi (lettura per tutti su file e cartelle) o la direttiva open_basedir.'],
        'empty'      => ['bi-inbox', 'Nessuna lingua trovata', 'Nella cartella non ci sono file Resources*.properties.'],
    ];
@endphp

<div class="container-fluid ps-page">

    {{-- ===== Hero ===== --}}
    <header class="ps-hero">
        <div class="ps-hero-glow" aria-hidden="true"></div>
        <div class="ps-hero-main">
            <div class="ps-hero-icon"><i class="bi bi-sliders"></i></div>
            <div>
                <div class="ps-hero-eyebrow">Piattaforma Primis</div>
                <h1 class="ps-hero-title">Primis Settings</h1>
                <p class="ps-hero-sub">Impostazioni configurate su Primis, in sola lettura</p>
            </div>
        </div>
        @if($locales['status'] === 'ok')
            <div class="ps-hero-stat">
                <div class="ps-mosaic" aria-hidden="true">
                    @foreach($mosaic as $i => $l)
                        <span class="fi fi-{{ $l['flag'] }} fis ps-mosaic-flag" style="--i: {{ $loop->index }}"></span>
                    @endforeach
                </div>
                <div class="ps-hero-number">
                    <span class="ps-hero-value">{{ count($langs) }}</span>
                    <span class="ps-hero-label">lingue<br>disponibili</span>
                </div>
            </div>
        @endif
        <nav class="ps-tabs" aria-label="Sezioni">
            <a href="#ps-lingue" class="ps-tab is-active"><i class="bi bi-translate"></i> Lingue</a>
        </nav>
    </header>

    {{-- ===== Lingue ===== --}}
    <section class="ps-section" id="ps-lingue">
        <div class="ps-section-head">
            <div class="ps-section-icon"><i class="bi bi-translate"></i></div>
            <div class="ps-section-text">
                <h2 class="ps-section-title">Lingue disponibili</h2>
                <div class="ps-section-sub">Lingue in cui Primis può mostrare questionari e interfaccia</div>
            </div>
            @if($locales['status'] === 'ok')
                <div class="ps-search">
                    <i class="bi bi-search"></i>
                    <input type="search" id="psLangSearch" placeholder="Cerca lingua o codice" aria-label="Cerca lingua o codice" autocomplete="off">
                </div>
            @endif
        </div>

        @if($locales['status'] !== 'ok')
            @php $e = $statusMessages[$locales['status']]; @endphp
            <div class="ps-error">
                <i class="bi {{ $e[0] }}"></i>
                <div>
                    <div class="ps-error-title">{{ $e[1] }}</div>
                    <div>{{ $e[2] }}</div>
                    <code class="ps-path">{{ $locales['path'] }}</code>
                </div>
            </div>
        @else
            <div class="ps-meta">
                @if($default)
                    <span class="ps-chip ps-chip--green">
                        <span class="fi fi-{{ $default['flag'] }}"></span> Predefinita: {{ $default['name'] }}
                    </span>
                @endif
                <span class="ps-chip"><i class="bi bi-clock-history"></i> Ultimo aggiornamento file: {{ $fmtDate($locales['updated_at']) }} {{ $fmtTime($locales['updated_at']) }}</span>
            </div>

            @if(count($scripts) > 1)
                <div class="ps-scripts" role="group" aria-label="Filtra per sistema di scrittura">
                    <span class="ps-scripts-label"><i class="bi bi-fonts"></i> Sistemi di scrittura</span>
                    <button type="button" class="ps-script-btn is-active" data-script="" aria-pressed="true">
                        Tutti <span class="ps-script-count">{{ count($langs) }}</span>
                    </button>
                    @foreach($scripts as $s)
                        <button type="button" class="ps-script-btn ps-script--{{ $s['key'] }}" data-script="{{ $s['key'] }}" aria-pressed="false">
                            <span class="ps-glyph" lang="und">{{ $s['glyph'] }}</span> {{ $s['label'] }}
                            @if($s['rtl'])<i class="bi bi-arrow-left" title="Scrittura da destra a sinistra"></i>@endif
                            <span class="ps-script-count">{{ $s['count'] }}</span>
                        </button>
                    @endforeach
                </div>
            @endif

            <div class="ps-grid" id="psLangGrid">
                @foreach($langs as $l)
                    <article class="ps-lang {{ $l['is_default'] ? 'is-default' : '' }}" style="--i: {{ $loop->index }}"
                             title="{{ $l['file'] }} · modificato il {{ $fmtDate($l['updated_at']) }} {{ $fmtTime($l['updated_at']) }}"
                             data-script="{{ $l['script']['key'] ?? '' }}"
                             data-search="{{ \Illuminate\Support\Str::lower($l['name'] . ' ' . $l['native'] . ' ' . $l['code'] . ' ' . ($l['script']['label'] ?? '')) }}">
                        @if($l['flag'])
                            <span class="fi fi-{{ $l['flag'] }} fis ps-flag"></span>
                        @else
                            <span class="ps-flag ps-flag--none"><i class="bi bi-globe2"></i></span>
                        @endif
                        <span class="ps-lang-text">
                            <span class="ps-lang-name">{{ $l['name'] }}</span>
                            @if($l['is_default'])
                                <span class="ps-lang-native ps-lang-default">Predefinita</span>
                            @elseif($l['native'] && $l['native'] !== $l['name'])
                                <span class="ps-lang-native" dir="auto">{{ $l['native'] }}</span>
                            @endif
                        </span>
                        <span class="ps-lang-side">
                            <span class="ps-code">{{ $l['code'] }}</span>
                            @if($l['script'])
                                <span class="ps-script-tag ps-script--{{ $l['script']['key'] }}"
                                      title="{{ $l['script']['label'] }}{{ $l['script']['rtl'] ? ' · scrittura da destra a sinistra' : '' }}">
                                    <span class="ps-glyph" lang="und">{{ $l['script']['glyph'] }}</span> {{ $l['script']['label'] }}
                                    @if($l['script']['rtl'])<i class="bi bi-arrow-left"></i>@endif
                                </span>
                            @endif
                        </span>
                    </article>
                @endforeach
            </div>
            <div class="ps-empty" id="psLangEmpty" hidden>
                <i class="bi bi-search"></i> Nessuna lingua corrisponde ai filtri
            </div>

            <p class="ps-footnote">
                <i class="bi bi-info-circle"></i>
                Elenco ricavato dai file delle traduzioni di Primis (<code>Resources_xx.properties</code>).
                Le modifiche ai file diventano effettive su Primis dopo il riavvio di Tomcat.
            </p>
        @endif
    </section>
</div>
@endsection

@section('scripts')
<script>
(function () {
    var input = document.getElementById('psLangSearch');
    if (!input) { return; }
    var cards = document.querySelectorAll('#psLangGrid .ps-lang');
    var empty = document.getElementById('psLangEmpty');
    var buttons = document.querySelectorAll('.ps-script-btn');
    var script = '';

    function apply() {
        var q = input.value.trim().toLowerCase();
        var shown = 0;
        cards.forEach(function (card) {
            var match = (q === '' || card.getAttribute('data-search').indexOf(q) !== -1)
                && (script === '' || card.getAttribute('data-script') === script);
            card.hidden = !match;
            if (match) { shown++; }
        });
        empty.hidden = shown !== 0;
    }

    input.addEventListener('input', apply);
    buttons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            script = btn.getAttribute('data-script');
            buttons.forEach(function (b) {
                var on = b === btn;
                b.classList.toggle('is-active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            apply();
        });
    });
})();
</script>
@endsection
