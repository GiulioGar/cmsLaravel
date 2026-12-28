{{-- Elenco campioni: $batches (CintSampleBatchService::recent), $ready --}}
@php
    $num = function ($v) { return number_format((float) $v, 0, ',', '.'); };
    $tone = [1 => 'ok', 2 => 'ok', 3 => 'ok', 8 => 'muted', 9 => 'muted'];
@endphp
@if(!$ready)
    <p class="cxs-small cxs-muted"><i class="bi bi-database-x"></i> Le tabelle dei campioni non sono ancora state create.</p>
@elseif(!$batches)
    <div class="cx-empty">
        <div class="cx-empty-icon"><i class="bi bi-box-seam"></i></div>
        <strong>Nessun campione</strong>
        <p>Esegui una simulazione e premi "Prepara campione".</p>
    </div>
@else
    <div class="table-responsive">
        <table class="table table-sm align-middle cxo-table cxs-table mb-0">
            <thead>
                <tr>
                    <th scope="col">Campione</th>
                    <th scope="col">Creato il</th>
                    <th scope="col">Stato</th>
                    <th scope="col" class="text-end">Opportunità</th>
                    <th scope="col" class="text-end">Iscritti</th>
                    <th scope="col" class="text-end"><span class="visually-hidden">Azioni</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach($batches as $b)
                    <tr data-cxb-row="{{ $b['id'] }}">
                        <td><strong>#{{ $b['id'] }}</strong></td>
                        <td class="cxo-num">{{ \App\Services\CintExchange\CintClock::display($b['created_at'], 'd/m/Y H:i') }}</td>
                        <td>
                            <span class="cx-pill cx-pill--{{ $tone[$b['status']] ?? 'muted' }} cxo-pill-xs">{{ $b['status_label'] }}</span>
                            @if($b['expires_at'])<small class="cxs-muted">scade alle {{ \App\Services\CintExchange\CintClock::display($b['expires_at'], 'H:i') }}</small>@endif
                            @if($b['export_count'] > 0)<small class="cxs-muted">esportato {{ $b['export_count'] === 1 ? '1 volta' : $b['export_count'] . ' volte' }}, l'ultima il {{ \App\Services\CintExchange\CintClock::display($b['exported_at'], 'd/m H:i') }}</small>@endif
                            @if($b['sent_at'])<small class="cxs-muted">invio confermato il {{ \App\Services\CintExchange\CintClock::display($b['sent_at'], 'd/m H:i') }}</small>@endif
                            @if(!$b['open'] && $b['closed_at'])<small class="cxs-muted">il {{ \App\Services\CintExchange\CintClock::display($b['closed_at'], 'd/m H:i') }}</small>@endif
                        </td>
                        <td class="text-end cxo-num">{{ $num($b['surveys_count']) }}</td>
                        <td class="text-end cxo-num" title="{{ $b['open'] ? 'Prenotati ora / preparati' : ($b['status'] === 3 ? 'Inviti confermati' : 'Preparati (prenotazioni liberate)') }}">
                            {{ $b['open'] ? $num($b['reserved']) . ' / ' : '' }}{{ $num($b['invites_count']) }}
                        </td>
                        <td class="text-end cxb-actions">
                            <button type="button" class="cxo-link-btn" data-cxb-detail="{{ $b['id'] }}"><i class="bi bi-list-ul"></i> Dettaglio</button>
                            @if($b['open'])
                                <button type="button" class="cxo-link-btn" data-cxb-export="{{ $b['id'] }}"><i class="bi bi-filetype-csv"></i> {{ $b['export_count'] > 0 ? 'Esporta di nuovo' : 'Esporta CSV / Copia' }}</button>
                            @endif
                            @if($b['status'] === 2)
                                <button type="button" class="cxo-link-btn" data-cxb-confirm="{{ $b['id'] }}" aria-expanded="false"><i class="bi bi-send-check"></i> Conferma invio</button>
                            @endif
                            @if($b['status'] === 1)
                                <button type="button" class="cxo-link-btn cxb-cancel" data-cxb-cancel="{{ $b['id'] }}"><i class="bi bi-x-circle"></i> Annulla</button>
                            @endif
                        </td>
                    </tr>
                    <tr class="cxb-detail-row" data-cxb-detail-row="{{ $b['id'] }}" hidden><td colspan="6"></td></tr>
                    <tr class="cxb-export-row" data-cxb-export-row="{{ $b['id'] }}" hidden><td colspan="6"></td></tr>
                    @if($b['status'] === 2)
                        <tr class="cxb-detail-row" data-cxb-confirm-row="{{ $b['id'] }}" hidden><td colspan="6">@include('partials.cint-sample-confirm', ['b' => $b])</td></tr>
                    @endif
                @endforeach
            </tbody>
        </table>
    </div>
    <p class="cxs-small cxs-muted cxb-note">CSV e Copia hanno lo stesso contenuto e link individuali stabili: esportare di nuovo non cambia i link e non invia email. Ultimi 20 campioni. Le prenotazioni scadute vengono liberate automaticamente quando si consulta o si prepara un campione.</p>
@endif
