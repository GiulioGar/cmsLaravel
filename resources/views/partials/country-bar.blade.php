{{-- Selettore paese delle ricerche multicountry (gestito da field-countries.js) --}}
<div class="fco-bar mb-3">
    <div class="fco-flags" role="group" aria-label="Paese visualizzato">
        <span class="fco-flags-thumb" aria-hidden="true"></span>
        <button type="button" class="fco-flag-btn {{ $selected === '' ? 'is-active' : '' }}" data-fco-scope="total" aria-pressed="{{ $selected === '' ? 'true' : 'false' }}">
            <i class="fas fa-globe"></i><span>Totale</span>
        </button>
        @foreach ($countries as $c)
            <button type="button" class="fco-flag-btn {{ $selected === $c['code'] ? 'is-active' : '' }}" data-fco-scope="{{ $c['code'] }}"
                    data-fco-flag="{{ $c['flag'] }}" aria-pressed="{{ $selected === $c['code'] ? 'true' : 'false' }}">
                <span class="fi fi-{{ $c['flag'] }} fco-flag"></span><span>{{ $c['name'] }}</span>
            </button>
        @endforeach
    </div>
</div>
