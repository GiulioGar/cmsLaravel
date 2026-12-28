{{-- Celle comuni a Esiti e Verifiche: $r (riga di CintOutcomeBrowser), $cell (survey | uid | cint | local | bytes) --}}
@php
    $browser = \App\Services\CintExchange\CintOutcomeBrowser::class;
    $reward = \App\Services\CintExchange\CintRewardService::class;
@endphp
@if($cell === 'survey')
    @if($r->survey_id)
        <strong>{{ $r->survey_id }}</strong>
        @if($r->account_name || $r->survey_name)<small>{{ implode(' · ', array_filter([$r->account_name, $r->survey_name])) }}</small>@endif
    @else
        <span class="cxo-na">non assegnata</span>
    @endif
@elseif($cell === 'uid')
    @if($r->user_id !== null)
        <a class="cxe-uid" href="{{ route('user.profile', $r->user_id) }}" title="Apri il profilo dell'iscritto">{{ $r->user_id }}</a>
    @else
        <span class="cxo-na" title="{{ $browser::IDENTITY_LABELS[$r->identity_status] ?? $r->identity_status }}">non identificato</span>
    @endif
@elseif($cell === 'cint')
    <span class="cx-pill cxo-pill-xs cx-pill--{{ $r->category === 'complete' ? 'ok' : ($r->category === 'unknown' ? 'todo' : 'muted') }}">{{ $browser::CATEGORIES[$r->category] ?? $r->category }}</span>
    <small class="cxe-codes" title="marketplace_status / client_status comunicati da Cint">codici {{ $r->marketplace_status }} / {{ $r->client_status }}</small>
@elseif($cell === 'local')
    @if($r->user_id === null)
        <span class="cxo-na">–</span>
    @elseif($r->local_outcome === null)
        <span class="cxo-na">non registrato</span>
    @else
        <span class="cx-pill cxo-pill-xs cx-pill--{{ (int) $r->local_outcome === 2 ? 'ok' : 'muted' }}">{{ $browser::LOCAL_OUTCOMES[(int) $r->local_outcome] ?? $r->local_outcome }}</span>
    @endif
@elseif($cell === 'bytes')
    @php $credit = $r->user_id !== null ? (int) $r->credit_status : null; @endphp
    @if($credit === $reward::STATUS_CREDITED)
        <strong>{{ $r->incentive_bytes !== null ? number_format($r->incentive_bytes, 0, ',', '.') : 'n.d.' }}</strong>
    @elseif($credit === $reward::STATUS_PROCESSING)
        <span class="cxo-na">in elaborazione</span>
    @elseif($credit === $reward::STATUS_REVIEW)
        <span class="cxo-econ-ko">da verificare</span>
    @else
        <span class="cxo-na">–</span>
    @endif
@endif
