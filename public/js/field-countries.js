/* FieldControl multicountry: bandierine in "Andamento Field" e modale dettagli per paese */
(function () {
    function each(selector, callback, root) {
        Array.prototype.forEach.call((root || document).querySelectorAll(selector), callback);
    }

    /* ---------- selettore paese ---------- */
    function initFlags() {
        var group = document.querySelector('.fco-flags');

        if (!group) {
            return;
        }

        var thumb = group.querySelector('.fco-flags-thumb');
        var tabs = document.getElementById('menu-tabs');
        var buttons = Array.prototype.slice.call(group.querySelectorAll('.fco-flag-btn'));
        // la pagina puo' aprirsi con un paese gia' scelto
        var current = Math.max(0, buttons.findIndex(function (b) { return b.classList.contains('is-active'); }));

        function moveThumb() {
            var button = buttons[current];

            thumb.style.width = button.offsetWidth + 'px';
            thumb.style.height = button.offsetHeight + 'px';
            thumb.style.transform = 'translate(' + button.offsetLeft + 'px, ' + button.offsetTop + 'px)';
        }

        function select(index) {
            if (index === current) {
                return;
            }

            var scope = buttons[index].getAttribute('data-fco-scope');
            var direction = index > current ? 'fco-from-right' : 'fco-from-left';
            current = index;

            buttons.forEach(function (b, i) {
                b.classList.toggle('is-active', i === index);
                b.setAttribute('aria-pressed', i === index ? 'true' : 'false');
            });
            moveThumb();

            each('[data-fco-pane]', function (pane) {
                var visible = pane.getAttribute('data-fco-pane') === scope;

                pane.hidden = !visible;
                pane.classList.remove('fco-from-right', 'fco-from-left');

                if (visible) {
                    void pane.offsetWidth; // riavvia l'animazione
                    pane.classList.add(direction);
                }
            });

            // log e grafici del resto della pagina seguono il paese scelto
            document.dispatchEvent(new CustomEvent('fco:country', {
                detail: { code: scope, name: buttons[index].textContent.trim(), flag: buttons[index].getAttribute('data-fco-flag') }
            }));

            each('[data-fco-hint]', function (hint) { hint.hidden = scope === 'total'; });

            // le tab dei panel filtrano il solo totale
            if (tabs) {
                tabs.classList.toggle('fco-tabs-off', scope !== 'total');
            }
        }

        buttons.forEach(function (button, index) {
            button.addEventListener('click', function () { select(index); });
        });

        // il livello sopra il contenuto serve solo quando la barra e' agganciata in alto,
        // altrimenti coprirebbe i menu a tendina che stanno sopra di lei
        var bar = group.closest('.fco-bar');

        function markStuck() {
            bar.classList.toggle('is-stuck', bar.getBoundingClientRect().top <= 9);
        }

        window.addEventListener('scroll', markStuck, { passive: true });
        markStuck();

        moveThumb();
        group.classList.add('is-ready');
        window.addEventListener('resize', moveThumb);
        window.addEventListener('load', moveThumb); // bandiere e font caricati dopo
    }

    /* ---------- modale dettagli ---------- */
    function buildTrend() {
        var box = document.getElementById('fcoTrend');
        var trend = window.FieldCountriesTrend;

        if (!box || !trend || !trend.dates.length || typeof echarts === 'undefined') {
            return null;
        }

        var chart = echarts.init(box);
        var format = function (n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.'); };

        chart.setOption({
            color: trend.series.map(function (s) { return s.color; }),
            textStyle: { fontFamily: 'system-ui, -apple-system, "Segoe UI", sans-serif' },
            tooltip: {
                trigger: 'axis', order: 'valueDesc', valueFormatter: format,
                axisPointer: { type: 'line', lineStyle: { color: '#c2c2c2' } }
            },
            legend: { top: 0, left: 0, icon: 'roundRect', itemWidth: 14, itemHeight: 4, textStyle: { color: '#475569' } },
            grid: { left: 8, right: 16, top: 40, bottom: 4, containLabel: true },
            xAxis: {
                type: 'category', boundaryGap: false, data: trend.dates,
                axisLine: { lineStyle: { color: '#c2c2c2' } }, axisTick: { show: false }, axisLabel: { color: '#666' }
            },
            yAxis: {
                type: 'value', minInterval: 1,
                splitLine: { lineStyle: { color: '#e7e7e7' } }, axisLabel: { color: '#666', formatter: format }
            },
            series: trend.series.map(function (s) {
                return {
                    name: s.name, type: 'line', data: s.data, showSymbol: false, symbol: 'circle', symbolSize: 8,
                    lineStyle: { width: 2 }, itemStyle: { borderColor: '#fff', borderWidth: 2 }, emphasis: { focus: 'series' }
                };
            })
        });

        window.addEventListener('resize', function () { chart.resize(); });

        return chart;
    }

    function initModal() {
        var modal = document.getElementById('fcoModal');

        if (!modal) {
            return;
        }

        var chart = null;
        var buttons = modal.querySelectorAll('[data-fco-view]');

        // fuori dal contenuto della pagina: sfondo e sovrapposizioni corretti
        document.body.appendChild(modal);

        // il grafico va creato quando la modale e' visibile, altrimenti ha larghezza zero
        modal.addEventListener('shown.bs.modal', function () {
            if (chart) {
                chart.resize();
            } else {
                chart = buildTrend();
            }
        });

        each('[data-fco-view]', function (button) {
            button.addEventListener('click', function () {
                var view = button.getAttribute('data-fco-view');

                Array.prototype.forEach.call(buttons, function (b) { b.classList.toggle('active', b === button); });
                each('[data-fco-panel]', function (panel) {
                    panel.hidden = panel.getAttribute('data-fco-panel') !== view;
                }, modal);

                if (view === 'charts' && chart) {
                    chart.resize();
                }
            });
        }, modal);

        if (window.bootstrap && bootstrap.Tooltip) {
            each('[data-bs-toggle="tooltip"]', function (node) {
                var tooltip = bootstrap.Tooltip.getOrCreateInstance(node);
                modal.addEventListener('hide.bs.modal', function () { tooltip.hide(); });
            }, modal);
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        initFlags();
        initModal();
    });
})();
