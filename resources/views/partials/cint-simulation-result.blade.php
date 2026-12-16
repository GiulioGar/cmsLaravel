{{-- Risultato della simulazione massiva: $r (SimulationService::run). Solo riepiloghi, nessun UID. --}}
@php
    $num = function ($v, $dec = 0) { return number_format((float) $v, $dec, ',', '.'); };
    $eur = function ($v) use ($num) { return $v === null ? '–' : $num($v, 2) . ' €'; };
    $pct = function ($v) { return rtrim(rtrim(number_format($v * 100, 1, ',', '.'), '0'), ',') . '%'; }; // 7,5% / 80%
    $m = $r['measured'];
    $u = $r['users'];
    $p = $r['params'];
    $outcomes = ['used' => ['Utilizzata', 'ok'], 'unused' => ['Non utilizzata', 'muted'], 'excluded' => ['Esclusa', 'ko']];
@endphp

<div class="cxs-head">
    <span class="cx-pill cx-pill--ok"><i class="bi bi-{{ $r['mode'] === 'auto' ? 'magic' : 'check2-square' }}"></i>
        {{ $r['mode'] === 'auto' ? 'Campione automatico su tutte le opportunità attive' : 'Simulazione della selezione' }}</span>
    <span class="cxo-chip cxo-chip--muted"><i class="bi bi-clock"></i> {{ $r['computed_at'] }} · {{ $num($r['duration_ms'] / 1000, 1) }} s · {{ $num($r['memory_mb'], 0) }} MB</span>
    <span class="cxo-chip cxo-chip--muted"><i class="bi bi-shield-check"></i> Simulazione: nessun campione, link o invito creato</span>
</div>

@if(!empty($stale))
    <div class="cxo-sample-warnings cxs-stale" role="alert">
        <i class="bi bi-arrow-repeat"></i>
        <div><strong>Simulazione aggiornata</strong><p class="cxs-small">{{ $stale }}</p></div>
    </div>
@endif

@if($r['unavailable'])
    <div class="cxo-sample-warnings">
        <i class="bi bi-exclamation-triangle"></i>
        <div>
            <strong>{{ count($r['unavailable']) }} {{ count($r['unavailable']) === 1 ? 'opportunità selezionata non è più disponibile' : 'opportunità selezionate non sono più disponibili' }}</strong>
            <p class="cxs-small">{{ collect($r['unavailable'])->take(10)->map(function ($x) { return $x['survey_id'] . ' (' . rtrim($x['reason'], '.') . ')'; })->implode(', ') }}{{ count($r['unavailable']) > 10 ? '…' : '' }}</p>
        </div>
    </div>
@endif
@if(!$r['history_available'])
    <div class="cxo-sample-warnings">
        <i class="bi bi-exclamation-triangle"></i>
        <div><strong>Storico inviti Cint non disponibile</strong><p class="cxs-small">Tabelle dei campioni non ancora create: applicato solo l'intervallo su t_user_invites.</p></div>
    </div>
@endif

{{-- Iscritti: bacino = già riservati + nuove assegnazioni + non assegnati né riservati --}}
<div class="cxs-metrics">
    <div class="cxo-metric">
        <span class="cxo-label">Bacino iscritti</span>
        <strong>{{ $num($u['base']) }}</strong>
        <small>attivi, confermati, almeno 18 anni</small>
    </div>
    <div class="cxo-metric">
        <span class="cxo-label">Già riservati</span>
        <strong>{{ $num($u['reserved'] ?? 0) }}</strong>
        <small>in campioni preparati non scaduti</small>
    </div>
    <div class="cxo-metric cxo-metric--accent">
        <span class="cxo-label">Nuove assegnazioni</span>
        <strong>{{ $num($u['assigned']) }}</strong>
        <small>una sola opportunità ciascuno</small>
    </div>
    <div class="cxo-metric">
        <span class="cxo-label">Non assegnati né riservati</span>
        <strong>{{ $num($u['free']) }}</strong>
        <small>non tutti invitabili: {{ $num($u['paused'] ?? 0) }} in pausa (intervallo {{ $p['interval_hours'] }} h o limite 24 h), {{ $num($u['no_opportunity']) }} senza opportunità utilizzabili (non compatibili o fabbisogno già coperto)</small>
    </div>
    <div class="cxo-metric">
        <span class="cxo-label">Opportunità</span>
        <strong>{{ $num($r['used']) }} <small class="cxs-of">utilizzate su {{ $num($r['analyzed']) }}</small></strong>
        <small>{{ $num($r['excluded']) }} escluse o senza fabbisogno</small>
    </div>
    <div class="cxo-metric">
        <span class="cxo-label">Ricavo lordo stimato</span>
        <strong>{{ $eur($m['revenue_eur']) }}</strong>
        <small>{{ $num($m['completes'], 1) }} complete stimate su {{ $num($m['invites']) }} inviti con conversione misurata</small>
    </div>
    <div class="cxo-metric">
        <span class="cxo-label">Costo incentivi</span>
        <strong>{{ $eur($m['incentive_eur']) }}</strong>
        <small>Bytes per le complete stimate</small>
    </div>
    <div class="cxo-metric cxo-metric--accent">
        <span class="cxo-label">Ricavo residuo stimato</span>
        <strong>{{ $eur($m['margin_eur']) }}</strong>
        <small>{{ $m['per_1000'] !== null ? $eur($m['per_1000']) . ' ogni 1.000 inviti' : 'nessun invito con conversione misurata' }}</small>
    </div>
</div>

<div class="cxs-explore">
    <i class="bi bi-compass"></i>
    <div>
        <strong>{{ $num($r['exploratory']['invites']) }} inviti esplorativi</strong>
        su {{ $num($r['exploratory']['surveys']) }} opportunità senza storico affidabile:
        esclusi dalle stime economiche (nessun ricavo attribuito).
    </div>
</div>

<div class="cxs-params" aria-label="Parametri utilizzati">
    <span class="cxs-params-title">Parametri</span>
    <span>Incentivo {{ str_replace('.', ',', $p['incentive_percent']) }}% dell'RPI</span>
    <span>Cambio USD→EUR {{ $p['usd_eur_rate'] !== null ? str_replace('.', ',', $p['usd_eur_rate']) : 'non configurato' }}</span>
    <span>Bytes {{ $num($p['min_bytes']) }}–{{ $num($p['max_bytes']) }}</span>
    <span>Soglia {{ $p['min_margin_per_1000'] > 0 ? $eur($p['min_margin_per_1000']) . ' ogni 1.000 inviti' : 'disattivata' }}</span>
    <span>Intervallo {{ $p['interval_hours'] }} h · max {{ $p['max_invites_24h'] }} inviti Cint in 24 h</span>
    <span>Clic {{ $pct($p['click_rate']) }} · prescreener {{ $pct($p['prescreener_pass_rate']) }}</span>
    <span>Tranche {{ $num($p['first_tranche_share'] * 100) }}% / {{ $num($p['next_tranche_share'] * 100) }}% · max {{ $num($p['max_invites_per_survey']) }} per sondaggio · esplorativi {{ $p['exploratory_invites'] }}</span>
    <a class="cxs-params-link" href="{{ route('cintExchange.configurazione') }}"><i class="bi bi-gear"></i> Configurazione</a>
</div>

<details class="cxs-details">
    <summary><i class="bi bi-list-ul"></i> Dettaglio per sondaggio ({{ $num(count($r['rows'])) }})</summary>
    <div class="table-responsive">
        <table class="table table-sm align-middle cxo-table cxs-table mb-0">
            <thead>
                <tr>
                    <th scope="col">Sondaggio</th>
                    <th scope="col">Esito</th>
                    <th scope="col" class="text-end">Fabbisogno</th>
                    <th scope="col" class="text-end">Compatibili</th>
                    <th scope="col" class="text-end">Assegnati</th>
                    <th scope="col" class="text-end" title="Ricavo residuo atteso ogni 1.000 inviti, dopo il costo dei Bytes">€/1.000 inviti</th>
                    <th scope="col" class="text-end">Residuo stimato</th>
                    <th scope="col">Motivazione</th>
                </tr>
            </thead>
            <tbody>
                @foreach($r['rows'] as $row)
                    @php $o = $outcomes[$row['outcome']]; @endphp
                    <tr>
                        <td class="cxs-survey">
                            <strong>{{ $row['survey_id'] }}</strong>
                            <small>{{ $row['account'] ?: '–' }}{{ $row['name'] ? ' · ' . $row['name'] : '' }}</small>
                        </td>
                        <td>
                            <span class="cx-pill cx-pill--{{ $o[1] }} cxo-pill-xs">{{ $row['label'] ?: $o[0] }}</span>
                            @if($row['kind'] === 'exploratory')<span class="cxo-chip cxo-chip--muted cxs-tag">esplorativo</span>@endif
                        </td>
                        <td class="text-end cxo-num">{{ $row['recommended'] ? $num($row['recommended']) : '–' }}</td>
                        <td class="text-end cxo-num">{{ $row['compatible'] !== null ? $num($row['compatible']) : '–' }}</td>
                        <td class="text-end cxo-num">{{ $row['assigned'] ? $num($row['assigned']) : '–' }}</td>
                        <td class="text-end cxo-num">{{ $row['per_1000'] !== null ? $num($row['per_1000'], 2) : '–' }}</td>
                        <td class="text-end cxo-num">{{ $row['margin'] !== null ? $eur($row['margin']) : '–' }}</td>
                        <td class="cxs-note">{{ $row['note'] ?: '' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</details>

<div class="cxs-prepare" id="cxsPrepareBox">
    @if($r['can_prepare'])
        <div class="cxs-prepare-text">
            <strong>Prepara il campione</strong>
            <span>Prenota i {{ $num($u['assigned']) }} iscritti assegnati per {{ \App\Services\CintExchange\CintSampleBatchService::reservationMinutes() }} minuti e salva l'incentivo concordato per ogni sondaggio. Nessun invito, link o CSV.</span>
        </div>
        <button type="button" class="cx-btn cxs-prepare-btn" id="cxsPrepare" data-cxs-fingerprint="{{ $r['fingerprint'] }}" data-cxs-mode="{{ $r['mode'] }}">
            <i class="bi bi-box-seam"></i> Prepara campione
        </button>
    @elseif(!$r['tables_ready'])
        <p class="cxs-small cxs-muted"><i class="bi bi-database-x"></i> Preparazione non disponibile: le tabelle dei campioni non sono ancora state create.</p>
    @else
        <p class="cxs-small cxs-muted"><i class="bi bi-info-circle"></i> Nessuna assegnazione valida: non c'è un campione da preparare.</p>
    @endif
</div>
