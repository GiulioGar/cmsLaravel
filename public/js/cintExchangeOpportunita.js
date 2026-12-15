/* Cint Exchange - Opportunita': tabella/schede, filtri, ordinamento, paginazione, selezione multipla e modale.
   Solo letture dal CMS: nessuna chiamata alle API Cint, nessun campionamento o invio. */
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

    /** Campi che definiscono l'insieme dei risultati: se cambiano, la selezione si azzera. */
    var FILTER_FIELDS = ['q', 'cliente', 'stato', 'rpi_min', 'loi_max', 'ir_min', 'conv_min', 'rem_min', 'rpc_min'];
    var DEFAULT_DIR = { rpi: 'desc', rpc: 'desc', loi: 'asc', ir: 'desc', conversion: 'desc', remaining: 'desc', id: 'desc' };

    var page = parseInt(list.getAttribute('data-page'), 10) || 1;
    var requestSeq = 0;
    var debounce = null;
    var selected = {};          // survey_id => true (mantenuta tra le pagine)
    var selectedCount = 0;
    var totalFiltered = 0;
    var lastFilterKey = null;

    var sel = {
        bar: document.getElementById('cxoSelbar'),
        count: document.getElementById('cxoSelCount'),
        label: document.getElementById('cxoSelLabel'),
        page: document.getElementById('cxoSelPage'),
        all: document.getElementById('cxoSelAll'),
        allN: document.getElementById('cxoSelAllN'),
        clear: document.getElementById('cxoSelClear')
    };

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function fmt(n) {
        return Number(n || 0).toLocaleString('it-IT');
    }

    function params(withPage) {
        var p = new URLSearchParams();
        Array.prototype.forEach.call(form.elements, function (el) {
            if (el.name && String(el.value).trim() !== '') {
                p.set(el.name, String(el.value).trim());
            }
        });
        if (withPage !== false && page > 1) {
            p.set('page', String(page));
        }
        return p;
    }

    function filterKey() {
        return FILTER_FIELDS.map(function (name) {
            var el = form.elements[name];
            return el ? String(el.value).trim() : '';
        }).join('\u0001');
    }

    // ---------------- selezione ----------------
    function setSelected(id, on) {
        id = String(id);
        if (on && !selected[id]) {
            selected[id] = true;
            selectedCount++;
        } else if (!on && selected[id]) {
            delete selected[id];
            selectedCount--;
        }
    }

    function clearSelection() {
        selected = {};
        selectedCount = 0;
    }

    function pageBoxes() {
        return Array.prototype.slice.call(list.querySelectorAll('[data-cxo-select]'));
    }

    function syncSelectionUi() {
        var boxes = pageBoxes();
        var onPage = 0;
        boxes.forEach(function (b) {
            var on = !!selected[b.getAttribute('data-cxo-select')];
            b.checked = on;
            var row = b.closest('tr, .cxo-card');
            if (row) {
                row.classList.toggle('is-selected', on);
            }
            if (on) {
                onPage++;
            }
        });
        var head = list.querySelector('[data-cxo-select-page]');
        if (head) {
            head.checked = boxes.length > 0 && onPage === boxes.length;
            head.indeterminate = onPage > 0 && onPage < boxes.length;
        }

        sel.count.textContent = fmt(selectedCount);
        sel.label.textContent = selectedCount === 1 ? 'sondaggio selezionato' : 'sondaggi selezionati';
        sel.allN.textContent = fmt(totalFiltered);
        sel.bar.classList.toggle('has-selection', selectedCount > 0);
        sel.clear.disabled = selectedCount === 0;
        sel.page.disabled = boxes.length === 0 || onPage === boxes.length;
        sel.all.disabled = totalFiltered === 0 || selectedCount >= totalFiltered;
    }

    function selectPage(on) {
        pageBoxes().forEach(function (b) { setSelected(b.getAttribute('data-cxo-select'), on); });
        syncSelectionUi();
    }

    function selectAllFiltered() {
        sel.all.disabled = true;
        fetch(cfg.idsUrl + '?' + params(false).toString(), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (res) {
            if (res.redirected || !res.ok) {
                throw new Error('Selezione non completata (HTTP ' + res.status + ').');
            }
            return res.json();
        }).then(function (r) {
            (r.ids || []).forEach(function (id) { setSelected(id, true); });
            syncSelectionUi();
            if (r.truncated) {
                status.innerHTML = '<span class="is-error"><i class="bi bi-exclamation-triangle"></i> Selezionati i primi ' +
                    esc(fmt(r.ids.length)) + ' risultati su ' + esc(fmt(r.total)) + ': restringi i filtri per selezionarli tutti.</span>';
            }
        }).catch(function (e) {
            status.innerHTML = '<span class="is-error"><i class="bi bi-exclamation-triangle"></i> ' + esc(e.message || 'Errore imprevisto.') + '</span>';
            syncSelectionUi();
        });
    }

    // ---------------- caricamento lista ----------------
    function setKpis(k) {
        Object.keys(k || {}).forEach(function (key) {
            var el = document.querySelector('[data-kpi="' + key + '"]');
            if (el) {
                el.textContent = k[key] === '' ? ' ' : k[key];
            }
        });
    }

    function setClients(clients) {
        var select = form.elements.cliente;
        if (!select || !Array.isArray(clients)) {
            return;
        }
        var current = select.value;
        var html = '<option value="">Tutti i clienti</option>';
        clients.forEach(function (c) {
            html += '<option value="' + esc(c) + '"' + (c === current ? ' selected' : '') + '>' + esc(c) + '</option>';
        });
        select.innerHTML = html;
        select.value = current; // un cliente non piu' presente resta filtrato finche' non si azzera
    }

    function load(opts) {
        opts = opts || {};
        var key = filterKey();
        if (lastFilterKey !== null && key !== lastFilterKey) {
            clearSelection(); // i filtri definiscono un altro insieme di risultati
        }
        lastFilterKey = key;

        var seq = ++requestSeq;
        list.classList.add('is-busy');
        if (refreshBtn && opts.fromButton) {
            refreshBtn.disabled = true;
            refreshBtn.classList.add('is-loading');
        }

        fetch(cfg.listUrl + '?' + params().toString(), {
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
            totalFiltered = r.total || 0;
            setKpis(r.kpis);
            setClients(r.clients);
            syncSelectionUi();
            status.innerHTML = '<strong>' + esc(fmt(r.total)) + '</strong> ' + (r.total === 1 ? 'sondaggio trovato' : 'sondaggi trovati') +
                ' · dati letti dal database alle ' + esc(r.loaded_at);
            var qs = params().toString();
            window.history.replaceState(null, '', cfg.pageUrl + (qs ? '?' + qs : ''));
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

    // ---------------- filtri, ordinamento, vista ----------------
    form.addEventListener('input', function (e) {
        if (e.target.name === 'q' || e.target.type === 'number') {
            clearTimeout(debounce);
            debounce = setTimeout(function () { page = 1; load(); }, 350);
        }
    });
    form.addEventListener('change', function (e) {
        if (e.target.tagName !== 'SELECT') {
            return;
        }
        if (e.target.name === 'ordina') {
            form.elements.dir.value = DEFAULT_DIR[e.target.value] || 'desc';
        }
        page = 1;
        load();
    });
    // "Righe per pagina" e' fuori dal <form> (attributo form=): l'evento change non risale al form
    var perPage = document.getElementById('cxoPerPage');
    if (perPage) {
        perPage.addEventListener('change', function () { page = 1; load(); });
    }

    document.getElementById('cxoReset').addEventListener('click', function () {
        ['q', 'cliente', 'rpi_min', 'loi_max', 'ir_min', 'conv_min', 'rem_min', 'rpc_min'].forEach(function (name) {
            form.elements[name].value = '';
        });
        form.elements.stato.value = 'attivi';
        form.elements.ordina.value = 'rpi';
        form.elements.dir.value = 'desc';
        page = 1;
        load();
    });

    Array.prototype.forEach.call(document.querySelectorAll('[data-cxo-view]'), function (btn) {
        btn.addEventListener('click', function () {
            form.elements.vista.value = btn.getAttribute('data-cxo-view');
            Array.prototype.forEach.call(document.querySelectorAll('[data-cxo-view]'), function (b) {
                b.classList.toggle('is-active', b === btn);
            });
            load();
        });
    });

    if (refreshBtn) {
        refreshBtn.addEventListener('click', function () { load({ fromButton: true }); });
    }

    sel.page.addEventListener('click', function () { selectPage(true); });
    sel.all.addEventListener('click', selectAllFiltered);
    sel.clear.addEventListener('click', function () { clearSelection(); syncSelectionUi(); });

    // ---------------- delegazione sul contenitore: pagine, ordinamento, selezione, dettaglio ----------------
    list.addEventListener('click', function (e) {
        var pager = e.target.closest('[data-cxo-page]');
        if (pager && !pager.closest('.disabled') && !pager.closest('.active')) {
            page = parseInt(pager.getAttribute('data-cxo-page'), 10) || 1;
            load({ scroll: true });
            return;
        }
        var sort = e.target.closest('[data-cxo-sort]');
        if (sort) {
            var key = sort.getAttribute('data-cxo-sort');
            if (form.elements.ordina.value === key) {
                form.elements.dir.value = form.elements.dir.value === 'asc' ? 'desc' : 'asc';
            } else {
                form.elements.ordina.value = key;
                form.elements.dir.value = DEFAULT_DIR[key] || 'desc';
            }
            page = 1;
            load();
            return;
        }
        var btn = e.target.closest('[data-cxo-detail]');
        if (btn) {
            openDetail(btn.getAttribute('data-cxo-detail'), btn.getAttribute('data-cxo-account'));
        }
    });

    list.addEventListener('change', function (e) {
        if (e.target.hasAttribute('data-cxo-select-page')) {
            selectPage(e.target.checked);
        } else if (e.target.hasAttribute('data-cxo-select')) {
            setSelected(e.target.getAttribute('data-cxo-select'), e.target.checked);
            syncSelectionUi();
        }
    });

    // ---------------- modale ----------------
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
                return;
            }
            if (e.target.closest('#cxoMatchBtn')) {
                runMatching();
            }
        });
    }

    // ---- simulazione del campione: solo su richiesta, nessuna scrittura ----
    var matchSeq = 0;

    function runMatching() {
        var box = document.getElementById('cxoMatchBox');
        var btn = document.getElementById('cxoMatchBtn');
        var hours = document.getElementById('cxoMatchHours');
        var detail = document.getElementById('cxoMatchDetail');
        if (!box || !btn || btn.disabled) {
            return;
        }
        var h = String(hours.value).trim();
        if (h === '' || isNaN(h) || +h < 0 || +h > 720 || Math.floor(+h) !== +h) {
            detail.innerHTML = '<p class="is-error">Indica un numero intero di ore tra 0 e 720.</p>';
            return;
        }
        var seq = ++matchSeq;
        btn.disabled = true;
        detail.innerHTML = '<p><i class="bi bi-arrow-repeat cxo-spin"></i> Calcolo in corso sugli iscritti attivi…</p>';
        box.querySelectorAll('[data-match]').forEach(function (el) { el.textContent = '…'; el.classList.remove('is-filled'); });

        fetch(box.getAttribute('data-match-url') + '?ore=' + encodeURIComponent(h), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (res) {
            if (res.status === 429) {
                throw new Error('Troppi calcoli ravvicinati: attendi un minuto e riprova.');
            }
            return res.json().catch(function () { return {}; }).then(function (body) {
                if (!res.ok || res.redirected) {
                    throw new Error(body.message || ('Il CMS non ha completato il calcolo (HTTP ' + res.status + ').'));
                }
                return body;
            });
        }).then(function (r) {
            if (seq !== matchSeq) {
                return;
            }
            var out = r.result || {};
            ['compatible', 'excluded_by_frequency', 'invitable'].forEach(function (k) {
                var el = box.querySelector('[data-match="' + k + '"]');
                el.textContent = out[k] == null ? '—' : fmt(out[k]);
                el.classList.toggle('is-filled', out[k] != null);
            });
            if (!r.analysis || !r.analysis.sampleable) {
                detail.innerHTML = '<p class="is-error">Sondaggio non campionabile in automatico.</p>';
                return;
            }
            var rows = [
                ['Iscritti attivi e confermati (18+)', out.base],
                ['Esclusi da quote esaurite', out.excluded_by_quota]
            ];
            (out.failed_by_question || []).forEach(function (f) {
                rows.push(['Non idonei per ' + f.label, f.count]);
            });
            if (out.geo_unverifiable) {
                rows.push(['…di cui con geografia non verificabile', out.geo_unverifiable]);
            }
            rows.push(['Compatibili mai invitati', out.never_invited]);
            detail.innerHTML = '<dl>' + rows.map(function (row) {
                return '<dt>' + esc(row[0]) + '</dt><dd>' + esc(fmt(row[1])) + '</dd>';
            }).join('') + '</dl><p class="cxo-note cxo-note--mt">Intervallo minimo ' + esc(out.interval_hours) + ' ore · calcolato il ' +
                esc(r.computed_at) + ' in ' + esc(r.duration_ms) + ' ms. Simulazione: nessun campione o invito creato.</p>';
        }).catch(function (e) {
            if (seq === matchSeq) {
                box.querySelectorAll('[data-match]').forEach(function (el) { el.textContent = '—'; });
                detail.innerHTML = '<p class="is-error">' + esc(e.message || 'Errore imprevisto.') + '</p>';
            }
        }).then(function () {
            if (seq === matchSeq) {
                btn.disabled = false;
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
