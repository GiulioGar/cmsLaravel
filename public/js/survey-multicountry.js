/*
 * Sezione multicountry delle modali Crea/Modifica ricerca.
 * window.SurveyMulticountry.init(root, options) restituisce { reset, load }.
 */
(function () {
    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function formatNumber(n) {
        return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function init(root, options) {
        var toggle = root.querySelector('[data-mc-toggle]');
        var body = root.querySelector('[data-mc-body]');
        var variable = root.querySelector('[data-mc-variable]');
        var datalist = root.querySelector('[data-mc-datalist]');
        var rows = root.querySelector('[data-mc-rows]');
        var template = root.querySelector('[data-mc-template]');
        var total = root.querySelector('[data-mc-total]');
        var report = root.querySelector('[data-mc-report]');
        var detectBtn = root.querySelector('[data-mc-detect]');
        var goalInput = options.goalInput;
        var singleCountry = options.singleCountry || null;
        var singleGoal = '';
        var rowIndex = 0;

        function allRows() {
            return Array.prototype.slice.call(rows.querySelectorAll('[data-mc-row]'));
        }

        function field(row, name) {
            return row.querySelector('[data-mc-field="' + name + '"]');
        }

        function updateTotal() {
            var sum = allRows().reduce(function (acc, row) {
                return acc + (parseInt(field(row, 'goal').value, 10) || 0);
            }, 0);

            total.textContent = formatNumber(sum);

            if (toggle.checked) {
                goalInput.value = sum;
            }
        }

        function updateFlag(row) {
            var select = field(row, 'code');
            var option = select.options[select.selectedIndex];
            var flag = option && option.dataset.flag ? option.dataset.flag : '';
            row.querySelector('[data-mc-flag]').className = 'fi sc-mc-flag' + (flag ? ' fi-' + flag : '');
        }

        function addRow(data) {
            data = data || {};
            var row = template.content.firstElementChild.cloneNode(true);
            var index = rowIndex++;

            ['code', 'values', 'goal'].forEach(function (name) {
                var input = field(row, name);
                input.name = 'mc_countries[' + index + '][' + name + ']';
                input.disabled = !toggle.checked;
            });

            field(row, 'code').value = data.code || '';
            field(row, 'values').value = (data.values || []).join(',');
            field(row, 'goal').value = data.goal !== undefined ? data.goal : '';

            field(row, 'code').addEventListener('change', function () { updateFlag(row); });
            field(row, 'goal').addEventListener('input', updateTotal);
            row.querySelector('[data-mc-remove]').addEventListener('click', function () {
                row.remove();
                updateTotal();
            });

            rows.appendChild(row);
            updateFlag(row);
            updateTotal();
        }

        function setEnabled(enabled, keepGoal) {
            toggle.checked = enabled;
            body.style.display = enabled ? '' : 'none';

            if (singleCountry) {
                singleCountry.style.display = enabled ? 'none' : '';
            }

            // i campi spenti non vengono inviati col form
            Array.prototype.forEach.call(body.querySelectorAll('input, select'), function (input) {
                input.disabled = !enabled;
            });

            if (enabled) {
                if (!goalInput.readOnly) singleGoal = goalInput.value;
                goalInput.readOnly = true;
                if (!allRows().length) {
                    addRow();
                    addRow();
                }
                updateTotal();
            } else {
                if (goalInput.readOnly && !keepGoal) goalInput.value = singleGoal;
                goalInput.readOnly = false;
            }
        }

        function clearReport() {
            report.style.display = 'none';
            report.textContent = '';
            allRows().forEach(function (row) {
                row.querySelector('[data-mc-found]').textContent = '—';
            });
        }

        function showReport(lines, isWarning) {
            report.textContent = '';
            lines.forEach(function (line) {
                report.appendChild(el('div', '', line));
            });
            report.className = 'sc-mc-report' + (isWarning ? ' is-warning' : '');
            report.style.display = '';
        }

        function applyDetection(data) {
            datalist.textContent = '';
            (data.variables || []).forEach(function (name) {
                var option = el('option');
                option.value = name;
                datalist.appendChild(option);
            });

            if (!data.variable) {
                showReport(['Nessuna variabile trovata: .sdl o interviste non ancora disponibili. Compila a mano.'], true);
                return;
            }

            variable.value = data.variable;

            var values = data.values || [];
            var isEmpty = allRows().every(function (row) {
                return !field(row, 'code').value && !field(row, 'values').value;
            });

            // tabella vuota: la precompilo con i valori trovati (il paese resta da confermare)
            if (isEmpty && values.length) {
                rows.textContent = '';
                values.forEach(function (item) {
                    addRow({ code: item.suggested || '', values: [item.value] });
                });
            }

            var mapped = {};
            allRows().forEach(function (row) {
                var found = 0;
                field(row, 'values').value.split(',').forEach(function (raw) {
                    var value = raw.trim();
                    if (!value) return;
                    mapped[value] = true;
                    values.forEach(function (item) {
                        if (item.value === value) found += item.count;
                    });
                });
                row.querySelector('[data-mc-found]').textContent = formatNumber(found);
            });

            var lines = ['Variabile "' + data.variable + '": ' + formatNumber(data.files) + ' interviste lette' +
                (data.sdl_found ? '.' : ' (.sdl non trovato).')];
            var warning = false;

            var labels = values.filter(function (item) { return item.label; }).map(function (item) {
                return item.value + ' = ' + item.label;
            });
            if (labels.length) {
                lines.push('Lingue indicate nel questionario: ' + labels.join(', '));
            }

            var unmapped = values.filter(function (item) { return !mapped[item.value]; });
            if (unmapped.length) {
                warning = true;
                lines.push('Valori senza paese: ' + unmapped.map(function (item) {
                    return item.value + ' (' + formatNumber(item.count) + ')';
                }).join(', '));
            }

            if (data.missing > 0) {
                lines.push('Interviste senza la variabile: ' + formatNumber(data.missing) + ' (andranno in "Non assegnato").');
            }

            showReport(lines, warning);
        }

        function detect() {
            var survey = options.getSurvey();

            if (!survey.prj || !survey.sid) {
                showReport(['Seleziona prima il SID della ricerca.'], true);
                return;
            }

            var query = '?prj=' + encodeURIComponent(survey.prj) + '&sid=' + encodeURIComponent(survey.sid) +
                '&variable=' + encodeURIComponent(variable.value.trim());

            detectBtn.disabled = true;
            showReport(['Lettura di .sdl e interviste in corso…'], false);

            fetch(options.detectUrl + query, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
                .then(function (res) {
                    if (!res.ok) throw new Error('HTTP ' + res.status);
                    return res.json();
                })
                .then(applyDetection)
                .catch(function () {
                    showReport(['Verifica non riuscita.'], true);
                })
                .then(function () {
                    detectBtn.disabled = false;
                });
        }

        toggle.addEventListener('change', function () { setEnabled(toggle.checked); });
        root.querySelector('[data-mc-add]').addEventListener('click', function () { addRow(); });
        detectBtn.addEventListener('click', detect);

        function reset() {
            setEnabled(false, true);
            goalInput.readOnly = false;
            rows.textContent = '';
            variable.value = '';
            datalist.textContent = '';
            singleGoal = '';
            clearReport();
            total.textContent = '0';
        }

        function load(config) {
            reset();
            if (!config) return;

            singleGoal = goalInput.value;
            variable.value = config.variable;
            toggle.checked = true;
            config.countries.forEach(addRow);
            setEnabled(true);
        }

        reset();

        return { reset: reset, load: load };
    }

    window.SurveyMulticountry = { init: init };
})();
