{{-- Metriche di "Andamento Field" per una sezione: totale, panel, paese o gruppo Ciro ($section) --}}
@php
    $scopeName = $section['scope'] ?? 'panel';
    $isSpecial = !empty($section['special']);
    $hasGoalRing = $section['is_total'] || !empty($section['has_goal']);
    $ringPct = $hasGoalRing ? ($section['pct'] ?? 0) : ($section['share'] ?? null);
    $ringId = 'afRing' . uniqid();   // id del gradiente: la stessa scheda e' ripetuta per ogni panel
    $lastComplete = $hasGoalRing ? $fmtRelative($section['last_complete_at']) : null;
    $lastActivity = $hasGoalRing ? $fmtRelative($section['last_activity_at']) : null;
    $device = $section['device'];
@endphp
<div class="af-grid">

    {{-- Avanzamento --}}
    <div class="af-hero">
        <div class="af-title">{{ $hasGoalRing ? 'Avanzamento' : 'Complete' }}</div>
        <div class="af-hero-main">
            @if($ringPct !== null)
                <div class="af-ring">
                    <svg viewBox="0 0 100 100" aria-hidden="true">
                        <defs>
                            <linearGradient id="{{ $ringId }}" x1="0" y1="0" x2="1" y2="1">
                                <stop offset="0" stop-color="#d9f99d"/><stop offset="1" stop-color="#22c55e"/>
                            </linearGradient>
                        </defs>
                        <circle class="af-ring-track" cx="50" cy="50" r="42"/>
                        @if($ringPct > 0)
                            <circle class="af-ring-value" cx="50" cy="50" r="42" pathLength="100" stroke="url(#{{ $ringId }})"
                                    style="--pct: {{ min(100, $ringPct) }}"/>
                        @endif
                    </svg>
                    <span class="af-ring-text"><b data-fcount="{{ round($ringPct) }}">{{ $fmtIt($ringPct) }}</b>%</span>
                </div>
            @else
                <div class="af-hero-icon"><i class="{{ $section['icon'] ?? 'fas fa-circle-check' }}"></i></div>
            @endif
            <div>
                <div class="af-hero-value" data-fcount="{{ $section['complete'] }}">{{ $fmtIt($section['complete']) }}</div>
                @if($hasGoalRing)
                    <div class="af-hero-sub">su {{ $section['goal'] ? $fmtIt($section['goal']) : 'N/A' }} interviste</div>
                @elseif($ringPct !== null)
                    <div class="af-hero-sub">{{ $fmtIt($ringPct, 1) }}% delle complete totali</div>
                @endif
            </div>
        </div>

        @if($hasGoalRing)
            @if(!empty($section['over']))
                <div class="af-hero-chip is-ok"><i class="fas fa-trophy"></i>+{{ $fmtIt($section['over']) }} oltre l'obiettivo</div>
            @elseif($section['missing'] !== null)
                <div class="af-hero-chip"><i class="fas fa-flag-checkered"></i>Mancano {{ $fmtIt($section['missing']) }}</div>
            @endif
        @else
            <div class="af-hero-chip"><i class="fas fa-circle-info"></i>{{ $isSpecial ? 'Non sommate al Totale' : 'Nessun obiettivo specifico per questo ' . $scopeName }}</div>
        @endif

        @if($lastComplete || $lastActivity)
            <div class="af-activity">
                @if($lastComplete)
                    <div><span><i class="fas fa-circle-check"></i>Ultima completa</span><b>{{ $lastComplete['date'] }}</b><small>{{ $lastComplete['relative'] }}</small></div>
                @endif
                @if($lastActivity)
                    <div><span><i class="fas fa-bolt"></i>Ultima attività</span><b>{{ $lastActivity['date'] }}</b><small>{{ $lastActivity['relative'] }}</small></div>
                @endif
            </div>
        @endif
    </div>

    {{-- Contatti e IR --}}
    <div class="af-side">
        <div class="af-card af-card--contatti">
            <div class="af-title"><span class="af-icon"><i class="fas fa-users"></i></span>{{ $section['is_total'] ? 'Contatti totali' : 'Contatti' }}</div>
            <div class="af-value" data-fcount="{{ $section['contatti'] }}">{{ $fmtIt($section['contatti']) }}</div>
            <div class="af-sub">{{ $section['is_total'] || $isSpecial ? 'Interviste avviate' : 'Contatti del ' . $scopeName }}</div>

            {{-- Split device solo se il questionario registra il dispositivo (non e' un campo di sistema Primis) --}}
            @if(($device['mobile'] + $device['desktop']) > 0)
                <div class="af-bar">
                    <div class="af-seg" style="--c: #f59e0b; width: {{ $device['mobile_pct'] }}%"
                         data-bs-toggle="tooltip" title="Mobile: {{ $fmtIt($device['mobile_pct'], 1) }}%"></div>
                    <div class="af-seg" style="--c: #2563eb; width: {{ $device['desktop_pct'] }}%"
                         data-bs-toggle="tooltip" title="Desktop: {{ $fmtIt($device['desktop_pct'], 1) }}%"></div>
                    @if($device['altro'] > 0)
                        <div class="af-seg" style="--c: #cbd5e1; width: {{ $device['altro_pct'] }}%"
                             data-bs-toggle="tooltip" title="Altro/non rilevato: {{ $fmtIt($device['altro_pct'], 1) }}%"></div>
                    @endif
                </div>
                <div class="af-device">
                    <span style="--c: #f59e0b"><i class="fas fa-mobile-screen-button"></i>{{ $fmtIt($device['mobile_pct'], 1) }}%</span>
                    <span style="--c: #2563eb"><i class="fas fa-desktop"></i>{{ $fmtIt($device['desktop_pct'], 1) }}%</span>
                    <i class="fas fa-circle-info af-device-info" data-bs-toggle="tooltip" data-bs-html="true"
                       data-bs-custom-class="fc-question-tooltip"
                       title="Da quale dispositivo i contatti hanno avviato l'intervista.<br>Mobile = smartphone/tablet, Desktop = computer."></i>
                </div>
            @endif
        </div>

        <div class="af-card af-card--ir">
            <div class="af-title"><span class="af-icon"><i class="fas fa-percent"></i></span>Incidence Rate</div>
            <div class="af-value"><span data-fcount="{{ $section['ir'] }}" data-decimals="2">{{ $fmtIt($section['ir'], 2) }}</span>%</div>
            <div class="af-sub">{{ $section['is_total'] ? 'IR della ricerca' : ($isSpecial ? 'IR di queste interviste' : 'IR del ' . $scopeName) }}</div>
            <div class="af-bar"><div class="af-seg" style="--c: #7c3aed; width: {{ min(100, max(0, $section['ir'])) }}%"></div></div>
        </div>
    </div>

    {{-- Distribuzione esiti --}}
    <div class="af-card af-dist">
        <div class="af-dist-head">
            <span class="af-title">Distribuzione esiti</span>
            <span class="af-sub">{{ $fmtIt($section['contatti']) }} contatti</span>
        </div>

        <div class="af-bar af-bar--big">
            @foreach ($outcomeKeys as $k)
                @if(($section['perc'][$k] ?? 0) > 0)
                    <div class="af-seg af-k-{{ $k }}" style="width: {{ $section['perc'][$k] }}%"
                         data-bs-toggle="tooltip" title="{{ $outcomeLabels[$k] }}: {{ $fmtIt($section['perc'][$k], 1) }}%"></div>
                @endif
            @endforeach
        </div>

        <div class="af-tiles">
            @foreach ($outcomeKeys as $k)
                @php $tilePct = (float) ($section['perc'][$k] ?? 0); @endphp
                <div class="af-tile af-k-{{ $k }} {{ empty($section['counts'][$k]) ? 'is-zero' : '' }}" style="--i: {{ $loop->index }}">
                    <div class="af-gauge">
                        <svg viewBox="0 0 100 100" aria-hidden="true">
                            <circle class="af-gauge-track" cx="50" cy="50" r="43"/>
                            @if($tilePct > 0)
                                <circle class="af-gauge-value" cx="50" cy="50" r="43" pathLength="100" style="--pct: {{ min(100, $tilePct) }}"/>
                            @endif
                        </svg>
                        <i class="{{ $outcomeIcons[$k] }}"></i>
                    </div>
                    <span class="af-tile-value" data-fcount="{{ (int) ($section['counts'][$k] ?? 0) }}">{{ $fmtIt($section['counts'][$k] ?? 0) }}</span>
                    <span class="af-tile-pct">{{ $fmtIt($tilePct, 1) }}%</span>
                    <span class="af-tile-label">{{ $outcomeLabels[$k] }}</span>
                </div>
            @endforeach
        </div>
    </div>

</div>
