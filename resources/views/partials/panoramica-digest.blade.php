{{-- Sintesi del field (Panoramica), dati da PanoramicaDigestService.
     $word: 'persone', oppure 'interviste' quando ci sono anche interviste sintetiche o di collaudo.
     Schede per stato e domande cliccabili sono gestite da panoramica.js. --}}
@php
    use App\Services\PanoramicaDigestService as Digest;
    use Illuminate\Support\Str;
    $one = $word === 'persone' ? 'persona' : 'intervista';
    $count = function ($n) use ($word, $one) { return Digest::num($n) . ' ' . ($n === 1 ? $one : $word); };
    $code = function ($stop) {
        $q = $stop['question'];
        return $stop['label']['code'] . (!empty($q['context']) ? ' [' . $q['context'] . ']' : '');
    };
@endphp
@if($digest['files'] === 0)
    <p class="pn-dg-empty">Qui non ci sono ancora interviste. Appena arrivano ti racconto come sta andando il field.</p>
@else
    @php
        $files = $digest['files'];
        $complete = $digest['complete'];
        $doneOf100 = $digest['figures']['complete'] ?? 0;
    @endphp

    <section class="pn-dg-top">
        <div class="pn-dg-lead">
            <h3>
                @if($complete === 0)
                    Nessuna intervista è ancora arrivata in fondo
                @elseif($files < 100)
                    Su {{ $count($files) }}, <em>{{ Digest::num($complete) }}</em> {{ $complete === 1 ? 'è arrivata' : 'sono arrivate' }} in fondo
                @elseif($doneOf100 === 0)
                    Arriva in fondo meno di <em>1</em> {{ $one }} su 100
                @else
                    Su 100 {{ $word }} che iniziano, <em>{{ $doneOf100 }}</em> {{ $doneOf100 === 1 ? 'arriva' : 'arrivano' }} in fondo
                @endif
            </h3>
            <div class="pn-dg-people" role="img" aria-label="Esito di chi ha iniziato, in proporzione su 100 figure">
                @php $k = 0; @endphp
                @foreach($digest['figures'] as $key => $n)
                    @for($i = 0; $i < $n; $i++)
                        <svg class="is-{{ $key }}" style="--k:{{ $k++ }}" viewBox="0 0 12 22" aria-hidden="true"><circle cx="6" cy="3.6" r="3.2"/><path d="M6 8c-3 0-4.6 1.7-4.6 4.3v3c0 .8.6 1.3 1.4 1.3h.4l.4 3.8c.1.9.7 1.4 1.5 1.4h1.8c.8 0 1.4-.5 1.5-1.4l.4-3.8h.4c.8 0 1.4-.5 1.4-1.3v-3C10.600 9.700 9 8 6 8z"/></svg>
                    @endfor
                @endforeach
            </div>
            <p class="pn-dg-note">Ogni figura vale l'1% delle {{ Digest::num($files) }} interviste iniziate.</p>
        </div>
        <ul class="pn-dg-outcomes">
            @foreach($digest['outcomes'] as $key => $o)
                <li class="is-{{ $key }}">
                    <i class="{{ $o['icon'] }}"></i>
                    <span class="pn-dg-olabel"><b>{{ $o['label'] }}</b>{{ $o['help'] }}</span>
                    <span class="pn-dg-on">{{ Digest::num($o['n']) }}</span>
                    <span class="pn-dg-op">{{ Digest::pct($o['share']) }}</span>
                </li>
            @endforeach
        </ul>
    </section>

    @if($digest['statuses'])
        <div class="pn-dg-tabs" role="group" aria-label="Tipo di uscita">
            @foreach($digest['statuses'] as $key => $s)
                <button type="button" class="pn-dg-tab is-{{ $key }}" data-dg-tab="{{ $key }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">
                    <i class="{{ $s['icon'] }}"></i>{{ $s['label'] }} <b>{{ Digest::num($s['n']) }}</b>
                </button>
            @endforeach
        </div>

        @foreach($digest['statuses'] as $key => $s)
            @php
                $isFilter = in_array($key, App\Services\ExitFilterService::FILTERS, true);
                $top = $s['stops'] ? $s['stops'][array_search(true, array_column($s['stops'], 'top'), true)] : null;
                $n = $s['n'];
            @endphp
            <section class="is-{{ $key }}" data-dg-panel="{{ $key }}" @if(!$loop->first) hidden @endif>
                <div class="pn-dg-say">
                    @include('partials.panoramica-ai-icon', ['class' => 'pn-ai-icon--sm'])
                    <p>
                        {{ !empty($country) ? 'In questo paese' : 'Per questo studio' }} stiamo registrando circa {!! Digest::about($s['share']) !!} di {{ $s['noun'] }}: <b>{{ $count($n) }}</b> su {{ Digest::num($files) }}.
                        @if($top)
                            Ti mostro {{ $s['where'] }}.
                            @if(count($s['stops']) > 1)
                                La domanda che pesa di più è <button type="button" @if($top['question']) data-dg-question="{{ $top['qid'] }}" @else disabled @endif>{{ $code($top) }}</button>, con {{ $count($top['n']) }} ({{ Digest::pct($top['share']) }}).
                            @endif
                        @else
                            Non sappiamo però a quale domanda.
                        @endif
                    </p>
                </div>

                @foreach($s['stops'] as $stop)
                    @php
                        $q = $stop['question'];
                        // Fiume: 58 unita' su 92 sono tutte le uscite dello stato, qui restano quelle ancora da raccontare
                        $a = round(58 * $stop['left'] / $n, 1);
                        $t = round(max(1.6, 58 * $stop['n'] / $n), 1);
                        $b = $a + $t;
                        $h = round(min(16, max(2.4, $t)), 1);
                        $mid = $a + $t / 2;
                        $y = 11 + $h / 2;
                        $text = strcasecmp(trim($stop['label']['text']), trim($stop['label']['code'])) !== 0 ? $stop['label']['text'] : '';
                        $short = Str::limit($text, 150, '…');
                        $f = $stop['filter'];
                    @endphp
                    <div class="pn-dg-row">
                        <div class="pn-dg-flow" aria-hidden="true">
                            <i style="width: {{ round($a / 0.92, 2) }}%"></i>
                            <svg viewBox="0 0 92 92">
                                <path class="pn-dg-band" d="M{{ $a }} 0C{{ $a }} {{ 11 + $h }} {{ $a + 8 }} {{ 11 + $h }} 92 {{ 11 + $h }}L92 11C{{ $b + 6 }} 11 {{ $b }} 9 {{ $b }} 0Z"/>
                                <path class="pn-dg-dots" d="M{{ $mid }} 0C{{ $mid }} {{ $y }} {{ $mid + 7 }} {{ $y }} 92 {{ $y }}"/>
                            </svg>
                        </div>
                        <article class="pn-dg-stop{{ $stop['top'] && count($s['stops']) > 1 ? ' is-top' : '' }}{{ $isFilter ? '' : ' is-plain' }}">
                            <div class="pn-dg-head">
                                <p class="pn-dg-q" @if($short !== $text) data-bs-toggle="tooltip" data-bs-custom-class="pn-text-tooltip" title="{{ $text }}" @endif>
                                    @if($q)<button type="button" data-dg-question="{{ $stop['qid'] }}">{{ $code($stop) }}</button>@else<strong>{{ $code($stop) }}</strong>@endif{{ $short }}
                                </p>
                                <b>{{ Digest::num($stop['n']) }}</b>
                                <em>{{ Digest::pct($stop['share']) }}</em>
                            </div>
                            @if($isFilter && $f)
                                <div class="xf xf-{{ $key }}">
                                    <p class="xf-verb">{{ $f['title'] }}</p>
                                    @if($f['rows'])
                                        @include('partials.exit-filter-rows', ['rows' => $f['rows'], 'note' => $f['note'], 'word' => $word])
                                    @endif
                                </div>
                            @endif
                        </article>
                    </div>
                @endforeach

                @if($s['unplaced'] > 0 && $s['stops'])
                    <p class="pn-dg-note pn-dg-foot">Per {{ $count($s['unplaced']) }} non sappiamo a quale domanda.</p>
                @endif
            </section>
        @endforeach
    @endif
@endif
