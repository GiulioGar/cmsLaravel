/* Risultato di un'esportazione CSV con pulsanti "Download CSV" e "Copia contenuto", come renderCsvResult()
   di campionamento.js (che resta invariato). Dati attesi: { filename, csv_text, csv_base64, rows }.
   Nessun dato inserito come HTML: conteggio e nome file passano da textContent. */
(function () {
    'use strict';

    function download(data) {
        var bin = atob(data.csv_base64 || '');
        var arr = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) {
            arr[i] = bin.charCodeAt(i);
        }
        var url = URL.createObjectURL(new Blob([arr], { type: 'text/csv;charset=utf-8;' }));
        var a = document.createElement('a');
        a.href = url;
        a.download = data.filename || 'campione.csv';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
    }

    function copy(btn, text) {
        var done = function (ok) {
            btn.classList.toggle('btn-success', ok);
            btn.classList.toggle('btn-outline-secondary', !ok);
            btn.innerHTML = ok ? '<i class="bi bi-check2"></i> Copiato' : '<i class="bi bi-exclamation-triangle"></i> Copia non riuscita';
            setTimeout(function () {
                btn.classList.remove('btn-success');
                btn.classList.add('btn-outline-secondary');
                btn.innerHTML = '<i class="bi bi-clipboard"></i> Copia contenuto';
            }, 2000);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); });
        } else {
            done(false);
        }
    }

    function render(box, data, label) {
        box.innerHTML =
            '<div class="card shadow-sm mb-0"><div class="card-body d-flex flex-column flex-md-row align-items-center justify-content-between gap-2">' +
            '<div><div class="small text-muted" data-csv-label></div><div class="h4 mb-0" data-csv-count></div><div class="small text-muted" data-csv-file></div></div>' +
            '<div class="d-flex align-items-center gap-2">' +
            '<button type="button" class="btn btn-sm btn-primary" data-csv-download><i class="bi bi-download"></i> Download CSV</button>' +
            '<button type="button" class="btn btn-sm btn-outline-secondary" data-csv-copy><i class="bi bi-clipboard"></i> Copia contenuto</button>' +
            '</div></div></div>';
        box.querySelector('[data-csv-label]').textContent = label || 'Righe esportate';
        box.querySelector('[data-csv-count]').textContent = Number(data.rows || 0).toLocaleString('it-IT');
        box.querySelector('[data-csv-file]').textContent = data.filename || '';
        box.querySelector('[data-csv-download]').addEventListener('click', function () { download(data); });
        var btnCopy = box.querySelector('[data-csv-copy]');
        btnCopy.addEventListener('click', function () { copy(btnCopy, data.csv_text || ''); });
    }

    window.CsvExportResult = { render: render };
})();
