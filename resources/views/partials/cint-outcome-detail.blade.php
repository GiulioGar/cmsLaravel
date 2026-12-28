{{-- Modale: sessione e comunicazioni ricevute. $d (CintOutcomeBrowser::detail) --}}
@php
    $browser = \App\Services\CintExchange\CintOutcomeBrowser::class;
    $clock = \App\Services\CintExchange\CintClock::class;
    $s = $d['session'];
    $store = \App\Services\CintExchange\CintRespondentOutcomeStore::class;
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
        @if($d['history'])
            <div><dt>Associazione precedente</dt><dd><a class="cxe-uid" href="{{ route('user.profile', $d['history']->user_id) }}" title="Apri il profilo dell'iscritto">{{ $d['history']->user_id }}</a>
                · invito #{{ $d['history']->id }}, accreditato{{ $d['history']->credited_at ? ' il ' . $clock::display($d['history']->credited_at) : '' }}.
                <span class="cxs-muted">Ricavata dai messaggi precedenti della stessa sessione: la rettifica non identifica l'iscritto.</span></dd></div>
        @endif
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
                            @if((int) $e->review_status === 1) fino al {{ $clock::display($e->review_due_at) }}@elseif((int) $e->review_status > 2 && $e->reviewed_at) il {{ $clock::display($e->reviewed_at) }}@endif
                        </p>
                        @if((int) $e->review_status === 3)
                            <p>Motivazione: <strong>{{ $store::resolutionLabel($e->review_resolution) }}</strong> · chiusa da {{ $e->operator_name ?: 'operatore ' . $e->reviewed_by }}</p>
                            <p class="cxe-review-note">{{ $e->review_note }}</p>
                        @endif
                        @php $authorized = (int) $e->review_status === 2 && $e->review_resolution === $store::RESOLUTION_AUTHORIZED; @endphp
                        @if($authorized)
                            <p>Accredito autorizzato da <strong>{{ $e->operator_name ?: 'operatore ' . $e->reviewed_by }}</strong> il {{ $clock::display($e->reviewed_at) }}, caso non ancora chiuso.</p>
                            <p class="cxe-review-note">{{ $e->review_note }}</p>
                        @endif
                        @if(isset($credits[$e->id]) && !$credits[$e->id]['ok'])
                            <p class="cxe-credit-no"><i class="bi bi-slash-circle"></i> Accredito non autorizzabile: {{ \App\Services\CintExchange\CintManualCreditService::REASONS[$credits[$e->id]['reason']] }}</p>
                        @elseif(isset($credits[$e->id]))
                            @php $bytes = number_format($credits[$e->id]['bytes'], 0, ',', '.'); @endphp
                            <details class="cxe-close" data-cxe-credit-box="{{ $e->id }}">
                                <summary>Autorizza accredito</summary>
                                <form data-cxe-review-form="{{ $e->id }}" data-cxe-action="accredita" autocomplete="off">
                                    <p>Verranno accreditati <strong>{{ $bytes }} Bytes</strong> a <strong>{{ $credits[$e->id]['user_id'] }}</strong>, l'incentivo stabilito nel campione. Poi il caso verrà chiuso.</p>
                                    <label for="cxeCreditNote{{ $e->id }}">Nota (obbligatoria)</label>
                                    <textarea id="cxeCreditNote{{ $e->id }}" name="nota" class="form-control" rows="3" maxlength="{{ $store::NOTE_MAX_AUTHORIZATION }}" required></textarea>
                                    <div class="form-check cxe-confirm">
                                        <input type="checkbox" class="form-check-input" id="cxeConfirm{{ $e->id }}" name="conferma" required>
                                        <label class="form-check-label" for="cxeConfirm{{ $e->id }}">Confermo l'accredito di {{ $bytes }} Bytes a {{ $credits[$e->id]['user_id'] }}</label>
                                    </div>
                                    <div class="cx-field-error" data-cxe-review-error role="alert"></div>
                                    <div class="cxe-close-foot">
                                        <button type="submit" class="cx-btn cx-btn--inline"><i class="bi bi-coin"></i> Autorizza accredito</button>
                                        <span>L'operazione non si può annullare.</span>
                                    </div>
                                </form>
                            </details>
                        @endif
                        @if($canClose && (int) $e->review_status === 2)
                            <details class="cxe-close" data-cxe-close-box="{{ $e->id }}">
                                <summary>Chiudi verifica</summary>
                                <form data-cxe-review-form="{{ $e->id }}" data-cxe-action="chiudi" autocomplete="off">
                                    <label for="cxeReason{{ $e->id }}">Motivazione</label>
                                    <select id="cxeReason{{ $e->id }}" name="motivazione" class="form-select" required>
                                        <option value="">Scegli una motivazione</option>
                                        @foreach($store::RESOLUTIONS as $k => $label)
                                            @php $off = $k === $store::RESOLUTION_ALREADY_CREDITED && (int) $e->credit_status !== 2; @endphp
                                            <option value="{{ $k }}" @if($off) disabled @endif>{{ $label }}{{ $off ? ($e->credit_status === null ? ' (iscritto non identificato)' : ' (Bytes non accreditati)') : '' }}</option>
                                        @endforeach
                                    </select>
                                    <label for="cxeNote{{ $e->id }}">Nota (obbligatoria)</label>
                                    <textarea id="cxeNote{{ $e->id }}" name="nota" class="form-control" rows="3" maxlength="{{ $authorized ? $store::NOTE_MAX_AFTER_AUTHORIZATION : $store::NOTE_MAX }}" required></textarea>
                                    <div class="cx-field-error" data-cxe-review-error role="alert"></div>
                                    <div class="cxe-close-foot">
                                        <button type="submit" class="cx-btn cx-btn--inline"><i class="bi bi-check2-square"></i> Chiudi verifica</button>
                                        <span>La chiusura è definitiva e non modifica i Bytes.</span>
                                    </div>
                                </form>
                            </details>
                        @endif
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
