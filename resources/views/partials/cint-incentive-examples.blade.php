{{-- Anteprima incentivo: $examples (CintExchangeController::incentiveExamples) --}}
<div class="cx-example cx-example--head">
    <span>RPI</span><span>In euro</span><span>Bytes</span><span>Residuo per complete</span>
</div>
@foreach($examples as $ex)
    <div class="cx-example {{ $ex['bytes'] !== null && !$ex['eligible'] ? 'is-ko' : '' }}">
        <span>{{ $ex['rpi'] }}</span>
        <span>{{ $ex['rpi_eur'] ?: '–' }}</span>
        <span>
            @if($ex['bytes'] === null)
                n.d.
            @else
                <strong>{{ $ex['bytes'] }}</strong>
                @if(!$ex['eligible'])<small>non idonea</small>@elseif($ex['capped'])<small>al massimo</small>@endif
            @endif
        </span>
        <span>{{ $ex['margin'] ?: '–' }}</span>
    </div>
@endforeach
@php $notice = collect($examples)->first(function ($e) { return $e['bytes'] === null; }); @endphp
@if($notice)
    <p class="cx-example-note"><i class="bi bi-exclamation-circle"></i> {{ $notice['message'] }}</p>
@endif
