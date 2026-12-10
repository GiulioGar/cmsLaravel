@extends('layouts.main')

@section('page-subtitle', 'Cint Exchange · configurazione e verifica della connessione API')

@section('head')
<link rel="stylesheet" href="{{ asset('css/cintExchange.css') }}?v={{ @filemtime(public_path('css/cintExchange.css')) }}">
@endsection

@section('content')
@php
    $notSet = '<span class="cx-missing">Non impostato</span>';
    $keys = [
        ['label' => 'API Key', 'env' => 'CINT_EXCHANGE_API_KEY', 'set' => $settings['api_key_set'], 'note' => 'Autenticazione di tutte le chiamate API'],
        ['label' => 'Hash Key', 'env' => 'CINT_EXCHANGE_HASH_KEY', 'set' => $settings['hash_key_set'], 'note' => 'Firma degli entry link (uso futuro)'],
    ];
@endphp

<div class="container-fluid cx-page">

    <section class="cx-section">
        <div class="cx-head">
            <div class="cx-head-icon"><i class="bi bi-arrow-left-right"></i></div>
            <div class="cx-head-text">
                <h2 class="cx-title">Cint Exchange</h2>
                <div class="cx-subtitle">Configurazione dell'integrazione e verifica della connessione alle API Cint</div>
            </div>
        </div>
        @include('partials.cint-exchange-tabs')
    </section>

    <div class="cx-grid">
        {{-- ===== Parametri ===== --}}
        <section class="cx-section cx-grid-half">
            <div class="cx-card-head">
                <i class="bi bi-sliders"></i>
                <div>
                    <h3>Parametri di connessione</h3>
                    <p>Letti dal file .env del server (sola lettura)</p>
                </div>
            </div>
            <dl class="cx-params">
                <div>
                    <dt>API URL</dt>
                    <dd>{!! $settings['api_url'] ? '<code>' . e($settings['api_url']) . '</code>' : $notSet !!}</dd>
                </div>
                <div>
                    <dt>Supplier Code</dt>
                    <dd>{!! $settings['supplier_code'] ? '<strong>' . e($settings['supplier_code']) . '</strong>' : $notSet !!}</dd>
                </div>
                <div>
                    <dt>Mercato</dt>
                    <dd>
                        @if($settings['country_language_id'])
                            <strong>{{ $settings['market'] ?: 'Mercato non riconosciuto' }}</strong>
                            <small>Country Language ID {{ $settings['country_language_id'] }}</small>
                        @else
                            {!! $notSet !!}
                        @endif
                    </dd>
                </div>
            </dl>

            <h4 class="cx-subhead">Chiavi</h4>
            <ul class="cx-status">
                @foreach($keys as $k)
                    <li>
                        <span class="cx-status-icon"><i class="bi bi-key"></i></span>
                        <span class="cx-status-text">
                            <strong>{{ $k['label'] }}</strong>
                            <small>{{ $k['note'] }} · <code>{{ $k['env'] }}</code></small>
                        </span>
                        @if($k['set'])
                            <span class="cx-pill cx-pill--ok"><i class="bi bi-check-circle-fill"></i> Configurata</span>
                        @else
                            <span class="cx-pill cx-pill--todo"><i class="bi bi-circle"></i> Da configurare</span>
                        @endif
                    </li>
                @endforeach
            </ul>
            <p class="cx-note"><i class="bi bi-shield-lock"></i> Il contenuto delle chiavi non viene mai mostrato: si modificano solo nel file .env del server.</p>
        </section>

        {{-- ===== Test connessione ===== --}}
        <section class="cx-section cx-grid-half cx-test">
            <div class="cx-card-head">
                <i class="bi bi-plug"></i>
                <div>
                    <h3>Test connessione API</h3>
                    <p>Esegue una chiamata di sola lettura alla libreria domande Cint e ne verifica l'esito</p>
                </div>
            </div>

            <button type="button" class="cx-btn" id="cxTestBtn" @if($missing) disabled @endif>
                <i class="bi bi-play-circle"></i> <span>Test connessione API</span>
            </button>

            <div class="cx-result cx-result--idle" id="cxTestResult" aria-live="polite">
                @if($missing)
                    <i class="bi bi-exclamation-circle"></i>
                    <div>
                        <strong>Test non disponibile</strong>
                        <p>Nel file .env manca {{ implode(', ', $missing) }}.</p>
                    </div>
                @else
                    <i class="bi bi-info-circle"></i>
                    <div>
                        <strong>Nessun test eseguito</strong>
                        <p>Premi il pulsante per verificare che la chiave venga accettata dalle API Cint.</p>
                    </div>
                @endif
            </div>
        </section>
    </div>

    {{-- ===== Servizi non ancora configurati ===== --}}
    <div class="cx-grid">
        <section class="cx-section cx-grid-half">
            <div class="cx-card-head">
                <i class="bi bi-rss"></i>
                <div>
                    <h3>Opportunities Feed</h3>
                    <p>Ricezione delle nuove opportunità di sondaggio da proporre ai nostri panel</p>
                </div>
                <span class="cx-pill cx-pill--muted cx-ms-auto">Non configurato</span>
            </div>
            <p class="cx-info">Sarà attivato in una fase successiva: richiede la sottoscrizione al feed e un endpoint che riceva le opportunità.</p>
        </section>
        <section class="cx-section cx-grid-half">
            <div class="cx-card-head">
                <i class="bi bi-clipboard-check"></i>
                <div>
                    <h3>Respondent Outcomes v2</h3>
                    <p>Esiti dei panelisti inviati a Cint: complete, screenout, quotafull</p>
                </div>
                <span class="cx-pill cx-pill--muted cx-ms-auto">Non configurato</span>
            </div>
            <p class="cx-info">Sarà attivato in una fase successiva, insieme agli entry link firmati con la Hash Key.</p>
        </section>
    </div>

</div>
@endsection

@section('scripts')
<script>
    window.CINT_EXCHANGE = { testUrl: @json(route('cintExchange.testConnection')) };
</script>
<script src="{{ asset('js/cintExchange.js') }}?v={{ @filemtime(public_path('js/cintExchange.js')) }}"></script>
@endsection
