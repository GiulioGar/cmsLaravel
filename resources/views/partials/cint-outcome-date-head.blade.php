{{-- Intestazione ordinabile della data: $label, $filters['dir'] --}}
<th scope="col" class="cxo-th-sort is-sorted" aria-sort="{{ $filters['dir'] === 'asc' ? 'ascending' : 'descending' }}">
    <button type="button" data-cxe-sort title="Inverti l'ordine">{{ $label }} <i class="bi {{ $filters['dir'] === 'asc' ? 'bi-sort-up' : 'bi-sort-down' }}"></i></button>
</th>
