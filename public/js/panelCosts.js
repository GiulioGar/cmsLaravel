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
        partial:   { label: 'Parziale', icon: 'bi-hourglass-split', tone: 'warn' },
        missing:   { label: 'Costo mancante', icon: 'bi-exclamation-circle-fill', tone: 'missing' },
        int:       { label: 'Solo Interactive', icon: 'bi-house-heart-fill', tone: 'int' }
    };
    var ledger = { area: 'all', cost: '', search: '', panel: '', status: '', sort: 'date', dir: -1 };

    // "Senza costo registrato" = almeno un panel esterno senza costo (mancante o parziale)
    function lacksCost(r) { return r.status === 'missing' || r.status === 'partial'; }

    function fmtDate(d) {
        var p = String(d).split('-');
        return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : d;
    }

    function ledgerRows() {
        var q = ledger.search.toLowerCase();
        var rows = report.ledger.filter(function (r) {
            if (ledger.area === 'ita' && r.area === 'world') return false;
            if (ledger.area === 'world' && r.area === 'ita') return false;
            if (ledger.cost === 'yes' && lacksCost(r)) return false;
            if (ledger.cost === 'no' && !lacksCost(r)) return false;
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
                meta.push('Registrato come CPI ' + cpi(l.cpi_saved) + ', complete del panel non note');
            } else {
                value = '<span class="pc-lg-value">' + eur(l.value, 2) + '</span>';
                if (l.estimated) meta.push('Registrato come CPI: ' + cpi(l.cpi_saved) + ' × ' + num(l.complete) + ' complete');
                else if (l.complete) meta.push('Registrato come totale: ' + num(l.complete) + ' complete · ' + cpi(l.cpi) + ' a completa');
                else meta.push('Registrato come totale, complete del panel non note');
            }
            return '<div class="pc-lg-line"><span class="pc-lg-panel">' + name + '</span>' + value + '</div>' +
                '<small>' + meta.join(' · ') + '</small>';
        }).join('');
    }

    function ledgerTable(rows) {
        if (!rows.length) {
            return '<div class="pc-empty"><i class="bi bi-search"></i>Nessuna ricerca con questi filtri</div>';
        }
        var arrow = function (key) {
            return ledger.sort === key ? ' <i class="bi ' + (ledger.dir < 0 ? 'bi-caret-down-fill' : 'bi-caret-up-fill') + '"></i>' : ' <i class="bi bi-caret-down pc-sort-idle"></i>';
        };
        var body = rows.map(function (r) {
            var st = STATUS[r.status];
            var flags = r.countries.map(function (c) { return flag(c); }).join('');
            var place = r.countries.length === 1 ? esc(r.countries[0].name) : r.countries.length + ' paesi';
            var tags = (r.list ? '<span class="pc-lg-tag pc-lg-tag--slate">Da lista</span>' : '') + (r.multi ? '<span class="pc-lg-tag pc-lg-tag--slate">Multicountry</span>' : '');
            var intCell = r.interactive
                ? '<span class="pc-lg-value">' + eur(r.interactive.cost, 2) + '</span><small>' + num(r.interactive.bytes) + ' bytes × ' + num(r.interactive.complete) + ' complete</small>' +
                  (r.interactive.saving ? '<small class="pc-lg-saving" title="' + esc(savingTitle(r.interactive.saving)) + '">' +
                      'risparmio stimato ≈ ' + eur(r.interactive.saving.saving) + '<br>esterno ≈ ' + cpi(r.interactive.saving.cpi_ext) + ' a completa</small>' : '')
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
            '</tr></thead><tbody>' + body + '</tbody></table>';
    }

    function ledgerSummary(rows) {
        var sum = function (key) { return rows.reduce(function (s, r) { return s + r[key]; }, 0); };
        var missing = rows.filter(lacksCost).length;
        var saved = rows.reduce(function (s, r) { return s + (r.interactive && r.interactive.saving ? r.interactive.saving.saving : 0); }, 0);
        var ext = rows.filter(function (r) { return r.uses_external; }).length;
        var item = function (icon, tone, label, value, caption) {
            return '<div class="pc-lg-stat pc-lg-stat--' + tone + '"><i class="bi ' + icon + '"></i><div><span>' + label + '</span><strong>' + value + '</strong>' + (caption ? '<small>' + caption + '</small>' : '') + '</div></div>';
        };
        return item('bi-clipboard-data', 'slate', 'Ricerche', num(rows.length), ext + ' con panel esterni') +
            item('bi-house-heart', 'int', 'Panel Interactive', eur(sum('cost_int')), rows.filter(function (r) { return r.interactive; }).length + ' ricerche' +
                (saved ? ' · risparmio stimato ≈ ' + eur(saved) : '')) +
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
        if (ledger.cost) filters.push(ledger.cost === 'yes' ? 'Con costo registrato' : 'Senza costo registrato');
        if (ledger.panel) filters.push('Panel: ' + ledger.panel);
        if (ledger.status) filters.push('Stato: ' + STATUS[ledger.status].label);
        if (ledger.search) filters.push('Ricerca: "' + ledger.search + '"');
        var w = window.open('', '_blank');
        if (!w) return;
        w.document.write('<!DOCTYPE html><html lang="it"><head><meta charset="utf-8"><title>Dettaglio costi ' + report.year + '</title>' + css + '</head>' +
            '<body class="pc-print"><header class="pc-print-head"><div><h1>Dettaglio costi panel ' + report.year + '</h1>' +
            '<p>' + esc(filters.join(' · ')) + '</p></div><span>Stampato il ' + new Date().toLocaleDateString('it-IT') + '</span></header>' +
            '<div class="pc-ledger-summary">' + $('pcLedgerSummary').innerHTML + '</div>' + $('pcLedgerTable').innerHTML +
            '<p class="pc-print-note">Costo Interactive = bytes per completa × complete / 1000 (1.000 bytes = 1 €). Costi esterni: totale registrato nella ricerca, oppure CPI registrato × complete esterne. Risparmio stimato: complete Interactive × CPI esterno stimato da durata e IR (modello sui costi esterni registrati in Italia) meno il costo Interactive.</p>' +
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
        $('pcLedgerCost').addEventListener('click', function (e) {
            var b = e.target.closest('[data-cost]');
            if (!b) return;
            ledger.cost = b.getAttribute('data-cost');
            this.querySelectorAll('button').forEach(function (x) { x.classList.toggle('is-active', x === b); });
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

    /* ---------------- Risparmio Interactive (riquadro AI) ---------------- */

    function oneDecimal(v) { return String(v).replace('.', ','); }

    function savingTitle(s) {
        return 'Durata ' + oneDecimal(s.loi) + ' min, IR ' + oneDecimal(s.ir) + '%: panel esterno stimato ' + cpi(s.cpi_ext) +
            ' a completa (tra ' + cpi(s.cpi_ext_low) + ' e ' + cpi(s.cpi_ext_high) + ')';
    }

    function renderSavings() {
        var sv = report.savings;
        var m = sv.model;
        var k = sv.kpi;
        var p = sv.previous && sv.previous.surveys ? sv.previous : null;
        var it = report.italy.kpi;
        var itPrev = report.italy.previous;
        var Y = report.year;
        var P = Y - 1;
        var box = $('pcSavings');

        if (!m.ok) {
            box.innerHTML = '<div class="pc-empty"><i class="bi bi-hourglass-split"></i>Servono almeno ' + m.min_surveys +
                ' ricerche italiane con costo esterno registrato per stimare il risparmio (ora ' + m.surveys + ').</div>';
            return;
        }
        if (!k.surveys) {
            box.innerHTML = '<div class="pc-empty"><i class="bi bi-inbox"></i>Nel ' + Y + ' non ci sono ricerche Interactive con durata e IR da confrontare.</div>';
            return;
        }

        var spc = k.saving / k.complete;                        // risparmio per completa
        var pspc = p ? p.saving / p.complete : null;
        var times = k.cpi_int > 0 ? Math.round(k.cpi_ext / k.cpi_int) : null;
        var lessPct = k.equivalent > 0 ? Math.round(k.saving / k.equivalent * 100) : null;
        var spentPer100 = k.equivalent > 0 ? Math.round(k.cost_int / k.equivalent * 100) : null;
        var inProgress = Y === new Date().getFullYear();
        var signed = function (v) { return (v > 0 ? '+' : '−') + Math.abs(Math.round(v)) + '%'; };

        /* ---- Parere dell'assistente: messaggi a regole ---- */
        var msgs = [];
        msgs.push({ icon: 'bi-clipboard-data', tone: 'slate', title: 'Cosa è successo nel ' + Y,
            text: 'Il panel Interactive ha prodotto <strong>' + num(k.complete) + ' complete</strong> in ' + k.surveys + ' ricerche italiane, assegnando <strong>' +
                eur(k.cost_int) + '</strong> di incentivi. Con un panel esterno le stesse complete sarebbero costate circa <strong>' + eur(k.equivalent) + '</strong>.' +
                '<span class="pc-sv-note">Il costo Interactive è teorico: non tutti i panelisti riscattano il premio o raggiungono la soglia per ritirarlo, quindi la spesa reale è più bassa e il risparmio effettivo probabilmente più alto.</span>' });

        msgs.push({ icon: 'bi-cash-coin', tone: 'green', title: 'Quanto conviene',
            text: 'Una completa Interactive costa in media ' + cpi(k.cpi_int) + ', una esterna circa ' + cpi(k.cpi_ext) +
                (times && times > 1 ? ': <strong>' + times + ' volte meno</strong>' : '') + '. Ogni completa fatta con il nostro panel fa risparmiare circa <strong>' + cpi(spc) + '</strong>.' });

        if (p) {
            var savChange = (k.saving - p.saving) / p.saving * 100;
            var volChange = (k.complete - p.complete) / p.complete * 100;
            var spcChange = (spc - pspc) / pspc * 100;
            var volText = k.surveys + ' ricerche contro ' + p.surveys + ', ' + num(k.complete) + ' complete contro ' + num(p.complete) + ' (' + signed(volChange) + ')';
            var spcText = cpi(pspc) + ' nel ' + P + ', ' + cpi(spc) + ' nel ' + Y;
            var text;
            if (Math.abs(savChange) < 5) {
                text = 'Il risparmio è in linea con il ' + P + ' (' + eur(p.saving) + '): volumi e convenienza sono rimasti simili.';
            } else if (savChange < 0) {
                text = 'Il risparmio è più basso del ' + P + ' (' + eur(p.saving) + ', ' + signed(savChange) + ') ' +
                    (volChange <= -10 && spcChange > -15
                        ? '<strong>non perché Interactive sia meno conveniente, ma perché ha lavorato meno</strong>: ' + volText + '. Il risparmio per completa resta ' + (Math.abs(spcChange) < 10 ? 'praticamente lo stesso' : (spcChange > 0 ? 'anzi più alto' : 'simile')) + ' (' + spcText + ').'
                        : 'perché ogni completa fa risparmiare meno (' + spcText + ')' + (volChange <= -10 ? ' e Interactive ha lavorato meno: ' + volText : '') + '.');
            } else {
                text = 'Il risparmio è più alto del ' + P + ' (' + eur(p.saving) + ', ' + signed(savChange) + ') ' +
                    (volChange >= 10 ? 'perché Interactive ha lavorato di più: ' + volText + '.' : 'perché ogni completa fa risparmiare di più (' + spcText + ').');
            }
            if (inProgress) text += ' <span class="pc-sv-note">Il ' + Y + ' è ancora in corso: i dati arrivano a oggi.</span>';
            msgs.push({ icon: savChange < -5 ? 'bi-graph-down-arrow' : 'bi-graph-up-arrow', tone: 'blue', title: 'Confronto con il ' + P, text: text });
        }

        // quota delle complete italiane fatte con Interactive
        var share = it.complete_int + it.complete_ext > 0 ? it.complete_int / (it.complete_int + it.complete_ext) * 100 : null;
        var pShare = itPrev && itPrev.complete_int + itPrev.complete_ext > 0 ? itPrev.complete_int / (itPrev.complete_int + itPrev.complete_ext) * 100 : null;
        if (share !== null && pShare !== null && Math.abs(share - pShare) >= 5) {
            var sh = Math.round(share);
            var psh = Math.round(pShare);
            msgs.push({ icon: 'bi-pie-chart', tone: 'violet', title: 'Più complete affidate ai panel ' + (share < pShare ? 'esterni' : 'Interactive'),
                text: 'Nel ' + Y + ' Interactive ha fatto <strong>' + sh + ' complete italiane su 100</strong>; nel ' + P + ' ne faceva ' + psh + '. ' +
                    'Le altre sono state fatte con panel esterni (' + num(it.complete_int) + ' complete Interactive, ' + num(it.complete_ext) + ' esterne).' +
                    contextReasons(sv.context, sv.context_previous, share < pShare) });
        }

        // prospettiva
        var outlook = 'Ogni 1.000 complete spostate da un panel esterno a Interactive valgono circa <strong>' + eur(spc * 1000) + '</strong> di risparmio.';
        if (p && k.complete < p.complete * 0.9) {
            outlook += ' Tornando ai volumi del ' + P + ' (' + num(p.complete) + ' complete), con la convenienza di oggi il risparmio arriverebbe a circa <strong>' + eur(p.complete * spc) + '</strong>.';
        }
        if (it.complete_ext > 0) {
            outlook += ' Anche spostare solo un quinto delle ' + num(it.complete_ext) + ' complete esterne del ' + Y + ' (dove target e tempi lo consentono) varrebbe circa ' + eur(it.complete_ext * 0.2 * spc) + ' in più.';
        }
        msgs.push({ icon: 'bi-lightbulb', tone: 'amber', title: 'In prospettiva', text: outlook });

        var msgHtml = msgs.map(function (x) {
            return '<div class="pc-ai-msg"><span class="pc-ai-msg-icon pc-tone--' + x.tone + '"><i class="bi ' + x.icon + '"></i></span>' +
                '<div><strong class="pc-ai-msg-title">' + x.title + '</strong><div class="pc-ai-msg-text">' + x.text + '</div></div></div>';
        }).join('');

        var top = sv.top.map(function (t, i) {
            return '<li title="' + esc(savingTitle(t)) + '"><span class="pc-rank pc-rank--' + (i + 1) + '">' + (i + 1) + '</span>' +
                '<div class="pc-top-main"><div><strong>' + esc(t.sur_id) + '</strong><span class="pc-lg-prj">' + esc(t.prj) + '</span></div>' +
                '<small>' + esc(t.description || '—') + '</small></div>' +
                '<span class="pc-top-value">≈ ' + eur(t.saving) + '<small>' + num(t.complete) + ' complete · ' + cpi(t.cpi_ext) + ' esterno</small></span></li>';
        }).join('');

        /* ---- Forbice: posizione della stima centrale tra prudente e alta ---- */
        var span = k.saving_high - k.saving_low;
        var mid = span > 0 ? (k.saving - k.saving_low) / span * 100 : 50;

        box.innerHTML =
            '<div class="pc-sv-grid">' +
              '<div class="pc-sv-left">' +
                '<div class="pc-sv-hero">' +
                    '<div class="pc-sv-hero-top"><span class="pc-sv-hero-icon"><i class="bi bi-piggy-bank"></i></span>' +
                        '<div><span class="pc-sv-label">Risparmio stimato ' + Y + '</span><strong class="pc-sv-value">≈ ' + eur(k.saving) + '</strong></div></div>' +
                    (lessPct !== null ? '<p class="pc-sv-explain"><i class="bi bi-check2-circle"></i><span>Con Interactive abbiamo speso <strong>' + (/^(8|11?$)/.test(String(lessPct)) ? 'l\'' : 'il ') + lessPct +
                        '% in meno</strong> di un panel esterno: ogni 100 € che avremmo pagato fuori, ne abbiamo spesi circa ' + spentPer100 + '.</span></p>' : '') +
                    '<div class="pc-sv-range">' +
                        '<div class="pc-sv-range-track"><span class="pc-sv-range-fill"></span><span class="pc-sv-range-dot" style="left:' + mid.toFixed(1) + '%"></span></div>' +
                        '<div class="pc-sv-range-labels"><span><small>Stima prudente</small>' + eur(k.saving_low) + '</span><span class="text-end"><small>Stima alta</small>' + eur(k.saving_high) + '</span></div>' +
                        '<p><i class="bi bi-info-circle"></i>I preventivi dei panel esterni cambiano molto anche a parità di durata e IR. La stima prudente usa prezzi esterni bassi, quella alta prezzi alti: il risparmio reale sta con buona probabilità in mezzo.</p>' +
                    '</div>' +
                    (p ? '<div class="pc-kpi-delta">' + delta(k.saving, p.saving, true) + '</div>' : '') +
                '</div>' +
                '<div class="pc-sv-compare">' +
                    '<span class="pc-sv-label">Costo medio di una completa</span>' +
                    '<div class="pc-sv-cmp pc-sv-cmp--int"><span class="pc-sv-cmp-icon"><i class="bi bi-house-heart"></i></span><div><span>Panel Interactive</span><small>incentivi assegnati ' + eur(k.cost_int) + ' (massimo teorico)</small></div><strong>' + cpi(k.cpi_int) + '</strong></div>' +
                    (times && times > 1 ? '<div class="pc-sv-vs"><span>' + times + '× meno</span></div>' : '') +
                    '<div class="pc-sv-cmp pc-sv-cmp--ext"><span class="pc-sv-cmp-icon"><i class="bi bi-building"></i></span><div><span>Panel esterno (stima)</span><small>sarebbe costato ≈ ' + eur(k.equivalent) + '</small></div><strong>' + cpi(k.cpi_ext) + '</strong></div>' +
                '</div>' +
                (top ? '<div class="pc-ai-top"><span class="pc-sv-label"><i class="bi bi-trophy"></i> Le ricerche che hanno fatto risparmiare di più</span><ul>' + top + '</ul></div>' : '') +
              '</div>' +
                '<div class="pc-ai">' +
                    '<div class="pc-ai-head">' + aiIcon() + '<div><strong>AI Analysis</strong><span>Analisi automatica di costi, volumi e resa del panel · aggiornata a ogni apertura</span></div></div>' +
                    '<div class="pc-ai-body">' + msgHtml +
                        (k.excluded ? '<p class="pc-sv-note">' + k.excluded + (k.excluded === 1 ? ' ricerca senza durata o IR non è stimata.' : ' ricerche senza durata o IR non sono stimate.') + '</p>' : '') +
                    '</div>' +
                '</div>' +
            '</div>' +
            '<details class="pc-sv-method"><summary><i class="bi bi-cpu"></i> Come è calcolato</summary><p>' +
                'Il costo esterno di ogni ricerca Interactive è stimato da un modello ricalcolato a ogni apertura su ' + m.surveys +
                ' ricerche italiane con costo esterno registrato (ultimo costo registrato il ' + fmtDate(m.updated_at) + ', costo medio ' + cpi(m.cpi_mean) + ' a completa). ' +
                'Il modello tiene conto di durata e IR: secondo i dati ogni minuto di durata in più aumenta il costo di circa ' + oneDecimal(m.loi_effect) +
                '% e un IR dimezzato di circa ' + oneDecimal(m.ir_effect) + '%; una durata più lunga o un IR più basso non possono mai far scendere il costo. ' +
                'La forbice comprende la metà centrale dei preventivi osservati. Il costo Interactive è quello degli incentivi assegnati (bytes) ed è un massimo teorico: non tutti i premi vengono riscattati, quindi la spesa reale è più bassa. Reclutamento e gestione del panel non sono inclusi.</p></details>';
    }

    /*
     * Cause che spiegano perche' la quota Interactive e' scesa, valutate sui
     * dati dei due anni. Si mostrano solo le cause che i numeri sostengono:
     * niente esclusioni, perche' dati come IR o dimensione del campione non
     * raccontano tutto (quote chiuse, richieste di campione specifico).
     */
    function contextReasons(c, p, down) {
        if (!c || !p || !down) return '';
        var P = report.year - 1;
        var dec = function (v) { return oneDecimal(v); };
        var items = [];

        // target piu' specifici: fasce d'eta' giovani o strette, un solo sesso
        var target = [];
        if (c.young_pct !== null && p.young_pct !== null && c.young_pct >= p.young_pct + 4) {
            target.push('ricerche su fasce d\'età giovani o strette (es. 18-34) ' + c.young_pct + '% contro ' + p.young_pct + '%');
        }
        if (c.single_sex_pct !== null && p.single_sex_pct !== null && c.single_sex_pct >= p.single_sex_pct + 5) {
            target.push('ricerche su un solo sesso ' + c.single_sex_pct + '% contro ' + p.single_sex_pct + '%');
        }
        if (target.length) {
            items.push({ icon: 'bi-bullseye', text: '<strong>Target più specifici</strong>: ' + target.join(', ') + '. Sono i profili più difficili da coprire con il solo panel Interactive.' });
        }

        // quote piu' articolate: solo se le quote sono registrate per gran parte delle ricerche di entrambi gli anni
        if (c.quota_cells !== null && p.quota_cells !== null && c.quota_coverage >= 60 && p.quota_coverage >= 60 && c.quota_cells >= p.quota_cells * 1.25) {
            items.push({ icon: 'bi-grid-3x3-gap', text: '<strong>Quote più articolate</strong>: ' + dec(c.quota_cells) + ' celle quota per ricerca (mediana) contro ' + dec(p.quota_cells) + '. Più celle da riempire significa più campione mirato da fuori.' });
        }

        // ricerche piu' difficili: IR piu' basso o questionari piu' lunghi
        if (c.ir !== null && p.ir !== null && c.loi !== null && p.loi !== null && (c.ir <= p.ir - 5 || c.loi >= p.loi + 1)) {
            items.push({ icon: 'bi-hourglass-split', text: '<strong>Ricerche più impegnative</strong>: IR mediano ' + dec(c.ir) + '% contro ' + dec(p.ir) + '%, durata mediana ' + dec(c.loi) + ' min contro ' + dec(p.loi) + '.' });
        }

        // campioni piu' grandi
        if (c.sample !== null && p.sample !== null && c.sample >= p.sample * 1.2) {
            items.push({ icon: 'bi-people', text: '<strong>Campioni più grandi</strong>: ' + num(c.sample) + ' complete per ricerca (mediana) contro ' + num(p.sample) + '. Con obiettivi più alti il nostro panel da solo non basta.' });
        }

        // resa del panel Interactive per ricerca
        var weaker = [];
        if (c.red_panel !== null && p.red_panel !== null && c.red_panel <= p.red_panel - 1) weaker.push('redemption mediana ' + dec(c.red_panel) + '% contro ' + dec(p.red_panel) + '%');
        if (c.enabled !== null && p.enabled !== null && c.enabled <= p.enabled * .95) weaker.push('iscritti abilitati per ricerca ' + num(c.enabled) + ' contro ' + num(p.enabled));
        if (c.complete_int !== null && p.complete_int !== null && c.complete_int <= p.complete_int * .9) weaker.push('complete Interactive per ricerca ' + num(c.complete_int) + ' contro ' + num(p.complete_int));
        if (weaker.length) {
            items.push({ icon: 'bi-activity', text: '<strong>Il panel Interactive ha reso meno per ricerca</strong>: ' + weaker.join(', ') + '. Una parte maggiore delle complete è dovuta arrivare da fuori.' });
        }

        if (c.ext_only > p.ext_only) {
            items.push({ icon: 'bi-box-arrow-up-right', text: '<strong>Più ricerche fatte solo con panel esterni</strong>: ' + c.ext_only + ' contro ' + p.ext_only + ' nel ' + P + '.' });
        }
        if (!items.length) return '';

        return '<span class="pc-ai-reasons-title">Perché, secondo i dati</span><ul class="pc-ai-reasons">' + items.map(function (i) {
            return '<li><i class="bi ' + i.icon + '"></i><span>' + i.text + '</span></li>';
        }).join('') + '</ul>' +
            '<span class="pc-sv-note">Cause indicative: chiusure di quote o richieste di campione specifico del cliente non sono registrate nei dati.</span>';
    }

    /* Icona assistente (stessa della Panoramica) */
    function aiIcon() {
        return '<span class="pn-ai-icon pn-ai-icon--sm" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false">' +
            '<path class="pn-ai-star" d="M10.5 3.5c.5 4.3 2.7 6.5 7 7-4.3.5-6.5 2.7-7 7-.5-4.3-2.7-6.5-7-7 4.3-.5 6.5-2.7 7-7z"/>' +
            '<path class="pn-ai-star pn-ai-star--sm" d="M18.5 2.5c.2 1.7 1.1 2.6 2.8 2.8-1.7.2-2.6 1.1-2.8 2.8-.2-1.7-1.1-2.6-2.8-2.8 1.7-.2 2.6-1.1 2.8-2.8z"/>' +
            '<path class="pn-ai-star pn-ai-star--xs" d="M18 15.5c.15 1.2.8 1.85 2 2-1.2.15-1.85.8-2 2-.15-1.2-.8-1.85-2-2 1.2-.15 1.85-.8 2-2z"/></svg></span>';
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
        renderSavings();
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
