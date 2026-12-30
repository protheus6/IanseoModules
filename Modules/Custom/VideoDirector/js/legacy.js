/** VideoDirector - Mode legacy : navigateurs sans variables CSS (Internet Explorer 11, anciennes télévisions).
 *  Les feuilles de style du player utilisent des variables CSS (var(--x)). Ici elles sont lues, puis recomposées en une feuille
 *  sans aucune variable : les valeurs du thème sont écrites en dur, et les valeurs propres à un bloc (largeur des colonnes, hauteur
 *  de ligne...) deviennent des règles ajoutées sur une classe posée sur ce bloc. Sans effet sur un navigateur récent hors mode legacy.
 *  Chargé juste après compat.js, avant core.js. Code volontairement en ES5. */
(function (w, d) {
    'use strict';
    var VD = w.VD = w.VD || {};

    /* ---------- activation : legacy=1 / legacy=0 dans l'URL, sinon réglage de l'écran mémorisé, sinon détection (pas de variables CSS) ---------- */
    var param = (/[?&]legacy=(\w+)/.exec(w.location.search) || [])[1];
    param = param === undefined ? null : !(param === '0' || param === 'false' || param === 'off');
    var stored = null;
    try { stored = w.localStorage.getItem('vd_legacy'); } catch (e) { stored = null; }
    VD.legacy = param !== null ? param : (!!VD.noVars || stored === '1');
    VD.legacyUrl = param;
    /** Mémorise le réglage de l'écran (lu au prochain chargement de la page). */
    VD.legacyStore = function (on) { try { w.localStorage.setItem('vd_legacy', on ? '1' : '0'); } catch (e) { /* stockage indisponible */ } };

    /* Éléments manquants dans Internet Explorer 11 */
    if (!Element.prototype.matches) Element.prototype.matches = Element.prototype.msMatchesSelector || Element.prototype.webkitMatchesSelector;
    if (!Element.prototype.closest) Element.prototype.closest = function (s) { var e = this; while (e && e.nodeType === 1) { if (e.matches(s)) return e; e = e.parentNode; } return null; };

    /* ---------- hors mode legacy : l'API des variables est simplement celle du navigateur ---------- */
    if (!VD.legacy) {
        VD.setVar = function (el, n, v) { el.style.setProperty(n, v); };
        VD.getVar = function (el, n) { return el.style.getPropertyValue(n); };
        VD.cssVar = function (n) { var e = d.getElementById('vd-stage') || d.documentElement; return (w.getComputedStyle(e).getPropertyValue(n) || '').trim(); };
        VD.varsFlush = function () { /* rien à faire */ };
        return;
    }

    var G = {};              /* variables communes à tout l'écran (thème) */
    var LOCAL = { '--cols': 1, '--rowh': 1, '--rowfs': 1, '--ns': 1, '--u': 1, '--medal': 1 };   /* variables posées sur un bloc précis */
    var SKIP = { '--tdur': 1, '--dx': 1, '--dy': 1 };   /* réservées aux animations, supprimées en mode legacy */
    var rules = [], defs = [], scopes = [], uid = 0, dirty = false, gStyle = null, lastSweep = 0;
    var VAR_RE = /var\(\s*(--[\w-]+)\s*(?:,((?:[^()]|\([^()]*\))*))?\)/;

    /* ---------- lecture des feuilles de style ---------- */
    /** Charge un fichier texte (synchrone : la page ne doit pas s'afficher avant la conversion). */
    function load(url) {
        var x = new XMLHttpRequest();
        try { x.open('GET', url, false); x.send(null); } catch (e) { return ''; }
        return (x.status === 200 || x.status === 0) ? x.responseText : '';
    }
    /** Découpe le contenu d'un bloc en déclarations [propriété, valeur] en respectant parenthèses et guillemets. */
    function splitDecls(body) {
        var out = [], cur = '', dp = 0, q = '', i, c;
        for (i = 0; i < body.length; i++) {
            c = body.charAt(i);
            if (q) { cur += c; if (c === q && body.charAt(i - 1) !== '\\') q = ''; continue; }
            if (c === '"' || c === "'") { q = c; cur += c; continue; }
            if (c === '(') dp++; else if (c === ')') dp--;
            if (c === ';' && !dp) { out.push(cur); cur = ''; } else cur += c;
        }
        if (cur.replace(/\s+/g, '')) out.push(cur);
        var res = [];
        out.forEach(function (s) { var k = s.indexOf(':'); if (k > 0) res.push([s.slice(0, k).trim(), s.slice(k + 1).trim()]); });
        return res;
    }
    /** Analyse le texte CSS en règles { s: sélecteur, d: déclarations } et blocs @ { at, body }. */
    function parse(text) {
        text = text.replace(/\/\*[\s\S]*?\*\//g, '');
        var i = 0, n = text.length, b, head, depth, j, body, ch, out = [];
        while (i < n) {
            b = text.indexOf('{', i);
            if (b < 0) break;
            head = text.slice(i, b).trim();
            depth = 1; j = b + 1;
            while (j < n && depth) { ch = text.charAt(j); if (ch === '{') depth++; else if (ch === '}') depth--; j++; }
            body = text.slice(b + 1, j - 1);
            if (head.charAt(0) === '@') out.push({ at: head, body: body });
            else out.push({ s: head, d: splitDecls(body) });
            i = j;
        }
        return out;
    }
    /** Noms des variables utilisées par une valeur. */
    function namesOf(v) { var r = [], re = /var\(\s*(--[\w-]+)/g, m; while ((m = re.exec(v))) r.push(m[1]); return r; }

    /* ---------- calcul des valeurs sans variable ---------- */
    function parseColor(s) {
        s = String(s).trim().toLowerCase();
        if (s === 'transparent') return [0, 0, 0, 0];
        var m = /^#([0-9a-f]{3}|[0-9a-f]{6})$/.exec(s), h;
        if (m) {
            h = m[1];
            if (h.length === 3) h = h.charAt(0) + h.charAt(0) + h.charAt(1) + h.charAt(1) + h.charAt(2) + h.charAt(2);
            return [parseInt(h.substr(0, 2), 16), parseInt(h.substr(2, 2), 16), parseInt(h.substr(4, 2), 16), 1];
        }
        m = /^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)(?:[\s,\/]+([\d.]+%?))?\s*\)$/.exec(s);
        if (m) return [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : (m[4].slice(-1) === '%' ? parseFloat(m[4]) / 100 : parseFloat(m[4]))];
        if (s === 'white') return [255, 255, 255, 1];
        if (s === 'black') return [0, 0, 0, 1];
        return null;
    }
    /** color-mix(in srgb, A p%, B) -> rgba() */
    function colorMix(a, p, b) {
        var c1 = parseColor(a), c2 = parseColor(b);
        if (!c1 || !c2) return 'rgba(0,0,0,0)';
        p = p / 100;
        var a1 = c1[3] * p, a2 = c2[3] * (1 - p), al = a1 + a2;
        if (al <= 0) return 'rgba(0,0,0,0)';
        function ch(i) { return Math.round((c1[i] * a1 + c2[i] * a2) / al); }
        return 'rgba(' + ch(0) + ',' + ch(1) + ',' + ch(2) + ',' + (Math.round(al * 1000) / 1000) + ')';
    }
    /** Fonctions CSS absentes d'Internet Explorer 11 : color-mix() et max(a, calc(b * c)). */
    function post(v) {
        v = v.replace(/color-mix\(\s*in srgb\s*,\s*(#[0-9a-fA-F]+|rgba?\([^)]*\)|[a-zA-Z]+)\s+(\d+(?:\.\d+)?)%\s*,\s*(#[0-9a-fA-F]+|rgba?\([^)]*\)|[a-zA-Z]+)\s*\)/g,
            function (m, a, p, b) { return colorMix(a, parseFloat(p), b); });
        v = v.replace(/max\(\s*([\d.]+)px\s*,\s*calc\(\s*([\d.]+)px\s*\*\s*([\d.]+)\s*\)\s*\)/g,
            function (m, a, b, c) { return (Math.round(Math.max(parseFloat(a), parseFloat(b) * parseFloat(c)) * 100) / 100) + 'px'; });
        return v;
    }
    /** Remplace les var(--x) d'une valeur ; renvoie null si une variable n'a pas de valeur (et pas de valeur de repli).
     *  base = true : les variables propres à un bloc prennent leur valeur de repli (règle de base, complétée ensuite par les règles du bloc). */
    function resolve(val, scope, base) {
        var guard = 0, m, v;
        while ((m = VAR_RE.exec(val)) && guard++ < 60) {
            v = (base && LOCAL[m[1]]) ? undefined : scope[m[1]];
            if (v === undefined) { if (m[2] !== undefined) v = m[2].trim(); else return null; }
            val = val.slice(0, m.index) + v + val.slice(m.index + m[0].length);
        }
        return post(val);
    }
    /** Écrit une feuille de style dans un élément <style>. */
    function setCss(el, css) { if (el.styleSheet) el.styleSheet.cssText = css; else el.textContent = css; }

    /* ---------- feuille commune (thème) ---------- */
    function genGlobal() {
        var out = [];
        rules.forEach(function (r) {
            if (r.at !== undefined) {
                if (/^@keyframes|^@-webkit-keyframes/.test(r.at)) {
                    var kb = r.body.replace(/var\(\s*(--[\w-]+)\s*(?:,((?:[^()]|\([^()]*\))*))?\)/g, function (m, n, f) { return G[n] !== undefined && !LOCAL[n] ? G[n] : (f !== undefined ? f.trim() : '0'); });
                    out.push(r.at + '{' + kb + '}');
                } else out.push(r.at + '{' + r.body + '}');
                return;
            }
            var ds = [];
            r.d.forEach(function (p) {
                if (p[0].indexOf('--') === 0) return;
                var v = p[1];
                if (v.indexOf('var(') >= 0) { v = resolve(v, G, true); if (v === null) return; } else v = post(v);
                ds.push(p[0] + ':' + v);
            });
            if (ds.length) out.push(r.s + '{' + ds.join(';') + '}');
        });
        /* variables définies par une règle (ex. .pd-r1 { --medal: ... }) : appliquées aux éléments de ce bloc */
        defs.forEach(function (df) {
            rules.forEach(function (u) {
                if (!u.d) return;
                var ds = [];
                u.d.forEach(function (p) { if (p[0].indexOf('--') !== 0 && namesOf(p[1]).indexOf(df.name) >= 0) { var v = resolve(p[1], (function () { var o = {}, k; for (k in G) o[k] = G[k]; o[df.name] = df.val; return o; })(), false); if (v !== null) ds.push(p[0] + ':' + v); } });
                if (!ds.length) return;
                u.s.split(',').forEach(function (us) {
                    us = us.trim();
                    df.sel.split(',').forEach(function (dsel) {
                        dsel = dsel.trim();
                        out.push(dsel + ' ' + us + '{' + ds.join(';') + '}');
                        out.push(withClass(us, dsel) + '{' + ds.join(';') + '}');
                    });
                });
            });
        });
        setCss(gStyle, out.join('\n'));
    }
    /** Ajoute un sélecteur composé (ex. .pd-r1) au dernier élément d'un sélecteur, avant un éventuel pseudo-élément. */
    function withClass(sel, add) {
        if (!add) return sel;
        var m = /(::?[a-zA-Z-]+(\([^)]*\))?)$/.exec(sel);
        return m ? sel.slice(0, m.index) + add + m[1] : sel + add;
    }

    /* ---------- règles propres à un bloc (variables posées par le script sur un élément) ---------- */
    /** Découpe un sélecteur en [composé, combinateur, composé, ...]. */
    function tokens(sel) { return sel.trim().split(/(\s*[>+~]\s*|\s+)/); }
    /** Génère la feuille d'un bloc : pour chaque règle qui utilise l'une de ses variables, une règle sur la classe du bloc. */
    function genScope(sc) {
        var scope = {}, k, out = [];
        for (k in G) scope[k] = G[k];
        for (k in sc.vars) scope[k] = sc.vars[k];
        rules.forEach(function (r) {
            if (!r.d) return;
            var ds = [];
            r.d.forEach(function (p) {
                if (p[0].indexOf('--') === 0 || p[1].indexOf('var(') < 0) return;
                if (/^(gap|column-gap|row-gap)$/.test(p[0]) && /\bvd-nogap\b/.test(d.documentElement.className)) return;   /* l'espacement flex est remplacé par des marges (compat.css) : ne pas le rétablir */
                var nm = namesOf(p[1]), hit = false, i;
                for (i = 0; i < nm.length; i++) if (sc.vars[nm[i]] !== undefined) hit = true;
                if (!hit) return;
                var v = resolve(p[1], scope, false);
                if (v !== null) ds.push(p[0] + ':' + v);
            });
            if (!ds.length) return;
            var body = '{' + ds.join(';') + '}';
            r.s.split(',').forEach(function (s) {
                s = s.trim();
                /* le bloc peut être l'un des éléments cités par le sélecteur (sa classe n'est pas encore forcément posée : on ne teste pas, on génère une variante par élément) ou un ancêtre de l'ensemble */
                out.push('.' + sc.cls + ' ' + s + body);
                var t = tokens(s), i, c;
                for (i = 0; i < t.length; i += 2) {
                    c = t.slice();
                    c[i] = withClass(c[i], '.' + sc.cls);
                    out.push(c.join('') + body);
                }
            });
        });
        if (!sc.style) { sc.style = d.createElement('style'); d.getElementsByTagName('head')[0].appendChild(sc.style); }
        setCss(sc.style, out.join('\n'));
    }
    /** Supprime les feuilles des blocs retirés de la page (ceux créés depuis plus de 3 s et qui n'y sont plus). */
    function sweep() {
        var now = new Date().getTime();
        if (now - lastSweep < 2000 || scopes.length < 40) return;
        lastSweep = now;
        scopes = scopes.filter(function (sc) {
            if (d.documentElement.contains(sc.el) || now - sc.t < 3000) return true;
            if (sc.style && sc.style.parentNode) sc.style.parentNode.removeChild(sc.style);
            sc.el._vdv = null;
            return false;
        });
    }

    /* ---------- API utilisée par les scripts ---------- */
    function isGlobal(el) { return el === d.documentElement || el === d.body || el.id === 'vd-stage'; }
    VD.setVar = function (el, n, v) {
        if (SKIP[n]) return;
        v = String(v);
        if (isGlobal(el)) { if (G[n] !== v) { G[n] = v; dirty = true; } return; }
        var sc = el._vdv;
        if (!sc) {
            sc = el._vdv = { el: el, cls: 'vdv' + (++uid), vars: {}, style: null, t: new Date().getTime() };
            el.className += (el.className ? ' ' : '') + sc.cls;
            scopes.push(sc);
        }
        if (sc.vars[n] === v) return;
        sc.vars[n] = v;
        genScope(sc);
        sweep();
    };
    VD.getVar = function (el, n) {
        if (isGlobal(el)) return G[n] === undefined ? '' : G[n];
        return (el._vdv && el._vdv.vars[n] !== undefined) ? el._vdv.vars[n] : '';
    };
    VD.cssVar = function (n) { return G[n] === undefined ? '' : G[n]; };
    /** Applique les variables communes modifiées (thème) : à appeler après une série de VD.setVar sur la scène. */
    VD.varsFlush = function () {
        if (!dirty) return;
        dirty = false;
        genGlobal();
        scopes.forEach(function (sc) { if (d.documentElement.contains(sc.el)) genScope(sc); });
    };

    /* ---------- démarrage : remplace les feuilles de style d'origine ---------- */
    var links = Array.prototype.slice.call(d.querySelectorAll('link[rel="stylesheet"]')).filter(function (l) { return /css\/(player|compat)\.css/.test(l.getAttribute('href') || ''); });
    var text = '';
    links.forEach(function (l) { text += '\n' + load(l.getAttribute('href')); });
    rules = parse(text);
    rules.forEach(function (r) {
        if (!r.d) return;
        r.d.forEach(function (p) {
            if (p[0].indexOf('--') === 0) defs.push({ sel: r.s, name: p[0], val: p[1] });
        });
    });
    gStyle = d.createElement('style');
    d.getElementsByTagName('head')[0].appendChild(gStyle);
    genGlobal();
    links.forEach(function (l) { if (l.parentNode) l.parentNode.removeChild(l); });
    d.documentElement.className += ' vd-legacy';
})(window, document);
