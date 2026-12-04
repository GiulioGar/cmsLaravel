{{-- Modale "Dettagli per paese" delle ricerche multicountry ($summary da MulticountryService::summarize) --}}
@php
    $nf = function ($n, $dec = 0) { return number_format((float) $n, $dec, ',', '.'); };
    $total = $summary['total'];
    $unassigned = $summary['unassigned'];
    $countries = $summary['countries'];
    $nCountries = count($countries);
    $totalPct = $total['pct'] ?? 0;
    $outcomes = [
        'complete' => 'Complete', 'non_target' => 'Non in target', 'over_quota' => 'Quotafull',
        'sospese' => 'Sospese', 'bloccate' => 'Bloccate', 'bad_quality' => 'Bad quality',
    ];
    $shareRows = $countries;
    if ($unassigned['complete'] > 0) {
        $shareRows[] = $unassigned;
    }
    $tableRows = $countries;
    if ($unassigned['contatti'] > 0) {
        $tableRows[] = $unassigned;
    }
@endphp

<div class="modal fade fco-modal" id="fcoModal" tabindex="-1" aria-labelledby="fcoModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">

      <div class="fco-header">
        <div>
          <div class="fco-eyebrow">Multicountry</div>
          <div class="fco-title" id="fcoModalTitle">Dettagli per paese</div>
        </div>
        <div class="fco-header-end">
          <span class="fco-chip {{ $summary['reached'] === $nCountries ? 'fco-chip--ok' : 'fco-chip--run' }}">
            <i class="fas {{ $summary['reached'] === $nCountries ? 'fa-circle-check' : 'fa-flag-checkered' }}"></i>
            {{ $summary['reached'] }} {{ $summary['reached'] === 1 ? 'paese' : 'paesi' }} su {{ $nCountries }} a obiettivo
          </span>
          <div class="btn-group btn-group-sm fco-switch" role="group" aria-label="Vista">
            <button type="button" class="btn active" data-fco-view="charts"><i class="fas fa-chart-column me-1"></i>Grafici</button>
            <button type="button" class="btn" data-fco-view="table"><i class="fas fa-table me-1"></i>Tabella</button>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
        </div>
      </div>

      <div class="modal-body fco-body">

        {{-- KPI complessivi --}}
        <div class="fco-kpis">
          <div class="fco-kpi fco-kpi--hero">
            <div class="fco-kpi-label">Complete totali</div>
            <div class="fco-hero">{{ $nf($total['complete']) }} <span class="fco-hero-goal">/ {{ $nf($total['goal']) }}</span></div>
            <div class="fco-meter {{ $total['reached'] ? 'is-reached' : '' }}"><span style="width: {{ min(100, $totalPct) }}%"></span></div>
            <div class="fco-kpi-sub">{{ $totalPct }}% dell'obiettivo ·
              {{ $total['over_goal'] > 0 ? $nf($total['over_goal']) . ' oltre' : 'mancano ' . $nf($total['missing_goal']) }}</div>
          </div>
          <div class="fco-kpi">
            <div class="fco-kpi-label">Contatti</div>
            <div class="fco-kpi-value">{{ $nf($total['contatti']) }}</div>
            <div class="fco-kpi-sub">Redemption {{ $nf($total['redemption'], 1) }}%</div>
          </div>
          <div class="fco-kpi" data-bs-toggle="tooltip" title="Complete su contatti, esclusi sospese, bloccate e quotafull">
            <div class="fco-kpi-label">IR</div>
            <div class="fco-kpi-value">{{ $nf($total['ir'], 1) }}%</div>
            <div class="fco-kpi-sub">Durata mediana {{ $total['median_minutes'] !== null ? $nf($total['median_minutes'], 1) . ' min' : '—' }}</div>
          </div>
          <div class="fco-kpi">
            <div class="fco-kpi-label">Non assegnato</div>
            <div class="fco-kpi-value">{{ $nf($unassigned['contatti']) }}</div>
            <div class="fco-kpi-sub">contatti · {{ $nf($unassigned['complete']) }} complete (nel totale)</div>
          </div>
        </div>

        @if($summary['unmapped'] || $summary['interactive_abroad'] > 0)
          <div class="fco-alert">
            <i class="fas fa-triangle-exclamation"></i>
            <div>
              @if($summary['unmapped'])
                <div>Valori di <strong>{{ $summary['variable'] }}</strong> senza paese:
                  {{ implode(', ', array_map(function ($v, $n) use ($nf) { return $v . ' (' . $nf($n) . ')'; }, array_keys($summary['unmapped']), $summary['unmapped'])) }}.
                  Si assegnano dalla modifica della ricerca.</div>
              @endif
              @if($summary['interactive_abroad'] > 0)
                <div>{{ $nf($summary['interactive_abroad']) }} interviste del panel Interactive risultano fuori dall'Italia.</div>
              @endif
            </div>
          </div>
        @endif

        <div data-fco-panel="charts">

          {{-- Ripartizione delle complete --}}
          @if($total['complete'] > 0)
            <div class="fco-section-title">Ripartizione delle complete</div>
            <div class="fco-share" role="img"
                 aria-label="{{ implode(', ', array_map(function ($r) use ($nf) { return $r['name'] . ' ' . $nf($r['share'], 1) . '%'; }, $shareRows)) }}">
              @foreach($shareRows as $row)
                @if($row['complete'] > 0)
                  <span class="fco-share-seg" style="flex-grow: {{ $row['complete'] }}; background: {{ $row['color'] }}" tabindex="0"
                        data-bs-toggle="tooltip" title="{{ $row['name'] }}: {{ $nf($row['complete']) }} complete ({{ $nf($row['share'], 1) }}%)">
                    @if($row['share'] >= 7)<span class="fco-share-label">{{ $nf($row['share'], 0) }}%</span>@endif
                  </span>
                @endif
              @endforeach
            </div>
            <div class="fco-legend">
              @foreach($shareRows as $row)
                <span class="fco-legend-item"><i style="background: {{ $row['color'] }}"></i>{{ $row['name'] }}</span>
              @endforeach
            </div>
          @endif

          {{-- Una scheda per paese --}}
          <div class="fco-grid">
            @foreach($countries as $c)
              <article class="fco-country" style="--fco-series: {{ $c['color'] }}">
                <header class="fco-country-head">
                  <span class="fi fi-{{ $c['flag'] }} fco-flag"></span>
                  <span class="fco-country-name">{{ $c['name'] }}</span>
                  @if($c['reached'])
                    <span class="fco-chip fco-chip--ok"><i class="fas fa-circle-check"></i>Obiettivo raggiunto</span>
                  @elseif($c['goal'] > 0)
                    <span class="fco-chip fco-chip--run"><i class="fas fa-hourglass-half"></i>In corso</span>
                  @else
                    <span class="fco-chip fco-chip--none"><i class="fas fa-minus"></i>Senza obiettivo</span>
                  @endif
                </header>

                <div class="fco-country-main">
                  <div class="fco-country-pct">{{ $c['pct'] !== null ? $c['pct'] . '%' : '—' }}</div>
                  <div class="fco-country-count">
                    <strong>{{ $nf($c['complete']) }}</strong> / {{ $nf($c['goal']) }}
                    <span>{{ $c['over_goal'] > 0 ? '+' . $nf($c['over_goal']) . ' oltre' : ($c['reached'] ? 'in pari' : 'mancano ' . $nf($c['missing_goal'])) }}</span>
                  </div>
                </div>
                <div class="fco-meter {{ $c['reached'] ? 'is-reached' : '' }}"><span style="width: {{ min(100, (int) $c['pct']) }}%"></span></div>

                <dl class="fco-stats">
                  <div><dt>Contatti</dt><dd>{{ $nf($c['contatti']) }}</dd></div>
                  <div><dt>Redemption</dt><dd>{{ $nf($c['redemption'], 1) }}%</dd></div>
                  <div><dt>IR</dt><dd>{{ $nf($c['ir'], 1) }}%</dd></div>
                  <div><dt>Durata mediana</dt><dd>{{ $c['median_minutes'] !== null ? $nf($c['median_minutes'], 1) . ' min' : '—' }}</dd></div>
                  @if(!empty($summary['has_costs']))
                    <div class="fco-stat-wide"><dt>Costo</dt><dd data-fco-cost="{{ $c['code'] }}">{{ \App\Services\MulticountryService::formatCost($c) }}</dd></div>
                  @endif
                </dl>

                @if($c['contatti'] > 0)
                  <div class="fco-outcomes" aria-label="Esiti dei contatti">
                    @foreach($outcomes as $key => $label)
                      @if($c[$key] > 0)
                        <span class="fco-outcome fc-dist-seg fc-dist-{{ $key }}" style="flex-grow: {{ $c[$key] }}" tabindex="0"
                              data-bs-toggle="tooltip" title="{{ $label }}: {{ $nf($c[$key]) }} ({{ $nf($c[$key] / $c['contatti'] * 100, 1) }}%)"></span>
                      @endif
                    @endforeach
                  </div>
                @endif
              </article>
            @endforeach
          </div>

          <div class="fco-legend fco-legend--outcomes">
            <span class="fco-legend-title">Esiti dei contatti:</span>
            @foreach($outcomes as $key => $label)
              @if($total[$key] > 0)
                <span class="fco-legend-item"><i class="fc-dist-dot fc-dist-{{ $key }}"></i>{{ $label }}</span>
              @endif
            @endforeach
          </div>

          @if(count($summary['trend']['dates']) > 1)
            <div class="fco-section-title">Complete cumulate nel tempo</div>
            <div id="fcoTrend" class="fco-trend"></div>
          @endif
        </div>

        <div data-fco-panel="table" hidden>
          <div class="table-responsive">
            <table class="table table-sm align-middle fco-table mb-0">
              <thead>
                <tr>
                  <th>Paese</th><th>Contatti</th><th>Complete</th><th>Obiettivo</th><th>Avanzamento</th>
                  <th>Redemption</th><th>IR</th><th>Durata mediana</th>
                  @if(!empty($summary['has_costs']))<th>Costo</th>@endif
                  <th>Non in target</th><th>Quotafull</th><th>Sospese</th><th>Bloccate</th><th>Bad quality</th>
                </tr>
              </thead>
              <tbody>
                @foreach(array_merge($tableRows, [$total]) as $r)
                  <tr class="{{ $loop->last ? 'fco-table-total' : '' }}">
                    <td>@if($r['flag'])<span class="fi fi-{{ $r['flag'] }} fco-flag me-1"></span>@endif{{ $r['name'] }}</td>
                    <td>{{ $nf($r['contatti']) }}</td>
                    <td>{{ $nf($r['complete']) }}</td>
                    <td>{{ $r['goal'] > 0 ? $nf($r['goal']) : '—' }}</td>
                    <td>{{ $r['pct'] !== null ? $r['pct'] . '%' : '—' }}</td>
                    <td>{{ $nf($r['redemption'], 1) }}%</td>
                    <td>{{ $nf($r['ir'], 1) }}%</td>
                    <td>{{ $r['median_minutes'] !== null ? $nf($r['median_minutes'], 1) . ' min' : '—' }}</td>
                    @if(!empty($summary['has_costs']))
                      <td @if($r['code']) data-fco-cost="{{ $r['code'] }}" @endif>{{ $r['code'] ? \App\Services\MulticountryService::formatCost($r) : '—' }}</td>
                    @endif
                    <td>{{ $nf($r['non_target']) }}</td>
                    <td>{{ $nf($r['over_quota']) }}</td>
                    <td>{{ $nf($r['sospese']) }}</td>
                    <td>{{ $nf($r['bloccate']) }}</td>
                    <td>{{ $nf($r['bad_quality']) }}</td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        </div>

      </div>
    </div>
  </div>
</div>
