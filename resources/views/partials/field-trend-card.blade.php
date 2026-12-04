{{-- Card "Andamento giornaliero": $sfx distingue le copie per paese --}}
<div class="card fc-chart-card-v2 h-100">
    <div class="fc-chart-head-v2">
        <div>
            <div class="fc-afield-eyebrow">Trend @include('partials.field-country-tag')</div>
            <div class="fc-afield-title" style="font-size:1rem">Andamento giornaliero</div>
        </div>

        @if($hasDailySeries)
            <ul class="nav nav-pills fc-mini-tabs" id="daily-nav{{ $sfx }}">
                @foreach ($dailySeriesByPanel as $seriesName => $series)
                    @if(!empty($series))
                        <li class="nav-item">
                            <a class="nav-link fc-mini-tab-link {{ $loop->first ? 'active' : '' }}"
                               data-bs-toggle="pill" href="#daily-tab-{{ $loop->index }}{{ $sfx }}">{{ $seriesName }}</a>
                        </li>
                    @endif
                @endforeach
            </ul>
        @endif
    </div>

    <div class="card-body">
        @if($hasDailySeries)
            <div class="tab-content">
                @foreach ($dailySeriesByPanel as $seriesName => $series)
                    @if(!empty($series))
                        <div class="tab-pane fade {{ $loop->first ? 'show active' : '' }}" id="daily-tab-{{ $loop->index }}{{ $sfx }}">
                            <div class="fc-daily-chart" id="chart-daily-{{ \Illuminate\Support\Str::slug($seriesName, '-') }}{{ $sfx }}"></div>
                        </div>
                    @endif
                @endforeach
            </div>
        @else
            <div class="fc-empty-card">
                <div class="fc-empty-icon"><i class="fas fa-chart-line"></i></div>
                <div class="fc-empty-title">Nessun dato giornaliero disponibile</div>
                <div class="fc-empty-subtitle">Quando arriveranno i primi contatti vedrai qui l'andamento nel tempo.</div>
            </div>
        @endif
    </div>
</div>
