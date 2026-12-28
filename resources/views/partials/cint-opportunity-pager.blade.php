{{-- Paginazione delle liste Cint: $page (LengthAwarePaginator), $pagerLabels facoltativo [singolare, plurale] --}}
@php $pagerLabels = $pagerLabels ?? ['sondaggio', 'sondaggi']; @endphp
@php $num = function ($v, $dec = 0) { return number_format((float) $v, $dec, ',', '.'); }; @endphp
@if($page->lastPage() > 1)
    @php
        $cur = $page->currentPage();
        $last = $page->lastPage();
        $pages = array_unique(array_filter([1, $cur - 2, $cur - 1, $cur, $cur + 1, $cur + 2, $last], function ($p) use ($last) { return $p >= 1 && $p <= $last; }));
        sort($pages);
    @endphp
    <nav class="cxo-pager" aria-label="Pagine: {{ $pagerLabels[1] }}">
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
    <div class="cxo-pager"><span class="cxo-pager-info">{{ $num($page->total()) }} {{ $pagerLabels[$page->total() === 1 ? 0 : 1] }}</span></div>
@endif
