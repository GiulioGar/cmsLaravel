{{-- Risposte di chi esce: stesso markup di table() in public/js/exit-filter.js --}}
<div class="xf-table" role="table">
    <div class="xf-tr xf-th" role="row"><span role="columnheader">Risposta</span><span role="columnheader">{{ ucfirst($word) }}</span><span role="columnheader">%</span></div>
    @foreach($rows as $row)
        @if(isset($row['head']))
            <p class="xf-sub">{{ $row['head'] }}</p>
        @else
            <div class="xf-tr{{ $row['hot'] ? ' is-hot' : '' }}" role="row" style="--v:{{ round(100 * $row['share'], 1) }}%">
                <span class="xf-label" role="cell">@foreach($row['labels'] as $label)<span>{{ $label }}</span>@endforeach</span>
                <b role="cell">{{ App\Services\PanoramicaDigestService::num($row['n']) }}</b>
                <em role="cell">{{ App\Services\PanoramicaDigestService::pct($row['share']) }}</em>
            </div>
        @endif
    @endforeach
    @if($note !== '')<p class="xf-sub">{{ $note }}</p>@endif
</div>
