/* Controlla duplicati (pagina Controllo Qualita'): gruppi, motivi, risposte in chiaro, segnalazione. */
(function () {
    'use strict';

    var ACCOUNT = { 0: 'Inattivo', 1: 'Attivo', 8: 'Bannato', 9: 'Eliminato' };
    var SECTIONS = {
        clone: {
            title: 'Cloni',
            text: 'Interviste quasi identiche: almeno il 90% di risposte uguali fra tutti i membri del gruppo.',
            empty: 'Nessuna coppia di interviste supera il 90% di risposte uguali.'
        },
        profile: {
            title: 'Stessa età e stessa regione',
            text: 'Persone con la stessa età precisa e la stessa regione, almeno 3 volte più di quante ce ne aspetteremmo, e con almeno il 50% di risposte uguali fra loro.',
            empty: 'Nessun gruppo con stessa età, stessa regione e almeno il 50% di risposte uguali.'
        },
        answers: {
            title: 'Gruppi con le stesse risposte',
            text: 'Questa ricerca non chiede età e regione. Mostro i gruppi di almeno 8 interviste con almeno il 50% di risposte uguali fra loro.',
            empty: 'Nessun gruppo di almeno 8 interviste con il 50% di risposte uguali.'
        }
    };
    var ICONS = {
        answers: '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
        scale: '<path d="M4 6h16M4 12h16M4 18h16"/><circle cx="9" cy="6" r="2"/><circle cx="15" cy="12" r="2"/><circle cx="7" cy="18" r="2"/>',
        text: '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        time: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        profile: '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/>',
        together: '<circle cx="8" cy="9" r="3.5"/><circle cx="17" cy="9" r="3"/><path d="M2 20c0-3 3-5 6-5s6 2 6 5M15 15c3 0 6 2 6 5"/>',
        flag: '<path d="M5 21V4M5 4h13l-3 4 3 4H5"/>',
        name: '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="11" r="2"/><path d="M6 16c0-2 6-2 6 0M15 10h3M15 14h3"/>',
        ban: '<circle cx="12" cy="12" r="9"/><path d="M6 6l12 12"/>',
        malus: '<path d="M12 5v14M6 13l6 6 6-6"/>',
        warn: '<path d="M12 3l10 18H2z"/><path d="M12 10v5M12 18v.01"/>'
    };
    var PRECEDENT = { together: 1, flag: 1, ban: 1, malus: 1, warn: 1 };

    var panel, body, state = { data: null, groups: [], links: {} };
    var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function esc(v) {
        return String(v === null || v === undefined ? '' : v)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function num(v) { return Number(v || 0).toLocaleString('it-IT'); }
    function icon(name) {
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICONS[name] || '') + '</svg>';
    }
    function tip(text) { return ' data-bs-toggle="tooltip" title="' + esc(text) + '"'; }
    function $(id) { return document.getElementById(id); }

    function post(url, data) {
        return fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': panel.dataset.token },
            body: JSON.stringify(Object.assign({ prj: panel.dataset.prj, sid: panel.dataset.sid }, data || {}))
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (d) {
                if (!r.ok) { throw new Error(d.error || d.message || ('Il server ha risposto con errore ' + r.status)); }
                return d;
            });
        });
    }

    function tooltips(root) {
        root.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) { bootstrap.Tooltip.getOrCreateInstance(el); });
    }
    /* Bolle aperte su elementi che stanno per sparire resterebbero orfane */
    function rewrite(el, html) {
        el.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (t) {
            var i = bootstrap.Tooltip.getInstance(t);
            if (i) { i.dispose(); }
        });
        el.innerHTML = html;
        tooltips(el);
    }

    /* ---------------- Avvio e attesa ---------------- */

    function run() {
        var btn = $('btnSimilarity'), started = Date.now();
        btn.disabled = true;
        panel.classList.add('is-scanning');
        panel.dispatchEvent(new CustomEvent('similarity:start'));
        $('simCsv').hidden = true;
        $('simSub').textContent = 'Confronto a coppie di tutte le interviste complete';
        rewrite($('simKpis'), '');
        rewrite(body,
            '<div class="sm-scan"><div class="sm-scan-stage">' + sheet('a') + sheet('b') + '<i class="sm-scan-beam"></i></div>'
            + '<p class="sm-scan-text">Sto confrontando le risposte <b id="simClock">0 s</b></p>'
            + '<p class="sm-scan-note">Con migliaia di interviste possono servire circa 30 secondi.</p></div>');

        var timer = setInterval(function () {
            var c = $('simClock');
            if (c) { c.textContent = Math.round((Date.now() - started) / 1000) + ' s'; }
        }, 500);
        function done(groups) {
            clearInterval(timer);
            btn.disabled = false;
            btn.lastElementChild.textContent = groups ? 'Ripeti il controllo' : 'Riprova';
            panel.classList.remove('is-scanning');
            // La pagina riporta i gruppi anche nell'elenco delle interviste
            panel.dispatchEvent(new CustomEvent('similarity:end', { detail: groups || null }));
        }

        post(panel.dataset.check).then(function (d) { show(d); done(state.groups); }).catch(function (e) {
            done();
            rewrite(body, '<div class="sm-error"><b>Analisi non riuscita.</b> ' + esc(e.message) + '</div>');
        });
    }

    function sheet(side) {
        var rows = '';
        for (var i = 0; i < 9; i++) { rows += '<i style="--w:' + (40 + (i * 37) % 55) + '%;--d:' + (i * .12) + 's"></i>'; }
        return '<span class="sm-sheet sm-sheet-' + side + '">' + rows + '</span>';
    }

    /* ---------------- Risultati ---------------- */

    function show(data) {
        state.data = data;
        state.links = data.links || {};
        state.groups = (data.clones || []).concat(data.profiles || []);
        var clones = (data.clones || []).length, profiles = (data.profiles || []).length;
        var involved = {}, withPast = {};
        state.groups.forEach(function (g) {
            core(g).forEach(function (m) {
                involved[m.iid] = 1;
                if (m.active === 8 || m.malus || m.warned || (m.flags || []).length) { withPast[m.uid] = 1; }
            });
        });

        $('simSub').textContent = data.normal_pct === null
            ? 'Troppo poche risposte in comune per calcolare un valore di riferimento'
            : 'In questa ricerca due interviste qualsiasi hanno in comune circa il ' + data.normal_pct + '% delle risposte';
        $('simCsv').hidden = !state.groups.length;

        rewrite($('simKpis'),
            kpi('Interviste analizzate', data.total_interviews, '')
            + kpi('Gruppi di cloni', clones, clones ? 'hot' : 'ok')
            + kpi(data.profile_mode === 'answers' ? 'Gruppi con le stesse risposte' : 'Gruppi con stessa età e regione', profiles, profiles ? 'warm' : 'ok')
            + kpi('Interviste coinvolte', Object.keys(involved).length, '')
            + kpi('Persone con precedenti', Object.keys(withPast).length, Object.keys(withPast).length ? 'hot' : 'ok'));

        var html = '';
        if (!state.groups.length) {
            html += '<div class="sm-clear"><span>' + icon('answers') + '</span><div><b>Nessun gruppo sospetto</b>'
                + '<p>Ho confrontato ' + num(data.total_interviews) + ' interviste complete: nessuna è troppo simile alle altre.</p></div></div>';
        } else {
            html += section('clone', data.clones || [], 0) + section('profile', data.profiles || [], clones, data.profile_mode === 'answers' ? 'answers' : 'profile');
        }
        html += discarded(data.discarded || {});
        rewrite(body, html);
        state.groups.forEach(function (g, i) { paintFlag(i); });
        animate();
    }

    function kpi(label, value, tone) {
        return '<div class="sm-kpi ' + (tone ? 'is-' + tone : '') + '"><b data-count="' + Number(value) + '">' + num(value) + '</b><span>' + label + '</span></div>';
    }

    function discarded(d) {
        var weak = d.weak || 0, un = d.unverifiable || 0, parts = [];
        if (weak) { parts.push((weak === 1 ? '1 gruppo con' : weak + ' gruppi con') + ' poche risposte uguali fra loro'); }
        if (un) { parts.push((un === 1 ? '1 gruppo non ha' : un + ' gruppi non hanno') + ' abbastanza risposte per una verifica'); }
        var html = parts.length ? '<p class="sm-discarded"><b>Non mostrati:</b> ' + parts.join('; ') + '.</p>' : '';
        if ((d.below || []).length) {
            html += '<div class="sm-below"><b>Stessa età e regione, ma sotto il 50% di risposte uguali</b><p>Sono più del previsto, però non si somigliano abbastanza per considerarli un gruppo.</p><ul>'
                + d.below.map(function (b) {
                    return '<li><b>' + esc(b.age) + ' anni, ' + esc(b.region) + '</b> ' + num(b.people) + ' persone, attese circa ' + num(Math.max(1, Math.round(b.expected))) + '</li>';
                }).join('') + '</ul></div>';
        }
        return html;
    }

    function section(kind, groups, offset, texts) {
        var s = SECTIONS[texts || kind];
        return '<div class="sm-section sm-' + kind + '"><header><h3>' + s.title + '<em>' + groups.length + '</em></h3><p>' + s.text + '</p></header>'
            + (groups.length ? groups.map(function (g, i) { return card(g, offset + i, i); }).join('') : '<p class="sm-none">' + s.empty + '</p>')
            + '</div>';
    }

    function card(g, idx, pos) {
        return '<article class="sm-card" id="simCard' + idx + '" data-idx="' + idx + '" style="--i:' + Math.min(pos, 10) + '">'
            + '<div class="sm-head">' + ring(g)
            + '<div class="sm-main"><div class="sm-name"><h4>Gruppo ' + (idx + 1) + '</h4><span>' + num(g.size) + ' interviste</span>' + activeChip(g)
            + (g.precedents ? '<span class="sm-past"' + tip('Persone del gruppo con ban, malus, ammonizioni o segnalazioni in altre ricerche') + '>'
                + (g.precedents === 1 ? '1 persona' : g.precedents + ' persone') + ' con precedenti</span>' : '')
            + '<span class="sm-stamp">Segnalato</span></div>'
            + (g.combo ? combo(g.combo) : '') + strip(g)
            + '<h5>' + (g.kind === 'clone' ? 'Perché sono possibili cloni' : 'Perché il gruppo è sospetto') + '</h5>'
            + '<ul class="sm-reasons">' + g.reasons.filter(function (r) { return !(g.combo && r.type === 'profile'); }).map(reason).join('') + '</ul>'
            + (g.cautions || []).map(function (c) { return '<p class="sm-caution">' + icon('warn') + esc(c) + '</p>'; }).join('')
            + '</div></div>'
            + (g.signature && g.signature.length ? signature(g.signature) : '')
            + '<div class="sm-actions"><button type="button" class="sm-btn" data-act="members" aria-expanded="false">Mostra i membri</button>'
            + '<button type="button" class="sm-btn" data-act="answers" aria-expanded="false">Confronta le risposte</button>'
            + '<span class="sm-flagbox"></span></div>'
            + '<div class="sm-drawer" data-drawer="members" hidden></div><div class="sm-drawer" data-drawer="answers" hidden></div></article>';
    }

    function core(g) { return g.members.filter(function (m) { return m.core; }); }

    function activeChip(g) {
        var inPanel = core(g).filter(function (m) { return m.active !== null; }), n = inPanel.filter(function (m) { return m.active === 1; }).length;
        return inPanel.length ? '<span class="sm-active' + (n ? '' : ' is-none') + '">' + (n === 0 ? 'Nessun account attivo' : n === 1 ? '1 account attivo' : n + ' account attivi') + '</span>' : '';
    }

    /* Quante persone ci sono davvero e quante ne darebbe il caso: un omino per persona */
    function combo(c) {
        var expected = Math.max(1, Math.round(c.expected)), times = c.people / c.expected, dots = '';
        for (var i = 0; i < Math.min(c.people, 150); i++) { dots += '<i class="' + (i < expected ? 'is-expected' : '') + '" style="--n:' + i + '"></i>'; }
        return '<div class="sm-combo"><div class="sm-combo-who"><b>' + esc(c.age) + ' anni</b><b>' + esc(c.region) + '</b></div>'
            + '<div class="sm-combo-count"><p><b>' + num(c.people) + ' persone</b> con questa età e questa regione. Per caso ce ne aspetteremmo <b>circa ' + num(expected) + '</b>: '
            + (times >= 10 ? 'oltre 10' : 'circa ' + num(Math.round(times))) + ' volte tanto.</p><div class="sm-dots" aria-hidden="true">' + dots + '</div>'
            + '<div class="sm-legend"><span><i class="is-expected"></i>Attese per caso</span><span><i></i>In più</span></div></div></div>';
    }

    /* Anello: percentuale del gruppo, con la tacca del valore normale della ricerca */
    function ring(g) {
        var r = 46, len = 2 * Math.PI * r, pct = g.pct || 0;
        var normal = g.normal_pct === null ? '' : '<line class="sm-ring-normal" x1="60" y1="6" x2="60" y2="22" transform="rotate(' + (g.normal_pct * 3.6) + ' 60 60)"/>';
        var info = 'Media fra tutti i membri. Le due interviste meno simili sono uguali al ' + g.min_pct + '%'
            + (g.normal_pct === null ? '' : '. La tacca indica il valore normale della ricerca: ' + g.normal_pct + '%');
        return '<div class="sm-gauge"><div class="sm-ring"' + tip(info) + ' tabindex="0"><svg viewBox="0 0 120 120" aria-hidden="true"><circle class="sm-ring-bg" cx="60" cy="60" r="' + r + '"/>'
            + '<circle class="sm-ring-fg" cx="60" cy="60" r="' + r + '" stroke-dasharray="' + (len * pct / 100).toFixed(1) + ' ' + len.toFixed(1) + '" style="--len:' + len.toFixed(1) + '"/>' + normal + '</svg>'
            + '<div><b><i data-count="' + pct + '">' + pct + '</i>%</b><span>identiche</span></div></div>'
            + (g.normal_pct === null ? '' : '<p class="sm-ring-note">In tutta la ricerca <b>' + g.normal_pct + '%</b></p>') + '</div>';
    }

    /* Impronta: una tacca per ogni risposta confrontata */
    function strip(g) {
        var s = g.strip || '';
        if (!s) { return ''; }
        var ticks = '';
        for (var i = 0; i < s.length; i++) { ticks += '<i class="t' + s[i] + '"></i>'; }
        return '<div class="sm-strip"' + tip(g.kind === 'clone'
            ? 'Una tacca per ogni risposta, in ordine di questionario. Verde: uguale per tutti. Arancione: diversa'
            : 'Una tacca per ogni risposta, in ordine di questionario. Più è scura, più membri hanno risposto allo stesso modo')
            + '><span>' + ticks + '</span></div>';
    }

    function reason(r) {
        return '<li class="' + (PRECEDENT[r.type] ? 'is-past' : '') + '"><span>' + icon(r.type) + '</span><div><b>' + esc(r.title) + '</b>'
            + (r.detail ? '<small>' + esc(r.detail) + '</small>' : '') + '</div></li>';
    }

    function signature(list) {
        function row(s) {
            return '<li><div><b>' + esc(s.answer) + '</b><small>' + esc(s.code) + (s.text ? ' · ' + esc(s.text) : '') + '</small></div>'
                + '<div class="sm-duel"><span>Nel gruppo</span><i style="--w:' + s.pct + '%"></i><b>' + s.pct + '%</b>'
                + '<span>Tutta la ricerca</span><i style="--w:' + s.normal_pct + '%"></i><b>' + s.normal_pct + '%</b></div></li>';
        }
        function block(title, items, open) {
            if (!items.length) { return ''; }
            var rest = items.length - open;
            return '<h5>' + title + '</h5>' + (open ? '<ul>' + items.slice(0, open).map(row).join('') + '</ul>' : '')
                + (rest > 0 ? '<ul class="sm-more" hidden>' + items.slice(open).map(row).join('') + '</ul><button type="button" class="sm-link" data-act="more">'
                    + (open ? 'Mostra ' + (rest === 1 ? "un'altra risposta" : 'altre ' + rest + ' risposte') : 'Mostra ' + (rest === 1 ? '1 risposta' : rest + ' risposte')) + '</button>' : '');
        }
        return '<div class="sm-signature">'
            + block('Altri dati personali in comune', list.filter(function (s) { return s.personal; }), 6)
            + block('Opinioni e altre risposte in comune', list.filter(function (s) { return !s.personal; }), 3) + '</div>';
    }

    /* ---------------- Membri ---------------- */

    function loi(s) { return s >= 3600 ? Math.floor(s / 3600) + ' h ' + Math.floor(s % 3600 / 60) + ' min' : Math.floor(s / 60) + ' min ' + (s % 60) + ' s'; }

    function past(m) {
        var out = [], sids = {};
        if (m.active === 8) { out.push('<span class="sm-tag is-bad">Bannato</span>'); }
        if (m.malus) { out.push('<span class="sm-tag is-bad">' + (m.malus === 1 ? '1 malus' : m.malus + ' malus') + '</span>'); }
        if (m.warned) { out.push('<span class="sm-tag is-warn">Ammonito</span>'); }
        (m.flags || []).forEach(function (f) { sids[f.sid] = 1; });
        var list = Object.keys(sids);
        if (list.length) {
            out.push('<span class="sm-tag is-warn"' + tip('Segnalato come duplicato in: ' + list.join(', ')) + '>Segnalato in ' + (list.length === 1 ? "un'altra ricerca" : 'altre ' + list.length + ' ricerche') + '</span>');
        }
        return out.join('') || '<span class="sm-muted">Nessuno</span>';
    }

    function membersTable(g) {
        var inside = core(g), outside = g.members.filter(function (m) { return !m.core; });
        return '<p class="sm-note">Prima gli account ancora attivi, poi in ordine di somiglianza.</p><div class="sm-scroll"><table class="sm-table"><thead><tr><th><span class="visually-hidden">Includi nella segnalazione</span></th><th>IID</th><th>Persona</th>'
            + '<th' + tip('Risposte uguali, in media, con gli altri membri del gruppo') + '>Somiglianza al gruppo</th><th>Account</th><th>Inizio</th><th>Durata</th>'
            + '<th' + tip('Punteggio medio di qualità nelle altre ricerche') + '>Qualità</th><th>Precedenti</th></tr></thead><tbody>'
            + inside.map(memberRow).join('')
            + (outside.length ? '<tr class="sm-split"><td colspan="9"><b>' + (outside.length === 1 ? "Un'altra persona ha" : 'Altre ' + outside.length + ' persone hanno') + (g.combo ? ' la stessa età e regione' : ' un profilo simile')
                + ', ma poche risposte in comune</b><small>Fuori dal gruppo e dalla percentuale. Se vuoi segnalarle, selezionale tu.</small></td></tr>' + outside.map(memberRow).join('') : '')
            + '</tbody></table></div>';
    }

    function memberRow(m) {
        var inside = m.active !== null;
        return '<tr class="' + (m.core ? '' : 'is-out') + '"><td><input type="checkbox" class="form-check-input sm-pick" value="' + esc(m.uid) + '"' + (m.flaggable ? (m.core ? ' checked' : '') : ' disabled')
            + ' aria-label="Includi ' + esc(m.uid) + ' nella segnalazione"></td><td><b>' + esc(m.iid) + '</b></td>'
            + '<td>' + (inside ? '<a href="' + esc(panel.dataset.user) + '/' + encodeURIComponent(m.uid) + '" target="_blank" rel="noopener">' + esc(m.name || m.uid) + '</a>' : '<b>' + (m.uid === 'GUEST' ? 'Accesso GUEST' : 'Panel esterno') + '</b>')
            + '<small>' + esc(m.uid) + (m.city ? ' · ' + esc(m.city) : '') + '</small></td>'
            + '<td>' + (m.degree === null ? '<span class="sm-muted">Non calcolabile</span>' : '<div class="sm-degree"><b>' + m.degree + '%</b><div class="sm-bar"><i style="--w:' + m.degree + '%"></i></div></div>') + '</td>'
            + '<td>' + (inside ? '<span class="sm-tag ' + (m.active === 1 ? 'is-good' : m.active === 8 ? 'is-bad' : '') + '">' + esc(ACCOUNT[m.active] || 'Stato ' + m.active) + '</span><small>' + num(m.bytes) + ' bytes</small>' : '<span class="sm-muted">Non nel panel</span>') + '</td>'
            + '<td class="sm-nowrap">' + esc(m.start || 'Non disponibile') + '</td><td class="sm-nowrap">' + loi(m.loi) + '</td><td>' + (m.quality === null ? '<span class="sm-muted">Nessun dato</span>' : '<b>' + m.quality + '</b>') + '</td><td>' + past(m) + '</td></tr>';
    }

    /* ---------------- Risposte in chiaro ---------------- */

    function loadAnswers(g, box) {
        box.innerHTML = '<p class="sm-wait">Leggo le risposte…</p>';
        post(panel.dataset.answers, { files: core(g).map(function (m) { return m.file; }) }).then(function (d) {
            g.answers = d;
            var diff = d.rows.filter(function (r) { return !r.equal; }).length;
            g.view = diff ? 'diff' : 'all';
            drawAnswers(g, box);
        }).catch(function (e) {
            box.innerHTML = '<div class="sm-error">' + esc(e.message) + ' <button type="button" class="sm-link" data-act="retry">Riprova</button></div>';
        });
    }

    function drawAnswers(g, box) {
        var d = g.answers, equal = d.rows.filter(function (r) { return r.equal; }), diff = d.rows.length - equal.length;
        var rows = g.view === 'all' ? d.rows : d.rows.filter(function (r) { return r.equal === (g.view === 'equal'); });
        var wide = d.rows.length && d.rows[0].values;
        // Prima le differenze vere, poi le domande viste solo da alcuni
        if (g.view === 'diff') { rows = rows.filter(function (r) { return r.answered === d.size; }).concat(rows.filter(function (r) { return r.answered < d.size; })); }
        function tab(v, label, n) {
            return '<button type="button" data-act="view" data-view="' + v + '" aria-pressed="' + (g.view === v) + '">' + label + ' <em>' + n + '</em></button>';
        }
        var html = '<div class="sm-tabs">' + tab('diff', wide ? 'Diverse' : 'Non uguali per tutti', diff) + tab('equal', 'Uguali per tutti', equal.length) + tab('all', 'Tutte', d.rows.length) + '</div>';
        html += '<p class="sm-note">Elenco completo. La percentuale non conta le risposte date da quasi tutta la ricerca né le domande viste solo da alcuni membri.</p>';
        if (!rows.length) {
            html += '<p class="sm-none">Nessuna risposta in questo elenco.</p>';
        } else {
            html += '<div class="sm-scroll sm-tall"><table class="sm-table sm-compare"><thead><tr><th>Domanda</th>'
                + (wide ? d.iids.map(function (i) { return '<th>IID ' + esc(i) + '</th>'; }).join('') : '<th>Risposta più comune</th><th>Membri che l\'hanno data</th>') + '</tr></thead><tbody>'
                + rows.map(function (r) {
                    var q = '<td><b>' + esc(r.code) + '</b>' + (r.item ? ' <span>' + esc(r.item) + '</span>' : '') + (r.text ? '<small>' + esc(r.text) + '</small>' : '') + '</td>';
                    if (wide) {
                        return '<tr class="' + (r.equal ? 'is-equal' : '') + '">' + q + r.values.map(function (v) {
                            return v === null ? '<td class="is-empty">Non risposta</td>' : '<td class="' + (r.equal || (v.common && r.same > 1) ? 'is-common' : 'is-other') + '">' + esc(v.text) + '</td>';
                        }).join('') + '</tr>';
                    }
                    var pct = Math.floor(r.same / r.answered * 100);
                    return '<tr>' + q + '<td>' + esc(r.top) + '</td><td><div class="sm-bar"><i style="--w:' + pct + '%"></i></div><small>' + r.same + ' su ' + r.answered + ' (' + pct + '%)</small></td></tr>';
                }).join('') + '</tbody></table></div>';
        }
        rewrite(box, html);
    }

    /* ---------------- Segnalazione ---------------- */

    function people(list) {
        var seen = {};
        return list.filter(function (m) { return m.flaggable && !seen[m.uid] && (seen[m.uid] = 1); }).map(function (m) { return m.uid; });
    }
    function pickable(g) { return people(core(g)); }
    function linked(a, b) { return (state.links[a] || []).indexOf(b) >= 0; }

    /* Persone del gruppo gia' legate fra loro in questa ricerca */
    function flaggedIn(g) {
        var uids = people(g.members);
        return uids.filter(function (u) { return uids.some(function (o) { return o !== u && linked(u, o); }); });
    }
    function chosen(idx) {
        var g = state.groups[idx], box = $('simCard' + idx).querySelector('[data-drawer="members"]');
        if (!box.innerHTML) { return pickable(g); }
        var seen = {};
        return Array.prototype.filter.call(box.querySelectorAll('.sm-pick:checked'), function (c) { return !seen[c.value] && (seen[c.value] = 1); }).map(function (c) { return c.value; });
    }

    function paintFlag(idx, mode) {
        var g = state.groups[idx], cardEl = $('simCard' + idx), box = cardEl.querySelector('.sm-flagbox');
        var all = pickable(g), done = flaggedIn(g), pick = chosen(idx), html;
        var pending = pick.some(function (a) { return pick.some(function (b) { return a !== b && !linked(a, b); }); });
        cardEl.classList.toggle('is-flagged', done.length > 0);

        if (all.length < 2) {
            html = '<span class="sm-muted">Non segnalabile: servono almeno 2 persone diverse del panel</span>';
        } else if (mode === 'ask-flag') {
            html = '<span class="sm-ask">Segnalare ' + pick.length + ' persone come simili fra loro?</span><button type="button" class="sm-btn sm-btn-hot" data-act="flag">Sì, segnala</button><button type="button" class="sm-btn" data-act="cancel">No</button>';
        } else if (mode === 'ask-unflag') {
            html = '<span class="sm-ask">Annullare la segnalazione fra queste ' + done.length + ' persone?</span><button type="button" class="sm-btn sm-btn-hot" data-act="unflag">Sì, annulla</button><button type="button" class="sm-btn" data-act="cancel">No</button>';
        } else {
            html = (done.length ? '<span class="sm-done">' + done.length + ' persone segnalate</span><button type="button" class="sm-btn" data-act="ask-unflag">Annulla segnalazione</button>' : '');
            if (pending || !done.length) {
                html += pick.length < 2 ? '<span class="sm-muted">Seleziona almeno 2 persone</span>'
                    : '<button type="button" class="sm-btn sm-btn-hot" data-act="ask-flag">' + (pick.length === all.length && pick.every(function (u) { return all.indexOf(u) >= 0; }) ? 'Segnala questo gruppo' : 'Segnala ' + pick.length + ' persone') + '</button>';
            }
        }
        rewrite(box, html);
    }

    function change(idx, action) {
        var g = state.groups[idx], cardEl = $('simCard' + idx), box = cardEl.querySelector('.sm-flagbox');
        var uids = action === 'flag' ? chosen(idx) : flaggedIn(g);
        rewrite(box, '<span class="sm-muted">Salvataggio…</span>');
        post(panel.dataset[action], { uids: uids }).then(function (d) {
            state.links = d.links || {};
            state.groups.forEach(function (x, i) { paintFlag(i); });
            if (action === 'flag') {
                cardEl.classList.remove('just-flagged');
                void cardEl.offsetWidth;
                cardEl.classList.add('just-flagged');
            }
        }).catch(function (e) {
            paintFlag(idx);
            box.insertAdjacentHTML('afterbegin', '<span class="sm-fail">Non salvato: ' + esc(e.message) + '</span>');
        });
    }

    /* ---------------- Eventi ---------------- */

    function onClick(e) {
        var btn = e.target.closest('[data-act]');
        if (!btn) { return; }
        var cardEl = btn.closest('.sm-card'), idx = Number(cardEl.dataset.idx), g = state.groups[idx], act = btn.dataset.act;
        if (act === 'members' || act === 'answers') {
            var box = cardEl.querySelector('[data-drawer="' + act + '"]');
            box.hidden = !box.hidden;
            btn.setAttribute('aria-expanded', String(!box.hidden));
            btn.textContent = act === 'members' ? (box.hidden ? 'Mostra i membri' : 'Nascondi i membri') : (box.hidden ? 'Confronta le risposte' : 'Nascondi le risposte');
            if (!box.hidden && !box.innerHTML) {
                if (act === 'members') { rewrite(box, membersTable(g)); } else { loadAnswers(g, box); }
            }
        } else if (act === 'retry') {
            loadAnswers(g, cardEl.querySelector('[data-drawer="answers"]'));
        } else if (act === 'view') {
            g.view = btn.dataset.view;
            drawAnswers(g, cardEl.querySelector('[data-drawer="answers"]'));
        } else if (act === 'more') {
            btn.previousElementSibling.hidden = false;
            btn.remove();
        } else if (act === 'cancel') {
            paintFlag(idx);
        } else if (act === 'ask-flag' || act === 'ask-unflag') {
            paintFlag(idx, act);
        } else {
            change(idx, act);
        }
    }

    /* ---------------- Effetti ---------------- */

    function countUp(el) {
        var to = Number(el.dataset.count), start = null;
        if (calm || !to) { return; }
        function step(t) {
            start = start || t;
            var p = Math.min(1, (t - start) / 900);
            el.textContent = num(Math.round(to * (1 - Math.pow(1 - p, 3))));
            if (p < 1) { requestAnimationFrame(step); }
        }
        requestAnimationFrame(step);
    }
    function animate() {
        $('simKpis').querySelectorAll('[data-count]').forEach(countUp);
        var cards = body.querySelectorAll('.sm-card');
        if (calm || !window.IntersectionObserver) {
            cards.forEach(function (c) { c.classList.add('is-in'); });
            return;
        }
        var seen = new IntersectionObserver(function (entries) {
            entries.forEach(function (e) {
                if (!e.isIntersecting) { return; }
                seen.unobserve(e.target);
                e.target.classList.add('is-in');
                e.target.querySelectorAll('[data-count]').forEach(countUp);
            });
        }, { rootMargin: '0px 0px -40px 0px' });
        cards.forEach(function (c) { seen.observe(c); });
    }

    /* ---------------- Esportazione ---------------- */

    function csv() {
        var head = ['Categoria', 'Gruppo', 'Identiche %', 'Minimo %', 'Normale %', 'Eta', 'Regione', 'Motivi', 'Nel gruppo', 'Somiglianza al gruppo %', 'IID', 'UID', 'Nome', 'Citta', 'Account', 'Bytes', 'Inizio', 'Durata (secondi)', 'Qualita media', 'Malus', 'Ammonito', 'Segnalato in altre ricerche', 'Segnalato in questa ricerca'];
        var rows = [head];
        state.groups.forEach(function (g, i) {
            var done = flaggedIn(g);
            g.members.forEach(function (m) {
                rows.push([SECTIONS[g.kind === 'profile' && !g.combo ? 'answers' : g.kind].title, i + 1, g.pct, g.min_pct, g.normal_pct, g.combo ? g.combo.age : '', g.combo ? g.combo.region : '', g.reasons.map(function (r) { return r.title; }).join(' | '), m.core ? 'Si' : 'No', m.degree, m.iid, m.uid, m.name, m.city,
                    m.active === null ? 'Esterno' : (ACCOUNT[m.active] || m.active), m.bytes, m.start, m.loi, m.quality, m.malus, m.warned ? 'Si' : 'No',
                    (m.flags || []).map(function (f) { return f.sid; }).join(' | '), done.indexOf(m.uid) >= 0 ? 'Si' : 'No']);
            });
        });
        var text = rows.map(function (r) {
            return r.map(function (c) {
                var s = String(c === null || c === undefined ? '' : c);
                if (/^[=+\-@]/.test(s)) { s = "'" + s; }
                return /[;"\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
            }).join(';');
        }).join('\r\n');
        var a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['\ufeff' + text], { type: 'text/csv;charset=utf-8;' }));
        a.download = 'duplicati_' + panel.dataset.prj + '_' + panel.dataset.sid + '.csv';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
    }

    document.addEventListener('DOMContentLoaded', function () {
        panel = $('simPanel');
        if (!panel) { return; }
        body = $('simBody');
        $('btnSimilarity').addEventListener('click', run);
        $('simCsv').addEventListener('click', csv);
        body.addEventListener('click', onClick);
        body.addEventListener('change', function (e) {
            if (e.target.classList.contains('sm-pick')) { paintFlag(Number(e.target.closest('.sm-card').dataset.idx)); }
        });
    });
})();
