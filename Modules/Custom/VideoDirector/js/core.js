/** VideoDirector - Noyau partagé par la régie et les écrans : registre des widgets, thèmes, calcul du pas courant, cadre d'images Ianseo et accès aux données. */
(function (w) {
    var VD = w.VD = w.VD || {};
    /* variables CSS : API du navigateur par défaut (js/legacy.js la remplace dans le player en mode legacy) */
    VD.setVar = VD.setVar || function (el, n, v) { el.style.setProperty(n, v); };
    VD.getVar = VD.getVar || function (el, n) { return el.style.getPropertyValue(n); };
    VD.varsFlush = VD.varsFlush || function () {};
    VD.cssVar = VD.cssVar || function (n) { return (w.getComputedStyle(w.document.documentElement).getPropertyValue(n) || '').trim(); };
    VD.widgets = {};
    VD.overlays = {};

    /** Enregistre un widget de scène : identifiant et définition (champs d'options, rendu). */
    VD.register = function (id, def) { def.id = id; VD.widgets[id] = def; };
    /** Enregistre un type de calque affiché par-dessus la scène (bandeau, horloge...). */
    VD.registerOverlay = function (id, def) { def.id = id; VD.overlays[id] = def; };

    VD.transitions = [
        ['fade', 'Fondu'], ['slide-left', 'Glissement latéral'], ['slide-up', 'Glissement vertical'],
        ['slide-right', 'Glissement vers la droite'], ['slide-down', 'Glissement vers le bas'],
        ['zoom', 'Zoom avant'], ['zoom-out', 'Zoom arrière'], ['flip', 'Retournement'], ['rotate', 'Rotation'], ['blur', 'Flou'],
        ['curtain', 'Rideau horizontal'], ['curtain-down', 'Rideau vertical'], ['curtain-center', 'Rideau central'],
        ['cover-left', 'Recouvrement latéral'], ['cover-up', 'Recouvrement vertical'], ['none', 'Aucune']
    ];

    /** Champs d'options de la transition entre les pages d'un widget (mode page par page). */
    VD.pageFields = function (when) {
        return [
            { key: 'page_transition', label: 'Transition entre les pages', type: 'select', default: 'fade', options: VD.transitions, when: when },
            { key: 'page_transition_ms', label: 'Durée de la transition entre pages (ms)', type: 'number', default: 500, when: when }
        ];
    };

    /** Remplace le contenu d'un widget par une nouvelle page avec la transition choisie (options page_transition et page_transition_ms). */
    VD.swapPage = function (box, inner, o, animate) {
        var tr = VD.compat ? 'none' : (o.page_transition || 'fade');
        var ms = (o.page_transition_ms === undefined || o.page_transition_ms === '') ? 500 : Math.max(0, +o.page_transition_ms || 0);
        var olds = Array.prototype.slice.call(box.children);
        inner.classList.add('vd-pg');
        if (!animate || tr === 'none' || !ms) { box.innerHTML = ''; box.appendChild(inner); return; }
        VD.setVar(inner, '--tdur', ms + 'ms');
        inner.classList.add('vd-in-' + tr);
        box.classList.add('lw-swap');
        olds.forEach(function (c) { VD.setVar(c, '--tdur', ms + 'ms'); c.classList.add('vd-pg', 'vd-out-' + tr); });
        box.appendChild(inner);
        setTimeout(function () {
            olds.forEach(function (c) { c.remove(); });
            inner.classList.remove('vd-in-' + tr);
            if (box.children.length < 2) box.classList.remove('lw-swap');
        }, ms + 80);
    };

    VD.themeFields = [
        ['bg', 'Fond (couleur)', 'color'],
        ['bg_image', 'Fond (image, URL)', 'text'],
        ['logo', 'Logo (URL)', 'text'],
        ['logo_opacity', 'Opacité du logo de fond', 'range:0:1:0.01'],
        ['panel', 'Panneaux (couleur)', 'color'],
        ['panel_opacity', 'Panneaux (opacité)', 'range:0:1:0.01'],
        ['panel_text', 'Texte des panneaux', 'color'],
        ['text', 'Texte', 'color'],
        ['accent', 'Couleur d\'accent', 'color'],
        ['win', 'Texte du vainqueur', 'color'],
        ['cut', 'Limite de qualification (ligne et texte)', 'color'],
        ['lose_opacity', 'Opacité du perdant (finales)', 'range:0.1:1:0.05'],
        ['font', 'Police', 'text'],
        ['title_weight', 'Graisse des titres', 'range:100:900:100'],
        ['radius', 'Arrondi des panneaux (px)', 'range:0:60:1'],
        ['frame_tl_h', 'Image haut gauche : hauteur (px, 0 = masquée)', 'range:0:300:5'],
        ['frame_tr_h', 'Image haut droite : hauteur (px, 0 = masquée)', 'range:0:300:5'],
        ['frame_b_h', 'Bandeau du bas : hauteur (px, 0 = masqué)', 'range:0:300:5']
    ];

    /** Convertit une couleur #rgb ou #rrggbb en tableau [r, g, b]. */
    function hexToRgb(h) {
        h = String(h || '').replace('#', '');
        if (h.length === 3) h = h.replace(/(.)/g, '$1$1');
        var n = parseInt(h, 16);
        if (isNaN(n) || h.length !== 6) return [16, 86, 140];
        return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
    }
    /** Renvoie une couleur CSS rgba() à partir d'une couleur hexadécimale et d'une opacité. */
    VD.rgba = function (hex, a) { var c = hexToRgb(hex); return 'rgba(' + c[0] + ',' + c[1] + ',' + c[2] + ',' + a + ')'; };

    /** Applique les variables d'un thème (couleurs, police, images, hauteurs du cadre) en propriétés CSS sur un élément. */
    VD.applyTheme = function (el, vars) {
        vars = vars || {};
        VD.setVar(el, '--bg', vars.bg || '#0b1d33');
        VD.setVar(el, '--bg-image', vars.bg_image ? 'url("' + String(vars.bg_image).replace(/"/g, '') + '")' : 'none');
        VD.setVar(el, '--logo', vars.logo ? 'url("' + String(vars.logo).replace(/"/g, '') + '")' : 'none');
        VD.setVar(el, '--logo-opacity', vars.logo_opacity != null ? vars.logo_opacity : 0.12);
        VD.setVar(el, '--panel', VD.rgba(vars.panel || '#10568c', vars.panel_opacity != null ? vars.panel_opacity : 0.88));
        VD.setVar(el, '--panel-solid', vars.panel || '#10568c');
        VD.setVar(el, '--panel-text', vars.panel_text || '#fff');
        VD.setVar(el, '--text', vars.text || '#fff');
        VD.setVar(el, '--accent', vars.accent || '#f5b301');
        VD.setVar(el, '--win', vars.win || '#fff');
        VD.setVar(el, '--cut', vars.cut || '#ff5a4d');
        VD.setVar(el, '--lose-opacity', vars.lose_opacity != null && vars.lose_opacity !== '' ? vars.lose_opacity : 0.5);
        VD.setVar(el, '--font', vars.font || 'Arial, sans-serif');
        VD.setVar(el, '--title-weight', vars.title_weight || 300);
        VD.setVar(el, '--radius', (vars.radius || 0) + 'px');
        /** Lit une hauteur numérique bornée entre 0 et 300, avec une valeur par défaut. */
        function fh(v, d) { v = parseFloat(v); return isNaN(v) ? d : Math.max(0, Math.min(300, v)); }
        VD.setVar(el, '--fr-tl-h', fh(vars.frame_tl_h, 110));
        VD.setVar(el, '--fr-tr-h', fh(vars.frame_tr_h, 110));
        VD.setVar(el, '--fr-b-h', fh(vars.frame_b_h, 100));
        VD.varsFlush();
    };

    /** Renvoie les pas activés d'une scène (un pas désactivé n'est jamais joué). */
    VD.activeSteps = function (scene) { return ((scene && scene.steps) || []).filter(function (s) { return s.enabled !== false; }); };

    /** Durée effective d'un pas en secondes ; 0 = attente (manuelle, ou fin du défilement pour un pas réglé « fin de défilement » en mode défilement). */
    VD.stepDuration = function (s) {
        if (s.until_end && s.options && s.options.mode === 'scroll') return 0;
        return Math.max(0, +s.duration || 0);
    };

    /** Détermine le pas à afficher pour un écran (index, mode figé ou manuel) d'après la scène, l'état de l'écran et l'heure serveur. */
    VD.currentStep = function (scene, screen, nowMs) {
        var steps = VD.activeSteps(scene);
        var n = steps.length;
        if (!n) return -1;
        if (screen.hold !== null && screen.hold !== undefined) return Math.max(0, Math.min(n - 1, +screen.hold));
        var dur = steps.map(VD.stepDuration);
        var base = Math.max(0, Math.min(n - 1, +screen.base || 0));
        var loop = !!scene.loop, seq = [];
        for (var j = 0; j < n; j++) {
            var i = base + j;
            if (i >= n) { if (!loop) break; i -= n; }
            seq.push(i);
        }
        var manual = false, total = 0;
        seq.forEach(function (i) { if (dur[i] <= 0) manual = true; total += dur[i]; });
        var el = Math.max(0, (nowMs - (+screen.started_at)) / 1000);
        if (loop && !manual && total > 0) el = el % total;
        var acc = 0;
        for (var k = 0; k < seq.length; k++) {
            if (dur[seq[k]] <= 0) return seq[k];
            acc += dur[seq[k]];
            if (el < acc) return seq[k];
        }
        return seq[seq.length - 1];
    };

    /** Affiche les images Ianseo du cadre (haut gauche, haut droite, bandeau du bas) et réserve leur place dans la zone de contenu. */
    VD.applyFrame = function (stage, layers, frameEl, frame) {
        var f = frame || {};
        /** Lit une taille en pixels définie sur la scène, avec une valeur par défaut. */
        function sz(k, d) { var v = parseFloat(VD.getVar(stage, k)); return isNaN(v) ? d : v; }
        var H = { tl: sz('--fr-tl-h', 110), tr: sz('--fr-tr-h', 110), b: sz('--fr-b-h', 100) };
        var sig = JSON.stringify([!!f.tl, !!f.tr, !!f.b, H.tl, H.tr, H.b]);
        if (frameEl.__sig === sig) return;
        frameEl.__sig = sig;
        frameEl.innerHTML = '';
        var st = { tl: null, tr: null, b: null };
        /** Positionne les images du cadre et décale la zone de contenu en conséquence. */
        function layout() {
            var s = 1, l = 0, r = 0;
            /** Dimensionne une image dans une largeur et une hauteur maximales en conservant ses proportions ; renvoie [largeur, hauteur]. */
            function dim(img, maxW, maxH) {
                var ar = (img.naturalWidth || 1) / (img.naturalHeight || 1), w = maxW, h = w / ar;
                if (h > maxH) { h = maxH; w = h * ar; }
                img.style.width = Math.round(w) + 'px'; img.style.height = Math.round(h) + 'px';
                return [w, h];
            }
            var bot = 0, top = 0, hl = 0, hr = 0;
            if (st.b && st.b.naturalWidth) { var d = dim(st.b, 1740, H.b); bot = d[1] + 20; }
            if (st.tl && st.tl.naturalWidth) { var a = dim(st.tl, Math.max(H.tl * 2.4, 40), H.tl); l = a[0] + 54; hl = a[1]; }
            if (st.tr && st.tr.naturalWidth) { var c = dim(st.tr, Math.max(H.tr * 2.4, 40), H.tr); r = c[0] + 54; hr = c[1]; }
            var hm = Math.max(hl, hr);
            if (hm > 120) { top = 26 + hm - 130; l = 0; r = 0; }
            s = (1080 - bot - top) / 1080;
            layers.style.transformOrigin = 'top center';
            layers.style.transform = (s < 1 || top) ? 'translateY(' + Math.round(top) + 'px) scale(' + s.toFixed(4) + ')' : '';
            VD.setVar(stage, '--fr-l', Math.round(l / s) + 'px');
            VD.setVar(stage, '--fr-r', Math.round(r / s) + 'px');
            VD.varsFlush();
        }
        [['tl', 'L', 'vd-fr-tl'], ['tr', 'R', 'vd-fr-tr'], ['b', 'B', 'vd-fr-b']].forEach(function (p) {
            if (!f[p[0]] || H[p[0]] <= 0) return;
            var img = Object.assign(document.createElement('img'), { decoding: 'async' });
            img.className = 'vd-fr ' + p[2];
            img.onload = layout;
            img.onerror = function () { img.remove(); st[p[0]] = null; layout(); };
            img.src = (window.VD_BASE || '') + 'tourlogo.php?t=' + p[1] + '&_=' + Date.now();
            st[p[0]] = img;
            frameEl.appendChild(img);
        });
        layout();
    };

    /** Renvoie l'instant (ms) où a commencé la présentation du pas courant, pour rejouer les animations à chaque passage. */
    VD.visitStart = function (scene, screen, nowMs) {
        var steps = VD.activeSteps(scene), n = steps.length;
        if (!n || (screen.hold !== null && screen.hold !== undefined)) return 0;
        var dur = steps.map(VD.stepDuration);
        var base = Math.max(0, Math.min(n - 1, +screen.base || 0)), loop = !!scene.loop, seq = [];
        for (var j = 0; j < n; j++) { var i = base + j; if (i >= n) { if (!loop) break; i -= n; } seq.push(i); }
        var manual = false, total = 0;
        seq.forEach(function (i) { if (dur[i] <= 0) manual = true; total += dur[i]; });
        var started = +screen.started_at, el = Math.max(0, (nowMs - started) / 1000), turn = 0;
        if (loop && !manual && total > 0) { turn = Math.floor(el / total); el = el % total; }
        var acc = 0;
        for (var k = 0; k < seq.length; k++) {
            if (dur[seq[k]] <= 0 || el < acc + dur[seq[k]]) break;
            acc += dur[seq[k]];
        }
        return started + (turn * total + acc) * 1000;
    };

    /** Complète les options d'un pas avec les valeurs par défaut des champs du widget. */
    VD.withDefaults = function (def, opts) {
        var o = {};
        (def.fields || []).forEach(function (f) { if (f.default !== undefined) o[f.key] = f.default; });
        for (var k in (opts || {})) o[k] = opts[k];
        return o;
    };

    /** Crée un élément HTML avec une classe et un texte facultatifs. */
    /** Réduit la taille du titre d'un en-tête pour qu'il tienne en entier à côté du sous-titre (à appeler dès que le titre est créé). */
    VD.fitTitle = function (t) {
        var tries = 0;
        /** Mesure et ajuste le titre une fois qu'il est dans la page. */
        function run() {
            if (!t.isConnected) { if (tries++ < 40) requestAnimationFrame(run); return; }
            var head = t.parentNode, cs = getComputedStyle(head);
            t.style.fontSize = ''; t.style.flex = 'none'; t.style.overflow = 'visible';
            var natural = t.offsetWidth, avail = head.clientWidth - (parseFloat(cs.paddingLeft) || 0) - (parseFloat(cs.paddingRight) || 0), gap = (parseFloat(cs.columnGap) || (VD.noGap ? 40 : 0)) || 0;
            Array.prototype.forEach.call(head.children, function (s) { if (s !== t) avail -= s.offsetWidth + gap; });
            t.style.flex = ''; t.style.overflow = '';
            if (natural > avail && avail > 0) {
                var base = parseFloat(getComputedStyle(t).fontSize) || 92;
                t.style.fontSize = Math.max(18, Math.floor(base * avail / natural * 0.98)) + 'px';
            }
        }
        requestAnimationFrame(run);
        setTimeout(run, 400);
    };

    /** Écrit un libellé de groupe dans un élément ; le caractère \uE000 en fin de libellé ajoute la pastille « Phases finales ». */
    VD.setLabel = function (el, text) {
        text = String(text == null ? '' : text);
        var fin = text.indexOf('\uE000') >= 0;
        el.textContent = fin ? text.replace('\uE000', '') : text;
        if (fin) { var b = document.createElement('span'); b.className = 'lw-fin'; b.textContent = 'Phases finales'; b.title = 'Cette épreuve a des phases finales'; el.appendChild(b); }
        return el;
    };

    VD.el = function (tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text != null) e.textContent = text;
        return e;
    };
})(window);

/** Renvoie l'URL du logo d'un club à partir de son code. */
VD.logoUrl = function (code) { return (window.VD_BASE || '') + 'logo.php?c=' + encodeURIComponent(code); };
/** Interroge l'API de données Ianseo (ou renvoie des données d'exemple dans l'aperçu des thèmes) ; renvoie une promesse. */
VD.data = function (params) {
    if (VD.sampleOn && VD.sample) return Promise.resolve(VD.sample(params));
    var q = Object.keys(params).map(function (k) { return k + '=' + encodeURIComponent(params[k]); }).join('&');
    return fetch((window.VD_BASE || '') + 'data_api.php?' + q, { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
        return (VD.sampleFallback && VD.sample && VD.dataEmpty(params, d)) ? VD.sample(params) : d;
    });
};

/**
 * Courbe de progression (points de chaque volée) sous forme d'image de fond (SVG dessiné aux dimensions exactes de la zone, mis en cache par le navigateur) :
 * bien plus léger à faire défiler que des centaines d'éléments SVG dans la page.
 * @param {number[]} vals points de chaque volée terminée
 * @param {number} lo valeur du bas de la courbe
 * @param {number} hi valeur du haut de la courbe
 * @param {number} w largeur de la zone en px
 * @param {number} h hauteur de la zone en px
 * @param {string} color couleur de la courbe
 * @returns {string} valeur CSS url(...)
 */
VD.curveImage = function (vals, lo, hi, w, h, color) {
    var n = vals.length, span = Math.max(1, hi - lo), pts = [], i;
    w = Math.max(1, Math.round(w)); h = Math.max(1, Math.round(h));
    for (i = 0; i < n; i++) pts.push((i / (n - 1) * w).toFixed(1) + ',' + (h * 0.9 - Math.max(0, Math.min(1, (vals[i] - lo) / span)) * h * 0.8).toFixed(1));
    var line = pts.join(' ');
    var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' + w + '" height="' + h + '" viewBox="0 0 ' + w + ' ' + h + '">'
        + '<polygon points="0,' + h + ' ' + line + ' ' + w + ',' + h + '" fill="' + color + '" fill-opacity=".13"/>'
        + '<polyline points="' + line + '" fill="none" stroke="' + color + '" stroke-opacity=".55" stroke-width="3" stroke-linejoin="round" stroke-linecap="round"/></svg>';
    return 'url("data:image/svg+xml,' + encodeURIComponent(svg) + '")';
};

/**
 * Flèche de montée (verte, vers le haut) ou de descente (rouge, vers le bas) au classement, en SVG.
 * @param {boolean} up true = monte
 * @returns {HTMLElement}
 */
VD.trendIcon = function (up) {
    var NS = 'http://www.w3.org/2000/svg', w = VD.el('span', 'c-trend ' + (up ? 'c-up' : 'c-down'));
    var svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    var p = document.createElementNS(NS, 'path');
    p.setAttribute('d', up ? 'M12 2.5 L22 13.5 H15.5 V21.5 H8.5 V13.5 H2 Z' : 'M12 21.5 L22 10.5 H15.5 V2.5 H8.5 V10.5 H2 Z');
    svg.appendChild(p); w.appendChild(svg);
    return w;
};

/** Libellé de la colonne des 10 et X : celui d'Ianseo pour le concours (réponse de l'API ou méta), « 10 / X » à défaut. */
VD.tensLabel = function (d) { return ((d && d.golds) || '10') + ' / ' + ((d && d.xnine) || 'X'); };

/** Indique si une réponse de l'API ne contient aucune donnée à afficher (listes, tableaux, podiums, programme). */
VD.dataEmpty = function (params, d) {
    if (!d || d.status !== 'ok') return false;
    switch (params.type) {
        case 'results': case 'results_cat': return !(d.groups || []).some(function (g) { return g.rows && g.rows.length; });
        case 'startlist': case 'live': return !(d.rows || []).length;
        case 'bracket': case 'podium': return !(d.events || []).some(function (e) { return e.known; });
        case 'schedule': return !(d.days || []).length;
        case 'next': return !(d.matches || []).length;
        case 'rr': return !(d.events || []).some(function (e) { return e.levels.some(function (l) { return l.groups.some(function (g) { return g.participants.length; }); }); });
    }
    return false;
};
