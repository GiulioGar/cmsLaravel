{{-- Elenco di "Controllo Quote": $rows da FieldControlController::getQuotaData(), $totaleContatti per l'IR --}}
@if($rows->isEmpty())
    <div class="fc-empty-inline">
        <div class="fc-empty-icon sm"><i class="fas fa-layer-group"></i></div>
        <div>
            <div class="fc-empty-title sm">Quote non impostate</div>
            <div class="fc-empty-subtitle sm">Imposta le quote per visualizzare il controllo avanzamento.</div>
        </div>
    </div>
@else
    @php
        // il totale resta fissato in alto, le quote scorrono sotto con le stesse colonne
        list($totalRows, $quotaRows) = $rows->partition(function ($quota) {
            return $quota->quota === 'Interviste Totali';
        });
    @endphp
    <div class="cq-list" role="table" aria-label="Avanzamento quote" tabindex="0">
        <div class="cq-sticky">
            <div class="cq-row cq-head" role="row">
                <span role="columnheader">Quota</span>
                <span role="columnheader">Entrate / Totale</span>
                <span role="columnheader">IR</span>
                <span role="columnheader">Missing</span>
            </div>
            @foreach ($totalRows as $quota)
                @include('partials.field-quota-row', ['isTotal' => true, 'position' => 0])
            @endforeach
        </div>
        @foreach ($quotaRows as $quota)
            @include('partials.field-quota-row', ['isTotal' => false, 'position' => min($loop->iteration, 12)])
        @endforeach
    </div>
@endif
