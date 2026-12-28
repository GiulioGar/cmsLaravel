{{-- Conferma d'invio di un campione esportato: $b (CintSampleBatchService::find). Non invia email. --}}
@php
    $num = function ($v) { return number_format((float) $v, 0, ',', '.'); };
    $hours = app(\App\Services\CintExchange\CintInviteStartService::class)->validHours();
@endphp
<form class="cxb-confirm" data-cxb-confirm-form="{{ $b['id'] }}">
    <strong>Conferma invio del campione #{{ $b['id'] }}</strong>
    <p><i class="bi bi-envelope-slash"></i> <b>Questa funzione non invia email.</b> Abilita gli inviti: va usata <b>immediatamente prima</b> di inviare le email con il mailer, così i link funzionano già dal primo clic.</p>
    <ul>
        <li>Vengono abilitati tutti gli inviti del campione: {{ $num($b['reserved']) }} su {{ $num($b['surveys_count']) }} {{ $b['surveys_count'] === 1 ? 'sondaggio' : 'sondaggi' }}.</li>
        <li>Prima della conferma i link vengono rifiutati; dopo valgono {{ $num($hours) }} ore.</li>
        <li>Tieni già pronto nel mailer il file esportato: dopo la conferma non puoi esportare di nuovo il campione.</li>
        <li>La conferma non si può annullare: gli iscritti risultano invitati anche se poi le email non vengono inviate.</li>
    </ul>
    @if($b['surveys_closed'] > 0)
        <p class="cxb-confirm-warn"><i class="bi bi-exclamation-triangle"></i> {{ $b['surveys_closed'] === 1 ? '1 sondaggio del campione non è più aperto' : $num($b['surveys_closed']) . ' sondaggi del campione non sono più aperti' }}: i relativi link non daranno accesso. Valutalo prima di inviare le email.</p>
    @endif
    @if(!\App\Services\CintExchange\CintRedirectVerifier::SIGNATURE_SCHEME_CONFIRMED)
        <p class="cxb-confirm-warn"><i class="bi bi-lock"></i> L'accesso ai sondaggi è ancora bloccato in attesa del collaudo: anche dopo la conferma i link non daranno accesso, ma le ore di validità iniziano a decorrere.</p>
    @endif
    <label><input type="checkbox" name="conferma" value="1" required> Confermo: il file è pronto nel mailer e sto per inviare subito le email di questo campione.</label>
    <div class="cxb-confirm-actions">
        <button type="submit" class="cx-btn"><i class="bi bi-send-check"></i> Conferma invio</button>
        <button type="button" class="cxo-link-btn" data-cxb-confirm-close="{{ $b['id'] }}">Chiudi senza confermare</button>
    </div>
</form>
