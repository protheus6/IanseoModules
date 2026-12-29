/** VideoDirector - Widget du programme de la compétition. */
(function (VD) {
    /** Libellé d'une phase de finale. */
    function phaseLabel(n, raw, team) {
        var s = n === 0 ? 'Finale' : n === 1 ? 'Match pour le bronze' : n === 2 ? 'Demi-finales' : n === 4 ? 'Quarts de finale' : n > 4 ? '1/' + n + ' de finale' : raw;
        return s + (team ? ' par équipes' : '');
    }
    /** Complète un nombre sur deux chiffres. */
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    /** Clé de jour AAAA-MM-JJ d'une date. */
    function dayKey(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
    /** Libellé d'un jour en toutes lettres. */
    function dayLabel(iso) {
        var p = iso.split('-'), d = new Date(+p[0], +p[1] - 1, +p[2]);
        return d.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
    }
    /** Convertit une heure HH:MM en minutes (-1 si invalide). */
    function mins(hhmm) { var m = /^(\d+):(\d+)/.exec(hhmm || ''); return m ? (+m[1]) * 60 + (+m[2]) : -1; }

    /** Textes (titre et détails) d'une ligne du programme. */
    function lines(it, o) {
        var main, sec = '';
        if (it.type === 'I' || it.type === 'T') {
            main = phaseLabel(it.ph, it.phase, it.type === 'T');
            var ev = it.events || [];
            if (o.show_events !== 'none' && ev.length) {
                var names = ev.map(function (e) { return o.show_events === 'codes' ? e.code : e.name; });
                sec = names.length > 4 ? names.slice(0, 4).join(' · ') + '  +' + (names.length - 4) : names.join(' · ');
            }
        } else if (it.type === 'Q') {
            main = it.sub || it.title; sec = it.sub ? it.title : '';
        } else {
            main = it.title || it.sub || it.text;
            sec = it.title && it.sub ? it.sub : (it.title || it.sub ? it.text : '');
        }
        return [main || '', sec || ''];
    }

    /** Affiche le programme de la compétition, un jour par page. */
    function render(el, o) {
        var box = VD.el('div', 'lw');
        el.appendChild(box);
        var days = [], pages = [], pi = 0, dead = false, timers = [], shownSig = '';
        var maxRows = Math.max(6, Math.min(30, +o.rows || 24));

        /** Date et heure serveur courantes. */
        function nowD() { return new Date(VD.serverNow ? VD.serverNow() : Date.now()); }

        /** Construit les pages du programme à partir des lignes du jour. */
        function build() {
            var n = nowD(), today = dayKey(n), nowM = n.getHours() * 60 + n.getMinutes();
            var sel = days;
            if (o.date) sel = days.filter(function (d) { return d.date === o.date; });
            else if (o.day === 'today') {
                sel = days.filter(function (d) { return d.date === today; });
                if (!sel.length) sel = days.filter(function (d) { return d.date > today; }).slice(0, 1);
            }
            pages = [];
            sel.forEach(function (d) {
                var items = d.items;
                if (o.hide_past !== '0' && o.hide_past !== false && d.date === today) {
                    var fut = items.filter(function (it) { var e = mins(it.end || it.start); return e < 0 || e > nowM; });
                    if (fut.length) items = fut;
                }
                var chunks = Math.max(1, Math.ceil(items.length / maxRows)), per = Math.ceil(items.length / chunks);
                for (var i = 0; i < items.length; i += per) pages.push({ date: d.date, items: items.slice(i, i + per), per: per });
            });
            if (pi >= pages.length) pi = 0;
        }

        /** Affiche la page courante du programme. */
        function draw(animate) {
            (box.__t || []).forEach(clearTimeout); box.__t = [];
            if (!pages.length) { box.innerHTML = ''; box.appendChild(VD.el('div', 'lw-empty', 'Aucun programme à afficher')); return; }
            var pg = pages[pi];
            var inner = VD.el('div', 'lw-inner');
            var h = VD.el('div', 'lw-head');
            var ht = VD.el('h1', 'lw-title', o.title || 'Programme');
            h.appendChild(ht);
            VD.fitTitle(ht);
            h.appendChild(VD.el('div', 'lw-sub', dayLabel(pg.date) + (pages.length > 1 ? '  ·  ' + (pi + 1) + '/' + pages.length : '')));
            inner.appendChild(h);
            var list = VD.el('div', 'sc-list');
            var rh = Math.min(118, Math.floor(846 / pg.per));
            var compact = rh < 74;
            list.style.setProperty('--u', Math.max(0.4, Math.min(1.25, compact ? (rh - 4) / 62 : (rh - 8) / 90)).toFixed(3));
            if (compact) list.className += ' sc-compact';
            var n = nowD(), today = dayKey(n), nowM = n.getHours() * 60 + n.getMinutes();
            var hl = o.highlight !== '0' && o.highlight !== false;
            pg.items.forEach(function (it, k) {
                var s = mins(it.start), e = mins(it.end);
                var cur = hl && pg.date === today && s >= 0 && s <= nowM && (e < 0 ? s === nowM : nowM < e);
                var row = VD.el('div', 'sc-row' + (cur ? ' sc-now' : '') + (it.type === 'I' || it.type === 'T' ? ' sc-fin' : ''));
                row.style.height = (rh - 8) + 'px';
                row.style.marginBottom = '8px';
                if (animate) row.style.animationDelay = (k * 70) + 'ms';
                var t = VD.el('div', 'sc-time');
                t.appendChild(VD.el('span', 'sc-start', it.start));
                if (o.show_end !== '0' && o.show_end !== false && it.end) t.appendChild(VD.el('span', 'sc-end', '→ ' + it.end));
                row.appendChild(t);
                var L = lines(it, o);
                var txt = VD.el('div', 'sc-txt');
                var m = VD.el('div', 'sc-main', L[0]);
                if (it.shift) m.appendChild(VD.el('span', 'sc-shift', '+' + it.shift + ' min'));
                txt.appendChild(m);
                if (L[1]) txt.appendChild(VD.el('div', 'sc-sec', L[1]));
                row.appendChild(txt);
                if (cur) row.appendChild(VD.el('span', 'sc-badge', 'EN COURS'));
                list.appendChild(row);
            });
            inner.appendChild(list);
            VD.swapPage(box, inner, o, animate);
        }

        /** Charge le programme, redessine si nécessaire et programme le rafraîchissement. */
        function load(first) {
            VD.data({ type: 'schedule' }).then(function (d) {
                if (dead) return;
                if (d.status !== 'ok') { box.innerHTML = ''; box.appendChild(VD.el('div', 'lw-empty', d.message || 'Erreur de données')); return; }
                var sig = JSON.stringify(d.days);
                var changed = sig !== shownSig;
                shownSig = sig; days = d.days;
                if (first || changed) { build(); draw(first); }
            }).catch(function () {});
        }
        load(true);
        timers.push(setInterval(function () { load(false); }, Math.max(20, +o.refresh || 60) * 1000));
        timers.push(setInterval(function () {
            if (pages.length > 1) { pi = (pi + 1) % pages.length; draw(true); }
        }, Math.max(3, +o.page_seconds || 8) * 1000));
        timers.push(setInterval(function () { if (pages.length) { var k = JSON.stringify(pages[pi]); build(); if (JSON.stringify(pages[pi] || null) !== k) draw(false); else if (pages.length && o.highlight !== '0') draw(false); } }, 30000));
        /** Libère les minuteries du widget. */
        el._destroy = function () { dead = true; timers.forEach(clearInterval); (box.__t || []).forEach(clearTimeout); };
    }

    VD.register('schedule', {
        label: 'Programme',
        fields: [
            { key: 'title', label: 'Titre', type: 'text', default: 'Programme' },
            { key: 'day', label: 'Jours affichés', type: 'select', default: 'all', options: [['all', 'Tous les jours'], ['today', 'Aujourd\'hui (sinon le prochain jour)']] },
            { key: 'date', label: 'Ou un jour précis (AAAA-MM-JJ)', type: 'text', default: '' },
            { key: 'hide_past', label: 'Masquer les créneaux terminés (jour courant)', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'highlight', label: 'Mettre en évidence le créneau en cours', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'show_events', label: 'Épreuves (phases finales)', type: 'select', default: 'names', options: [['names', 'Noms'], ['codes', 'Codes'], ['none', 'Masquées']] },
            { key: 'show_end', label: 'Heure de fin', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'rows', label: 'Lignes max par page (au-delà : jour réparti sur plusieurs pages)', type: 'number', default: 24 },
            { key: 'page_seconds', label: 'Secondes par page', type: 'number', default: 8 }
        ].concat(VD.pageFields(), [
            { key: 'refresh', label: 'Actualisation des données (s)', type: 'number', default: 60 }
        ]),
        /** Affiche le programme. */
        render: function (el, o) { render(el, o); }
    });
})(window.VD);
