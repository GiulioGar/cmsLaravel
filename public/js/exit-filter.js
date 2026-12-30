/* Quale risposta fa uscire: disegno condiviso da FieldControl (card Uscite) e Panoramica.
   Testi e righe arrivano pronti da ExitFilterService; ogni etichetta passa da esc(). */
window.ExitFilter = (function () {
    'use strict';

    function esc(v) {
        return String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', '\'': '&#39;' }[c];
        });
    }
    function num(n) { return Number(n || 0).toLocaleString('it-IT', { useGrouping: 'always' }); }

    /* Come PanoramicaDigestService::pct: 99,97% non diventa 100% e 0,02% non diventa 0% */
    function pct(share) {
        var v = Math.round(1000 * share) / 10;
        if (share < 1 && v >= 100) { v = 99.9; } else if (share > 0 && v <= 0) { v = .1; }
        return String(v).replace('.', ',') + '%';
    }

    /* Risposta, persone e percentuale (stesso markup di partials/exit-filter-rows) */
    function table(rows, note) {
        return '<div class="xf-table" role="table"><div class="xf-tr xf-th" role="row"><span role="columnheader">Risposta</span><span role="columnheader">Persone</span><span role="columnheader">%</span></div>'
            + rows.map(function (r) {
                if (r.head) { return '<p class="xf-sub">' + esc(r.head) + '</p>'; }
                return '<div class="xf-tr' + (r.hot ? ' is-hot' : '') + '" role="row" style="--v:' + (100 * r.share).toFixed(1) + '%"><span class="xf-label" role="cell">'
                    + r.labels.map(function (l) { return '<span>' + esc(l) + '</span>'; }).join('') + '</span><b role="cell">' + num(r.n) + '</b><em role="cell">' + pct(r.share) + '</em></div>';
            }).join('') + (note ? '<p class="xf-sub">' + esc(note) + '</p>' : '') + '</div>';
    }

    /* Striscia sotto il grafico con tutte le risposte; nel tooltip (brief) solo quelle che fanno uscire */
    function compact(f, status, brief) {
        if (!f) { return ''; }
        var rows = brief ? f.rows.filter(function (r) { return r.hot; }).slice(0, 5) : f.rows;
        return '<div class="xf xf-' + status + '"><p class="xf-verb">' + esc(f.title) + '</p>' + (rows.length ? table(rows, brief ? '' : f.note) : '')
            + (brief && f.rows.length > rows.length ? '<p class="xf-sub">Clicca la barra per vedere tutte le risposte.</p>' : '') + '</div>';
    }

    return { compact: compact, pct: pct };
})();
