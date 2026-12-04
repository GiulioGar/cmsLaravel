{{-- La card del totale piu', nelle ricerche multicountry, una copia per paese scelta con le bandierine --}}
@if(empty($countryCards))
    @include($card, ['sfx' => '', 'countryTag' => null])
@else
    <div class="fco-scope" data-fco-pane="total">
        @include($card, ['sfx' => '', 'countryTag' => null])
    </div>
    @foreach ($countryCards as $code => $countryCard)
        <div class="fco-scope" data-fco-pane="{{ $code }}" hidden>
            @include($card, $countryCard + ['countryTag' => $countryCard])
        </div>
    @endforeach
@endif
