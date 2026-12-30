(function () {
    'use strict';

    const config = window.FieldControlConfig || {};
    const csrfToken = config.csrfToken || '';
    const prj = config.prj || '';
    const sid = config.sid || '';
    const routes = config.routes || {};
    const exitCountsByKeyBySource = config.exitCountsByKeyBySource || {};
    const dailySeriesData = config.dailySeriesByPanel || {};
    // ricerche multicountry: dati dei grafici per ogni copia ("-ITA", "-ESP", ...)
    const countryCharts = config.countryCharts || {};

    function initTooltips() {
        const tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
        tooltipTriggerList.map(function (tooltipTriggerEl) {
            return new bootstrap.Tooltip(tooltipTriggerEl);
        });

        // Bottoni Azioni rapide: usano gia' data-bs-toggle="modal", quindi il
        // tooltip si inizializza a parte sul semplice attributo title.
        const quickActionTriggers = [].slice.call(document.querySelectorAll('.fc-header-action-btn[title]'));
        quickActionTriggers.map(function (el) {
            return new bootstrap.Tooltip(el);
        });

        // Tab "Uscite" (Screenout/Quotafull/...): usano gia' data-bs-toggle="pill",
        // stesso workaround dei bottoni Azioni rapide sopra. trigger:'hover'
        // (senza 'focus', incluso di default) evita che il tooltip resti
        // "incollato" dopo il click: il click sul tab lascia il focus
        // sull'elemento e col trigger di default il tooltip non si chiude
        // finche' non perde il focus, sovrapponendosi al tooltip successivo.
        const exitStatusTriggers = [].slice.call(document.querySelectorAll('.fc-exit-status-tab-link[title]'));
        exitStatusTriggers.map(function (el) {
            return new bootstrap.Tooltip(el, { animation: false, trigger: 'hover' });
        });
    }

    /* Numeri che salgono fino al valore finale (gia' presente nell'HTML) */
    function animateCounts(root) {
        if (!root || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        root.querySelectorAll('[data-fcount]').forEach(function (el) {
            const target = parseFloat(el.getAttribute('data-fcount')) || 0;
            const decimals = parseInt(el.getAttribute('data-decimals') || '0', 10);

            if (!el.dataset.finalText) {
                el.dataset.finalText = el.textContent;
            }

            // elemento in una scheda nascosta, oppure niente da animare
            if (el.offsetParent === null || target <= 0) {
                return;
            }

            const start = performance.now();
            const run = (el.fcountRun || 0) + 1;
            el.fcountRun = run;

            requestAnimationFrame(function step(now) {
                if (el.fcountRun !== run) {
                    return;
                }

                const t = Math.min(1, Math.max(0, now - start) / 900);

                if (t >= 1) {
                    el.textContent = el.dataset.finalText;
                    return;
                }

                const parts = (target * (1 - Math.pow(1 - t, 3))).toFixed(decimals).split('.');
                parts[0] = parts[0].replace(/\B(?=(\d{3})+$)/g, '.');
                el.textContent = parts.join(',');
                requestAnimationFrame(step);
            });
        });
    }

    /* Andamento Field e Controllo Quote: le animazioni partono quando il riquadro e' visibile */
    function initAnimatedCards() {
        const cards = document.querySelectorAll('[data-fc-animate]');

        if ('IntersectionObserver' in window) {
            const observer = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    entry.target.classList.toggle('fc-wait', !entry.isIntersecting);

                    if (entry.isIntersecting) {
                        observer.unobserve(entry.target);
                        animateCounts(entry.target);
                    }
                });
            }, { threshold: 0.15 });

            cards.forEach(function (card) { observer.observe(card); });
        }

        document.addEventListener('shown.bs.tab', function (event) {
            const pane = document.querySelector(event.target.getAttribute('href'));

            if (pane && pane.closest('[data-fc-animate]')) {
                animateCounts(pane);
            }
        });

        document.addEventListener('fco:country', function () {
            setTimeout(function () { cards.forEach(animateCounts); }, 0);
        });
    }

    function initProgressBars() {
        document.querySelectorAll('.kpi-progressfill').forEach(function (bar) {
            const pct = parseFloat(bar.getAttribute('data-pct') || '0');
            const safePct = isNaN(pct) ? 0 : Math.max(0, Math.min(100, pct));

            setTimeout(function () {
                bar.style.width = safePct + '%';
            }, 80);
        });

        document.querySelectorAll('.fc-kpi-progress').forEach(function (wrap) {
            const fill = wrap.querySelector('.fc-kpi-progress-fill');
            if (!fill) {
                return;
            }

            let ir = parseFloat(wrap.getAttribute('data-ir') || '0');
            if (isNaN(ir)) {
                ir = 0;
            }

            ir = Math.max(0, Math.min(100, ir));
            fill.style.width = '0%';

            requestAnimationFrame(function () {
                fill.style.width = ir + '%';
            });
        });
    }

    function buildPanelSlug(panelName) {
        return String(panelName)
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/(^-|-$)/g, '');
    }

    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function initCharts() {
        if (typeof echarts === 'undefined') {
            return;
        }

        const maxVisibleFiltrateRows = 6;
        const minPercentageForDenseLabels = 1;
        const denseLabelsThreshold = 6;
        const rowHeight = 34;
        const chartVerticalPadding = 20;

        const exitSets = [{ suffix: '', data: exitCountsByKeyBySource }].concat(Object.keys(countryCharts).map(function (suffix) {
            return { suffix: suffix, data: countryCharts[suffix].exit };
        }));

        /* ---- Risposta che fa uscire: arriva dopo la pagina, per paese ---- */
        const exitFilters = {};     // suffisso paese => filtri per stato ed etichetta, null se la richiesta e' fallita
        const exitStrips = [];
        const exitRequested = {};

        function exitFilterOf(suffix, statusKey, label) {
            return exitFilters[suffix] ? (exitFilters[suffix][statusKey] || {})[label] : undefined;
        }

        function renderExitStrip(strip) {
            const loaded = strip.suffix in exitFilters;
            const entry = strip.entries[strip.at];
            const filter = exitFilterOf(strip.suffix, strip.statusKey, entry.key);

            strip.el.hidden = loaded && !exitFilters[strip.suffix]; // richiesta fallita
            if (strip.el.hidden) {
                return;
            }
            const exits = filter ? filter.exit_n : entry.value; // lo stesso totale della tabella
            strip.el.innerHTML = '<div class="xf-strip-head">' + escapeHtml(entry.label) + '<span>' + num(exits) + (exits === 1 ? ' uscita' : ' uscite') + (strip.panels > 1 && filter ? ' su tutti i panel' : '') + '</span></div>'
                + (loaded ? (ExitFilter.compact(filter, strip.statusKey) || '<div class="xf"><p class="xf-reason">' + (entry.label === 'N/A' && strip.source === 'system'
                    ? 'Il sistema non indica la domanda di uscita: prova con il File Dati, dall\'icona del foglio qui sopra.'
                    : 'Nessuna risposta registrata per queste uscite.') + '</p></div>') : '<div class="xf-wait" role="status" aria-label="Cerco la risposta che fa uscire"></div>')
                + (strip.entries.length > 1 ? '<p class="xf-strip-foot">Clicca una barra per cambiare domanda.</p>' : '');
            fitDailyCharts();
        }

        function loadExitFilters(suffix) {
            if (!config.exitFiltersUrl || suffix in exitRequested || !exitStrips.some(function (s) { return s.suffix === suffix; })) {
                return;
            }
            exitRequested[suffix] = true;
            fetch(config.exitFiltersUrl + '&country=' + encodeURIComponent(suffix.replace('-', '')), { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (response) { return response.ok ? response.json() : null; })
                .catch(function () { return null; })
                .then(function (data) {
                    exitFilters[suffix] = data && data.success ? data.filters : null;
                    exitStrips.filter(function (s) { return s.suffix === suffix; }).forEach(renderExitStrip);
                });
        }

        exitSets.forEach(function (exitSet) {
        Object.keys(exitSet.data).forEach(function (source) {
        const exitCountsByKey = exitSet.data[source] || {};

        Object.keys(exitCountsByKey).forEach(function (statusKey) {
        const chartsData = exitCountsByKey[statusKey] || {};

        Object.keys(chartsData).forEach(function (panelName) {
            const panelRows = chartsData[panelName];
            const labels = [];
            const values = [];
            const questionTooltips = [];
            const filteredEntries = [];
            let totalFiltrate = 0;

            if (!panelRows) {
                return;
            }

            Object.entries(panelRows).forEach(function (entry) {
                const question = entry[0];
                const count = Number(entry[1] || 0);

                const parts = question.split(' - ');
                const questionCode = parts[0] || 'N/A';
                const questionText = parts.slice(1).join(' - ') || 'Testo non disponibile';

                labels.push(questionCode);
                values.push(count);
                questionTooltips.push({
                    code: questionCode,
                    text: questionText
                });

                totalFiltrate += count;
            });

            const percentages = values.map(function (value) {
                if (totalFiltrate <= 0) {
                    return 0;
                }

                return (value / totalFiltrate) * 100;
            });
            const minPercentageForVisibleRows = 1;

            labels.forEach(function (label, index) {
                if (percentages[index] > minPercentageForVisibleRows) {
                    filteredEntries.push({
                        label: label,
                        value: values[index],
                        percentage: percentages[index],
                        questionTooltip: questionTooltips[index],
                        key: Object.keys(panelRows)[index]
                    });
                }
            });

            filteredEntries.sort(function (left, right) {
                if (right.percentage !== left.percentage) {
                    return right.percentage - left.percentage;
                }

                return right.value - left.value;
            });

            if (!filteredEntries.length) {
                return;
            }

            const visibleLabels = filteredEntries.map(function (entry) {
                return entry.label;
            });
            const visibleValues = filteredEntries.map(function (entry) {
                return entry.value;
            });
            const visiblePercentages = filteredEntries.map(function (entry) {
                return entry.percentage;
            });
            const visibleQuestionTooltips = filteredEntries.map(function (entry) {
                return entry.questionTooltip;
            });
            const hasDenseBars = visibleLabels.length > denseLabelsThreshold;

            const canvasId = 'chart-' + statusKey + '-' + buildPanelSlug(panelName) + '-' + source + exitSet.suffix;
            const chartElement = document.getElementById(canvasId);

            if (!chartElement) {
                return;
            }

            const canvasWrapper = chartElement.parentElement;
            const visibleRows = Math.min(visibleLabels.length || 1, maxVisibleFiltrateRows);
            // Con la striscia sotto non serve riservare spazio alle righe che non ci sono
            const hasStrip = statusKey === 'screenout' || statusKey === 'quotafull';
            const canvasHeight = Math.max(hasStrip ? 0 : 220, (visibleRows * rowHeight) + chartVerticalPadding);
            const scrollHeight = (visibleLabels.length * rowHeight) + chartVerticalPadding;

            if (canvasWrapper) {
                canvasWrapper.style.height = canvasHeight + 'px';
                canvasWrapper.style.overflowY = visibleLabels.length > maxVisibleFiltrateRows ? 'auto' : 'hidden';
            }

            chartElement.style.height = scrollHeight + 'px';

            function wrapText(text, maxLineLength, maxLines) {
                if (!text) {
                    return [];
                }

                var words = String(text).split(/\s+/);
                var wrapped = [];
                var currentLine = '';

                words.forEach(function (word) {
                    var testLine = currentLine ? (currentLine + ' ' + word) : word;

                    if (testLine.length <= maxLineLength) {
                        currentLine = testLine;
                        return;
                    }

                    if (currentLine) {
                        wrapped.push(currentLine);
                    }

                    currentLine = word;
                });

                if (currentLine) {
                    wrapped.push(currentLine);
                }

                if (wrapped.length > maxLines) {
                    var limited = wrapped.slice(0, maxLines);
                    limited[maxLines - 1] = limited[maxLines - 1].replace(/\s*\.*$/, '') + '...';
                    return limited;
                }

                return wrapped;
            }

            function formatTooltipMetric(label, value, extraClass) {
                var metricClass = extraClass ? (' fc-echart-tooltip-metric ' + extraClass) : ' fc-echart-tooltip-metric';

                return '<div class="' + metricClass + '">' +
                    '<span class="fc-echart-tooltip-metric-label">' + escapeHtml(label) + '</span>' +
                    '<span class="fc-echart-tooltip-metric-value">' + escapeHtml(value) + '</span>' +
                    '</div>';
            }

            var chart = echarts.getInstanceByDom(chartElement) || echarts.init(chartElement, null, {
                renderer: 'canvas'
            });

            chart.setOption({
                animationDuration: 500,
                grid: {
                    top: 6,
                    right: hasDenseBars ? 54 : 40,
                    bottom: 6,
                    left: 52,
                    containLabel: false
                },
                legend: {
                    show: false
                },
                tooltip: {
                    trigger: 'axis',
                    confine: false,
                    appendToBody: true,
                    // Di fianco al puntatore e sempre dentro lo schermo
                    position: function (point, params, dom, rect, size) {
                        const box = chartElement.getBoundingClientRect();
                        const width = size.contentSize[0], height = size.contentSize[1];
                        let left = point[0] - width - 18;
                        if (box.left + left < 8) {
                            left = box.left + point[0] + 18 + width < window.innerWidth ? point[0] + 18 : 8 - box.left;
                        }
                        const top = Math.max(8, Math.min(window.innerHeight - height - 8, box.top + point[1] - height / 2));
                        return [left, top - box.top];
                    },
                    renderMode: 'html',
                    className: 'fc-echart-tooltip',
                    backgroundColor: 'rgba(15, 23, 42, 0.96)',
                    borderColor: 'rgba(148, 163, 184, 0.28)',
                    borderWidth: 1,
                    padding: 0,
                    textStyle: {
                        color: '#f8fafc',
                        fontSize: 12,
                        lineHeight: 18
                    },
                    axisPointer: {
                        type: 'shadow'
                    },
                    formatter: function (params) {
                        var item = params && params[0] ? params[0] : null;
                        var questionData;
                        var questionCode = 'N/A';
                        var questionText = 'Testo non disponibile';
                        var wrappedText = [];
                        var percentageValue = '0.0%';

                        if (!item) {
                            return '';
                        }

                        questionData = visibleQuestionTooltips[item.dataIndex] || null;
                        percentageValue = visiblePercentages[item.dataIndex].toFixed(1) + '%';

                        if (questionData) {
                            questionCode = questionData.code;
                            questionText = questionData.text;
                        }

                        wrappedText = wrapText(questionText, 44, 5);

                        return '' +
                            '<div class="fc-echart-tooltip-card">' +
                                '<div class="fc-echart-tooltip-head">' +
                                    '<div class="fc-echart-tooltip-kicker">' + ({ screenout: 'Domanda di screenout', quotafull: 'Domanda di quota full', bloccate: 'Bloccate a questa domanda', sospese: 'Sospese dopo questa domanda' })[statusKey] + '</div>' +
                                    '<div class="fc-echart-tooltip-code">' + escapeHtml(questionCode) + '</div>' +
                                '</div>' +
                                '<div class="fc-echart-tooltip-body">' +
                                    '<div class="fc-echart-tooltip-question">' + wrappedText.map(function (line) {
                                        return '<div class="fc-echart-tooltip-question-line">' + escapeHtml(line) + '</div>';
                                    }).join('') + '</div>' +
                                    '<div class="fc-echart-tooltip-divider"></div>' +
                                    '<div class="fc-echart-tooltip-metrics">' +
                                        formatTooltipMetric('Interviste', String(item.value), 'is-count') +
                                        formatTooltipMetric('% sul totale', percentageValue, 'is-percentage') +
                                    '</div>' +
                                    ExitFilter.compact(exitFilterOf(exitSet.suffix, statusKey, filteredEntries[item.dataIndex].key), statusKey, true) +
                                    (hasStrip && Object.keys(chartsData).length > 1 ? '<div class="fc-echart-tooltip-note">Risposte contate su tutti i panel</div>' : '') +
                                '</div>' +
                            '</div>';
                    }
                },
                xAxis: {
                    type: 'value',
                    minInterval: 1,
                    show: false
                },
                yAxis: {
                    type: 'category',
                    inverse: true,
                    data: visibleLabels,
                    axisTick: {
                        show: false
                    },
                    axisLine: {
                        show: false
                    },
                    axisLabel: {
                        color: '#334155',
                        fontSize: 11,
                        fontWeight: 600
                    },
                    splitLine: {
                        show: true,
                        interval: 0,
                        lineStyle: {
                            color: 'rgba(148, 163, 184, 0.3)',
                            width: 1,
                            type: 'solid',
                            shadowBlur: 6,
                            shadowColor: 'rgba(148, 163, 184, 0.45)'
                        }
                    }
                },
                series: [{
                    name: 'Filtrate',
                    type: 'bar',
                    data: visibleValues,
                    barMaxWidth: 12,
                    label: {
                        show: true,
                        position: 'right',
                        color: '#1f2937',
                        fontSize: 10,
                        fontWeight: 700,
                        formatter: function (params) {
                            var value = Number(params.value || 0);
                            var percentage = Number(visiblePercentages[params.dataIndex] || 0);

                            if (value <= 0) {
                                return '';
                            }

                            if (hasDenseBars && percentage <= minPercentageForDenseLabels) {
                                return '';
                            }

                            return percentage.toFixed(1) + '%';
                        }
                    },
                    itemStyle: {
                        color: '#93c5fd',
                        borderColor: '#2563eb',
                        borderWidth: 1,
                        borderRadius: 10,
                        shadowBlur: 10,
                        shadowColor: 'rgba(37, 99, 235, 0.28)',
                        shadowOffsetY: 4
                    }
                }]
            });

            chart.resize();

            // Sospese e bloccate non escono per una risposta
            if (hasStrip && canvasWrapper) {
                const strip = {
                    el: document.createElement('div'), suffix: exitSet.suffix, statusKey: statusKey, source: source,
                    entries: filteredEntries, at: 0, panels: Object.keys(chartsData).length
                };
                strip.el.className = 'xf-strip is-' + statusKey;
                canvasWrapper.insertAdjacentElement('afterend', strip.el);
                exitStrips.push(strip);
                renderExitStrip(strip);
                chart.getZr().on('click', function (event) {
                    const row = chart.convertFromPixel({ gridIndex: 0 }, [event.offsetX, event.offsetY])[1];
                    if (strip.entries[row]) {
                        strip.at = row;
                        renderExitStrip(strip);
                    }
                });
            }
        });
        });
        });
        });
        loadExitFilters('');
        document.addEventListener('fco:country', function (event) {
            loadExitFilters(event.detail.code === 'total' ? '' : '-' + event.detail.code);
        });
    }

    function num(value) {
        return Number(value || 0).toLocaleString('it-IT', { useGrouping: 'always' });
    }

    /* Il grafico giornaliero riempie la sua scheda, alta quanto quella delle Uscite */
    function fitDailyCharts() {
        document.querySelectorAll('.fc-daily-chart').forEach(function (el) {
            const card = el.closest('.card');
            if (!card || el.offsetParent === null) {
                return;
            }
            el.style.height = '';
            const base = el.offsetHeight;
            const free = card.getBoundingClientRect().bottom - el.getBoundingClientRect().bottom - 20;
            if (free > 12 && window.innerWidth >= 1200) {
                el.style.height = Math.min(base + free, 520) + 'px';
            }
            const chart = window.echarts && echarts.getInstanceByDom(el);
            if (chart) {
                chart.resize();
            }
        });
    }

    function formatShortDate(isoDate) {
        var parts = String(isoDate).split('-');

        if (parts.length !== 3) {
            return isoDate;
        }

        return parts[2] + '/' + parts[1];
    }

    function initDailyCharts() {
        if (typeof echarts === 'undefined') {
            return;
        }

        const dailySets = [{ suffix: '', data: dailySeriesData }].concat(Object.keys(countryCharts).map(function (suffix) {
            return { suffix: suffix, data: countryCharts[suffix].daily };
        }));

        dailySets.forEach(function (dailySet) {
        Object.keys(dailySet.data).forEach(function (seriesName) {
            const rows = dailySet.data[seriesName] || [];

            if (!rows.length) {
                return;
            }

            const canvasId = 'chart-daily-' + buildPanelSlug(seriesName) + dailySet.suffix;
            const chartElement = document.getElementById(canvasId);

            if (!chartElement) {
                return;
            }

            const dates = rows.map(function (row) { return formatShortDate(row.date); });
            const contatti = rows.map(function (row) { return row.contatti; });
            const complete = rows.map(function (row) { return row.complete; });
            const ir = rows.map(function (row) { return row.ir; });

            var chart = echarts.getInstanceByDom(chartElement) || echarts.init(chartElement, null, {
                renderer: 'canvas'
            });

            chart.setOption({
                animationDuration: 500,
                grid: {
                    top: 36,
                    right: 46,
                    bottom: 30,
                    left: 44
                },
                legend: {
                    top: 0,
                    left: 0,
                    textStyle: { color: '#374151', fontSize: 11 },
                    data: ['Contatti', 'Complete', 'IR']
                },
                tooltip: {
                    trigger: 'axis',
                    className: 'tip-chart',
                    textStyle: { color: '#f1f5f9' }
                },
                xAxis: {
                    type: 'category',
                    data: dates,
                    axisLabel: { color: '#4b5563', fontSize: 10 },
                    axisLine: { lineStyle: { color: '#d7dee7' } }
                },
                yAxis: [
                    {
                        type: 'value',
                        name: '',
                        axisLabel: { color: '#4b5563', fontSize: 10 },
                        splitLine: { lineStyle: { color: '#edf2f7' } }
                    },
                    {
                        type: 'value',
                        min: 0,
                        max: 100,
                        axisLabel: { color: '#4b5563', fontSize: 10, formatter: '{value}%' },
                        splitLine: { show: false }
                    }
                ],
                series: [
                    {
                        name: 'Contatti',
                        type: 'bar',
                        data: contatti,
                        barMaxWidth: 18,
                        itemStyle: { color: 'rgba(148, 163, 184, 0.55)', borderRadius: [3, 3, 0, 0] }
                    },
                    {
                        name: 'Complete',
                        type: 'bar',
                        data: complete,
                        barMaxWidth: 18,
                        itemStyle: { color: '#16a34a', borderRadius: [3, 3, 0, 0] }
                    },
                    {
                        name: 'IR',
                        type: 'line',
                        yAxisIndex: 1,
                        data: ir,
                        smooth: true,
                        symbolSize: 6,
                        itemStyle: { color: '#f59e0b' },
                        lineStyle: { color: '#f59e0b', width: 2 }
                    }
                ]
            });

            chart.resize();
        });
        });
    }

    function resizeVisibleCharts() {
        if (typeof echarts === 'undefined') {
            return;
        }

        fitDailyCharts();

        document.querySelectorAll('.fc-chart-canvas > div[id^="chart-"], .fc-daily-chart[id^="chart-daily-"]').forEach(function (chartElement) {
            var chart = echarts.getInstanceByDom(chartElement);

            if (chart) {
                chart.resize();
            }
        });
    }

    function closeSurvey(prjValue, sidValue) {
        if (!confirm('Sei sicuro di voler chiudere questa ricerca?')) {
            return;
        }

        fetch(routes.closeSurvey, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken
            },
            body: JSON.stringify({
                prj: prjValue,
                sid: sidValue
            })
        })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                if (data.success) {
                    alert('Ricerca chiusa con successo!');
                    window.location.reload();
                    return;
                }

                alert('Errore: ' + (data.message || 'Operazione non riuscita.'));
            })
            .catch(function (error) {
                console.error(error);
                alert('Si è verificato un errore.');
            });
    }

    function reopenSurvey(prjValue, sidValue) {
        if (!confirm('Sei sicuro di voler riaprire questa ricerca?')) {
            return;
        }

        fetch(routes.reopenSurvey, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken
            },
            body: JSON.stringify({
                prj: prjValue,
                sid: sidValue
            })
        })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                if (data.success) {
                    alert('Ricerca riaperta con successo!');
                    window.location.reload();
                    return;
                }

                alert('Errore: ' + (data.message || 'Operazione non riuscita.'));
            })
            .catch(function (error) {
                console.error(error);
                alert('Si è verificato un errore.');
            });
    }

    function bindResetBloccate() {
        const button = document.getElementById('resetBloccateBtn');

        if (!button) {
            return;
        }

        button.addEventListener('click', function () {
            const confirmed = confirm('⚠️ ATTENZIONE: Questa operazione NON è reversibile! Sei sicuro di voler resettare le interviste bloccate?');

            if (!confirmed) {
                return;
            }

            fetch(routes.resetBloccate, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({
                    prj: prj,
                    sid: sid
                })
            })
                .then(function (response) {
                    return response.json();
                })
                .then(function (data) {
                    if (data.success) {
                        alert(data.resetCount + ' interviste sono state resettate e riabilitate.');
                        window.location.reload();
                        return;
                    }

                    alert('Errore: ' + (data.message || 'Operazione non riuscita.'));
                })
                .catch(function (error) {
                    console.error(error);
                    alert('Si è verificato un errore durante il reset.');
                });
        });
    }

    function bindRedirectionsModal() {
        const saveAllBtn = document.getElementById('redirectionsSaveAllBtn');
        const saveAllStatus = document.getElementById('redirectionsSaveAllStatus');
        // Contenitore stabile (presente sia nello stato vuoto che con la lista):
        // #redirectionsTableBody invece viene ricreato a ogni re-render dinamico
        // (aggiunta/eliminazione), quindi i listener vanno agganciati qui sopra.
        const listContainer = document.getElementById('redirectionsListContainer');

        if (!listContainer || !routes.updateRedirections) {
            return;
        }

        function showRowStatus(index, success, message) {
            const el = listContainer.querySelector('.fc-redirect-row-status[data-index="' + index + '"]');
            if (!el) {
                return;
            }

            el.textContent = success ? 'Salvato' : (message || 'Errore');
            el.classList.toggle('is-error', !success);
            el.classList.add('is-visible');

            setTimeout(function () {
                el.classList.remove('is-visible');
            }, 2500);
        }

        function showAllStatus(success, message) {
            if (!saveAllStatus) {
                return;
            }

            saveAllStatus.textContent = message || (success ? 'Tutte le modifiche sono state salvate.' : 'Errore durante il salvataggio.');
            saveAllStatus.classList.toggle('is-error', !success);
        }

        function sendUpdates(updates) {
            return fetch(routes.updateRedirections, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({
                    prj: prj,
                    sid: sid,
                    updates: updates
                })
            }).then(function (response) {
                return response.json();
            });
        }

        listContainer.addEventListener('click', function (event) {
            const deleteBtn = event.target.closest('.fc-redirect-delete-group');
            if (deleteBtn) {
                const parameterName = deleteBtn.getAttribute('data-parameter-name');
                const parameterValue = deleteBtn.getAttribute('data-parameter-value');
                const groupLabel = deleteBtn.getAttribute('data-group-label');

                if (!routes.deleteRedirectionsGroup) {
                    return;
                }

                if (!confirm('Eliminare tutte le redirection del panel "' + groupLabel + '"? L\'operazione non è reversibile.')) {
                    return;
                }

                fetch(routes.deleteRedirectionsGroup, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify({
                        prj: prj,
                        sid: sid,
                        parameter_name: parameterName,
                        parameter_value: parameterValue
                    })
                })
                    .then(function (response) {
                        return response.json();
                    })
                    .then(function (data) {
                        if (data.success) {
                            if (data.list_html !== undefined) {
                                listContainer.innerHTML = data.list_html;
                            }
                            return;
                        }

                        alert(data.message || 'Errore durante l\'eliminazione.');
                    })
                    .catch(function (error) {
                        console.error(error);
                        alert('Errore di rete durante l\'eliminazione.');
                    });

                return;
            }

            const btn = event.target.closest('.fc-redirect-save-row');
            if (!btn) {
                return;
            }

            const index = btn.getAttribute('data-index');
            const input = listContainer.querySelector('.fc-redirect-input[data-index="' + index + '"]');

            if (!input) {
                return;
            }

            const redirectTo = input.value.trim();
            if (redirectTo === '') {
                showRowStatus(index, false, 'Il link non può essere vuoto');
                return;
            }

            sendUpdates([{ index: parseInt(index, 10), redirect_to: redirectTo }])
                .then(function (data) {
                    showRowStatus(index, !!data.success, data.message);
                })
                .catch(function (error) {
                    console.error(error);
                    showRowStatus(index, false, 'Errore di rete');
                });
        });

        if (saveAllBtn) {
            saveAllBtn.addEventListener('click', function () {
                const updates = [];

                listContainer.querySelectorAll('.fc-redirect-input').forEach(function (input) {
                    const value = input.value.trim();
                    if (value !== '') {
                        updates.push({ index: parseInt(input.getAttribute('data-index'), 10), redirect_to: value });
                    }
                });

                if (!updates.length) {
                    showAllStatus(false, 'Nessun link da salvare.');
                    return;
                }

                sendUpdates(updates)
                    .then(function (data) {
                        showAllStatus(!!data.success, data.message);

                        if (data.success) {
                            updates.forEach(function (update) {
                                showRowStatus(update.index, true);
                            });
                        }
                    })
                    .catch(function (error) {
                        console.error(error);
                        showAllStatus(false, 'Errore di rete');
                    });
            });
        }
    }

    function bindPanelCostsModal() {
        const listContainer = document.getElementById('panelCostsListContainer');

        if (!listContainer || !routes.savePanelCost || !routes.deletePanelCost) {
            return;
        }

        function showRowStatus(panelName, success, message) {
            const el = listContainer.querySelector('.fc-redirect-row-status[data-panel-status="' + panelName + '"]');
            if (!el) {
                return;
            }

            el.textContent = success ? 'Salvato' : (message || 'Errore');
            el.classList.toggle('is-error', !success);
            el.classList.add('is-visible');

            setTimeout(function () {
                el.classList.remove('is-visible');
            }, 2500);
        }

        // Box "Costi totali" in header: aggiornato in tempo reale dopo ogni
        // salva/elimina, nessun reload pagina. Il tooltip Bootstrap legge il
        // title solo alla creazione dell'istanza: cambiare l'attributo da
        // solo non basta, va distrutto e ricreato (stesso principio di
        // [[feedback_tooltip_dispose_before_rewrite]]).
        function updateHeaderCosts(data) {
            // multicountry: costi per paese nella modale "Dettagli per paese"
            Object.keys(data.country_costs || {}).forEach(function (code) {
                document.querySelectorAll('[data-fco-cost="' + code + '"]').forEach(function (node) {
                    node.textContent = data.country_costs[code];
                });
            });

            if (data.header_total === undefined) {
                return;
            }

            const box = document.querySelector('.fc-header-costs');
            if (!box) {
                return;
            }

            const valEl = box.querySelector('.fc-header-costs-val');
            const keyEl = box.querySelector('.fc-header-mini-key');

            if (valEl) {
                valEl.textContent = '€ ' + data.header_total;
            }
            if (keyEl) {
                keyEl.textContent = 'Costi totali' + (data.header_has_unconfigured ? ' (parziale)' : '');
            }

            if (data.header_tooltip_html !== undefined) {
                const existingTooltip = bootstrap.Tooltip.getInstance(box);
                if (existingTooltip) {
                    existingTooltip.dispose();
                }
                box.setAttribute('title', data.header_tooltip_html);
                new bootstrap.Tooltip(box);
            }
        }

        // Mutua esclusivita' CPI/Costo totale: appena uno dei due campi ha un
        // valore, l'altro si disabilita (si riabilita svuotando il campo).
        listContainer.addEventListener('input', function (event) {
            const cpiInput = event.target.closest('.fc-cost-input-cpi');
            const totaleInput = event.target.closest('.fc-cost-input-totale');

            if (cpiInput) {
                const card = cpiInput.closest('.fc-cost-card');
                const sibling = card ? card.querySelector('.fc-cost-input-totale') : null;
                if (sibling) {
                    sibling.disabled = cpiInput.value.trim() !== '';
                }
            } else if (totaleInput) {
                const card = totaleInput.closest('.fc-cost-card');
                const sibling = card ? card.querySelector('.fc-cost-input-cpi') : null;
                if (sibling) {
                    sibling.disabled = totaleInput.value.trim() !== '';
                }
            }
        });

        listContainer.addEventListener('click', function (event) {
            const deleteBtn = event.target.closest('.fc-cost-delete-row');
            if (deleteBtn) {
                const panelName = deleteBtn.getAttribute('data-panel');

                if (!confirm('Eliminare il costo salvato per "' + panelName + '"?')) {
                    return;
                }

                fetch(routes.deletePanelCost, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify({ prj: prj, sid: sid, panel_name: panelName })
                })
                    .then(function (response) { return response.json(); })
                    .then(function (data) {
                        if (data.success && data.list_html !== undefined) {
                            listContainer.innerHTML = data.list_html;
                            updateHeaderCosts(data);
                            return;
                        }
                        alert(data.message || 'Errore durante l\'eliminazione.');
                    })
                    .catch(function (error) {
                        console.error(error);
                        alert('Errore di rete durante l\'eliminazione.');
                    });

                return;
            }

            const saveBtn = event.target.closest('.fc-cost-save-row');
            if (!saveBtn) {
                return;
            }

            const panelName = saveBtn.getAttribute('data-panel');
            const card = saveBtn.closest('.fc-cost-card');
            if (!card) {
                return;
            }

            const cpiValue = card.querySelector('.fc-cost-input-cpi').value.trim();
            const totaleValue = card.querySelector('.fc-cost-input-totale').value.trim();
            const referente = card.querySelector('.fc-cost-input-referente').value.trim();
            const note = card.querySelector('.fc-cost-input-note').value.trim();

            if (cpiValue !== '' && totaleValue !== '') {
                showRowStatus(panelName, false, 'Inserisci solo CPI oppure Costo totale');
                return;
            }

            if (cpiValue === '' && totaleValue === '') {
                showRowStatus(panelName, false, 'Inserisci almeno un valore');
                return;
            }

            fetch(routes.savePanelCost, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({
                    prj: prj,
                    sid: sid,
                    panel_name: panelName,
                    cpi: cpiValue !== '' ? cpiValue : null,
                    costo_totale: totaleValue !== '' ? totaleValue : null,
                    referente: referente,
                    note: note
                })
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.success && data.list_html !== undefined) {
                        listContainer.innerHTML = data.list_html;
                        updateHeaderCosts(data);
                        return;
                    }
                    showRowStatus(panelName, !!data.success, data.message);
                })
                .catch(function (error) {
                    console.error(error);
                    showRowStatus(panelName, false, 'Errore di rete');
                });
        });
    }

    function bindRedirectImport() {
        const analyzeBtn = document.getElementById('redirectImportAnalyzeBtn');
        const textarea = document.getElementById('redirectImportTextarea');
        const reviewWrap = document.getElementById('redirectImportReviewWrap');
        const reviewBody = document.getElementById('redirectImportReviewBody');
        const confirmBtn = document.getElementById('redirectImportConfirmBtn');
        const statusEl = document.getElementById('redirectImportStatus');
        const panelNamesMap = config.panelNamesMap || {};

        if (!analyzeBtn || !textarea || !reviewBody) {
            return;
        }

        const exitOptions = [
            { value: '', label: '-- scegli --' },
            { value: '3', label: 'Completa' },
            { value: '4', label: 'Non in target' },
            { value: '5', label: 'Quotafull' },
            { value: '7', label: 'Stop Int' },
            { value: '10', label: 'Bad Quality' }
        ];

        function buildExitSelect(selectedValue) {
            const select = document.createElement('select');
            select.className = 'form-select form-select-sm fc-redirect-import-exit';

            exitOptions.forEach(function (opt) {
                const optionEl = document.createElement('option');
                optionEl.value = opt.value;
                optionEl.textContent = opt.label;
                if (selectedValue !== null && String(selectedValue) === opt.value) {
                    optionEl.selected = true;
                }
                select.appendChild(optionEl);
            });

            return select;
        }

        // Il campo "codice personalizzato" accetta sia un semplice codice panel
        // (es. "12" -> parameter_name "pan", parameter_value "12") sia una
        // coppia parametro=valore esplicita (es. "db=1" -> parameter_name
        // "db", parameter_value "1"), per redirection non legate al panel.
        function parsePanelCustomValue(raw) {
            const trimmed = String(raw || '').trim();
            const eqIndex = trimmed.indexOf('=');

            if (eqIndex > 0) {
                return {
                    name: trimmed.slice(0, eqIndex).trim().toLowerCase(),
                    value: trimmed.slice(eqIndex + 1).trim()
                };
            }

            return { name: 'pan', value: trimmed };
        }

        function getDefaultPanelValue() {
            const customInput = document.getElementById('redirectImportPanelCustom');
            const customValue = customInput ? customInput.value.trim() : '';
            if (customValue !== '') {
                return parsePanelCustomValue(customValue);
            }

            const globalSelect = document.getElementById('redirectImportPanelSelect');
            return { name: 'pan', value: globalSelect ? globalSelect.value : '' };
        }

        function buildPanelSelect(defaultSpec) {
            const select = document.createElement('select');
            select.className = 'form-select form-select-sm fc-redirect-import-panel';

            const emptyOpt = document.createElement('option');
            emptyOpt.value = '';
            emptyOpt.textContent = '-- panel --';
            emptyOpt.setAttribute('data-parameter-name', 'pan');
            select.appendChild(emptyOpt);

            let hasMatch = false;

            Object.keys(panelNamesMap).forEach(function (code) {
                const optionEl = document.createElement('option');
                optionEl.value = code;
                optionEl.textContent = panelNamesMap[code];
                optionEl.setAttribute('data-parameter-name', 'pan');
                if (defaultSpec.name === 'pan' && defaultSpec.value && String(defaultSpec.value) === String(code)) {
                    optionEl.selected = true;
                    hasMatch = true;
                }
                select.appendChild(optionEl);
            });

            // Codice personalizzato: panel non in elenco (es. "12") oppure una
            // coppia parametro=valore diversa da "pan" (es. "db=1").
            if (defaultSpec.value && !hasMatch) {
                const customOpt = document.createElement('option');
                customOpt.value = defaultSpec.value;
                customOpt.setAttribute('data-parameter-name', defaultSpec.name);
                customOpt.textContent = defaultSpec.name === 'pan'
                    ? ('Codice #' + defaultSpec.value)
                    : (defaultSpec.name + ' = ' + defaultSpec.value);
                customOpt.selected = true;
                select.appendChild(customOpt);
            }

            return select;
        }

        function clearStatus() {
            statusEl.textContent = '';
            statusEl.classList.remove('is-error');
        }

        function setStatus(success, message) {
            statusEl.textContent = message || '';
            statusEl.classList.toggle('is-error', !success);
        }

        analyzeBtn.addEventListener('click', function () {
            const text = textarea.value.trim();

            if (!text || !routes.parseRedirections) {
                return;
            }

            fetch(routes.parseRedirections, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({ text: text })
            })
                .then(function (response) {
                    return response.json();
                })
                .then(function (data) {
                    if (!data.success) {
                        alert(data.message || 'Nessuna redirection riconosciuta in questo testo.');
                        return;
                    }

                    reviewBody.innerHTML = '';

                    data.candidates.forEach(function (candidate) {
                        const card = document.createElement('div');
                        card.className = 'fc-redirect-import-row';
                        if (candidate.needs_review) {
                            card.classList.add('fc-redirect-import-needs-review-row');
                        }

                        const head = document.createElement('div');
                        head.className = 'fc-redirect-import-row-head';

                        const checkLabel = document.createElement('label');
                        checkLabel.className = 'fc-redirect-import-check';
                        const checkbox = document.createElement('input');
                        checkbox.type = 'checkbox';
                        checkbox.className = 'form-check-input fc-redirect-import-include';
                        checkbox.checked = true;
                        const labelText = document.createElement('span');
                        labelText.className = 'fc-redirect-import-raw-label';
                        labelText.textContent = candidate.raw_label;
                        checkLabel.appendChild(checkbox);
                        checkLabel.appendChild(labelText);

                        if (candidate.needs_review) {
                            const badge = document.createElement('span');
                            badge.className = 'fc-redirect-import-review-badge';
                            badge.textContent = 'da rivedere';
                            checkLabel.appendChild(badge);
                        }

                        const controls = document.createElement('div');
                        controls.className = 'fc-redirect-import-row-controls';
                        controls.appendChild(buildExitSelect(candidate.exit_code));
                        controls.appendChild(buildPanelSelect(getDefaultPanelValue()));

                        head.appendChild(checkLabel);
                        head.appendChild(controls);

                        const linkWrap = document.createElement('div');
                        linkWrap.className = 'fc-redirect-import-row-link';
                        const linkInput = document.createElement('input');
                        linkInput.type = 'text';
                        linkInput.className = 'form-control fc-redirect-import-link';
                        linkInput.value = candidate.redirect_to;
                        linkInput.spellcheck = false;
                        linkWrap.appendChild(linkInput);

                        card.appendChild(head);
                        card.appendChild(linkWrap);
                        reviewBody.appendChild(card);
                    });

                    reviewWrap.style.display = '';
                    clearStatus();
                })
                .catch(function (error) {
                    console.error(error);
                    alert('Errore durante l\'analisi del testo.');
                });
        });

        if (confirmBtn) {
            confirmBtn.addEventListener('click', function () {
                const entries = [];
                let hasError = false;

                reviewBody.querySelectorAll('.fc-redirect-import-row').forEach(function (row) {
                    row.classList.remove('fc-redirect-import-row-error');

                    const include = row.querySelector('.fc-redirect-import-include');
                    if (!include || !include.checked) {
                        return;
                    }

                    const exitSelect = row.querySelector('.fc-redirect-import-exit');
                    const panelSelect = row.querySelector('.fc-redirect-import-panel');
                    const linkInput = row.querySelector('.fc-redirect-import-link');

                    if (!exitSelect.value || !panelSelect.value || !linkInput.value.trim()) {
                        row.classList.add('fc-redirect-import-row-error');
                        hasError = true;
                        return;
                    }

                    const selectedPanelOption = panelSelect.selectedOptions[0];
                    const parameterName = selectedPanelOption ? (selectedPanelOption.getAttribute('data-parameter-name') || 'pan') : 'pan';

                    entries.push({
                        parameter_name: parameterName,
                        parameter_value: panelSelect.value,
                        exit_code: parseInt(exitSelect.value, 10),
                        redirect_to: linkInput.value.trim()
                    });
                });

                if (hasError) {
                    setStatus(false, 'Completa esito, panel e link per tutte le righe selezionate (evidenziate in rosso).');
                    return;
                }

                if (!entries.length) {
                    setStatus(false, 'Seleziona almeno una riga da aggiungere.');
                    return;
                }

                fetch(routes.addRedirections, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify({ prj: prj, sid: sid, entries: entries })
                })
                    .then(function (response) {
                        return response.json();
                    })
                    .then(function (data) {
                        if (data.success) {
                            const listContainer = document.getElementById('redirectionsListContainer');
                            if (listContainer && data.list_html !== undefined) {
                                listContainer.innerHTML = data.list_html;
                            }

                            reviewWrap.style.display = 'none';
                            reviewBody.innerHTML = '';
                            textarea.value = '';
                            setStatus(true, (data.added || entries.length) + ' redirection aggiunte con successo.');
                            return;
                        }

                        setStatus(false, data.message || 'Errore durante il salvataggio.');
                    })
                    .catch(function (error) {
                        console.error(error);
                        setStatus(false, 'Errore di rete.');
                    });
            });
        }
    }

    function bindQuotaDemographicConfirm() {
        const list = document.getElementById('quotaFattibilitaModalList');
        const confirmAllBtn = document.getElementById('quotaConfirmAllBtn');
        const confirmAllBar = document.querySelector('.fc-quote-confirm-all-bar');

        if (!list) {
            return;
        }

        // Applica alla pagina il risultato gia' ricalcolato dal server (righe
        // della modale + totale "Stima aggiuntive"/"Max raggiungibile"), senza
        // ricaricare la pagina.
        function applyFattibilitaResponse(data) {
            list.innerHTML = data.rows_html;
            [].slice.call(list.querySelectorAll('[data-bs-toggle="tooltip"]')).forEach(function (el) {
                return new bootstrap.Tooltip(el);
            });

            const stimaEl = document.getElementById('fcStimaAggiuntiveValue');
            const maxEl = document.getElementById('fcMaxRaggiungibileValue');
            const infoEl = document.getElementById('fcStimaQuotaVincolanteInfo');

            if (stimaEl) {
                stimaEl.textContent = '+' + data.stima_aggiuntive;
            }

            if (maxEl) {
                maxEl.textContent = data.max_raggiungibile;
            }

            const raccolteBarEl = document.getElementById('fcStimaProgressRaccolte');
            const aggiuntiveBarEl = document.getElementById('fcStimaProgressAggiuntive');

            if (raccolteBarEl && data.max_raggiungibile > 0) {
                const raccolte = data.max_raggiungibile - data.stima_aggiuntive;
                const raccoltePct = Math.min(100, Math.round((raccolte / data.max_raggiungibile) * 100));
                raccolteBarEl.style.width = raccoltePct + '%';

                if (aggiuntiveBarEl) {
                    aggiuntiveBarEl.style.width = Math.max(0, 100 - raccoltePct) + '%';
                    aggiuntiveBarEl.style.left = raccoltePct + '%';
                }
            }

            if (infoEl) {
                if (data.quota_vincolante) {
                    infoEl.setAttribute('title', data.quota_vincolante);
                    infoEl.classList.remove('d-none');
                    const existingTooltip = bootstrap.Tooltip.getInstance(infoEl);
                    if (existingTooltip) {
                        existingTooltip.dispose();
                    }
                    new bootstrap.Tooltip(infoEl);
                } else {
                    infoEl.classList.add('d-none');
                }
            }

            if (confirmAllBar) {
                confirmAllBar.classList.toggle('d-none', !data.ha_suggerimenti_in_attesa);
            }
        }

        list.addEventListener('click', function (event) {
            const confirmBtn = event.target.closest('.fc-quote-demo-btn.is-confirm');
            const rejectBtn = event.target.closest('.fc-quote-demo-btn.is-reject');
            const btn = confirmBtn || rejectBtn;

            if (!btn) {
                return;
            }

            const suggestWrap = btn.closest('.fc-quote-demo-suggest');
            const quotaName = suggestWrap ? suggestWrap.getAttribute('data-quota-name') : null;

            if (!quotaName) {
                return;
            }

            btn.disabled = true;

            const payload = { prj: prj, sid: sid, quota_name: quotaName };
            let url = routes.rejectQuotaDemographic;

            if (confirmBtn) {
                url = routes.confirmQuotaDemographic;
                payload.tipo = suggestWrap.getAttribute('data-quota-tipo');
                payload.filtro = JSON.parse(suggestWrap.getAttribute('data-quota-filtro') || '{}');
            }

            fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify(payload)
            })
                .then(function (response) {
                    return response.json();
                })
                .then(function (data) {
                    if (data.success) {
                        applyFattibilitaResponse(data);
                        return;
                    }

                    btn.disabled = false;
                    alert(data.message || 'Errore durante il salvataggio.');
                })
                .catch(function (error) {
                    console.error(error);
                    btn.disabled = false;
                    alert('Si è verificato un errore di rete.');
                });
        });

        if (confirmAllBtn) {
            confirmAllBtn.addEventListener('click', function () {
                confirmAllBtn.disabled = true;
                confirmAllBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';

                fetch(routes.confirmAllQuotaDemographic, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify({ prj: prj, sid: sid })
                })
                    .then(function (response) {
                        return response.json();
                    })
                    .then(function (data) {
                        confirmAllBtn.disabled = false;
                        confirmAllBtn.innerHTML = '<i class="fas fa-check-double me-1"></i>Conferma tutte';

                        if (data.success) {
                            applyFattibilitaResponse(data);
                            return;
                        }

                        alert(data.message || 'Errore durante il salvataggio.');
                    })
                    .catch(function (error) {
                        console.error(error);
                        confirmAllBtn.disabled = false;
                        confirmAllBtn.innerHTML = '<i class="fas fa-check-double me-1"></i>Conferma tutte';
                        alert('Si è verificato un errore di rete.');
                    });
            });
        }
    }

    function bindQuotaTargetsModal() {
        const tableBody = document.getElementById('quotaTargetsTableBody');
        const totalInput = document.getElementById('quotaTotalInterviewsInput');
        const totalSaveBtn = document.getElementById('quotaTotalSaveBtn');
        const totalStatus = document.getElementById('quotaTotalStatus');
        const addBtn = document.getElementById('quotaAddConfirmBtn');
        const addStatus = document.getElementById('quotaAddStatus');
        const publishBtn = document.getElementById('quotaPublishBtn');
        const publishStatus = document.getElementById('quotaPublishStatus');
        const questionSelect = document.getElementById('quotaAddQuestionSelect');
        const optionsWrap = document.getElementById('quotaAddOptionsWrap');
        const optionsList = document.getElementById('quotaAddOptionsList');
        const questionMap = config.questionMap || {};

        if (!routes.addQuotaTarget) {
            return;
        }

        function populateQuestionSelect() {
            if (!questionSelect) {
                return;
            }

            Object.keys(questionMap).forEach(function (questionId) {
                const question = questionMap[questionId];
                const options = question && question.options;

                if (!options || !options.length) {
                    return;
                }

                const opt = document.createElement('option');
                opt.value = questionId;
                opt.textContent = (question.code ? question.code + ' - ' : '') + (question.text || '').substring(0, 80);
                questionSelect.appendChild(opt);
            });
        }

        function renderOptionsForQuestion(questionId) {
            if (!optionsList || !optionsWrap) {
                return;
            }

            optionsList.innerHTML = '';

            const question = questionMap[questionId];
            const options = question && question.options;

            if (!questionId || !options || !options.length) {
                optionsWrap.style.display = 'none';
                return;
            }

            options.forEach(function (label, idx) {
                const wrap = document.createElement('div');
                wrap.className = 'form-check fc-qedit-option-check';

                const input = document.createElement('input');
                input.type = 'checkbox';
                input.className = 'form-check-input';
                input.value = idx;
                input.id = 'quotaAddOption_' + idx;

                const labelEl = document.createElement('label');
                labelEl.className = 'form-check-label';
                labelEl.setAttribute('for', input.id);
                labelEl.textContent = label;

                wrap.appendChild(input);
                wrap.appendChild(labelEl);
                optionsList.appendChild(wrap);
            });

            optionsWrap.style.display = '';
        }

        populateQuestionSelect();

        const nameInput = document.getElementById('quotaAddName');
        const descInput = document.getElementById('quotaAddDescription');
        const parameterNameInput = document.getElementById('quotaAddParameterName');
        const parameterValueInput = document.getElementById('quotaAddParameterValue');

        function slugify(text) {
            return (text || '')
                .toString()
                .toLowerCase()
                .normalize('NFD').replace(/[̀-ͯ]/g, '')
                .replace(/[^a-z0-9]+/g, '_')
                .replace(/^_+|_+$/g, '')
                .substring(0, 24);
        }

        function suggestFromQuestion() {
            if (!questionSelect || !nameInput || !descInput) {
                return;
            }

            const question = questionMap[questionSelect.value];
            if (!question) {
                return;
            }

            const selectedIdx = optionsList
                ? [].slice.call(optionsList.querySelectorAll('input[type="checkbox"]:checked')).map(function (el) { return parseInt(el.value, 10); })
                : [];

            const codeSlug = slugify(question.code || question.text || ('q' + questionSelect.value));
            let name = codeSlug;
            let description = (question.text || '').substring(0, 70);

            if (selectedIdx.length === 1) {
                const label = (question.options || [])[selectedIdx[0]] || '';
                name = codeSlug + (label ? '_' + slugify(label) : '');
                description = label || description;
            } else if (selectedIdx.length > 1) {
                name = codeSlug + '_' + selectedIdx.join('_');
                description = selectedIdx
                    .map(function (idx) { return (question.options || [])[idx]; })
                    .filter(Boolean)
                    .join(' + ') || description;
            }

            if (!nameInput.dataset.dirty) {
                nameInput.value = name;
            }
            if (!descInput.dataset.dirty) {
                descInput.value = description;
            }
        }

        function suggestFromParameter() {
            if (!nameInput || !descInput || !parameterNameInput || !parameterValueInput) {
                return;
            }

            const paramName = parameterNameInput.value.trim();
            const paramValue = parameterValueInput.value.trim();

            if (!paramName && !paramValue) {
                return;
            }

            const name = slugify(paramName) + (paramValue ? '_' + slugify(paramValue) : '');
            const description = (paramName && paramValue) ? (paramName + ' = ' + paramValue) : (paramName || paramValue);

            if (!nameInput.dataset.dirty) {
                nameInput.value = name;
            }
            if (!descInput.dataset.dirty) {
                descInput.value = description;
            }
        }

        if (nameInput) {
            nameInput.addEventListener('input', function () { nameInput.dataset.dirty = '1'; });
        }
        if (descInput) {
            descInput.addEventListener('input', function () { descInput.dataset.dirty = '1'; });
        }

        if (questionSelect) {
            questionSelect.addEventListener('change', function () {
                renderOptionsForQuestion(questionSelect.value);
                suggestFromQuestion();
            });
        }

        if (optionsList) {
            optionsList.addEventListener('change', function (event) {
                if (event.target && event.target.type === 'checkbox') {
                    suggestFromQuestion();
                }
            });
        }

        if (parameterNameInput) {
            parameterNameInput.addEventListener('input', suggestFromParameter);
        }
        if (parameterValueInput) {
            parameterValueInput.addEventListener('input', suggestFromParameter);
        }

        const addToggleBtn = document.getElementById('quotaAddToggleBtn');
        const addFormWrap = document.getElementById('quotaAddFormWrap');
        const addCancelBtn = document.getElementById('quotaAddCancelBtn');
        const modeQuestionBtn = document.getElementById('quotaModeQuestionBtn');
        const modeParameterBtn = document.getElementById('quotaModeParameterBtn');
        const questionFields = document.getElementById('quotaAddQuestionFields');
        const parameterFields = document.getElementById('quotaAddParameterFields');

        function closeAddForm() {
            if (addFormWrap) {
                addFormWrap.style.display = 'none';
                addFormWrap.querySelectorAll('input[type="text"], input[type="number"]').forEach(function (input) {
                    input.value = '';
                    delete input.dataset.dirty;
                });
                if (questionSelect) {
                    questionSelect.value = '';
                }
                if (optionsWrap) {
                    optionsWrap.style.display = 'none';
                }
            }
            if (addToggleBtn) {
                addToggleBtn.style.display = '';
            }
            if (addStatus) {
                addStatus.textContent = '';
                addStatus.classList.remove('is-error');
            }
        }

        if (addToggleBtn && addFormWrap) {
            addToggleBtn.addEventListener('click', function () {
                addFormWrap.style.display = '';
                addToggleBtn.style.display = 'none';
            });
        }

        if (addCancelBtn) {
            addCancelBtn.addEventListener('click', closeAddForm);
        }

        function setQuotaMode(mode) {
            const isQuestion = mode === 'question';

            if (modeQuestionBtn) {
                modeQuestionBtn.classList.toggle('is-active', isQuestion);
            }
            if (modeParameterBtn) {
                modeParameterBtn.classList.toggle('is-active', !isQuestion);
            }
            if (questionFields) {
                questionFields.style.display = isQuestion ? '' : 'none';
            }
            if (parameterFields) {
                parameterFields.style.display = isQuestion ? 'none' : '';
            }
            if (optionsWrap && !isQuestion) {
                optionsWrap.style.display = 'none';
            } else if (optionsWrap && isQuestion && questionSelect && questionSelect.value) {
                optionsWrap.style.display = '';
            }
        }

        if (modeQuestionBtn) {
            modeQuestionBtn.addEventListener('click', function () { setQuotaMode('question'); });
        }
        if (modeParameterBtn) {
            modeParameterBtn.addEventListener('click', function () { setQuotaMode('parameter'); });
        }

        function showRowStatus(container, index, success, message) {
            const el = container.querySelector('.fc-redirect-row-status[data-index="' + index + '"]');
            if (!el) {
                return;
            }

            el.textContent = success ? 'Salvato' : (message || 'Errore');
            el.classList.toggle('is-error', !success);
            el.classList.add('is-visible');

            setTimeout(function () {
                el.classList.remove('is-visible');
            }, 2500);
        }

        function postJson(url, payload) {
            return fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify(payload)
            }).then(function (response) {
                return response.json();
            });
        }

        if (totalSaveBtn && totalInput) {
            totalSaveBtn.addEventListener('click', function () {
                const value = totalInput.value;

                if (value === '' || isNaN(parseInt(value, 10))) {
                    totalStatus.textContent = 'Valore non valido';
                    totalStatus.classList.add('is-error', 'is-visible');
                    return;
                }

                postJson(routes.updateQuotaTotalInterviews, { prj: prj, sid: sid, value: parseInt(value, 10) })
                    .then(function (data) {
                        totalStatus.textContent = data.success ? 'Salvato' : (data.message || 'Errore');
                        totalStatus.classList.toggle('is-error', !data.success);
                        totalStatus.classList.add('is-visible');
                        setTimeout(function () { totalStatus.classList.remove('is-visible'); }, 2500);
                    })
                    .catch(function (error) {
                        console.error(error);
                        totalStatus.textContent = 'Errore di rete';
                        totalStatus.classList.add('is-error', 'is-visible');
                    });
            });
        }

        function showQuotaFeedback(message, isError) {
            const feedback = document.getElementById('quotaRowFeedback');
            if (!feedback) {
                return;
            }

            feedback.textContent = message;
            feedback.classList.toggle('is-error', !!isError);

            setTimeout(function () {
                if (feedback.textContent === message) {
                    feedback.textContent = '';
                    feedback.classList.remove('is-error');
                }
            }, 3000);
        }

        function computeMaxQuotaGroupSum() {
            if (!tableBody) {
                return 0;
            }

            const groups = {};

            tableBody.querySelectorAll('.fc-qedit-row').forEach(function (row) {
                const questionId = row.getAttribute('data-question-id');
                const parameterName = row.getAttribute('data-parameter-name');
                const valueInput = row.querySelector('.fc-qedit-value');
                const value = valueInput ? (parseInt(valueInput.value, 10) || 0) : 0;

                let key = null;
                if (questionId && questionId !== 'null' && questionId !== '') {
                    key = 'q_' + questionId;
                } else if (parameterName && parameterName !== 'null' && parameterName !== '') {
                    key = 'p_' + parameterName;
                }

                if (!key) {
                    return;
                }

                groups[key] = (groups[key] || 0) + value;
            });

            let max = 0;
            Object.keys(groups).forEach(function (key) {
                if (groups[key] > max) {
                    max = groups[key];
                }
            });

            return max;
        }

        function validateQuotaTotal() {
            if (!totalInput) {
                return;
            }

            const alertBox = document.getElementById('quotaTotalAlert');
            const alertText = document.getElementById('quotaTotalAlertText');
            const maxGroupSum = computeMaxQuotaGroupSum();
            const totalValue = parseInt(totalInput.value, 10) || 0;

            if (maxGroupSum > 0 && totalValue < maxGroupSum) {
                totalInput.classList.add('is-invalid-quota');
                if (alertBox && alertText) {
                    alertText.textContent = 'Interviste totali (' + totalValue + ') inferiore alla somma delle quote collegate alla stessa domanda/parametro (' + maxGroupSum + '). Aumenta il totale o riduci quelle quote.';
                    alertBox.style.display = '';
                }
            } else {
                totalInput.classList.remove('is-invalid-quota');
                if (alertBox) {
                    alertBox.style.display = 'none';
                }
            }
        }

        if (totalInput) {
            totalInput.addEventListener('input', validateQuotaTotal);
        }

        if (tableBody) {
            tableBody.addEventListener('input', function (event) {
                if (event.target && event.target.classList.contains('fc-qedit-value')) {
                    validateQuotaTotal();
                }
            });
        }

        validateQuotaTotal();

        function updateQuotaCountBadge() {
            const badge = document.getElementById('quotaCountBadge');
            if (!badge || !tableBody) {
                return;
            }

            const count = tableBody.querySelectorAll('.fc-qedit-row').length;
            badge.innerHTML = '<i class="fa-solid fa-layer-group me-1"></i>' + count + (count === 1 ? ' quota configurata' : ' quote configurate');
        }

        function buildQuotaTypePill(target) {
            const pill = document.createElement('span');
            pill.className = 'fc-qedit-type-pill';

            if (target.parameter_name) {
                pill.classList.add('is-parameter');
                pill.textContent = target.parameter_name + ' = ' + target.parameter_value;
            } else if (target.question_id) {
                pill.classList.add('is-question');
                pill.textContent = 'Domanda #' + target.question_id + ' · [' + (target.option_id || []).join(', ') + ']';
            }

            return pill;
        }

        function appendQuotaRow(target) {
            if (!tableBody) {
                return;
            }

            const emptyRow = document.getElementById('quotaTargetsEmptyRow');
            if (emptyRow) {
                emptyRow.remove();
            }

            const tr = document.createElement('tr');
            tr.className = 'fc-qedit-row';
            tr.setAttribute('data-quota-index', target.index);
            tr.setAttribute('data-question-id', target.question_id || '');
            tr.setAttribute('data-parameter-name', target.parameter_name || '');

            const tdName = document.createElement('td');
            const nameWrap = document.createElement('div');
            nameWrap.className = 'quota-name-wrap';
            const nameSpan = document.createElement('span');
            nameSpan.className = 'quota-name';
            nameSpan.textContent = target.name;
            const descInput = document.createElement('input');
            descInput.type = 'text';
            descInput.className = 'form-control form-control-sm fc-qedit-description';
            descInput.setAttribute('data-index', target.index);
            descInput.value = target.description || '';
            descInput.placeholder = 'Descrizione';
            nameWrap.appendChild(nameSpan);
            nameWrap.appendChild(descInput);
            tdName.appendChild(nameWrap);

            const tdType = document.createElement('td');
            tdType.appendChild(buildQuotaTypePill(target));

            const tdValue = document.createElement('td');
            const valueInput = document.createElement('input');
            valueInput.type = 'number';
            valueInput.min = '0';
            valueInput.className = 'form-control form-control-sm fc-qedit-value';
            valueInput.setAttribute('data-index', target.index);
            valueInput.value = target.value;
            tdValue.appendChild(valueInput);

            const tdActions = document.createElement('td');
            tdActions.className = 'text-end';
            const actionsWrap = document.createElement('div');
            actionsWrap.className = 'fc-qedit-row-actions';

            const saveRowBtn = document.createElement('button');
            saveRowBtn.type = 'button';
            saveRowBtn.className = 'btn btn-outline-primary btn-sm fc-qedit-save-row';
            saveRowBtn.setAttribute('data-index', target.index);
            saveRowBtn.title = 'Salva questa quota';
            saveRowBtn.innerHTML = '<i class="fa-solid fa-floppy-disk"></i>';

            const deleteRowBtn = document.createElement('button');
            deleteRowBtn.type = 'button';
            deleteRowBtn.className = 'btn btn-outline-danger btn-sm fc-qedit-delete-row';
            deleteRowBtn.setAttribute('data-index', target.index);
            deleteRowBtn.setAttribute('data-quota-name', target.name);
            deleteRowBtn.title = 'Elimina questa quota';
            deleteRowBtn.innerHTML = '<i class="fa-solid fa-trash"></i>';

            actionsWrap.appendChild(saveRowBtn);
            actionsWrap.appendChild(deleteRowBtn);
            tdActions.appendChild(actionsWrap);

            const statusSpan = document.createElement('span');
            statusSpan.className = 'fc-redirect-row-status';
            statusSpan.setAttribute('data-index', target.index);
            tdActions.appendChild(statusSpan);

            tr.appendChild(tdName);
            tr.appendChild(tdType);
            tr.appendChild(tdValue);
            tr.appendChild(tdActions);

            tableBody.appendChild(tr);
            updateQuotaCountBadge();
            validateQuotaTotal();
        }

        function removeQuotaRow(index) {
            if (!tableBody) {
                return;
            }

            const row = tableBody.querySelector('.fc-qedit-row[data-quota-index="' + index + '"]');
            if (row) {
                row.remove();
            }

            if (!tableBody.querySelector('.fc-qedit-row')) {
                const emptyRow = document.createElement('tr');
                emptyRow.id = 'quotaTargetsEmptyRow';
                emptyRow.innerHTML = '<td colspan="4">'
                    + '<div class="fc-empty-inline">'
                    + '<div class="fc-empty-icon sm"><i class="fas fa-chart-line"></i></div>'
                    + '<div>'
                    + '<div class="fc-empty-title sm">Nessuna quota impostata</div>'
                    + '<div class="fc-empty-subtitle sm">Il file config.json di questa ricerca non contiene quote in quota.targets.</div>'
                    + '</div></div></td>';
                tableBody.appendChild(emptyRow);
            }

            updateQuotaCountBadge();
            validateQuotaTotal();
        }

        if (tableBody) {
            tableBody.addEventListener('click', function (event) {
                const saveBtn = event.target.closest('.fc-qedit-save-row');
                if (saveBtn) {
                    const index = saveBtn.getAttribute('data-index');
                    const card = tableBody.querySelector('.fc-qedit-row[data-quota-index="' + index + '"]');
                    if (!card) {
                        return;
                    }

                    const description = card.querySelector('.fc-qedit-description').value.trim();
                    const value = card.querySelector('.fc-qedit-value').value;

                    postJson(routes.updateQuotaTarget, {
                        prj: prj,
                        sid: sid,
                        index: parseInt(index, 10),
                        entry: { description: description, value: value }
                    })
                        .then(function (data) {
                            showRowStatus(tableBody, index, !!data.success, data.message);
                        })
                        .catch(function (error) {
                            console.error(error);
                            showRowStatus(tableBody, index, false, 'Errore di rete');
                        });

                    return;
                }

                const deleteBtn = event.target.closest('.fc-qedit-delete-row');
                if (deleteBtn) {
                    const index = deleteBtn.getAttribute('data-index');
                    const quotaName = deleteBtn.getAttribute('data-quota-name');

                    if (!confirm('Eliminare la quota "' + quotaName + '"? L\'operazione non è reversibile.')) {
                        return;
                    }

                    postJson(routes.deleteQuotaTarget, { prj: prj, sid: sid, index: parseInt(index, 10) })
                        .then(function (data) {
                            if (data.success) {
                                removeQuotaRow(index);
                                showQuotaFeedback('Quota "' + quotaName + '" eliminata.', false);
                                return;
                            }

                            alert(data.message || 'Errore durante l\'eliminazione.');
                        })
                        .catch(function (error) {
                            console.error(error);
                            alert('Errore di rete durante l\'eliminazione.');
                        });
                }
            });
        }

        if (addBtn) {
            addBtn.addEventListener('click', function () {
                const selectedOptions = optionsList
                    ? [].slice.call(optionsList.querySelectorAll('input[type="checkbox"]:checked')).map(function (el) { return el.value; })
                    : [];

                const entry = {
                    name: document.getElementById('quotaAddName').value.trim(),
                    description: document.getElementById('quotaAddDescription').value.trim(),
                    value: document.getElementById('quotaAddValue').value,
                    question_id: questionSelect ? questionSelect.value : '',
                    option_id: selectedOptions,
                    parameter_name: document.getElementById('quotaAddParameterName').value.trim(),
                    parameter_value: document.getElementById('quotaAddParameterValue').value.trim()
                };

                postJson(routes.addQuotaTarget, { prj: prj, sid: sid, entry: entry })
                    .then(function (data) {
                        if (data.success && data.target) {
                            appendQuotaRow(data.target);
                            closeAddForm();
                            setQuotaMode('question');
                            showQuotaFeedback('Quota "' + data.target.name + '" aggiunta.', false);
                            return;
                        }

                        addStatus.textContent = data.message || 'Errore durante l\'aggiunta.';
                        addStatus.classList.add('is-error');
                    })
                    .catch(function (error) {
                        console.error(error);
                        addStatus.textContent = 'Errore di rete';
                        addStatus.classList.add('is-error');
                    });
            });
        }

        if (publishBtn) {
            publishBtn.addEventListener('click', function () {
                if (!confirm('Pubblicare il config.json corrente su Primis? Questo tenta di aggiornare le quote reali della ricerca.')) {
                    return;
                }

                publishBtn.disabled = true;
                publishStatus.textContent = 'Pubblicazione in corso...';
                publishStatus.classList.remove('is-error');

                postJson(routes.publishQuotaConfig, { prj: prj, sid: sid })
                    .then(function (data) {
                        publishStatus.textContent = data.message || (data.success ? 'Pubblicato.' : 'Errore durante la pubblicazione.');
                        publishStatus.classList.toggle('is-error', !data.success);
                    })
                    .catch(function (error) {
                        console.error(error);
                        publishStatus.textContent = 'Errore di rete durante la pubblicazione.';
                        publishStatus.classList.add('is-error');
                    })
                    .finally(function () {
                        publishBtn.disabled = false;
                    });
            });
        }
    }

    function exposeGlobalActions() {
        window.closeSurvey = function (prjValue, sidValue) {
            closeSurvey(prjValue, sidValue);
        };
        window.reopenSurvey = function (prjValue, sidValue) {
            reopenSurvey(prjValue, sidValue);
        };
    }

function initDropdowns() {
    const dropdownToggles = document.querySelectorAll('.custom-navbar [data-bs-toggle="dropdown"], .fc-header-actions [data-bs-toggle="dropdown"]');

    dropdownToggles.forEach(function (toggleEl) {
        const instance = bootstrap.Dropdown.getOrCreateInstance(toggleEl);

        toggleEl.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();

            dropdownToggles.forEach(function (otherToggle) {
                if (otherToggle !== toggleEl) {
                    const otherInstance = bootstrap.Dropdown.getInstance(otherToggle);
                    if (otherInstance) {
                        otherInstance.hide();
                    }
                }
            });

            const menu = toggleEl.nextElementSibling;
            const isOpen = menu && menu.classList.contains('show');

            if (isOpen) {
                instance.hide();
            } else {
                instance.show();
            }
        });
    });

    document.addEventListener('click', function (event) {
        if (!event.target.closest('.custom-navbar .dropdown') && !event.target.closest('.fc-header-actions .dropdown')) {
            dropdownToggles.forEach(function (toggleEl) {
                const instance = bootstrap.Dropdown.getInstance(toggleEl);
                if (instance) {
                    instance.hide();
                }
            });
        }
    });
}

    function bindLogFilter() {
        const toggleBtn = document.getElementById('logFilterToggleBtn');
        const filterBar = document.getElementById('logFilterBar');
        const hint = document.getElementById('logFilterHint');
        const iidInput = document.getElementById('logFilterIid');
        const uidInput = document.getElementById('logFilterUid');
        const panelSelect = document.getElementById('logFilterPanel');
        const searchBtn = document.getElementById('logFilterSearchBtn');
        const clearBtn = document.getElementById('logFilterClearBtn');
        const tbody = document.getElementById('logTableBody');
        const badge = document.getElementById('logHeaderBadge');

        if (!toggleBtn || !filterBar || !tbody) {
            return;
        }

        // Righe di default (ultime 1000) gia' presenti nel DOM al caricamento
        // pagina: salvate cosi' il bottone "Azzera filtri" le ripristina senza
        // un'altra chiamata al server.
        const defaultHtml = tbody.innerHTML;
        const defaultBadgeText = badge ? badge.textContent : '';

        // initTooltips() ha gia' inizializzato i tooltip di queste righe al
        // caricamento pagina: qui si re-inizializzano solo dopo aver sostituito
        // l'innerHTML (righe DOM nuove, mai viste da bootstrap.Tooltip).
        function initRowTooltips() {
            [].slice.call(tbody.querySelectorAll('[data-bs-toggle="tooltip"]')).forEach(function (el) {
                return new bootstrap.Tooltip(el);
            });
        }

        toggleBtn.addEventListener('click', function () {
            filterBar.classList.toggle('d-none');
            toggleBtn.classList.toggle('is-active');
        });

        function setLoading(isLoading) {
            searchBtn.disabled = isLoading;
            searchBtn.innerHTML = isLoading
                ? '<span class="spinner-border spinner-border-sm"></span>'
                : '<i class="fas fa-magnifying-glass"></i>';
        }

        let countryValue = '';
        let requestNumber = 0;

        function restoreDefault() {
            requestNumber++;
            setLoading(false);
            tbody.innerHTML = defaultHtml;
            initRowTooltips();
            clearBtn.classList.add('d-none');
            hint.classList.add('d-none');

            if (badge) {
                badge.textContent = defaultBadgeText;
            }
        }

        function runSearch() {
            const iidValue = iidInput.value.trim();
            const uidValue = uidInput.value.trim();
            const panelValue = panelSelect.value;

            if (!iidValue && !uidValue && !panelValue && !countryValue) {
                return;
            }

            const currentRequest = ++requestNumber;

            setLoading(true);
            hint.classList.add('d-none');

            const params = new URLSearchParams({
                prj: prj,
                sid: sid,
                iid: iidValue,
                uid: uidValue,
                panel: panelValue,
                country: countryValue
            });

            fetch(routes.searchLog + '?' + params.toString())
                .then(function (response) {
                    return response.json();
                })
                .then(function (data) {
                    // risposta superata da un cambio di filtro successivo
                    if (currentRequest !== requestNumber) {
                        return;
                    }

                    setLoading(false);

                    if (!data.success) {
                        hint.textContent = data.message || 'Errore durante la ricerca.';
                        hint.classList.remove('d-none');
                        return;
                    }

                    tbody.innerHTML = data.html;
                    initRowTooltips();
                    clearBtn.classList.toggle('d-none', !iidValue && !uidValue && !panelValue);

                    if (badge) {
                        badge.textContent = data.total + (data.total === 1 ? ' risultato' : ' risultati');
                    }

                    if (data.total > data.shown) {
                        hint.textContent = 'Mostrate le prime ' + data.shown + ' interviste su ' + data.total + ' trovate.';
                        hint.classList.remove('d-none');
                    } else {
                        hint.classList.add('d-none');
                    }
                })
                .catch(function (error) {
                    console.error(error);
                    setLoading(false);
                    hint.textContent = 'Si è verificato un errore durante la ricerca.';
                    hint.classList.remove('d-none');
                });
        }

        searchBtn.addEventListener('click', runSearch);

        [iidInput, uidInput].forEach(function (input) {
            input.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    runSearch();
                }
            });
        });

        panelSelect.addEventListener('change', runSearch);

        clearBtn.addEventListener('click', function () {
            iidInput.value = '';
            uidInput.value = '';
            panelSelect.value = '';
            restoreDefault();

            if (countryValue) {
                runSearch(); // il paese resta quello scelto con le bandierine
            }
        });

        document.addEventListener('fco:country', function (event) {
            const countryTag = document.getElementById('fcoLogTag');
            countryValue = event.detail.code === 'total' ? '' : event.detail.code;

            if (countryTag) {
                countryTag.hidden = !countryValue;
                countryTag.textContent = event.detail.name;

                if (countryValue) {
                    const flag = document.createElement('span');
                    flag.className = 'fi fi-' + event.detail.flag;
                    countryTag.prepend(flag);
                }
            }

            if (!countryValue && !iidInput.value.trim() && !uidInput.value.trim() && !panelSelect.value) {
                restoreDefault();
                return;
            }

            tbody.innerHTML = '<tr><td colspan="20" class="text-center py-4"><span class="spinner-border spinner-border-sm me-2"></span>Caricamento interviste…</td></tr>';
            if (badge) {
                badge.textContent = '…';
            }
            runSearch();
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        initTooltips();
        initDropdowns();
        initProgressBars();
        initAnimatedCards();
        initCharts();
        initDailyCharts();
        bindResetBloccate();
        bindRedirectionsModal();
        bindRedirectImport();
        bindPanelCostsModal();
        bindQuotaTargetsModal();
        bindQuotaDemographicConfirm();
        bindLogFilter();
        exposeGlobalActions();

        document.querySelectorAll('[data-bs-toggle="pill"]').forEach(function (trigger) {
            trigger.addEventListener('shown.bs.tab', function () {
                resizeVisibleCharts();
            });
        });

        document.querySelectorAll('.fc-exit-source-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const source = btn.getAttribute('data-exit-source-btn');
                const exitCard = btn.closest('.fc-exit-body');

                if (!exitCard || exitCard.getAttribute('data-exit-source') === source) {
                    return;
                }

                exitCard.setAttribute('data-exit-source', source);

                exitCard.querySelectorAll('.fc-exit-source-btn').forEach(function (otherBtn) {
                    otherBtn.classList.toggle('is-active', otherBtn === btn);
                });

                resizeVisibleCharts();
            });
        });

        document.querySelectorAll('.fc-exit-status-tab-link').forEach(function (trigger) {
            trigger.addEventListener('shown.bs.tab', function () {
                const exitStatusTitle = trigger.closest('.card').querySelector('[data-exit-title-target]');

                if (exitStatusTitle) {
                    exitStatusTitle.textContent = trigger.getAttribute('data-exit-title') || exitStatusTitle.textContent;
                }
            });
        });

        window.addEventListener('resize', resizeVisibleCharts);
        // una copia appena mostrata ha grafici creati da nascosti: vanno ridimensionati
        document.addEventListener('fco:country', resizeVisibleCharts);
    });
})();
