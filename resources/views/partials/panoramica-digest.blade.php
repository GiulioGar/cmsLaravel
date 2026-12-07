{{-- Sintesi del field (Panoramica): messaggi costruiti da PanoramicaDigestService.
     Le domande citate sono pulsanti che aprono il dettaglio (panoramica.js).
     Il testo del messaggio e' composto senza spazi tra le parti: la
     punteggiatura e' gia' dentro le parti di testo. --}}
@php use Illuminate\Support\Str; @endphp
@foreach($digest as $message)
    @php
        $html = '';
        foreach ($message['parts'] as $part) {
            if (isset($part['q'])) {
                $qText = Str::limit($part['text'], 70, '…');
                $tip = $qText !== $part['text']
                    ? ' data-bs-toggle="tooltip" data-bs-custom-class="pn-text-tooltip" title="' . e($part['text']) . '"'
                    : '';
                $html .= '<button type="button" class="pn-dg-q" data-dg-question="' . (int) $part['q'] . '"' . $tip . '>'
                    . '<b>' . e($part['code']) . '</b>'
                    . ($qText !== '' ? '<span>«' . e($qText) . '»</span>' : '')
                    . '</button>';
            } elseif (isset($part['a'])) {
                $html .= '<span class="pn-dg-answer">«' . e(Str::limit($part['a'], 80, '…')) . '»</span>';
            } elseif (isset($part['b'])) {
                $html .= '<b>' . e($part['b']) . '</b>';
            } else {
                $html .= e($part['t']);
            }
        }
    @endphp
    <div class="pn-dg-msg pn-dg-msg--{{ $message['tone'] }}">
        @if($message['icon'] === 'ai')
            @include('partials.panoramica-ai-icon', ['class' => 'pn-dg-msg-icon pn-ai-icon--sm'])
        @else
            <span class="pn-dg-msg-icon"><i class="{{ $message['icon'] }}"></i></span>
        @endif
        <div class="pn-dg-bubble">{!! $html !!}</div>
    </div>
@endforeach
