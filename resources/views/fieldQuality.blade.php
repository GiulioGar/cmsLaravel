@extends('layouts.main')

@section('head')
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/fieldControl.css') }}">
    <link rel="stylesheet" href="{{ asset('css/similarity.css') }}?v={{ @filemtime(public_path('css/similarity.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/fieldQuality.css') }}?v={{ @filemtime(public_path('css/fieldQuality.css')) }}">
@endsection

@section('content')
    <div class="container field-control-container">

<!-- NAVBAR MODERNA CON MENU A TENDINA -->
<nav class="navbar custom-navbar mb-4">
    <div class="container-fluid d-flex align-items-center justify-content-start px-0">
        <!-- Brand a sinistra -->
        <a class="navbar-brand d-flex align-items-center" href="{{ url('fieldControl?prj='.$prj.'&sid='.$sid) }}">
            <span class="fc-brand-icon"><i class="fas fa-chart-bar"></i></span>
            <span>Status Field</span>
        </a>

        <div class="fc-navbar-sep d-none d-md-block"></div>

        <!-- Menu orizzontale con dropdown -->
        <ul class="nav custom-nav-links">
            <!-- Ricerche in corso -->
            <li class="nav-item dropdown position-relative">
                <a class="nav-link dropdown-toggle" href="#" id="ongoingResearchDropdown" role="button"
                   data-bs-toggle="dropdown" aria-expanded="false">
                    <i class="fas fa-tasks me-1"></i> Ricerche in corso
                </a>
                <ul class="dropdown-menu fc-research-dropdown" aria-labelledby="ongoingResearchDropdown">
                    @forelse($ricercheInCorso as $ricerca)
                        <li>
                            <a class="dropdown-item fc-nav-research-item"
                               href="{{ route('fieldQuality.index', ['prj' => $ricerca->prj, 'sid' => $ricerca->sur_id]) }}">
                                <span class="fc-nav-research-id"><span class="fc-nav-live-dot"></span>#{{ $ricerca->sur_id }}</span>
                                <span class="fc-nav-research-name">{{ $ricerca->description }}</span>
                            </a>
                        </li>
                    @empty
                        <li><span class="dropdown-item text-muted" style="font-size:.85rem">Nessuna ricerca attiva</span></li>
                    @endforelse
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item" href="{{ url('surveys') }}" style="font-size:.82rem; color:#64748b"><i class="fas fa-list me-1"></i> Vedi tutte</a></li>
                </ul>
            </li>

            <!-- Panoramica -->
            <li class="nav-item">
                <a class="nav-link" href="{{ route('panoramica.index', ['prj' => $prj, 'sid' => $sid]) }}">
                    <i class="fas fa-magnifying-glass-chart me-1"></i> Panoramica
                </a>
            </li>

            <!-- Imposta Target -->
            <li class="nav-item">
                <a class="nav-link"
                   href="{{ route('targetField.index', ['prj' => $prj, 'sid' => $sid]) }}">
                   <i class="fa-solid fa-arrows-down-to-people me-1"></i> Imposta Target
                </a>
            </li>

            <!-- Controllo Qualità -->
            <li class="nav-item">
                <a class="nav-link active" href="#">
                    <i class="fas fa-check-circle me-1"></i> Controllo Qualità
                </a>
            </li>

        </ul>
    </div>
</nav>
<!-- FINE NAVBAR -->

<div id="fq" class="fq"
    data-prj="{{ $prj }}"
    data-sid="{{ $sid }}"
    data-token="{{ csrf_token() }}"
    data-refresh="{{ route('fieldQuality.index', ['prj' => $prj, 'sid' => $sid, 'format' => 'json']) }}"
    data-flag="{{ route('fieldQuality.badQuality.flag') }}"
    data-unflag="{{ route('fieldQuality.badQuality.unflag') }}"
    data-bulk="{{ route('fieldQuality.badQuality.flagBulk') }}"
    data-whitelist="{{ route('fieldQuality.addToWhiteList') }}"
    data-blacklist="{{ route('fieldQuality.addToBlackList') }}"
    data-user="{{ url('/user') }}">

    <div class="fq-top">
        <div>
            <h1>Controllo Qualità</h1>
            <p>{{ $panelData->description ?? ($prj . ' / ' . $sid) }}</p>
        </div>
        <div class="fq-top-tools">
        <div class="fq-find">
            <i class="bi bi-search" aria-hidden="true"></i>
            <input type="search" id="fqFind" role="combobox" aria-expanded="false" aria-controls="fqFindList" aria-autocomplete="list" autocomplete="off" placeholder="Vai a un'intervista: numero, UID o nome" aria-label="Vai a un'intervista">
            <ul id="fqFindList" role="listbox" aria-label="Interviste trovate" hidden></ul>
        </div>
        <button type="button" id="fqDupBtn" class="fq-dup" aria-expanded="false" aria-controls="fqDupPane">
            <span class="fq-dup-in">
                <span class="fq-dup-icon" aria-hidden="true"><i></i><i></i></span>
                <span id="fqDupText" aria-live="polite">Controlla duplicati</span>
                <i class="bi bi-chevron-down" aria-hidden="true"></i>
            </span>
        </button>
        </div>
    </div>

    {{-- Si apre dal bottone qui sopra --}}
    <div id="fqDupPane" hidden>
        @include('partials.similarity-panel')
    </div>

    {{-- Filtro di pagina: vale per tutte le sezioni sotto --}}
    <div id="fqPanels" class="fq-panels" role="group" aria-label="Panel" hidden></div>

    <section class="fq-hero" aria-label="Sintesi della qualità">
        <div class="fq-hero-main">
            <div class="fq-gauge">
                <svg viewBox="0 0 160 160" aria-hidden="true">
                    <defs>
                        <linearGradient id="fqGaugeInk" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0" stop-color="#4ade80"/><stop offset="1" stop-color="#38bdf8"/>
                        </linearGradient>
                    </defs>
                    <circle class="fq-gauge-bg" cx="80" cy="80" r="68" pathLength="100"/>
                    <circle class="fq-gauge-fg" id="fqGauge" cx="80" cy="80" r="68" pathLength="100"/>
                </svg>
                <div><b id="fqAverage">–</b><span>voto medio</span></div>
            </div>
            <div class="fq-verdict" aria-live="polite">
                <h2 id="fqHeadline"></h2>
                <p id="fqSubline"></p>
            </div>
        </div>

        <div class="fq-kpis" id="fqKpis" role="group" aria-label="Filtra per esito"></div>

        <div class="fq-mosaic">
            <div class="fq-mosaic-head">
                <p>Ogni quadratino è un'intervista. Cliccalo per aprirla.</p>
                <div class="fq-switch" id="fqOrder" role="group" aria-label="Ordine dei quadratini">
                    <button type="button" data-order="score" aria-pressed="true">Dal voto più basso</button>
                    <button type="button" data-order="date" aria-pressed="false">In ordine di data</button>
                </div>
            </div>
            <div class="fq-mosaic-stage">
                <canvas id="fqMosaic" role="img" aria-label="Mosaico delle interviste colorate per esito. Le stesse interviste sono elencate più sotto."></canvas>
                <div id="fqMosaicTip" class="fq-mosaic-tip tip-chart" hidden></div>
            </div>
        </div>
    </section>

    <div class="fq-grid">
        <section class="fq-card">
            <h2>Come sono distribuiti i voti</h2>
            <p class="fq-note">Clicca una colonna per vedere quelle interviste.</p>
            <div id="fqScores" class="fq-chart"></div>
        </section>
        <section class="fq-card">
            <h2>Dove si perdono i punti</h2>
            <p class="fq-note">Ogni intervista parte da 100. Clicca un problema per vedere chi lo ha.</p>
            <div id="fqAreas" class="fq-areas"></div>
        </section>
        <section class="fq-card fq-wide" id="fqDaysCard" hidden>
            <h2>Qualità giorno per giorno</h2>
            <p class="fq-note">Interviste completate ogni giorno, divise per esito. Clicca un giorno per aprirlo nell'elenco.</p>
            <div id="fqDays" class="fq-chart"></div>
        </section>
        <section class="fq-card fq-wide" id="fqCompareCard" hidden>
            <h2>Confronto fra panel</h2>
            <p class="fq-note">Clicca un panel per vedere solo le sue interviste in tutta la pagina.</p>
            <div id="fqCompare" class="fq-compare"></div>
        </section>
    </div>

    <section class="fq-card" id="fqListCard">
        <div class="fq-card-head">
            <div>
                <h2>Interviste</h2>
                <p class="fq-note" id="fqListCount" aria-live="polite"></p>
            </div>
            <div class="fq-tools">
                <select id="fqSort" class="fq-input" aria-label="Ordina">
                    <option value="worst">Voto più basso</option>
                    <option value="best">Voto più alto</option>
                    <option value="recent">Più recenti</option>
                    <option value="iid">Numero intervista</option>
                </select>
                <button type="button" class="fq-btn" id="fqCsv"><i class="bi bi-download" aria-hidden="true"></i> Scarica Excel (.csv)</button>
            </div>
        </div>
        <div class="fq-filters">
            <input type="search" id="fqSearch" class="fq-input" placeholder="Numero, UID, nome o email" aria-label="Filtra l'elenco">
            <select id="fqArea" class="fq-input" aria-label="Problema">
                <option value="">Qualsiasi problema</option>
                <option value="Durata">Durata</option>
                <option value="Aperte">Risposte aperte</option>
                <option value="Griglie">Griglie</option>
                <option value="Duplicati">Duplicati</option>
            </select>
            <select id="fqStanding" class="fq-input" aria-label="Situazione dell'utente"></select>
            <div id="fqTiers" class="fq-seg" role="group" aria-label="Esito"></div>
        </div>
        <div id="fqChips" class="fq-chips"></div>
        <div id="fqBulk" class="fq-bulk" hidden>
            <b id="fqBulkCount"></b>
            <button type="button" class="fq-btn fq-btn-hot" id="fqBulkFlag">Segnala come Bad Quality</button>
            <button type="button" class="fq-btn" id="fqBulkClear">Annulla selezione</button>
        </div>
        <div id="fqList" class="fq-list"></div>
    </section>

    <section class="fq-card" id="fqDetails">
        <div class="fq-tabs" role="tablist" aria-label="Dettagli per tipo di controllo">
            <button type="button" role="tab" id="fqTab-open" aria-controls="fqPane" data-tab="open"><i class="bi bi-chat-left-text" aria-hidden="true"></i> Risposte aperte <em></em></button>
            <button type="button" role="tab" id="fqTab-speed" aria-controls="fqPane" data-tab="speed"><i class="bi bi-stopwatch" aria-hidden="true"></i> Durata <em></em></button>
            <button type="button" role="tab" id="fqTab-grid" aria-controls="fqPane" data-tab="grid"><i class="bi bi-grid-3x3" aria-hidden="true"></i> Griglie <em></em></button>
        </div>
        <div id="fqPane" role="tabpanel" class="fq-pane"></div>
    </section>

    {{-- Ricorda il filtro attivo quando l'elenco non e' sullo schermo --}}
    <div id="fqFloat" class="fq-float" hidden>
        <span id="fqFloatText"></span>
        <button type="button" id="fqFloatGo">Vai all'elenco</button>
        <button type="button" id="fqFloatClear">Togli i filtri</button>
    </div>
</div>

</div><!-- /container field-control-container -->

<script type="application/json" id="fqData">{!! json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) !!}</script>
@endsection

@section('scripts')
@include('partials.field-toolbar-scripts')
<script src="https://cdn.jsdelivr.net/npm/echarts@6/dist/echarts.min.js"></script>
<script src="{{ asset('js/similarity.js') }}?v={{ @filemtime(public_path('js/similarity.js')) }}"></script>
<script src="{{ asset('js/fieldQuality.js') }}?v={{ @filemtime(public_path('js/fieldQuality.js')) }}"></script>
@endsection
