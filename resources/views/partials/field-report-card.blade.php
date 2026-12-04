{{-- "Report giornaliero": $sfx distingue le copie per paese --}}
<div class="custom-tab-container-modern fc-report-card h-100">
    <!-- Nav Tabs -->
    @if(!empty($dataSummaryByPanel))
        <ul class="nav custom-nav-tabs-modern" id="date-nav{{ $sfx }}">
            @if(count($dataSummaryByPanel) == 1)
                <li class="nav-item">
                    <a class="nav-link active modern-tab-link" id="tot-date-tab{{ $sfx }}" data-bs-toggle="pill" href="#tab-date-0{{ $sfx }}">
                        <i class="fas fa-calendar-alt me-2"></i> TOT
                    </a>
                </li>
            @else
                @foreach ($dataSummaryByPanel as $panelName => $summaryData)
                    <li class="nav-item">
                        <a class="nav-link modern-tab-link {{ $loop->first ? 'active' : '' }}"
                           id="tab-date-{{ $loop->index }}-nav{{ $sfx }}"
                           data-bs-toggle="pill"
                           href="#tab-date-{{ $loop->index }}{{ $sfx }}">
                            <i class="fas fa-calendar-day me-2"></i> {{ $panelName }}
                        </a>
                    </li>
                @endforeach
            @endif
        </ul>
    @endif

    <!-- Tab Content -->
    <div class="tab-content custom-tab-content-modern">
        <br/>
        @if(empty($dataSummaryByPanel))
            <div class="fc-empty-state fc-empty-state--report">
                <div class="fc-empty-robot">
                    <i class="fa-solid fa-robot"></i>
                </div>
                <div class="fc-empty-title">Report giornaliero in attesa</div>
                <div class="fc-empty-subtitle">Al momento non ci sono interviste da conteggiare.</div>
            </div>
        @endif

        @foreach ($dataSummaryByPanel as $panelName => $summaryData)
            <div class="tab-pane fade {{ $loop->first ? 'show active' : '' }}"
                 id="tab-date-{{ $loop->index }}{{ $sfx }}">
                <h4 class="tab-title text-center">Report giornaliero - {{ $panelName }} @include('partials.field-country-tag')</h4>

                <div class="table-responsive" style="max-height: 400px; overflow-y: auto;">
                    <table class="table table-hover table-striped custom-table-modern fc-report-table-compact text-center">
                        <thead class="table-dark sticky-top">
                            <tr>
                                <th>Giorno</th>
                                <th>Contatti</th>
                                <th>Complete</th>
                                <th>Non in target</th>
                                <th>Quotafull</th>
                                <th>Bloccate</th>
                                <th>Bad Quality</th>
                                <th>IR (%)</th>
                                <th>LOI (Media)</th>
                            </tr>
                        </thead>
                        <tbody>
                        @php
                            // Convertiamo in array con ordine già decrescente (tu fai krsort nel controller)
                            $rows = $summaryData;
                            $rowKeys = array_keys($rows);
                        @endphp

                        @forelse ($rowKeys as $i => $date)
                            @php
                                $stats = $rows[$date];

                                // ==== IR (come già fai) ====
                                $badQualityDay = $stats['bad_quality'] ?? 0;
                                $sospese = $stats['contatti'] - ($stats['non_target'] + $stats['quotafull'] + $stats['complete'] + $stats['bloccate'] + $badQualityDay);
                                $denominator = $stats['contatti'] - $sospese - $stats['quotafull'] - $stats['bloccate'];
                                $ir = ($denominator > 0) ? round(($stats['complete'] / $denominator) * 100, 2) : 0;

                                // ==== LOI (minuti) ====
                                $loiValue = (isset($stats['total_duration']) && $stats['complete'] > 0)
                                    ? round(($stats['total_duration'] / $stats['complete']) / 60, 1)
                                    : null;

                                $loi = ($loiValue !== null) ? ($loiValue . " min.") : 'N/A';

                                // ==== Delta vs giorno precedente (solo se esiste riga successiva) ====
                                $showTrend = false;
                                $irTrendIcon = null;  $irTrendClass = null;
                                $loiTrendIcon = null; $loiTrendClass = null;

                                // Prendiamo "ieri" come la riga successiva (dato che siamo in ordine decrescente)
                                if (isset($rowKeys[$i + 1])) {
                                    $prevDate = $rowKeys[$i + 1];
                                    $prev = $rows[$prevDate];

                                    // IR prev
                                    $prevBadQuality = $prev['bad_quality'] ?? 0;
                                    $prevSospese = $prev['contatti'] - ($prev['non_target'] + $prev['quotafull'] + $prev['complete'] + $prev['bloccate'] + $prevBadQuality);
                                    $prevDen = $prev['contatti'] - $prevSospese - $prev['quotafull'] - $prev['bloccate'];
                                    $prevIr = ($prevDen > 0) ? round(($prev['complete'] / $prevDen) * 100, 2) : 0;

                                    // LOI prev
                                    $prevLoiValue = (isset($prev['total_duration']) && $prev['complete'] > 0)
                                        ? round(($prev['total_duration'] / $prev['complete']) / 60, 1)
                                        : null;

                                    // Mostriamo trend solo se entrambi i giorni hanno valori "validi"
                                    // (IR ha sempre valore numerico, LOI è valido solo se complete>0)
                                    $showTrend = true;

                                    // IR trend: su = rosso, giu = verde, uguale = giallo
                                    if ($ir > $prevIr) { $irTrendIcon = '▲'; $irTrendClass = 'trend-up'; }
                                    elseif ($ir < $prevIr) { $irTrendIcon = '▼'; $irTrendClass = 'trend-down'; }
                                    else { $irTrendIcon = '='; $irTrendClass = 'trend-eq'; }

                                    // LOI trend solo se LOI valido oggi e ieri
                                    if ($loiValue !== null && $prevLoiValue !== null) {
                                        if ($loiValue > $prevLoiValue) { $loiTrendIcon = '▲'; $loiTrendClass = 'trend-up'; }
                                        elseif ($loiValue < $prevLoiValue) { $loiTrendIcon = '▼'; $loiTrendClass = 'trend-down'; }
                                        else { $loiTrendIcon = '='; $loiTrendClass = 'trend-eq'; }
                                    } else {
                                        // se non abbiamo LOI valido, non mostriamo trend LOI
                                        $loiTrendIcon = null;
                                        $loiTrendClass = null;
                                    }
                                }
                            @endphp

                            <tr>
                                <td><strong>{{ \Carbon\Carbon::parse($date)->format('d/m/Y') }}</strong></td>
                                <td>{{ $stats['contatti'] }}</td>
                                <td class="text-success fw-bold">{{ $stats['complete'] }}</td>
                                <td class="text-warning fw-bold">{{ $stats['non_target'] }}</td>
                                <td class="text-danger fw-bold">{{ $stats['quotafull'] }}</td>
                                <td class="text-danger fw-bold">{{ $stats['bloccate'] }}</td>
                                <td class="fw-bold" style="color:#991b1b;">{{ $stats['bad_quality'] ?? 0 }}</td>

                                <td class="text-primary fw-bold">
                                    {{ $ir }}%
                                    @if($showTrend && $irTrendIcon)
                                        <span class="trend-badge {{ $irTrendClass }}">{{ $irTrendIcon }}</span>
                                    @endif
                                </td>

                                <td>
                                    {{ $loi }}
                                    @if($showTrend && $loiTrendIcon)
                                        <span class="trend-badge {{ $loiTrendClass }}">{{ $loiTrendIcon }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="p-0 border-0">
                                    <div class="fc-empty-state fc-empty-state--compact">
                                        <div class="fc-empty-robot">
                                            <i class="fa-solid fa-robot"></i>
                                        </div>
                                        <div class="fc-empty-title">Nessun dato giornaliero disponibile</div>
                                        <div class="fc-empty-subtitle">Al momento non ci sono interviste da conteggiare.</div>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>

            </div>
        @endforeach
    </div>
</div>
