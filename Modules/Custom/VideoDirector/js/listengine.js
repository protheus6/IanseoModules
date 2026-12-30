/** VideoDirector - Moteur commun des widgets de liste (pages, défilement, colonnes, qualifiés). */
(function (VD) {
    var HEAD_H = 118, AREA_H = 830;

    /** Renvoie la liste des épreuves ou catégories sélectionnées dans les options d'un widget. */
    VD.eventsOf = function (o) {
        if (Array.isArray(o.events) && o.events.length) return o.events;
        return o.event ? [o.event] : [];
    };

    /** Moteur commun des widgets de liste (résultats, liste de départ) : chargement, mise en pages, défilement et rafraîchissement automatique. */
    VD.listWidget = function (el, o, cfg) {
        var cols = (String(o.cols).charAt(0) === '2') ? 2 : 1;
        /* 2 colonnes : répartition alternée (cible / catégorie 1 à gauche, 2 à droite…) par défaut, ou liste coupée en deux moitiés */
        var altMode = cols === 2 && String(o.cols) !== '2m';
        var scroll = o.mode === 'scroll';
        var perPage = Math.max(1, +o.per_page || 10);
        var pack = o.group_mode === 'pack';
        var ovScroll = !scroll && o.overflow === 'scroll';
        var colKeys = (Array.isArray(o.columns) && o.columns.length) ? o.columns : cfg.defaultColumns;
        var showHead = o.show_header === '1' || o.show_header === true;
        var HEAD_COL_H = 44;
        var top3 = o.top3 !== '0' && o.top3 !== false;
        var showLogo = o.show_logo !== '0' && o.show_logo !== false;
        var curveOn = o.show_curve === '1' || o.show_curve === true, curveLo = 0, curveHi = 1;
        var k = cols === 2 ? 0.75 : 1;

        var ctx = cfg.ctx, finished = false;
        var box = VD.el('div', 'lw');
        el.appendChild(box);
        var data = null, defs = null, groups = [], pages = [], idx = 0;
        var trendIO = null, timers = [], raf = null, dead = false, scrollY = 0, pageTimer = null, lastJson = '', pageDue = 0, keepDue = false;

        /** Demande le passage au pas suivant (pas réglé « fin de défilement »), une seule fois par présentation du pas. */
        function finish(afterMs) {
            if (finished || !ctx || !ctx.untilEnd || !ctx.finish) return;
            finished = true;
            ctx.finish(afterMs);
        }
        /** Temps restant (ms) de la durée du pas : sert quand il n'y a rien à faire défiler. */
        function remainingMs() {
            if (!ctx || !(ctx.duration > 0)) return -1;
            return Math.max(0, ctx.duration * 1000 - (VD.serverNow() - ctx.visitStart));
        }
        /** Rien à faire défiler : le pas dure sa durée normale. */
        function noScroll() { var r = remainingMs(); if (r >= 0) finish(r); }

        /** Transforme les lignes d'un groupe en éléments d'affichage et marque les qualifiés et la ligne de coupure. */
        function markGroup(g) {
            var nq = 0;
            if (o.qualified === 'event') nq = g.nq || 0;
            else if (o.qualified === 'custom') nq = +o.qualified_n || 0;
            var items = [];
            /* 2 colonnes et liste par cible : la cible 1 à gauche, la cible 2 à droite, la 3 à gauche… (cfg.altKey donne la clé de regroupement d'une ligne, null si désactivé) */
            var altOn = altMode && cfg.altKey && g.rows.length && cfg.altKey(g.rows[0]) !== null, prevKey = null, blk = -1, prevSep = null;
            g.rows.forEach(function (r, i) {
                var it = { t: 'row', r: r, alt: i % 2 === 1 };
                if (cfg.sepKey) { var sk = cfg.sepKey(r); if (i > 0 && sk !== prevSep) it.sep = true; prevSep = sk; }
                if (altOn) { var ak = cfg.altKey(r); if (ak !== prevKey || blk < 0) { blk++; prevKey = ak; } it.c = blk % 2; }
                if (nq > 0 && r.rank !== undefined) {
                    if (r.rank <= nq) it.q = true;
                    else if (i > 0 && g.rows[i - 1].rank <= nq) it.cut = true;
                }
                items.push(it);
            });
            return items;
        }
        /** Crée l'élément d'en-tête d'un groupe. */
        function head(g) { return { t: 'head', name: g.name }; }

        /** Découpe les groupes en pages selon le nombre de lignes par colonne et le mode de regroupement. */
        function buildPages() {
            var out = [];
            var cap = perPage * cols;
            var multi = groups.length > 1;
            if (!multi || !pack) {
                groups.forEach(function (g) {
                    var items = markGroup(g);
                    /* titre personnalisé : le nom de la catégorie n'apparaît plus dans le titre, il est repris en en-tête de liste */
                    var hd = (o.title && g.name) ? [head(g)] : [];
                    if (ovScroll) { out.push({ title: g.name, items: hd.concat(items), part: 1, parts: 1, scrolls: items.length + hd.length > cap }); return; }
                    if (items.length && items[0].c !== undefined) {
                        altChunks(items).forEach(function (ch, pi, arr) { out.push({ title: g.name, items: hd.concat(ch), part: pi + 1, parts: arr.length }); });
                        return;
                    }
                    for (var i = 0; i < items.length; i += cap) {
                        out.push({ title: g.name, items: hd.concat(items.slice(i, i + cap)), part: i / cap + 1, parts: Math.ceil(items.length / cap) });
                    }
                });
                return out;
            }
            if (altMode) return packAlternate();
            var cur = { title: null, items: [] };
            groups.forEach(function (g) {
                var items = markGroup(g);
                var need = items.length + 1;
                if (ovScroll && need > cap) {
                    if (cur.items.length) { out.push(cur); cur = { title: null, items: [] }; }
                    out.push({ title: g.name, items: items, part: 1, parts: 1, scrolls: true });
                    return;
                }
                if (cur.items.length && cur.items.length + need > cap) { out.push(cur); cur = { title: null, items: [] }; }
                if (need <= cap) { cur.items.push(head(g)); cur.items = cur.items.concat(items); return; }
                for (var i = 0; i < items.length; i += cap - 1) {
                    if (cur.items.length) { out.push(cur); cur = { title: null, items: [] }; }
                    cur.items.push(head(g)); cur.items = cur.items.concat(items.slice(i, i + cap - 1));
                }
            });
            if (cur.items.length) out.push(cur);
            return out;
        }

        /** Découpe en pages des lignes déjà réparties par blocs (une cible, etc.) alternant entre les colonnes : un bloc n'est jamais coupé et chaque colonne reçoit au plus « par page » lignes. */
        function altChunks(items) {
            var pages = [], cur = [], n = [0, 0], nx = 0, i = 0;
            while (i < items.length) {
                var c0 = items[i].c, j = i;
                while (j < items.length && items[j].c === c0) j++;
                var blk = items.slice(i, j); i = j;
                if (n[nx] + blk.length > perPage && cur.length) { pages.push(cur); cur = []; n = [0, 0]; nx = 0; }
                blk.forEach(function (it) { it.c = nx; });
                cur = cur.concat(blk); n[nx] += blk.length; nx = 1 - nx;
            }
            if (cur.length) pages.push(cur);
            return pages;
        }

        /** Deux colonnes, plusieurs groupes : les groupes (catégories, cibles…) alternent entre les colonnes (1er à gauche, 2e à droite, 3e à gauche…) ; chaque colonne reçoit au plus « par page » lignes. */
        function packAlternate() {
            var out = [], cur = { title: null, items: [] }, n = [0, 0], nx = 0, cap = perPage * 2;
            function flush() { if (cur.items.length) out.push(cur); cur = { title: null, items: [] }; n = [0, 0]; nx = 0; }
            function place(block) {
                if (n[nx] + block.length > perPage) flush();
                block.forEach(function (it) { it.c = nx; });
                cur.items = cur.items.concat(block);
                n[nx] += block.length; nx = 1 - nx;
            }
            groups.forEach(function (g) {
                var items = markGroup(g);
                if (ovScroll && items.length + 1 > cap) { flush(); out.push({ title: g.name, items: items, part: 1, parts: 1, scrolls: true }); return; }
                for (var i = 0; i < items.length; i += perPage - 1) place([head(g)].concat(items.slice(i, i + perPage - 1)));
            });
            flush();
            return out;
        }

        /** Renvoie tous les éléments (en-têtes et lignes) à la suite, pour le défilement continu. */
        function allItems() {
            var items = [], multi = groups.length > 1;
            groups.forEach(function (g, gi) {
                var blk = markGroup(g);
                if ((multi || o.title) && g.name) blk.unshift(head(g));
                if (multi && altMode) blk.forEach(function (it) { it.c = gi % 2; });
                items = items.concat(blk);
            });
            return items;
        }

        /* navigateur sans grille CSS : les largeurs de colonnes (px ou fr) deviennent des largeurs de boîtes flex */
        var curTokens = null;
        function flexCells(row) {
            if (!VD.noGrid || !curTokens) return;
            for (var i = 0; i < row.children.length && i < curTokens.length; i++) {
                var t = curTokens[i], st = row.children[i].style, m;
                if ((m = /^([\d.]+)px$/.exec(t))) { st.flex = '0 0 ' + m[1] + 'px'; st.width = m[1] + 'px'; }
                else if ((m = /([\d.]+)fr/.exec(t))) { st.flex = m[1] + ' 1 0px'; }
                else st.flex = '1 1 0px';
            }
        }

        /** Construit l'élément d'une ligne (ou d'un en-tête) avec les colonnes choisies, le logo du club et la pastille de tir. */
        function rowEl(it) {
            if (it.t === 'head') return VD.setLabel(VD.el('div', 'lw-ghead'), it.name);
            var cls = 'lw-row' + (it.alt ? ' lw-alt' : '') + (it.q ? ' lw-q' : '') + (it.cut ? ' lw-cut' : '') + (it.sep ? ' lw-sep' : '');
            var r = it.r;
            if (top3 && r.rank >= 1 && r.rank <= 3) cls += ' lw-r' + r.rank;
            var row = VD.el('div', cls);
            colKeys.forEach(function (key) {
                var d = defs[key];
                if (!d) return;
                d.cell(r).forEach(function (c) {
                    if (c.live) {
                        var lc = VD.el('div', (c.cls || '') + ' c-livecell');
                        lc.appendChild(VD.el('span', 'c-live'));
                        lc.appendChild(VD.el('span', 'c-txt', c.t));
                        row.appendChild(lc); return;
                    }
                    if (c.trend) {   /* rang suivi d'une flèche verte (il monte) ou rouge (il descend) */
                        var tc = VD.el('div', (c.cls || '') + ' c-trendcell');
                        tc.appendChild(VD.el('span', 'c-txt', c.t));
                        tc.appendChild(VD.trendIcon(c.trend > 0));
                        row.appendChild(tc); return;
                    }
                    if (c.lines) {   /* plusieurs lignes l'une sous l'autre dans la même cellule (ex. les deux archers d'un match) */
                        var mc = VD.el('div', c.cls || '');
                        c.lines.forEach(function (ln) { mc.appendChild(VD.el('div', 'c-name c-l', ln)); });
                        row.appendChild(mc); return;
                    }
                    if (!c.club || !showLogo) { row.appendChild(VD.el('div', c.cls || '', c.t)); return; }
                    var cell = VD.el('div', (c.cls || '') + ' c-clubcell');
                    var slot = VD.el('span', 'c-logo');
                    if (c.logo) {
                        var img = Object.assign(document.createElement('img'), { decoding: 'async' });
                        img.src = VD.logoUrl(c.logo);
                        img.onerror = function () { img.remove(); };
                        slot.appendChild(img);
                    }
                    cell.appendChild(slot);
                    cell.appendChild(VD.el('span', 'c-txt', c.t));
                    row.appendChild(cell);
                });
            });
            flexCells(row);
            if (curveOn && r.curve && r.curve.length > 1) { row.className += ' lw-hascurve'; row._cv = [r.curve, curveLo, curveHi]; }
            return row;
        }
        /** Renvoie la définition des colonnes de la grille CSS. */
        function gridCols(items, fs) {
            var w = [], cv = gridCols.cv || (gridCols.cv = document.createElement('canvas').getContext('2d')), fam = getComputedStyle(box).fontFamily;
            colKeys.forEach(function (key) {
                var df = defs[key];
                if (!df) return;
                df.w.forEach(function (wd, i) {
                    var m = /^(\d+)px$/.exec(wd), fr = /^minmax\(0,([\d.]+)fr\)$/.exec(wd);
                    if ((!m && !fr) || !items) { w.push(wd); return; }
                    /* mesure du texte le plus long de la colonne */
                    var need = 0, bold = false;
                    items.forEach(function (it) {
                        if (it.t !== 'row') return;
                        var c = df.cell(it.r)[i];
                        if (!c || c.t === undefined || c.t === null) return;
                        bold = /c-score|c-rank|c-name|c-two/.test(c.cls || '');
                        cv.font = (bold ? '800 ' : '400 ') + fs + 'px ' + fam;
                        var tw = cv.measureText(String(c.t)).width + 24;
                        if (c.club && showLogo) tw += fs * 2.1 + 14;
                        if (c.live) tw += fs;
                        if (c.trend) tw += fs * 1.1;   /* flèche de montée / descente après le rang */
                        need = Math.max(need, tw);
                    });
                    /* largeur fixe : élargie si besoin ; colonne souple : part proportionnelle à son texte */
                    if (m) w.push(Math.max(+m[1], Math.ceil(need)) + 'px');
                    else w.push('minmax(0,' + Math.max(1, Math.round(need)) + 'fr)');
                });
            });
            return w.join(' ');
        }
        /** Forme courte d'un nom « NOM Prénom » : « NOM P. » (null si le nom ne se décompose pas). */
        function shortName(t) {
            var parts = String(t).trim().split(/\s+/), i = 0;
            while (i < parts.length && parts[i] === parts[i].toUpperCase() && /[A-ZÀ-Ý]/.test(parts[i])) i++;
            if (i === 0 || i >= parts.length) return null;
            return parts.slice(0, i).join(' ') + ' ' + parts[i].charAt(0).toUpperCase() + '.';
        }
        /** Remplace par « NOM P. » les noms trop longs pour leur colonne (une fois la mise en page faite). */
        function fitNames(wrap) {
            var n = 0;
            (function run() {
                if (!wrap.isConnected) { if (n++ < 30) requestAnimationFrame(run); return; }
                /* une passe de lecture (un seul calcul de mise en page), puis une passe d'écriture : pas d'aller-retour lecture/écriture par cellule */
                var cut = [];
                Array.prototype.forEach.call(wrap.querySelectorAll('.c-name'), function (cell) {
                    var tx = cell.querySelector('.c-txt') || cell;
                    if (tx.scrollWidth > tx.clientWidth + 1) cut.push(tx);
                });
                cut.forEach(function (tx) { var s = shortName(tx.textContent); if (s) tx.textContent = s; });
                /* courbe de progression : elle démarre à la fin de la colonne du nom et va jusqu'au bout de la ligne (image de fond de la ligne) */
                var cv = [], accent = VD.cssVar('--accent') || '#f0b429';
                Array.prototype.forEach.call(wrap.querySelectorAll('.lw-hascurve'), function (row) {
                    var nm = row.querySelector('.c-name'), left = nm ? nm.offsetLeft + nm.offsetWidth : 0;
                    cv.push([row, left, row.clientWidth - left, row.clientHeight]);
                });
                /* flèches de classement : en défilement, seules celles qui sont visibles sont animées (des dizaines d'animations en continu feraient ramer) */
                var trs = wrap.querySelectorAll('.c-trend');
                if (trs.length) {
                    if (scroll && 'IntersectionObserver' in window) {
                        trendIO = trendIO || new IntersectionObserver(function (es) { es.forEach(function (e) { e.target.classList.toggle('c-anim', e.isIntersecting); }); });
                        Array.prototype.forEach.call(trs, function (t) { trendIO.observe(t); });
                    } else Array.prototype.forEach.call(trs, function (t) { t.classList.add('c-anim'); });
                }
                cv.forEach(function (c) {
                    var row = c[0], d = row._cv, st = row.style;
                    if (!d || c[2] < 10) return;
                    st.backgroundImage = VD.curveImage(d[0], d[1], d[2], c[2], c[3], accent);
                    st.backgroundRepeat = 'no-repeat';
                    st.backgroundPosition = c[1] + 'px 0';
                    st.backgroundSize = c[2] + 'px ' + c[3] + 'px';
                });
            })();
        }
        /** Répartit les éléments sur une ou deux colonnes. */
        function splitCols(items, balanced) {
            if (cols === 1) return [items];
            if (items.some(function (it) { return it.c !== undefined; })) return [items.filter(function (it) { return it.c !== 1; }), items.filter(function (it) { return it.c === 1; })];
            var per = (scroll || balanced) ? Math.ceil(items.length / 2) : perPage;
            var a = items.slice(0, per), b = items.slice(per);
            if (a.length && a[a.length - 1].t === 'head') b.unshift(a.pop());
            return [a, b];
        }
        /** Construit le bloc de lignes (une ou deux colonnes) à la hauteur de ligne donnée. */
        function stripsEl(items, rowH, balanced) {
            var wrap = VD.el('div', 'lw-cols lw-cols' + cols);
            var fsz = Math.round(rowH * 0.5 * (cols === 2 ? 0.88 : 1));
            var colsDef = gridCols(items, fsz);
            VD.setVar(wrap, '--cols', colsDef);
            wrap._tokens = colsDef.match(/minmax\([^)]*\)|\S+/g) || [];
            curTokens = wrap._tokens;
            VD.setVar(wrap, '--rowh', rowH + 'px');
            VD.setVar(wrap, '--rowfs', fsz + 'px');
            wrap._fs = fsz;
            splitCols(items, balanced).forEach(function (part) {
                var c = VD.el('div', 'lw-rows');
                part.forEach(function (it) { c.appendChild(rowEl(it)); });
                wrap.appendChild(c);
            });
            fitNames(wrap);
            return wrap;
        }
        /** Construit la ligne d'en-têtes de colonnes, sur la même grille que les lignes du bloc donné. */
        function colHeadEl(strips, items) {
            var wrap = VD.el('div', 'lw-cols lw-cols' + cols + ' lw-colheads');
            var fs = strips._fs || 30;
            VD.setVar(wrap, '--cols', VD.getVar(strips, '--cols'));
            curTokens = strips._tokens || null;
            VD.setVar(wrap, '--rowh', HEAD_COL_H + 'px');
            VD.setVar(wrap, '--rowfs', Math.max(16, Math.round(fs * 0.55)) + 'px');
            var sample = null;
            for (var s = 0; s < items.length; s++) if (items[s].t === 'row') { sample = items[s].r; break; }
            for (var ci = 0; ci < cols; ci++) {
                var rowsEl = VD.el('div', 'lw-rows'), row = VD.el('div', 'lw-row lw-colhead');
                colKeys.forEach(function (key) {
                    var d = defs[key];
                    if (!d) return;
                    var cells = sample ? d.cell(sample) : [];
                    d.w.forEach(function (wd, i) {
                        var cell = VD.el('div', d.hr ? 'c-hr' : (d.hc ? 'c-hc' : ''), (d.h && d.h[i]) || '');
                        if (cells[i] && cells[i].club && showLogo) cell.style.paddingLeft = Math.round(fs * 2.1 + 14) + 'px';
                        row.appendChild(cell);
                    });
                });
                flexCells(row);
                rowsEl.appendChild(row);
                wrap.appendChild(rowsEl);
            }
            return wrap;
        }
        /** Construit l'en-tête de page : titre et sous-titre. */
        function headEl(title, sub) {
            var h = VD.el('div', 'lw-head');
            var t = VD.setLabel(VD.el('h1', 'lw-title'), title);
            h.appendChild(t);
            if (sub) h.appendChild(VD.el('div', 'lw-sub', sub));
            VD.fitTitle(t);
            return h;
        }

        /** Arrête l'animation de défilement. */
        function stopScroll() { if (raf) cancelAnimationFrame(raf); raf = null; }

        /** Affiche la page courante, avec ou sans animation d'entrée. */
        function drawPage(animate) {
            if (!pages.length) { box.innerHTML = ''; box.appendChild(VD.el('div', 'lw-empty', cfg.emptyText || 'Aucune donnée')); return; }
            if (idx >= pages.length) idx = 0;
            var p = pages[idx];
            var inner = VD.el('div', 'lw-inner');
            inner.appendChild(headEl(o.title || p.title || cfg.defaultTitle, cfg.subtitle(p)));
            var hh = showHead ? HEAD_COL_H + 6 : 0;
            var rowH = Math.max(24, Math.min(90, Math.floor((AREA_H - hh - 6 * (perPage - 1)) / perPage)));
            var pageMs = Math.max(2, +o.page_seconds || 8) * 1000;
            var move = null;
            if (p.scrolls) {
                var view = VD.el('div', 'lw-view');
                var swrap = VD.el('div', 'lw-scrollwrap');
                var strips = stripsEl(p.items, rowH, true);
                swrap.appendChild(strips);
                view.appendChild(swrap);
                if (showHead) { var ph = colHeadEl(strips, p.items); ph.classList.add('lw-colheads-abs'); inner.appendChild(ph); view.style.top = (144 + hh) + 'px'; }
                inner.appendChild(view);
                move = { view: view, wrap: swrap, strips: strips };
            } else {
                var st = stripsEl(p.items, rowH);
                if (showHead) inner.appendChild(colHeadEl(st, p.items));
                inner.appendChild(st);
            }
            VD.swapPage(box, inner, o, animate);
            if (move) pageMs = Math.max(pageMs, startPageScroll(move, pageMs));
            schedulePage(pageMs, !!move);
        }

        /** Délai (ms) avant le départ du défilement, pour laisser lire les premières lignes (2 s par défaut). */
        function scrollDelay() { var v = parseFloat(o.scroll_delay); return Math.max(0, isNaN(v) ? 2 : v) * 1000; }

        /** Fait défiler le contenu d'une page trop longue (pause, défilement jusqu'à la fin, pause) ; renvoie la durée totale en ms. */
        function startPageScroll(m, minMs) {
            stopScroll();
            var dist = m.strips.offsetHeight - m.view.clientHeight;
            if (dist <= 2) return 0;
            var speed = Math.max(5, +o.scroll_speed || 50), pause = 2000, delay = scrollDelay();
            var total = delay + pause + dist / speed * 1000;
            var t0 = performance.now(), lastPaint = 0;
            /** Image d'animation : position selon le temps écoulé. */
            function frame(t) {
                if (dead) return;
                if (VD.lite && t - lastPaint < 33) { raf = requestAnimationFrame(frame); return; }
                lastPaint = t;
                var y = Math.max(0, Math.min(dist, (t - t0 - delay) / 1000 * speed));
                m.wrap.style.transform = 'translate3d(0,' + (-y) + 'px,0)';
                if (t - t0 < total) raf = requestAnimationFrame(frame);
            }
            raf = requestAnimationFrame(frame);
            return total;
        }

        /** Programme le passage à la page suivante (ou le rejeu de la page seule si elle défile). */
        function schedulePage(ms, replay) {
            clearTimeout(pageTimer);
            /* nouvelle donnée : la page est redessinée mais garde son échéance, sinon des données qui changent sans cesse empêcheraient de tourner les pages */
            if (keepDue && !replay && pageDue > Date.now()) ms = Math.max(300, pageDue - Date.now());
            keepDue = false;
            pageDue = Date.now() + ms;
            if (pages.length > 1) pageTimer = setTimeout(function () { idx = (idx + 1) % pages.length; drawPage(true); }, ms);
            else if (replay) pageTimer = setTimeout(function () { drawPage(false); }, ms);
        }

        /** Affiche la liste complète et la fait défiler en continu. */
        function drawScroll() {
            stopScroll();
            box.innerHTML = '';
            var items = allItems();
            if (!items.length) { box.appendChild(VD.el('div', 'lw-empty', cfg.emptyText || 'Aucune donnée')); noScroll(); return; }
            box.appendChild(headEl(o.title || (groups.length === 1 && groups[0].name) || cfg.defaultTitle, cfg.subtitle({ part: 1, parts: 1, scroll: true })));
            var view = VD.el('div', 'lw-view');
            var wrap = VD.el('div', 'lw-scrollwrap');
            var rowH = Math.max(28, Math.min(110, +o.row_height || 64));
            var strips = stripsEl(items, rowH);
            wrap.appendChild(strips);
            view.appendChild(wrap);
            var hd = null, hh = showHead ? HEAD_COL_H + 6 : 0;
            if (showHead) { hd = colHeadEl(strips, items); hd.classList.add('lw-colheads-abs'); box.appendChild(hd); view.style.top = (144 + hh) + 'px'; }
            box.appendChild(view);
            var h = strips.offsetHeight, vh = view.clientHeight;
            if (h <= vh + 2) { noScroll(); return; }
            var cbands = null;
            if (groups.length > 1 && groups.every(function (g) { return g.name; })) {
                var its = [], gOf = [];
                groups.forEach(function (g, gi) { var m = [head(g)].concat(markGroup(g)); if (altMode) m.forEach(function (it) { it.c = gi % 2; }); m.forEach(function (it) { it.gn = g.name; }); its = its.concat(m); });
                /* ordre des colonnes (gauche puis droite), comme à l'affichage */
                (altMode ? its.filter(function (it) { return it.c !== 1; }).concat(its.filter(function (it) { return it.c === 1; })) : its).forEach(function (it) { gOf.push(it.gn); });
                wrap.removeChild(strips);
                strips = stripsEl(its, rowH);
                wrap.appendChild(strips);
                view.style.top = (144 + rowH + hh) + 'px';
                if (hd) hd.style.top = (144 + rowH) + 'px';
                h = strips.offsetHeight; vh = view.clientHeight;
                var wr = wrap.getBoundingClientRect(), sc = wr.height / (wrap.offsetHeight || 1) || 1;
                cbands = [];
                var k0 = 0;
                Array.prototype.forEach.call(strips.querySelectorAll('.lw-rows'), function (colEl, ci) {
                    var band = VD.el('div', 'lw-ghead lw-sticky');
                    VD.setVar(band, '--rowh', rowH + 'px');
                    VD.setVar(band, '--rowfs', Math.round(rowH * 0.5 * (cols === 2 ? 0.88 : 1)) + 'px');
                    var cr = colEl.getBoundingClientRect(), vr = view.getBoundingClientRect();
                    band.style.left = ((cr.left - vr.left) / sc) + 'px';
                    band.style.width = (cr.width / sc) + 'px';
                    band.style.right = 'auto';
                    band.style.visibility = 'hidden';
                    var bounds = [], last = null;
                    Array.prototype.forEach.call(colEl.children, function (ch, ri) {
                        var name = gOf[k0++];
                        if (name !== last) {
                            var cr2 = ch.getBoundingClientRect();
                            var isHead = ch.classList.contains('lw-ghead');
                            bounds.push({ name: name, pos: ri === 0 && !isHead ? 0 : (cr2.top - wr.top + (isHead ? cr2.height : 0)) / sc });
                            last = name;
                        }
                    });
                    box.insertBefore(band, view);
                    cbands.push({ el: band, bounds: bounds, shown: '' });
                });
                if (h <= vh + 2) { noScroll(); return; }
            }
            /* pas de bouclage : en bas de la liste on marque une pause, puis on rafraîchit les données (ou on passe au pas suivant) et on repart du haut */
            var end = h - vh, speed = Math.max(5, +o.scroll_speed || 50), last = performance.now(), holdMs = scrollDelay(), holdUntil = last + holdMs, endMs = 2500, lastPaint = 0;
            if (cbands) cbands.forEach(function (cb) { cb.all = cb.bounds; });
            /** Image d'animation du défilement : avance la position selon le temps écoulé. */
            function frame(t) {
                if (dead) return;
                if (t < holdUntil) { last = t; raf = requestAnimationFrame(frame); return; }
                if (VD.lite && t - lastPaint < 33 && scrollY < end) { raf = requestAnimationFrame(frame); return; }
                lastPaint = t;
                if (scrollY >= end) {
                    /* fin de liste atteinte et pause écoulée */
                    /* pas réglé « fin de défilement » : on passe au pas suivant et la liste reste en bas pendant la transition */
                    if (ctx && ctx.untilEnd && ctx.finish) { finish(0); return; }
                    scrollY = 0; last = t; holdUntil = t + holdMs;
                    wrap.style.transform = 'translate3d(0,0,0)';
                    if (cbands) cbands.forEach(function (cb) { cb.shown = ''; VD.setLabel(cb.el, ''); cb.el.style.visibility = 'hidden'; });
                    load(false, true);
                    raf = requestAnimationFrame(frame);
                    return;
                }
                scrollY = Math.min(end, scrollY + speed * (t - last) / 1000); last = t;
                if (scrollY >= end) holdUntil = t + endMs;
                wrap.style.transform = 'translate3d(0,' + (-scrollY) + 'px,0)';
                if (cbands) cbands.forEach(function (cb) {
                    var cur = '';
                    for (var bi = 0; bi < cb.all.length; bi++) if (cb.all[bi].pos <= scrollY + 1) cur = cb.all[bi].name;
                    if (cur !== cb.shown) { cb.shown = cur; VD.setLabel(cb.el, cur); cb.el.style.visibility = cur ? '' : 'hidden'; }
                });
                raf = requestAnimationFrame(frame);
            }
            raf = requestAnimationFrame(frame);
        }

        /** Affiche les données selon le mode choisi (défilement ou page par page). */
        function draw(animate) { if (scroll) drawScroll(); else drawPage(animate); }

        /** Charge les données depuis l'API (force : fin de la liste en défilement continu, on applique les nouvelles données), redessine si elles ont changé et programme le prochain rafraîchissement. */
        function load(first, force) {
            VD.data(cfg.params(o)).then(function (d) {
                if (dead) return;
                if (d.status !== 'ok') { box.innerHTML = ''; box.appendChild(VD.el('div', 'lw-empty', d.message || 'Erreur de données')); return; }
                var js = JSON.stringify(d);
                if (!first && js === lastJson) return;
                /* défilement continu en cours : les nouvelles données attendent la fin de la liste (pas de saut en cours de route) */
                if (!first && !force && scroll && raf) return;
                lastJson = js;
                data = d;
                defs = cfg.defs(d, k);
                if (curveOn) {   /* échelle commune à toutes les lignes pour que les courbes soient comparables */
                    var mn = Infinity, mx = 0;
                    cfg.groups(d).forEach(function (g) { g.rows.forEach(function (r) { (r.curve || []).forEach(function (v) { if (v < mn) mn = v; if (v > mx) mx = v; }); }); });
                    curveHi = Math.max(mx, 1); curveLo = isFinite(mn) ? Math.max(0, Math.floor(mn * 0.9)) : 0;
                    if (curveLo >= curveHi) curveLo = 0;
                }
                groups = cfg.groups(d).map(function (g) { return (g.finals && o.show_finals !== '0' && o.show_finals !== false) ? Object.assign({}, g, { name: g.name + '\uE000' }) : g; });
                if (!scroll) pages = buildPages();
                keepDue = !first;
                draw(first);
            }).catch(function () {});
        }

        load(true);
        timers.push(setInterval(function () { load(false); }, Math.max(cfg.minRefresh || 5, +o.refresh || 20) * 1000));
        /** Libère les minuteries et l'animation quand le widget est retiré de l'écran. */
        el._destroy = function () { dead = true; timers.forEach(clearInterval); clearTimeout(pageTimer); stopScroll(); if (trendIO) { trendIO.disconnect(); trendIO = null; } };
    };

    /** Convertit une taille de référence en pixels selon le facteur d'échelle. */
    VD.px = function (n, k) { return Math.round(n * k) + 'px'; };
})(window.VD);
