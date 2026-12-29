{{-- Tabella di "Controllo Quote": $rows da FieldControlController::getQuotaData(), $totaleContatti per l'IR --}}
<div class="table-responsive quota-table-container" style="max-height: 350px; overflow-y: auto;">
    <table class="table table-sm quota-table-modern align-middle mb-0">
        <thead class="sticky-header quota-table-head">
            <tr>
                <th><i class="fa-solid fa-layer-group me-1"></i>Quota</th>
                <th class="text-center"><i class="fa-solid fa-bullseye me-1"></i>Totale</th>
                <th class="text-center"><i class="fa-solid fa-arrow-trend-up me-1"></i>Entrate / IR</th>
                <th class="text-center"><i class="fa-solid fa-triangle-exclamation me-1"></i>Missing</th>
            </tr>
        </thead>
        <tbody>
        @if($rows->isEmpty())
            <tr>
                <td colspan="4" class="p-0">
                    <div class="fc-empty-inline">
                        <div class="fc-empty-icon sm">
                            <i class="fas fa-layer-group"></i>
                        </div>
                        <div>
                            <div class="fc-empty-title sm">Quote non impostate</div>
                            <div class="fc-empty-subtitle sm">
                                Imposta le quote per visualizzare il controllo avanzamento.
                            </div>
                        </div>
                    </div>
                </td>
            </tr>
        @else
            @foreach ($rows as $quota)
@php
    $totale = (int) $quota->totale;
    $entrate = (int) $quota->entrate;
    $missing = (int) $quota->missing;
    $quotaLabel = (string) $quota->quota;

    $isTotalRow = $quotaLabel === 'Interviste Totali';

    $irPercent = 0;
    if ($entrate > 0 && $totaleContatti > 0) {
        $irPercent = round(($entrate / $totaleContatti) * 100, 1);
    }
@endphp

<tr class="quota-row {{ $isTotalRow ? 'quota-row-total' : '' }}">
    <td>
        <div class="quota-name-wrap">
            <div class="quota-name">
                <span>{{ $quotaLabel }}</span>
                @if(!empty($quota->quota_tooltip))
                    <span class="quota-name-help"
                        data-bs-toggle="tooltip"
                        data-bs-html="true"
                        data-bs-custom-class="quota-tooltip"
                        title="{{ $quota->quota_tooltip }}">
                        <i class="fa-solid fa-circle-info"></i>
                    </span>
                @endif
            </div>
        </div>
    </td>

    <td class="text-center">
        <span class="quota-total-pill">
            {{ $totale }}
        </span>
    </td>

    <td class="text-center">
        <div class="quota-entrate-inline-row">
            <span class="quota-entrate-pill {{ $entrate <= 0 ? 'is-zero' : '' }}">
                @if($entrate > 0)
                    <i class="fas fa-check-circle me-1"></i>
                @else
                    <i class="fas fa-minus-circle me-1"></i>
                @endif
                {{ $entrate }}
            </span>

            <span class="quota-entrate-percent-pill {{ $entrate > 0 ? 'is-positive' : 'is-zero' }}">
                {{ $irPercent > 0 ? number_format($irPercent, 1) : '0' }}%
            </span>
        </div>
    </td>

    <td class="text-center">
        @if ($missing > 0)
            <span class="quota-missing-pill is-danger">
                <i class="fas fa-exclamation-circle me-1"></i>{{ $missing }}
            </span>
        @else
            <span class="quota-missing-pill is-ok">
                <i class="fas fa-check me-1"></i>0
            </span>
        @endif
    </td>
</tr>
            @endforeach
        @endif
        </tbody>
    </table>
</div>
