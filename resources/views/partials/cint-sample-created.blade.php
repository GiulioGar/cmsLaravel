{{-- Campione appena preparato: $b (CintSampleBatchService::find), $minutes --}}
@php $num = function ($v) { return number_format((float) $v, 0, ',', '.'); }; @endphp
<div class="cxo-sample-banner cxo-sample-banner--ok cxs-created">
    <i class="bi bi-check2-circle"></i>
    <div>
        <strong>Campione #{{ $b['id'] }} preparato</strong>
        <p>{{ $num($b['invites_count']) }} iscritti prenotati su {{ $num($b['surveys_count']) }} opportunità.
            La prenotazione scade alle {{ \App\Services\CintExchange\CintClock::display($b['expires_at'], 'H:i') }} ({{ $minutes }} minuti): finché resta attiva, questi iscritti non entrano in altri campioni Cint.</p>
        <p class="cxs-small">Nessun invito è stato inviato. Dai campioni puoi esportare il file per il mailer e, immediatamente prima di inviare le email, confermare l'invio.</p>
        <button type="button" class="cxo-link-btn" data-cxb-open><i class="bi bi-box-seam"></i> Vai ai campioni</button>
    </div>
</div>
