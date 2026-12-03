/* Panelbook: grafici della panoramica e dettaglio target (dati da window.PANELBOOK). */
(function () {
    'use strict';

    var cfg = window.PANELBOOK;
    if (!cfg) return;

    var AGE_COLORS = {
        u18: '#2f6b27', a1824: '#5FA352', a2534: '#8cc47f', a3544: '#c3dfbc',
        a4554: '#4b5563', a5565: '#9ca3af', o65: '#d6dbe1', nd: '#e8b04a'
    };
    var GEO_LABELS = { areas: 'Area', regions: 'Regione', provinces: 'Provincia' };

    var overview = cfg.overview;
    var charts = [];

    function $(id) { return document.getElementById(id); }

    function esc(v) {
        return String(v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function num(v) { return String(v).replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }

    function pct(v, digits) {
        return Number(v).toFixed(digits === undefined ? 1 : digits).replace('.', ',') + '%';
    }

    /* ---------- Barre verticali per eta' ---------- */
    function renderBars(el, ages, base, baseLabel) {
        var max = Math.max.apply(null, ages.map(function (a) { return a.pct; }).concat([0]));
        el.innerHTML = ages.map(function (a) {
            var h = max > 0 ? (a.pct / max * 100) : 0;
            var tip = a.label + ': ' + num(a.count) + ' su ' + num(base) + ' (' + pct(a.pct, 2) + ' ' + baseLabel + ')';
            return '<div class="pb-bar' + (a.id === 'nd' ? ' pb-bar--nd' : '') + '" title="' + esc(tip) + '">' +
                '<div class="pb-bar-track"><div class="pb-bar-col" style="height:' + h.toFixed(2) + '%">' +
                '<span class="pb-bar-value">' + pct(a.pct) + '<small>' + num(a.count) + '</small></span></div></div>' +
                '<div class="pb-bar-label">' + esc(a.label) + '</div></div>';
        }).join('');
    }

    /* ---------- Donut eta' per sesso ---------- */
    function renderDonuts() {
        $('pbAgeLegend').innerHTML = overview.ages.map(function (a) {
            return '<li><i style="background:' + AGE_COLORS[a.id] + '"></i>' + esc(a.label) + '</li>';
        }).join('');

        if (typeof echarts === 'undefined') {
            document.querySelectorAll('.pb-donut-chart').forEach(function (el) {
                el.innerHTML = '<div class="pb-note">Grafico non disponibile (libreria non caricata).</div>';
            });
            return;
        }

        document.querySelectorAll('.pb-donut-chart').forEach(function (el) {
            var gid = Number(el.getAttribute('data-gender'));
            var g = overview.genders.filter(function (x) { return x.id === gid; })[0];
            if (!g) return;

            var chart = echarts.init(el);
            chart.setOption({
                tooltip: {
                    trigger: 'item',
                    confine: true,
                    formatter: function (p) {
                        var a = p.data.row;
                        return '<strong>' + esc(g.label) + ' · ' + esc(a.label) + '</strong><br>' +
                            num(a.count) + ' panelisti<br>' +
                            pct(a.pct, 2) + ' di ' + num(g.count) + ' ' + esc(g.label.toLowerCase()) + '<br>' +
                            pct(a.pctTotal, 2) + ' di ' + num(overview.total) + ' (panel totale)';
                    }
                },
                series: [{
                    type: 'pie',
                    radius: ['50%', '66%'],
                    avoidLabelOverlap: true,
                    itemStyle: { borderColor: '#fff', borderWidth: 2 },
                    label: {
                        // le quote che arrotondano a 0% restano solo nel tooltip
                        formatter: function (p) { return p.data.row.pct < 0.5 ? '' : pct(p.data.row.pct, 0); },
                        fontSize: 11, fontWeight: 700, color: '#334155', distanceToLabelLine: 2,
                        overflow: 'none'
                    },
                    labelLine: { length: 4, length2: 3 },
                    data: g.ages.filter(function (a) { return a.count > 0; }).map(function (a) {
                        return { value: a.count, name: a.label, row: a, itemStyle: { color: AGE_COLORS[a.id] }, labelLine: { show: a.pct >= 0.5 } };
                    })
                }]
            });
            charts.push(chart);
        });
    }

    /* ---------- Area geografica: mappa + legenda ---------- */
    function renderMap() {
        var areas = {};
        var regions = {};
        overview.areas.forEach(function (r) { areas[r.id] = r; });
        overview.regions.forEach(function (r) { regions[r.id] = r; });

        var ordered = [1, 2, 3, 4].map(function (i) { return areas[i]; })
            .concat(overview.areas.filter(function (r) { return typeof r.id !== 'number'; }));

        $('pbAreaLegend').innerHTML = ordered.map(function (r) {
            var cls = typeof r.id === 'number' ? 'pb-map-area-' + r.id : 'pb-map-area-x';
            return '<li data-area="' + esc(r.id) + '"><i class="' + cls + '"></i><span>' + esc(r.label) +
                '<small>' + num(r.count) + '</small></span><strong>' + pct(r.pct) + '</strong></li>';
        }).join('');

        var svg = document.querySelector('.pb-map-svg');
        if (!svg) return;

        svg.querySelectorAll('.pb-map-region').forEach(function (path) {
            var r = regions[path.getAttribute('data-reg')];
            if (!r) return;
            var title = document.createElementNS('http://www.w3.org/2000/svg', 'title');
            title.textContent = r.label + ': ' + num(r.count) + ' panelisti (' + pct(r.pct, 2) + ' del panel)';
            path.appendChild(title);
        });

        $('pbAreaLegend').querySelectorAll('li').forEach(function (li) {
            var cls = 'pb-map-area-' + li.getAttribute('data-area');
            function toggle(on) {
                svg.querySelectorAll('.pb-map-region').forEach(function (p) {
                    p.classList.toggle('is-dim', on && !p.classList.contains(cls));
                });
            }
            li.addEventListener('mouseenter', function () { toggle(/\d$/.test(cls)); });
            li.addEventListener('mouseleave', function () { toggle(false); });
        });
    }

    function renderTopRegions() {
        $('pbTopRegions').innerHTML = overview.regions
            .filter(function (r) { return typeof r.id === 'number'; })
            .slice(0, 5)
            .map(function (r) {
                return '<tr><th scope="row">' + esc(r.label) + '</th><td><strong>' + pct(r.pct) +
                    '</strong></td><td>(' + num(r.count) + ')</td></tr>';
            }).join('');
    }

    function geoRowsHtml(rows) {
        if (!rows.length) return '<tr><td colspan="3" class="pb-note">Nessun risultato.</td></tr>';

        return rows.map(function (r) {
            return '<tr class="' + (r.count ? '' : 'is-zero') + '"><td>' + esc(r.label) + '</td><td><strong>' +
                pct(r.pct, 2) + '</strong></td><td class="pb-sub">' + num(r.count) + '</td></tr>';
        }).join('');
    }

    function setActive(container, attr, value) {
        container.querySelectorAll('button').forEach(function (b) {
            b.classList.toggle('is-active', b.getAttribute(attr) === value);
        });
    }

    /* ---------- Modali ---------- */
    function modal(id) { return bootstrap.Modal.getOrCreateInstance($(id)); }

    function initModal(id) {
        var el = $(id);
        // spostata nel body: dentro .content il backdrop puo' coprirla
        document.body.appendChild(el);
        el.querySelector('[data-pb-close]').addEventListener('click', function () { modal(id).hide(); });
    }

    function onChoice(containerId, attr, callback) {
        $(containerId).addEventListener('click', function (e) {
            var b = e.target.closest('[' + attr + ']');
            if (b) callback(b.getAttribute(attr));
        });
    }

    /* ---------- Modale territorio ---------- */
    var geoLevel = 'regions';

    function renderGeoModal() {
        var q = $('pbGeoSearch').value.trim().toLowerCase();
        var all = overview[geoLevel];
        // posizione e barre calcolate sull'elenco completo, non su quello filtrato
        var ranked = all.filter(function (r) { return r.id !== 'unclassified' && r.id !== 'missing'; })
            .slice().sort(function (a, b) { return b.count - a.count; });
        var max = ranked.length ? ranked[0].count : 0;

        $('pbGeoHead').textContent = GEO_LABELS[geoLevel];
        $('pbGeoBase').textContent = 'Percentuali sul panel totale: ' + num(overview.total) + ' panelisti';

        $('pbGeoPodium').innerHTML = ranked.slice(0, 3).map(function (r, i) {
            return '<div class="pb-podium-item pb-podium-item--' + (i + 1) + '"><span class="pb-podium-pos">' + (i + 1) +
                '°</span><span class="pb-podium-name">' + esc(r.label) + '</span><strong>' + pct(r.pct) +
                '</strong><small>' + num(r.count) + ' panelisti</small></div>';
        }).join('');

        var rows = all.filter(function (r) { return !q || r.label.toLowerCase().indexOf(q) !== -1; });

        $('pbGeoBody').innerHTML = rows.length ? rows.map(function (r) {
            var pos = ranked.indexOf(r);
            var extra = pos === -1;
            var width = max > 0 ? Math.min(100, r.count / max * 100) : 0;
            return '<li class="' + (extra ? 'is-extra' : '') + (r.count ? '' : ' is-zero') + '">' +
                '<span class="pb-rank-pos">' + (extra ? '–' : pos + 1) + '</span>' +
                '<span class="pb-rank-main"><span class="pb-rank-name">' + esc(r.label) + '</span>' +
                '<span class="pb-rank-track"><span style="width:' + width.toFixed(2) + '%"></span></span></span>' +
                '<span class="pb-rank-count">' + num(r.count) + '</span>' +
                '<span class="pb-rank-pct">' + pct(r.pct, 2) + '</span></li>';
        }).join('') : '<li class="pb-rank-empty">Nessun risultato.</li>';

        setActive($('pbGeoTabs'), 'data-level', geoLevel);
    }

    function initGeoModal() {
        initModal('pbGeoModal');
        document.querySelectorAll('[data-pb-geo]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                geoLevel = btn.getAttribute('data-pb-geo');
                $('pbGeoSearch').value = '';
                renderGeoModal();
                modal('pbGeoModal').show();
            });
        });
        onChoice('pbGeoTabs', 'data-level', function (v) { geoLevel = v; renderGeoModal(); });
        $('pbGeoSearch').addEventListener('input', renderGeoModal);
    }

    /* ---------- Elenco target e icone ---------- */
    var targetsSort = 'members';

    function targetById(id) {
        return cfg.targets.filter(function (t) { return String(t.id) === String(id); })[0];
    }

    function selectedTarget() {
        var select = $('pbTarget');
        return select ? targetById(select.value) : null;
    }

    function sortedTargets(by) {
        return cfg.targets.slice().sort(function (a, b) {
            return (by === 'members' ? b.members - a.members : 0) || a.name.localeCompare(b.name, 'it');
        });
    }

    function renderBubbles() {
        var top = sortedTargets('members').slice(0, 5);
        $('pbBubbles').innerHTML = top.map(function (t) {
            return '<span title="' + esc(t.name) + '"><i class="' + esc(t.iconClass) + '"></i></span>';
        }).join('') + (cfg.targets.length > top.length ? '<span class="pb-bubbles-more">+' + (cfg.targets.length - top.length) + '</span>' : '');
    }

    function renderTargetCards() {
        var q = $('pbTargetsSearch').value.trim().toLowerCase();
        var selected = selectedTarget();
        var max = Math.max.apply(null, cfg.targets.map(function (t) { return t.members; }).concat([0]));
        var list = sortedTargets(targetsSort).filter(function (t) { return !q || t.name.toLowerCase().indexOf(q) !== -1; });

        $('pbTargetCards').innerHTML = list.length ? list.map(function (t) {
            var share = overview.total > 0 ? t.members / overview.total * 100 : 0;
            var width = max > 0 ? t.members / max * 100 : 0;
            var cls = 'pb-tcard' + (selected && selected.id === t.id ? ' is-selected' : '') + (t.members ? '' : ' is-zero');
            return '<button type="button" class="' + cls + '" data-target="' + t.id + '">' +
                '<span class="pb-tcard-icon"><i class="' + esc(t.iconClass) + '"></i></span>' +
                '<span class="pb-tcard-body"><span class="pb-tcard-name">' + esc(t.name) + '</span>' +
                '<span class="pb-tcard-figures"><strong>' + pct(share) + '</strong><small>del panel · ' + num(t.members) + ' panelisti</small></span>' +
                '<span class="pb-rank-track"><span style="width:' + width.toFixed(2) + '%"></span></span></span></button>';
        }).join('') : '<div class="pb-note">Nessun target trovato.</div>';

        setActive($('pbTargetsSort'), 'data-sort', targetsSort);
    }

    function initTargetsModal() {
        initModal('pbTargetsModal');
        $('pbOpenTargets').addEventListener('click', function () {
            $('pbTargetsSearch').value = '';
            renderTargetCards();
            modal('pbTargetsModal').show();
        });
        $('pbTargetsSearch').addEventListener('input', renderTargetCards);
        onChoice('pbTargetsSort', 'data-sort', function (v) { targetsSort = v; renderTargetCards(); });
        onChoice('pbTargetCards', 'data-target', function (id) {
            var select = $('pbTarget');
            if (!select) return;
            select.value = id;
            select.dispatchEvent(new Event('change'));
            $('pbTargetsModal').addEventListener('hidden.bs.modal', function () {
                select.closest('.pb-section').scrollIntoView({ behavior: 'smooth', block: 'start' });
            }, { once: true });
            modal('pbTargetsModal').hide();
        });
    }

    /* nome e icona del target selezionato, ripetuti in tutte le card del dettaglio */
    function renderTargetIdentity() {
        var t = selectedTarget();
        if (!t) return;
        document.querySelectorAll('[data-pb-name]').forEach(function (el) { el.textContent = t.name; });
        document.querySelectorAll('i[data-pb-icon]').forEach(function (el) { el.className = t.iconClass; });
    }

    function renderIconGrid() {
        var q = $('pbIconSearch').value.trim().toLowerCase();
        var t = selectedTarget();
        $('pbIconGrid').innerHTML = cfg.icons.filter(function (i) {
            return !q || i.label.toLowerCase().indexOf(q) !== -1;
        }).map(function (i) {
            return '<button type="button" data-icon="' + esc(i.key) + '" class="' + (t && t.icon === i.key ? 'is-active' : '') + '">' +
                '<i class="' + esc(i.class) + '"></i><span>' + esc(i.label) + '</span></button>';
        }).join('') || '<div class="pb-note">Nessuna icona trovata.</div>';
    }

    var savingIcon = false;

    function saveIcon(key) {
        var t = selectedTarget();
        if (!t || savingIcon) return;
        savingIcon = true;
        $('pbIconError').hidden = true;

        fetch(cfg.targetUrl + '/' + encodeURIComponent(t.id) + '/icon', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json', 'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': cfg.csrf
            },
            body: JSON.stringify({ icon: key })
        })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function (json) {
                savingIcon = false;
                t.icon = json.icon;
                t.iconClass = json.iconClass;
                renderTargetIdentity();
                renderBubbles();
                modal('pbIconModal').hide();
            })
            .catch(function () {
                savingIcon = false;
                $('pbIconError').textContent = 'Icona non salvata. Ricarica la pagina e riprova.';
                $('pbIconError').hidden = false;
            });
    }

    function initIconModal() {
        initModal('pbIconModal');
        var button = $('pbIconButton');
        if (!button) return;
        button.addEventListener('click', function () {
            $('pbIconSearch').value = '';
            $('pbIconError').hidden = true;
            renderIconGrid();
            modal('pbIconModal').show();
        });
        $('pbIconSearch').addEventListener('input', renderIconGrid);
        onChoice('pbIconGrid', 'data-icon', saveIcon);
    }

    /* ---------- Dettaglio target ---------- */
    var current = null;
    var targetGeoLevel = 'regions';
    var crossMode = 'pct';
    var requestSeq = 0;

    function renderTargetGeo() {
        $('pbTGeoHead').textContent = GEO_LABELS[targetGeoLevel];
        $('pbTGeoBody').innerHTML = geoRowsHtml(current.data[targetGeoLevel]);
        $('pbTGeoBody').closest('.pb-geo-scroll').scrollTop = 0;
        setActive($('pbTGeoTabs'), 'data-level', targetGeoLevel);
    }

    var GENDER_ICONS = { 2: 'fa-solid fa-person-dress', 1: 'fa-solid fa-person', 0: 'fa-solid fa-user' };

    function crossExplain(d) {
        // esempio costruito sulla cella piu' numerosa
        var best = null;
        d.genders.forEach(function (g) {
            g.ages.forEach(function (a) {
                if (a.count && (!best || a.count > best.a.count)) best = { g: g, a: a };
            });
        });
        if (!best) return 'Il target non ha panelisti da incrociare.';

        var who = best.g.label.toLowerCase();
        var band = best.a.id === 'nd' ? 'con età non indicata' : 'nella fascia ' + best.a.label;
        return crossMode === 'pct'
            ? 'Ogni riga somma al 100%: mostra come si distribuisce l\'età dentro ciascun sesso. Esempio, ' + who + ' del target ' + band + ': ' + pct(best.a.pct) + '.'
            : 'Tutte le celle insieme sommano al 100%: mostra quanto pesa ogni combinazione sul target. Esempio, ' + who + ' ' + band + ' sull\'intero target: ' + pct(best.a.pctTotal) + '.';
    }

    function renderCross() {
        var d = current.data;
        // barre in proporzione al valore piu' alto della tabella, per confrontare le celle
        var max = 0;
        d.genders.forEach(function (g) {
            g.ages.forEach(function (a) { max = Math.max(max, a[crossMode]); });
        });

        var head = '<thead><tr><th>Fascia d\'età</th>' + d.ages.map(function (a) {
            return '<th>' + esc(a.label) + '</th>';
        }).join('') + '<th class="pb-cross-total">Totale<small>% sul target</small></th></tr></thead>';

        var body = d.genders.map(function (g) {
            var rowMax = Math.max.apply(null, g.ages.map(function (a) { return a.count; }));
            return '<tr class="pb-cross-row--' + g.id + '"><th scope="row"><i class="' + GENDER_ICONS[g.id] + '"></i> ' + esc(g.label) + '</th>' +
                g.ages.map(function (a) {
                    var width = max > 0 ? a[crossMode] / max * 100 : 0;
                    return '<td class="' + (a.count && a.count === rowMax ? 'is-top' : '') + '" title="' + esc(g.label + ' · ' + a.label + ': ' + num(a.count) + ' panelisti') + '">' +
                        '<strong>' + pct(a[crossMode]) + '</strong><span class="pb-cell-track"><span style="width:' + width.toFixed(2) + '%"></span></span>' +
                        '<small>' + num(a.count) + '</small></td>';
                }).join('') +
                '<td class="pb-cross-total"><strong>' + pct(g.pct) + '</strong><span class="pb-cell-track"><span style="width:' + g.pct + '%"></span></span><small>' + num(g.count) + '</small></td></tr>';
        }).join('');

        $('pbCrossTable').innerHTML = head + '<tbody>' + body + '</tbody>';
        $('pbCrossExplain').textContent = crossExplain(d);
        setActive($('pbCrossMode'), 'data-mode', crossMode);
    }

    function renderTarget() {
        var t = current.target;
        var d = current.data;

        $('pbTCount').textContent = num(d.total);
        $('pbTShare').textContent = pct(t.sharePct, 2);
        $('pbTShareBase').textContent = 'su ' + num(t.panelTotal) + ' panelisti';
        $('pbTActive').textContent = pct(d.activePct, 2);
        $('pbTActiveBase').textContent = num(d.active) + ' su ' + num(d.total) + ' del target';

        var outside = t.assigned - d.total;
        var note = '';
        if (d.total === 0) {
            note = 'Nessun panelista attivo e confermato appartiene a questo target.';
        }
        if (outside > 0) {
            note += ' ' + num(outside) + ' UID assegnati al target non fanno parte del panel (non attivi, non confermati o non presenti) e sono esclusi.';
        }
        $('pbTNote').textContent = note.trim();
        $('pbTNote').hidden = !note;

        $('pbTGender').innerHTML = d.genders.map(function (g) {
            return '<div class="pb-gtile pb-gtile--' + g.id + '" title="' +
                esc(g.label + ': ' + num(g.count) + ' su ' + num(d.total) + ' del target') + '">' +
                '<span class="pb-gtile-icon"><i class="' + GENDER_ICONS[g.id] + '"></i></span>' +
                '<span class="pb-gtile-body"><span class="pb-gtile-top"><span>' + esc(g.label) + '</span><strong>' + pct(g.pct) + '</strong></span>' +
                '<span class="pb-gtile-track"><span style="width:' + g.pct + '%"></span></span>' +
                '<small>' + num(g.count) + ' panelisti · ' + pct(g.activePct) + ' attivi</small></span></div>';
        }).join('');

        renderBars($('pbTAgeBars'), d.ages, d.total, 'del target');
        renderTargetGeo();
        renderCross();
    }

    function loadTarget(id) {
        var seq = ++requestSeq;
        var body = $('pbTargetBody');
        var exportLink = $('pbExportTarget');

        body.classList.add('is-loading');
        renderTargetIdentity();
        $('pbTError').hidden = true;
        if (exportLink) exportLink.href = cfg.reportUrl + '?target=' + encodeURIComponent(id);

        fetch(cfg.targetUrl + '/' + encodeURIComponent(id), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function (json) {
                if (seq !== requestSeq) return;
                current = json;
                body.hidden = false;
                renderTarget();
                body.classList.remove('is-loading');
            })
            .catch(function () {
                if (seq !== requestSeq) return;
                // niente dati del target precedente sotto il nome di quello nuovo
                body.hidden = true;
                body.classList.remove('is-loading');
                ['pbTCount', 'pbTShare', 'pbTActive'].forEach(function (i) { $(i).textContent = '–'; });
                ['pbTShareBase', 'pbTActiveBase'].forEach(function (i) { $(i).textContent = ''; });
                $('pbTNote').hidden = true;
                $('pbTError').textContent = 'Impossibile caricare il target. Ricarica la pagina e riprova.';
                $('pbTError').hidden = false;
            });
    }

    function initTarget() {
        var select = $('pbTarget');
        if (!select) return;

        select.addEventListener('change', function () { loadTarget(select.value); });
        $('pbTGeoTabs').addEventListener('click', function (e) {
            var b = e.target.closest('button');
            if (!b || !current) return;
            targetGeoLevel = b.getAttribute('data-level');
            renderTargetGeo();
        });
        $('pbCrossMode').addEventListener('click', function (e) {
            var b = e.target.closest('button');
            if (!b || !current) return;
            crossMode = b.getAttribute('data-mode');
            renderCross();
        });
        $('pbCrossToggle').addEventListener('click', function () {
            var body = $('pbCrossBody');
            body.hidden = !body.hidden;
            this.setAttribute('aria-expanded', String(!body.hidden));
        });

        loadTarget(select.value);
    }

    function initExportMenu() {
        var btn = $('pbExportToggle');
        var menu = $('pbExportMenu');

        function close() {
            menu.hidden = true;
            btn.setAttribute('aria-expanded', 'false');
        }
        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            menu.hidden = !menu.hidden;
            btn.setAttribute('aria-expanded', String(!menu.hidden));
        });
        document.addEventListener('click', close);
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
    }

    renderBars($('pbAgeBars'), overview.ages, overview.total, 'del panel');
    renderTopRegions();
    renderMap();
    renderDonuts();
    initGeoModal();
    renderBubbles();
    initTargetsModal();
    initIconModal();
    initExportMenu();
    initTarget();

    // ridimensiona i donut anche quando si apre/chiude la sidebar
    if (window.ResizeObserver) {
        var observer = new ResizeObserver(function () { charts.forEach(function (c) { c.resize(); }); });
        document.querySelectorAll('.pb-donut-chart').forEach(function (el) { observer.observe(el); });
    } else {
        window.addEventListener('resize', function () { charts.forEach(function (c) { c.resize(); }); });
    }
})();
