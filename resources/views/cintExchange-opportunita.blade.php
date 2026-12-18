@extends('layouts.main')

@section('page-subtitle', 'Cint Exchange · opportunità ricevute dal Feed Cint')

@section('head')
<link rel="stylesheet" href="{{ asset('css/cintExchange.css') }}?v={{ @filemtime(public_path('css/cintExchange.css')) }}">
<link rel="stylesheet" href="{{ asset('css/cintExchangeOpportunita.css') }}?v={{ @filemtime(public_path('css/cintExchangeOpportunita.css')) }}">
@endsection

@section('content')
<div class="container-fluid cx-page">

    <section class="cx-section">
        <div class="cx-head">
            <div class="cx-head-icon"><i class="bi bi-lightning-charge"></i></div>
            <div class="cx-head-text">
                <h2 class="cx-title">Opportunità</h2>
                <div class="cx-subtitle">Sondaggi proposti da Cint attraverso l'Opportunities Feed, sul mercato italiano</div>
            </div>
            <div class="cxs-actions">
                <button type="button" class="cxo-link-btn cxs-refresh" id="cxRefresh">
                    <i class="bi bi-arrow-clockwise"></i> Aggiorna sondaggi
                </button>
                <button type="button" class="cxo-link-btn" data-cxb-open title="Campioni preparati: dettaglio e annullamento">
                    <i class="bi bi-box-seam"></i> Campioni
                </button>
                <button type="button" class="cx-btn cx-btn--inline" id="cxsAuto" data-cxs-mode="auto"
                        title="Distribuisce gli iscritti su tutte le opportunità attive, indipendentemente da filtri e selezione. Sola lettura.">
                    <i class="bi bi-magic"></i> Simula campione automatico
                </button>
            </div>
        </div>
        @include('partials.cint-exchange-tabs')
    </section>

    {{-- ===== Indicatori ===== --}}
    <section class="cx-section">
        <div class="cx-kpis cxo-kpis">
            <div class="cx-kpi">
                <i class="bi bi-broadcast cx-kpi-icon cxo-kpi-icon"></i>
                <div>
                    <div class="cx-kpi-label">Sondaggi attivi</div>
                    <div class="cx-kpi-value cxo-kpi-value" data-kpi="live">–</div>
                    <div class="cx-kpi-caption" data-kpi="live_note">&nbsp;</div>
                </div>
            </div>
            <div class="cx-kpi">
                <i class="bi bi-currency-euro cx-kpi-icon cxo-kpi-icon"></i>
                <div>
                    <div class="cx-kpi-label">RPI medio</div>
                    <div class="cx-kpi-value cxo-kpi-value" data-kpi="avg_rpi">–</div>
                    <div class="cx-kpi-caption">Compenso per complete, sui sondaggi attivi</div>
                </div>
            </div>
            <div class="cx-kpi">
                <i class="bi bi-stopwatch cx-kpi-icon cxo-kpi-icon"></i>
                <div>
                    <div class="cx-kpi-label">Durata media</div>
                    <div class="cx-kpi-value cxo-kpi-value" data-kpi="avg_loi">–</div>
                    <div class="cx-kpi-caption">Durata dichiarata dal committente</div>
                </div>
            </div>
            <div class="cx-kpi">
                <i class="bi bi-clock-history cx-kpi-icon cxo-kpi-icon"></i>
                <div>
                    <div class="cx-kpi-label">Ultimo aggiornamento</div>
                    <div class="cx-kpi-value cxo-kpi-value cxo-kpi-date" data-kpi="last_date">–</div>
                    <div class="cx-kpi-caption" data-kpi="last_time">&nbsp;</div>
                </div>
            </div>
        </div>
    </section>

    {{-- ===== Ricerca e filtri ===== --}}
    <section class="cx-section">
        <form id="cxoFilters" class="cxo-filters" autocomplete="off" onsubmit="return false;">
            <div class="cxo-field cxo-field--search">
                <label for="cxoQ">Cerca</label>
                <div class="cxo-search">
                    <i class="bi bi-search"></i>
                    <input type="search" id="cxoQ" name="q" class="form-control" value="{{ $filters['q'] }}" placeholder="ID sondaggio, nome o committente">
                </div>
            </div>
            <div class="cxo-field cxo-field--sm">
                <label for="cxoStato">Stato</label>
                <select id="cxoStato" name="stato" class="form-select">
                    @foreach($states as $k => $label)
                        <option value="{{ $k }}" @if($filters['stato'] === $k) selected @endif>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="cxo-field cxo-field--sm">
                <label for="cxoCamp">Campionabilità</label>
                <select id="cxoCamp" name="campionabilita" class="form-select" title="Regole del tab Campione: qualificazioni e quote supportate (nessun calcolo sugli iscritti)">
                    @foreach($sampling as $k => $label)
                        <option value="{{ $k }}" @if($filters['campionabilita'] === $k) selected @endif>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="cxo-field cxo-field--sm">
                <label for="cxoLoi">Durata massima</label>
                <input type="number" id="cxoLoi" name="loi_max" class="form-control" min="1" step="1" value="{{ $filters['loi_max'] }}" placeholder="minuti ≤">
            </div>
            <div class="cxo-field cxo-field--sort">
                <label for="cxoOrdina">Ordina per</label>
                <div class="cxo-sort">
                    <select id="cxoOrdina" name="ordina" class="form-select">
                        @foreach($sorts as $k => $label)
                            <option value="{{ $k }}" @if($filters['ordina'] === $k) selected @endif>{{ $label }}</option>
                        @endforeach
                    </select>
                    <select id="cxoDir" name="dir" class="form-select cxo-sort-dir" aria-label="Direzione dell'ordinamento">
                        <option value="desc" @if($filters['dir'] === 'desc') selected @endif>Decrescente</option>
                        <option value="asc" @if($filters['dir'] === 'asc') selected @endif>Crescente</option>
                    </select>
                </div>
            </div>
            <button type="button" class="cxo-reset" id="cxoReset"><i class="bi bi-x-circle"></i> Azzera filtri</button>
            <input type="hidden" name="vista" value="{{ $filters['vista'] }}">
        </form>
        <div class="cxo-toolbar">
            <div class="cxo-status" id="cxoStatus" aria-live="polite"></div>
            <div class="cxo-toolbar-right">
                <label class="cxo-perpage" for="cxoPerPage">Righe per pagina
                    <select id="cxoPerPage" name="per_pagina" form="cxoFilters" class="form-select form-select-sm">
                        @foreach($perPage as $n)
                            <option value="{{ $n }}" @if($filters['per_pagina'] === $n) selected @endif>{{ $n }}</option>
                        @endforeach
                    </select>
                </label>
                <div class="cxo-view-toggle" role="group" aria-label="Visualizzazione">
                    <button type="button" data-cxo-view="tabella" class="{{ $filters['vista'] === 'tabella' ? 'is-active' : '' }}"><i class="bi bi-table"></i> Tabella</button>
                    <button type="button" data-cxo-view="schede" class="{{ $filters['vista'] === 'schede' ? 'is-active' : '' }}"><i class="bi bi-grid-3x2-gap"></i> Schede</button>
                </div>
            </div>
        </div>
    </section>

    {{-- ===== Selezione multipla ===== --}}
    <div class="cxo-selbar" id="cxoSelbar" aria-live="polite">
        <div class="cxo-selbar-count">
            <i class="bi bi-check2-square"></i>
            <span><strong id="cxoSelCount">0</strong> <span id="cxoSelLabel">sondaggi selezionati</span></span>
        </div>
        <div class="cxo-selbar-actions">
            <button type="button" class="cxo-link-btn" id="cxoSelPage"><i class="bi bi-ui-checks"></i> Seleziona la pagina</button>
            <button type="button" class="cxo-link-btn" id="cxoSelAll"><i class="bi bi-collection"></i> Seleziona tutti i <span id="cxoSelAllN">0</span> risultati</button>
            <button type="button" class="cxo-link-btn" id="cxoSelClear" disabled><i class="bi bi-x-lg"></i> Annulla selezione</button>
        </div>
        <button type="button" class="cx-btn cxo-btn-prepare" id="cxsSelection" data-cxs-mode="selezione" disabled
                title="Distribuisce gli iscritti solo sulle opportunità selezionate, anche su più pagine. Sola lettura.">
            <i class="bi bi-diagram-3"></i> Simula selezione
        </button>
    </div>

    {{-- ===== Schede ===== --}}
    <div id="cxoList" class="cxo-list" data-page="{{ $filters['page'] }}">
        <div class="cx-section cxo-loading"><i class="bi bi-arrow-repeat"></i> Caricamento opportunità…</div>
    </div>

</div>

{{-- ===== Modale sondaggio ===== --}}
<div class="modal fade" id="cxoModal" tabindex="-1" aria-labelledby="cxoModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content cxo-modal">
            <div class="modal-header">
                <div class="cxo-modal-head">
                    <div class="cxo-modal-kicker" id="cxoModalKicker"></div>
                    <h5 class="modal-title" id="cxoModalTitle">Sondaggio</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body" id="cxoModalBody"></div>
        </div>
    </div>
</div>
{{-- ===== Modale risultati della simulazione massiva (comune alle due modalita') ===== --}}
<div class="modal fade" id="cxsModal" tabindex="-1" aria-labelledby="cxsModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content cxo-modal">
            <div class="modal-header">
                <div class="cxo-modal-head">
                    <div class="cxo-modal-kicker">Simulazione della distribuzione</div>
                    <h5 class="modal-title" id="cxsModalTitle">Campione simulato</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body" id="cxsModalBody" aria-live="polite"></div>
        </div>
    </div>
</div>
{{-- ===== Modale campioni preparati ===== --}}
<div class="modal fade" id="cxbModal" tabindex="-1" aria-labelledby="cxbModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content cxo-modal">
            <div class="modal-header">
                <div class="cxo-modal-head">
                    <div class="cxo-modal-kicker">Cint Exchange</div>
                    <h5 class="modal-title" id="cxbModalTitle">Campioni</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body">
                <div class="cxb-feedback" id="cxbFeedback" role="status" aria-live="polite" hidden></div>
                <div id="cxbBody"></div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
    window.CINT_OPPORTUNITA = {
        listUrl: @json(route('cintExchange.opportunita.lista')),
        idsUrl: @json(route('cintExchange.opportunita.ids')),
        simulateUrl: @json(route('cintExchange.opportunita.simula')),
        prepareUrl: @json(route('cintExchange.campioni.prepara')),
        batchesUrl: @json(route('cintExchange.campioni')),
        detailUrl: @json(url('/cintExchange/opportunita')),
        pageUrl: @json(route('cintExchange.opportunita'))
    };
</script>
<script src="{{ asset('js/csv-export-result.js') }}?v={{ @filemtime(public_path('js/csv-export-result.js')) }}"></script>
<script src="{{ asset('js/cintExchangeOpportunita.js') }}?v={{ @filemtime(public_path('js/cintExchangeOpportunita.js')) }}"></script>
@endsection
