@extends('layouts.main')

@section('page-subtitle', 'Cint Exchange · esiti comunicati da Cint e casi da verificare')

@section('head')
<link rel="stylesheet" href="{{ asset('css/cintExchange.css') }}?v={{ @filemtime(public_path('css/cintExchange.css')) }}">
<link rel="stylesheet" href="{{ asset('css/cintExchangeOpportunita.css') }}?v={{ @filemtime(public_path('css/cintExchangeOpportunita.css')) }}">
<link rel="stylesheet" href="{{ asset('css/cintExchangeEsiti.css') }}?v={{ @filemtime(public_path('css/cintExchangeEsiti.css')) }}">
@endsection

@php
    $browser = \App\Services\CintExchange\CintOutcomeBrowser::class;
    $options = function (array $list, $selected, $all = null) {
        $html = $all !== null ? '<option value="">' . e($all) . '</option>' : '';
        foreach ($list as $k => $label) {
            $html .= '<option value="' . e($k) . '"' . ((string) $k === (string) $selected ? ' selected' : '') . '>' . e(is_array($label) ? $label[0] : $label) . '</option>';
        }
        return $html;
    };
@endphp

@section('content')
<div class="container-fluid cx-page">

    <section class="cx-section">
        <div class="cx-head">
            <div class="cx-head-icon"><i class="bi bi-clipboard-check"></i></div>
            <div class="cx-head-text">
                <h2 class="cx-title">Esiti e verifiche</h2>
                <div class="cx-subtitle">Esiti delle interviste comunicati da Cint, confrontati con quelli registrati da Millebytes</div>
            </div>
            <div class="cxs-actions">
                <button type="button" class="cxo-link-btn cxs-refresh" id="cxeRefresh"><i class="bi bi-arrow-clockwise"></i> Aggiorna</button>
            </div>
        </div>
        @include('partials.cint-exchange-tabs')
    </section>

    {{-- ===== Contatori (indipendenti dai filtri) ===== --}}
    <section class="cx-section">
        <div class="cx-kpis cxo-kpis">
            <div class="cx-kpi">
                <i class="bi bi-people cx-kpi-icon cxo-kpi-icon"></i>
                <div>
                    <div class="cx-kpi-label">Sessioni ricevute</div>
                    <div class="cx-kpi-value cxo-kpi-value" data-cxe-kpi="sessions">–</div>
                    <div class="cx-kpi-caption"><span data-cxe-kpi="identified">–</span> con iscritto identificato</div>
                </div>
            </div>
            <div class="cx-kpi">
                <i class="bi bi-check2-circle cx-kpi-icon cxo-kpi-icon"></i>
                <div>
                    <div class="cx-kpi-label">Complete per Cint</div>
                    <div class="cx-kpi-value cxo-kpi-value" data-cxe-kpi="completes">–</div>
                    <div class="cx-kpi-caption">Secondo l'ultimo esito comunicato</div>
                </div>
            </div>
            <div class="cx-kpi">
                <i class="bi bi-coin cx-kpi-icon cxo-kpi-icon"></i>
                <div>
                    <div class="cx-kpi-label">Bytes accreditati</div>
                    <div class="cx-kpi-value cxo-kpi-value" data-cxe-kpi="bytes">–</div>
                    <div class="cx-kpi-caption">Interviste accreditate: <span data-cxe-kpi="credited">–</span></div>
                </div>
            </div>
            <div class="cx-kpi">
                <i class="bi bi-exclamation-diamond cx-kpi-icon cxo-kpi-icon"></i>
                <div>
                    <div class="cx-kpi-label">Casi da verificare</div>
                    <div class="cx-kpi-value cxo-kpi-value" data-cxe-kpi="open">–</div>
                    <div class="cx-kpi-caption">In attesa del redirect: <span data-cxe-kpi="scheduled">–</span></div>
                </div>
            </div>
        </div>
    </section>

    {{-- ===== Schede e filtri ===== --}}
    <section class="cx-section">
        <div class="nav cxo-tabs cxe-tabs" role="tablist" aria-label="Esiti e verifiche">
            @foreach($tabs as $k => $label)
                <button type="button" class="nav-link {{ $tab === $k ? 'active' : '' }}" role="tab" id="cxeTab-{{ $k }}" data-cxe-tab="{{ $k }}"
                        aria-selected="{{ $tab === $k ? 'true' : 'false' }}" aria-controls="cxeList">
                    {{ $label }} @if($k === 'verifiche')<span class="cxo-count" data-cxe-kpi="pending" title="Casi pendenti">–</span>@endif
                </button>
            @endforeach
        </div>

        <form class="cxo-filters" data-cxe-form="esiti" autocomplete="off" onsubmit="return false;" @if($tab !== 'esiti') hidden @endif>
            <div class="cxo-field cxo-field--search">
                <label for="cxeQ">Cerca</label>
                <div class="cxo-search"><i class="bi bi-search"></i>
                    <input type="search" id="cxeQ" name="q" class="form-control" maxlength="128" value="{{ $outcomes['q'] }}" placeholder="Survey ID, UID o sessione Cint">
                </div>
            </div>
            <div class="cxo-field cxe-field"><label for="cxeCint">Esito Cint</label>
                <select id="cxeCint" name="esito_cint" class="form-select">{!! $options($browser::CATEGORIES, $outcomes['esito_cint'], 'Tutti') !!}</select></div>
            <div class="cxo-field cxe-field"><label for="cxeMb">Esito Millebytes</label>
                <select id="cxeMb" name="esito_mb" class="form-select">{!! $options($browser::LOCAL_OUTCOMES + ['nessuno' => 'Non registrato'], $outcomes['esito_mb'], 'Tutti') !!}</select></div>
            <div class="cxo-field cxe-field"><label for="cxeCredit">Bytes</label>
                <select id="cxeCredit" name="accredito" class="form-select">{!! $options($browser::CREDITS, $outcomes['accredito'], 'Tutti') !!}</select></div>
            <div class="cxo-field cxe-field"><label for="cxeId">Iscritto</label>
                <select id="cxeId" name="identificazione" class="form-select">{!! $options($browser::IDENTIFICATIONS, $outcomes['identificazione'], 'Tutti') !!}</select></div>
            <div class="cxe-dates">
                <div class="cxo-field cxe-field"><label for="cxeDal">Aggiornata dal</label>
                <input type="date" id="cxeDal" name="dal" class="form-control" value="{{ $outcomes['dal'] }}"></div>
                <div class="cxo-field cxe-field"><label for="cxeAl">al</label>
                <input type="date" id="cxeAl" name="al" class="form-control" value="{{ $outcomes['al'] }}"></div>
            </div>
            <input type="hidden" name="dir" value="{{ $outcomes['dir'] }}">
            <button type="button" class="cxo-reset" data-cxe-reset><i class="bi bi-x-circle"></i> Azzera filtri</button>
        </form>

        <form class="cxo-filters" data-cxe-form="verifiche" autocomplete="off" onsubmit="return false;" @if($tab !== 'verifiche') hidden @endif>
            <div class="cxo-field cxo-field--search">
                <label for="cxvQ">Cerca</label>
                <div class="cxo-search"><i class="bi bi-search"></i>
                    <input type="search" id="cxvQ" name="q" class="form-control" maxlength="128" value="{{ $reviews['q'] }}" placeholder="Survey ID, UID o sessione Cint">
                </div>
            </div>
            <div class="cxo-field cxe-field cxe-field--wide"><label for="cxvTipo">Tipologia di anomalia</label>
                <select id="cxvTipo" name="tipo" class="form-select" data-cxe-types>{!! $options($browser::REVIEW_TYPES, $reviews['tipo'], 'Tutte') !!}</select></div>
            <div class="cxo-field cxe-field cxe-field--wide"><label for="cxvStato">Stato</label>
                <select id="cxvStato" name="stato" class="form-select" data-default="pendenti">{!! $options($browser::REVIEW_STATES, $reviews['stato']) !!}</select></div>
            <div class="cxe-dates">
                <div class="cxo-field cxe-field"><label for="cxvDal">Ricevuta dal</label>
                <input type="date" id="cxvDal" name="dal" class="form-control" value="{{ $reviews['dal'] }}"></div>
                <div class="cxo-field cxe-field"><label for="cxvAl">al</label>
                <input type="date" id="cxvAl" name="al" class="form-control" value="{{ $reviews['al'] }}"></div>
            </div>
            <input type="hidden" name="dir" value="{{ $reviews['dir'] }}">
            <button type="button" class="cxo-reset" data-cxe-reset><i class="bi bi-x-circle"></i> Azzera filtri</button>
        </form>

        <div class="cxo-toolbar">
            <div class="cxo-status" id="cxeStatus" aria-live="polite"></div>
            <div class="cxo-toolbar-right">
                <label class="cxo-perpage" for="cxePerPage">Righe per pagina
                    <select id="cxePerPage" class="form-select form-select-sm">{!! $options(array_combine($browser::PER_PAGE_OPTIONS, $browser::PER_PAGE_OPTIONS), ($tab === 'esiti' ? $outcomes : $reviews)['per_pagina']) !!}</select>
                </label>
            </div>
        </div>
        <p class="cxo-note cxe-readonly" data-cxe-only="verifiche" @if($tab !== 'verifiche') hidden @endif>
            <i class="bi bi-info-circle"></i> {{ $canClose ? ($canCredit ? 'Dal dettaglio puoi chiudere i casi da verificare e autorizzare l\'accredito delle complete non accreditate e delle riconciliazioni positive.' : 'Dal dettaglio puoi chiudere i casi da verificare. L\'accredito manuale non è ancora abilitato.') . ' Nessuno storno è disponibile.' : 'Sola consultazione: il tuo ruolo non consente di chiudere le verifiche.' }}
        </p>
    </section>

    <div id="cxeList" class="cxo-list" role="tabpanel" data-tab="{{ $tab }}" data-page="{{ ($tab === 'esiti' ? $outcomes : $reviews)['page'] }}">
        <div class="cx-section cxo-loading"><i class="bi bi-arrow-repeat"></i> Caricamento…</div>
    </div>
</div>

<div class="modal fade" id="cxeModal" tabindex="-1" aria-labelledby="cxeModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content cxo-modal">
            <div class="modal-header">
                <div class="cxo-modal-head">
                    <div class="cxo-modal-kicker">Sessione Cint</div>
                    <h5 class="modal-title" id="cxeModalTitle">Comunicazioni ricevute</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body" id="cxeModalBody" aria-live="polite"></div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
    window.CINT_ESITI = {
        dataUrl: @json(route('cintExchange.esiti.dati')),
        overdueUrl: @json(route('cintExchange.esiti.scadute')),
        detailUrl: @json(url('/cintExchange/esiti/comunicazioni')),
        reviewUrl: @json(url('/cintExchange/esiti/verifiche')),
        pageUrl: @json(route('cintExchange.esiti')),
        csrf: @json(csrf_token())
    };
</script>
<script src="{{ asset('js/cintExchangeEsiti.js') }}?v={{ @filemtime(public_path('js/cintExchangeEsiti.js')) }}"></script>
@endsection
