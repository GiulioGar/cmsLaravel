{{-- Una condizione Cint (qualificazione o condizione di quota): $q (OpportunityPresenter::condition) --}}
<div class="cxo-cond">
    <div class="cxo-cond-q">
        @if($q['known'])
            <strong>{{ $q['text'] ?: $q['name'] }}</strong>
            <small>{{ $q['name'] }} · domanda {{ $q['question_id'] }}</small>
        @else
            <strong>Domanda {{ $q['question_id'] !== null ? $q['question_id'] : '?' }}</strong>
            <small class="cxo-unknown">non riconosciuta dalla Lookup: codice originale</small>
        @endif
    </div>
    <div class="cxo-cond-v">
        @if($q['operator'] && $q['count'] > 1 && !$q['summary'])<span class="cxo-op">{{ $q['operator'] === 'OR' ? 'una tra' : ($q['operator'] === 'AND' ? 'tutte' : $q['operator']) }}</span>@endif
        @if($q['summary'])
            <span class="cxo-val cxo-val--strong">{{ $q['summary'] }}</span>
        @else
            @foreach($q['values'] as $v)
                <span class="cxo-val {{ $v['text'] === null ? 'cxo-val--code' : '' }}" title="Precode {{ $v['code'] }}">{{ $v['text'] !== null ? $v['text'] : $v['code'] }}</span>
            @endforeach
            @if(count($q['more']))
                <details class="cxo-more">
                    <summary>altri {{ count($q['more']) }}</summary>
                    @foreach($q['more'] as $v)
                        <span class="cxo-val {{ $v['text'] === null ? 'cxo-val--code' : '' }}" title="Precode {{ $v['code'] }}">{{ $v['text'] !== null ? $v['text'] : $v['code'] }}</span>
                    @endforeach
                </details>
            @endif
            @if(!$q['count'])<span class="cxo-note">nessun valore</span>@endif
        @endif
    </div>
</div>
