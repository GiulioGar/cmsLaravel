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
    var FILTER_FIELDS = ['q', 'stato', 'campionabilita', 'loi_max'];
    var DEFAULT_DIR = { rpi: 'desc', rpc: 'desc', loi: 'asc', ir: 'desc', conversion: 'desc', remaining: 'desc', id: 'desc' };

    var page = parseInt(list.getAttribute('data-page'), 10) || 1;
    var requestSeq = 0;
    var debounce = null;
    var selected = {};          // survey_id => true (mantenuta tra le pagine)
    var selectedCount = 0;
    var totalFiltered = 0;
    var lastFilterKey = null;

    // simulazione massiva (sola lettura): una richiesta alla volta
    var sim = {
        auto: document.getElementById('cxsAuto'),
        selection: document.getElementById('cxsSelection'),
        modalEl: document.getElementById('cxsModal'),
        body: document.getElementById('cxsModalBody'),
        running: false
    };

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
        if (sim.selection && !sim.running) {
            sim.selection.disabled = selectedCount === 0;
        }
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
        ['q', 'loi_max'].forEach(function (name) {
            form.elements[name].value = '';
        });
        form.elements.stato.value = 'attivi';
        form.elements.campionabilita.value = 'tutte';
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
        var maxInput = document.getElementById('cxoMatchMax24');
        var m = maxInput ? String(maxInput.value).trim() : '';
        if (maxInput && (m === '' || isNaN(m) || +m < 1 || +m > 50 || Math.floor(+m) !== +m)) {
            detail.innerHTML = '<p class="is-error">Indica un numero intero di inviti nelle 24 ore tra 1 e 50.</p>';
            return;
        }
        var seq = ++matchSeq;
        btn.disabled = true;
        detail.innerHTML = '<p><i class="bi bi-arrow-repeat cxo-spin"></i> Calcolo in corso sugli iscritti attivi…</p>';
        box.querySelectorAll('[data-match]').forEach(function (el) { el.textContent = '…'; el.classList.remove('is-filled'); });

        fetch(box.getAttribute('data-match-url') + '?ore=' + encodeURIComponent(h) + (maxInput ? '&max24=' + encodeURIComponent(m) : ''), {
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
            ['compatible', 'excluded_total', 'invitable'].forEach(function (k) {
                var el = box.querySelector('[data-match="' + k + '"]');
                el.textContent = out[k] == null ? '—' : fmt(out[k]);
                el.classList.toggle('is-filled', out[k] != null);
            });
            if (!r.analysis || !r.analysis.sampleable) {
                var why = r.analysis && r.analysis.blockers && r.analysis.blockers.length ? r.analysis.blockers[0] : '';
                detail.innerHTML = '<p class="is-error">Sondaggio non campionabile in automatico.' + (why ? ' ' + esc(why) : '') + '</p>';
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
            // motivi di esclusione per storico inviti: solo quelli presenti
            var reasons = (out.exclusions || []).filter(function (x) { return x.count > 0; });
            var reasonsHtml = reasons.length
                ? '<h5 class="cxo-match-sub">Motivi di esclusione</h5><dl>' + reasons.map(function (x) {
                    return '<dt>' + esc(x.label) + '</dt><dd>' + esc(fmt(x.count)) + '</dd>';
                }).join('') + '</dl>'
                : '<p class="cxo-note cxo-note--mt">Nessun compatibile escluso per storico inviti.</p>';
            var historyNote = out.history_available === false
                ? '<p class="cxo-note cxo-note--mt is-error">Storico inviti Cint non disponibile (tabelle non ancora create): applicato solo l\'intervallo su t_user_invites.</p>'
                : '';
            detail.innerHTML = '<dl>' + rows.map(function (row) {
                return '<dt>' + esc(row[0]) + '</dt><dd>' + esc(fmt(row[1])) + '</dd>';
            }).join('') + '</dl>' + reasonsHtml + historyNote + '<p class="cxo-note cxo-note--mt">Intervallo minimo ' + esc(out.interval_hours) +
                ' ore · massimo ' + esc(out.max_invites_24h) + ' inviti Cint in 24 ore · calcolato il ' +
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

    // ---------------- simulazione massiva (sola lettura) ----------------
    function simulate(mode) {
        if (sim.running || !cfg.simulateUrl || !sim.body) {
            return;
        }
        var ids = mode === 'selezione' ? Object.keys(selected) : [];
        if (mode === 'selezione' && !ids.length) {
            return;
        }
        sim.lastMode = mode;   // "Prepara campione" usa la stessa richiesta della simulazione mostrata
        sim.lastIds = ids;
        sim.running = true;
        [sim.auto, sim.selection].forEach(function (b) { if (b) { b.disabled = true; } });
        var trigger = mode === 'auto' ? sim.auto : sim.selection;
        if (trigger) {
            trigger.classList.add('is-loading');
        }
        sim.body.innerHTML = '<div class="cxs-loading"><i class="bi bi-arrow-repeat cxo-spin"></i> Simulazione in corso su ' +
            (mode === 'auto' ? 'tutte le opportunità attive' : esc(fmt(ids.length)) + (ids.length === 1 ? ' opportunità selezionata' : ' opportunità selezionate')) +
            '… di solito servono pochi secondi.</div>';
        var modal = sim.modalEl && window.bootstrap && bootstrap.Modal ? bootstrap.Modal.getOrCreateInstance(sim.modalEl) : null;
        if (modal) {
            modal.show();
        }
        var token = document.querySelector('meta[name="csrf-token"]');

        fetch(cfg.simulateUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': token ? token.getAttribute('content') : ''
            },
            body: JSON.stringify({ modalita: mode, ids: ids })
        }).then(function (res) {
            if (res.status === 419) {
                throw new Error('La sessione è scaduta: ricarica la pagina e riprova.');
            }
            if (res.status === 429) {
                throw new Error('Troppe simulazioni ravvicinate: attendi un minuto e riprova.');
            }
            if (res.redirected) {
                throw new Error('Sessione non più valida: effettua di nuovo l\'accesso.');
            }
            return res.json().catch(function () { return {}; }).then(function (body) {
                if (!res.ok) {
                    throw new Error(body.message || ('Il CMS non ha completato la simulazione (HTTP ' + res.status + ').'));
                }
                return body;
            });
        }).then(function (r) {
            sim.body.innerHTML = r.html || '';
        }).catch(function (e) {
            sim.body.innerHTML = '<div class="cxs-error"><i class="bi bi-exclamation-triangle"></i> ' + esc(e.message || 'Errore imprevisto.') + '</div>';
        }).then(function () {
            sim.running = false;
            if (trigger) {
                trigger.classList.remove('is-loading');
            }
            if (sim.auto) {
                sim.auto.disabled = false;
            }
            if (sim.selection) {
                sim.selection.disabled = selectedCount === 0;
            }
        });
    }

    [sim.auto, sim.selection].forEach(function (b) {
        if (b) {
            b.addEventListener('click', function () { simulate(b.getAttribute('data-cxs-mode')); });
        }
    });

    // ---------------- campioni: preparazione, elenco, dettaglio, annullamento ----------------
    function csrf() {
        var t = document.querySelector('meta[name="csrf-token"]');
        return t ? t.getAttribute('content') : '';
    }

    /** fetch JSON con gestione uniforme degli errori; risolve con {status, body} anche per 409 */
    function requestJson(url, method, payload, okStatuses) {
        var opts = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } };
        if (method !== 'GET') {
            opts.headers['Content-Type'] = 'application/json';
            opts.headers['X-CSRF-TOKEN'] = csrf();
            opts.body = JSON.stringify(payload || {});
        }
        return fetch(url, opts).then(function (res) {
            if (res.status === 419) {
                throw new Error('La sessione è scaduta: ricarica la pagina e riprova.');
            }
            if (res.status === 429) {
                throw new Error('Troppe richieste ravvicinate: attendi un minuto e riprova.');
            }
            if (res.redirected) {
                throw new Error('Sessione non più valida: effettua di nuovo l\'accesso.');
            }
            return res.json().catch(function () { return {}; }).then(function (body) {
                if (!res.ok && (okStatuses || []).indexOf(res.status) === -1) {
                    throw new Error(body.message || ('Richiesta non completata (HTTP ' + res.status + ').'));
                }
                return { status: res.status, body: body };
            });
        });
    }

    var preparing = false;
    function prepare(btn) {
        if (preparing || !cfg.prepareUrl) {
            return;
        }
        preparing = true;
        btn.disabled = true;
        btn.classList.add('is-loading');
        var box = document.getElementById('cxsPrepareBox');
        requestJson(cfg.prepareUrl, 'POST', {
            modalita: sim.lastMode || btn.getAttribute('data-cxs-mode'),
            ids: sim.lastIds || [],
            impronta: btn.getAttribute('data-cxs-fingerprint')
        }, [409]).then(function (r) {
            if (r.status === 409) {
                // risultato cambiato: nessun salvataggio, riepilogo aggiornato da confermare di nuovo
                sim.body.innerHTML = r.body.html || '';
                sim.body.scrollTop = 0;
                return;
            }
            if (box) {
                box.innerHTML = r.body.html || '';
            }
        }).catch(function (e) {
            if (box) {
                var err = document.createElement('div');
                err.className = 'cxs-error';
                err.innerHTML = '<i class="bi bi-exclamation-triangle"></i> ' + esc(e.message || 'Errore imprevisto.');
                box.appendChild(err);
            }
            btn.disabled = false;
        }).then(function () {
            preparing = false;
            btn.classList.remove('is-loading');
        });
    }

    if (sim.body) {
        sim.body.addEventListener('click', function (e) {
            var btn = e.target.closest('#cxsPrepare');
            if (btn && !btn.disabled) {
                prepare(btn);
            }
        });
    }

    var batches = {
        modalEl: document.getElementById('cxbModal'),
        body: document.getElementById('cxbBody'),
        feedback: document.getElementById('cxbFeedback')
    };

    function batchFeedback(kind, text) {
        if (!batches.feedback) {
            return;
        }
        batches.feedback.hidden = !text;
        batches.feedback.className = 'cxb-feedback cxb-feedback--' + kind;
        batches.feedback.textContent = text || '';
    }

    function loadBatches() {
        batches.body.innerHTML = '<div class="cxs-loading"><i class="bi bi-arrow-repeat cxo-spin"></i> Caricamento campioni…</div>';
        requestJson(cfg.batchesUrl, 'GET').then(function (r) {
            batches.body.innerHTML = r.body.html || '';
        }).catch(function (e) {
            batches.body.innerHTML = '<div class="cxs-error"><i class="bi bi-exclamation-triangle"></i> ' + esc(e.message) + '</div>';
        });
    }

    document.addEventListener('click', function (e) {
        var open = e.target.closest('[data-cxb-open]');
        if (!open || !batches.modalEl || !cfg.batchesUrl) {
            return;
        }
        var simModal = sim.modalEl && window.bootstrap ? bootstrap.Modal.getInstance(sim.modalEl) : null;
        if (simModal) {
            simModal.hide();
        }
        batchFeedback('ok', '');
        loadBatches();
        if (window.bootstrap && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(batches.modalEl).show();
        }
    });

    if (batches.body) {
        batches.body.addEventListener('click', function (e) {
            var detail = e.target.closest('[data-cxb-detail]');
            if (detail) {
                var id = detail.getAttribute('data-cxb-detail');
                var row = batches.body.querySelector('[data-cxb-detail-row="' + id + '"]');
                if (!row) {
                    return;
                }
                if (!row.hidden) {
                    row.hidden = true;
                    return;
                }
                row.hidden = false;
                row.firstElementChild.innerHTML = '<div class="cxs-loading"><i class="bi bi-arrow-repeat cxo-spin"></i> Caricamento…</div>';
                requestJson(cfg.batchesUrl + '/' + encodeURIComponent(id), 'GET').then(function (r) {
                    row.firstElementChild.innerHTML = r.body.html || '';
                }).catch(function (err) {
                    row.firstElementChild.innerHTML = '<div class="cxs-error">' + esc(err.message) + '</div>';
                });
                return;
            }
            var exp = e.target.closest('[data-cxb-export]');
            if (exp && !exp.disabled) {
                var eid = exp.getAttribute('data-cxb-export');
                var erow = batches.body.querySelector('[data-cxb-export-row="' + eid + '"]');
                exp.disabled = true;
                batchFeedback('ok', '');
                if (erow) {
                    erow.hidden = false;
                    erow.firstElementChild.innerHTML = '<div class="cxs-loading"><i class="bi bi-arrow-repeat cxo-spin"></i> Verifica dei Supplier Link su Cint e preparazione del file…</div>';
                }
                requestJson(cfg.batchesUrl + '/' + encodeURIComponent(eid) + '/esporta', 'POST', {}).then(function (r) {
                    batchFeedback('ok', r.body.message);
                    if (erow && window.CsvExportResult) {
                        window.CsvExportResult.render(erow.firstElementChild, r.body, 'Iscritti esportati');
                    }
                }).catch(function (err) {
                    batchFeedback('error', err.message);
                    if (erow) {
                        erow.firstElementChild.innerHTML = '<div class="cxs-error"><i class="bi bi-exclamation-triangle"></i> ' + esc(err.message) + '</div>';
                    }
                }).then(function () {
                    exp.disabled = false;
                });
                return;
            }
            var conf = e.target.closest('[data-cxb-confirm], [data-cxb-confirm-close]');
            if (conf) {
                var cid = conf.getAttribute('data-cxb-confirm') || conf.getAttribute('data-cxb-confirm-close');
                var crow = batches.body.querySelector('[data-cxb-confirm-row="' + cid + '"]');
                var cbtn = batches.body.querySelector('[data-cxb-confirm="' + cid + '"]');
                if (crow) {
                    crow.hidden = !crow.hidden;
                    cbtn.setAttribute('aria-expanded', crow.hidden ? 'false' : 'true');
                    if (crow.hidden) {
                        crow.querySelector('form').reset();
                    }
                }
                return;
            }
            var cancel = e.target.closest('[data-cxb-cancel]');
            if (cancel && !cancel.disabled) {
                var bid = cancel.getAttribute('data-cxb-cancel');
                if (!window.confirm('Annullare il campione #' + bid + '? Le prenotazioni degli iscritti verranno liberate; lo storico del campione resta consultabile.')) {
                    return;
                }
                cancel.disabled = true;
                requestJson(cfg.batchesUrl + '/' + encodeURIComponent(bid) + '/annulla', 'POST', {}).then(function (r) {
                    batchFeedback('ok', r.body.message);
                    loadBatches();
                }).catch(function (err) {
                    batchFeedback('error', err.message);
                    cancel.disabled = false;
                });
            }
        });

        // conferma d'invio: abilita gli inviti, non invia email
        batches.body.addEventListener('submit', function (e) {
            var form = e.target.closest('[data-cxb-confirm-form]');
            if (!form) {
                return;
            }
            e.preventDefault();
            var btn = form.querySelector('[type="submit"]');
            if (btn.disabled) {
                return;
            }
            btn.disabled = true;
            batchFeedback('ok', '');
            requestJson(cfg.batchesUrl + '/' + encodeURIComponent(form.getAttribute('data-cxb-confirm-form')) + '/conferma-invio', 'POST',
                { conferma: form.elements.conferma.checked }).then(function (r) {
                batchFeedback('ok', r.body.message);
            }).catch(function (err) {
                batchFeedback('error', err.message);
            }).then(function () {
                // stato aggiornato anche dopo un errore (campione gia' confermato o annullato da altri)
                loadBatches();
                if (batches.feedback) {
                    batches.feedback.scrollIntoView({ block: 'nearest' });
                }
            });
        });
    }

    load();
})();
