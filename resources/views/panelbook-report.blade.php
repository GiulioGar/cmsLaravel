{{-- Report Panelbook in formato A4: si salva come PDF dalla finestra di stampa del browser.
     Pagina autonoma (senza layout), grafici in HTML/SVG: nessuna libreria sul server. --}}
@php
    $isTarget = $target !== null;
    $d = $data;
    $p = function ($v, $dec = 1) { return number_format($v, $dec, ',', '.') . '%'; };
    $n = function ($v) { return number_format($v, 0, ',', '.'); };

    $ageColors = ['u18' => '#2f6b27', 'a1824' => '#5FA352', 'a2534' => '#8cc47f', 'a3544' => '#c3dfbc',
        'a4554' => '#4b5563', 'a5565' => '#9ca3af', 'o65' => '#d6dbe1', 'nd' => '#e8b04a'];
    $genderIcons = [2 => 'fa-solid fa-person-dress', 1 => 'fa-solid fa-person', 0 => 'fa-solid fa-user'];
    $genders = collect($d['genders'])->keyBy('id');

    $isExtra = function ($r) { return in_array($r['id'], ['unclassified', 'missing'], true); };
    $areas = collect($d['areas'])->reject($isExtra)->sortBy('id')->values()->merge(collect($d['areas'])->filter($isExtra)->values());
    $regions = collect($d['regions']);
    $regionMax = $regions->reject($isExtra)->max('pct') ?: 0;
    $ranked = collect($d['provinces'])->reject($isExtra)->values();
    $topProvinces = $ranked->take(10)->filter(function ($r) { return $r['count'] > 0; });
    $provinceMax = $topProvinces->max('pct') ?: 0;
    $otherProvinces = max(0, $d['total'] - $topProvinces->sum('count') - collect($d['provinces'])->filter($isExtra)->sum('count'));
    $otherPct = $d['total'] > 0 ? $otherProvinces * 100 / $d['total'] : 0;
    $ageMax = collect($d['ages'])->max('pct') ?: 0;

    $targetPages = $isTarget ? collect() : collect($targets)->sortByDesc('members')->values()->chunk(24);
    $pages = $isTarget ? 2 : 2 + $targetPages->count();
    $title = $isTarget ? $target['name'] : 'Panoramica generale';
    $fileName = 'Panelbook_' . ($isTarget ? \Illuminate\Support\Str::slug($target['name'], '_') : 'panoramica') . '_' . date('Y-m-d');
@endphp
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $fileName }}</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="{{ asset('css/panelbook-report.css') }}?v={{ @filemtime(public_path('css/panelbook-report.css')) }}">
</head>
<body>

<div class="toolbar">
    <span><strong>Report pronto.</strong> Nella finestra di stampa scegli <strong>Salva come PDF</strong>.</span>
    <button type="button" onclick="window.print()"><i class="fa-solid fa-file-pdf"></i> Stampa / Salva PDF</button>
</div>

{{-- ================= Pagina 1 ================= --}}
<section class="sheet">
    @include('partials.panelbook-report-header', ['title' => $title, 'subtitle' => $isTarget ? 'Report target' : 'Composizione del panel', 'icon' => $isTarget ? $target['iconClass'] : 'fa-solid fa-users'])

    <div class="kpis">
        @if($isTarget)
            <div class="kpi kpi--main"><span>% sul panel</span><strong>{{ $p($target['sharePct']) }}</strong><small>{{ $n($d['total']) }} panelisti su {{ $n($target['panelTotal']) }}</small></div>
        @else
            <div class="kpi"><span>Panel totale</span><strong>{{ $n($d['total']) }}</strong><small>panelisti attivi e confermati</small></div>
        @endif
        <div class="kpi {{ $isTarget ? '' : 'kpi--main' }}"><span>Utenti attivi</span><strong>{{ $p($d['activePct']) }}</strong><small>{{ $isTarget ? 'del target' : 'del panel' }} · più di 1 azione</small></div>
        @foreach([2, 1] as $gid)
            <div class="kpi"><span><i class="{{ $genderIcons[$gid] }}"></i> {{ $genders[$gid]['label'] }}</span><strong>{{ $p($genders[$gid]['pct']) }}</strong><small>{{ $isTarget ? 'del target' : 'del panel' }}</small></div>
        @endforeach
    </div>

    @if($isTarget && $d['total'] === 0)
        <div class="empty">Nessun panelista attivo e confermato appartiene a questo target.</div>
    @else
    <h2><i class="fa-solid fa-location-dot"></i> Area geografica</h2>
    <div class="box area">
        <div class="area-map">@include('partials.panelbook-italy-map')</div>
        <table class="bars">
            @foreach($areas as $r)
                <tr class="{{ $isExtra($r) ? 'extra' : '' }}">
                    <th><i class="dot {{ $isExtra($r) ? 'dot-x' : 'pb-map-area-' . $r['id'] }}"></i>{{ $r['label'] }}</th>
                    <td class="track"><span><span style="width: {{ $r['pct'] }}%"></span></span></td>
                    <td class="val">{{ $p($r['pct']) }}</td>
                </tr>
            @endforeach
        </table>
    </div>

    <h2><i class="fa-solid fa-venus-mars"></i> Età e genere <em>fasce d'età all'interno di ciascun sesso</em></h2>
    <div class="box donuts">
        @foreach([2, 1] as $gid)
            <div class="donut">
                <svg viewBox="0 0 42 42">
                    <circle cx="21" cy="21" r="15.915" fill="none" stroke="#eef1f5" stroke-width="6"></circle>
                    @php $acc = 0; @endphp
                    @foreach($genders[$gid]['ages'] as $a)
                        @if($a['pct'] > 0)
                            <circle cx="21" cy="21" r="15.915" fill="none" stroke="{{ $ageColors[$a['id']] }}" stroke-width="6"
                                    stroke-dasharray="{{ $a['pct'] }} {{ 100 - $a['pct'] }}" stroke-dashoffset="{{ 25 - $acc }}"></circle>
                            @php $acc += $a['pct']; @endphp
                        @endif
                    @endforeach
                </svg>
                <div class="donut-center"><i class="{{ $genderIcons[$gid] }}"></i><strong>{{ $p($genders[$gid]['pct']) }}</strong><span>{{ $genders[$gid]['label'] }}</span></div>
            </div>
        @endforeach
        <table class="agetab">
            <thead><tr><th>Fascia d'età</th><th>Donne</th><th>Uomini</th></tr></thead>
            <tbody>
            @foreach($d['ages'] as $i => $a)
                <tr><th><i class="dot" style="background: {{ $ageColors[$a['id']] }}"></i>{{ $a['label'] }}</th>
                    <td>{{ $p($genders[2]['ages'][$i]['pct']) }}</td><td>{{ $p($genders[1]['ages'][$i]['pct']) }}</td></tr>
            @endforeach
            </tbody>
        </table>
    </div>

    <h2><i class="fa-solid fa-cake-candles"></i> Distribuzione per età <em>{{ $isTarget ? 'sul totale del target' : 'sul totale del panel' }}</em></h2>
    <div class="box columns">
        @foreach($d['ages'] as $a)
            <div class="column">
                <div class="column-area"><div class="column-bar" style="height: {{ $ageMax > 0 ? round($a['pct'] / $ageMax * 100, 2) : 0 }}%"><b>{{ $p($a['pct']) }}</b></div></div>
                <span>{{ $a['label'] }}</span>
            </div>
        @endforeach
    </div>
    @endif

    @include('partials.panelbook-report-footer', ['page' => 1, 'pages' => $pages])
</section>

{{-- ================= Pagina 2: territorio ================= --}}
<section class="sheet">
    @include('partials.panelbook-report-header', ['title' => $title, 'subtitle' => $isTarget ? 'Territorio e incrocio età × sesso' : 'Distribuzione territoriale', 'icon' => $isTarget ? $target['iconClass'] : 'fa-solid fa-map-location-dot'])

    <div class="split">
        <div>
            <h2><i class="fa-solid fa-map"></i> Regioni</h2>
            <table class="bars bars--geo">
                @foreach($regions as $r)
                    <tr class="{{ $isExtra($r) ? 'extra' : '' }}">
                        <th>{{ $r['label'] }}</th>
                        <td class="track"><span><span style="width: {{ $regionMax > 0 ? min(100, $r['pct'] / $regionMax * 100) : 0 }}%"></span></span></td>
                        <td class="val">{{ $p($r['pct']) }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
        <div>
            <h2><i class="fa-solid fa-map-pin"></i> Prime 10 Province</h2>
            <table class="bars bars--geo">
                @forelse($topProvinces as $r)
                    <tr>
                        <th>{{ $r['label'] }}</th>
                        <td class="track"><span><span style="width: {{ $provinceMax > 0 ? $r['pct'] / $provinceMax * 100 : 0 }}%"></span></span></td>
                        <td class="val">{{ $p($r['pct']) }}</td>
                    </tr>
                @empty
                    <tr><th>Nessun dato</th></tr>
                @endforelse
                @if($otherPct > 0)
                    <tr class="extra"><th>Altre province</th><td></td><td class="val">{{ $p($otherPct) }}</td></tr>
                @endif
                @foreach(collect($d['provinces'])->filter($isExtra) as $r)
                    <tr class="extra"><th>{{ $r['label'] }}</th><td></td><td class="val">{{ $p($r['pct']) }}</td></tr>
                @endforeach
            </table>
        </div>
    </div>

    @if($isTarget && $d['total'] > 0)
        @foreach(['pct' => ['Dentro ogni sesso', 'ogni riga somma al 100%'], 'pctTotal' => ['Su tutto il target', 'tutte le celle insieme sommano al 100%']] as $mode => $label)
            <h2><i class="fa-solid fa-table-cells"></i> Età × sesso · {{ $label[0] }} <em>{{ $label[1] }}</em></h2>
            <table class="cross">
                <thead><tr><th></th>@foreach($d['ages'] as $a)<th>{{ $a['label'] }}</th>@endforeach</tr></thead>
                <tbody>
                @foreach($d['genders'] as $g)
                    <tr class="g{{ $g['id'] }}">
                        <th><i class="{{ $genderIcons[$g['id']] }}"></i> {{ $g['label'] }}</th>
                        @foreach($g['ages'] as $a)
                            <td><b>{{ $p($a[$mode]) }}</b><span><span style="width: {{ $a[$mode] }}%"></span></span></td>
                        @endforeach
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endforeach
    @endif

    @include('partials.panelbook-report-footer', ['page' => 2, 'pages' => $pages])
</section>

{{-- ================= Elenco target (solo panoramica) ================= --}}
@foreach($targetPages as $index => $chunk)
<section class="sheet">
    @include('partials.panelbook-report-header', ['title' => $title, 'subtitle' => 'Target disponibili (' . count($targets) . ')', 'icon' => 'fa-solid fa-bullseye'])

    <table class="targets">
        <thead><tr><th>Target</th><th></th><th>% sul panel</th><th>% attivi</th></tr></thead>
        <tbody>
        @php $targetMax = collect($targets)->max('members') ?: 0; @endphp
        @foreach($chunk as $t)
            <tr>
                <th><div><i class="{{ $t['iconClass'] }}"></i><span>{{ $t['name'] }}</span></div></th>
                <td class="track"><span><span style="width: {{ $targetMax > 0 ? $t['members'] / $targetMax * 100 : 0 }}%"></span></span></td>
                <td class="val">{{ $p($d['total'] > 0 ? $t['members'] * 100 / $d['total'] : 0) }}</td>
                <td>{{ $t['members'] > 0 ? $p($t['active'] * 100 / $t['members']) : '–' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <p class="note">% sul panel: quota dei {{ $n($d['total']) }} panelisti che appartiene al target; un panelista può appartenere a più target. % attivi: calcolata sui panelisti del singolo target.</p>

    @include('partials.panelbook-report-footer', ['page' => 3 + $index, 'pages' => $pages])
</section>
@endforeach

<script>
    // la stampa parte quando font e icone sono caricati
    window.addEventListener('load', function () {
        (document.fonts ? document.fonts.ready : Promise.resolve()).then(function () {
            setTimeout(function () { window.print(); }, 300);
        });
    });
</script>
</body>
</html>
