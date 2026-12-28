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
        var colKeys = (Array.isArray(o.columns) && o.columns.length) ? o.columns : cfg.defaultColumns;
        var top3 = o.top3 !== '0' && o.top3 !== false;
        var showLogo = o.show_logo !== '0' && o.show_logo !== false;
        var k = cols === 2 ? 0.75 : 1;

        var box = VD.el('div', 'lw');
        el.appendChild(box);
        var data = null, defs = null, groups = [], pages = [], idx = 0;
        var timers = [], raf = null, dead = false, scrollY = 0;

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
        function splitCols(items) {
            if (cols === 1) return [items];
            var per = scroll ? Math.ceil(items.length / 2) : perPage;
            var a = items.slice(0, per), b = items.slice(per);
            if (a.length && a[a.length - 1].t === 'head') b.unshift(a.pop());
            return [a, b];
        }
        /** Construit le bloc de lignes (une ou deux colonnes) à la hauteur de ligne donnée. */
        function stripsEl(items, rowH) {
            var wrap = VD.el('div', 'lw-cols lw-cols' + cols);
            wrap.style.setProperty('--cols', gridCols());
            wrap.style.setProperty('--rowh', rowH + 'px');
            wrap.style.setProperty('--rowfs', Math.round(rowH * 0.5 * (cols === 2 ? 0.88 : 1)) + 'px');
            splitCols(items).forEach(function (part) {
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
            inner.appendChild(stripsEl(p.items, rowH));
            VD.swapPage(box, inner, o, animate);
        }

        /** Affiche la liste complète et la fait défiler en continu. */
        function drawScroll() {
            stopScroll();
            box.innerHTML = '';
            var items = allItems();
            if (!items.length) { box.appendChild(VD.el('div', 'lw-empty', cfg.emptyText || 'Aucune donnée')); return; }
            box.appendChild(headEl(o.title || cfg.defaultTitle, cfg.subtitle({ part: 1, parts: 1, scroll: true })));
            var view = VD.el('div', 'lw-view');
            var wrap = VD.el('div', 'lw-scrollwrap');
            var rowH = Math.max(28, Math.min(110, +o.row_height || 64));
            var strips = stripsEl(items, rowH);
            wrap.appendChild(strips);
            view.appendChild(wrap);
            box.appendChild(view);
            var h = strips.offsetHeight, vh = view.clientHeight;
            if (h <= vh + 2) return;
            var gap = 80;
            var clone = strips.cloneNode(true);
            clone.style.marginTop = gap + 'px';
            wrap.appendChild(clone);
            var loopLen = h + gap, speed = Math.max(5, +o.scroll_speed || 50), last = performance.now();
            /** Image d'animation du défilement : avance la position selon le temps écoulé. */
            function frame(t) {
                if (dead) return;
                scrollY += speed * (t - last) / 1000; last = t;
                if (scrollY >= loopLen) scrollY -= loopLen;
                wrap.style.transform = 'translateY(' + (-scrollY) + 'px)';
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
                data = d;
                defs = cfg.defs(d, k);
                groups = cfg.groups(d);
                if (!scroll) pages = buildPages();
                draw(first);
            }).catch(function () {});
        }

        load(true);
        if (!scroll) {
            timers.push(setInterval(function () { if (pages.length > 1) { idx = (idx + 1) % pages.length; drawPage(true); } }, Math.max(2, +o.page_seconds || 8) * 1000));
        }
        timers.push(setInterval(function () { load(false); }, Math.max(5, +o.refresh || 20) * 1000));
        /** Libère les minuteries et l'animation quand le widget est retiré de l'écran. */
        el._destroy = function () { dead = true; timers.forEach(clearInterval); stopScroll(); };
    };

    /** Convertit une taille de référence en pixels selon le facteur d'échelle. */
    VD.px = function (n, k) { return Math.round(n * k) + 'px'; };
})(window.VD);
