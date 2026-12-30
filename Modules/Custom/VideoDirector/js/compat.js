/** VideoDirector - Compatibilité navigateurs anciens : compléments JavaScript manquants (sans effet sur un navigateur récent)
 *  et détection des fonctions CSS absentes (grille, « gap » des boîtes flex, variables, « inset »). Chargé en premier. */
(function (w, d) {
    'use strict';
    /* ---------- compléments JavaScript ---------- */
    if (!Object.assign) {
        Object.assign = function (t) {
            if (t == null) throw new TypeError('Cannot convert undefined or null to object');
            var o = Object(t);
            for (var i = 1; i < arguments.length; i++) { var s = arguments[i]; if (s != null) for (var k in s) if (Object.prototype.hasOwnProperty.call(s, k)) o[k] = s[k]; }
            return o;
        };
    }
    if (!Array.prototype.find) Array.prototype.find = function (f, th) { for (var i = 0; i < this.length; i++) if (f.call(th, this[i], i, this)) return this[i]; return undefined; };
    if (!Array.prototype.findIndex) Array.prototype.findIndex = function (f, th) { for (var i = 0; i < this.length; i++) if (f.call(th, this[i], i, this)) return i; return -1; };
    if (!Array.prototype.includes) Array.prototype.includes = function (v) { return this.indexOf(v) >= 0; };
    if (!String.prototype.includes) String.prototype.includes = function (s, p) { return this.indexOf(s, p || 0) >= 0; };
    if (!String.prototype.startsWith) String.prototype.startsWith = function (s, p) { p = p || 0; return this.substr(p, s.length) === s; };
    if (!String.prototype.endsWith) String.prototype.endsWith = function (s) { return this.length >= s.length && this.substr(this.length - s.length) === s; };
    if (!Date.now) Date.now = function () { return new Date().getTime(); };
    if (!w.performance) w.performance = {};
    if (!w.performance.now) { var t0 = Date.now(); w.performance.now = function () { return Date.now() - t0; }; }
    if (!w.requestAnimationFrame) {
        w.requestAnimationFrame = w.webkitRequestAnimationFrame || function (f) { return setTimeout(function () { f(w.performance.now()); }, 16); };
        w.cancelAnimationFrame = w.webkitCancelAnimationFrame || function (id) { clearTimeout(id); };
    }
    /* NodeList / HTMLCollection.forEach, classList.add/remove à plusieurs classes (Internet Explorer 11) */
    if (w.NodeList && !w.NodeList.prototype.forEach) w.NodeList.prototype.forEach = Array.prototype.forEach;
    (function () {
        var e = d.createElement('div');
        e.classList.add('a', 'b');
        if (e.classList.contains('b')) return;
        ['add', 'remove'].forEach(function (m) {
            var orig = w.DOMTokenList.prototype[m];
            w.DOMTokenList.prototype[m] = function () { for (var i = 0; i < arguments.length; i++) orig.call(this, arguments[i]); };
        });
    })();
    if (!('remove' in Element.prototype)) Element.prototype.remove = function () { if (this.parentNode) this.parentNode.removeChild(this); };
    /* classList.toggle(classe, forcer) : le second argument est ignoré par certains navigateurs anciens */
    (function () {
        var e = d.createElement('div');
        e.classList.toggle('x', false);
        e.classList.toggle('y', true);
        if (e.classList.contains('y')) return;
        var orig = w.DOMTokenList.prototype.toggle;
        w.DOMTokenList.prototype.toggle = function (c, f) {
            if (arguments.length > 1) { if (f) this.add(c); else this.remove(c); return !!f; }
            return orig.call(this, c);
        };
    })();
    try { new w.Event('x'); } catch (e) {
        w.Event = function (type, init) { var ev = d.createEvent('Event'); ev.initEvent(type, !!(init && init.bubbles), !!(init && init.cancelable)); return ev; };
    }
    /* Promise (version minimale : then / catch / resolve / reject / all) */
    if (!w.Promise) {
        var P = function (fn) {
            var self = this, st = 0, val, cbs = [];
            function fire() { if (!st) return; setTimeout(function () { cbs.splice(0).forEach(function (c) { try { var h = st === 1 ? c.ok : c.ko; if (typeof h === 'function') c.res(h(val)); else (st === 1 ? c.res : c.rej)(val); } catch (e) { c.rej(e); } }); }, 0); }
            function settle(s, v) { if (st) return; st = s; val = v; fire(); }
            function resolve(v) {
                if (v && typeof v.then === 'function') { try { v.then(resolve, reject); } catch (e) { reject(e); } return; }
                settle(1, v);
            }
            function reject(e) { settle(2, e); }
            self.then = function (ok, ko) { return new P(function (res, rej) { cbs.push({ ok: ok, ko: ko, res: res, rej: rej }); fire(); }); };
            self['catch'] = function (ko) { return self.then(undefined, ko); };
            try { fn(resolve, reject); } catch (e) { reject(e); }
        };
        P.resolve = function (v) { return new P(function (r) { r(v); }); };
        P.reject = function (e) { return new P(function (r, j) { j(e); }); };
        P.all = function (list) {
            return new P(function (res, rej) {
                var out = [], n = list.length;
                if (!n) return res(out);
                list.forEach(function (p, i) { P.resolve(p).then(function (v) { out[i] = v; if (--n === 0) res(out); }, rej); });
            });
        };
        w.Promise = P;
    }
    /* fetch (via XMLHttpRequest) : suffisant pour les appels du player (GET/POST, réponse texte ou JSON) */
    if (!w.fetch) {
        w.fetch = function (url, opt) {
            opt = opt || {};
            return new Promise(function (res, rej) {
                var x = new XMLHttpRequest();
                x.open(opt.method || 'GET', url, true);
                var h = opt.headers || {};
                for (var k in h) if (Object.prototype.hasOwnProperty.call(h, k)) x.setRequestHeader(k, h[k]);
                x.onload = function () {
                    var body = x.responseText;
                    res({ ok: x.status >= 200 && x.status < 300, status: x.status, text: function () { return Promise.resolve(body); }, json: function () { return new Promise(function (a, b) { try { a(JSON.parse(body)); } catch (e) { b(e); } }); } });
                };
                x.onerror = x.ontimeout = function () { rej(new TypeError('Network request failed')); };
                x.send(opt.body || null);
            });
        };
    }

    /* ---------- détection des fonctions CSS (classes posées sur <html>) ---------- */
    var root = d.documentElement, cls = [];
    var sup = (w.CSS && w.CSS.supports) ? function (p, v) { return w.CSS.supports(p, v); } : null;
    var noGrid = sup ? !sup('display', 'grid') : true;
    var noInset = sup ? !sup('inset', '0') : true;
    var noVars = sup ? !sup('--a', '0') : true;
    var noMix = sup ? !sup('background', 'color-mix(in srgb, red 50%, blue)') : true;
    /* « gap » des boîtes flex : on mesure (CSS.supports ne distingue pas la grille de la boîte flex) */
    var noGap = false;
    try {
        var a = d.createElement('div'), b1 = d.createElement('i'), b2 = d.createElement('i');
        a.style.cssText = 'position:absolute;left:-99px;top:0;display:flex;flex-direction:column;gap:7px';
        b1.style.cssText = b2.style.cssText = 'display:block;width:1px;height:1px';
        a.appendChild(b1); a.appendChild(b2);
        (d.body || root).appendChild(a);
        noGap = a.offsetHeight < 9;
        a.parentNode.removeChild(a);
    } catch (e) { noGap = true; }
    if (noGrid) cls.push('vd-nogrid');
    if (noGap) cls.push('vd-nogap');
    if (noInset) cls.push('vd-noinset');
    if (noMix) cls.push('vd-nomix');
    if (noVars) cls.push('vd-novars');
    root.className += (root.className ? ' ' : '') + cls.join(' ');
    var VDc = w.VD = w.VD || {};
    VDc.noGrid = noGrid; VDc.noGap = noGap; VDc.noVars = noVars;
    /** Active ou désactive les mises en page de secours (grille → flex, « gap » → marges) même si le navigateur sait faire. */
    VDc.forceFallback = function (on) {
        var r = d.documentElement, c = r.className.replace(/\s*\bvd-nogrid\b|\s*\bvd-nogap\b/g, '');
        if (on || noGrid) c += ' vd-nogrid';
        if (on || noGap) c += ' vd-nogap';
        r.className = c;
        VDc.noGrid = noGrid || !!on; VDc.noGap = noGap || !!on;
    };
})(window, document);
