@php
    $activeLabel = function ($active) {
        switch ((int) $active) {
            case 1: return 'Attivo';
            case 8: return 'Bannato/Sospeso';
            case 9: return 'Cancellato';
            default: return 'Non attivo';
        }
    };
    $anyFlag = collect($members)->contains(fn ($m) => $m['flag_ip'] || $m['flag_birth'] || $m['flag_city'] || $m['flag_reg_day'] || $m['flag_provenienza'] || $m['flag_pwd'] || $m['flag_paypal'] || $m['flag_gender_prov'] || $m['flag_points'] || $m['flag_email_alias']);

    $scoreColors = [
        'critico' => ['bg' => '#dc2626', 'fg' => '#fff'],
        'alto'    => ['bg' => '#ea580c', 'fg' => '#fff'],
        'medio'   => ['bg' => '#ca8a04', 'fg' => '#fff'],
        'basso'   => ['bg' => 'oklch(92% 0.006 250)', 'fg' => 'oklch(40% 0.02 250)'],
    ];
    $scoreLabelText = [
        'critico' => 'Rischio critico',
        'alto'    => 'Rischio alto',
        'medio'   => 'Rischio medio',
        'basso'   => 'Rischio basso',
    ];
    $sc = $scoreColors[$scoreLevel] ?? $scoreColors['basso'];
@endphp

<div style="display:flex;align-items:center;gap:16px;padding:14px 16px;margin-bottom:14px;border-radius:10px;background:oklch(98% 0.004 250);border:1px solid oklch(92% 0.006 250);">
    <div style="display:flex;flex-direction:column;align-items:center;justify-content:center;width:72px;height:72px;border-radius:50%;background:{{ $sc['bg'] }};color:{{ $sc['fg'] }};flex-shrink:0;">
        <div style="font-size:22px;font-weight:800;line-height:1;">{{ $score }}%</div>
    </div>
    <div>
        <div style="font-size:14px;font-weight:700;color:{{ $sc['bg'] }};">{{ $scoreLabelText[$scoreLevel] ?? 'Rischio basso' }} — probabilità che sia un account duplicato</div>
        @if(count($matchedSignals) > 0)
            <div style="font-size:12px;color:oklch(45% 0.02 250);margin-top:4px;">
                Segnali riscontrati: {{ implode(' · ', $matchedSignals) }}
            </div>
        @else
            <div style="font-size:12px;color:oklch(50% 0.02 250);margin-top:4px;">
                Nessun segnale anagrafico/forense condiviso oltre alla similarity delle risposte già individuata.
            </div>
        @endif
    </div>
</div>

@php
    $nInactiveMembers = collect($members)->filter(fn ($m) => $m['active'] !== null && (int) $m['active'] !== 1)->count();
@endphp

<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:12px;">
    <div style="font-size:12px;color:oklch(45% 0.02 250);">
        Dettaglio per utente — campi in <strong style="color:#b45309;">ambra</strong> = condivisi tra 2+ membri. Negli IP, <strong>stesso colore = stesso IP</strong> usato da membri diversi (passa il mouse per vedere con chi) — grigio = IP usato solo da questo utente.
        @if(!$anyFlag)
            <br><span style="color:oklch(50% 0.02 250);">Nessun segnale incrociato trovato oltre alla similarity delle risposte.</span>
        @endif
    </div>
    @if($nInactiveMembers > 0)
        <label style="display:flex;align-items:center;gap:6px;font-size:12px;color:oklch(45% 0.02 250);white-space:nowrap;cursor:pointer;">
            <input type="checkbox" id="pqGroupOnlyActive" onchange="
                var checked = this.checked;
                document.querySelectorAll('#pqGroupModalBody tr[data-active]').forEach(function (tr) {
                    var isActive = tr.getAttribute('data-active') === '1';
                    tr.style.display = (!checked || isActive) ? '' : 'none';
                });
            ">
            Mostra solo attivi <span style="color:oklch(55% 0.02 250);">({{ $nInactiveMembers }} bannati/sospesi/cancellati)</span>
        </label>
    @endif
</div>

<div style="overflow-x:auto;">
<table style="width:100%;border-collapse:collapse;font-size:12px;">
    <thead>
        <tr style="border-bottom:2px solid oklch(92% 0.006 250);background:oklch(98% 0.004 250);">
            <th style="padding:8px 12px;text-align:left;font-weight:600;color:oklch(45% 0.05 250);font-size:11px;text-transform:uppercase;letter-spacing:.04em;white-space:nowrap;">UID</th>
            <th style="padding:8px 12px;text-align:left;font-weight:600;color:oklch(45% 0.05 250);font-size:11px;text-transform:uppercase;letter-spacing:.04em;">Nome</th>
            <th style="padding:8px 12px;text-align:left;font-weight:600;color:oklch(45% 0.05 250);font-size:11px;text-transform:uppercase;letter-spacing:.04em;">Email</th>
            <th style="padding:8px 12px;text-align:left;font-weight:600;color:oklch(45% 0.05 250);font-size:11px;text-transform:uppercase;letter-spacing:.04em;">Città</th>
            <th style="padding:8px 12px;text-align:left;font-weight:600;color:oklch(45% 0.05 250);font-size:11px;text-transform:uppercase;letter-spacing:.04em;white-space:nowrap;">Nascita</th>
            <th style="padding:8px 12px;text-align:left;font-weight:600;color:oklch(45% 0.05 250);font-size:11px;text-transform:uppercase;letter-spacing:.04em;white-space:nowrap;">Registrazione</th>
            <th style="padding:8px 12px;text-align:left;font-weight:600;color:oklch(45% 0.05 250);font-size:11px;text-transform:uppercase;letter-spacing:.04em;">Provenienza</th>
            <th style="padding:8px 12px;text-align:left;font-weight:600;color:oklch(45% 0.05 250);font-size:11px;text-transform:uppercase;letter-spacing:.04em;">IP prelievi</th>
            <th style="padding:8px 12px;text-align:left;font-weight:600;color:oklch(45% 0.05 250);font-size:11px;text-transform:uppercase;letter-spacing:.04em;">Altri segnali</th>
        </tr>
    </thead>
    <tbody>
    @foreach($members as $i => $m)
    @php
        $isInactive = $m['active'] !== null && (int) $m['active'] !== 1;
        $rowBg = $i % 2 === 0 ? '#fff' : 'oklch(98.5% 0.003 250)';
        $amber = 'background:oklch(93% 0.08 70);color:oklch(38% 0.12 55);font-weight:700;';
        $uidColor = $isInactive ? 'color:#dc2626;font-weight:700;' : 'color:#1a6fc4;';

        $ipList = $m['ips'];
    @endphp
    <tr data-active="{{ (int) ($m['active'] ?? 0) === 1 ? '1' : '0' }}" style="background:{{ $rowBg }};border-bottom:1px solid oklch(93% 0.004 250);">
        <td style="padding:8px 12px;white-space:nowrap;">
            <a href="{{ url('user/' . $m['uid']) }}" target="_blank" style="text-decoration:none;font-family:monospace;font-size:11px;{{ $uidColor }}">{{ $m['uid'] }}</a>
            @if($isInactive)
                <div style="font-size:10px;color:#dc2626;">{{ $activeLabel($m['active']) }}</div>
            @elseif($m['ammonito_at'] ?? null)
                <div style="font-size:10px;color:#c2410c;" title="Ammonito per sospetto duplicato">
                    <i class="bi bi-megaphone-fill"></i> Ammonito {{ \Carbon\Carbon::parse($m['ammonito_at'])->format('d/m/Y') }}
                </div>
            @endif
        </td>
        <td style="padding:8px 12px;">{{ $m['name'] ?: '—' }}</td>
        <td style="padding:8px 12px;font-size:11px;{{ $m['flag_email_alias'] ? $amber : 'color:oklch(45% 0.02 250);' }}">{{ $m['email'] ?: '—' }}</td>
        <td style="padding:8px 12px;{{ $m['flag_city'] ? $amber : '' }}">{{ $m['city'] ?: '—' }}</td>
        <td style="padding:8px 12px;white-space:nowrap;{{ $m['flag_birth'] ? $amber : '' }}">
            {{ $m['birth_date'] ? \Carbon\Carbon::parse($m['birth_date'])->format('d/m/Y') : '—' }}
        </td>
        <td style="padding:8px 12px;white-space:nowrap;{{ $m['flag_reg_day'] ? $amber : '' }}">
            {{ $m['reg_date'] ? \Carbon\Carbon::parse($m['reg_date'])->format('d/m/Y H:i') : '—' }}
        </td>
        <td style="padding:8px 12px;{{ $m['flag_provenienza'] ? $amber : '' }}">{{ $m['provenienza'] ?: '—' }}</td>
        <td style="padding:8px 12px;">
            @if(count($ipList) > 0)
                @php
                    $anySharedIp = collect($ipList)->contains('shared', true);
                    $ipSummaryStyle = $anySharedIp
                        ? 'background:oklch(93% 0.08 70);color:oklch(38% 0.12 55);font-weight:700;'
                        : 'background:oklch(94% 0.01 250);color:oklch(45% 0.02 250);';

                    $ipTooltipLines = [];
                    foreach ($ipList as $ipEntry) {
                        $line = $ipEntry['ip'] . ' — ' . \Carbon\Carbon::parse($ipEntry['first'])->format('d/m/Y H:i');
                        if ($ipEntry['last'] !== $ipEntry['first']) {
                            $line .= ' → ' . \Carbon\Carbon::parse($ipEntry['last'])->format('d/m/Y H:i');
                        }
                        if ($ipEntry['count'] > 1) {
                            $line .= ' (' . $ipEntry['count'] . ' prelievi)';
                        }
                        if ($ipEntry['shared']) {
                            $line .= ' — condiviso con: ' . implode(', ', $ipEntry['partners']);
                        }
                        $ipTooltipLines[] = $line;
                    }
                    $ipTooltip = implode("\n", $ipTooltipLines);
                @endphp
                <span title="{{ $ipTooltip }}" style="display:inline-flex;align-items:center;gap:4px;padding:1px 8px;border-radius:4px;font-size:11px;white-space:nowrap;{{ $ipSummaryStyle }}">
                    <i class="bi bi-geo-alt-fill"></i>{{ count($ipList) }} IP{{ $anySharedIp ? ' · condivisi' : '' }}
                </span>
            @else
                <span style="color:oklch(60% 0.02 250);">— nessun prelievo registrato</span>
            @endif
        </td>
        <td style="padding:8px 12px;">
            @php
                $otherBadges = [];
                if ($m['flag_pwd'])         $otherBadges[] = ['Password identica', 'bi-key-fill'];
                if ($m['flag_paypal'])      $otherBadges[] = ['PayPal condiviso', 'bi-paypal'];
                if ($m['flag_points'])      $otherBadges[] = ['Punti/azioni identici', 'bi-graph-up'];
                if ($m['flag_gender_prov']) $otherBadges[] = ['Genere+provincia', 'bi-geo-fill'];
            @endphp
            @if(count($otherBadges) > 0)
                <div style="display:flex;flex-wrap:wrap;gap:3px;max-width:180px;">
                @foreach($otherBadges as [$label, $icon])
                    <span title="{{ $label }}" style="display:inline-flex;align-items:center;gap:3px;padding:1px 6px;border-radius:4px;font-size:10px;white-space:nowrap;background:oklch(93% 0.08 70);color:oklch(38% 0.12 55);font-weight:600;">
                        <i class="bi {{ $icon }}"></i>
                    </span>
                @endforeach
                </div>
            @else
                <span style="color:oklch(60% 0.02 250);">—</span>
            @endif
        </td>
    </tr>
    @endforeach
    </tbody>
</table>
</div>
