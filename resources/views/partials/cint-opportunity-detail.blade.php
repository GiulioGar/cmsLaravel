{{-- Modale opportunita' Cint: $s (OpportunityPresenter::detail) --}}
@php
    $num = function ($v, $dec = 0) { return number_format((float) $v, $dec, ',', '.'); };
    $min = function ($v) use ($num) { return $v === null ? '–' : $num($v, floor($v) == $v ? 0 : 1) . ' min'; };
    $pct = function ($v) use ($num) { return $v === null ? '–' : $num($v, $v < 10 ? 1 : 0) . '%'; };
    $money = function ($v) use ($num, $s) { return $v === null ? '–' : $num($v, 2) . ($s['currency'] ? ' ' . $s['currency'] : ''); };
    $unit = $s['calc_label'] ?: 'unità non indicata';
    $inc = $s['incentive'];
@endphp

<div class="cxo-detail-head">
    @if($s['live'])
        <span class="cx-pill cx-pill--ok"><i class="bi bi-broadcast"></i> Attivo</span>
    @else
        <span class="cx-pill cx-pill--muted"><i class="bi bi-stop-circle"></i> Chiuso</span>
    @endif
    <span class="cxo-chip">ID {{ $s['id'] }}</span>
    @if($s['updated_at'])<span class="cxo-chip cxo-chip--muted"><i class="bi bi-clock"></i> Aggiornato il {{ \App\Services\CintExchange\CintClock::display($s['updated_at'], 'd/m/Y H:i:s') }}</span>@endif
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
                @if($inc['rpi_eur'] !== null && $inc['currency'] !== 'EUR')
                    <small>{{ $num($inc['rpi_eur'], 2) }} € al cambio {{ str_replace('.', ',', $inc['rate']) }}</small>
                @endif
            </div>
            <div class="cxo-metric {{ $inc['eligible'] ? '' : 'cxo-metric--warn' }}">
                <span class="cxo-label">Incentivo iscritto</span>
                @if($inc['bytes'] !== null)
                    <strong>{{ $num($inc['bytes']) }} Bytes</strong>
                    <small>{{ str_replace('.', ',', $inc['percent']) }}% dell'RPI · costo {{ $num($inc['cost_eur'], 2) }} € · residuo {{ $num($inc['margin_eur'], 2) }} € per complete</small>
                @else
                    <strong>Non calcolabile</strong>
                @endif
                @if($inc['message'])<small class="{{ $inc['eligible'] ? '' : 'cxo-econ-ko' }}">{{ $inc['message'] }}</small>@endif
            </div>
            <div class="cxo-metric">
                <span class="cxo-label">RPC · ricavo per click</span>
                <strong>{{ $s['rpc'] !== null ? $num($s['rpc'], 3) . ($s['currency'] ? ' ' . $s['currency'] : '') : 'Non disponibile' }}</strong>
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

    {{-- ================= CAMPIONE (simulazione: nessun campione, link o invito viene creato) ================= --}}
    <div class="tab-pane fade" id="cxoTabSample" role="tabpanel" aria-labelledby="cxoTabSampleBtn">
        @if($sampling['sampleable'])
            <div class="cxo-sample-banner cxo-sample-banner--ok">
                <i class="bi bi-check2-circle"></i>
                <div>
                    <strong>Sondaggio campionabile in automatico</strong>
                    <p>Tutte le qualificazioni e le quote chiuse usano età, sesso, macroarea, regione o provincia. Il calcolo è una simulazione: non vengono creati campioni, link né inviti.</p>
                </div>
            </div>
        @else
            <div class="cxo-sample-banner cxo-sample-banner--ko">
                <i class="bi bi-slash-circle"></i>
                <div>
                    <strong>Sondaggio non campionabile in automatico</strong>
                    <ul class="cxo-reasons">
                        @foreach($sampling['blockers'] as $reason)<li>{{ $reason }}</li>@endforeach
                    </ul>
                </div>
            </div>
        @endif
        @if(!$inc['eligible'])
            <div class="cxo-sample-warnings cxo-sample-econ">
                <i class="bi bi-currency-euro"></i>
                <div>
                    <strong>{{ $inc['status'] === 'below_minimum' ? 'Economicamente non idonea' : 'Incentivo non calcolabile' }}</strong>
                    <p>{{ $inc['message'] }} L'opportunità resta consultabile ma non entrerà nei campioni.</p>
                </div>
            </div>
        @endif
        @if($sampling['warnings'])
            <div class="cxo-sample-warnings">
                <i class="bi bi-exclamation-triangle"></i>
                <ul class="cxo-reasons">
                    @foreach($sampling['warnings'] as $warning)<li>{{ $warning }}</li>@endforeach
                </ul>
            </div>
        @endif

        <div class="cxo-sample-grid">
            <section class="cxo-box">
                <h4><i class="bi bi-list-check"></i> Criteri del sondaggio</h4>
                @if(!count($s['qualifications']))
                    <p class="cxo-note">Nessuna qualificazione: tutti gli iscritti attivi e confermati, maggiorenni.</p>
                @else
                    <ul class="cxo-criteria">
                        @foreach($s['qualifications'] as $q)
                            @php $ok = isset($sampling['supported_questions'][$q['question_id']]); @endphp
                            <li>
                                <span class="cxo-criteria-q">{{ $q['known'] ? ($q['text'] ?: $q['name']) : 'Domanda ' . $q['question_id'] }}</span>
                                <span class="cxo-criteria-v">
                                    @if($q['summary']){{ $q['summary'] }}@else{{ $q['count'] }} {{ $q['count'] === 1 ? 'valore' : 'valori' }}@endif
                                </span>
                                @if($ok)
                                    <span class="cxo-criteria-state is-ok"><i class="bi bi-check2"></i> supportato</span>
                                @elseif(\App\Services\CintExchange\SurveyMatcher::isSelQuestion($q['question_id']))
                                    <span class="cxo-criteria-state is-ko" title="Domanda SEL (livello socio-economico): Cint termina chi non la riceve nell'Entry Link"><i class="bi bi-x"></i> non supportato (SEL)</span>
                                @else
                                    <span class="cxo-criteria-state is-ko"><i class="bi bi-x"></i> non supportato</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                <p class="cxo-note cxo-note--mt">Regione, macroarea e provincia sono ricavate dalla provincia dell'iscritto. Chi ha una geografia non verificabile resta escluso solo dai sondaggi che la richiedono.</p>
            </section>

            <section class="cxo-box" id="cxoMatchBox" data-match-url="{{ route('cintExchange.opportunita.campione', ['surveyId' => $s['id']]) }}">
                <h4><i class="bi bi-calculator"></i> Simulazione del campione</h4>
                <div class="cxo-sample-form">
                    <label for="cxoMatchHours">Intervallo minimo dall'ultimo invito (ore)
                        <input type="number" id="cxoMatchHours" class="form-control" min="0" max="720" step="1" value="{{ $interval }}" @if(!$sampling['sampleable']) disabled @endif>
                    </label>
                    <label for="cxoMatchMax24">Massimo inviti Cint nelle ultime 24 ore
                        <input type="number" id="cxoMatchMax24" class="form-control" min="1" max="50" step="1" value="{{ $maxInvites24h }}" @if(!$sampling['sampleable']) disabled @endif>
                    </label>
                </div>
                <button type="button" class="cx-btn" id="cxoMatchBtn" @if(!$sampling['sampleable']) disabled title="Il sondaggio non è campionabile in automatico" @endif>
                    <i class="bi bi-people"></i> Calcola utenti compatibili
                </button>
                <div class="cxo-sample-kpis">
                    <div><span class="cxo-label">Utenti compatibili</span><strong data-match="compatible">—</strong></div>
                    <div><span class="cxo-label">Esclusi per storico inviti</span><strong data-match="excluded_total">—</strong></div>
                    <div class="is-accent"><span class="cxo-label">Potenzialmente invitabili</span><strong data-match="invitable">—</strong></div>
                </div>
                <div class="cxo-match-detail" id="cxoMatchDetail" aria-live="polite">
                    @if($sampling['sampleable'])
                        <p class="cxo-note">Il calcolo parte solo su richiesta e legge gli iscritti attivi e confermati (almeno 18 anni). Esclude chi è riservato in campioni aperti, chi è già stato invitato a questa survey o allo stesso survey group, chi ha raggiunto il limite di inviti Cint nelle 24 ore e chi è stato contattato più di recente dell'intervallo (Campionamento CMS o Cint). Chi non ha storico è ammesso.</p>
                    @else
                        <p class="cxo-note">Calcolo non disponibile finché le condizioni indicate sopra non sono supportate.</p>
                    @endif
                </div>
            </section>
        </div>
    </div>
</div>
