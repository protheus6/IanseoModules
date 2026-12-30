/** VideoDirector - Widgets des finales individuelles et par équipes (tableau, scores, animations). */
(function (VD) {
    var LEAD = 0;
    var W = 1740, TOP = 144, H = 846, TG = 76;

    /** Nom d'une phase d'après son nombre de matchs (finale, demi-finale...). */
    function phaseName(n) {
        if (n === 0) return 'Finale';
        if (n === 1) return 'Bronze';
        if (n === 2) return 'Demi-finales';
        if (n === 4) return 'Quarts de finale';
        return '1/' + n + ' de finale';
    }

    /** Regroupe les épreuves liées (montante-descendante) en un seul tableau : à chaque tour, les matchs de l'épreuve et de ses épreuves « perdants » sont placés dans la même colonne. */
    function mergeUpdown(evs) {
        var byCode = {};
        evs.forEach(function (e) { byCode[e.event] = e; });
        var kids = {}, roots = [];
        evs.forEach(function (e) {
            if (e.parent && e.parent !== e.event && byCode[e.parent]) (kids[e.parent] = kids[e.parent] || []).push(e);
            else roots.push(e);
        });
        /** Liste l'épreuve et tous ses descendants. */
        function tree(e) { var l = [e]; (kids[e.event] || []).forEach(function (k) { l = l.concat(tree(k)); }); return l; }
        return roots.map(function (r) {
            var list = tree(r);
            if (list.length < 2) return r;
            list.sort(function (a, b) { return (a.rank_start || 1) - (b.rank_start || 1); });
            var phases = {}, known = false;
            list.forEach(function (e, idx) {
                known = known || e.known;
                e.phases.forEach(function (p) {
                    var key = p.n <= 1 ? 0 : p.n;
                    var arr = phases[key] = phases[key] || [];
                    p.matches.forEach(function (m) {
                        var c = Object.assign({}, m);
                        c.no = idx * 1000 + m.no + (p.n === 1 ? 500 : 0);
                        if (p.n <= 1 && e.rank_start) c.tag = 'Place ' + (e.rank_start + (p.n === 1 ? 2 : 0));
                        arr.push(c);
                    });
                });
            });
            var out = [];
            Object.keys(phases).map(Number).sort(function (a, b) { return b - a; }).forEach(function (n) {
                var ms = phases[n];
                if (n === 0) ms.sort(function (a, b) { return (Math.floor(a.no / 1000) - Math.floor(b.no / 1000)) || (a.no - b.no); });
                out.push({ n: n, matches: ms });
            });
            return { event: r.event, name: r.name, team: r.team, mode: r.mode, known: known, phases: out, updown: true };
        });
    }

    /** Construit la ligne d'un archer dans un match : rang, nom, club, score et volées. */
    function sideRow(s, other, m, showLogo, hasLogo, fs, showEnds, useShort, showLetter) {
        var row = VD.el('div', 'bk-row' + (showLetter ? ' bk-hascase' : '') + (s.winner ? ' bk-win' : (m.status === 'done' ? ' bk-lose' : '')));
        row.style.fontSize = fs + 'px';
        if (showLetter && !m.bye && (m.target || s.letter)) row.appendChild(VD.el('span', 'bk-case', (m.target || '') + (s.letter || '')));
        else if (showLetter) row.appendChild(VD.el('span', 'bk-case bk-case0', ''));
        if (showLogo && hasLogo) {
            var slot = VD.el('span', 'bk-logo');
            if (s.logo) {
                var img = Object.assign(document.createElement('img'), { decoding: 'async' });
                img.src = VD.logoUrl(s.ccode);
                img.onerror = function () { img.remove(); };
                slot.appendChild(img);
            }
            row.appendChild(slot);
        }
        var nameEl = VD.el('span', 'bk-name', (useShort && s.short) ? s.short : s.name);
        if (showEnds && !m.bye && s.known && s.ends && s.ends.length) {
            var ew = VD.el('span', 'bk-ends');
            s.ends.forEach(function (v, i) {
                var oe = other.ends && other.ends[i];
                ew.appendChild(VD.el('span', 'bk-end' + (m.mode === 'set' && oe !== undefined && v > oe ? ' bk-endw' : ''), String(v)));
            });
            var info = VD.el('span', 'bk-info');
            info.appendChild(nameEl); info.appendChild(ew);
            row.appendChild(info);
        } else row.appendChild(nameEl);
        var sc = '';
        if (m.bye && s.known) sc = 'BYE';
        else if (m.status !== 'upcoming' && s.known) sc = String(s.score);
        if (sc !== '') row.appendChild(VD.el('span', 'bk-score', sc));
        else row.appendChild(VD.el('span', 'bk-score bk-score0', ''));
        return row;
    }

    /** Construit la boîte d'un match avec ses deux archers et son numéro de cible. */
    function matchBox(m, P) {
        var compact = P.w < 300;
        if (compact) P.showLogo = false;
        var b = VD.el('div', 'bk-match' + (compact ? ' bk-compact' : '') + (m.status === 'live' ? ' bk-live' : ''));
        b.style.cssText = 'left:' + Math.round(P.x) + 'px;top:' + Math.round(P.cy - P.h / 2) + 'px;width:' + Math.round(P.w) + 'px;height:' + Math.round(P.h) + 'px';
        var fs = Math.max(14, Math.min(P.fsMax, Math.floor(P.h * (P.showEnds ? 0.235 : 0.28)), Math.floor(P.w / (P.useShort ? 10 : 8.5))));
        var r0 = sideRow(m.a, m.b, m, P.showLogo, P.hasLogo, fs, P.showEnds, P.useShort, P.showLetter);
        var r1 = sideRow(m.b, m.a, m, P.showLogo, P.hasLogo, fs, P.showEnds, P.useShort, P.showLetter);
        [r0, r1].forEach(function (r, k) {
            var src = P.rowSrc && P.rowSrc[k];
            var lv = P.live && P.live[m.__k + ':' + k];
            if (!P.anim && !lv) return;
            var d0 = P.anim ? (P.delay || 0) : 0;
            if (!src) {
                r.classList.add('bk-enter');
                r.style.animationDelay = Math.round(d0 + 150 + k * 90) + 'ms';
                return;
            }
            r.classList.add('bk-fly');
            VD.setVar(r, '--dx', Math.round(src[0]) + 'px');
            VD.setVar(r, '--dy', Math.round(src[1]) + 'px');
            r.style.animationDelay = Math.round(d0 + 250) + 'ms';
        });
        b.appendChild(r0); b.appendChild(r1);
        if (m.status === 'live') b.appendChild(VD.el('span', 'bk-badge', 'EN DIRECT'));
        if (m.tb && !m.bye) b.appendChild(VD.el('span', 'bk-tb' + (m.status === 'live' ? ' bk-tb2' : ''), m.tb));
        if (P.showTarget && !P.showLetter && m.target && !m.bye) b.appendChild(VD.el('span', 'bk-target', 'Cible ' + m.target));
        anim(b, P);
        return b;
    }

    /** Détermine pour chaque archer d'un match le match précédent dont il vient (animation d'avancée). */
    function rowSources(m, P, feeders) {
        return [m.a, m.b].map(function (s) {
            if (!s.known || !s.name) return null;
            for (var i = 0; i < feeders.length; i++) {
                var f = feeders[i];
                if (!f) continue;
                var idx = (f.m.a.known && f.m.a.name === s.name) ? 0 : ((f.m.b.known && f.m.b.name === s.name) ? 1 : -1);
                if (idx >= 0) return [f.x - P.x, f.cy + (idx ? 1 : -1) * f.h / 4 - (P.cy + (m.a === s ? -1 : 1) * P.h / 4)];
            }
            return null;
        });
    }

    /** Applique l'animation d'entrée à un élément. */
    function anim(el, P) {
        if (!P.anim) return;
        el.classList.add('bk-anim');
        VD.setVar(el, '--dx', Math.round(P.dx || 0) + 'px');
        VD.setVar(el, '--dy', Math.round(P.dy || 0) + 'px');
        el.style.animationDelay = Math.round(P.delay || 0) + 'ms';
    }

    /** Ajoute le titre d'une phase au-dessus de sa colonne. */
    function title(txt, x, y, w, fs, P) {
        var t = VD.el('div', 'bk-ptitle', txt);
        t.style.cssText = 'left:' + Math.round(x) + 'px;top:' + Math.round(y) + 'px;width:' + Math.round(w) + 'px;font-size:' + fs + 'px';
        anim(t, { anim: P.anim, dx: 0, dy: 20, delay: LEAD + Math.max(0, (P.delay || 0) - P.stepMs * 0.5) });
        return t;
    }

    /** Dessine le tableau d'une épreuve : colonnes de phases, boîtes de matchs et liens. */
    function drawBracket(box, ev, o, animate, live, lead) {
        LEAD = lead || 0;
        var regular = ev.phases.filter(function (p) { return p.n >= 2; });
        var lastN = +o.last_phases;
        if (!lastN) {
            var first = regular.length;
            regular.forEach(function (p, i) { if (i < first && p.matches.some(function (m) { return m.status !== 'upcoming'; })) first = i; });
            lastN = Math.max(3, Math.min(5, regular.length - first + 1));
        }
        lastN = Math.max(2, Math.min(6, lastN));
        var gold = ev.phases.filter(function (p) { return p.n === 0; })[0];
        var bronze = ev.phases.filter(function (p) { return p.n === 1; })[0];
        var rounds = regular.slice(-(lastN - 1));
        var gm = gold && gold.matches[0], bm = bronze && bronze.matches[0];
        var R = rounds.length;
        if (!R && !gm && !bm) return;
        var layout = o.layout || 'auto';
        var halves = (layout === 'halves') || (layout === 'auto' && R >= 3);
        if (R < 2) halves = false;
        var pan = (layout === 'pan') && R >= 2;
        if (pan) halves = false;
        var animMode = o.animation || 'advance';
        var doAnim = animate && animMode !== 'none';
        var stepMs = Math.max(150, +o.anim_ms || 600);
        var showLogo = o.show_logo !== '0' && o.show_logo !== false;
        var optEnds = (o.show_ends !== '0' && o.show_ends !== false);
        var showTarget = o.show_target === '1' || o.show_target === true;
        var showLetter = o.show_target === '2';
        var hasLogo = false;
        ev.phases.forEach(function (p) { p.matches.forEach(function (m) { m.mode = ev.mode; if (m.a.logo || m.b.logo) hasLogo = true; }); });

        ev.phases.forEach(function (p) { p.matches.forEach(function (m) { m.__k = ev.event + ':' + p.n + ':' + m.no; }); });
        var area = VD.el('div', 'bk-area');
        area.style.cssText = 'top:' + TOP + 'px;height:' + H + 'px';
        var pos = {};

        /** Complète les paramètres de dessin d'un match avec les options communes. */
        function base(P) { P.showLogo = showLogo; P.hasLogo = hasLogo; P.showEnds = optEnds && P.h >= 76 && P.w >= 330;;  P.delay = (P.delay || 0) + LEAD; P.anim = doAnim; P.live = (animMode !== 'none') ? live : null; P.stepMs = stepMs; P.showTarget = showTarget; P.showLetter = showLetter; return P; }
        /** Définit le décalage de départ de l'animation d'un match. */
        function from(P) { P.dx = 0; P.dy = (animMode === 'advance') ? 0 : 34; return P; }

        if (ev.updown) {
            var ucols = ev.phases.slice();
            if (lastN > 0 && +o.last_phases) ucols = ucols.slice(-Math.max(2, Math.min(6, +o.last_phases)));
            else ucols = ucols.slice(-5);
            var UN = ucols.length, ugap = 36, uw = Math.min(520, Math.floor((W - (UN - 1) * ugap) / UN)), ux = UN > 1 ? (W - UN * uw) / (UN - 1) : 0;
            var maxM = 1; ucols.forEach(function (c) { maxM = Math.max(maxM, c.matches.length); });
            var HTu = 64, slotU = (H - HTu) / maxM, hasTag = ucols.some(function (c) { return c.matches.some(function (m) { return m.tag; }); });
            var bhU = Math.max(40, Math.min(110, Math.floor(slotU - (hasTag ? 22 : 10)))), tfU = Math.max(24, Math.min(40, Math.floor(bhU * 0.45)));
            var prevCol = [];
            ucols.forEach(function (c, i) {
                var xx = i * (uw + ux), curCol = [];
                c.matches.forEach(function (match, j) {
                    var cy = HTu + (j + 0.5) * slotU + (hasTag ? 8 : 0);
                    var P = from(base({ x: xx, cy: cy, w: uw, h: bhU, fsMax: 30, delay: i * stepMs }));
                    if (i > 0) P.rowSrc = rowSources(match, P, prevCol);
                    curCol.push({ x: xx, cy: cy, h: bhU, m: match });
                    var bx = matchBox(match, P);
                    if (match.tag) bx.appendChild(VD.el('span', 'bk-target', match.tag));
                    area.appendChild(bx);
                });
                area.appendChild(title(c.n === 0 ? 'Finales' : phaseName(c.n), xx, 4, uw, tfU, { anim: doAnim, delay: i * stepMs, stepMs: stepMs }));
                prevCol = curCol;
            });
            box.appendChild(area);
            return;
        }

        if (!halves) {
            var N = R + ((gm || bm) ? 1 : 0);
            var bw = Math.min(560, Math.floor((W - (N - 1) * 60) / N));
            var gapX = N > 1 ? (W - N * bw) / (N - 1) : 0;
            var x0 = N > 1 ? 0 : (W - bw) / 2;
            var V = Math.min(N, 3), totalW = W;
            if (pan) { bw = Math.floor((W - (V - 1) * 60) / V); gapX = 60; x0 = 0; totalW = N * bw + (N - 1) * gapX; }
            var regionH = (H - TG) / 2;
            var minSlot = regionH;
            var HTp = 66;
            rounds.forEach(function (p) { minSlot = Math.min(minSlot, pan ? (H - HTp) / p.matches.length : regionH / Math.ceil(p.matches.length / 2)); });
            var bh = Math.max(44, Math.min(120, Math.floor(minSlot - (pan ? 6 : 14))));
            var tfs = Math.max(28, Math.min(52, Math.floor(bh * 0.5)));
            var fm = {};
            rounds.forEach(function (p, i) {
                var x = x0 + i * (bw + gapX), m = Math.ceil(p.matches.length / 2), slot = regionH / m;
                p.matches.forEach(function (match, j) {
                    var inTop = j < m, k = inTop ? j : j - m;
                    var cy = pan ? HTp + (j + 0.5) * ((H - HTp) / p.matches.length) : (inTop ? 0 : regionH + TG) + (k + 0.5) * slot;
                    var bhi = pan ? Math.max(44, Math.min(130, Math.floor((H - HTp) / p.matches.length - 8))) : bh;
                    var P = from(base({ x: x, cy: cy, w: bw, h: bhi, fsMax: 34, delay: i * stepMs }));
                    if (i > 0) P.rowSrc = rowSources(match, P, [fm[(i - 1) + ':' + (2 * j)], fm[(i - 1) + ':' + (2 * j + 1)]]);
                    fm[i + ':' + j] = { x: x, cy: cy, h: bhi, m: match };
                    area.appendChild(matchBox(match, P));
                });
                area.appendChild(title(phaseName(p.n), x, pan ? 6 : H / 2 - tfs * 0.6, bw, tfs, { anim: doAnim, delay: i * stepMs, stepMs: stepMs }));
            });
            if (gm || bm) {
                var xF = x0 + R * (bw + gapX), dl = R * stepMs;
                var cyG = regionH / 2 + 24, cyB = regionH + TG + regionH / 2 + 24;
                if (pan) { cyG = HTp + (H - HTp) * 0.3; cyB = HTp + (H - HTp) * 0.74; }
                var semis = R ? [fm[(R - 1) + ':0'], fm[(R - 1) + ':1']] : [];
                [[gm, cyG, 0], [bm, cyB, 1]].forEach(function (a) {
                    if (!a[0]) return;
                    var P = from(base({ x: xF, cy: a[1], w: bw, h: pan ? 120 : bh, fsMax: 34, delay: dl + a[2] * stepMs * 0.6 }));
                    P.rowSrc = rowSources(a[0], P, semis);
                    area.appendChild(matchBox(a[0], P));
                    area.appendChild(title(phaseName(a[2]), xF, a[1] - (pan ? 60 : bh / 2) - tfs * 1.25 - (showTarget ? 24 : 0), bw, tfs, { anim: doAnim, delay: P.delay - LEAD, stepMs: stepMs }));
                });
            }
        } else {
            var g = 18, HT = 64;
            var bw2 = (W - 2 * R * g) / (2 * R + 1.25), cw = bw2 * 1.25;
            var cx = R * (bw2 + g);
            var pos2 = {};
            var tfs2 = Math.max(22, Math.min(34, Math.floor(bw2 / 7.5)));
            rounds.forEach(function (p, k) {
                var c = p.matches.length, half = Math.max(1, Math.floor(c / 2)), slot = (H - HT) / half;
                var bh2 = Math.max(46, Math.min(104, Math.floor(slot - 14)));
                [0, 1].forEach(function (side) {
                    var list = p.matches.slice(side * half, side * half + half);
                    var x = side === 0 ? k * (bw2 + g) : W - bw2 - k * (bw2 + g);
                    list.forEach(function (match, j) {
                        var cy = HT + (j + 0.5) * slot;
                        var P = from(base({ x: x, cy: cy, w: bw2, h: bh2, fsMax: 30, useShort: true, delay: k * stepMs }));
                        if (k > 0) P.rowSrc = rowSources(match, P, [pos2[side + ':' + (k - 1) + ':' + (2 * j)], pos2[side + ':' + (k - 1) + ':' + (2 * j + 1)]]);
                        pos2[side + ':' + k + ':' + j] = { x: x, cy: cy, h: bh2, m: match };
                        area.appendChild(matchBox(match, P));
                    });
                    area.appendChild(title(phaseName(p.n), x, 4, bw2, tfs2, { anim: doAnim, delay: k * stepMs, stepMs: stepMs }));
                });
            });
            var dl2 = R * stepMs, bhC = 112, tfC = 40;
            var semis2 = R ? [pos2['0:' + (R - 1) + ':0'], pos2['1:' + (R - 1) + ':0']] : [];
            [[gm, 0.30, 0], [bm, 0.72, 1]].forEach(function (a) {
                if (!a[0]) return;
                var cy = HT + (H - HT) * a[1] - (a[2] ? 0 : 20);
                var P = from(base({ x: cx, cy: cy, w: cw, h: bhC, fsMax: 34, useShort: true, delay: dl2 + a[2] * stepMs * 0.6 }));
                P.rowSrc = rowSources(a[0], P, semis2);
                area.appendChild(matchBox(a[0], P));
                area.appendChild(title(phaseName(a[2]), cx, cy - bhC / 2 - tfC * 1.25 - (showTarget ? 24 : 0), cw, tfC, { anim: doAnim, delay: P.delay - LEAD, stepMs: stepMs }));
            });
        }
        if (pan) {
            var vp = VD.el('div', 'bk-vp');
            vp.style.cssText = 'top:' + TOP + 'px;height:' + H + 'px';
            area.style.cssText = 'top:0;right:auto;height:' + H + 'px;width:' + Math.round(totalW) + 'px';
            var step = bw + gapX, maxOff = Math.max(0, N - V) * step;
            vp.appendChild(area); box.appendChild(vp);
            box.__t = box.__t || [];
            if (!doAnim) area.style.transform = 'translateX(-' + maxOff + 'px)';
            else for (var ci = V; ci < N; ci++) (function (i) {
                box.__t.push(setTimeout(function () { area.style.transform = 'translateX(-' + ((i - V + 1) * step) + 'px)'; }, Math.max(0, LEAD + i * stepMs - 300)));
            })(ci);
        } else box.appendChild(area);
    }
    /** Liste des champs d'options du widget, avec le sélecteur d'épreuves voulu. */
    function fieldsFor(selector) {
        selector.hideChildrenWhen = 'updown'; selector.only = 'phases';
        return [
            selector,
            { key: 'title', label: 'Titre (sinon nom de l\'épreuve)', type: 'text', default: '' },
            { key: 'last_phases', label: 'Nombre de colonnes (de la finale vers le 1er tour)', type: 'select', default: '0',
              options: [['0', 'Auto (depuis le premier tour joué)'], ['2', '2 (demis + finale)'], ['3', '3 (quarts, demis, finale)'], ['4', '4 (1/8 de finale…)'], ['5', '5 (1/16 de finale…)']] },
            { key: 'layout', label: 'Disposition', type: 'select', default: 'auto', options: [['auto', 'Auto (2 moitiés d\'arbre dès 4 colonnes)'], ['single', 'Une seule direction'], ['halves', 'Deux moitiés d\'arbre'], ['pan', 'Défilement horizontal (la vue suit les tuiles)']] },
            { key: 'updown', label: 'Montante-descendante', type: 'select', default: '0', options: [['0', 'Non'], ['1', 'Oui']] },
            { key: 'animation', label: 'Animation', type: 'select', default: 'advance', options: [['advance', 'Les vainqueurs avancent de phase en phase'], ['phases', 'Les phases apparaissent l\'une après l\'autre'], ['none', 'Aucune']] },
            { key: 'anim_ms', label: 'Délai entre phases (ms)', type: 'number', default: 600 },
            { key: 'show_logo', label: 'Logo du club (s\'il existe)', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'show_ends', label: 'Scores de volées sous le nom (si la tuile est assez haute)', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'show_target', label: 'Numéros de cibles', type: 'select', default: '0', options: [['0', 'Non'], ['1', 'Numéro de cible'], ['2', 'Case cible + lettre au début de chaque tuile (ex. 12A)']] },
            { key: 'show_empty', label: 'Épreuves sans archer encore connu', type: 'select', default: '0', options: [['0', 'Masquer'], ['1', 'Afficher']] },
            { key: 'page_seconds', label: 'Secondes par épreuve', type: 'number', default: 10 },
            { key: 'refresh', label: 'Rafraîchir toutes les (s)', type: 'number', default: 15 }
        ];
    }

    /** Rendu commun des finales individuelles et par équipes. */
    function render(el, o, team, ctx) {
        var leadMs = ctx && ctx.lead ? ctx.lead + 150 : 0;
        var box = VD.el('div', 'lw bk');
        el.appendChild(box);
        var events = [], idx = 0, timers = [], dead = false;

        var prev = {};
        var shownSig = '';
        var firstDraw = true;
        /** Réduit les données de l'épreuve à ce qui détermine l'affichage, pour détecter un changement. */
        function snap(evs) {
            var m = {};
            evs.forEach(function (e) { e.phases.forEach(function (p) { p.matches.forEach(function (x) {
                m[e.event + ':' + p.n + ':' + x.no + ':0'] = x.a.known ? x.a.name : '';
                m[e.event + ':' + p.n + ':' + x.no + ':1'] = x.b.known ? x.b.name : '';
            }); }); });
            return m;
        }
        /** Dessine le tableau de l'épreuve courante. */
        function draw(animate, live) {
            (box.__t || []).forEach(clearTimeout); box.__t = [];
            box.innerHTML = '';
            if (!events.length) { box.appendChild(VD.el('div', 'lw-empty', 'Pas de phase finale à afficher')); return; }
            if (idx >= events.length) idx = 0;
            var ev = events[idx];
            shownSig = JSON.stringify(ev);
            var inner = VD.el('div', 'lw-inner' + (animate ? ' lw-anim' : ''));
            var h = VD.el('div', 'lw-head');
            var t = VD.el('h1', 'lw-title', o.title || ev.name);
            h.appendChild(t);
            VD.fitTitle(t);
            h.appendChild(VD.el('div', 'lw-sub', 'Phases finales' + (events.length > 1 ? '  ·  ' + (idx + 1) + '/' + events.length : '')));
            inner.appendChild(h);
            box.appendChild(inner);
            drawBracket(inner, ev, o, animate, live, firstDraw ? leadMs : 0);
            firstDraw = false;
        }
        /** Charge les données, redessine si nécessaire et programme le prochain rafraîchissement. */
        function load(first, advance) {
            var evs = VD.eventsOf(o).join(',');
            VD.data({ type: 'bracket', team: team ? 1 : 0, event: evs, updown: (o.updown === '1' || o.updown === true) ? 1 : 0 }).then(function (d) {
                if (dead) return;
                if (d.status !== 'ok') { box.innerHTML = ''; box.appendChild(VD.el('div', 'lw-empty', d.message || 'Erreur de données')); return; }
                var showEmpty = o.show_empty === '1' || o.show_empty === true;
                var dd = d.events;
                if (o.updown === '1' || o.updown === true) dd = mergeUpdown(dd);
                events = dd.filter(function (e) { return showEmpty || e.known; });
                var ns = snap(events), live = null;
                if (!first) { live = {}; for (var k in ns) if (ns[k] && ns[k] !== prev[k] && (k in prev)) live[k] = 1; }
                prev = ns;
                if (advance && events.length > 1) { idx = (idx + 1) % events.length; draw(true, null); return; }
                if (!first && events.length && idx < events.length && JSON.stringify(events[idx]) === shownSig) return;
                draw(first, live);
            }).catch(function () {});
        }
        load(true);
        timers.push(setInterval(function () { if (events.length > 1) load(false, true); else if (!events.length) load(false); }, Math.max(3, +o.page_seconds || 10) * 1000));
        timers.push(setInterval(function () { if (events.length <= 1) load(false); }, Math.max(5, +o.refresh || 15) * 1000));
        /** Libère les minuteries du widget. */
        el._destroy = function () { dead = true; timers.forEach(clearInterval); (box.__t || []).forEach(clearTimeout); };
    }

    VD.register('bracket', {
        label: 'Phases finales (individuel)',
        fields: fieldsFor({ key: 'events', label: 'Épreuves', type: 'events', default: [] }),
        /** Affiche les finales individuelles. */
        render: function (el, o, ctx) { render(el, o, false, ctx); }
    });
    VD.register('bracket_team', {
        label: 'Phases finales (équipes)',
        fields: fieldsFor({ key: 'events', label: 'Épreuves par équipes', type: 'team_events', default: [] }),
        /** Affiche les finales par équipes. */
        render: function (el, o, ctx) { render(el, o, true, ctx); }
    });
})(window.VD);
