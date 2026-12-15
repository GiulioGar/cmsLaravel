/* Cint Exchange - Opportunita': schede, filtri, paginazione e modale (solo letture dal CMS, nessuna API Cint) */
(function () {
    'use strict';

    var cfg = window.CINT_OPPORTUNITA;
    var form = document.getElementById('cxoFilters');
    var list = document.getElementById('cxoList');
    var status = document.getElementById('cxoStatus');
    var refreshBtn = document.getElementById('cxRefresh');
    var modalEl = document.getElementById('cxoModal');
    if (!cfg || !form || !list) {
        return;
    }

    var page = parseInt(list.getAttribute('data-page'), 10) || 1;
    var requestSeq = 0;
    var debounce = null;

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function params() {
        var p = new URLSearchParams();
        Array.prototype.forEach.call(form.elements, function (el) {
            if (el.name && String(el.value).trim() !== '') {
                p.set(el.name, String(el.value).trim());
            }
        });
        if (page > 1) {
            p.set('page', String(page));
        }
        return p;
    }

    function setKpis(k) {
        Object.keys(k || {}).forEach(function (key) {
            var el = document.querySelector('[data-kpi="' + key + '"]');
            if (el) {
                el.textContent = k[key] === '' ? ' ' : k[key];
            }
        });
    }

    function setClients(clients) {
        var sel = form.elements.cliente;
        if (!sel || !Array.isArray(clients)) {
            return;
        }
        var current = sel.value;
        var html = '<option value="">Tutti i clienti</option>';
        clients.forEach(function (c) {
            html += '<option value="' + esc(c) + '"' + (c === current ? ' selected' : '') + '>' + esc(c) + '</option>';
        });
        sel.innerHTML = html;
        sel.value = current; // un cliente non piu' presente resta filtrato finche' non si azzera
    }

    function load(opts) {
        opts = opts || {};
        var seq = ++requestSeq;
        var p = params();
        list.classList.add('is-busy');
        if (refreshBtn && opts.fromButton) {
            refreshBtn.disabled = true;
            refreshBtn.classList.add('is-loading');
        }

        fetch(cfg.listUrl + '?' + p.toString(), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (res) {
            if (res.redirected || !res.ok) {
                throw new Error('Il CMS non ha completato la richiesta (HTTP ' + res.status + '): verifica di essere ancora collegato.');
            }
            return res.json();
        }).then(function (r) {
            if (seq !== requestSeq) {
                return; // risposta superata da una richiesta piu' recente
            }
            list.innerHTML = r.html;
            page = r.page || 1;
            setKpis(r.kpis);
            setClients(r.clients);
            status.innerHTML = '<strong>' + esc(r.total) + '</strong> ' + (r.total === 1 ? 'sondaggio trovato' : 'sondaggi trovati') +
                ' · dati letti dal database alle ' + esc(r.loaded_at);
            var url = cfg.pageUrl + (p.toString() ? '?' + params().toString() : '');
            window.history.replaceState(null, '', url);
            if (opts.scroll) {
                list.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }).catch(function (e) {
            if (seq === requestSeq) {
                status.innerHTML = '<span class="is-error"><i class="bi bi-exclamation-triangle"></i> ' + esc(e.message || 'Errore imprevisto.') + '</span>';
            }
        }).then(function () {
            if (seq === requestSeq) {
                list.classList.remove('is-busy');
            }
            if (refreshBtn) {
                refreshBtn.disabled = false;
                refreshBtn.classList.remove('is-loading');
            }
        });
    }

    // ---- filtri ----
    form.addEventListener('input', function (e) {
        if (e.target.name === 'q' || e.target.type === 'number') {
            clearTimeout(debounce);
            debounce = setTimeout(function () { page = 1; load(); }, 350);
        }
    });
    form.addEventListener('change', function (e) {
        if (e.target.tagName === 'SELECT') {
            page = 1;
            load();
        }
    });
    document.getElementById('cxoReset').addEventListener('click', function () {
        form.elements.q.value = '';
        form.elements.cliente.value = '';
        form.elements.stato.value = 'attivi';
        form.elements.rpi_min.value = '';
        form.elements.loi_max.value = '';
        form.elements.ordina.value = 'rpi';
        page = 1;
        load();
    });
    if (refreshBtn) {
        refreshBtn.addEventListener('click', function () { load({ fromButton: true }); });
    }

    // ---- paginazione + apertura modale (delegazione sul contenitore) ----
    list.addEventListener('click', function (e) {
        var pager = e.target.closest('[data-cxo-page]');
        if (pager && !pager.closest('.disabled') && !pager.closest('.active')) {
            page = parseInt(pager.getAttribute('data-cxo-page'), 10) || 1;
            load({ scroll: true });
            return;
        }
        var btn = e.target.closest('[data-cxo-detail]');
        if (btn) {
            openDetail(btn.getAttribute('data-cxo-detail'), btn.getAttribute('data-cxo-account'));
        }
    });

    // ---- modale ----
    var modal = modalEl && window.bootstrap && bootstrap.Modal ? bootstrap.Modal.getOrCreateInstance(modalEl) : null;
    var body = document.getElementById('cxoModalBody');
    var title = document.getElementById('cxoModalTitle');
    var kicker = document.getElementById('cxoModalKicker');
    var detailSeq = 0;

    // tab della modale attivati a mano: l'HTML arriva via AJAX e il template AdminKit
    // puo' bloccare la delegazione degli eventi Bootstrap (stesso problema dei dropdown)
    if (body) {
        body.addEventListener('click', function (e) {
            var tab = e.target.closest('[data-bs-toggle="tab"]');
            if (tab && window.bootstrap && bootstrap.Tab) {
                e.preventDefault();
                e.stopPropagation();
                bootstrap.Tab.getOrCreateInstance(tab).show();
            }
        });
    }

    function openDetail(id, account) {
        if (!modal) {
            return;
        }
        var seq = ++detailSeq;
        title.textContent = 'Sondaggio ' + id;
        kicker.textContent = account || '';
        body.innerHTML = '<div class="cxo-loading"><i class="bi bi-arrow-repeat"></i> Caricamento dettagli e traduzione delle qualificazioni…</div>';
        modal.show();

        fetch(cfg.detailUrl + '/' + encodeURIComponent(id), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (res) {
            if (res.status === 404) {
                throw new Error('Sondaggio non più presente nel database.');
            }
            if (res.redirected || !res.ok) {
                throw new Error('Il CMS non ha completato la richiesta (HTTP ' + res.status + ').');
            }
            return res.json();
        }).then(function (r) {
            if (seq !== detailSeq) {
                return;
            }
            title.textContent = r.title;
            body.innerHTML = r.html;
        }).catch(function (e) {
            if (seq === detailSeq) {
                body.innerHTML = '<div class="cx-result cx-result--error"><i class="bi bi-x-circle-fill"></i><div><strong>Dettagli non disponibili</strong><p>' +
                    esc(e.message || 'Errore imprevisto.') + '</p></div></div>';
            }
        });
    }

    load();
})();
