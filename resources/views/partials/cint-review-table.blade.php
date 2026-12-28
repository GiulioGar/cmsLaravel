{{-- Scheda Verifiche manuali: $page (CintOutcomeBrowser::reviews), $filters --}}
@php
    $browser = \App\Services\CintExchange\CintOutcomeBrowser::class;
    $clock = \App\Services\CintExchange\CintClock::class;
@endphp
@if(!count($page->items()))
    <div class="cx-section">
        <div class="cx-empty">
            <div class="cx-empty-icon"><i class="bi bi-clipboard-check"></i></div>
            <strong>Nessun caso da mostrare</strong>
            <p>Non ci sono anomalie corrispondenti ai filtri impostati.</p>
        </div>
    </div>
@else
    <div class="cx-section cxo-table-wrap">
        <div class="table-responsive">
            <table class="table table-sm align-middle cxo-table cxe-table mb-0">
                <thead>
                    <tr>
                        <th scope="col">Caso</th>
                        <th scope="col">Tipologia di anomalia</th>
                        <th scope="col">Stato</th>
                        <th scope="col">Survey</th>
                        <th scope="col">UID</th>
                        <th scope="col">Esito Cint</th>
                        <th scope="col">Esito Millebytes</th>
                        <th scope="col" class="text-end">Bytes accreditati</th>
                        @include('partials.cint-outcome-date-head', ['label' => 'Ricevuta'])
                        <th scope="col" class="text-end"><span class="visually-hidden">Dettaglio</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($page->items() as $r)
                        @php
                            $type = $browser::REVIEW_TYPES[$r->review_type] ?? [$r->review_type, ''];
                            $state = $browser::REVIEW_STATUS_LABELS[(int) $r->review_status] ?? [$r->review_status, 'muted'];
                        @endphp
                        <tr data-cxe-row="{{ $r->id }}">
                            <td class="cxo-col-id" title="Sessione {{ $r->respondent_id }}">#{{ $r->id }}</td>
                            <td class="cxe-type"><strong>{{ $type[0] }}</strong><small>{{ $type[1] }}</small>
                                @if($r->review_type === 'reversal_review' && $r->identity_status !== 'matched')<small>Messaggio non identificato, ma la sessione era associata a un invito accreditato</small>@endif
                                @if($r->reconciliation_reason)<small>Motivo Cint: {{ $r->reconciliation_reason }}</small>@endif
                            </td>
                            <td class="cxe-state">
                                <span class="cx-pill cxo-pill-xs cx-pill--{{ $state[1] }}">{{ $state[0] }}</span>
                                @if((int) $r->review_status === 1)<small>fino alle {{ $clock::display($r->review_due_at, 'H:i') }}</small>@endif
                                @if((int) $r->review_status === 3)<small>{{ \App\Services\CintExchange\CintRespondentOutcomeStore::resolutionLabel($r->review_resolution) }}</small><small>{{ $r->operator_name ?: 'operatore ' . $r->reviewed_by }}, {{ $clock::display($r->reviewed_at) }}</small>@endif
                            </td>
                            <td class="cxs-survey">@include('partials.cint-outcome-cell', ['cell' => 'survey'])</td>
                            <td>@include('partials.cint-outcome-cell', ['cell' => 'uid'])</td>
                            <td>@include('partials.cint-outcome-cell', ['cell' => 'cint'])</td>
                            <td>@include('partials.cint-outcome-cell', ['cell' => 'local'])</td>
                            <td class="text-end cxo-num">@include('partials.cint-outcome-cell', ['cell' => 'bytes'])</td>
                            <td class="cxo-num">{{ $clock::display($r->received_at, 'd/m/Y') }}<small>{{ $clock::display($r->received_at, 'H:i') }}</small></td>
                            <td class="text-end cxe-actions">
                                @if($canClose && (int) $r->review_status === 2)
                                    <button type="button" class="cxo-btn-icon" data-cxe-detail="{{ $r->id }}" data-cxe-close title="Chiudi verifica"
                                            aria-label="Chiudi la verifica del caso {{ $r->id }}"><i class="bi bi-check2-square"></i></button>
                                @endif
                                <button type="button" class="cxo-btn-icon" data-cxe-detail="{{ $r->id }}" title="Comunicazioni ricevute"
                                        aria-label="Comunicazioni ricevute per il caso {{ $r->id }}"><i class="bi bi-layout-text-sidebar-reverse"></i></button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @include('partials.cint-opportunity-pager', ['page' => $page, 'pagerLabels' => ['caso', 'casi']])
@endif
