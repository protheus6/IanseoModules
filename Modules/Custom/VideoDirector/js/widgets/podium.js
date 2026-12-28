/** VideoDirector - Widgets de podium individuel et par équipes avec révélation contrôlée. */
(function (VD) {
    var PLACES = 3;
    var MEDAL = { 1: 'Or', 2: 'Argent', 3: 'Bronze' };

    /** Renvoie l'ordre d'affichage des épreuves choisi. */
    function orderOf(o) {
        return o.reveal_order === '123' ? [1, 2, 3] : (o.reveal_order === '213' ? [2, 3, 1] : [3, 2, 1]);
    }

    /** Construit une marche du podium : médaillé, club ou équipiers, médaille. */
    function stepNode(p, rank, o, hasLogo, shown, ghost) {
        var col = VD.el('div', 'pd-col pd-r' + rank + (shown ? ' pd-shown' : '') + (ghost ? ' pd-ghost' : ''));
        var card = VD.el('div', 'pd-card');
        if (p) {
            if (hasLogo && o.show_logo !== '0' && o.show_logo !== false) {
                var lg = VD.el('div', 'pd-logo');
                if (p.logo) { var img = document.createElement('img'); img.src = VD.logoUrl(p.ccode); img.onerror = function () { img.remove(); }; lg.appendChild(img); }
                card.appendChild(lg);
            }
            var nm = VD.el('div', 'pd-name', p.name);
            if (p.name.length > 18) nm.style.setProperty('--ns', Math.max(0.45, 18 / p.name.length).toFixed(2));
            card.appendChild(nm);
            if (p.members && p.members.length) {
                var ml = VD.el('div', 'pd-members');
                p.members.forEach(function (m) { ml.appendChild(VD.el('div', '', m)); });
                card.appendChild(ml);
            } else if (p.club && o.show_club !== '0' && o.show_club !== false) card.appendChild(VD.el('div', 'pd-club', p.club));
        }
        col.appendChild(card);
        var step = VD.el('div', 'pd-step');
        step.appendChild(VD.el('div', 'pd-rank', String(rank)));
        step.appendChild(VD.el('div', 'pd-medal', MEDAL[rank]));
        col.appendChild(step);
        return col;
    }

    /** Rendu commun du podium individuel et par équipes, avec révélation contrôlée. */
    function render(el, o, team, ctx) {
        var box = VD.el('div', 'lw');
        el.appendChild(box);
        var events = [], dead = false, timers = [];
        var order = orderOf(o);
        var auto = o.control === 'auto';
        var autoN = 0;
        var K = o.mixed === 'pair' ? 2 : 1;
        var together = o.mixed_reveal !== 'sequential';
        var cycle = (K === 1 || together ? PLACES : K * PLACES) + 1;
        var stepIdx = ctx && ctx.step != null ? ctx.step : -1;
        var visitStart = (ctx && ctx.visitStart) || 0;
        var pageKey = null;

        /** Nombre de marches à révéler d'après la commande de la régie. */
        function currentN() {
            if (auto) return autoN;
            var r = VD.reveal;
            return (r && r.step === stepIdx && r.n > 0 && (+r.at || 0) >= visitStart) ? r.n : 0;
        }
        /** Nombre de pages de podiums. */
        function pages() { return Math.max(1, Math.ceil(events.length / K)); }

        /** Aligne les marches visibles sur la commande de révélation. */
        function sync(first) {
            if (!events.length) {
                if (first || !box.firstChild) { box.innerHTML = ''; box.appendChild(VD.el('div', 'lw-empty', 'Podium non disponible (finales non terminées)')); }
                return;
            }
            var n = currentN();
            var pg = Math.min(pages() - 1, Math.floor(n / cycle));
            var within = (Math.floor(n / cycle) >= pages()) ? cycle - 1 : (n % cycle);
            var group = events.slice(pg * K, pg * K + K);
            var key = group.map(function (e) { return e.event; }).join('+');
            if (pageKey !== key) build(group, pg);
            group.forEach(function (ev, j) {
                var cnt = (K === 1 || together) ? within : Math.max(0, Math.min(PLACES, within - j * PLACES));
                order.forEach(function (rank, i) {
                    var col = box.querySelector('.pd-sub' + j + ' .pd-r' + rank);
                    if (col) col.classList.toggle('pd-shown', i < cnt);
                });
            });
        }

        /** Construit le podium d'une épreuve. */
        function build(group, pg) {
            box.innerHTML = '';
            pageKey = group.map(function (e) { return e.event; }).join('+');
            var inner = VD.el('div', 'lw-inner lw-anim');
            var h = VD.el('div', 'lw-head');
            var title = o.title || (K === 1 ? group[0].name : 'Podium');
            var t = VD.el('h1', 'lw-title', title);
            if (String(title).length > 24) t.style.fontSize = Math.max(44, Math.floor(92 * 24 / String(title).length)) + 'px';
            h.appendChild(t);
            h.appendChild(VD.el('div', 'lw-sub', (K === 1 ? 'Podium' : 'Podiums') + (pages() > 1 ? '  ·  ' + (pg + 1) + '/' + pages() : '')));
            inner.appendChild(h);
            var area = VD.el('div', 'pd-area' + (K > 1 ? ' pd-pair' : ''));
            var ghost = o.ghost !== '0' && o.ghost !== false;
            group.forEach(function (ev, j) {
                var sub = VD.el('div', 'pd-sub pd-sub' + j);
                if (K > 1) sub.appendChild(VD.el('div', 'pd-label', ev.name));
                var stage = VD.el('div', 'pd-stage');
                var hasLogo = ev.places.some(function (p) { return p.logo; });
                var map = {}; ev.places.forEach(function (p) { map[p.rank] = p; });
                [2, 1, 3].forEach(function (rank) { stage.appendChild(stepNode(map[rank], rank, o, hasLogo, false, ghost)); });
                sub.appendChild(stage);
                area.appendChild(sub);
            });
            inner.appendChild(area);
            box.appendChild(inner);
        }

        /** Charge les podiums, redessine si nécessaire et programme le rafraîchissement. */
        function load(first) {
            VD.data({ type: 'podium', team: team ? 1 : 0, event: VD.eventsOf(o).join(',') }).then(function (d) {
                if (dead) return;
                if (d.status !== 'ok') { box.innerHTML = ''; box.appendChild(VD.el('div', 'lw-empty', d.message || 'Erreur de données')); return; }
                var list = d.events.filter(function (e) { return e.known; });
                var same = JSON.stringify(list) === JSON.stringify(events);
                events = list;
                if (!same) pageKey = null;
                sync(first);
            }).catch(function () {});
        }

        var onReveal = function () { if (!auto) sync(false); };
        document.addEventListener('vd-reveal', onReveal);
        load(true);
        timers.push(setInterval(function () { load(false); }, Math.max(5, +o.refresh || 20) * 1000));

        if (auto) {
            var gap = Math.max(0.5, +o.auto_seconds || 3) * 1000, hold = Math.max(1, +o.auto_hold || 8) * 1000;
            var startAt = ((ctx && ctx.lead) || 0) + 1200;
            var tick = function () {
                if (dead) return;
                if (!events.length) { timers.push(setTimeout(tick, 1000)); return; }
                var last = Math.floor(autoN / cycle) >= pages() - 1;
                if (autoN % cycle >= cycle - 1 && last) return;
                autoN++; sync(false);
                timers.push(setTimeout(tick, autoN % cycle === cycle - 1 ? hold : gap));
            };
            timers.push(setTimeout(tick, startAt));
        }
        /** Libère les minuteries et l'écoute des commandes de révélation. */
        el._destroy = function () { dead = true; document.removeEventListener('vd-reveal', onReveal); timers.forEach(function (t) { clearInterval(t); clearTimeout(t); }); };
    }

    /** Liste des champs d'options du widget, avec le sélecteur d'épreuves voulu. */
    function fieldsFor(evField) {
        return [
            evField,
            { key: 'title', label: 'Titre (sinon nom de l\'épreuve)', type: 'text', default: '' },
            { key: 'mixed', label: 'Disposition', type: 'select', default: 'one', options: [['one', 'Un podium à la fois'], ['pair', 'Mixte : 2 podiums côte à côte (ex. homme + femme)']] },
            { key: 'mixed_reveal', label: 'Mixte : révélation', type: 'select', default: 'together', options: [['together', 'Les deux podiums ensemble'], ['sequential', 'L\'un après l\'autre (dans l\'ordre des épreuves)']] },
            { key: 'control', label: 'Révélation', type: 'select', default: 'manual', options: [['manual', 'Manuelle (boutons de la régie)'], ['auto', 'Automatique']] },
            { key: 'reveal_order', label: 'Ordre de révélation', type: 'select', default: '321', options: [['321', '3e, 2e puis 1er'], ['123', '1er, 2e puis 3e'], ['213', '2e, 3e puis 1er']] },
            { key: 'auto_seconds', label: 'Auto : secondes entre deux marches', type: 'number', default: 3 },
            { key: 'auto_hold', label: 'Auto : pause avant l\'épreuve suivante (s)', type: 'number', default: 8 },
            { key: 'ghost', label: 'Marches vides visibles avant révélation', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'show_logo', label: 'Logos', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'show_club', label: 'Club', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'refresh', label: 'Actualisation des données (s)', type: 'number', default: 20 }
        ];
    }

    VD.register('podium', {
        label: 'Podium (individuel)',
        fields: fieldsFor({ key: 'events', label: 'Épreuves', type: 'events', default: [] }),
        /** Affiche le podium individuel. */
        render: function (el, o, ctx) { render(el, o, false, ctx); }
    });
    VD.register('podium_team', {
        label: 'Podium (équipes)',
        fields: fieldsFor({ key: 'events', label: 'Épreuves par équipes', type: 'team_events', default: [] }),
        /** Affiche le podium par équipes. */
        render: function (el, o, ctx) { render(el, o, true, ctx); }
    });
})(window.VD);
