@extends('layouts.main')

@section('page-subtitle', 'Costi · utilizzo e costi dei panel Interactive ed esterni')

@section('head')
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/flag-icons/7.2.3/css/flag-icons.min.css">
<link rel="stylesheet" href="{{ asset('css/panelCosts.css') }}?v={{ @filemtime(public_path('css/panelCosts.css')) }}">
@endsection

@section('content')
<div class="container-fluid pc-page">

    {{-- ===== Intestazione + anno ===== --}}
    <section class="pc-section pc-section--top">
        <div class="pc-head">
            <div class="pc-head-icon"><i class="bi bi-coin"></i></div>
            <div class="pc-head-text">
                <h2 class="pc-title">Costi panel</h2>
                <div class="pc-subtitle">Quante volte usiamo il panel Interactive e i panel esterni, e quanto costano</div>
            </div>
            <div class="pc-year">
                <label for="pcYear">Anno</label>
                <select id="pcYear" class="form-select">
                    @foreach($years as $y)
                        <option value="{{ $y }}" {{ $y === $year ? 'selected' : '' }}>{{ $y }}</option>
                    @endforeach
                </select>
                <span class="pc-year-compare" id="pcCompare"></span>
            </div>
            <button type="button" class="pc-btn-ledger" data-pc-ledger="all">
                <i class="bi bi-list-columns-reverse"></i>
                <span><strong>Dettaglio costi</strong><small>Tutte le ricerche dell'anno</small></span>
            </button>
        </div>
        <div class="pc-legend-inline">
            <span><i class="pc-dot pc-dot--int"></i>Panel Interactive</span>
            <span><i class="pc-dot pc-dot--ext"></i>Panel esterni</span>
            <span class="pc-legend-note"><i class="bi bi-info-circle"></i> Costo Interactive dai bytes dati alle complete (1.000 bytes = 1 €); i costi esterni sono quelli registrati nelle ricerche</span>
        </div>
    </section>

    <div id="pcBody" aria-live="polite">
        <div class="alert alert-danger" id="pcError" hidden></div>

        {{-- ===== Italia ===== --}}
        <section class="pc-section">
            <div class="pc-head">
                <div class="pc-head-icon pc-head-icon--flag"><span class="fi fi-it"></span></div>
                <div class="pc-head-text">
                    <h2 class="pc-title pc-title--sm">Italia</h2>
                    <div class="pc-subtitle">Ricerche italiane: panel Interactive e panel esterni a confronto</div>
                </div>
            </div>

            <div class="pc-kpis" id="pcItalyKpis"></div>

            {{-- Risparmio stimato del panel Interactive (modello sui costi esterni registrati) --}}
            <article class="pc-savings">
                <header class="pc-savings-head">
                    <span class="pc-savings-icon"><i class="bi bi-piggy-bank"></i></span>
                    <div>
                        <h3>Quanto risparmiamo con il panel Interactive</h3>
                        <p>Stima di quanto sarebbero costate le stesse complete con un panel esterno, in base ai costi esterni registrati in Italia</p>
                    </div>
                </header>
                <div id="pcSavings"></div>
            </article>

            <div class="pc-grid">
                <article class="pc-card pc-card--wide">
                    <header class="pc-card-head">
                        <i class="bi bi-bar-chart-line"></i>
                        <div><h3>Ricerche mese per mese</h3><p>Ricerche avviate nel mese che hanno usato ciascun panel</p></div>
                    </header>
                    <div class="pc-chart" id="pcItalyUsage"></div>
                </article>
                <article class="pc-card">
                    <header class="pc-card-head">
                        <i class="bi bi-pie-chart"></i>
                        <div><h3>Come sono state fatte le ricerche</h3><p>Solo Interactive, solo esterni o entrambi</p></div>
                    </header>
                    <div class="pc-mix" id="pcItalyMix"></div>
                </article>
                <article class="pc-card pc-card--wide">
                    <header class="pc-card-head">
                        <i class="bi bi-cash-stack"></i>
                        <div><h3>Costi mese per mese</h3><p>Costo Interactive (bytes dati) e costi esterni registrati</p></div>
                    </header>
                    <div class="pc-chart" id="pcItalyCosts"></div>
                </article>
                <article class="pc-card">
                    <header class="pc-card-head">
                        <i class="bi bi-building"></i>
                        <div><h3>Panel esterni usati in Italia</h3><p>Costo registrato e costo medio a completa</p></div>
                    </header>
                    <div id="pcItalyPanels"></div>
                    <button type="button" class="pc-link" data-pc-ledger="ita">Costi ricerca per ricerca in Italia <i class="bi bi-arrow-right"></i></button>
                </article>
            </div>
        </section>

        {{-- ===== Resto del mondo ===== --}}
        <section class="pc-section">
            <div class="pc-head">
                <div class="pc-head-icon"><i class="bi bi-globe-europe-africa"></i></div>
                <div class="pc-head-text">
                    <h2 class="pc-title pc-title--sm">Resto del mondo</h2>
                    <div class="pc-subtitle">Ricerche fuori dall'Italia: uso dei panel esterni e costi per nazione</div>
                </div>
            </div>

            <div class="pc-kpis" id="pcWorldKpis"></div>

            <div class="pc-grid pc-grid--world">
                <article class="pc-card">
                    <header class="pc-card-head">
                        <i class="bi bi-bar-chart-steps"></i>
                        <div><h3>Costo per nazione</h3><p>Costi esterni registrati nell'anno</p></div>
                    </header>
                    <div class="pc-chart pc-chart--countries" id="pcWorldChart"></div>
                </article>
                <article class="pc-card">
                    <header class="pc-card-head">
                        <i class="bi bi-flag"></i>
                        <div><h3>Dettaglio per nazione</h3><p>Clicca una nazione per vedere i costi di ciascun panel</p></div>
                    </header>
                    <div id="pcWorldTable"></div>
                    <button type="button" class="pc-link" data-pc-ledger="world">Costi ricerca per ricerca fuori dall'Italia <i class="bi bi-arrow-right"></i></button>
                </article>
            </div>
        </section>

        <div class="pc-footnotes" id="pcNotes"></div>
    </div>
</div>

{{-- ===== Modale: dettaglio costi ricerca per ricerca ===== --}}
<div class="modal fade pc-modal" id="pcLedgerModal" tabindex="-1" aria-labelledby="pcLedgerTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="pc-modal-head">
                <div class="pc-modal-icon"><i class="bi bi-list-columns-reverse"></i></div>
                <div>
                    <h5 id="pcLedgerTitle">Dettaglio costi</h5>
                    <p>Costo di ogni ricerca: Interactive dai bytes dati, panel esterni dai costi registrati</p>
                </div>
                <button type="button" class="pc-btn-print" id="pcLedgerPrint"><i class="bi bi-printer"></i> Stampa</button>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>

            <div class="pc-modal-tools">
                <div class="pc-segmented" id="pcLedgerArea" role="group" aria-label="Area">
                    <button type="button" data-area="all" class="is-active">Tutte</button>
                    <button type="button" data-area="ita"><span class="fi fi-it"></span> Italia</button>
                    <button type="button" data-area="world"><i class="bi bi-globe2"></i> Resto del mondo</button>
                </div>
                <div class="pc-segmented" id="pcLedgerCost" role="group" aria-label="Costo registrato">
                    <button type="button" data-cost="" class="is-active">Tutte</button>
                    <button type="button" data-cost="yes"><i class="bi bi-check-circle"></i> Con costo registrato</button>
                    <button type="button" data-cost="no"><i class="bi bi-exclamation-circle"></i> Senza costo registrato</button>
                </div>
                <div class="pc-search">
                    <i class="bi bi-search"></i>
                    <input type="search" id="pcLedgerSearch" placeholder="Cerca codice, progetto o descrizione..." aria-label="Cerca ricerca">
                </div>
                <select id="pcLedgerPanel" class="form-select" aria-label="Panel"></select>
                <select id="pcLedgerStatus" class="form-select" aria-label="Stato del costo">
                    <option value="">Tutti gli stati</option>
                    <option value="ok">Costo registrato</option>
                    <option value="partial">Parziale</option>
                    <option value="missing">Costo mancante</option>
                    <option value="int">Solo Interactive</option>
                </select>
            </div>

            <div class="pc-ledger-summary" id="pcLedgerSummary"></div>

            <div class="modal-body">
                <div id="pcLedgerTable"></div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script src="https://cdn.jsdelivr.net/npm/echarts@6/dist/echarts.min.js"></script>
<script>
    window.PANEL_COSTS = {
        report: @json($report),
        dataUrl: @json(route('panelCosti.data'))
    };
</script>
<script src="{{ asset('js/panelCosts.js') }}?v={{ @filemtime(public_path('js/panelCosts.js')) }}"></script>
@endsection
