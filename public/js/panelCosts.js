/* Costi panel: render della pagina da window.PANEL_COSTS, cambio anno via AJAX. */
(function () {
    'use strict';

    var cfg = window.PANEL_COSTS;
    if (!cfg) return;

    var COLOR_INT = '#4a8d3e';
    var COLOR_EXT = '#2f6fde';
    var COLOR_BOTH = '#8b5cf6';
    var COLOR_NONE = '#cbd5e1';
    var INK = '#101f38';
    var MUTED = '#64748b';
    var MONTHS = ['Gen', 'Feb', 'Mar', 'Apr', 'Mag', 'Giu', 'Lug', 'Ago', 'Set', 'Ott', 'Nov', 'Dic'];

    var charts = {};
    var report = cfg.report;

    function $(id) { return document.getElementById(id); }

    function esc(v) {
        return String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function num(v) {
        return String(Math.round(Number(v) || 0)).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function eur(v, decimals) {
        v = Number(v) || 0;
        if (decimals === undefined) decimals = Math.abs(v) >= 100 ? 0 : 2;
        var parts = v.toFixed(decimals).split('.');
        parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        return parts.join(',') + ' €';
    }

    function cpi(v) { return v === null || v === undefined ? null : eur(v, 2); }

    function pct(part, total) {
        if (!total) return '0%';
        var p = part / total * 100;
        return (p >= 10 || p === 0 ? Math.round(p) : p.toFixed(1).replace('.', ',')) + '%';
    }

    /* Variazione rispetto all'anno precedente: descrittiva, senza giudizio */
    function delta(cur, prev, money) {
        if (prev === null || prev === undefined) return '';
        var prevYear = report.year - 1;
        if (!prev) {
            return cur ? '<span class="pc-delta" title="Nel ' + prevYear + ' il valore era 0">nuovo rispetto al ' + prevYear + '</span>' : '';
        }
        var diff = cur - prev;
        var icon = diff > 0 ? 'bi-arrow-up-right' : (diff < 0 ? 'bi-arrow-down-right' : 'bi-arrow-right');
        var text = money ? pct(Math.abs(diff), prev) : num(Math.abs(diff));
        var sign = diff > 0 ? '+' : (diff < 0 ? '−' : '');
        var full = prevYear + ': ' + (money ? eur(prev) : num(prev));
        return '<span class="pc-delta" title="' + esc(full) + '"><i class="bi ' + icon + '"></i>' + sign + text + ' vs ' + prevYear + '</span>';
    }

    function kpi(opts) {
        return '<div class="pc-kpi' + (opts.tone ? ' pc-kpi--' + opts.tone : '') + '">' +
            '<i class="bi ' + opts.icon + ' pc-kpi-icon"></i>' +
            '<div class="pc-kpi-body">' +
            '<div class="pc-kpi-label">' + opts.label + '</div>' +
            '<div class="pc-kpi-value">' + opts.value + '</div>' +
            (opts.caption ? '<div class="pc-kpi-caption">' + opts.caption + '</div>' : '') +
            (opts.extra || '') +
            (opts.delta ? '<div class="pc-kpi-delta">' + opts.delta + '</div>' : '') +
            '</div></div>';
    }

    function coverage(withCost, total) {
        if (!total) return '';
        var p = Math.min(100, withCost / total * 100);
        return '<div class="pc-coverage" title="Ricerche con costo esterno registrato: ' + withCost + ' su ' + total + '">' +
            '<div class="pc-coverage-bar"><span style="width:' + p.toFixed(1) + '%"></span></div>' +
            '<span class="pc-coverage-text">costo registrato in ' + withCost + ' ricerche su ' + total + '</span></div>';
    }

    function chart(id) {
        if (typeof echarts === 'undefined') return null;
        var el = $(id);
        if (!el) return null;
        if (charts[id]) charts[id].dispose();
        charts[id] = echarts.init(el);
        return charts[id];
    }

    var AXIS = {
        axisLine: { lineStyle: { color: '#e2e8f0' } },
        axisTick: { show: false },
        axisLabel: { color: MUTED, fontSize: 11 },
        splitLine: { lineStyle: { color: '#eef2f6' } }
    };

    function tooltipBox(title, rows) {
        return '<div class="pc-tt"><div class="pc-tt-title">' + esc(title) + '</div>' +
            rows.map(function (r) {
                return '<div class="pc-tt-row"><span><i style="background:' + r[2] + '"></i>' + esc(r[0]) + '</span><strong>' + esc(r[1]) + '</strong></div>';
            }).join('') + '</div>';
    }

    var TT = { trigger: 'axis', axisPointer: { type: 'shadow', shadowStyle: { color: 'rgba(15,23,42,.04)' } }, backgroundColor: '#fff', borderColor: '#e2e8f0', padding: 0, extraCssText: 'box-shadow:0 10px 26px rgba(15,23,42,.12);border-radius:10px;' };

    function monthlyBars(id, months, keys, labels, colors, fmt) {
        var c = chart(id);
        if (!c) return;
        c.setOption({
            animationDuration: 500,
            grid: { left: 8, right: 8, top: 34, bottom: 4, containLabel: true },
            legend: { top: 0, left: 0, icon: 'roundRect', itemWidth: 10, itemHeight: 10, textStyle: { color: INK, fontSize: 12 } },
            tooltip: Object.assign({}, TT, {
                formatter: function (items) {
                    var i = items[0].dataIndex;
                    return tooltipBox(MONTHS[i] + ' ' + report.year, keys.map(function (k, n) {
                        return [labels[n], fmt(months[i][k]), colors[n]];
                    }));
                }
            }),
            xAxis: Object.assign({ type: 'category', data: MONTHS }, AXIS, { splitLine: { show: false } }),
            yAxis: Object.assign({ type: 'value', minInterval: 1 }, AXIS, {
                axisLine: { show: false },
                axisLabel: { color: MUTED, fontSize: 11, formatter: function (v) { return fmt === num ? v : (v >= 1000 ? (v / 1000) + 'k €' : v + ' €'); } }
            }),
            series: keys.map(function (k, n) {
                return {
                    name: labels[n], type: 'bar', barMaxWidth: 16, barGap: '12%',
                    itemStyle: { color: colors[n], borderRadius: [4, 4, 0, 0] },
                    data: months.map(function (m) { return Math.round(m[k] * 100) / 100; })
                };
            })
        });
    }

    /* ---------------- Italia ---------------- */

    function renderItaly() {
        var it = report.italy;
        var k = it.kpi;
        var p = it.previous || {};

        $('pcItalyKpis').innerHTML =
            kpi({
                icon: 'bi-house-heart', tone: 'int', label: 'Ricerche con panel Interactive',
                value: num(k.interactive),
                caption: 'su ' + num(k.surveys) + ' ricerche italiane',
                delta: delta(k.interactive, p.interactive)
            }) +
            kpi({
                icon: 'bi-box-arrow-up-right', tone: 'ext', label: 'Ricerche con panel esterni',
                value: num(k.external),
                caption: num(k.only_ext) + ' solo esterni · ' + num(k.both) + ' insieme a Interactive',
                delta: delta(k.external, p.external)
            }) +
            kpi({
                icon: 'bi-calculator', label: 'Costo panel Interactive',
                value: eur(k.cost_int),
                caption: num(k.complete_int) + ' complete' + (k.cpi_int !== null ? ' · <span title="Costo dell\'anno diviso per le complete Interactive: ogni ricerca ha il suo costo, fissato dai bytes assegnati">costo medio ' + cpi(k.cpi_int) + ' a completa</span>' : ''),
                extra: k.bytes_min !== null
                    ? '<div class="pc-kpi-caption">' + (k.bytes_min === k.bytes_max
                        ? 'Bytes per completa: ' + num(k.bytes_min) + ' (' + eur(k.bytes_min / 1000, 2) + ') in tutte le ricerche'
                        : 'Bytes per completa: da ' + num(k.bytes_min) + ' a ' + num(k.bytes_max) + ' (' + eur(k.bytes_min / 1000, 2) + ' – ' + eur(k.bytes_max / 1000, 2) + ') a seconda della ricerca') + '</div>'
                    : '',
                delta: delta(k.cost_int, p.cost_int, true)
            }) +
            kpi({
                icon: 'bi-receipt', label: 'Costo panel esterni',
                value: eur(k.cost_ext),
                caption: num(k.complete_ext) + ' complete esterne' + (k.cpi_ext !== null ? ' · costo medio ' + cpi(k.cpi_ext) + ' a completa' : ''),
                extra: coverage(k.ext_with_cost, k.external),
                delta: delta(k.cost_ext, p.cost_ext, true)
            });

        monthlyBars('pcItalyUsage', it.months, ['interactive', 'external'], ['Panel Interactive', 'Panel esterni'], [COLOR_INT, COLOR_EXT], num);
        monthlyBars('pcItalyCosts', it.months, ['cost_int', 'cost_ext'], ['Interactive (bytes)', 'Esterni (registrato)'], [COLOR_INT, COLOR_EXT], eur);
        renderMix(k);
        $('pcItalyPanels').innerHTML = panelsTable(it.panels, k.cost_ext);
    }

    function renderMix(k) {
        var items = [
            { key: 'only_int', label: 'Solo Interactive', value: k.only_int, color: COLOR_INT },
            { key: 'both', label: 'Interactive + esterni', value: k.both, color: COLOR_BOTH },
            { key: 'only_ext', label: 'Solo esterni', value: k.only_ext, color: COLOR_EXT }
        ];
        if (k.none) items.push({ key: 'none', label: 'Senza complete', value: k.none, color: COLOR_NONE });
        var total = k.surveys;

        $('pcItalyMix').innerHTML =
            '<div class="pc-donut"><div class="pc-donut-chart" id="pcMixChart"></div>' +
            '<div class="pc-donut-center"><strong>' + num(total) + '</strong><span>ricerche</span></div></div>' +
            '<ul class="pc-mix-legend">' + items.map(function (i) {
                return '<li><i style="background:' + i.color + '"></i><span>' + i.label + '</span><strong>' + num(i.value) + '</strong><small>' + pct(i.value, total) + '</small></li>';
            }).join('') + '</ul>';

        var c = chart('pcMixChart');
        if (!c) return;
        c.setOption({
            tooltip: {
                trigger: 'item', backgroundColor: '#fff', borderColor: '#e2e8f0', padding: 0,
                extraCssText: 'box-shadow:0 10px 26px rgba(15,23,42,.12);border-radius:10px;',
                formatter: function (it) { return tooltipBox(it.name, [['Ricerche', num(it.value) + ' (' + pct(it.value, total) + ')', it.color]]); }
            },
            series: [{
                type: 'pie', radius: ['62%', '88%'], padAngle: 1.5, itemStyle: { borderRadius: 4, borderColor: '#fff', borderWidth: 2 },
                label: { show: false }, emphasis: { scale: true, scaleSize: 4 },
                data: items.filter(function (i) { return i.value > 0; }).map(function (i) {
                    return { name: i.label, value: i.value, itemStyle: { color: i.color } };
                })
            }]
        });
    }

    /* Tabella panel esterni (Italia o singola nazione) */
    function panelsTable(panels, total, compact) {
        if (!panels.length) {
            return '<div class="pc-empty"><i class="bi bi-inbox"></i>Nessun costo di panel esterno registrato</div>';
        }
        var max = Math.max.apply(null, panels.map(function (p) { return p.cost; }).concat([0]));
        return '<table class="pc-table' + (compact ? ' pc-table--compact' : '') + '"><thead><tr>' +
            '<th>Panel</th><th class="text-end">Ricerche</th><th>Costo registrato</th><th class="text-end">Medio a completa</th></tr></thead><tbody>' +
            panels.map(function (p) {
                var w = max > 0 ? p.cost / max * 100 : 0;
                var cpiCell = p.cpi !== null
                    ? '<strong>' + cpi(p.cpi) + '</strong><small>' + num(p.complete) + ' complete</small>'
                    : '<span class="pc-na" title="Non calcolabile: nelle ricerche con più panel esterni le complete del singolo panel non sono note">n.d.</span>';
                return '<tr><th>' + esc(p.name) + '</th>' +
                    '<td class="text-end">' + num(p.surveys) + (p.pending ? '<small class="pc-pending" title="Ricerche con solo CPI e complete del panel non note">' + p.pending + ' senza totale</small>' : '') + '</td>' +
                    '<td><div class="pc-share"><div class="pc-share-bar"><span style="width:' + w.toFixed(1) + '%"></span></div>' +
                    '<strong>' + eur(p.cost) + '</strong><small>' + pct(p.cost, total) + '</small></div></td>' +
                    '<td class="text-end pc-cpi">' + cpiCell + '</td></tr>';
            }).join('') + '</tbody></table>';
    }

    /* ---------------- Resto del mondo ---------------- */

    function flag(c) {
        return c.flag ? '<span class="fi fi-' + esc(c.flag) + ' pc-flag"></span>' : '<span class="pc-flag pc-flag--none"><i class="bi bi-question"></i></span>';
    }

    function renderWorld() {
        var w = report.world;
        var k = w.kpi;
        var p = w.previous || {};

        $('pcWorldKpis').innerHTML =
            kpi({ icon: 'bi-globe2', label: 'Nazioni', value: num(k.countries), caption: 'con almeno una ricerca nell\'anno', delta: delta(k.countries, p.countries) }) +
            kpi({ icon: 'bi-clipboard-data', tone: 'ext', label: 'Ricerche con panel esterni', value: num(k.ext_surveys), caption: 'su ' + num(k.surveys) + ' ricerche fuori dall\'Italia', delta: delta(k.ext_surveys, p.ext_surveys) }) +
            kpi({ icon: 'bi-check2-circle', label: 'Complete esterne', value: num(k.complete_ext), caption: k.cpi !== null ? 'costo medio ' + cpi(k.cpi) + ' a completa' : 'costo a completa non calcolabile', delta: delta(k.complete_ext, p.complete_ext) }) +
            kpi({ icon: 'bi-receipt', label: 'Costo panel esterni', value: eur(k.cost_ext), extra: coverage(k.ext_with_cost, k.ext_surveys), delta: delta(k.cost_ext, p.cost_ext, true) });

        renderWorldChart(w.countries);
        renderWorldTable(w.countries, k.cost_ext);
    }

    function renderWorldChart(countries) {
        var list = countries.filter(function (c) { return c.cost_ext > 0; }).sort(function (a, b) { return a.cost_ext - b.cost_ext; });
        var el = $('pcWorldChart');
        if (!list.length) {
            if (charts.pcWorldChart) { charts.pcWorldChart.dispose(); delete charts.pcWorldChart; }
            el.style.height = '';
            el.innerHTML = '<div class="pc-empty"><i class="bi bi-inbox"></i>Nessun costo registrato fuori dall\'Italia in questo anno</div>';
            return;
        }
        el.innerHTML = '';
        el.style.height = Math.max(220, list.length * 38 + 30) + 'px';
        var c = chart('pcWorldChart');
        if (!c) return;
        c.setOption({
            animationDuration: 500,
            grid: { left: 8, right: 70, top: 4, bottom: 4, containLabel: true },
            tooltip: Object.assign({}, TT, {
                formatter: function (items) {
                    var co = list[items[0].dataIndex];
                    var rows = [['Costo registrato', eur(co.cost_ext), COLOR_EXT], ['Ricerche con costo', co.ext_with_cost + ' su ' + co.ext_surveys, '#cbd5e1']];
                    if (co.cpi !== null) rows.push(['Medio a completa', cpi(co.cpi), '#cbd5e1']);
                    return tooltipBox(co.name, rows);
                }
            }),
            xAxis: Object.assign({ type: 'value' }, AXIS, { axisLabel: { show: false }, splitLine: { show: false }, axisLine: { show: false } }),
            yAxis: Object.assign({ type: 'category', data: list.map(function (co) { return co.name; }) }, AXIS, { axisLabel: { color: INK, fontSize: 12, fontWeight: 600 } }),
            series: [{
                type: 'bar', barMaxWidth: 18,
                itemStyle: { color: COLOR_EXT, borderRadius: [0, 4, 4, 0] },
                label: { show: true, position: 'right', color: INK, fontSize: 11, fontWeight: 700, formatter: function (it) { return eur(it.value); } },
                data: list.map(function (co) { return co.cost_ext; })
            }]
        });
    }

    function renderWorldTable(countries, total) {
        if (!countries.length) {
            $('pcWorldTable').innerHTML = '<div class="pc-empty"><i class="bi bi-inbox"></i>Nessuna ricerca fuori dall\'Italia in questo anno</div>';
            return;
        }
        $('pcWorldTable').innerHTML = '<table class="pc-table pc-table--countries"><thead><tr>' +
            '<th>Nazione</th><th class="text-end">Ricerche</th><th class="text-end">Complete</th><th class="text-end">Costo</th><th class="text-end">Medio a completa</th><th></th></tr></thead><tbody>' +
            countries.map(function (c, i) {
                var complete = num(c.complete_ext) + (c.complete_unknown ? '<small title="Ricerche multicountry: complete per nazione non note">+' + c.complete_unknown + ' n.d.</small>' : '');
                var cost = c.cost_ext > 0
                    ? '<strong>' + eur(c.cost_ext) + '</strong><small>' + c.ext_with_cost + ' su ' + c.ext_surveys + ' con costo</small>'
                    : '<span class="pc-na">nessun costo</span><small>' + c.ext_surveys + ' ricerche esterne</small>';
                return '<tr class="pc-country' + (c.code === 'NSP' ? ' pc-country--unknown' : '') + '" data-pc-country="' + i + '" tabindex="0" aria-expanded="false">' +
                    '<th><span class="pc-country-name">' + flag(c) + esc(c.name) + '</span></th>' +
                    '<td class="text-end">' + num(c.surveys) + '</td>' +
                    '<td class="text-end">' + complete + '</td>' +
                    '<td class="text-end pc-cost">' + cost + '</td>' +
                    '<td class="text-end">' + (c.cpi !== null ? '<strong>' + cpi(c.cpi) + '</strong>' : '<span class="pc-na">n.d.</span>') + '</td>' +
                    '<td class="pc-caret"><i class="bi bi-chevron-down"></i></td></tr>' +
                    '<tr class="pc-country-detail" hidden><td colspan="6"><div class="pc-detail">' +
                    (c.code === 'NSP' ? '<div class="pc-detail-note"><i class="bi bi-info-circle"></i> Ricerche senza nazione o con nazione "Altro": da sistemare in anagrafica ricerca.</div>' : '') +
                    panelsTable(c.panels, c.cost_ext, true) + '</div></td></tr>';
            }).join('') + '</tbody></table>';
    }

    function bindCountryRows() {
        $('pcWorldTable').addEventListener('click', toggleCountry);
        $('pcWorldTable').addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggleCountry(e); }
        });
    }

    function toggleCountry(e) {
        var row = e.target.closest('[data-pc-country]');
        if (!row) return;
        var detail = row.nextElementSibling;
        var open = detail.hidden;
        detail.hidden = !open;
        row.classList.toggle('is-open', open);
        row.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    /* ---------------- Modale dettaglio costi ---------------- */

    var STATUS = {
        ok:        { label: 'Costo registrato', icon: 'bi-check-circle-fill', tone: 'ok' },
        estimated: { label: 'Stimato da CPI', icon: 'bi-calculator', tone: 'warn' },
        partial:   { label: 'Parziale', icon: 'bi-hourglass-split', tone: 'warn' },
        missing:   { label: 'Costo mancante', icon: 'bi-exclamation-circle-fill', tone: 'missing' },
        int:       { label: 'Solo Interactive', icon: 'bi-house-heart-fill', tone: 'int' }
    };
    var ledger = { area: 'all', search: '', panel: '', status: '', sort: 'date', dir: -1 };

    function fmtDate(d) {
        var p = String(d).split('-');
        return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : d;
    }

    function ledgerRows() {
        var q = ledger.search.toLowerCase();
        var rows = report.ledger.filter(function (r) {
            if (ledger.area === 'ita' && r.area === 'world') return false;
            if (ledger.area === 'world' && r.area === 'ita') return false;
            if (ledger.status && r.status !== ledger.status) return false;
            if (ledger.panel === 'Interactive' && !r.interactive) return false;
            if (ledger.panel && ledger.panel !== 'Interactive' && !r.external.some(function (l) { return l.panel === ledger.panel; })) return false;
            if (q && (r.sur_id + ' ' + r.prj + ' ' + r.description).toLowerCase().indexOf(q) === -1) return false;
            return true;
        });
        rows.sort(function (a, b) {
            var x = ledger.sort === 'total' ? a.total - b.total : (a.date < b.date ? -1 : (a.date > b.date ? 1 : 0));
            return x * ledger.dir;
        });
        return rows;
    }

    function fillPanelFilter() {
        var names = {};
        report.ledger.forEach(function (r) { r.external.forEach(function (l) { names[l.panel] = true; }); });
        var select = $('pcLedgerPanel');
        var keep = ledger.panel;
        var list = Object.keys(names).sort();
        select.innerHTML = '<option value="">Tutti i panel</option><option value="Interactive">Interactive</option>' +
            list.map(function (n) { return '<option value="' + esc(n) + '">' + esc(n) + '</option>'; }).join('');
        ledger.panel = (keep === 'Interactive' || names[keep]) ? keep : '';
        select.value = ledger.panel;
    }

    function externalCell(r) {
        if (!r.uses_external) return '<span class="pc-lg-none">—</span>';
        if (!r.external.length) {
            return '<div class="pc-lg-line pc-lg-line--missing"><span class="pc-lg-panel">Panel esterno</span>' +
                '<span class="pc-lg-value">non registrato</span></div>' +
                (r.complete_ext !== null ? '<small>' + num(r.complete_ext) + ' complete esterne senza costo</small>' : '');
        }
        return r.external.map(function (l) {
            var name = esc(l.panel) + (l.country ? ' <span class="pc-lg-country">· ' + esc(l.country) + '</span>' : '');
            var value, meta = [];
            if (l.value === null) {
                value = '<span class="pc-lg-value pc-lg-value--muted">solo CPI</span>';
                meta.push('CPI ' + cpi(l.cpi_saved) + ', complete del panel non note');
            } else {
                value = '<span class="pc-lg-value">' + eur(l.value, 2) + '</span>';
                if (l.estimated) meta.push('<span class="pc-lg-tag">stimato</span> CPI ' + cpi(l.cpi_saved) + ' × ' + num(l.complete));
                else if (l.complete) meta.push(num(l.complete) + ' complete · ' + cpi(l.cpi) + ' a completa');
                else meta.push('complete del panel non note');
            }
            return '<div class="pc-lg-line"><span class="pc-lg-panel">' + name + '</span>' + value + '</div>' +
                '<small>' + meta.join(' · ') + '</small>';
        }).join('');
    }

    function ledgerTable(rows) {
        if (!rows.length) {
            return '<div class="pc-empty"><i class="bi bi-search"></i>Nessuna ricerca con questi filtri</div>';
        }
        var tInt = 0, tExt = 0;
        var arrow = function (key) {
            return ledger.sort === key ? ' <i class="bi ' + (ledger.dir < 0 ? 'bi-caret-down-fill' : 'bi-caret-up-fill') + '"></i>' : ' <i class="bi bi-caret-down pc-sort-idle"></i>';
        };
        var body = rows.map(function (r) {
            tInt += r.cost_int;
            tExt += r.cost_ext;
            var st = STATUS[r.status];
            var flags = r.countries.map(function (c) { return flag(c); }).join('');
            var place = r.countries.length === 1 ? esc(r.countries[0].name) : r.countries.length + ' paesi';
            var tags = (r.list ? '<span class="pc-lg-tag pc-lg-tag--slate">Da lista</span>' : '') + (r.multi ? '<span class="pc-lg-tag pc-lg-tag--slate">Multicountry</span>' : '');
            var intCell = r.interactive
                ? '<span class="pc-lg-value">' + eur(r.interactive.cost, 2) + '</span><small>' + num(r.interactive.bytes) + ' bytes × ' + num(r.interactive.complete) + ' complete</small>'
                : '<span class="pc-lg-none">—</span>';
            return '<tr class="pc-lg-row pc-lg-row--' + st.tone + '">' +
                '<td class="pc-lg-date">' + fmtDate(r.date) + '</td>' +
                '<td class="pc-lg-survey"><div><strong>' + esc(r.sur_id) + '</strong><span class="pc-lg-prj">' + esc(r.prj) + '</span>' + tags + '</div>' +
                '<small title="' + esc(r.description) + '">' + esc(r.description || '—') + '</small></td>' +
                '<td class="pc-lg-place"><span class="pc-lg-flags">' + flags + '</span><span>' + place + '</span></td>' +
                '<td class="pc-lg-int">' + intCell + '</td>' +
                '<td class="pc-lg-ext">' + externalCell(r) + '</td>' +
                '<td class="pc-lg-total text-end">' + (r.total > 0 ? eur(r.total, 2) : '<span class="pc-lg-none">—</span>') + '</td>' +
                '<td><span class="pc-status pc-status--' + st.tone + '"><i class="bi ' + st.icon + '"></i>' + st.label + '</span></td></tr>';
        }).join('');

        return '<table class="pc-ledger"><thead><tr>' +
            '<th><button type="button" data-pc-sort="date">Data' + arrow('date') + '</button></th>' +
            '<th>Ricerca</th><th>Nazione</th><th>Panel Interactive</th><th>Panel esterni</th>' +
            '<th class="text-end"><button type="button" data-pc-sort="total">Totale' + arrow('total') + '</button></th><th>Stato</th>' +
            '</tr></thead><tbody>' + body + '</tbody>' +
            '<tfoot><tr><th colspan="3">Totale ' + num(rows.length) + ' ricerche</th>' +
            '<th>' + eur(tInt) + '</th><th>' + eur(tExt) + '</th><th class="text-end">' + eur(tInt + tExt) + '</th><th></th></tr></tfoot></table>';
    }

    function ledgerSummary(rows) {
        var sum = function (key) { return rows.reduce(function (s, r) { return s + r[key]; }, 0); };
        var missing = rows.filter(function (r) { return r.status === 'missing' || r.status === 'partial'; }).length;
        var ext = rows.filter(function (r) { return r.uses_external; }).length;
        var item = function (icon, tone, label, value, caption) {
            return '<div class="pc-lg-stat pc-lg-stat--' + tone + '"><i class="bi ' + icon + '"></i><div><span>' + label + '</span><strong>' + value + '</strong>' + (caption ? '<small>' + caption + '</small>' : '') + '</div></div>';
        };
        return item('bi-clipboard-data', 'slate', 'Ricerche', num(rows.length), ext + ' con panel esterni') +
            item('bi-house-heart', 'int', 'Panel Interactive', eur(sum('cost_int')), rows.filter(function (r) { return r.interactive; }).length + ' ricerche') +
            item('bi-box-arrow-up-right', 'ext', 'Panel esterni', eur(sum('cost_ext')), ext - missing + ' su ' + ext + ' con costo completo') +
            item('bi-wallet2', 'total', 'Totale', eur(sum('total')), missing ? missing + ' ricerche con costo mancante o parziale' : 'tutti i costi registrati');
    }

    function renderLedger() {
        var rows = ledgerRows();
        $('pcLedgerTitle').textContent = 'Dettaglio costi ' + report.year;
        $('pcLedgerSummary').innerHTML = ledgerSummary(rows);
        $('pcLedgerTable').innerHTML = ledgerTable(rows);
    }

    function setArea(area) {
        ledger.area = area;
        document.querySelectorAll('#pcLedgerArea button').forEach(function (b) {
            b.classList.toggle('is-active', b.getAttribute('data-area') === area);
        });
    }

    function printLedger() {
        var css = Array.prototype.map.call(document.querySelectorAll('link[rel="stylesheet"]'), function (l) {
            return /bootstrap|flag-icons|panelCosts/.test(l.href) ? '<link rel="stylesheet" href="' + l.href + '">' : '';
        }).join('');
        var areaLabel = { all: 'Tutte le ricerche', ita: 'Italia', world: 'Resto del mondo' }[ledger.area];
        var filters = [areaLabel];
        if (ledger.panel) filters.push('Panel: ' + ledger.panel);
        if (ledger.status) filters.push('Stato: ' + STATUS[ledger.status].label);
        if (ledger.search) filters.push('Ricerca: "' + ledger.search + '"');
        var w = window.open('', '_blank');
        if (!w) return;
        w.document.write('<!DOCTYPE html><html lang="it"><head><meta charset="utf-8"><title>Dettaglio costi ' + report.year + '</title>' + css + '</head>' +
            '<body class="pc-print"><header class="pc-print-head"><div><h1>Dettaglio costi panel ' + report.year + '</h1>' +
            '<p>' + esc(filters.join(' · ')) + '</p></div><span>Stampato il ' + new Date().toLocaleDateString('it-IT') + '</span></header>' +
            '<div class="pc-ledger-summary">' + $('pcLedgerSummary').innerHTML + '</div>' + $('pcLedgerTable').innerHTML +
            '<p class="pc-print-note">Costo Interactive = bytes per completa × complete / 1000 (1.000 bytes = 1 €). Costi esterni: totale registrato nella ricerca; "stimato" = CPI registrato × complete esterne.</p>' +
            '</body></html>');
        w.document.close();
        w.onload = function () { w.focus(); w.print(); };
    }

    function bindLedger() {
        var modalEl = $('pcLedgerModal');
        var modal = (window.bootstrap && bootstrap.Modal) ? bootstrap.Modal.getOrCreateInstance(modalEl) : null;
        var searchTimer;

        document.addEventListener('click', function (e) {
            var open = e.target.closest('[data-pc-ledger]');
            if (open && modal) {
                setArea(open.getAttribute('data-pc-ledger'));
                renderLedger();
                modal.show();
            }
        });
        $('pcLedgerArea').addEventListener('click', function (e) {
            var b = e.target.closest('[data-area]');
            if (!b) return;
            setArea(b.getAttribute('data-area'));
            renderLedger();
        });
        $('pcLedgerSearch').addEventListener('input', function (e) {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () { ledger.search = e.target.value.trim(); renderLedger(); }, 150);
        });
        $('pcLedgerPanel').addEventListener('change', function (e) { ledger.panel = e.target.value; renderLedger(); });
        $('pcLedgerStatus').addEventListener('change', function (e) { ledger.status = e.target.value; renderLedger(); });
        $('pcLedgerTable').addEventListener('click', function (e) {
            var b = e.target.closest('[data-pc-sort]');
            if (!b) return;
            var key = b.getAttribute('data-pc-sort');
            ledger.dir = ledger.sort === key ? -ledger.dir : -1;
            ledger.sort = key;
            renderLedger();
        });
        $('pcLedgerPrint').addEventListener('click', printLedger);
    }

    /* ---------------- Note e anno ---------------- */

    function renderNotes() {
        var n = report.notes;
        var notes = [];
        if (n.list) notes.push('Ricerche "Da lista" escluse dai conteggi delle complete: ' + n.list + ' (restano solo gli eventuali costi esterni registrati).');
        if (n.unknown_country) notes.push(n.unknown_country + ' ricerche senza nazione (vuota o "Altro") sono raggruppate in "Non specificato".');
        if (n.foreign_int) notes.push(num(n.foreign_int_complete) + ' complete segnate come Interactive in ' + n.foreign_int + ' ricerche fuori dall\'Italia non sono conteggiate: Interactive esiste solo in Italia.');
        if (n.multicountry) notes.push(n.multicountry + ' ricerche multicountry: le complete per nazione non sono note, i costi sono attribuiti per paese quando registrati divisi.');
        notes.push('I costi a completa sono medie pesate sulle complete (ogni ricerca ha il suo costo). Per i panel esterni si usano solo le ricerche con un unico panel esterno, dove le sue complete sono note.');
        $('pcNotes').innerHTML = '<ul>' + notes.map(function (t) { return '<li><i class="bi bi-dot"></i>' + esc(t) + '</li>'; }).join('') + '</ul>';
    }

    function renderAll() {
        $('pcCompare').textContent = 'Confronto con il ' + (report.year - 1);
        renderItaly();
        renderWorld();
        renderNotes();
        fillPanelFilter();
        if ($('pcLedgerModal').classList.contains('show')) renderLedger();
    }

    function bindYear() {
        var select = $('pcYear');
        select.addEventListener('change', function () {
            var year = select.value;
            var body = $('pcBody');
            body.classList.add('is-loading');
            $('pcError').hidden = true;
            fetch(cfg.dataUrl + '?anno=' + encodeURIComponent(year), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                .then(function (data) {
                    report = data.report;
                    renderAll();
                    if (window.history && history.replaceState) {
                        history.replaceState(null, '', window.location.pathname + '?anno=' + encodeURIComponent(year));
                    }
                })
                .catch(function () {
                    $('pcError').textContent = 'Impossibile caricare i dati del ' + year + '. Riprova.';
                    $('pcError').hidden = false;
                })
                .finally(function () { body.classList.remove('is-loading'); });
        });
    }

    var resizeTimer;
    window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function () {
            Object.keys(charts).forEach(function (id) { charts[id].resize(); });
        }, 120);
    });

    bindYear();
    bindCountryRows();
    bindLedger();
    renderAll();
})();
