{{-- Metriche di "Andamento Field" per una sezione: totale, panel o paese ($section) --}}
@php $scopeName = $section['scope'] ?? 'panel'; @endphp
<div class="fc-afield-grid-v2">

    <div class="fc-afield-left-block">
        @if($section['is_total'] || !empty($section['has_goal']))
            @php
                $lastComplete = $fmtRelative($section['last_complete_at']);
                $lastActivity = $fmtRelative($section['last_activity_at']);
            @endphp
            <div class="fc-metric-card fc-metric-card-highlight fc-metric-card-tall">
                <div class="fc-metric-card-title">Avanzamento</div>
                <div class="fc-metric-card-main">
                    <div class="fc-metric-ring-visual" style="--ring-pct: {{ $section['pct'] }}">
                        <span>{{ $section['pct'] }}%</span>
                    </div>
                    <div>
                        <div class="fc-metric-card-value">{{ $fmtIt($section['complete']) }} / {{ $section['goal'] ? $fmtIt($section['goal']) : 'N/A' }}</div>
                        @if(!empty($section['over']))
                            <div class="fc-metric-card-sub">+{{ $fmtIt($section['over']) }} oltre l'obiettivo</div>
                        @elseif($section['missing'] !== null)
                            <div class="fc-metric-card-sub">Mancano {{ $fmtIt($section['missing']) }}</div>
                        @endif
                    </div>
                </div>

                @if($lastComplete || $lastActivity)
                    <div class="fc-afield-activity">
                        @if($lastComplete)
                            <div class="fc-afield-activity-row">
                                <div class="fc-afield-activity-label"><i class="fas fa-circle-check"></i>Ultima completa</div>
                                <div class="fc-afield-activity-value">{{ $lastComplete['date'] }} <span class="fc-afield-activity-rel">· {{ $lastComplete['relative'] }}</span></div>
                            </div>
                        @endif
                        @if($lastActivity)
                            <div class="fc-afield-activity-row">
                                <div class="fc-afield-activity-label"><i class="fas fa-bolt"></i>Ultima attività</div>
                                <div class="fc-afield-activity-value">{{ $lastActivity['date'] }} <span class="fc-afield-activity-rel">· {{ $lastActivity['relative'] }}</span></div>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        @else
            <div class="fc-metric-card fc-metric-card-highlight fc-metric-card-tall">
                <div class="fc-metric-card-title">
                    <span class="fc-metric-card-icon fc-dist-complete"><i class="fas fa-circle-check"></i></span>Complete
                </div>
                <div class="fc-metric-card-value fc-metric-card-value-xl">{{ $fmtIt($section['complete']) }}</div>
                <div class="fc-metric-card-sub">Nessun obiettivo specifico per questo {{ $scopeName }}</div>
            </div>
        @endif

        <div class="fc-metric-card fc-metrics-stack">
            <div class="fc-metrics-stack-item">
                <div class="fc-metric-card-title">
                    <span class="fc-metric-card-icon fc-icon-contatti"><i class="fas fa-users"></i></span>
                    {{ $section['is_total'] ? 'Contatti totali' : 'Contatti' }}
                </div>
                <div class="fc-metric-card-value">{{ $fmtIt($section['contatti']) }}</div>
                <div class="fc-metric-card-sub">{{ $section['is_total'] ? 'Interviste avviate' : 'Contatti del ' . $scopeName }}</div>

                {{-- Split device solo se il questionario registra la variabile device= (non e' un campo di sistema Primis) --}}
                @if(($section['device']['mobile'] + $section['device']['desktop']) > 0)
                <div class="fc-device-split">
                    <div class="fc-device-split-bar">
                        <div class="fc-device-seg fc-device-seg-mobile" style="width: {{ $section['device']['mobile_pct'] }}%"
                             data-bs-toggle="tooltip" title="Mobile: {{ $fmtIt($section['device']['mobile_pct'], 1) }}%"></div>
                        <div class="fc-device-seg fc-device-seg-desktop" style="width: {{ $section['device']['desktop_pct'] }}%"
                             data-bs-toggle="tooltip" title="Desktop: {{ $fmtIt($section['device']['desktop_pct'], 1) }}%"></div>
                        @if($section['device']['altro'] > 0)
                            <div class="fc-device-seg fc-device-seg-altro" style="width: {{ $section['device']['altro_pct'] }}%"
                                 data-bs-toggle="tooltip" title="Altro/non rilevato: {{ $fmtIt($section['device']['altro_pct'], 1) }}%"></div>
                        @endif
                    </div>
                    <div class="fc-device-split-legend">
                        <span class="fc-device-legend-item fc-device-legend-mobile"><i class="fas fa-mobile-screen-button"></i>{{ $fmtIt($section['device']['mobile_pct'], 1) }}%</span>
                        <span class="fc-device-legend-item fc-device-legend-desktop"><i class="fas fa-desktop"></i>{{ $fmtIt($section['device']['desktop_pct'], 1) }}%</span>
                        <i class="fas fa-circle-info fc-device-info" data-bs-toggle="tooltip" data-bs-html="true"
                           data-bs-custom-class="fc-question-tooltip"
                           title="Da quale dispositivo i contatti hanno avviato l'intervista.<br>Mobile = smartphone/tablet, Desktop = computer."></i>
                    </div>
                </div>
                @endif
            </div>

            <div class="fc-metrics-stack-item fc-metrics-stack-item-bottom">
                <div class="fc-metric-card-title">
                    <span class="fc-metric-card-icon fc-icon-ir"><i class="fas fa-percent"></i></span>
                    Incidence Rate
                </div>
                <div class="fc-metric-card-value">{{ $fmtIt($section['ir'], 2) }}%</div>
                <div class="fc-metric-card-sub">{{ $section['is_total'] ? 'IR della ricerca' : 'IR del ' . $scopeName }}</div>
            </div>
        </div>
    </div>

    <div class="fc-afield-dist-card">
        <div class="fc-dist-head">
            <span>Distribuzione esiti</span>
            <span class="fc-dist-total">{{ $fmtIt($section['contatti']) }} contatti</span>
        </div>

        <div class="fc-dist-bar">
            @foreach ($outcomeKeys as $k)
                @if(($section['perc'][$k] ?? 0) > 0)
                    <div class="fc-dist-seg fc-dist-{{ $k }}" style="width: {{ $section['perc'][$k] }}%"
                         data-bs-toggle="tooltip" title="{{ $outcomeLabels[$k] }}: {{ $fmtIt($section['perc'][$k], 1) }}%"></div>
                @endif
            @endforeach
        </div>

        <div class="fc-dist-legend-v2">
            @foreach ($outcomeKeys as $k)
                <div class="fc-dist-legend-card fc-dist-card-{{ $k }} {{ $k === 'complete' ? 'is-highlight' : '' }}">
                    <div class="fc-dist-legend-card-title">
                        <span class="fc-dist-legend-icon fc-dist-{{ $k }}"><i class="{{ $outcomeIcons[$k] }}"></i></span>
                        {{ $outcomeLabels[$k] }}
                    </div>
                    <div class="fc-dist-legend-card-value">{{ $fmtIt($section['counts'][$k] ?? 0) }}</div>
                    <div class="fc-dist-legend-card-pct fc-dist-{{ $k }}">{{ $fmtIt($section['perc'][$k] ?? 0, 1) }}%</div>
                </div>
            @endforeach
        </div>
    </div>

</div>
