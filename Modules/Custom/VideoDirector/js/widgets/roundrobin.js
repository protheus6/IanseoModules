/** VideoDirector - Widgets des épreuves en poules (Round Robin) : classement des poules et rencontres de chaque tour, individuel et par équipes. */
(function (VD) {

    /** Choisit le niveau à afficher pour une épreuve : celui demandé, sinon le plus avancé (dernier niveau dont des matchs sont terminés, à défaut le premier). */
    function pickLevel(e, want) {
        var lv = e.levels.filter(function (l) { return l.groups.some(function (g) { return g.participants.length; }); });
        if (!lv.length) return null;
        if (want && want !== 'auto') {
            var f = lv.filter(function (l) { return String(l.level) === String(want); })[0];
            return f || null;
        }
        var started = lv.filter(function (l) {
            return l.groups.some(function (g) { return g.rounds.some(function (r) { return r.matches.some(function (m) { return m.decided; }); }); });
        });
        return started.length ? started[started.length - 1] : lv[0];
    }

    /** Titre d'un groupe d'affichage : épreuve, niveau (s'il y en a plusieurs) et poule (s'il y en a plusieurs). */
    function groupTitle(e, l, g) {
        var t = e.name;
        if (e.levels.length > 1) t += ' · ' + (l.name || 'Niveau ' + l.level);
        if (l.groups.length > 1) t += ' · ' + (g.name || 'Poule ' + g.group);
        return t;
    }

    /** Choisit les tours à afficher : tous, ou le tour en cours (premier tour dont un match n'est pas terminé, sinon le dernier). */
    function pickRounds(g, mode) {
        var rounds = g.rounds.filter(function (r) { return r.matches.some(function (m) { return m.a.known || m.b.known; }); });
        if (mode === 'all' || rounds.length <= 1) return rounds;
        var open = rounds.filter(function (r) { return r.matches.some(function (m) { return m.a.known && m.b.known && !m.decided; }); })[0];
        return [open || rounds[rounds.length - 1]];
    }

    /** Texte du score d'un match : points de sets (mode « sets ») ou total des flèches ; « vs » tant que rien n'est tiré. */
    function scoreText(m, mode) {
        var sa = mode === 1 ? m.a.set : m.a.score, sb = mode === 1 ? m.b.set : m.b.score;
        if (!m.decided && !sa && !sb && !m.a.score && !m.b.score) return 'vs';
        return sa + ' - ' + sb;
    }

    /** Champs d'options communs aux deux widgets. */
    function fields(selector) {
        selector.only = 'rr';
        return [
            selector,
            { key: 'title', label: 'Titre (sinon épreuve · niveau · poule)', type: 'text', default: '' },
            { key: 'view', label: 'Contenu', type: 'select', default: 'standings', options: [['standings', 'Classement des poules'], ['rounds', 'Tableau : rencontres de chaque tour'], ['matches', 'Rencontres d\'un tour']] },
            { key: 'level', label: 'Niveau', type: 'select', default: 'auto', options: [['auto', 'Automatique (le plus avancé)'], ['1', 'Niveau 1'], ['2', 'Niveau 2'], ['3', 'Niveau 3'], ['4', 'Niveau 4']] },
            { key: 'round', label: 'Tours affichés', type: 'select', default: 'auto', options: [['auto', 'Le tour en cours'], ['all', 'Tous les tours (une page par tour)']], when: ['view', 'matches'] },
            { key: 'rounds_n', label: 'Nombre de tours côte à côte', type: 'select', default: '3', options: [['2', '2'], ['3', '3'], ['4', '4']], when: ['view', 'rounds'] },
            { key: 'rounds_mode', label: 'Tours du tableau', type: 'select', default: 'auto', options: [['auto', 'Autour du tour en cours'], ['all', 'Tous (une page par groupe de tours)']], when: ['view', 'rounds'] },
            { key: 'mode', label: 'Affichage', type: 'select', default: 'pages', options: [['pages', 'Page par page'], ['scroll', 'Défilement continu']] },
            { key: 'group_mode', label: 'Regroupement', type: 'select', default: 'one', options: [['one', 'Un groupe par page'], ['pack', 'Regrouper les petits groupes']] },
            { key: 'cols', label: 'Colonnes d\'affichage', type: 'select', default: '1', options: [['1', '1 Colonne'], ['2', '2 Colonnes, En alternance'], ['2m', '2 Colonnes, coupé au milieu']] },
            { key: 'per_page', label: 'Lignes par colonne (page par page)', type: 'number', default: 10 },
            { key: 'overflow', label: 'Liste trop longue pour une page', type: 'select', default: 'split', options: [['split', 'La découper en plusieurs pages'], ['scroll', 'La faire défiler dans la page']], when: ['mode', 'pages'] },
            { key: 'page_seconds', label: 'Secondes par page', type: 'number', default: 8 },
            VD.pageFields(['mode', 'pages'])[0], VD.pageFields(['mode', 'pages'])[1],
            { key: 'scroll_speed', label: 'Vitesse de défilement (px/s)', type: 'number', default: 50 },
            { key: 'scroll_delay', label: 'Délai de défilement (s, avant le départ)', type: 'number', default: 2 },
            { key: 'row_height', label: 'Hauteur de ligne (défilement, px)', type: 'number', default: 64 },
            { key: 'columns_s', label: 'Colonnes du classement (ordre)', type: 'columns', default: ['rank', 'name', 'played', 'points', 'tb'], when: ['view', 'standings'],
              choices: [['rank', 'Rang'], ['name', 'Équipe / archer'], ['club', 'Club (individuel)'], ['played', 'Matchs joués'], ['wdl', 'Victoires - nuls - défaites'], ['points', 'Points'], ['tb', 'Départage']] },
            { key: 'animation', label: 'Animation', type: 'select', default: 'advance', options: [['advance', 'Les équipes avancent de tour en tour'], ['phases', 'Les tours apparaissent l\'un après l\'autre'], ['none', 'Aucune']], when: ['view', ['rounds', 'matches']] },
            { key: 'anim_ms', label: 'Délai entre tours (ms)', type: 'number', default: 600, when: ['view', ['rounds', 'matches']] },
            { key: 'show_header', label: 'En-têtes de colonnes', type: 'select', default: '0', options: [['0', 'Non'], ['1', 'Oui']], when: ['view', 'standings'] },
            { key: 'show_logo', label: 'Logo (s\'il existe)', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'top3', label: 'Mettre en évidence le top 3', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']], when: ['view', 'standings'] },
            { key: 'refresh', label: 'Rafraîchir toutes les (s)', type: 'number', default: 20 }
        ];
    }

    /** Ligne d'un côté d'une rencontre, au même style que les finales : cible, logo, nom, points par volée et score. */
    function sideRow(s, other, m, mode, showLogo, fs, showEnds) {
        var row = VD.el('div', 'bk-row bk-hascase' + (s.win ? ' bk-win' : (m.decided ? ' bk-lose' : '')));
        row.style.fontSize = fs + 'px';
        row.appendChild(VD.el('span', 'bk-case', s === m.a ? (m.target || '').replace(/^0+/, '') : ''));
        if (showLogo) {
            var slot = VD.el('span', 'bk-logo');
            if (s.logo) { var img = Object.assign(document.createElement('img'), { decoding: 'async' }); img.src = VD.logoUrl(s.ccode); img.onerror = function () { img.remove(); }; slot.appendChild(img); }
            row.appendChild(slot);
        }
        var nameEl = VD.el('span', 'bk-name', s.known ? s.name : '—');
        if (showEnds && s.known && s.ends && s.ends.length) {
            var ew = VD.el('span', 'bk-ends');
            s.ends.forEach(function (v, i) {
                var oe = other.ends && other.ends[i];
                ew.appendChild(VD.el('span', 'bk-end' + (mode === 1 && oe !== undefined && v > oe ? ' bk-endw' : ''), String(v)));
            });
            var info = VD.el('span', 'bk-info');
            info.appendChild(nameEl); info.appendChild(ew);
            row.appendChild(info);
        } else row.appendChild(nameEl);
        var started = m.decided || s.score || other.score;
        row.appendChild(VD.el('span', 'bk-score' + (started ? '' : ' bk-score0'), started ? String(mode === 1 ? s.set : s.score) : ''));
        return row;
    }

    /** Affiche les rencontres d'un tour sous forme de cartes, comme les matchs des finales (une page par tour). */
    function renderCards(el, o, team, ctx) {
        var box = VD.el('div', 'lw bk'), pages = [], idx = 0, sig = '', timers = [], dead = false, lastKey = '', prevK = {}, firstDraw = true;
        var lead = ctx && ctx.lead ? ctx.lead + 150 : 0, stepMs = Math.max(150, +o.anim_ms || 600), doAnim = o.animation !== 'none', advance = o.animation !== 'phases' && doAnim;
        el.appendChild(box);
        /** Construit la liste des pages (épreuve, niveau, poule, tour) à partir des données. */
        function build(d) {
            var out = [];
            d.events.forEach(function (e) {
                var l = pickLevel(e, o.level);
                if (!l) return;
                l.groups.forEach(function (g) {
                    if (o.view === 'rounds') {
                        var all = pickRounds(g, 'all'), n = Math.max(2, Math.min(4, +o.rounds_n || 3));
                        if (!all.length) return;
                        var cur = all.findIndex(function (r) { return r.matches.some(function (m) { return m.a.known && m.b.known && !m.decided; }); });
                        if (cur < 0) cur = all.length - 1;
                        var starts = [];
                        if (o.rounds_mode === 'all') for (var s = 0; s < all.length; s += n) starts.push(s);
                        else starts.push(Math.max(0, Math.min(all.length - n, cur - Math.floor(n / 2))));
                        starts.forEach(function (s) {
                            var cols = all.slice(s, s + n).map(function (r) { return { label: 'Tour ' + r.round, cur: r === all[cur], matches: r.matches.filter(function (m) { return m.a.known || m.b.known; }) }; });
                            out.push({ title: o.title || groupTitle(e, l, g), sub: 'Poules', mode: l.mode, cols: cols });
                        });
                        return;
                    }
                    pickRounds(g, o.round).forEach(function (r) {
                        var ms = r.matches.filter(function (m) { return m.a.known || m.b.known; });
                        if (ms.length) out.push({ title: o.title || groupTitle(e, l, g), sub: 'Tour ' + r.round, mode: l.mode, cols: [{ label: '', matches: ms, grid: true }] });
                    });
                });
            });
            return out;
        }
        /** Dessine la page courante : titre et grille de cartes. */
        function draw() {
            box.innerHTML = '';
            if (!pages.length) { box.appendChild(VD.el('div', 'lw-empty', 'Aucune rencontre pour le moment')); return; }
            if (idx >= pages.length) idx = 0;
            var p = pages[idx], pkey = p.title + '|' + p.sub + '|' + p.cols.map(function (c) { return c.label; }).join(','), pageNew = pkey !== lastKey, curK = {}, ld = firstDraw ? lead : 0;
            lastKey = pkey; firstDraw = false;
            var inner = VD.el('div', 'lw-inner lw-anim'), h = VD.el('div', 'lw-head');
            var t = VD.el('h1', 'lw-title', p.title);
            h.appendChild(t);
            VD.fitTitle(t);
            h.appendChild(VD.el('div', 'lw-sub', p.sub + (pages.length > 1 ? '  ·  ' + (idx + 1) + '/' + pages.length : '')));
            inner.appendChild(h);
            var showLogo = o.show_logo !== '0' && o.show_logo !== false;
            var area = VD.el('div', 'bk-area rr-grid');
            /** Ajoute une carte de rencontre dans un conteneur. */
            function card(host, m, ch, ci, j, geo) {
                var fs = Math.max(16, Math.min(34, Math.floor(ch * 0.26))), ends = ch >= 84;
                var c = VD.el('div', 'bk-match rr-card' + (m.live ? ' bk-live' : ''));
                c.style.height = ch + 'px';
                c.appendChild(sideRow(m.a, m.b, m, p.mode, showLogo, fs, ends));
                c.appendChild(sideRow(m.b, m.a, m, p.mode, showLogo, fs, ends));
                if (m.live) c.appendChild(VD.el('span', 'bk-badge', 'EN DIRECT'));
                var k = pkey + '|' + m.no, v = m.a.name + ':' + m.a.score + ':' + m.a.set + '/' + m.b.name + ':' + m.b.score + ':' + m.b.set;
                curK[k] = v;
                if (doAnim && pageNew) {
                    c.classList.add('bk-anim');
                    var d0 = ld + ci * stepMs;
                    c.style.setProperty('--dx', '0px'); c.style.setProperty('--dy', advance ? '0px' : '34px');
                    c.style.animationDelay = Math.round(d0) + 'ms';
                    [m.a, m.b].forEach(function (s, kk) {
                        var row = c.children[kk], src = geo && s.known && geo.prev[s.name];
                        if (!src) { row.classList.add('bk-enter'); row.style.animationDelay = Math.round(d0 + 150 + kk * 90) + 'ms'; return; }
                        row.classList.add('bk-fly');
                        row.style.setProperty('--dx', Math.round(src[0] - geo.x) + 'px');
                        row.style.setProperty('--dy', Math.round(src[1] - (geo.y + (kk ? 0.75 : 0.25) * ch)) + 'px');
                        row.style.animationDelay = Math.round(d0 + 250) + 'ms';
                    });
                } else if (doAnim && prevK[k] !== undefined && prevK[k] !== v) {
                    [].forEach.call(c.querySelectorAll('.bk-row'), function (r) { r.classList.add('bk-enter'); });
                }
                host.appendChild(c);
            }
            var gap = 22;
            if (p.cols.length === 1 && p.cols[0].grid) {
                var n = p.cols[0].matches.length, cc = n > 3 ? 2 : 1, rows = Math.ceil(n / cc), ch0 = Math.min(150, Math.floor((846 - (rows - 1) * gap) / rows));
                area.style.cssText = 'top:144px;height:846px;display:grid;gap:' + gap + 'px;grid-template-columns:repeat(' + cc + ',1fr);align-content:start';
                p.cols[0].matches.forEach(function (m, j) { card(area, m, ch0, 0, j); });
                if (VD.noGrid) {
                    /* sans grille CSS : cartes en boîtes flex à la ligne */
                    area.style.cssText = 'top:144px;height:846px;display:flex;flex-wrap:wrap;align-content:flex-start';
                    Array.prototype.forEach.call(area.children, function (c, j) { c.style.width = 'calc((100% - ' + ((cc - 1) * gap) + 'px) / ' + cc + ')'; c.style.marginRight = ((j % cc) < cc - 1 ? gap : 0) + 'px'; c.style.marginBottom = gap + 'px'; });
                }
            } else {
                var maxN = Math.max.apply(null, p.cols.map(function (c) { return c.matches.length; })), tH = 64, g2 = 16;
                var ch1 = Math.min(150, Math.floor((846 - tH - (maxN - 1) * g2) / Math.max(1, maxN)));
                area.style.cssText = 'top:144px;height:846px;display:grid;gap:40px;grid-template-columns:repeat(' + p.cols.length + ',1fr);align-content:start';
                var colW = (1740 - (p.cols.length - 1) * 40) / p.cols.length, prevPos = {};
                p.cols.forEach(function (c, ci) {
                    var curPos = {}, colX = ci * (colW + 40);
                    var col = VD.el('div', 'rr-col');
                    col.style.cssText = 'display:flex;flex-direction:column;gap:' + g2 + 'px;min-width:0';
                    var tt = VD.el('div', 'bk-ptitle rr-ctitle' + (c.cur ? ' rr-cur' : ''), c.label);
                    if (doAnim && pageNew) { tt.classList.add('bk-anim'); tt.style.setProperty('--dx', '0px'); tt.style.setProperty('--dy', '20px'); tt.style.animationDelay = Math.round(ld + ci * stepMs) + 'ms'; }
                    col.appendChild(tt);
                    c.matches.forEach(function (m, j) {
                        var top = tH + g2 + j * (ch1 + g2);
                        card(col, m, ch1, ci, j, advance ? { prev: prevPos, x: colX, y: top } : null);
                        if (m.a.known) curPos[m.a.name] = [colX, top + 0.25 * ch1];
                        if (m.b.known) curPos[m.b.name] = [colX, top + 0.75 * ch1];
                    });
                    prevPos = curPos;
                    area.appendChild(col);
                });
                if (VD.noGrid) {
                    area.style.cssText = 'top:144px;height:846px;display:flex;align-items:flex-start';
                    Array.prototype.forEach.call(area.children, function (c, j) { c.style.width = 'calc((100% - ' + ((p.cols.length - 1) * 40) + 'px) / ' + p.cols.length + ')'; c.style.marginRight = (j < p.cols.length - 1 ? 40 : 0) + 'px'; });
                }
            }
            prevK = curK;
            inner.appendChild(area);
            box.appendChild(inner);
        }
        /** Charge les données et redessine si elles ont changé. */
        function load() {
            VD.data({ type: 'rr', team: team ? 1 : 0, event: VD.eventsOf(o).join(',') }).then(function (d) {
                if (dead) return;
                if (d.status !== 'ok') { box.innerHTML = ''; box.appendChild(VD.el('div', 'lw-empty', d.message || 'Erreur de données')); return; }
                var np = build(d), ns = JSON.stringify(np);
                if (ns === sig) return;
                sig = ns; pages = np; draw();
            }).catch(function () {});
        }
        load();
        timers.push(setInterval(function () { if (pages.length > 1) { idx = (idx + 1) % pages.length; draw(); } }, Math.max(3, +o.page_seconds || 8) * 1000));
        timers.push(setInterval(load, Math.max(5, +o.refresh || 20) * 1000));
        /** Libère les minuteries du widget. */
        el._destroy = function () { dead = true; timers.forEach(clearInterval); };
    }

    /** Affiche le classement des poules (moteur de liste) ou les rencontres d'un tour (cartes). */
    function render(el, o, team, ctx) {
        if (o.view === 'matches' || o.view === 'rounds') return renderCards(el, o, team, ctx);
        var matches = false;
        var oo = Object.assign({}, o, { columns: matches ? o.columns_m : o.columns_s });
        VD.listWidget(el, oo, {
            ctx: ctx,
            /** Paramètres de la requête à l'API de données. */
            params: function (o) { return { type: 'rr', team: team ? 1 : 0, event: VD.eventsOf(o).join(',') }; },
            /** Un groupe par poule (classement) ou par poule et par tour (rencontres). */
            groups: function (d) {
                var out = [];
                d.events.forEach(function (e) {
                    var l = pickLevel(e, o.level);
                    if (!l) return;
                    l.groups.forEach(function (g) {
                        if (!g.participants.length) return;
                        var base = groupTitle(e, l, g);
                        if (!matches) { out.push({ name: base, rows: g.participants.map(function (p) { return Object.assign({}, p, { lv: l }); }) }); return; }
                        pickRounds(g, o.round).forEach(function (r) {
                            var rows = r.matches.filter(function (m) { return m.a.known || m.b.known; }).map(function (m) { return { m: m, mode: l.mode }; });
                            if (rows.length) out.push({ name: base + ' · Tour ' + r.round, rows: rows });
                        });
                    });
                });
                return out;
            },
            defaultColumns: matches ? ['target', 'a', 'score', 'b'] : ['rank', 'name', 'played', 'points', 'tb'],
            defaultTitle: 'Poules',
            emptyText: 'Aucune poule pour le moment',
            /** Sous-titre de page : contenu affiché et numéro de partie. */
            subtitle: function (p) { return (matches ? 'Rencontres' : 'Classement') + (p.parts > 1 ? '  ·  ' + p.part + '/' + p.parts : ''); },
            /** Définition des colonnes du classement ou des rencontres. */
            defs: function (d, k) {
                if (!matches) {
                    return {
                        rank: { w: [VD.px(90, k)], h: ['Rang'], cell: function (r) { return [{ t: r.rank, cls: 'c-rank' }]; } },
                        name: { w: ['minmax(0,1.5fr)'], h: [team ? 'Équipe' : 'Archer'], cell: function (r) { return [team ? { t: r.name, cls: 'c-name', club: true, logo: r.logo ? r.ccode : '' } : { t: r.name, cls: 'c-name' }]; } },
                        club: { w: ['minmax(0,0.9fr)'], h: ['Club'], cell: function (r) { return [{ t: r.club, cls: 'c-club', club: true, logo: r.logo ? r.ccode : '' }]; } },
                        played: { w: [VD.px(120, k)], h: ['Joués'], hr: true, cell: function (r) { return [{ t: r.played + ' J', cls: 'c-dist' }]; } },
                        wdl: { w: [VD.px(250, k)], h: ['V · N · D'], hr: true, cell: function (r) { return [{ t: r.won + ' V · ' + r.drawn + ' N · ' + r.lost + ' D', cls: 'c-dist' }]; } },
                        points: { w: [VD.px(150, k)], h: ['Points'], hr: true, cell: function (r) { return [{ t: r.points + ' pts', cls: 'c-score' }]; } },
                        tb: { w: [VD.px(230, k)], h: ['Départage'], hr: true, cell: function (r) { return [{ t: (r.lv && r.lv.tb_label ? r.lv.tb_label + ' ' : '') + r.tb, cls: 'c-dist' }]; } }
                    };
                }
                /** Cellule du nom d'un côté du match, mise en évidence si vainqueur. */
                function side(s, cls) {
                    var c = { t: s.known ? s.name : '—', cls: cls + (s.win ? ' c-win' : ''), club: s.known, logo: s.known && s.logo ? s.ccode : '' };
                    return [c];
                }
                return {
                    target: { w: [VD.px(230, k)], cell: function (r) { return [{ t: r.m.target ? 'Cible ' + r.m.target.replace(/^0+/, '') : '', cls: 'c-target' }]; } },
                    a: { w: ['minmax(0,1fr)'], cell: function (r) { return side(r.m.a, 'c-name c-rra'); } },
                    score: { w: [VD.px(220, k)], cell: function (r) { return [{ t: scoreText(r.m, r.mode), cls: 'c-rrs', live: r.m.live }]; } },
                    detail: { w: [VD.px(220, k)], cell: function (r) { return [{ t: r.mode === 1 && (r.m.a.score || r.m.b.score) ? r.m.a.score + ' - ' + r.m.b.score : '', cls: 'c-rrs c-rrd' }]; } },
                    b: { w: ['minmax(0,1fr)'], cell: function (r) { return side(r.m.b, 'c-name c-rrb'); } }
                };
            }
        });
    }

    VD.register('roundrobin', {
        label: 'Poules - Round Robin (individuel)',
        fields: fields({ key: 'events', label: 'Épreuves en poules', type: 'events', default: [] }),
        /** Affiche les poules individuelles. */
        render: function (el, o, ctx) { render(el, o, false, ctx); }
    });
    VD.register('roundrobin_team', {
        label: 'Poules - Round Robin (équipes)',
        fields: fields({ key: 'events', label: 'Épreuves en poules par équipes', type: 'team_events', default: [] }),
        /** Affiche les poules par équipes. */
        render: function (el, o, ctx) { render(el, o, true, ctx); }
    });
})(window.VD);
