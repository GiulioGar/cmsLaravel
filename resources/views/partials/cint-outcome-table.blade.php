{{-- Scheda Esiti: $page (CintOutcomeBrowser::sessions), $filters --}}
@php $clock = \App\Services\CintExchange\CintClock::class; @endphp
@if(!count($page->items()))
    <div class="cx-section">
        <div class="cx-empty">
            <div class="cx-empty-icon"><i class="bi bi-inbox"></i></div>
            <strong>Nessuna sessione da mostrare</strong>
            <p>Le sessioni compaiono quando Cint comunica gli esiti. Se hai impostato dei filtri, prova ad azzerarli.</p>
        </div>
    </div>
@else
    <div class="cx-section cxo-table-wrap">
        <div class="table-responsive">
            <table class="table table-sm align-middle cxo-table cxe-table mb-0">
                <thead>
                    <tr>
                        <th scope="col">Sessione Cint</th>
                        <th scope="col">Survey</th>
                        <th scope="col">UID</th>
                        <th scope="col">Ultimo esito Cint</th>
                        <th scope="col">Esito Millebytes</th>
                        <th scope="col" class="text-end">Bytes accreditati</th>
                        @include('partials.cint-outcome-date-head', ['label' => 'Aggiornata'])
                        <th scope="col" class="text-end"><span class="visually-hidden">Dettaglio</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($page->items() as $r)
                        <tr data-cxe-row="{{ $r->last_event_id }}">
                            <td class="cxe-session">{{ $r->respondent_id }}
                                @if($r->unresolved_review_count > 0)<small class="cxo-econ-ko">{{ $r->unresolved_review_count }} {{ (int) $r->unresolved_review_count === 1 ? 'caso pendente' : 'casi pendenti' }}</small>@endif
                            </td>
                            <td class="cxs-survey">@include('partials.cint-outcome-cell', ['cell' => 'survey'])</td>
                            <td>@include('partials.cint-outcome-cell', ['cell' => 'uid'])</td>
                            <td>@include('partials.cint-outcome-cell', ['cell' => 'cint'])</td>
                            <td>@include('partials.cint-outcome-cell', ['cell' => 'local'])</td>
                            <td class="text-end cxo-num">@include('partials.cint-outcome-cell', ['cell' => 'bytes'])</td>
                            <td class="cxo-num" @if($r->last_date) title="Ultima attività dell'iscritto secondo Cint: {{ $clock::display($r->last_date) }}" @endif>
                                {{ $clock::display($r->updated_at, 'd/m/Y') }}<small>{{ $clock::display($r->updated_at, 'H:i') }}</small>
                            </td>
                            <td class="text-end">
                                <button type="button" class="cxo-btn-icon" data-cxe-detail="{{ $r->last_event_id }}" title="Comunicazioni ricevute ({{ $r->event_count }})"
                                        aria-label="Comunicazioni ricevute per la sessione {{ $r->respondent_id }}"><i class="bi bi-layout-text-sidebar-reverse"></i></button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @include('partials.cint-opportunity-pager', ['page' => $page, 'pagerLabels' => ['sessione', 'sessioni']])
@endif
