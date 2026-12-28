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
        var cols = (+o.cols === 2) ? 2 : 1;
        var scroll = o.mode === 'scroll';
        var perPage = Math.max(1, +o.per_page || 10);
        var pack = o.group_mode === 'pack';
        var ovScroll = !scroll && o.overflow === 'scroll';
        var colKeys = (Array.isArray(o.columns) && o.columns.length) ? o.columns : cfg.defaultColumns;
        var top3 = o.top3 !== '0' && o.top3 !== false;
        var showLogo = o.show_logo !== '0' && o.show_logo !== false;
        var k = cols === 2 ? 0.75 : 1;

        var ctx = cfg.ctx, finished = false;
        var box = VD.el('div', 'lw');
        el.appendChild(box);
        var data = null, defs = null, groups = [], pages = [], idx = 0;
        var timers = [], raf = null, dead = false, scrollY = 0, pageTimer = null, lastJson = '';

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
            g.rows.forEach(function (r, i) {
                var it = { t: 'row', r: r, alt: i % 2 === 1 };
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
                    if (ovScroll) { out.push({ title: g.name, items: items, part: 1, parts: 1, scrolls: items.length > cap }); return; }
                    for (var i = 0; i < items.length; i += cap) {
                        out.push({ title: g.name, items: items.slice(i, i + cap), part: i / cap + 1, parts: Math.ceil(items.length / cap) });
                    }
                });
                return out;
            }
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

        /** Renvoie tous les éléments (en-têtes et lignes) à la suite, pour le défilement continu. */
        function allItems() {
            var items = [], multi = groups.length > 1;
            groups.forEach(function (g) {
                if (multi && g.name) items.push(head(g));
                items = items.concat(markGroup(g));
            });
            return items;
        }

        /** Construit l'élément d'une ligne (ou d'un en-tête) avec les colonnes choisies, le logo du club et la pastille de tir. */
        function rowEl(it) {
            if (it.t === 'head') return VD.el('div', 'lw-ghead', it.name);
            var cls = 'lw-row' + (it.alt ? ' lw-alt' : '') + (it.q ? ' lw-q' : '') + (it.cut ? ' lw-cut' : '');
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
                    if (!c.club || !showLogo) { row.appendChild(VD.el('div', c.cls || '', c.t)); return; }
                    var cell = VD.el('div', (c.cls || '') + ' c-clubcell');
                    var slot = VD.el('span', 'c-logo');
                    if (c.logo) {
                        var img = document.createElement('img');
                        img.src = VD.logoUrl(c.logo);
                        img.onerror = function () { img.remove(); };
                        slot.appendChild(img);
                    }
                    cell.appendChild(slot);
                    cell.appendChild(VD.el('span', 'c-txt', c.t));
                    row.appendChild(cell);
                });
            });
            return row;
        }
        /** Renvoie la définition des colonnes de la grille CSS. */
        function gridCols() {
            var w = [];
            colKeys.forEach(function (key) { if (defs[key]) w = w.concat(defs[key].w); });
            return w.join(' ');
        }
        /** Répartit les éléments sur une ou deux colonnes. */
        function splitCols(items, balanced) {
            if (cols === 1) return [items];
            var per = (scroll || balanced) ? Math.ceil(items.length / 2) : perPage;
            var a = items.slice(0, per), b = items.slice(per);
            if (a.length && a[a.length - 1].t === 'head') b.unshift(a.pop());
            return [a, b];
        }
        /** Construit le bloc de lignes (une ou deux colonnes) à la hauteur de ligne donnée. */
        function stripsEl(items, rowH, balanced) {
            var wrap = VD.el('div', 'lw-cols lw-cols' + cols);
            wrap.style.setProperty('--cols', gridCols());
            wrap.style.setProperty('--rowh', rowH + 'px');
            wrap.style.setProperty('--rowfs', Math.round(rowH * 0.5 * (cols === 2 ? 0.88 : 1)) + 'px');
            splitCols(items, balanced).forEach(function (part) {
                var c = VD.el('div', 'lw-rows');
                part.forEach(function (it) { c.appendChild(rowEl(it)); });
                wrap.appendChild(c);
            });
            return wrap;
        }
        /** Construit l'en-tête de page : titre et sous-titre. */
        function headEl(title, sub) {
            var h = VD.el('div', 'lw-head');
            var t = VD.el('h1', 'lw-title', title);
            var len = String(title).length;
            if (len > 24) t.style.fontSize = Math.max(44, Math.floor(92 * 24 / len)) + 'px';
            h.appendChild(t);
            if (sub) h.appendChild(VD.el('div', 'lw-sub', sub));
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
            var rowH = Math.max(24, Math.min(90, Math.floor((AREA_H - 6 * (perPage - 1)) / perPage)));
            var pageMs = Math.max(2, +o.page_seconds || 8) * 1000;
            var move = null;
            if (p.scrolls) {
                var view = VD.el('div', 'lw-view');
                var swrap = VD.el('div', 'lw-scrollwrap');
                var strips = stripsEl(p.items, rowH, true);
                swrap.appendChild(strips);
                view.appendChild(swrap);
                inner.appendChild(view);
                move = { view: view, wrap: swrap, strips: strips };
            } else inner.appendChild(stripsEl(p.items, rowH));
            VD.swapPage(box, inner, o, animate);
            if (move) pageMs = Math.max(pageMs, startPageScroll(move, pageMs));
            schedulePage(pageMs, !!move);
        }

        /** Fait défiler le contenu d'une page trop longue (pause, défilement jusqu'à la fin, pause) ; renvoie la durée totale en ms. */
        function startPageScroll(m, minMs) {
            stopScroll();
            var dist = m.strips.offsetHeight - m.view.clientHeight;
            if (dist <= 2) return 0;
            var speed = Math.max(5, +o.scroll_speed || 50), pause = 2000;
            var total = pause * 2 + dist / speed * 1000;
            var t0 = performance.now();
            /** Image d'animation : position selon le temps écoulé. */
            function frame(t) {
                if (dead) return;
                var y = Math.max(0, Math.min(dist, (t - t0 - pause) / 1000 * speed));
                m.wrap.style.transform = 'translateY(' + (-y) + 'px)';
                if (t - t0 < total) raf = requestAnimationFrame(frame);
            }
            raf = requestAnimationFrame(frame);
            return total;
        }

        /** Programme le passage à la page suivante (ou le rejeu de la page seule si elle défile). */
        function schedulePage(ms, replay) {
            clearTimeout(pageTimer);
            if (pages.length > 1) pageTimer = setTimeout(function () { idx = (idx + 1) % pages.length; drawPage(true); }, ms);
            else if (replay) pageTimer = setTimeout(function () { drawPage(false); }, ms);
        }

        /** Affiche la liste complète et la fait défiler en continu. */
        function drawScroll() {
            stopScroll();
            box.innerHTML = '';
            var items = allItems();
            if (!items.length) { box.appendChild(VD.el('div', 'lw-empty', cfg.emptyText || 'Aucune donnée')); noScroll(); return; }
            box.appendChild(headEl(o.title || cfg.defaultTitle, cfg.subtitle({ part: 1, parts: 1, scroll: true })));
            var view = VD.el('div', 'lw-view');
            var wrap = VD.el('div', 'lw-scrollwrap');
            var rowH = Math.max(28, Math.min(110, +o.row_height || 64));
            var strips = stripsEl(items, rowH);
            wrap.appendChild(strips);
            view.appendChild(wrap);
            box.appendChild(view);
            var h = strips.offsetHeight, vh = view.clientHeight;
            if (h <= vh + 2) { noScroll(); return; }
            var cbands = null;
            if (groups.length > 1 && groups.every(function (g) { return g.name; })) {
                var its = [], gOf = [];
                groups.forEach(function (g) { var m = [head(g)].concat(markGroup(g)); m.forEach(function () { gOf.push(g.name); }); its = its.concat(m); });
                wrap.removeChild(strips);
                strips = stripsEl(its, rowH);
                wrap.appendChild(strips);
                view.style.top = (144 + rowH) + 'px';
                h = strips.offsetHeight; vh = view.clientHeight;
                var wr = wrap.getBoundingClientRect(), sc = wr.height / (wrap.offsetHeight || 1) || 1;
                cbands = [];
                var k0 = 0;
                Array.prototype.forEach.call(strips.querySelectorAll('.lw-rows'), function (colEl, ci) {
                    var band = VD.el('div', 'lw-ghead lw-sticky');
                    band.style.setProperty('--rowh', rowH + 'px');
                    band.style.setProperty('--rowfs', Math.round(rowH * 0.5 * (cols === 2 ? 0.88 : 1)) + 'px');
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
            var gap = 80;
            var clone = strips.cloneNode(true);
            clone.style.marginTop = gap + 'px';
            wrap.appendChild(clone);
            var loopLen = h + gap, speed = Math.max(5, +o.scroll_speed || 50), last = performance.now();
            if (cbands) cbands.forEach(function (cb) { cb.all = cb.bounds.concat(cb.bounds.map(function (b) { return { name: b.name, pos: b.pos + loopLen }; })); });
            /** Image d'animation du défilement : avance la position selon le temps écoulé. */
            function frame(t) {
                if (dead) return;
                scrollY += speed * (t - last) / 1000; last = t;
                if (scrollY >= loopLen) { scrollY -= loopLen; finish(0); }
                wrap.style.transform = 'translateY(' + (-scrollY) + 'px)';
                if (cbands) cbands.forEach(function (cb) {
                    var cur = '';
                    for (var bi = 0; bi < cb.all.length; bi++) if (cb.all[bi].pos <= scrollY + 1) cur = cb.all[bi].name;
                    if (cur !== cb.shown) { cb.shown = cur; cb.el.textContent = cur; cb.el.style.visibility = cur ? '' : 'hidden'; }
                });
                raf = requestAnimationFrame(frame);
            }
            raf = requestAnimationFrame(frame);
        }

        /** Affiche les données selon le mode choisi (défilement ou page par page). */
        function draw(animate) { if (scroll) drawScroll(); else drawPage(animate); }

        /** Charge les données depuis l'API, redessine si elles ont changé et programme le prochain rafraîchissement. */
        function load(first) {
            VD.data(cfg.params(o)).then(function (d) {
                if (dead) return;
                if (d.status !== 'ok') { box.innerHTML = ''; box.appendChild(VD.el('div', 'lw-empty', d.message || 'Erreur de données')); return; }
                var js = JSON.stringify(d);
                if (!first && js === lastJson) return;
                lastJson = js;
                data = d;
                defs = cfg.defs(d, k);
                groups = cfg.groups(d);
                if (!scroll) pages = buildPages();
                draw(first);
            }).catch(function () {});
        }

        load(true);
        timers.push(setInterval(function () { load(false); }, Math.max(5, +o.refresh || 20) * 1000));
        /** Libère les minuteries et l'animation quand le widget est retiré de l'écran. */
        el._destroy = function () { dead = true; timers.forEach(clearInterval); clearTimeout(pageTimer); stopScroll(); };
    };

    /** Convertit une taille de référence en pixels selon le facteur d'échelle. */
    VD.px = function (n, k) { return Math.round(n * k) + 'px'; };
})(window.VD);
