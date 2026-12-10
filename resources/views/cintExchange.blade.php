@extends('layouts.main')

@section('page-subtitle', 'Cint Exchange · opportunità dalle Feed API di Cint per i nostri panel')

@section('head')
<link rel="stylesheet" href="{{ asset('css/cintExchange.css') }}?v={{ @filemtime(public_path('css/cintExchange.css')) }}">
@endsection

@section('content')
<div class="container-fluid cx-page">

    {{-- ===== Intestazione + navigazione sottosezioni ===== --}}
    <section class="cx-section">
        <div class="cx-head">
            <div class="cx-head-icon"><i class="bi bi-arrow-left-right"></i></div>
            <div class="cx-head-text">
                <h2 class="cx-title">Cint Exchange</h2>
                <div class="cx-subtitle">Gestione degli inviti che arrivano dalle Feed API di Cint e del loro invio ai nostri panel</div>
            </div>
            <span class="cx-pill cx-pill--todo"><i class="bi bi-tools"></i> Integrazione in preparazione</span>
        </div>

        @include('partials.cint-exchange-tabs')
    </section>

    {{-- ===== KPI ===== --}}
    <section class="cx-section">
        <div class="cx-kpis">
            @foreach($kpis as $k)
                <div class="cx-kpi">
                    <i class="bi {{ $k['icon'] }} cx-kpi-icon"></i>
                    <div>
                        <div class="cx-kpi-label">{{ $k['label'] }}</div>
                        <div class="cx-kpi-value">–</div>
                        <div class="cx-kpi-caption">{{ $k['caption'] }}</div>
                        <span class="cx-pill cx-pill--todo cx-pill--sm">Da configurare</span>
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    <div class="cx-grid">
        {{-- ===== Stato integrazione ===== --}}
        <section class="cx-section cx-grid-status">
            <div class="cx-card-head">
                <i class="bi bi-diagram-3"></i>
                <div>
                    <h3>Stato dell'integrazione</h3>
                    <p>Componenti necessari per ricevere opportunità e restituire gli esiti</p>
                </div>
            </div>
            <ul class="cx-status">
                @foreach($integration as $i)
                    <li>
                        <span class="cx-status-icon"><i class="bi {{ $i['icon'] }}"></i></span>
                        <span class="cx-status-text">
                            <strong>{{ $i['label'] }}</strong>
                            <small>{{ $i['description'] }}</small>
                        </span>
                        <span class="cx-pill cx-pill--todo"><i class="bi bi-circle"></i> Da configurare</span>
                    </li>
                @endforeach
            </ul>
        </section>

        {{-- ===== Ultime opportunita' ===== --}}
        <section class="cx-section cx-grid-opps">
            <div class="cx-card-head">
                <i class="bi bi-lightning-charge"></i>
                <div>
                    <h3>Ultime opportunità ricevute</h3>
                    <p>Sondaggi proposti da Cint, pronti per essere inviati ai nostri panel</p>
                </div>
            </div>
            <div class="cx-empty">
                <div class="cx-empty-icon"><i class="bi bi-inbox"></i></div>
                <strong>Nessuna opportunità ricevuta</strong>
                <p>Le opportunità compariranno qui quando la connessione API e l'Opportunities Feed saranno configurati.</p>
            </div>
        </section>
    </div>

</div>
@endsection
