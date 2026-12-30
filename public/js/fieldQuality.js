/* Controllo Qualita': sintesi, mosaico, grafici, elenco e dettagli.
   I dati arrivano da QualityPageService (chiavi brevi: i=intervista, u=uid, s=voto, t=esito, l=punti persi...).
   Il panel filtra tutta la pagina; gli altri filtri solo mosaico ed elenco. */
(function () {
    'use strict';

    var TIERS = {
        anomala: { one: 'Anomala', many: 'Anomale', color: '#dc2626', glow: '#f87171' },
        incerta: { one: 'Da controllare', many: 'Da controllare', color: '#d97706', glow: '#fbbf24' },
        regolare: { one: 'Regolare', many: 'Regolari', color: '#16a34a', glow: '#4ade80' },
        nessuno: { one: 'Non valutabile', many: 'Non valutabili', color: '#94a3b8', glow: '#94a3b8' }
    };
    var ORDER = ['anomala', 'incerta', 'regolare', 'nessuno'];
    var AREAS = {
        Durata: { check: 'speed', icon: 'bi-stopwatch', verb: 'troppo veloci' },
        Aperte: { check: 'open', icon: 'bi-chat-left-text', verb: 'con risposte aperte senza senso' },
        Griglie: { check: 'grid', icon: 'bi-grid-3x3', verb: 'con griglie tutte uguali' }
    };
    var PAGE = 10;

    var root, data, byIid = {}, openByIid = {}, charts = {};
    var view = { base: [], list: [] };
    var state = {
        panel: '', tier: '', area: '', standing: '', bin: null, day: '', flagged: false, q: '', loose: false, sort: 'worst',
        page: 0, picked: {}, hit: '',
        tab: 'open', tabPage: 0, tabQ: '', allOpen: false, gridQ: ''
    };
    var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* ---------------- Aiuti ---------------- */

    function $(id) { return document.getElementById(id); }
    function esc(v) {
        return String(v === null || v === undefined ? '' : v)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function num(v) { return Number(v || 0).toLocaleString('it-IT'); }
    function dec(v) { return Number(v).toLocaleString('it-IT', { maximumFractionDigits: 1 }); }
    function pct(part, all) {
        if (!all || !part) { return '0%'; }
        var p = Math.round(1000 * part / all) / 10;
        // Un decimale: arrotondando all'intero le tre fasce potrebbero sommare a 101
        return !p ? 'meno di 0,1%' : (p === 100 && part < all ? 'oltre 99,9%' : dec(p) + '%');
    }
    function time(sec) {
        sec = Math.round(sec);
        if (sec <= 0) { return '–'; }
        if (sec < 60) { return sec + ' s'; }
        if (sec >= 3600) { return Math.floor(sec / 3600) + ' h ' + Math.round(sec % 3600 / 60) + ' min'; }
        return Math.floor(sec / 60) + '\u00a0min' + (sec % 60 ? '\u00a0' + sec % 60 + '\u00a0s' : '');
    }
    function median(values) {
        if (!values.length) { return 0; }
        values = values.slice().sort(function (a, b) { return a - b; });
        var m = values.length >> 1;
        return values.length % 2 ? values[m] : (values[m - 1] + values[m]) / 2;
    }
    function day(ymd) { var p = ymd.split('-'); return p[2] + '/' + p[1]; }
    function when(iv) { return iv.w ? day(iv.w.slice(0, 10)) + '/' + iv.w.slice(0, 4) + ' alle ' + iv.w.slice(11) : ''; }
    function binOf(score) { return Math.min(9, Math.floor(score / 10)); }
    function binName(b) { return b === 9 ? '90-100' : b * 10 + '-' + (b * 10 + 9); }
    function loss(iv, area) { return iv.l.filter(function (l) { return l[0] === area; })[0] || null; }
    function minus(points) { return '−' + points; }
    function uid(iv) {
        return iv.p === 'Interactive'
            ? '<a href="' + esc(root.dataset.user + '/' + encodeURIComponent(iv.u)) + '" target="_blank" rel="noopener">' + esc(iv.u) + '</a>'
            : esc(iv.u);
    }
    function groupBy(rows, key) {
        return rows.reduce(function (all, row) { var k = key(row); (all[k] = all[k] || []).push(row); return all; }, {});
    }

    /* Le bolle aperte su elementi che spariscono resterebbero orfane */
    function write(el, html) {
        el.querySelectorAll('[data-rich]').forEach(function (t) {
            var tip = bootstrap.Tooltip.getInstance(t);
            if (tip) { tip.dispose(); }
        });
        el.innerHTML = html;
    }

    function countTo(el, value, format) {
        var from = Number(el.dataset.value || 0), start = performance.now();
        el.dataset.value = value;
        if (calm || from === value) { el.textContent = format(value); return; }
        var run = el.fqRun = (el.fqRun || 0) + 1;
        (function step(now) {
            if (run !== el.fqRun) { return; }
            var k = Math.min(1, Math.max(0, (now - start) / 1000)), ease = 1 - Math.pow(1 - k, 3);
            el.textContent = format(k < 1 ? from + (value - from) * ease : value);
            if (k < 1) { requestAnimationFrame(step); }
        })(start);
    }

    function ask(url, body) {
        return fetch(url, {
            method: body ? 'POST' : 'GET',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': root.dataset.token },
            body: body ? JSON.stringify(Object.assign({ prj: root.dataset.prj, sid: root.dataset.sid }, body)) : undefined
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (d) {
                if (!r.ok) { throw new Error(d.error || d.message || ('Il server ha risposto con errore ' + r.status)); }
                return d;
            });
        });
    }
    function say(icon, title, text) {
        if (window.Swal) {
            Swal.fire(icon === 'success'
                ? { toast: true, position: 'top-end', icon: icon, title: title, timer: 3000, showConfirmButton: false }
                : { icon: icon, title: title, text: text || '' });
        } else { alert(title + (text ? '\n' + text : '')); }
    }

    /* ---------------- Dati e filtri ---------------- */

    function load(payload) {
        data = payload;
        byIid = {};
        data.interviews.forEach(function (iv) { byIid[iv.i] = iv; });
        openByIid = groupBy(data.open, function (o) { return o.i; });
    }

    function filtered() {
        return Boolean(state.tier || state.area || state.standing || state.bin !== null || state.day || state.flagged || state.q);
    }
    function clearFilters() {
        state.tier = state.area = state.standing = state.day = state.q = '';
        state.loose = false;
        state.bin = null;
        state.flagged = false;
        $('fqSearch').value = '';
    }
    function contains(iv, q) { return (iv.i + ' ' + iv.u + ' ' + iv.n + ' ' + iv.e).toLowerCase().indexOf(q) !== -1; }
    function matches(iv, except) {
        return (!state.tier || except === 'tier' || iv.t === state.tier)
            && (!state.area || (state.area === 'Duplicati' ? dup.by[iv.i] : loss(iv, state.area)))
            && (!state.standing || (iv.h ? iv.h.status : 'esterno') === state.standing)
            && (state.bin === null || (iv.s !== null && binOf(iv.s) === state.bin))
            && (!state.day || (iv.w && iv.w.slice(0, 10) === state.day))
            && (!state.flagged || iv.b)
            // Chi scrive 199 cerca la 199, non anche la 1199
            && (!state.q || (view.exact && !state.loose ? iv.i === state.q : contains(iv, state.q)));
    }
    function worst(a, b) {
        return (a.s === null) - (b.s === null) || a.s - b.s || a.i - b.i;
    }
    var SORTS = {
        worst: worst,
        best: function (a, b) { return (a.s === null) - (b.s === null) || b.s - a.s || a.i - b.i; },
        recent: function (a, b) { return (b.w || '').localeCompare(a.w || '') || b.i - a.i; },
        iid: function (a, b) { return a.i - b.i; }
    };

    /* Panel cambiato: si ridisegna tutto. Altri filtri: solo cio' che ne dipende. */
    function renderAll() {
        view.base = data.interviews.filter(function (iv) { return !state.panel || iv.p === state.panel; });
        renderPanels();
        renderHero();
        renderAreas();
        renderDays();
        renderCompare();
        renderTabs();
        view.exact = view.base.some(function (iv) { return iv.i === state.q; });
        layoutMosaic();
        applyFilters();
    }
    function applyFilters() {
        state.page = 0;
        view.exact = view.base.some(function (iv) { return iv.i === state.q; });
        renderKpis();
        renderScores();
        document.querySelectorAll('#fqAreas .fq-area').forEach(function (b) { b.setAttribute('aria-pressed', b.dataset.area === state.area); });
        renderList();
    }
    function toggle(key, value, none) {
        state[key] = state[key] === value ? none : value;
        applyFilters();
    }

    /* ---------------- Sintesi ---------------- */

    function renderPanels() {
        var groups = groupBy(data.interviews, function (iv) { return iv.p; }), names = Object.keys(groups).sort();
        $('fqPanels').hidden = names.length < 2;
        $('fqPanels').innerHTML = [''].concat(names).map(function (name) {
            return '<button type="button" data-panel="' + esc(name) + '" aria-pressed="' + (state.panel === name) + '">'
                + esc(name || 'Tutti i panel') + ' <span>' + num(name ? groups[name].length : data.interviews.length) + '</span></button>';
        }).join('');
    }

    function average(rows) {
        var scored = rows.filter(function (iv) { return iv.s !== null; });
        return scored.length ? scored.reduce(function (t, iv) { return t + iv.s; }, 0) / scored.length : null;
    }
    function countTiers(rows) {
        var c = { anomala: 0, incerta: 0, regolare: 0, nessuno: 0 };
        rows.forEach(function (iv) { c[iv.t]++; });
        return c;
    }

    function renderHero() {
        var rows = view.base, c = countTiers(rows), valued = rows.length - c.nessuno, avg = average(rows);
        if (avg === null) {
            $('fqAverage').textContent = '–';
            $('fqAverage').dataset.value = 0;
        } else {
            countTo($('fqAverage'), Math.round(avg * 10) / 10, dec);
        }
        requestAnimationFrame(function () { $('fqGauge').style.strokeDasharray = (avg || 0) + ' 100'; });
        $('fqGauge').style.opacity = avg ? 1 : 0;

        var headline, text = '';
        if (!rows.length) {
            headline = 'Nessuna intervista completa';
            text = 'La valutazione compare appena arrivano le prime interviste.';
        } else if (!valued) {
            headline = 'Dati insufficienti per un voto';
            text = 'Servono almeno 10 interviste con durata, oppure risposte aperte o griglie da controllare.';
        } else {
            headline = c.anomala ? num(c.anomala) + (c.anomala === 1 ? ' intervista anomala su ' : ' interviste anomale su ') + num(valued)
                : (c.incerta ? 'Nessuna anomala, ' + num(c.incerta) + ' da controllare' : 'Tutte le interviste sono regolari');
            var top = Object.keys(AREAS).map(function (a) {
                return { area: a, n: rows.filter(function (iv) { return iv.t !== 'regolare' && loss(iv, a); }).length };
            }).sort(function (a, b) { return b.n - a.n; })[0];
            var problems = c.anomala + c.incerta;
            if (problems && top.n) {
                text = (problems === 1 ? 'L\'unica da guardare è fra quelle '
                    : 'Le interviste anomale o da controllare sono ' + num(problems) + (top.n === problems ? ', tutte ' : ': ' + num(top.n) + ' sono '))
                    + AREAS[top.area].verb + '. ';
            }
            text += c.regolare === valued ? 'Nessuna ha perso abbastanza punti da richiedere un controllo.' : pct(c.regolare, valued) + ' delle interviste è regolare' + (state.panel ? ' nel panel ' + state.panel : '') + '.';
        }
        $('fqHeadline').textContent = headline;
        $('fqSubline').textContent = text;
    }

    function renderKpis() {
        var rows = view.base, c = countTiers(rows), valued = rows.length - c.nessuno;
        var flagged = rows.filter(function (iv) { return iv.b; }).length;
        var html = ORDER.filter(function (t) { return t !== 'nessuno' || c[t]; }).map(function (t) {
            return '<button type="button" class="fq-kpi" data-tier="' + t + '" style="--glow:' + TIERS[t].glow + '" aria-pressed="' + (state.tier === t) + '">'
                + '<span><i></i>' + TIERS[t].many + '</span><b>' + num(c[t]) + '</b><small>' + (t === 'nessuno' ? pct(c[t], rows.length) + ' del totale' : pct(c[t], valued)) + '</small></button>';
        }).join('');
        if (flagged || state.flagged) {
            html += '<button type="button" class="fq-kpi" data-flagged style="--glow:#fda4af" aria-pressed="' + state.flagged + '"><span><i></i>Bad Quality</span><b>'
                + num(flagged) + '</b><small>' + (flagged === 1 ? 'segnalata' : 'segnalate') + '</small></button>';
        }
        html += '<div class="fq-kpi"><span>Durata mediana</span><b>' + time(median(rows.map(function (iv) { return iv.d; }).filter(Boolean)))
            + '</b><small>' + num(rows.length) + ' interviste complete</small></div>';
        $('fqKpis').innerHTML = html;
    }

    /* ---------------- Mosaico ---------------- */

    var mosaic = { cells: [], order: 'score', from: null, start: 0, size: 0, gap: 0, rows: 1, hover: -1, intro: true, frame: 0 };

    function shade(iv) {
        if (iv.s === null) { return '#64748b'; }
        // Dentro ogni esito il colore si accende con il voto: si vede il passaggio graduale
        if (iv.t === 'regolare') { return 'hsl(142,' + (45 + (iv.s - 70)) + '%,' + (38 + (iv.s - 70) * .7) + '%)'; }
        if (iv.t === 'incerta') { return 'hsl(' + (30 + (iv.s - 50) * .8) + ',95%,57%)'; }
        return 'hsl(' + (350 + iv.s * .35) + ',90%,' + (52 + iv.s * .2) + '%)';
    }

    function layoutMosaic() {
        var canvas = $('fqMosaic'), width = canvas.parentNode.clientWidth, n = view.base.length;
        var old = {};
        mosaic.cells.forEach(function (c) { old[c.iv.i] = [c.x, c.y]; });

        var height = Math.max(96, Math.min(190, n * .45)), step = Math.max(3, Math.min(22, Math.sqrt(width * height / Math.max(1, n))));
        var rows = Math.max(1, Math.floor(height / step));
        // Meglio restringere i quadratini che uscire dal riquadro
        while (Math.ceil(n / rows) * step > width && step > 1) { step -= .25; rows = Math.max(1, Math.floor(height / step)); }
        // Si allarga quel poco che serve a riempire la riga fino in fondo
        step = Math.min(22, width / Math.ceil(Math.max(1, n) / rows));
        mosaic.step = step;
        mosaic.gap = step > 9 ? 2.5 : (step > 5 ? 1.5 : .7);
        mosaic.rows = rows;
        mosaic.width = width;
        mosaic.height = rows * step;

        var sorted = view.base.slice().sort(mosaic.order === 'date'
            ? function (a, b) { return (a.w || '9').localeCompare(b.w || '9') || a.i - b.i; } : worst);
        mosaic.cells = sorted.map(function (iv, k) {
            var tx = Math.floor(k / rows) * step, ty = (k % rows) * step, was = old[iv.i];
            return { iv: iv, color: shade(iv), tx: tx, ty: ty, x: was ? was[0] : tx, y: was ? was[1] : ty, fx: was ? was[0] : tx, fy: was ? was[1] : ty };
        });
        mosaic.hover = -1;
        $('fqMosaicTip').hidden = true;

        var ratio = window.devicePixelRatio || 1;
        canvas.width = Math.round(width * ratio);
        canvas.height = Math.round(mosaic.height * ratio);
        canvas.style.height = mosaic.height + 'px';
        mosaic.ratio = ratio;
        mosaic.start = performance.now();
        play();
    }

    function play() {
        cancelAnimationFrame(mosaic.frame);
        var length = calm ? 0 : (mosaic.intro ? 1500 : 900);
        (function step(now) {
            var t = length ? Math.min(1, Math.max(0, (now - mosaic.start) / length)) : 1;
            drawMosaic(t);
            if (t < 1) { mosaic.frame = requestAnimationFrame(step); } else { mosaic.intro = false; }
        })(performance.now());
    }

    function drawMosaic(t) {
        var ctx = $('fqMosaic').getContext('2d'), side = mosaic.step - mosaic.gap, dim = filtered();
        ctx.setTransform(mosaic.ratio, 0, 0, mosaic.ratio, 0, 0);
        ctx.clearRect(0, 0, mosaic.width, mosaic.height);
        mosaic.cells.forEach(function (c, k) {
            var alpha = 1, size = side;
            if (mosaic.intro && t < 1) {
                // Prima apertura: un'onda da sinistra a destra
                var wave = Math.max(0, Math.min(1, t * 1.6 - .6 * c.tx / Math.max(1, mosaic.width)));
                alpha = wave;
                size = side * (.2 + .8 * wave);
            } else {
                var ease = t < .5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2;
                c.x = c.fx + (c.tx - c.fx) * ease;
                c.y = c.fy + (c.ty - c.fy) * ease;
            }
            if (dim && !matches(c.iv)) { alpha *= .16; }
            ctx.globalAlpha = alpha;
            ctx.fillStyle = c.color;
            ctx.fillRect(c.x + (side - size) / 2, c.y + (side - size) / 2, size, size);
            if (c.iv.b && t === 1 && side > 5) {
                ctx.strokeStyle = '#fff';
                ctx.lineWidth = 1.5;
                ctx.strokeRect(c.x + .75, c.y + .75, side - 1.5, side - 1.5);
            }
            if (k === mosaic.hover && t === 1) {
                ctx.globalAlpha = 1;
                ctx.strokeStyle = '#fff';
                ctx.lineWidth = 2;
                ctx.strokeRect(c.x - 1, c.y - 1, side + 2, side + 2);
            }
        });
        ctx.globalAlpha = 1;
    }

    function cellAt(e) {
        var box = $('fqMosaic').getBoundingClientRect();
        var col = Math.floor((e.clientX - box.left) / mosaic.step), row = Math.floor((e.clientY - box.top) / mosaic.step);
        var k = row >= 0 && row < mosaic.rows && col >= 0 ? col * mosaic.rows + row : -1;
        return k < mosaic.cells.length ? k : -1;
    }

    function hoverMosaic(k) {
        if (k === mosaic.hover) { return; }
        mosaic.hover = k;
        var tip = $('fqMosaicTip'), c = mosaic.cells[k];
        $('fqMosaic').style.cursor = c ? 'pointer' : '';
        tip.hidden = !c;
        if (c) {
            tip.innerHTML = '<b>' + (c.iv.s === null ? TIERS.nessuno.one : 'Voto ' + c.iv.s + ', ' + TIERS[c.iv.t].one.toLowerCase()) + '</b>'
                + 'Intervista ' + esc(c.iv.i) + (c.iv.w ? '<br>' + when(c.iv) : '')
                + c.iv.l.map(function (l) { return '<br>' + l[0] + ' ' + minus(l[1]); }).join('');
            var left = Math.min(Math.max(0, c.tx - tip.offsetWidth / 2), mosaic.width - tip.offsetWidth);
            tip.style.left = left + 'px';
            tip.style.top = (c.ty - tip.offsetHeight - 10) + 'px';
        }
        if (performance.now() - mosaic.start > 1500 || calm) { drawMosaic(1); }
    }

    /* Apre un'intervista nell'elenco, togliendo i filtri che la nasconderebbero */
    function focusOn(iid) {
        var iv = byIid[iid];
        if (!iv) { return; }
        if (state.panel && iv.p !== state.panel) { state.panel = ''; clearFilters(); renderAll(); }
        if (!matches(iv)) { clearFilters(); applyFilters(); }
        state.page = Math.floor(view.list.indexOf(iv) / PAGE);
        state.hit = iid;
        renderList();
        state.hit = '';
        var row = document.querySelector('#fqList [data-iid="' + CSS.escape(iid) + '"]');
        if (!row) { return; }
        row.scrollIntoView({ behavior: calm ? 'auto' : 'smooth', block: 'center' });
        // Arrivati sulla riga si apre da solo il riquadro del voto
        setTimeout(function () { if (row.isConnected) { row.querySelector('.fq-ring').focus({ preventScroll: true }); } }, calm ? 0 : 650);
    }

    /* ---------------- Grafici ---------------- */

    function chart(id, option, onClick) {
        var el = $(id);
        if (typeof echarts === 'undefined') { el.innerHTML = '<p class="fq-empty">Grafico non disponibile: la libreria non si è caricata.</p>'; return; }
        // Le schede riscrivono il loro contenuto: il vecchio grafico resterebbe agganciato a un elemento sparito
        if (charts[id] && charts[id].getDom() !== el) { charts[id].dispose(); charts[id] = null; }
        if (!charts[id]) {
            charts[id] = echarts.init(el);
            if (onClick) { charts[id].on('click', onClick); }
        }
        charts[id].setOption(Object.assign({
            animation: !calm,
            animationDuration: 900,
            animationEasing: 'cubicOut',
            animationDelay: function (k) { return k * 25; },
            textStyle: { fontFamily: 'Inter, system-ui, sans-serif' },
            grid: { left: 8, right: 12, top: 28, bottom: 4, containLabel: true }
        }, option), true);
    }
    function tip(formatter) {
        return { trigger: 'axis', className: 'tip-chart', textStyle: { color: '#f1f5f9' }, axisPointer: { type: 'shadow' }, confine: true, formatter: formatter };
    }
    function category(labels, showAll) {
        return { type: 'category', data: labels, axisTick: { show: false }, axisLine: { lineStyle: { color: '#cbd5e1' } }, axisLabel: { color: '#475569', fontSize: 11, hideOverlap: true, interval: showAll ? 0 : 'auto' } };
    }
    var VALUES = { type: 'value', minInterval: 1, splitLine: { lineStyle: { color: '#eef2f7' } }, axisLabel: { color: '#64748b' } };
    function people(n) { return num(n) + (n === 1 ? ' intervista' : ' interviste'); }

    function renderScores() {
        var bins = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0], total = 0;
        view.base.forEach(function (iv) { if (iv.s !== null) { bins[binOf(iv.s)]++; total++; } });
        chart('fqScores', {
            tooltip: tip(function (p) { return 'Voto ' + p[0].name + '<br><b>' + people(p[0].value || 0) + '</b> (' + pct(p[0].value, total) + ')'; }),
            xAxis: category(bins.map(function (n, b) { return binName(b); }), $('fqScores').clientWidth > 440),
            yAxis: VALUES,
            series: [{
                type: 'bar', barWidth: '72%', barMinHeight: 2, cursor: 'pointer',
                label: { show: true, position: 'top', color: '#1e293b', fontWeight: 700, formatter: function (p) { return p.value ? num(p.value) : ''; } },
                data: bins.map(function (n, b) {
                    var tier = b >= 7 ? 'regolare' : (b >= 5 ? 'incerta' : 'anomala');
                    return { value: n || null, itemStyle: { color: TIERS[tier].color, borderRadius: [6, 6, 0, 0], opacity: state.bin === null || state.bin === b ? 1 : .25 } };
                })
            }]
        }, function (p) { toggle('bin', p.dataIndex, null); });
    }

    function renderAreas() {
        $('fqAreas').innerHTML = Object.keys(AREAS).map(function (name) {
            var area = AREAS[name];
            var checked = view.base.filter(function (iv) { return iv.c.indexOf(area.check) !== -1; }).length;
            var hit = view.base.map(function (iv) { return loss(iv, name); }).filter(Boolean);
            var points = hit.reduce(function (t, l) { return t + l[1]; }, 0);
            return '<button type="button" class="fq-area" data-area="' + name + '" aria-pressed="false"' + (hit.length ? '' : ' disabled') + '>'
                + '<i class="bi ' + area.icon + '" aria-hidden="true"></i>'
                + '<div><b>' + name + '</b><span>' + (!checked ? 'Non controllabile in questa ricerca'
                    : (hit.length ? '<strong>' + people(hit.length) + '</strong>, in media ' + minus(dec(points / hit.length)) + ' punti' : 'Nessun problema')) + '</span></div>'
                + '<div style="display:block"><div class="fq-meter"><span style="--v:' + (checked ? 100 * hit.length / checked : 0) + '"></span></div>'
                + (checked ? pct(hit.length, checked) + ' delle ' + num(checked) + ' controllate' : '') + '</div></button>';
        }).join('');
    }

    /* Anche i giorni senza interviste: saltarli nasconderebbe le pause del field */
    function everyDay(days) {
        var all = [], at = new Date(days[0] + 'T12:00:00Z'), end = days[days.length - 1];
        while (all.length < 120) {
            all.push(at.toISOString().slice(0, 10));
            if (all[all.length - 1] === end) { return all; }
            at.setUTCDate(at.getUTCDate() + 1);
        }
        return days;
    }

    function renderDays() {
        var groups = groupBy(view.base.filter(function (iv) { return iv.w; }), function (iv) { return iv.w.slice(0, 10); });
        var days = Object.keys(groups).sort();
        $('fqDaysCard').hidden = days.length < 2;
        if (days.length < 2) { return; }
        days = everyDay(days);
        var counts = days.map(function (d) { return countTiers(groups[d] || []); });
        view.days = days;
        var shown = ['regolare', 'incerta', 'anomala'];
        chart('fqDays', {
            legend: { right: 0, top: 0, icon: 'roundRect', itemWidth: 11, itemHeight: 11, textStyle: { color: '#475569' } },
            grid: { left: 8, right: 12, top: 40, bottom: 4, containLabel: true },
            tooltip: tip(function (p) {
                var c = counts[p[0].dataIndex], all = (groups[days[p[0].dataIndex]] || []).length;
                return '<b>' + p[0].name + '</b>, ' + people(all) + shown.slice().reverse().map(function (t) {
                    return '<br>' + TIERS[t].many + ': <b>' + num(c[t]) + '</b> (' + pct(c[t], all) + ')';
                }).join('');
            }),
            xAxis: category(days.map(day)),
            yAxis: VALUES,
            series: shown.map(function (t) {
                return {
                    name: TIERS[t].many, type: 'bar', stack: 'day', barMaxWidth: 46, cursor: 'pointer', color: TIERS[t].color,
                    itemStyle: { borderColor: '#fff', borderWidth: days.length > 40 ? 0 : 1 },
                    data: counts.map(function (c) { return c[t]; })
                };
            })
        }, function (p) { toggle('day', view.days[p.dataIndex], ''); });
    }

    /* Resta sempre completo: serve proprio a confrontare il panel scelto con gli altri */
    function renderCompare() {
        var groups = groupBy(data.interviews, function (iv) { return iv.p; });
        var names = Object.keys(groups).sort(function (a, b) { return groups[b].length - groups[a].length; });
        $('fqCompareCard').hidden = names.length < 2;
        $('fqCompare').innerHTML = names.map(function (name) {
            var rows = groups[name], c = countTiers(rows), valued = rows.length - c.nessuno, avg = average(rows);
            return '<button type="button" class="fq-panel-row" data-panel="' + esc(name) + '" aria-pressed="' + (state.panel === name) + '">'
                + '<b>' + esc(name) + '</b><strong>' + (avg === null ? '–' : dec(avg)) + '</strong>'
                + '<span class="fq-stack">' + ['anomala', 'incerta', 'regolare'].map(function (t) {
                    return c[t] ? '<i class="t-' + t + '" style="--v:' + c[t] + '"></i>' : '';
                }).join('') + '</span>'
                + '<small>' + people(rows.length) + (valued ? ', ' + pct(c.anomala, valued) + ' anomale' : '')
                + '<br>durata mediana ' + time(median(rows.map(function (iv) { return iv.d; }).filter(Boolean))) + '</small></button>';
        }).join('');
    }

    /* ---------------- Riquadri informativi (tooltip) ----------------
       Un solo tooltip delegato: data-rich dice quale, data-iid di quale intervista.
       Il contenuto e' scritto qui e ogni dato passa da esc(), quindi il filtro HTML di Bootstrap e' spento. */

    var STANDING = {
        bannato: { label: 'Bannato', tone: 'bad', icon: 'bi-slash-circle' },
        eliminato: { label: 'Eliminato', tone: 'bad', icon: 'bi-person-x' },
        ammonito: { label: 'Ammonito', tone: 'warn', icon: 'bi-exclamation-triangle' },
        precedenti: { label: 'Con precedenti', tone: 'warn', icon: 'bi-flag' },
        inattivo: { label: 'Inattivo', tone: 'none', icon: 'bi-pause-circle' },
        seguire: { label: 'Media bassa', tone: 'warn', icon: 'bi-graph-down' },
        nuovo: { label: 'Prima valutazione', tone: 'new', icon: 'bi-stars' },
        regolare: { label: 'Regolare finora', tone: 'ok', icon: 'bi-person-check' },
        affidabile: { label: 'Affidabile', tone: 'ok', icon: 'bi-patch-check' }
    };

    function rich(kicker, title, body, tone) {
        return '<div class="rt ' + (tone ? 'rt-' + tone : '') + '"><div class="rt-head"><span>' + kicker + '</span><b>' + title + '</b></div>' + body + '</div>';
    }
    function lines(rows) {
        return '<ul class="rt-list">' + rows.map(function (r) { return '<li><span>' + r[0] + '</span><b>' + r[1] + '</b></li>'; }).join('') + '</ul>';
    }
    function note(text) { return '<p class="rt-note">' + text + '</p>'; }
    /* L'8%, l'11% e l'80% vogliono l'apostrofo: prep('al', 80) da' "all'80%" */
    function prep(word, n) {
        n = Math.round(n);
        var vowel = n === 8 || n === 11 || (n >= 80 && n < 90);
        return (vowel ? { al: 'all\'', dal: 'dall\'', il: 'l\'' }[word] : word + ' ') + n + '%';
    }
    function share(iv) { return Math.round(100 * iv.d / iv.x); }

    /* Il conto della durata, passo per passo, con le stesse regole usate dal server */
    function speedSteps(iv) {
        var l = loss(iv, 'Durata'), short = data.rules.short, p = iv.d / iv.x, curve = data.rules.speed;
        if (!l) { return 'Dal ' + Math.round(100 * curve[curve.length - 1][0]) + '% del tempo tipico in su non si perdono punti.'; }
        if (iv.d < short[0] && iv.x > short[1]) { return 'Meno di un minuto quando di solito ne servono più di ' + short[1] / 60 + ': ' + minus(short[2]) + ' punti.'; }
        if (p <= curve[0][0]) { return 'Sotto il ' + 100 * curve[0][0] + '% del tempo tipico si perde il massimo: ' + minus(curve[0][1]) + ' punti.'; }
        for (var k = 1; k < curve.length; k++) {
            if (p <= curve[k][0]) {
                return 'Chi arriva ' + prep('al', 100 * curve[k - 1][0]) + ' perde ' + curve[k - 1][1] + ' punti, ' + prep('al', 100 * curve[k][0]) + ' ne perde ' + curve[k][1] + ': ' + prep('al', share(iv)) + ', in proporzione, sono <b>' + l[1] + '</b>.';
            }
        }
        return '';
    }

    function answerOf(qid, value) {
        var q = data.questions[qid] || {};
        return (q.o || [])[Number(value)] || 'opzione ' + (Number(value) + 1);
    }
    /* Disegna la griglia com'e' stata compilata: tutte le righe sulla stessa colonna */
    function glyph(qid, value) {
        var q = data.questions[qid] || {}, cols = Math.max(2, Math.min(7, (q.o || []).length || 5)), rows = Math.max(3, Math.min(5, q.r || 4)), html = '';
        var at = Math.min(cols - 1, Number(value) || 0);
        for (var r = 0; r < rows; r++) { for (var c = 0; c < cols; c++) { html += '<circle cx="' + (6 + c * 10) + '" cy="' + (6 + r * 10) + '" r="' + (c === at ? 4 : 2.2) + '"' + (c === at ? ' class="on" style="--n:' + r + '"' : '') + '/>'; } }
        return '<svg class="fq-glyph" viewBox="0 0 ' + (cols * 10 + 2) + ' ' + (rows * 10 + 2) + '" style="--c:' + cols + '" aria-hidden="true">' + html + '</svg>';
    }

    var RICH = {
        score: function (iv) {
            if (iv.s === null) { return rich('Intervista ' + esc(iv.i), 'Senza voto', note('Mancano i dati per fare almeno un controllo.')); }
            var left = 100, bars = '';
            iv.l.forEach(function (l, k) { var w = Math.min(left, l[1]); left -= w; bars = '<i class="lost n' + k + '" style="--v:' + w + '"></i>' + bars; });
            return rich('Intervista ' + esc(iv.i), 'Voto ' + iv.s + ', ' + TIERS[iv.t].one.toLowerCase(),
                '<div class="rt-bar"><i class="kept" style="--v:' + left + '"></i>' + bars + '</div>'
                + lines([['Si parte da', '100']].concat(iv.l.map(function (l) { return [l[0], minus(l[1])]; }), [['Voto', iv.s]]))
                + note('Regolare da ' + data.rules.regular + ' in su, da controllare da ' + data.rules.check + ', sotto è anomala.'), iv.t);
        },
        speed: function (iv) {
            if (!iv.x) { return rich('Durata', time(iv.d), note('Non c\'è un confronto possibile: servono almeno 10 interviste con durata.')); }
            var l = loss(iv, 'Durata');
            return rich('Durata', l ? minus(l[1]) + ' punti' : 'Nella norma', duel(iv)
                + '<div class="rt-text">Ha usato <b>' + prep('il', share(iv)) + '</b> del tempo tipico. ' + speedSteps(iv) + '</div>'
                + note('Il tempo tipico è calcolato su chi ha risposto a un numero di domande simile al suo (' + num(iv.q) + ').'), l ? 'anomala' : 'regolare');
        },
        open: function (iv) {
            if (!iv.o[1]) { return rich('Risposte aperte', 'Nessuna', note('Questa intervista non ha risposte aperte da controllare.')); }
            var l = loss(iv, 'Aperte'), rows = openByIid[iv.i] || [], shown = rows.slice(0, 4);
            return rich('Risposte aperte', l ? minus(l[1]) + ' punti' : 'Nessun problema',
                '<ul class="rt-answers">' + shown.map(function (o) {
                    return '<li class="' + (o.f ? 'is-fake' : '') + '"><q>' + esc(o.a.length > 120 ? o.a.slice(0, 120) + '…' : o.a) + '</q><small>' + esc(o.q) + (o.f ? ', ' + esc(o.w.toLowerCase()) : '') + '</small></li>';
                }).join('') + '</ul>' + note((iv.o[0] ? num(iv.o[0]) + (iv.o[0] === 1 ? ' sospetta' : ' sospette') + ' su ' : 'In tutto ') + num(iv.o[1])
                    + (iv.o[1] > shown.length ? '. Le altre sono nella scheda Risposte aperte.' : '.')), l ? 'anomala' : 'regolare');
        },
        grid: function (iv) {
            if (!iv.g) { return rich('Griglie', 'Non valutabili', note('Servono almeno 3 griglie da 4 righe in cui di solito le risposte sono varie.')); }
            var l = loss(iv, 'Griglie');
            return rich('Griglie', l ? minus(l[1]) + ' punti' : 'Nessun problema',
                '<div class="rt-text">Stessa risposta su tutte le righe in <b>' + iv.g[0] + '</b> griglie su ' + iv.g[1] + '.</div>'
                + (iv.g[2].length ? '<ul class="rt-grids">' + iv.g[2].slice(0, 4).map(function (g) {
                    return '<li>' + glyph(g[0], g[1]) + '<span>' + esc(codeOf(g[0])) + '<small>sempre “' + esc(answerOf(g[0], g[1])) + '”</small></span></li>';
                }).join('') + '</ul>' : '')
                + note((iv.g[2].length > 4 ? 'E altre ' + (iv.g[2].length - 4) + '. ' : '') + 'Si perdono punti oltre il ' + 100 * data.rules.grid[0][0] + '% di griglie uguali, fino a ' + minus(data.rules.grid[1][1]) + '.'), l ? 'anomala' : 'regolare');
        },
        dup: function (iv) {
            if (!dup.done) { return rich('Duplicati', 'Non ancora controllati', note('Avvia Controlla duplicati in alto nella pagina: qui comparirà chi somiglia troppo ad altri.')); }
            var d = dup.by[iv.i];
            if (!d) { return rich('Duplicati', 'Nessun gruppo', note('Non fa parte di gruppi di interviste troppo simili.'), 'regolare'); }
            return rich('Duplicati', d.clone ? 'Possibile clone' : 'Gruppo sospetto', lines([['Interviste nel gruppo', num(d.size)], ['Risposte uguali', d.pct + '%']])
                + note('Non toglie punti al voto. I dettagli sono in alto nella pagina, gruppo ' + d.n + '.'), 'anomala');
        },
        user: function (iv) {
            var h = iv.h;
            if (!h) { return rich(esc(iv.p), esc(iv.u), note('Persona di un panel esterno: nel CMS non c\'è uno storico.')); }
            var facts = [];
            if (h.active === 8) { facts.push(['Account', 'bannato']); }
            if (h.active === 9) { facts.push(['Account', 'eliminato']); }
            if (h.active === 0) { facts.push(['Account', 'inattivo']); }
            if (h.malus) { facts.push(['Malus ricevuti', num(h.malus)]); }
            if (h.warned) { facts.push(['Ammonito per duplicati', 'sì']); }
            if (h.similar) { facts.push(['Segnalato come duplicato', num(h.similar) + (h.similar === 1 ? ' ricerca' : ' ricerche')]); }
            if (h.flagged) { facts.push(['Bad Quality altrove', num(h.flagged)]); }
            return rich(esc(iv.n || iv.u), STANDING[h.status].label,
                '<div class="rt-stats"><div><b>' + num(h.count) + '</b><span>altre interviste valutate</span></div><div><b>' + (h.average === null ? '–' : h.average) + '</b><span>voto medio</span></div><div><b>' + num(h.anomalous) + '</b><span>anomale</span></div></div>'
                + (facts.length ? lines(facts) : '')
                + note((facts.length ? '' : 'Nessun precedente. ') + (h.registered ? 'Iscritto dal ' + day(h.registered) + '/' + h.registered.slice(0, 4) + '. ' : '') + 'Questa intervista non è compresa.' + (iv.e ? '<br>' + esc(iv.e) : '')), STANDING[h.status].tone);
        },
        calc: function () {
            var curve = data.rules.speed.slice().reverse();
            return rich('Durata', 'Come si calcola', '<ol class="rt-steps"><li>Si prende chi ha risposto a un numero di domande simile.</li>'
                + '<li>La mediana del loro tempo per domanda dà il <b>tempo tipico</b>, cioè il 100%.</li>'
                + '<li>Si perdono punti solo se si va troppo veloci, sempre di più:</li></ol>'
                + '<div class="rt-stats">' + curve.map(function (c) { return '<div><b>' + (c[1] ? minus(c[1]) : '0') + '</b><span>' + prep('al', 100 * c[0]) + '</span></div>'; }).join('') + '</div>'
                + note('Fra un valore e l\'altro i punti crescono in modo graduale. Chi è lento non perde nulla.'));
        },
        question: function (iv, el) {
            var id = el.dataset.q, q = data.questions[id] || {}, value = el.dataset.a, n = (view.flatBy[id] || []).length;
            return rich('Griglia ' + esc(codeOf(id)) + (q.r ? ', ' + q.r + ' righe' : ''), esc(q.t || 'Testo non disponibile'),
                (value !== undefined ? '<div class="rt-given">' + glyph(id, value) + '<span>Ha risposto sempre<b>' + esc(answerOf(id, value)) + '</b></span></div>' : '')
                + ((q.o || []).length && value === undefined ? '<div class="rt-text">' + q.o.slice(0, 10).map(esc).join(' · ') + '</div>' : '')
                + note(people(n) + ' con una sola risposta su tutte le righe.'));
        },
        ask: function (iv, el) { return rich('Domanda', esc(el.textContent), '<div class="rt-text">' + esc(el.dataset.t || 'Testo non disponibile') + '</div>'); }
    };
    function codeOf(id) { return (data.questions[id] || {}).c || id; }

    function richContent(el) {
        var holder = el.closest('[data-iid]');
        return RICH[el.dataset.rich](holder ? byIid[holder.dataset.iid] : null, el);
    }

    /* ---------------- Elenco ---------------- */

    var CONTROLS = [['speed', 'Durata', 'bi-stopwatch'], ['open', 'Aperte', 'bi-chat-left-text'], ['grid', 'Griglie', 'bi-grid-3x3']];

    function controlHtml(iv) {
        return '<div class="fq-checks">' + CONTROLS.map(function (c) {
            var l = loss(iv, c[1]), can = iv.c.indexOf(c[0]) !== -1;
            var tone = !can ? 'na' : (l ? (l[1] >= 30 ? 'bad' : 'warn') : 'ok');
            var label = c[1] + ': ' + (!can ? 'non controllabile' : (l ? minus(l[1]) + ' punti' : 'nessun problema'));
            return '<span class="fq-check is-' + tone + '" tabindex="0" role="img" aria-label="' + label + '" data-rich="' + c[0] + '"><i class="bi ' + c[2] + '"></i><b>' + (l ? minus(l[1]) : (can ? '<i class="bi bi-check-lg"></i>' : '–')) + '</b></span>';
        }).join('') + dupHtml(iv) + '</div>';
    }
    function dupHtml(iv) {
        var d = dup.by[iv.i];
        return '<span class="fq-check is-' + (!dup.done ? 'na' : (d ? 'bad' : 'ok')) + '" tabindex="0" role="img" aria-label="Duplicati: ' + (!dup.done ? 'non ancora controllati' : (d ? 'in un gruppo' : 'nessun gruppo')) + '" data-rich="dup"><i class="bi bi-people"></i><b>'
            + (!dup.done ? '?' : (d ? num(d.size) : '<i class="bi bi-check-lg"></i>')) + '</b></span>';
    }
    function userHtml(iv) {
        var s = iv.h ? STANDING[iv.h.status] : { label: 'Panel esterno', tone: 'none', icon: 'bi-globe' };
        return '<div class="fq-user"><div class="fq-who"><b>' + (iv.n ? esc(iv.n) : uid(iv)) + '</b>' + (iv.n ? uid(iv) : '') + '</div>'
            + '<span class="fq-standing is-' + s.tone + '" tabindex="0" data-rich="user"><i class="bi ' + s.icon + '" aria-hidden="true"></i>' + s.label + '</span></div>';
    }

    function renderFilters() {
        var others = view.base.filter(function (iv) { return matches(iv, 'tier'); }), c = countTiers(others);
        $('fqTiers').innerHTML = [''].concat(ORDER.filter(function (t) { return t !== 'nessuno' || c.nessuno; })).map(function (t) {
            return '<button type="button" data-tier="' + t + '" class="' + (t ? 't-' + t : '') + '" aria-pressed="' + (state.tier === t) + '">' + (t ? '<i></i>' + TIERS[t].many : 'Tutte')
                + ' <span>' + num(t ? c[t] : others.length) + '</span></button>';
        }).join('');
        $('fqArea').value = state.area;
        var found = {};
        view.base.forEach(function (iv) { found[iv.h ? iv.h.status : 'esterno'] = true; });
        $('fqStanding').innerHTML = '<option value="">Qualsiasi utente</option>' + Object.keys(STANDING).filter(function (s) { return found[s]; }).map(function (s) {
            return '<option value="' + s + '">' + STANDING[s].label + '</option>';
        }).join('') + (found.esterno ? '<option value="esterno">Panel esterno</option>' : '');
        $('fqStanding').value = state.standing;
    }

    function renderChips() {
        var chips = [];
        if (state.flagged) { chips.push(['flagged', 'Bad Quality']); }
        if (state.bin !== null) { chips.push(['bin', 'Voto ' + binName(state.bin)]); }
        if (state.day) { chips.push(['day', 'Giorno ' + day(state.day)]); }
        var html = chips.map(function (c) {
            return '<button type="button" data-clear="' + c[0] + '" aria-label="Togli il filtro ' + esc(c[1]) + '">' + esc(c[1]) + ' <i class="bi bi-x-lg" aria-hidden="true"></i></button>';
        }).join('');
        // Con un numero esatto si mostra solo quella: le altre restano a un clic
        if (view.exact && !state.loose) {
            var also = view.base.filter(function (iv) { return contains(iv, state.q); }).length - 1;
            if (also > 0) { html += '<button type="button" id="fqLoose">Mostra anche ' + (also === 1 ? 'l\'altra che contiene' : 'le altre ' + num(also) + ' che contengono') + ' “' + esc(state.q) + '”</button>'; }
        }
        if (filtered()) { html += '<button type="button" data-clear="all">Togli i filtri</button>'; }
        $('fqChips').innerHTML = html;
    }

    function renderList() {
        view.list = view.base.filter(function (iv) { return matches(iv); }).sort(SORTS[state.sort]);
        // Una selezione nascosta da un filtro potrebbe essere segnalata senza accorgersene
        var visible = {};
        view.list.forEach(function (iv) { visible[iv.i] = true; });
        Object.keys(state.picked).forEach(function (iid) { if (!visible[iid]) { delete state.picked[iid]; } });
        state.page = Math.min(state.page, lastPage(view.list.length));

        renderFilters();
        renderChips();
        $('fqListCount').textContent = (filtered() ? num(view.list.length) + ' su ' + num(view.base.length) + ' interviste' : people(view.base.length))
            + (state.panel ? ' del panel ' + state.panel : '');
        var panels = !$('fqPanels').hidden;
        write($('fqList'), view.list.length
            ? '<div class="fq-scroll"><table class="fq-table fq-ivs"><thead><tr><th><input type="checkbox" id="fqPickAll" aria-label="Seleziona le interviste di questa pagina"></th><th>Voto</th><th>Intervista</th><th>Utente</th><th>Controlli</th><th><span class="visually-hidden">Azioni</span></th></tr></thead><tbody>'
                + pageOf(view.list, state.page).map(function (iv, k) { return rowHtml(iv, k, panels); }).join('') + '</tbody></table></div>' + pager('list', view.list.length, state.page)
            : '<p class="fq-empty">' + (view.base.length ? 'Nessuna intervista con questi filtri.' : 'Nessuna intervista completa trovata.') + '</p>');
        syncPicked();
        syncFloat();
        if (!mosaic.intro) { drawMosaicNow(); }
    }
    function drawMosaicNow() { if (performance.now() - mosaic.start > 900 || calm) { drawMosaic(1); } }

    function lastPage(all) { return Math.max(0, Math.ceil(all / PAGE) - 1); }
    function pageOf(rows, page) { return rows.slice(page * PAGE, (page + 1) * PAGE); }
    function pager(what, all, page) {
        var last = lastPage(all);
        if (!last) { return ''; }
        function go(to, icon, label, off) { return '<button type="button" data-page="' + what + ':' + to + '" aria-label="' + label + '"' + (off ? ' disabled' : '') + '><i class="bi bi-chevron-' + icon + '" aria-hidden="true"></i></button>'; }
        return '<nav class="fq-pager" aria-label="Pagine"><span>' + num(page * PAGE + 1) + '-' + num(Math.min(all, (page + 1) * PAGE)) + ' di ' + num(all) + '</span>'
            + go(0, 'double-left', 'Prima pagina', !page) + go(page - 1, 'left', 'Pagina precedente', !page)
            + '<b>Pagina ' + num(page + 1) + ' di ' + num(last + 1) + '</b>'
            + go(page + 1, 'right', 'Pagina successiva', page === last) + go(last, 'double-right', 'Ultima pagina', page === last) + '</nav>';
    }

    function rowHtml(iv, k, panels) {
        return '<tr class="t-' + iv.t + (iv.b ? ' is-flagged' : '') + (state.hit === iv.i ? ' is-hit' : '') + '" data-iid="' + esc(iv.i) + '" style="--k:' + k + '">'
            + '<td>' + (iv.r && !iv.b ? '<input type="checkbox" data-pick aria-label="Seleziona intervista ' + esc(iv.i) + '"' + (state.picked[iv.i] ? ' checked' : '') + '>' : '') + '</td>'
            + '<td><div class="fq-ring" tabindex="0" data-rich="score" style="--v:' + (iv.s || 0) + '"><span>' + (iv.s === null ? '–' : iv.s) + '</span></div></td>'
            + '<td class="fq-iv"><b>' + esc(iv.i) + '</b>' + (iv.w ? '<small>' + when(iv).replace(' alle ', ', ') + '</small>' : '') + (panels ? '<small>' + esc(iv.p) + '</small>' : '') + '</td>'
            + '<td>' + userHtml(iv) + '</td><td>' + controlHtml(iv) + '</td><td class="fq-do">'
            + (!iv.r ? '' : (iv.b ? '<span class="fq-stamp">Bad Quality' + (iv.by ? ', da ' + esc(iv.by) : '') + '</span><button type="button" class="fq-btn" data-flag="0">Ripristina</button>'
                : '<button type="button" class="fq-btn fq-btn-hot" data-flag="1" aria-label="Segnala l\'intervista ' + esc(iv.i) + ' come Bad Quality">Segnala</button>')) + '</td></tr>';
    }

    function duel(iv) {
        var top = Math.max(iv.d, iv.x) || 1;
        return '<div class="fq-duel"><span>Impiegato</span><i style="--v:' + 100 * iv.d / top + '"></i><b>' + time(iv.d) + '</b>'
            + '<span>Tipico</span><i class="is-usual" style="--v:' + 100 * iv.x / top + '"></i><b>' + time(iv.x) + '</b></div>';
    }

    function syncPicked() {
        var n = Object.keys(state.picked).length, boxes = document.querySelectorAll('#fqList [data-pick]');
        $('fqBulk').hidden = !n;
        $('fqBulkCount').textContent = people(n) + (n === 1 ? ' selezionata' : ' selezionate');
        if ($('fqPickAll')) {
            $('fqPickAll').disabled = !boxes.length;
            $('fqPickAll').checked = boxes.length > 0 && [].every.call(boxes, function (b) { return b.checked; });
        }
    }

    var listSeen = false;
    function syncFloat() {
        $('fqFloat').hidden = !filtered() || listSeen;
        $('fqFloatText').textContent = people(view.list.length) + ' con i filtri attivi';
    }

    /* ---------------- Vai a un'intervista ---------------- */

    var finder = { rows: [], at: 0 };
    function find() {
        var q = $('fqFind').value.trim().toLowerCase(), box = $('fqFindList');
        // Prima il numero esatto, poi cio' che inizia cosi', poi cio' che lo contiene
        var rank = function (iv) {
            var id = iv.i, u = iv.u.toLowerCase();
            return id === q || u === q ? 0 : (id.indexOf(q) === 0 ? 1 : (u.indexOf(q) === 0 || iv.n.toLowerCase().indexOf(q) === 0 ? 2 : 3));
        };
        finder.rows = !q ? [] : data.interviews.filter(function (iv) { return contains(iv, q); })
            .sort(function (a, b) { return rank(a) - rank(b) || a.i - b.i; }).slice(0, 7);
        finder.at = 0;
        box.hidden = !q;
        $('fqFind').setAttribute('aria-expanded', Boolean(q));
        box.innerHTML = finder.rows.length ? finder.rows.map(function (iv, k) {
            return '<li role="option" id="fqFind' + k + '" data-find="' + k + '" aria-selected="' + (k === 0) + '" class="t-' + iv.t + '"><em>' + (iv.s === null ? '–' : iv.s) + '</em><span><b>Intervista ' + esc(iv.i) + '</b>' + esc((iv.n ? iv.n + ', ' : '') + iv.u) + '</span></li>';
        }).join('') : '<li class="is-none">Nessuna intervista trovata</li>';
        point(0);
    }
    function point(k) {
        finder.at = finder.rows.length ? (k + finder.rows.length) % finder.rows.length : 0;
        document.querySelectorAll('#fqFindList [role=option]').forEach(function (li, n) { li.setAttribute('aria-selected', n === finder.at); });
        if (finder.rows.length) { $('fqFind').setAttribute('aria-activedescendant', 'fqFind' + finder.at); } else { $('fqFind').removeAttribute('aria-activedescendant'); }
    }
    function closeFinder() { $('fqFindList').hidden = true; $('fqFind').setAttribute('aria-expanded', 'false'); }
    function pickFound(k) {
        var iv = finder.rows[k];
        if (!iv) { return; }
        closeFinder();
        $('fqFind').value = '';
        focusOn(iv.i);
    }

    /* ---------------- Dettagli in schede ---------------- */

    function tabRows() {
        var inPanel = function (iid) { return byIid[iid] && (!state.panel || byIid[iid].p === state.panel); };
        return {
            open: data.open.filter(function (o) { return inPanel(o.i); }),
            speed: view.base.filter(function (iv) { return iv.x; }).sort(function (a, b) { return a.d / a.x - b.d / b.x; }),
            grid: view.base.filter(function (iv) { return iv.g && iv.g[0]; }).sort(function (a, b) { return b.g[0] / b.g[1] - a.g[0] / a.g[1] || b.g[0] - a.g[0] || a.i - b.i; })
        };
    }

    function renderTabs() {
        view.tabs = tabRows();
        view.flatBy = {};
        view.tabs.grid.forEach(function (iv) { iv.g[2].forEach(function (g) { (view.flatBy[g[0]] = view.flatBy[g[0]] || []).push(iv.i); }); });
        var counts = {
            open: view.tabs.open.filter(function (o) { return o.f; }).length,
            speed: view.tabs.speed.filter(function (iv) { return loss(iv, 'Durata'); }).length,
            grid: view.tabs.grid.filter(function (iv) { return loss(iv, 'Griglie'); }).length
        };
        document.querySelectorAll('.fq-tabs button').forEach(function (b) {
            var on = b.dataset.tab === state.tab;
            b.setAttribute('aria-selected', on);
            b.tabIndex = on ? 0 : -1;
            b.querySelector('em').textContent = counts[b.dataset.tab] ? num(counts[b.dataset.tab]) : '';
        });
        $('fqPane').setAttribute('aria-labelledby', 'fqTab-' + state.tab);

        var intro = {
            open: 'Risposte che sembrano scritte a caso. Se ne trovi una valida, segnala che va bene: vale per tutte le ricerche.',
            speed: 'Ogni punto è un\'intervista. Più è a sinistra, meno tempo ha impiegato rispetto a chi ha fatto un percorso simile, e più punti perde.',
            grid: 'Griglie compilate mettendo la stessa risposta su tutte le righe. Clicca una domanda per vedere chi lo ha fatto.'
        }[state.tab];
        write($('fqPane'), '<div class="fq-pane-head"><p>' + intro + (state.tab === 'speed' ? ' <button type="button" class="fq-how" data-rich="calc"><i class="bi bi-info-circle" aria-hidden="true"></i> Come si calcola</button>' : '') + '</p><div class="fq-tools">'
            + '<input type="search" class="fq-input" id="fqTabSearch" value="' + esc(state.tabQ) + '" placeholder="' + (state.tab === 'open' ? 'Cerca ID, UID o testo' : 'Cerca ID, UID o nome') + '" aria-label="Cerca nella scheda">'
            + (state.tab === 'open' ? '<button type="button" class="fq-btn" id="fqAllOpen" aria-pressed="' + state.allOpen + '">' + (state.allOpen ? 'Mostra solo le sospette' : 'Mostra tutte') + '</button>' : '')
            + '<button type="button" class="fq-btn" id="fqTabCsv"><i class="bi bi-download" aria-hidden="true"></i> Scarica Excel (.csv)</button></div></div>'
            + (state.tab === 'speed' && view.tabs.speed.length ? '<div id="fqSpeed" class="fq-chart fq-swarm"></div><p id="fqSlow" class="fq-note fq-slow"></p>' : '')
            + (state.tab === 'grid' ? '<div id="fqGrids" class="fq-gridcards"></div>' : '')
            + '<div id="fqTabTable"></div>');
        if (state.tab === 'grid') { renderGridCards(); }
        renderTabTable();
        if (state.tab === 'speed' && view.tabs.speed.length) { renderSpeed(); }
    }

    function currentTabRows() {
        var q = state.tabQ, rows = view.tabs[state.tab].filter(function (row) {
            return (state.tab !== 'open' || state.allOpen || row.f)
                && (state.tab !== 'grid' || !state.gridQ || row.g[2].some(function (g) { return String(g[0]) === state.gridQ; }));
        });
        if (!q) { return rows; }
        var exact = rows.filter(function (row) { return row.i === q; });
        return exact.length ? exact : rows.filter(function (row) { return contains(byIid[row.i], q) || (state.tab === 'open' && row.a.toLowerCase().indexOf(q) !== -1); });
    }

    /* Le domande piu' appiattite: spesso dicono qualcosa del questionario, non solo di chi risponde */
    function renderGridCards() {
        var ids = Object.keys(view.flatBy).sort(function (a, b) { return view.flatBy[b].length - view.flatBy[a].length; }).slice(0, 8);
        if (state.gridQ && ids.indexOf(state.gridQ) === -1) { ids.push(state.gridQ); }
        var top = ids.length ? view.flatBy[ids[0]].length : 1;
        write($('fqGrids'), ids.map(function (id, k) {
            var tally = {};
            view.flatBy[id].forEach(function (iid) { var v = byIid[iid].g[2].filter(function (g) { return String(g[0]) === id; })[0][1]; tally[v] = (tally[v] || 0) + 1; });
            var usual = Object.keys(tally).sort(function (a, b) { return tally[b] - tally[a]; })[0];
            return '<button type="button" class="fq-gridcard" data-gridq="' + esc(id) + '" data-rich="question" data-q="' + esc(id) + '" aria-pressed="' + (state.gridQ === id) + '" style="--k:' + k + ';--v:' + 100 * view.flatBy[id].length / top + '">'
                + glyph(id, usual) + '<span><b>' + esc(codeOf(id)) + '</b>' + people(view.flatBy[id].length) + '</span><i></i></button>';
        }).join(''));
    }

    function idCell(iv) { return '<button type="button" class="fq-link" data-go="' + esc(iv.i) + '" aria-label="Vai all\'intervista ' + esc(iv.i) + '">' + esc(iv.i) + '</button>'; }
    function pointsCell(iv, area, kind) {
        var l = loss(iv, area);
        return '<span class="fq-check is-' + (l ? (l[1] >= 30 ? 'bad' : 'warn') : 'ok') + '" tabindex="0" data-rich="' + kind + '"><b>' + (l ? minus(l[1]) : '0') + '</b></span>';
    }

    var TABLES = {
        open: {
            head: ['Intervista', 'Utente', 'Domanda', 'Risposta', ''],
            row: function (o) {
                var iv = byIid[o.i];
                return '<td>' + idCell(iv) + '</td><td>' + userHtml(iv) + '</td>'
                    + '<td><span class="fq-code" tabindex="0" data-rich="ask" data-t="' + esc(o.t) + '">' + esc(o.q) + '</span></td>'
                    + '<td class="is-answer"><q>' + esc(o.a) + '</q>' + (o.f ? '<small>' + esc(o.w) + '</small>' : '') + '</td>'
                    + '<td><div class="fq-actions">' + (o.f ? '<button type="button" class="fq-btn" data-word="whitelist">Va bene</button>' : '')
                    + (o.w === 'È nella blacklist' ? '' : '<button type="button" class="fq-btn" data-word="blacklist">Senza senso</button>') + '</div></td>';
            },
            empty: function () { return state.allOpen ? 'Nessuna risposta aperta.' : 'Nessuna risposta aperta sospetta.'; }
        },
        speed: {
            head: ['Intervista', 'Utente', 'Tempo impiegato (traguardo = tempo tipico)', 'Punti'],
            row: function (iv) {
                var p = share(iv), l = loss(iv, 'Durata');
                return '<td>' + idCell(iv) + '</td><td>' + userHtml(iv) + '</td><td><div class="fq-track is-' + (l ? (l[1] >= 30 ? 'bad' : 'warn') : 'ok') + '" tabindex="0" data-rich="speed"><div><i style="--v:' + Math.min(100, p) + '"><b>' + p + '%</b></i></div>'
                    + '<span>' + time(iv.d) + ' invece di ' + time(iv.x) + '</span></div></td><td>' + pointsCell(iv, 'Durata', 'speed') + '</td>';
            },
            empty: function () { return 'Servono almeno 10 interviste con durata per fare un confronto.'; }
        },
        grid: {
            head: ['Intervista', 'Utente', 'Griglie tutte uguali', 'Domande', 'Punti'],
            row: function (iv) {
                var cells = '';
                for (var k = 0; k < Math.min(iv.g[1], 20); k++) { cells += '<i class="' + (k < iv.g[0] ? 'on' : '') + '" style="--n:' + k + '"></i>'; }
                return '<td>' + idCell(iv) + '</td><td>' + userHtml(iv) + '</td><td><div class="fq-cells"><span>' + cells + '</span><b>' + iv.g[0] + ' su ' + iv.g[1] + '</b></div></td><td><div class="fq-qchips">'
                    + iv.g[2].map(function (g) { return '<span class="fq-qchip" tabindex="0" data-rich="question" data-q="' + esc(g[0]) + '" data-a="' + esc(g[1]) + '">' + esc(codeOf(g[0])) + '</span>'; }).join('')
                    + '</div></td><td>' + pointsCell(iv, 'Griglie', 'grid') + '</td>';
            },
            empty: function () { return 'Nessuna griglia compilata con una sola risposta.'; }
        }
    };

    function renderTabTable() {
        var rows = currentTabRows(), table = TABLES[state.tab];
        state.tabPage = Math.min(state.tabPage, lastPage(rows.length));
        var cut = state.tab === 'open' && data.openTotal > data.open.length
            ? '<p class="fq-note fq-cut">Caricate le prime ' + num(data.open.length) + ' risposte su ' + num(data.openTotal) + ', partendo dalle sospette.</p>' : '';
        write($('fqTabTable'), rows.length
            ? cut + '<div class="fq-scroll"><table class="fq-table"><thead><tr>' + table.head.map(function (h) { return '<th scope="col">' + h + '</th>'; }).join('') + '</tr></thead><tbody>'
                + pageOf(rows, state.tabPage).map(function (r, k) { return '<tr data-iid="' + esc(r.i) + '" data-row="' + view.tabs[state.tab].indexOf(r) + '" style="--k:' + k + '">' + table.row(r) + '</tr>'; }).join('') + '</tbody></table></div>' + pager('tab', rows.length, state.tabPage)
            : '<p class="fq-empty">' + (state.tabQ ? 'Nessun risultato per questa ricerca.' : table.empty()) + '</p>');
    }

    /* Uno sciame: a parita' di tempo i punti si dispongono sopra e sotto, quindi dove e' largo c'e' piu' gente */
    function renderSpeed() {
        var rows = view.tabs.speed, columns = {}, top = 1, curve = data.rules.speed, wide = $('fqSpeed').clientWidth > 700;
        // Oltre il doppio del tempo tipico non si perde nulla: ammassati sul bordo schiaccerebbero gli altri
        var slow = rows.filter(function (iv) { return iv.d > 2 * iv.x; }).length;
        $('fqSlow').textContent = slow ? 'Non sono nel grafico ' + people(slow) + ' oltre il 200% del tempo tipico: per la durata non perdono punti.' : '';
        var dots = rows.filter(function (iv) { return iv.d <= 2 * iv.x; }).map(function (iv) {
            var x = 100 * iv.d / iv.x, col = Math.round(x / 2), k = columns[col] = (columns[col] || 0) + 1;
            var y = (k % 2 ? 1 : -1) * Math.floor(k / 2), l = loss(iv, 'Durata');
            top = Math.max(top, Math.abs(y));
            return { value: [x, y], iid: iv.i, points: l ? l[1] : 0 };
        });
        var size = rows.length > 3000 ? 3.5 : (rows.length > 800 ? 5.5 : 9);
        var color = function (p) { return p >= 30 ? '#f87171' : (p ? '#fbbf24' : '#4ade80'); };
        dots.forEach(function (d) { d.itemStyle = { color: color(d.points) }; });
        var zone = function (from, to, text, tint) { return [{ xAxis: from, name: wide ? text : '', itemStyle: { color: tint } }, { xAxis: to }]; };
        var at = curve.map(function (c) { return 100 * c[0]; });
        var hover = {
            trigger: 'item', className: 'tip-chart', textStyle: { color: '#f1f5f9' }, confine: true, formatter: function (p) {
                var iv = byIid[p.data.iid];
                return iv ? '<b>Intervista ' + esc(iv.i) + '</b><br>' + time(iv.d) + ' invece di ' + time(iv.x) + ' (' + share(iv) + '%)<br>' + (p.data.points ? minus(p.data.points) + ' punti' : 'Nessun punto tolto') : '';
            }
        };
        chart('fqSpeed', {
            animationDuration: 1100,
            animationDelay: function (k) { return Math.min(900, dots[k] ? dots[k].value[0] * 6 : 0); },
            tooltip: hover,
            grid: { left: 14, right: 26, top: 34, bottom: 6, containLabel: true },
            xAxis: {
                type: 'value', min: 0, max: 200, interval: wide ? 20 : 50, splitLine: { show: false }, axisLine: { show: false }, axisTick: { show: false },
                axisLabel: { color: '#b6c3d6', formatter: function (v) { return v + '%'; } }
            },
            yAxis: { type: 'value', min: -top - 1, max: top + 1, show: false },
            series: [{
                type: 'scatter', symbolSize: size, cursor: 'pointer', data: dots, itemStyle: { opacity: .9 }, emphasis: { scale: 1.8 },
                markArea: {
                    silent: true, label: { color: '#e2e8f0', fontWeight: 600, fontSize: 11, position: 'top' },
                    data: [
                        zone(0, at[0], minus(curve[0][1]) + ' punti', 'rgba(248,113,113,.26)'),
                        zone(at[0], at[1], 'da ' + minus(curve[0][1]) + ' a ' + minus(curve[1][1]), 'rgba(248,113,113,.15)'),
                        zone(at[1], at[2], 'da ' + minus(curve[1][1]) + ' a ' + minus(curve[2][1]), 'rgba(251,191,36,.13)'),
                        zone(at[2], at[3], '', 'rgba(251,191,36,.06)')
                    ]
                },
                markLine: {
                    silent: true, symbol: 'none', lineStyle: { color: '#fff', type: 'dashed', opacity: .8 },
                    label: { formatter: 'Tempo tipico', color: '#fff', fontWeight: 700, position: 'end' }, data: [{ xAxis: 100 }]
                }
            }, {
                // Le piu' veloci pulsano
                type: 'effectScatter', symbolSize: size + 3, cursor: 'pointer', rippleEffect: { scale: calm ? 1 : 3.2, brushType: 'stroke' },
                data: dots.filter(function (d) { return d.points >= 30; }).slice(0, 5)
            }]
        }, function (p) { if (p.data && p.data.iid) { focusOn(p.data.iid); } });
    }

    /* ---------------- Duplicati ---------------- */

    var dup = { done: false, running: false, groups: 0, by: {} };

    function showDup(open) {
        $('fqDupPane').hidden = !open;
        $('fqDupBtn').setAttribute('aria-expanded', open);
    }
    function renderDupBtn() {
        var btn = $('fqDupBtn');
        btn.classList.toggle('is-running', dup.running);
        btn.classList.toggle('is-found', dup.done && !dup.running && dup.groups > 0);
        btn.classList.toggle('is-clean', dup.done && !dup.running && !dup.groups);
        $('fqDupText').textContent = dup.running ? 'Confronto in corso' : (!dup.done ? 'Controlla duplicati'
            : (dup.groups ? num(dup.groups) + (dup.groups === 1 ? ' gruppo sospetto' : ' gruppi sospetti') : 'Nessun gruppo sospetto'));
    }
    /* similarity.js avvisa quando parte e quando finisce: i risultati arrivano anche nell'elenco */
    function bindDup() {
        $('simPanel').addEventListener('similarity:start', function () { dup.running = true; renderDupBtn(); });
        // Il primo clic avvia il controllo, i successivi aprono e chiudono i risultati
        $('fqDupBtn').addEventListener('click', function () {
            if (dup.done || dup.running) { showDup($('fqDupPane').hidden); return; }
            showDup(true);
            $('btnSimilarity').click();
        });
        $('simClose').addEventListener('click', function () { showDup(false); $('fqDupBtn').focus(); });
        $('simPanel').addEventListener('similarity:end', function (e) {
            dup.running = false;
            if (e.detail) {
                dup.done = true;
                dup.by = {};
                dup.groups = e.detail.length;
                e.detail.forEach(function (g, n) {
                    g.members.forEach(function (m) {
                        // Una persona in piu' gruppi: vale il primo, i cloni vengono per primi
                        if (m.core && !dup.by[m.iid]) { dup.by[m.iid] = { n: n + 1, clone: g.kind === 'clone', size: g.size, pct: g.pct }; }
                    });
                });
            }
            renderDupBtn();
            applyFilters();
        });
    }

    /* ---------------- Azioni ---------------- */

    function csv(name, head, rows) {
        // L'apostrofo impedisce a Excel di eseguire come formula una risposta che inizia con =, +, - o @
        var cell = function (v) { v = String(v === null || v === undefined ? '' : v); return '"' + (/^[=+\-@\t\r]/.test(v) && isNaN(v) ? '\'' : '') + v.replace(/"/g, '""') + '"'; };
        var text = '\ufeff' + [head].concat(rows).map(function (r) { return r.map(cell).join(';'); }).join('\r\n');
        var a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([text], { type: 'text/csv;charset=utf-8;' }));
        a.download = name + '_' + root.dataset.prj + '_' + root.dataset.sid + '.csv';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
    }
    function csvList() {
        csv('qualita', ['ID', 'UID', 'Nome', 'Email', 'Panel', 'Voto', 'Esito', 'Bad Quality', 'Durata (secondi)', 'Data', 'Utente', 'Altre interviste valutate', 'Voto medio altrove', 'Motivi'], view.list.map(function (iv) {
            return [iv.i, iv.u, iv.n, iv.e, iv.p, iv.s, TIERS[iv.t].one, iv.b ? 'Sì' : 'No', iv.d, iv.w, iv.h ? STANDING[iv.h.status].label : 'Panel esterno', iv.h ? iv.h.count : '', iv.h ? iv.h.average : '', iv.l.map(function (l) { return l[0] + ' ' + minus(l[1]) + ': ' + l[2]; }).join(' | ')];
        }));
    }
    function csvTab() {
        var rows = currentTabRows();
        if (state.tab === 'open') {
            csv('aperte', ['ID', 'UID', 'Panel', 'Domanda', 'Risposta', 'Sospetta', 'Motivo'], rows.map(function (o) { return [o.i, byIid[o.i].u, byIid[o.i].p, o.q, o.a, o.f ? 'Sì' : 'No', o.w]; }));
        } else if (state.tab === 'speed') {
            csv('durata', ['ID', 'UID', 'Panel', 'Durata (secondi)', 'Tempo tipico (secondi)', 'Percentuale del tempo tipico', 'Punti tolti'], rows.map(function (iv) {
                return [iv.i, iv.u, iv.p, iv.d, iv.x, Math.round(100 * iv.d / iv.x), (loss(iv, 'Durata') || [0, 0])[1]];
            }));
        } else {
            csv('griglie', ['ID', 'UID', 'Panel', 'Griglie tutte uguali', 'Griglie valutate', 'Domande', 'Punti tolti'], rows.map(function (iv) {
                return [iv.i, iv.u, iv.p, iv.g[0], iv.g[1], iv.g[2].map(function (g) { return codeOf(g[0]) + ': ' + answerOf(g[0], g[1]); }).join(', '), (loss(iv, 'Griglie') || [0, 0])[1]];
            }));
        }
    }

    function flag(btn, iid, on) {
        btn.disabled = true;
        ask(on ? root.dataset.flag : root.dataset.unflag, { iid: iid }).then(function () {
            byIid[iid].b = on ? 1 : 0;
            byIid[iid].by = null;
            delete state.picked[iid];
            renderKpis();
            renderList();
            say('success', on ? 'Intervista segnalata come Bad Quality' : 'Intervista ripristinata');
        }).catch(function (e) { btn.disabled = false; say('error', 'Operazione non riuscita', e.message); });
    }

    function flagPicked() {
        var iids = Object.keys(state.picked), btn = $('fqBulkFlag');
        if (!iids.length || !confirm('Segnalare ' + people(iids.length) + ' come Bad Quality? I premi collegati vengono revocati.')) { return; }
        btn.disabled = true;
        ask(root.dataset.bulk, { iids: iids }).then(function (d) {
            d.results.forEach(function (r) { if (r.success) { byIid[r.iid].b = 1; byIid[r.iid].by = null; delete state.picked[r.iid]; } });
            renderKpis();
            renderList();
            if (d.failed) {
                say('warning', num(d.flagged) + ' segnalate, ' + num(d.failed) + ' non riuscite', d.results.filter(function (r) { return !r.success; }).slice(0, 5).map(function (r) { return r.iid + ': ' + r.error; }).join(' '));
            } else { say('success', people(d.flagged) + ' segnalate come Bad Quality'); }
        }).catch(function (e) { say('error', 'Operazione non riuscita', e.message); }).then(function () { btn.disabled = false; });
    }

    /* La parola cambia i voti: si richiedono i dati aggiornati e si ridisegna sul posto */
    function word(btn, text, list) {
        btn.disabled = true;
        root.classList.add('is-busy');
        ask(root.dataset[list], { text: text })
            .then(function () { return ask(root.dataset.refresh); })
            .then(function (payload) {
                load(payload);
                mosaic.cells = [];
                renderAll();
                say('success', list === 'whitelist' ? 'Risposta accettata, voti aggiornati' : 'Risposta segnata come senza senso, voti aggiornati');
            })
            .catch(function (e) { btn.disabled = false; say('error', 'Operazione non riuscita', e.message); })
            .then(function () { root.classList.remove('is-busy'); });
    }

    /* ---------------- Eventi ---------------- */

    function onClick(e) {
        var t = e.target, el;
        // Il pannello dei duplicati ha i suoi comandi in similarity.js, con attributi dallo stesso nome
        if (t.closest('#simPanel')) { return; }
        if ((el = t.closest('[data-panel]'))) {
            state.panel = state.panel === el.dataset.panel ? '' : el.dataset.panel;
            state.bin = null;
            state.day = '';
            state.tabPage = 0;
            state.gridQ = '';
            renderAll();
        } else if ((el = t.closest('[data-tier]'))) { toggle('tier', el.dataset.tier, '');
        } else if ((el = t.closest('[data-flagged]'))) { toggle('flagged', true, false);
        } else if ((el = t.closest('[data-area]'))) { toggle('area', el.dataset.area, '');
        } else if ((el = t.closest('[data-order]'))) {
            mosaic.order = el.dataset.order;
            document.querySelectorAll('#fqOrder button').forEach(function (b) { b.setAttribute('aria-pressed', b === el); });
            mosaic.intro = false;
            layoutMosaic();
        } else if ((el = t.closest('[data-clear]'))) {
            var key = el.dataset.clear;
            if (key === 'all') { clearFilters(); } else { state[key] = key === 'bin' ? null : (key === 'flagged' ? false : ''); }
            applyFilters();
        } else if ((el = t.closest('[data-page]'))) {
            var to = el.dataset.page.split(':');
            if (to[0] === 'list') { state.page = Number(to[1]); renderList(); } else { state.tabPage = Number(to[1]); renderTabTable(); }
            var again = document.querySelector((to[0] === 'list' ? '#fqList' : '#fqTabTable') + ' [data-page]:not(:disabled)');
            if (again) { again.focus({ preventScroll: true }); }
        } else if ((el = t.closest('[data-find]'))) { pickFound(Number(el.dataset.find));
        } else if ((el = t.closest('[data-gridq]'))) {
            state.gridQ = state.gridQ === el.dataset.gridq ? '' : el.dataset.gridq;
            state.tabPage = 0;
            renderGridCards();
            renderTabTable();
        } else if (t.closest('#fqLoose')) { state.loose = true; renderList();
        } else if (t.closest('#fqPickAll')) {
            document.querySelectorAll('#fqList [data-pick]').forEach(function (b) {
                b.checked = t.checked;
                if (t.checked) { state.picked[b.closest('tr').dataset.iid] = true; } else { delete state.picked[b.closest('tr').dataset.iid]; }
            });
            syncPicked();
        } else if ((el = t.closest('[data-tab]'))) { openTab(el.dataset.tab);
        } else if ((el = t.closest('[data-go]'))) { focusOn(el.dataset.go);
        } else if ((el = t.closest('[data-word]'))) {
            word(el, view.tabs.open[el.closest('tr').dataset.row].a, el.dataset.word);
        } else if ((el = t.closest('[data-flag]')) && el !== root) {
            flag(el, el.closest('tr').dataset.iid, el.dataset.flag === '1');
        } else if ((el = t.closest('[data-pick]'))) {
            var iid = el.closest('tr').dataset.iid;
            if (el.checked) { state.picked[iid] = true; } else { delete state.picked[iid]; }
            syncPicked();
        } else if (t.closest('#fqAllOpen')) { state.allOpen = !state.allOpen; state.tabPage = 0; renderTabs();
        } else if (t.closest('#fqTabCsv')) { csvTab(); }
    }

    function openTab(name) {
        state.tab = name;
        state.tabQ = '';
        state.gridQ = '';
        state.tabPage = 0;
        renderTabs();
    }

    function onInput(e) {
        if (e.target.id === 'fqSearch') { state.q = e.target.value.trim().toLowerCase(); state.loose = false; applyFilters(); }
        if (e.target.id === 'fqArea') { state.area = e.target.value; applyFilters(); }
        if (e.target.id === 'fqStanding') { state.standing = e.target.value; applyFilters(); }
        if (e.target.id === 'fqFind') { find(); }
        if (e.target.id === 'fqSort') { state.sort = e.target.value; state.page = 0; renderList(); }
        if (e.target.id === 'fqTabSearch') { state.tabQ = e.target.value.trim().toLowerCase(); state.tabPage = 0; renderTabTable(); }
    }

    document.addEventListener('DOMContentLoaded', function () {
        root = $('fq');
        load(JSON.parse($('fqData').textContent));

        // Arrivo dal profilo utente con ?uid=...
        var uidParam = new URLSearchParams(window.location.search).get('uid');
        if (uidParam) { $('fqSearch').value = uidParam; state.q = uidParam.toLowerCase(); }

        $('fqOrder').hidden = !data.interviews.some(function (iv) { return iv.w; });
        new bootstrap.Tooltip(root, {
            selector: '[data-rich]', html: true, sanitize: false, trigger: 'hover focus', placement: 'top', customClass: 'fq-tip',
            delay: { show: 90, hide: 60 }, title: richContent
        });
        // Un riquadro alla volta, anche se uno e' aperto dal mouse e l'altro dalla tastiera
        root.addEventListener('show.bs.tooltip', function (e) {
            root.querySelectorAll('[data-rich][aria-describedby]').forEach(function (el) {
                var tip = el !== e.target && bootstrap.Tooltip.getInstance(el);
                if (tip) { tip.hide(); }
            });
        });
        bindDup();
        renderAll();

        $('fqFind').addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); point(finder.at + (e.key === 'ArrowDown' ? 1 : -1)); }
            if (e.key === 'Enter') { e.preventDefault(); pickFound(finder.at); }
            if (e.key === 'Escape') { closeFinder(); }
        });
        document.addEventListener('click', function (e) { if (!e.target.closest('.fq-find')) { closeFinder(); } });
        root.addEventListener('click', onClick);
        root.addEventListener('input', onInput);
        $('fqCsv').addEventListener('click', csvList);
        $('fqBulkFlag').addEventListener('click', flagPicked);
        $('fqBulkClear').addEventListener('click', function () { state.picked = {}; renderList(); });
        $('fqFloatClear').addEventListener('click', function () { clearFilters(); applyFilters(); });
        $('fqFloatGo').addEventListener('click', function () { $('fqListCard').scrollIntoView({ behavior: calm ? 'auto' : 'smooth', block: 'start' }); });
        document.querySelector('.fq-tabs').addEventListener('keydown', function (e) {
            var names = Object.keys(TABLES), move = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
            if (!move) { return; }
            openTab(names[(names.indexOf(state.tab) + move + names.length) % names.length]);
            $('fqTab-' + state.tab).focus();
        });

        var canvas = $('fqMosaic');
        canvas.addEventListener('mousemove', function (e) { hoverMosaic(cellAt(e)); });
        canvas.addEventListener('mouseleave', function () { hoverMosaic(-1); });
        canvas.addEventListener('click', function (e) { var c = mosaic.cells[cellAt(e)]; if (c) { focusOn(c.iv.i); } });

        if (window.IntersectionObserver) {
            new IntersectionObserver(function (entries) { listSeen = entries[entries.length - 1].isIntersecting; syncFloat(); }).observe($('fqListCard'));
        }
        // Anche l'apertura della barra laterale cambia la larghezza
        var last = canvas.parentNode.clientWidth, timer;
        new ResizeObserver(function () {
            clearTimeout(timer);
            timer = setTimeout(function () {
                var width = canvas.parentNode.clientWidth;
                if (width === last || !width) { return; }
                last = width;
                mosaic.intro = false;
                layoutMosaic();
                Object.keys(charts).forEach(function (id) { if (charts[id]) { charts[id].resize(); } });
            }, 120);
        }).observe(canvas.parentNode);
    });
})();
