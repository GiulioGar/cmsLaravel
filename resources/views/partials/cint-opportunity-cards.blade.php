{{-- Schede opportunita' Cint: $cards (OpportunityPresenter::card), $page (LengthAwarePaginator) --}}
@php
    $num = function ($v, $dec = 0) { return number_format((float) $v, $dec, ',', '.'); };
    $min = function ($v) use ($num) { return $num($v, floor($v) == $v ? 0 : 1) . ' min'; };
    $pct = function ($v) use ($num) { return $num($v, $v < 10 ? 1 : 0) . '%'; }; // stessa regola della modale
@endphp

@if(!count($cards))
    <div class="cx-section">
        <div class="cx-empty">
            <div class="cx-empty-icon"><i class="bi bi-inbox"></i></div>
            @if($page->total() === 0 && $page->currentPage() === 1)
                <strong>Nessuna opportunità corrisponde ai filtri</strong>
                <p>Modifica la ricerca o azzera i filtri. I sondaggi arrivano dal Feed Cint e vengono aggiornati automaticamente dal webhook.</p>
            @else
                <strong>Pagina vuota</strong>
                <p>Torna alla prima pagina dei risultati.</p>
            @endif
        </div>
    </div>
@else
    <div class="cxo-grid">
        @foreach($cards as $c)
            @php $t = $c['target']; @endphp
            <article class="cxo-card {{ $c['live'] ? '' : 'is-closed' }}">
                <header class="cxo-card-head">
                    <div class="cxo-card-titles">
                        <div class="cxo-account" title="{{ $c['account'] }}"><i class="bi bi-building"></i> {{ $c['account'] ?: 'Committente non indicato' }}</div>
                        <h3 class="cxo-name">{{ $c['name'] ?: 'Sondaggio senza nome' }}</h3>
                        <div class="cxo-id">ID {{ $c['id'] }}</div>
                    </div>
                    @if($c['live'])
                        <span class="cx-pill cx-pill--ok"><i class="bi bi-broadcast"></i> Attivo</span>
                    @else
                        <span class="cx-pill cx-pill--muted"><i class="bi bi-stop-circle"></i> Chiuso</span>
                    @endif
                </header>

                <div class="cxo-target">
                    <span class="cxo-chip"><i class="bi bi-calendar3"></i> {{ $t['age'] ?: 'Età: nessun vincolo' }}</span>
                    <span class="cxo-chip"><i class="bi bi-gender-ambiguous"></i> {{ $t['gender'] ?: 'Genere: nessun vincolo' }}</span>
                    @if($t['area'])
                        <span class="cxo-chip cxo-chip--wide"><i class="bi bi-geo-alt"></i> {{ $t['area'] }}</span>
                    @endif
                    @if($t['others'] > 0)
                        <span class="cxo-chip cxo-chip--muted">+{{ $t['others'] }} {{ $t['others'] === 1 ? 'altro criterio' : 'altri criteri' }}</span>
                    @endif
                </div>

                <div class="cxo-money">
                    <div>
                        <span class="cxo-label">RPI</span>
                        <strong class="cxo-rpi">{{ $c['rpi'] !== null ? $num($c['rpi'], 2) : '–' }}</strong>
                        <span class="cxo-currency">{{ $c['currency'] }}</span>
                    </div>
                    <div class="cxo-loi">
                        <span class="cxo-label">Durata</span>
                        <strong>{{ $c['loi_bid'] !== null ? $min($c['loi_bid']) : '–' }}</strong>
                        <small>{{ $c['loi_median'] !== null ? 'mediana reale ' . $min($c['loi_median']) : 'dichiarata' }}</small>
                    </div>
                </div>

                <div class="cxo-stats">
                    <div class="cxo-stat" title="Incidenza stimata dal committente al momento della richiesta">
                        <span class="cxo-label">Incidenza dichiarata</span>
                        <strong>{{ $c['ir_bid'] !== null ? $num($c['ir_bid'], 0) . '%' : '–' }}</strong>
                        <small>stima del committente</small>
                    </div>
                    <div class="cxo-stat" title="Quota di chi completa dopo essersi qualificato, misurata da Cint su tutti i fornitori">
                        <span class="cxo-label">Conversione Cint</span>
                        <strong>{{ $c['conversion'] !== null ? $pct($c['conversion']) : '–' }}</strong>
                        <small>misurata su tutti i fornitori</small>
                    </div>
                    <div class="cxo-stat" title="{{ $c['calc_type'] === 'prescreens' ? 'Conta gli ingressi nel questionario del cliente (prescreen), non le complete: non va corretta con la conversione' : 'Complete ancora disponibili per noi, entro la nostra allocazione' }}">
                        <span class="cxo-label">Disponibilità</span>
                        <strong>{{ $c['remaining'] !== null ? $num($c['remaining']) : '–' }}</strong>
                        <small class="cxo-calc cxo-calc--{{ $c['calc_type'] ?: 'na' }}">{{ $c['calc_label'] ?: 'unità non indicata' }}</small>
                    </div>
                </div>

                <footer class="cxo-card-foot">
                    <span class="cxo-updated">
                        @if($c['updated_at'])<i class="bi bi-clock"></i> {{ $c['updated_at']->format('d/m H:i') }}@endif
                    </span>
                    <button type="button" class="cxo-btn-detail" data-cxo-detail="{{ $c['id'] }}" data-cxo-account="{{ $c['account'] }}">
                        <i class="bi bi-layout-text-sidebar-reverse"></i> Dettagli e campione
                    </button>
                </footer>
            </article>
        @endforeach
    </div>

    @if($page->lastPage() > 1)
        @php
            $cur = $page->currentPage();
            $last = $page->lastPage();
            $pages = array_unique(array_filter([1, $cur - 2, $cur - 1, $cur, $cur + 1, $cur + 2, $last], function ($p) use ($last) { return $p >= 1 && $p <= $last; }));
            sort($pages);
        @endphp
        <nav class="cxo-pager" aria-label="Pagine opportunità">
            <span class="cxo-pager-info">{{ $num($page->firstItem()) }}–{{ $num($page->lastItem()) }} di {{ $num($page->total()) }}</span>
            <ul class="pagination mb-0">
                <li class="page-item {{ $cur <= 1 ? 'disabled' : '' }}"><button type="button" class="page-link" data-cxo-page="{{ $cur - 1 }}" aria-label="Precedente">&laquo;</button></li>
                @php $prev = 0; @endphp
                @foreach($pages as $p)
                    @if($p - $prev > 1)<li class="page-item disabled"><span class="page-link">…</span></li>@endif
                    <li class="page-item {{ $p === $cur ? 'active' : '' }}"><button type="button" class="page-link" data-cxo-page="{{ $p }}">{{ $p }}</button></li>
                    @php $prev = $p; @endphp
                @endforeach
                <li class="page-item {{ $cur >= $last ? 'disabled' : '' }}"><button type="button" class="page-link" data-cxo-page="{{ $cur + 1 }}" aria-label="Successiva">&raquo;</button></li>
            </ul>
        </nav>
    @else
        <div class="cxo-pager"><span class="cxo-pager-info">{{ $num($page->total()) }} {{ $page->total() === 1 ? 'sondaggio' : 'sondaggi' }}</span></div>
    @endif
@endif
