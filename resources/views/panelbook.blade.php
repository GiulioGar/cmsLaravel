@extends('layouts.main')

@section('page-subtitle', 'Panelbook · panoramica completa del panel e dettaglio target')

@section('head')
<link rel="stylesheet" href="{{ asset('css/panelbook.css') }}?v={{ @filemtime(public_path('css/panelbook.css')) }}">
@endsection

@section('content')
@php
    $num = function ($v) { return number_format($v, 0, ',', '.'); };
    $perc = function ($v) { return number_format($v, 2, ',', '.') . '%'; };
    $genderById = collect($overview['genders'])->keyBy('id');
    $withMembers = collect($targets)->where('members', '>', 0);
    $defaultTarget = $withMembers->first() ?: (count($targets) ? $targets[0] : null);
@endphp

<div class="container-fluid pb-page">

    {{-- ===== Panoramica ===== --}}
    <section class="pb-section">
        <div class="pb-head">
            <div class="pb-head-icon"><i class="bi bi-journal-text"></i></div>
            <div class="pb-head-text">
                <h2 class="pb-title">Panelbook</h2>
                <div class="pb-subtitle">Panoramica completa del panel e dettaglio target</div>
            </div>
            <div class="pb-export">
                <button type="button" class="pb-btn-export" id="pbExportToggle" aria-haspopup="true" aria-expanded="false">
                    <i class="bi bi-download"></i> Esporta <i class="bi bi-chevron-down"></i>
                </button>
                <div class="pb-export-menu" id="pbExportMenu" hidden>
                    <a href="{{ route('panelbook.report') }}" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf"></i> Report panoramica (PDF)</a>
                    @if($defaultTarget)
                        <a href="{{ route('panelbook.report', ['target' => $defaultTarget['id']]) }}" target="_blank" rel="noopener" id="pbExportTarget"><i class="bi bi-bullseye"></i> Report target selezionato (PDF)</a>
                    @endif
                </div>
            </div>
        </div>

        <div class="pb-kpis">
            <div class="pb-kpi">
                <i class="bi bi-people pb-kpi-icon"></i>
                <div>
                    <div class="pb-kpi-label">Panel totale</div>
                    <div class="pb-kpi-value">{{ $num($overview['total']) }}</div>
                    <div class="pb-kpi-caption">Panelisti attivi e confermati</div>
                </div>
            </div>
            <div class="pb-kpi pb-kpi--accent">
                <i class="bi bi-person-check pb-kpi-icon"></i>
                <div>
                    <div class="pb-kpi-label">Utenti attivi</div>
                    <div class="pb-kpi-value">{{ $perc($overview['activePct']) }}</div>
                    <div class="pb-kpi-caption">{{ $num($overview['active']) }} su {{ $num($overview['total']) }} · più di 1 azione</div>
                </div>
            </div>
            <div class="pb-kpi pb-kpi--split">
                @foreach([1 => 'bi-gender-male', 2 => 'bi-gender-female'] as $gid => $icon)
                    <div class="pb-kpi-half">
                        <i class="bi {{ $icon }} pb-kpi-icon"></i>
                        <div>
                            <div class="pb-kpi-label">{{ $genderById[$gid]['label'] }}</div>
                            <div class="pb-kpi-value pb-kpi-value--sm">{{ $perc($genderById[$gid]['pct']) }}</div>
                            <div class="pb-kpi-caption">{{ $num($genderById[$gid]['count']) }} utenti</div>
                        </div>
                    </div>
                @endforeach
                @if(isset($genderById[0]))
                    <div class="pb-kpi-note">Sesso non indicato: {{ $num($genderById[0]['count']) }} ({{ $perc($genderById[0]['pct']) }})</div>
                @endif
            </div>
            <button type="button" class="pb-kpi pb-kpi--targets" id="pbOpenTargets" aria-haspopup="dialog">
                <i class="bi bi-bullseye pb-kpi-icon"></i>
                <span class="pb-kpi-body">
                    <span class="pb-kpi-label">Target disponibili</span>
                    <span class="pb-kpi-value">{{ $num(count($targets)) }}</span>
                    <span class="pb-kpi-caption">{{ $num($withMembers->count()) }} con panelisti assegnati</span>
                    <span class="pb-bubbles" id="pbBubbles"></span>
                    <span class="pb-kpi-cta">Vedi tutti <i class="bi bi-arrow-right"></i></span>
                </span>
            </button>
        </div>
    </section>

    {{-- ===== Composizione ===== --}}
    <section class="pb-section">
        <div class="pb-head">
            <div class="pb-head-icon"><i class="bi bi-bar-chart-fill"></i></div>
            <div class="pb-head-text">
                <h2 class="pb-title pb-title--sm">Composizione del panel</h2>
                <div class="pb-subtitle">Distribuzione dei panelisti per caratteristiche socio-demografiche e territoriali</div>
            </div>
        </div>

        <div class="pb-composition">
            <article class="pb-card pb-card--map">
                <header class="pb-card-head">
                    <i class="bi bi-geo-alt"></i>
                    <div><h3>Area geografica</h3><p>Distribuzione del panel per macro-area</p></div>
                </header>
                <div class="pb-map-wrap">
                    <div class="pb-map">@include('partials.panelbook-italy-map')</div>
                    <ul class="pb-area-legend" id="pbAreaLegend"></ul>
                </div>
                <button type="button" class="pb-link" data-pb-geo="areas">Aree, Regioni e Province <i class="bi bi-arrow-right"></i></button>
            </article>

            <article class="pb-card pb-card--gender">
                <header class="pb-card-head">
                    <i class="bi bi-people"></i>
                    <div><h3>Età e genere</h3><p>Fasce d'età all'interno di ciascun sesso</p></div>
                </header>
                <div class="pb-donuts-wrap">
                    <div class="pb-donuts">
                        @foreach([2 => 'bi-gender-female', 1 => 'bi-gender-male'] as $gid => $icon)
                            <div class="pb-donut">
                                <div class="pb-donut-chart" data-gender="{{ $gid }}"></div>
                                <div class="pb-donut-center">
                                    <i class="bi {{ $icon }}"></i>
                                    <strong>{{ $perc($genderById[$gid]['pct']) }}</strong>
                                    <span>{{ $genderById[$gid]['label'] }}</span>
                                    <small>({{ $num($genderById[$gid]['count']) }})</small>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <div class="pb-age-legend">
                        <div class="pb-age-legend-title">Fasce d'età</div>
                        <ul id="pbAgeLegend"></ul>
                    </div>
                </div>
            </article>

            <article class="pb-card pb-card--age">
                <header class="pb-card-head">
                    <i class="bi bi-calendar3"></i>
                    <div><h3>Distribuzione per età</h3><p>Panelisti per fascia anagrafica</p></div>
                </header>
                <div class="pb-bars" id="pbAgeBars"></div>
            </article>

            <article class="pb-card pb-card--regions">
                <header class="pb-card-head">
                    <i class="bi bi-map"></i>
                    <div><h3>Distribuzione per Regione</h3><p>Le prime 5 Regioni per numerosità</p></div>
                </header>
                <table class="pb-top-table"><tbody id="pbTopRegions"></tbody></table>
                <button type="button" class="pb-link" data-pb-geo="regions">Vedi tutte le regioni ({{ count(\App\Services\PanelbookService::REGIONS) }}) <i class="bi bi-arrow-right"></i></button>
            </article>
        </div>
    </section>

    {{-- ===== Dettaglio per target ===== --}}
    <section class="pb-section">
        <div class="pb-head">
            <div class="pb-head-icon"><i class="bi bi-crosshair"></i></div>
            <div class="pb-head-text">
                <h2 class="pb-title pb-title--sm">Dettaglio per target</h2>
                <div class="pb-subtitle">Analisi della composizione del panel per un target specifico</div>
            </div>
        </div>

        @if(!$defaultTarget)
            <div class="pb-empty">Nessun target definito nel gestionale.</div>
        @else
        <div class="pb-target-bar">
            <div class="pb-target-select">
                <button type="button" class="pb-target-icon" id="pbIconButton" title="Cambia icona del target" aria-label="Cambia icona del target">
                    <i data-pb-icon></i>
                    <span class="pb-target-icon-edit"><i class="bi bi-pencil-fill"></i></span>
                </button>
                <div class="pb-target-field">
                    <label for="pbTarget">Seleziona target</label>
                    <select id="pbTarget" class="form-select">
                        @foreach($targets as $t)
                            <option value="{{ $t['id'] }}" {{ $t['id'] === $defaultTarget['id'] ? 'selected' : '' }}>{{ $t['name'] }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="pb-target-stats">
                <div class="pb-stat">
                    <i class="bi bi-people"></i>
                    <div><span>Numerosità</span><strong id="pbTCount">–</strong><small data-pb-name></small></div>
                </div>
                <div class="pb-stat">
                    <i class="bi bi-pie-chart"></i>
                    <div><span>% sul panel</span><strong id="pbTShare">–</strong><small id="pbTShareBase"></small></div>
                </div>
                <div class="pb-stat">
                    <i class="bi bi-person-check"></i>
                    <div><span>% utenti attivi</span><strong id="pbTActive">–</strong><small id="pbTActiveBase"></small></div>
                </div>
            </div>
        </div>
        <div class="pb-note" id="pbTNote" hidden></div>
        <div class="alert alert-danger" id="pbTError" hidden></div>

        <div id="pbTargetBody" aria-live="polite">
            <div class="pb-target-grid">
                <article class="pb-card">
                    <span class="pb-chip"><i data-pb-icon></i><span data-pb-name></span></span>
                    <header class="pb-card-head">
                        <i class="bi bi-people"></i>
                        <div><h3>Suddivisione per genere</h3><p>Composizione del target per sesso</p></div>
                    </header>
                    <div class="pb-gender-tiles" id="pbTGender"></div>
                </article>

                <article class="pb-card">
                    <span class="pb-chip"><i data-pb-icon></i><span data-pb-name></span></span>
                    <header class="pb-card-head">
                        <i class="bi bi-calendar3"></i>
                        <div><h3>Distribuzione per età</h3><p>Composizione del target per fascia d'età</p></div>
                    </header>
                    <div class="pb-bars" id="pbTAgeBars"></div>
                </article>

                <article class="pb-card">
                    <span class="pb-chip"><i data-pb-icon></i><span data-pb-name></span></span>
                    <header class="pb-card-head">
                        <i class="bi bi-map"></i>
                        <div><h3>Distribuzione territoriale</h3><p>Percentuali sul totale del target</p></div>
                    </header>
                    <div class="pb-segmented" id="pbTGeoTabs">
                        <button type="button" data-level="areas">Area</button>
                        <button type="button" data-level="regions" class="is-active">Regione</button>
                        <button type="button" data-level="provinces">Provincia</button>
                    </div>
                    <div class="pb-geo-scroll">
                        <table class="pb-geo-table">
                            <thead><tr><th id="pbTGeoHead">Regione</th><th>% target</th><th>Numerosità</th></tr></thead>
                            <tbody id="pbTGeoBody"></tbody>
                        </table>
                    </div>
                </article>
            </div>

            <article class="pb-card pb-cross">
                <button type="button" class="pb-cross-toggle" id="pbCrossToggle" aria-expanded="false" aria-controls="pbCrossBody">
                    <span class="pb-card-head">
                        <i class="bi bi-grid-3x3-gap"></i>
                        <span><span class="pb-cross-title">Incrocio età × sesso (opzionale)</span><span class="pb-cross-sub">Quante donne e quanti uomini del target ci sono in ogni fascia d'età</span></span>
                    </span>
                    <span class="pb-cross-right">
                        <span class="pb-chip pb-chip--inline"><i data-pb-icon></i><span data-pb-name></span></span>
                        <span class="pb-cross-action">Mostra / Nascondi <i class="bi bi-chevron-down"></i></span>
                    </span>
                </button>
                <div id="pbCrossBody" hidden>
                    <div class="pb-cross-tools">
                        <span class="pb-cross-question">Percentuali calcolate:</span>
                        <div class="pb-segmented pb-segmented--sm" id="pbCrossMode">
                            <button type="button" data-mode="pct" class="is-active">Dentro ogni sesso</button>
                            <button type="button" data-mode="pctTotal">Su tutto il target</button>
                        </div>
                    </div>
                    <div class="pb-cross-explain"><i class="bi bi-info-circle"></i><span id="pbCrossExplain"></span></div>
                    <div class="pb-cross-scroll">
                        <table class="pb-cross-table" id="pbCrossTable"></table>
                    </div>
                </div>
            </article>
        </div>
        @endif
    </section>

    <p class="pb-footnote">
        Panel: account attivi e confermati. Utenti attivi: panelisti con più di 1 azione. Fasce d'età calcolate a oggi.
        Confini regionali: ISTAT via openpolis (CC-BY).
    </p>
</div>

{{-- Consultazione completa del territorio (panel generale) --}}
<div class="modal fade pb-modal" id="pbGeoModal" tabindex="-1" aria-labelledby="pbGeoTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="pb-modal-head">
                <span class="pb-modal-icon"><i class="bi bi-geo-alt-fill"></i></span>
                <div>
                    <h5 id="pbGeoTitle">Distribuzione geografica del panel</h5>
                    <p id="pbGeoBase"></p>
                </div>
                <button type="button" class="btn-close btn-close-white" data-pb-close aria-label="Chiudi"></button>
            </div>
            <div class="pb-modal-tools">
                <div class="pb-segmented" id="pbGeoTabs">
                    <button type="button" data-level="areas"><i class="bi bi-compass"></i> Area</button>
                    <button type="button" data-level="regions"><i class="bi bi-map"></i> Regione</button>
                    <button type="button" data-level="provinces"><i class="bi bi-pin-map"></i> Provincia</button>
                </div>
                <div class="pb-search">
                    <i class="bi bi-search"></i>
                    <input type="search" id="pbGeoSearch" placeholder="Cerca..." aria-label="Cerca nel territorio">
                </div>
            </div>
            <div class="modal-body">
                <div class="pb-podium" id="pbGeoPodium"></div>
                <div class="pb-rank-head"><span>#</span><span id="pbGeoHead">Regione</span><span>Numerosità</span><span>% panel</span></div>
                <ol class="pb-rank" id="pbGeoBody"></ol>
            </div>
        </div>
    </div>
</div>

{{-- Elenco dei target --}}
<div class="modal fade pb-modal" id="pbTargetsModal" tabindex="-1" aria-labelledby="pbTargetsTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="pb-modal-head">
                <span class="pb-modal-icon"><i class="bi bi-bullseye"></i></span>
                <div>
                    <h5 id="pbTargetsTitle">Target disponibili</h5>
                    <p>{{ $num(count($targets)) }} target · clicca per aprire il dettaglio · percentuali sul panel di {{ $num($overview['total']) }} panelisti</p>
                </div>
                <button type="button" class="btn-close btn-close-white" data-pb-close aria-label="Chiudi"></button>
            </div>
            <div class="pb-modal-tools">
                <div class="pb-segmented" id="pbTargetsSort">
                    <button type="button" data-sort="members" class="is-active"><i class="bi bi-sort-numeric-down-alt"></i> Numerosità</button>
                    <button type="button" data-sort="name"><i class="bi bi-sort-alpha-down"></i> Nome</button>
                </div>
                <div class="pb-search">
                    <i class="bi bi-search"></i>
                    <input type="search" id="pbTargetsSearch" placeholder="Cerca target..." aria-label="Cerca target">
                </div>
            </div>
            <div class="modal-body"><div class="pb-target-cards" id="pbTargetCards"></div></div>
        </div>
    </div>
</div>

{{-- Scelta icona del target --}}
<div class="modal fade pb-modal" id="pbIconModal" tabindex="-1" aria-labelledby="pbIconTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="pb-modal-head">
                <span class="pb-modal-icon"><i data-pb-icon></i></span>
                <div>
                    <h5 id="pbIconTitle">Scegli l'icona del target</h5>
                    <p data-pb-name></p>
                </div>
                <button type="button" class="btn-close btn-close-white" data-pb-close aria-label="Chiudi"></button>
            </div>
            <div class="pb-modal-tools">
                <div class="pb-search">
                    <i class="bi bi-search"></i>
                    <input type="search" id="pbIconSearch" placeholder="Cerca icona..." aria-label="Cerca icona">
                </div>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger" id="pbIconError" hidden></div>
                <div class="pb-icon-grid" id="pbIconGrid"></div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script src="https://cdn.jsdelivr.net/npm/echarts@6/dist/echarts.min.js"></script>
<script>
    window.PANELBOOK = {
        overview: @json($overview),
        targets: @json($targets),
        icons: @json($icons),
        csrf: @json(csrf_token()),
        targetUrl: @json(url('panelbook/target')),
        reportUrl: @json(route('panelbook.report'))
    };
</script>
<script src="{{ asset('js/panelbook.js') }}?v={{ @filemtime(public_path('js/panelbook.js')) }}"></script>
@endsection
