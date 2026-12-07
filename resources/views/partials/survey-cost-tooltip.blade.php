{{-- Tooltip colonna Costo: shell comune survey-tooltip + griglia per panel.
     Solo div/span (il sanitizer Bootstrap rimuove <table>).
     Valori con "~" = stimati: con un solo panel esterno si ricavano dalle
     complete esterne della ricerca (totale = CPI x complete, CPI = totale / complete). --}}
@php
    $fmt = function ($v) { return '€ ' . number_format($v, 2, ',', '.'); };

    $grid = '';
    if (count($rows)) {
        $grid .= '<div class="sv-tip-grid">'
            . '<span class="sv-tip-grid-head">Panel</span>'
            . '<span class="sv-tip-grid-head">CPI</span>'
            . '<span class="sv-tip-grid-head">Totale</span>';
        foreach ($rows as $hc) {
            $cpi = $hc['cpi'] === null ? '—' : (!empty($hc['cpi_estimated']) ? '~ ' : '') . $fmt($hc['cpi']);
            $val = $hc['value'] === null ? 'Da calcolare' : (!empty($hc['value_estimated']) ? '~ ' : '') . $fmt($hc['value']);
            $grid .= '<span class="sv-tip-grid-name">' . e($hc['label']) . '</span>'
                . '<span class="sv-tip-grid-value">' . e($cpi) . '</span>'
                . '<span class="sv-tip-grid-value' . ($hc['value'] === null ? ' sv-tip-value--amber' : '') . '">' . e($val) . '</span>';
        }
        $grid .= '</div>';
    }

    $meta = [];
    if ($bytes !== null) {
        $meta[] = ['Bytes ricerca', number_format($bytes, 0, ',', '.')];
    }

    $notes = [];
    if (!empty($hasEstimated) || collect($rows)->contains(function ($r) { return !empty($r['cpi_estimated']); })) {
        $notes[] = 'I valori con ~ sono stimati dalle ' . number_format($completeExt, 0, ',', '.') . ' complete esterne della ricerca.';
    }
    if (!empty($hasPartial)) {
        $notes[] = 'Per alcuni panel è impostato solo il CPI: il totale non è calcolabile qui perché la ricerca usa più panel esterni o più paesi.';
    }
    if (!empty($hasExternal)) {
        $notes[] = ['text' => 'I costi specifici di ogni panel sono consultabili all\'interno della ricerca (Azioni rapide › Costi).', 'info' => true];
    }
@endphp
@include('partials.survey-tooltip', [
    'icon'     => 'fas fa-euro-sign',
    'tone'     => count($rows) ? 'green' : 'slate',
    'title'    => count($rows) ? 'Costo totale ' . $fmt($total) : 'Costo non disponibile',
    'subtitle' => count($rows) ? 'Dettaglio per panel' : null,
    'rows'     => $meta,
    'slot'     => $grid,
    'notes'    => $notes,
])
