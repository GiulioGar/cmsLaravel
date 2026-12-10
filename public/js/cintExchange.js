/* Cint Exchange - Configurazione: test connessione API */
(function () {
    'use strict';

    var btn = document.getElementById('cxTestBtn');
    var box = document.getElementById('cxTestResult');
    if (!btn || !box || !window.CINT_EXCHANGE) {
        return;
    }

    var tokenMeta = document.querySelector('meta[name="csrf-token"]');

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function render(kind, title, message, meta) {
        var icons = { ok: 'bi-check-circle-fill', error: 'bi-x-circle-fill', loading: 'bi-arrow-repeat', idle: 'bi-info-circle' };
        box.className = 'cx-result cx-result--' + kind;
        box.innerHTML = '<i class="bi ' + icons[kind] + '"></i><div><strong>' + esc(title) + '</strong><p>' + esc(message) + '</p>' +
            (meta ? '<small>' + esc(meta) + '</small>' : '') + '</div>';
    }

    function metaLine(r) {
        var parts = [];
        if (r.checked_at) { parts.push('Verificato il ' + r.checked_at); }
        if (r.http_status) { parts.push('HTTP ' + r.http_status); }
        if (r.duration_ms != null) { parts.push(r.duration_ms + ' ms'); }
        return parts.join(' · ');
    }

    btn.addEventListener('click', function () {
        btn.disabled = true;
        render('loading', 'Test in corso…', 'Chiamata alle API Cint in corso, attendere qualche secondo.');

        fetch(window.CINT_EXCHANGE.testUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': tokenMeta ? tokenMeta.getAttribute('content') : ''
            }
        }).then(function (res) {
            if (res.status === 419) {
                throw new Error('La sessione è scaduta: ricarica la pagina ed esegui di nuovo il test.');
            }
            if (res.status === 429) {
                throw new Error('Troppi test ravvicinati: attendi un minuto e riprova.');
            }
            if (res.redirected || !res.ok) {
                throw new Error('Il CMS non ha completato la richiesta (HTTP ' + res.status + '): verifica di essere ancora collegato.');
            }
            return res.json();
        }).then(function (r) {
            render(r.ok ? 'ok' : 'error', r.ok ? 'Connessione riuscita' : 'Connessione non riuscita', r.message, metaLine(r));
        }).catch(function (e) {
            render('error', 'Test non completato', e && e.message ? e.message : 'Errore imprevisto.');
        }).then(function () {
            btn.disabled = false;
        });
    });
})();
