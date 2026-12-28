/* Cint Exchange - Esiti e verifiche: schede, filtri, paginazione lato server e dettaglio delle comunicazioni.
   All'apertura e con "Aggiorna" chiede al CMS di elaborare le verifiche programmate scadute, poi legge i dati. */
(function () {
    'use strict';

    var cfg = window.CINT_ESITI;
    var list = document.getElementById('cxeList');
    var status = document.getElementById('cxeStatus');
    var refresh = document.getElementById('cxeRefresh');
    var perPage = document.getElementById('cxePerPage');
    if (!cfg || !list) {
        return;
    }

    var MAX_OVERDUE_CALLS = 10;
    var tab = list.getAttribute('data-tab');
    var page = parseInt(list.getAttribute('data-page'), 10) || 1;
    var seq = 0;
    var detailSeq = 0;
    var debounce = null;
    var overdueWarning = '';

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function fmt(n) {
        return Number(n || 0).toLocaleString('it-IT');
    }

    function all(selector, root) {
        return Array.prototype.slice.call((root || document).querySelectorAll(selector));
    }

    function form() {
        return document.querySelector('[data-cxe-form="' + tab + '"]');
    }

    function request(url, options) {
        options = options || {};
        options.credentials = 'same-origin';
        options.headers = Object.assign({ 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, options.headers || {});
        return fetch(url, options).then(function (res) {
            if (res.redirected) {
                throw new Error('Sessione scaduta: accedi di nuovo al CMS.');
            }
            return res.json().catch(function () { return {}; }).then(function (json) {
                if (!res.ok) {
                    var e = new Error([403, 404, 409, 422, 503].indexOf(res.status) !== -1 && json.message
                        ? json.message : 'Il CMS non ha completato la richiesta (HTTP ' + res.status + ').');
                    e.status = res.status;
                    throw e;
                }
                return json;
            });
        });
    }

    function error(message) {
        return '<span class="is-error"><i class="bi bi-exclamation-triangle"></i> ' + esc(message || 'Errore imprevisto.') + '</span>';
    }

    function params() {
        var p = new URLSearchParams();
        p.set('scheda', tab);
        all('[name]', form()).forEach(function (el) {
            var v = String(el.value).trim();
            if (v !== '') {
                p.set(el.name, v);
            }
        });
        p.set('per_pagina', perPage.value);
        if (page > 1) {
            p.set('page', String(page));
        }
        return p;
    }

    function setCounters(c) {
        c.pending = c.open + c.scheduled;
        all('[data-cxe-kpi]').forEach(function (el) {
            el.textContent = fmt(c[el.getAttribute('data-cxe-kpi')]);
        });
        // casi pendenti per tipologia accanto a ogni voce del filtro
        all('[data-cxe-types] option').forEach(function (o) {
            if (o.value) {
                o.dataset.label = o.dataset.label || o.textContent;
                o.textContent = o.dataset.label + ' (' + fmt(c.types[o.value]) + ')';
            }
        });
    }

    function load(scroll) {
        var current = ++seq;
        var query = params().toString();
        list.classList.add('is-busy');
        return request(cfg.dataUrl + '?' + query).then(function (r) {
            if (current !== seq) {
                return;
            }
            list.innerHTML = r.html;
            page = r.page || 1;
            setCounters(r.counters);
            var labels = tab === 'esiti' ? ['sessione trovata', 'sessioni trovate'] : ['caso trovato', 'casi trovati'];
            status.innerHTML = '<strong>' + esc(fmt(r.total)) + '</strong> ' + labels[r.total === 1 ? 0 : 1] +
                ' · dati letti alle ' + esc(r.loaded_at) + (overdueWarning ? '<br>' + error(overdueWarning) : '');
            window.history.replaceState(null, '', cfg.pageUrl + '?' + params().toString());
            if (scroll) {
                list.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }).catch(function (e) {
            if (current === seq) {
                status.innerHTML = error(e.message);
                if (list.querySelector('.cxo-loading')) {
                    list.innerHTML = '';
                }
            }
        }).then(function () {
            if (current === seq) {
                list.classList.remove('is-busy');
            }
        });
    }

    /** Verifiche scadute, a blocchi. Un errore qui non impedisce la consultazione: resta un avviso. */
    function overdue(calls) {
        return request(cfg.overdueUrl, { method: 'POST', headers: { 'X-CSRF-TOKEN': cfg.csrf } }).then(function (r) {
            if (r.failed > 0) {
                overdueWarning = 'Alcune verifiche scadute non sono state aggiornate: riprova con "Aggiorna".';
            } else if (r.more && calls > 1) {
                return overdue(calls - 1);
            }
        }).catch(function () {
            overdueWarning = 'Le verifiche scadute non sono state aggiornate: riprova con "Aggiorna".';
        });
    }

    function open() {
        overdueWarning = '';
        refresh.disabled = true;
        refresh.classList.add('is-loading');
        list.classList.add('is-busy');
        overdue(MAX_OVERDUE_CALLS).then(function () { return load(); }).then(function () {
            refresh.disabled = false;
            refresh.classList.remove('is-loading');
        });
    }

    function firstPage() {
        page = 1;
        load();
    }

    // ---------------- schede e filtri ----------------
    all('[data-cxe-tab]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (btn.getAttribute('data-cxe-tab') === tab) {
                return;
            }
            tab = btn.getAttribute('data-cxe-tab');
            all('[data-cxe-tab]').forEach(function (b) {
                b.classList.toggle('active', b === btn);
                b.setAttribute('aria-selected', b === btn ? 'true' : 'false');
            });
            all('[data-cxe-form]').forEach(function (f) { f.hidden = f.getAttribute('data-cxe-form') !== tab; });
            all('[data-cxe-only]').forEach(function (el) { el.hidden = el.getAttribute('data-cxe-only') !== tab; });
            firstPage();
        });
    });

    all('[data-cxe-form]').forEach(function (f) {
        f.addEventListener('input', function (e) {
            if (e.target.name === 'q') {
                clearTimeout(debounce);
                debounce = setTimeout(firstPage, 350);
            }
        });
        f.addEventListener('change', function (e) {
            if (e.target.name !== 'q') {
                firstPage();
            }
        });
        f.querySelector('[data-cxe-reset]').addEventListener('click', function () {
            all('[name]', f).forEach(function (el) {
                el.value = el.name === 'dir' ? 'desc' : (el.getAttribute('data-default') || '');
            });
            firstPage();
        });
    });
    perPage.addEventListener('change', firstPage);
    refresh.addEventListener('click', open);

    // ---------------- pagine, ordine, dettaglio ----------------
    list.addEventListener('click', function (e) {
        var pager = e.target.closest('[data-cxo-page]');
        if (pager) {
            if (!pager.closest('.disabled') && !pager.closest('.active')) {
                page = parseInt(pager.getAttribute('data-cxo-page'), 10) || 1;
                load(true);
            }
            return;
        }
        if (e.target.closest('[data-cxe-sort]')) {
            var dir = form().querySelector('[name="dir"]');
            dir.value = dir.value === 'asc' ? 'desc' : 'asc';
            firstPage();
            return;
        }
        var btn = e.target.closest('[data-cxe-detail]');
        if (btn) {
            detail(btn.getAttribute('data-cxe-detail'), { close: btn.hasAttribute('data-cxe-close') });
        }
    });

    // ---------------- chiusura di una verifica e accredito autorizzato ----------------
    document.getElementById('cxeModalBody').addEventListener('submit', function (e) {
        var f = e.target.closest('[data-cxe-review-form]');
        if (!f) {
            return;
        }
        e.preventDefault();
        var button = f.querySelector('[type="submit"]');
        var box = f.querySelector('[data-cxe-review-error]');
        if (button.disabled) {
            return;
        }
        var id = f.getAttribute('data-cxe-review-form');
        var opened = detailSeq;
        var data = { nota: f.elements.nota.value };
        if (f.elements.motivazione) {
            data.motivazione = f.elements.motivazione.value;
        }
        if (f.elements.conferma) {
            data.conferma = f.elements.conferma.checked;
        }
        button.disabled = true;
        box.textContent = '';
        request(cfg.reviewUrl + '/' + encodeURIComponent(id) + '/' + f.getAttribute('data-cxe-action'), {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': cfg.csrf, 'Content-Type': 'application/json' },
            body: JSON.stringify(data)
        }).then(function (r) {
            return { ok: true, message: r.message };
        }, function (err) {
            if (err.status === 409) {   // caso cambiato nel frattempo: si mostra lo stato attuale
                return { ok: false, message: err.message };
            }
            button.disabled = false;
            box.textContent = err.message;
        }).then(function (notice) {
            if (!notice) {
                return;
            }
            load();
            if (opened === detailSeq) {   // nel frattempo non e' stato aperto un altro dettaglio
                detail(id, { notice: notice });
            }
        });
    });

    document.getElementById('cxeModal').addEventListener('hidden.bs.modal', function () { detailSeq++; });

    function detail(eventId, opts) {
        opts = opts || {};
        var modalEl = document.getElementById('cxeModal');
        var body = document.getElementById('cxeModalBody');
        var current = ++detailSeq;
        body.innerHTML = '<div class="cxo-loading"><i class="bi bi-arrow-repeat"></i> Caricamento…</div>';
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        request(cfg.detailUrl + '/' + encodeURIComponent(eventId)).then(function (r) {
            if (current !== detailSeq) {
                return;
            }
            var n = opts.notice;
            body.innerHTML = (n ? '<div class="cxb-feedback cxb-feedback--' + (n.ok ? 'ok' : 'error') + '" role="status">' + esc(n.message) + '</div>' : '') + r.html;
            var box = opts.close && body.querySelector('[data-cxe-close-box="' + eventId + '"]');
            if (box) {
                box.open = true;
                box.scrollIntoView({ block: 'center' });
                box.querySelector('select').focus();
            }
        }).catch(function (e) {
            if (current === detailSeq) {
                body.innerHTML = '<div class="cx-result cx-result--error"><i class="bi bi-x-circle-fill"></i><div><strong>Dettaglio non disponibile</strong><p>' + esc(e.message) + '</p></div></div>';
            }
        });
    }

    open();
})();
