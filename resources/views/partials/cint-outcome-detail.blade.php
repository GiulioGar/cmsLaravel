{{-- Modale: sessione e comunicazioni ricevute. $d (CintOutcomeBrowser::detail) --}}
@php
    $browser = \App\Services\CintExchange\CintOutcomeBrowser::class;
    $clock = \App\Services\CintExchange\CintClock::class;
    $s = $d['session'];
@endphp
<div class="cxo-box">
    <h4><i class="bi bi-person-badge"></i> Sessione</h4>
    <dl class="cxo-dl">
        <div><dt>Sessione Cint</dt><dd>{{ $s->respondent_id }}</dd></div>
        <div><dt>Survey</dt><dd>{{ $s->survey_id ?: 'non assegnata' }}{{ $s->account_name ? ' · ' . $s->account_name : '' }}{{ $s->survey_name ? ' · ' . $s->survey_name : '' }}</dd></div>
        <div><dt>Iscritto</dt><dd>@include('partials.cint-outcome-cell', ['cell' => 'uid', 'r' => $s]) <span class="cxs-muted">· {{ $browser::IDENTITY_LABELS[$s->identity_status] ?? $s->identity_status }}</span></dd></div>
        <div><dt>Ultimo esito Cint</dt><dd>@include('partials.cint-outcome-cell', ['cell' => 'cint', 'r' => $s])</dd></div>
        <div><dt>Esito Millebytes</dt><dd>@include('partials.cint-outcome-cell', ['cell' => 'local', 'r' => $s]) {{ $s->outcome_at ? $clock::display($s->outcome_at) : '' }}</dd></div>
        <div><dt>Bytes accreditati</dt><dd>@include('partials.cint-outcome-cell', ['cell' => 'bytes', 'r' => $s]) {{ $s->credited_at ? $clock::display($s->credited_at) : '' }}</dd></div>
        @if($s->sent_at)<div><dt>Invito inviato</dt><dd>{{ $clock::display($s->sent_at) }}</dd></div>@endif
    </dl>
</div>

<div class="cxo-box">
    <h4><i class="bi bi-chat-left-text"></i> Comunicazioni ricevute <span class="cxo-count">{{ $d['total'] }}</span></h4>
    @if($d['total'] > count($d['events']))<p class="cxo-note">Sono mostrate le {{ count($d['events']) }} più recenti.</p>@endif
    <ol class="cxe-events">
        @foreach($d['events'] as $e)
            @php $state = $browser::REVIEW_STATUS_LABELS[(int) $e->review_status] ?? null; @endphp
            <li class="cxe-event {{ $d['case_id'] === (int) $e->id ? 'is-case' : '' }}">
                <div class="cxe-event-date">
                    <strong>{{ $clock::display($e->received_at, 'd/m/Y') }}</strong>
                    <span>{{ $clock::display($e->received_at, 'H:i:s') }}</span>
                </div>
                <div class="cxe-event-body">
                    <div class="cxe-event-head">
                        @include('partials.cint-outcome-cell', ['cell' => 'cint', 'r' => $e])
                        @if($e->out_of_order)<span class="cx-pill cxo-pill-xs cx-pill--todo">Fuori ordine</span>@endif
                        @if($e->reconciliation)<span class="cx-pill cxo-pill-xs cx-pill--{{ $e->reconciliation === 'negative' ? 'ko' : 'ok' }}">Rettifica {{ $e->reconciliation === 'negative' ? 'negativa' : 'positiva' }}</span>@endif
                    </div>
                    @if($e->reconciliation_reason)<p>Motivo Cint: {{ $e->reconciliation_reason }}</p>@endif
                    @if($state)
                        <p><strong>Caso #{{ $e->id }}: {{ $browser::REVIEW_TYPES[$e->review_type][0] ?? $e->review_type }}</strong>
                            <span class="cx-pill cxo-pill-xs cx-pill--{{ $state[1] }}">{{ $state[0] }}</span>
                            @if((int) $e->review_status === 1) fino al {{ $clock::display($e->review_due_at) }}@elseif($e->reviewed_at) il {{ $clock::display($e->reviewed_at) }}@endif
                        </p>
                    @endif
                    <small>
                        Ultima attività dell'iscritto: {{ $e->last_date ? $clock::display($e->last_date, 'd/m/Y H:i:s') : 'non indicata' }}
                        @if($e->revenue_value !== null) · RPI {{ number_format((float) $e->revenue_value, 2, ',', '.') }} {{ $e->revenue_currency }}@endif
                        @if($e->receive_count > 1) · ricevuta {{ $e->receive_count }} volte, l'ultima il {{ $clock::display($e->last_received_at) }}@endif
                        @if($e->identity_status !== 'matched') · {{ $browser::IDENTITY_LABELS[$e->identity_status] ?? $e->identity_status }}@endif
                    </small>
                </div>
            </li>
        @endforeach
    </ol>
</div>
