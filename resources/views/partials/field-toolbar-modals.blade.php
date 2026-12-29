<!-- MODALE DI DOWNLOAD -->
<div class="modal fade fc-dl-modal" id="downloadModal" tabindex="-1" aria-labelledby="downloadModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div class="fc-dl-header-icon"><i class="fas fa-download"></i></div>
                <div>
                    <h5 class="modal-title" id="downloadModalLabel">Download</h5>
                    <div class="fc-dl-header-sub">Ricerca #{{ $sid }}</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>

            <div class="modal-body">

                <!-- ===== Download risultati ===== -->
                <section class="fc-dl-card fc-dl-card--results">
                    <div class="fc-dl-card-head">
                        <span class="fc-dl-card-icon"><i class="fas fa-table-list"></i></span>
                        <div class="fc-dl-card-text">
                            <div class="fc-dl-card-title">Download risultati</div>
                            <div class="fc-dl-card-desc">Dati delle interviste in formato CSV, un file per panel.</div>
                        </div>
                        <span class="fc-dl-tag">CSV</span>
                    </div>

                    <form id="downloadForm" action="{{ route('download.csv') }}" method="GET" class="fc-dl-choices">
                        <input type="hidden" name="prj" value="{{ $prj }}">
                        <input type="hidden" name="sid" value="{{ $sid }}">

                        @if(!empty($countrySummary))
                            <label class="fco-dl-country">
                                <span><i class="fas fa-earth-europe me-1"></i>Paese</span>
                                <select name="country" class="form-select form-select-sm">
                                    <option value="">Tutti i paesi</option>
                                    @foreach($countrySummary['countries'] as $country)
                                        <option value="{{ $country['code'] }}">{{ $country['name'] }} ({{ $country['complete'] }} complete)</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif

                        @forelse($panelCounts + ($specialCounts ?? []) as $panelName => $panelRow)
                            @php $panelComplete = data_get($panelRow, 'complete'); @endphp
                            <label class="fc-dl-choice" for="panel_{{ $loop->index }}">
                                <input class="form-check-input" type="radio" name="panel" id="panel_{{ $loop->index }}" value="{{ $panelName }}" required @if($loop->count === 1) checked @endif>
                                <span class="fc-dl-choice-label">{{ $panelName }}</span>
                                @if($panelComplete !== null)
                                    <span class="fc-dl-choice-meta">{{ $panelComplete }} complete</span>
                                @endif
                            </label>
                        @empty
                            <div class="fc-dl-empty">Nessun panel con dati disponibile.</div>
                        @endforelse
                    </form>

                    <div class="fc-dl-card-foot">
                        <button type="submit" form="downloadForm" class="btn fc-dl-btn">
                            <i class="fas fa-file-csv me-2"></i>Scarica CSV
                        </button>
                    </div>
                </section>

                <!-- ===== Download allegati: visibile solo se ci sono file_upload ===== -->
                <section id="uploadsBox" class="fc-dl-card fc-dl-card--uploads"
                         data-summary-url="{{ route('fieldControl.uploadsSummary') }}"
                         data-download-url="{{ route('download.uploads') }}"
                         data-prj="{{ $prj }}" data-sid="{{ $sid }}" hidden>
                    <div class="fc-dl-card-head">
                        <span class="fc-dl-card-icon"><i class="fas fa-paperclip"></i></span>
                        <div class="fc-dl-card-text">
                            <div class="fc-dl-card-title">Download allegati</div>
                            <div class="fc-dl-card-desc">File caricati dai rispondenti, in un archivio ZIP. <span id="uploadsSub"></span></div>
                        </div>
                        <span class="fc-dl-tag">ZIP</span>
                    </div>

                    <div class="fc-dl-choices" id="uploadsChoices"></div>

                    <div class="fc-dl-card-foot">
                        <a href="#" class="btn fc-dl-btn" id="uploadsDownloadBtn">
                            <i class="fas fa-file-zipper me-2"></i>Scarica ZIP
                        </a>
                    </div>
                </section>

            </div>

            <div class="modal-footer">
                <button type="button" class="btn fc-dl-btn-close" data-bs-dismiss="modal">Chiudi</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    // Allegati (file_upload): la card compare solo se la ricerca ha file caricati
    function fmtSize(bytes) {
        if (bytes >= 1073741824) return (bytes / 1073741824).toFixed(1).replace('.', ',') + ' GB';
        if (bytes >= 1048576) return (bytes / 1048576).toFixed(1).replace('.', ',') + ' MB';
        return Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    document.addEventListener('DOMContentLoaded', function () {
        var box = document.getElementById('uploadsBox');
        if (!box) return;

        var url = box.dataset.summaryUrl + '?prj=' + encodeURIComponent(box.dataset.prj) + '&sid=' + encodeURIComponent(box.dataset.sid);
        var choices = document.getElementById('uploadsChoices');
        var sub = document.getElementById('uploadsSub');
        var btn = document.getElementById('uploadsDownloadBtn');

        function updateLink() {
            var checked = choices.querySelector('input:checked');
            var code = checked ? checked.value : 'all';
            btn.href = box.dataset.downloadUrl + '?prj=' + encodeURIComponent(box.dataset.prj)
                + '&sid=' + encodeURIComponent(box.dataset.sid) + '&code=' + encodeURIComponent(code);
        }

        fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
                if (!data || !data.success || !data.total) return; // nessun allegato: card nascosta

                sub.textContent = 'Totale: ' + data.total + ' file · ' + fmtSize(data.size) + '.';

                var options = [{ code: 'all', label: 'Tutti gli allegati', count: data.total, size: data.size }]
                    .concat(data.groups.map(function (g) { return { code: g.code, label: g.code, count: g.count, size: g.size }; }));

                options.forEach(function (o, i) {
                    var id = 'uploadCode_' + i;
                    var wrap = document.createElement('label');
                    wrap.className = 'fc-dl-choice';
                    wrap.setAttribute('for', id);

                    var input = document.createElement('input');
                    input.type = 'radio';
                    input.name = 'upload_code';
                    input.id = id;
                    input.value = o.code;
                    input.className = 'form-check-input';
                    if (i === 0) input.checked = true;
                    input.addEventListener('change', updateLink);

                    var text = document.createElement('span');
                    text.className = 'fc-dl-choice-label';
                    text.textContent = o.label;

                    var meta = document.createElement('span');
                    meta.className = 'fc-dl-choice-meta';
                    meta.textContent = o.count + ' file · ' + fmtSize(o.size);

                    wrap.appendChild(input);
                    wrap.appendChild(text);
                    wrap.appendChild(meta);
                    choices.appendChild(wrap);
                });

                updateLink();
                box.hidden = false;
            })
            .catch(function () { /* silenzioso: la card resta nascosta */ });
    });
})();
</script>

<!-- MODALE PER RESET BLOCCATE -->
<div class="modal fade" id="resetBloccateModal" tabindex="-1" aria-labelledby="resetBloccateModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="resetBloccateModalLabel">Reset Interviste Bloccate</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body">
                <p>Numero di interviste bloccate per questa ricerca: <strong>{{ $counts['bloccate'] }}</strong></p>
                <p>Vuoi resettare tutte le interviste bloccate?</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                <button type="button" class="btn btn-warning" id="resetBloccateBtn">Reset</button>
            </div>
        </div>
    </div>
</div>
