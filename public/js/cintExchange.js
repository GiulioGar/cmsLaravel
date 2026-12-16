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

/* Cint Exchange - Configurazione: parametri dell'incentivo (salvataggio AJAX, nessun reload) */
(function () {
    'use strict';

    var form = document.getElementById('cxIncentiveForm');
    if (!form || !window.CINT_EXCHANGE || !window.CINT_EXCHANGE.incentiveUrl) {
        return;
    }

    var btn = document.getElementById('cxIncentiveSave');
    var feedback = document.getElementById('cxIncentiveFeedback');
    var meta = document.getElementById('cxIncentiveMeta');
    var examples = document.getElementById('cxIncentiveExamples');
    var tokenMeta = document.querySelector('meta[name="csrf-token"]');

    function showFeedback(kind, text) {
        feedback.hidden = false;
        feedback.className = 'cx-incentive-feedback cx-incentive-feedback--' + kind;
        feedback.textContent = text;
    }

    function clearErrors() {
        form.querySelectorAll('[data-cx-error]').forEach(function (el) { el.hidden = true; el.textContent = ''; });
        form.querySelectorAll('.cx-field.is-invalid').forEach(function (el) { el.classList.remove('is-invalid'); });
    }

    function showErrors(errors) {
        Object.keys(errors || {}).forEach(function (key) {
            var field = form.querySelector('[data-cx-field="' + key + '"]');
            var el = form.querySelector('[data-cx-error="' + key + '"]');
            if (field) { field.classList.add('is-invalid'); }
            if (el) { el.textContent = errors[key]; el.hidden = false; }
        });
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        clearErrors();
        btn.disabled = true;
        showFeedback('loading', 'Salvataggio in corso…');

        var body = new URLSearchParams(new FormData(form));
        fetch(window.CINT_EXCHANGE.incentiveUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': tokenMeta ? tokenMeta.getAttribute('content') : ''
            },
            body: body
        }).then(function (res) {
            if (res.status === 419) { throw new Error('La sessione è scaduta: ricarica la pagina e salva di nuovo.'); }
            if (res.status === 429) { throw new Error('Troppi salvataggi ravvicinati: attendi un minuto e riprova.'); }
            if (res.redirected) { throw new Error('Sessione non più valida: effettua di nuovo l\'accesso.'); }
            return res.json().then(function (data) { return { status: res.status, data: data }; });
        }).then(function (r) {
            if (!r.data || !r.data.ok) {
                showErrors(r.data && r.data.errors);
                showFeedback('error', (r.data && r.data.message) || ('Salvataggio non riuscito (HTTP ' + r.status + ').'));
                return;
            }
            var inc = r.data.incentive || {};
            ['percent', 'usd_eur_rate', 'min_bytes', 'max_bytes', 'min_margin_per_1000'].forEach(function (key) {
                var input = form.querySelector('[name="' + key + '"]');
                var src = form.querySelector('[data-cx-source="' + key + '"]');
                if (input && inc[key] != null) { input.value = String(inc[key]).replace('.', ','); }
                if (src) { src.textContent = 'salvato dal CMS'; }
            });
            if (meta && r.data.meta_text) { meta.textContent = r.data.meta_text; }
            if (examples && r.data.examples_html != null) { examples.innerHTML = r.data.examples_html; }
            showFeedback('ok', r.data.message);
        }).catch(function (err) {
            showFeedback('error', err && err.message ? err.message : 'Errore imprevisto.');
        }).then(function () {
            btn.disabled = false;
        });
    });
})();
