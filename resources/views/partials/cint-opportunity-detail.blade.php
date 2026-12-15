{{-- Modale opportunita' Cint: $s (OpportunityPresenter::detail) --}}
@php
    $num = function ($v, $dec = 0) { return number_format((float) $v, $dec, ',', '.'); };
    $min = function ($v) use ($num) { return $v === null ? '–' : $num($v, floor($v) == $v ? 0 : 1) . ' min'; };
    $pct = function ($v) use ($num) { return $v === null ? '–' : $num($v, $v < 10 ? 1 : 0) . '%'; };
    $money = function ($v) use ($num, $s) { return $v === null ? '–' : $num($v, 2) . ($s['currency'] ? ' ' . $s['currency'] : ''); };
    $unit = $s['calc_label'] ?: 'unità non indicata';
@endphp

<div class="cxo-detail-head">
    @if($s['live'])
        <span class="cx-pill cx-pill--ok"><i class="bi bi-broadcast"></i> Attivo</span>
    @else
        <span class="cx-pill cx-pill--muted"><i class="bi bi-stop-circle"></i> Chiuso</span>
    @endif
    <span class="cxo-chip">ID {{ $s['id'] }}</span>
    @if($s['updated_at'])<span class="cxo-chip cxo-chip--muted"><i class="bi bi-clock"></i> Aggiornato il {{ $s['updated_at']->format('d/m/Y H:i:s') }}</span>@endif
</div>

<ul class="nav nav-tabs cxo-tabs" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link active" id="cxoTabDetailsBtn" data-bs-toggle="tab" data-bs-target="#cxoTabDetails" type="button" role="tab" aria-controls="cxoTabDetails" aria-selected="true">
            <i class="bi bi-info-circle"></i> Dettagli
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="cxoTabSampleBtn" data-bs-toggle="tab" data-bs-target="#cxoTabSample" type="button" role="tab" aria-controls="cxoTabSample" aria-selected="false">
            <i class="bi bi-people"></i> Campione
        </button>
    </li>
</ul>

<div class="tab-content">
    {{-- ================= DETTAGLI ================= --}}
    <div class="tab-pane fade show active" id="cxoTabDetails" role="tabpanel" aria-labelledby="cxoTabDetailsBtn">

        <div class="cxo-metrics">
            <div class="cxo-metric cxo-metric--accent">
                <span class="cxo-label">RPI · compenso per complete</span>
                <strong>{{ $money($s['rpi']) }}</strong>
            </div>
            <div class="cxo-metric">
                <span class="cxo-label">RPC · ricavo per click</span>
                <strong>{{ $money($s['rpc']) }}</strong>
                <small>RPI × complete / ingressi</small>
            </div>
            <div class="cxo-metric">
                <span class="cxo-label">Durata dichiarata</span>
                <strong>{{ $min($s['loi_bid']) }}</strong>
                <small>mediana reale: {{ $s['loi_median'] !== null ? $min($s['loi_median']) : 'non ancora calcolata' }}</small>
            </div>
            <div class="cxo-metric">
                <span class="cxo-label">Durata degli screenout</span>
                <strong>{{ $s['loi_termination'] !== null ? $min($s['loi_termination']) : 'Non disponibile' }}</strong>
                <small>tempo mediano prima dell'uscita</small>
            </div>
            <div class="cxo-metric">
                <span class="cxo-label">Incidenza dichiarata</span>
                <strong>{{ $s['ir_bid'] !== null ? $num($s['ir_bid'], 0) . '%' : '–' }}</strong>
                <small>stima del committente</small>
            </div>
            <div class="cxo-metric">
                <span class="cxo-label">Conversione Cint</span>
                <strong>{{ $pct($s['conversion']) }}</strong>
                <small>da mobile: {{ $pct($s['mobile_conversion']) }} · misurata da Cint</small>
            </div>
            <div class="cxo-metric">
                <span class="cxo-label">Disponibilità residua</span>
                <strong>{{ $s['remaining'] !== null ? $num($s['remaining']) : '–' }}</strong>
                <small class="cxo-calc cxo-calc--{{ $s['calc_type'] ?: 'na' }}">{{ $unit }}{{ $s['calc_type'] === 'prescreens' ? ' · non correggere con la conversione' : '' }}</small>
            </div>
            <div class="cxo-metric">
                <span class="cxo-label">Avanzamento complessivo</span>
                <strong>{{ $pct($s['completion']) }}</strong>
                <small>{{ $s['overall_completes'] !== null ? $num($s['overall_completes']) . ' complete' : '–' }} · {{ $s['client_entrants'] !== null ? $num($s['client_entrants']) . ' ingressi' : '–' }} (tutti i fornitori)</small>
            </div>
        </div>

        <div class="cxo-detail-grid">
            <section class="cxo-box">
                <h4><i class="bi bi-card-list"></i> Informazioni</h4>
                <dl class="cxo-dl">
                    <div><dt>Committente</dt><dd>{{ $s['account'] ?: '–' }}</dd></div>
                    @foreach($s['info'] as $label => $value)
                        <div><dt>{{ $label }}</dt><dd>{{ $value !== null ? $value : '–' }}</dd></div>
                    @endforeach
                </dl>
                @if($s['buyer_tags'])
                    <div class="cxo-tags">
                        <span class="cxo-label">Messaggi del committente</span>
                        @foreach($s['buyer_tags'] as $tag)<span class="cxo-chip">{{ $tag }}</span>@endforeach
                    </div>
                @endif
            </section>

            <section class="cxo-box">
                <h4><i class="bi bi-person-check"></i> Target sintetico</h4>
                <dl class="cxo-dl">
                    <div><dt>Età</dt><dd>{{ $s['target']['age'] ?: 'Nessun vincolo' }}</dd></div>
                    <div><dt>Genere</dt><dd>{{ $s['target']['gender'] ?: 'Nessun vincolo' }}</dd></div>
                    <div><dt>Area geografica</dt><dd>{{ $s['target']['area'] ?: 'Nessun vincolo riconosciuto' }}</dd></div>
                    <div><dt>Altri criteri</dt><dd>{{ $s['target']['others'] }}</dd></div>
                </dl>
                @if(!$s['lookup_ready'])
                    <p class="cxo-note"><i class="bi bi-exclamation-triangle"></i> API Lookup non configurate: le qualificazioni sono mostrate con i codici Cint.</p>
                @endif
            </section>
        </div>

        <section class="cxo-box">
            <h4><i class="bi bi-funnel"></i> Qualificazioni <span class="cxo-count">{{ count($s['qualifications']) }}</span></h4>
            @if(!count($s['qualifications']))
                <p class="cxo-note">Nessuna qualificazione nel feed: il sondaggio è aperto a tutti i rispondenti del mercato.</p>
            @else
                <div class="cxo-conditions">
                    @foreach($s['qualifications'] as $q)
                        @include('partials.cint-opportunity-condition', ['q' => $q])
                    @endforeach
                </div>
            @endif
        </section>

        <section class="cxo-box">
            <h4><i class="bi bi-pie-chart"></i> Quote <span class="cxo-count">{{ count($s['quotas']) }}</span></h4>
            @if(!count($s['quotas']))
                <p class="cxo-note">Nessuna quota nel feed.</p>
            @else
                <div class="cxo-quotas">
                    @foreach($s['quotas'] as $quota)
                        @php $isTotal = strcasecmp((string) $quota['type'], 'Total') === 0; @endphp
                        <div class="cxo-quota {{ $isTotal ? 'is-total' : '' }} {{ $quota['remaining'] === 0 ? 'is-full' : '' }}">
                            <div class="cxo-quota-head">
                                <strong>{{ $isTotal ? 'Quota totale' : 'Sottoquota' }}</strong>
                                <span class="cxo-quota-id">#{{ $quota['id'] ?: '–' }}</span>
                                <span class="cxo-quota-kpi" title="Posti ancora disponibili ({{ $unit }})">
                                    <i class="bi bi-people"></i> {{ $quota['remaining'] !== null ? $num($quota['remaining']) : '–' }} {{ $unit }}
                                </span>
                                <span class="cxo-quota-kpi" title="Conversione della quota misurata da Cint">
                                    <i class="bi bi-graph-up"></i> {{ $pct($quota['conversion']) }}
                                </span>
                                @if($quota['remaining'] === 0)<span class="cx-pill cx-pill--muted cxo-pill-xs">Piena</span>@endif
                            </div>
                            @if(count($quota['conditions']))
                                <div class="cxo-conditions cxo-conditions--compact">
                                    @foreach($quota['conditions'] as $q)
                                        @include('partials.cint-opportunity-condition', ['q' => $q])
                                    @endforeach
                                </div>
                            @else
                                <p class="cxo-note">{{ $isTotal ? 'Disponibilità totale del sondaggio (' . $unit . '), senza condizioni.' : 'Nessuna condizione indicata.' }}</p>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        @if($s['extra'])
            <section class="cxo-box">
                <h4><i class="bi bi-braces"></i> Altri campi del feed</h4>
                <dl class="cxo-dl cxo-dl--mono">
                    @foreach($s['extra'] as $key => $value)
                        <div><dt>{{ $key }}</dt><dd>{{ $value !== null ? $value : '–' }}</dd></div>
                    @endforeach
                </dl>
            </section>
        @endif
    </div>

    {{-- ================= CAMPIONE (predisposizione grafica) ================= --}}
    <div class="tab-pane fade" id="cxoTabSample" role="tabpanel" aria-labelledby="cxoTabSampleBtn">
        <div class="cxo-sample-banner">
            <i class="bi bi-tools"></i>
            <div>
                <strong>Selezione del campione in preparazione</strong>
                <p>Qui si sceglieranno gli iscritti compatibili con le qualificazioni del sondaggio. In questa versione il confronto con il panel non è attivo e non vengono generati link né inviti.</p>
            </div>
        </div>

        <div class="cxo-sample-grid">
            <section class="cxo-box">
                <h4><i class="bi bi-list-check"></i> Criteri da applicare</h4>
                @if(!count($s['qualifications']))
                    <p class="cxo-note">Nessuna qualificazione: tutti gli iscritti attivi del mercato.</p>
                @else
                    <ul class="cxo-criteria">
                        @foreach($s['qualifications'] as $q)
                            <li>
                                <span class="cxo-criteria-q">{{ $q['known'] ? ($q['text'] ?: $q['name']) : 'Domanda ' . $q['question_id'] }}</span>
                                <span class="cxo-criteria-v">
                                    @if($q['summary']){{ $q['summary'] }}@else{{ $q['count'] }} {{ $q['count'] === 1 ? 'valore' : 'valori' }}@endif
                                </span>
                                <span class="cxo-criteria-state" title="Corrispondenza con il profilo iscritti non ancora definita"><i class="bi bi-hourglass-split"></i> da mappare</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="cxo-box">
                <h4><i class="bi bi-sliders"></i> Impostazioni del campione</h4>
                <div class="cxo-sample-form">
                    <label>Panel<select class="form-select" disabled><option>Interactive</option></select></label>
                    <label>Iscritti da invitare<input type="number" class="form-control" placeholder="es. 200" disabled></label>
                    <label>Escludi chi ha partecipato negli ultimi<select class="form-select" disabled><option>30 giorni</option></select></label>
                </div>
                <div class="cxo-sample-kpis">
                    <div><span class="cxo-label">Iscritti compatibili</span><strong>—</strong></div>
                    <div><span class="cxo-label">Complete attese</span><strong>—</strong></div>
                    <div><span class="cxo-label">Ricavo potenziale</span><strong>—</strong></div>
                </div>
                <button type="button" class="cx-btn" disabled title="Disponibile in una prossima versione">
                    <i class="bi bi-person-plus"></i> Seleziona iscritti
                </button>
            </section>
        </div>
    </div>
</div>
