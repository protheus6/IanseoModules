/** VideoDirector - Page écran : connexion au serveur, affichage de la scène, transitions et calques. */
(function () {
    var SCREEN = window.VD_SCREEN;
    var PREVIEW = /[?&]preview=1/.test(location.search);
    /* mode lite : forcé par l'URL (lite=1 / lite=0), sinon réglage de l'écran dans la régie */
    var LITE_URL = (/[?&]lite=(\w+)/.exec(location.search) || [])[1];
    LITE_URL = LITE_URL === undefined ? null : !(LITE_URL === '0' || LITE_URL === 'false' || LITE_URL === 'off');
    /* mode compatible (navigateurs anciens ou simples) : même principe, compat=1 / compat=0 */
    var COMPAT_URL = (/[?&]compat=(\w+)/.exec(location.search) || [])[1];
    COMPAT_URL = COMPAT_URL === undefined ? null : !(COMPAT_URL === '0' || COMPAT_URL === 'false' || COMPAT_URL === 'off');
    var compatSeen = null;
    var API = 'player_api.php?screen=' + SCREEN + (PREVIEW ? '&preview=1' : '');
    var stage = document.getElementById('vd-stage');
    var layersEl = document.getElementById('vd-layers');
    var ovEl = document.getElementById('vd-overlays');
    var statusEl = document.getElementById('vd-status');

    var cur = null;
    var curEtag = '';
    var offset = 0;
    var activeLayer = null;
    var activeKey = null;
    var refreshToken = null;
    var overlayNodes = {};

    /* calage de l'écran (taille en % et décalage en pixels de la scène), réglé depuis l'onglet Calage de la régie */
    var CAL = { sx: 100, sy: 100, dx: 0, dy: 0 };
    /** Adapte la scène 1920x1080 à la taille de la fenêtre, puis applique le calage de l'écran. */
    function fit() {
        var s = Math.min(innerWidth / 1920, innerHeight / 1080);
        var c = PREVIEW ? { sx: 100, sy: 100, dx: 0, dy: 0 } : CAL;
        stage.style.transform = 'translate(-50%,-50%) translate(' + (c.dx * s) + 'px,' + (c.dy * s) + 'px) scale(' + (s * c.sx / 100) + ',' + (s * c.sy / 100) + ')';
        mireInfo();
    }
    var mireEl = null, mireVp = null, mireMode = '', mireUntil = 0;
    /** Met à jour les valeurs affichées au centre de la mire (calage, taille de la fenêtre). */
    function mireInfo() {
        if (!mireEl) return;
        var t = mireEl.querySelector('.vd-mire-vals');
        if (t) t.textContent = 'Largeur ' + CAL.sx + ' %  ·  Hauteur ' + CAL.sy + ' %  ·  X ' + CAL.dx + '  ·  Y ' + CAL.dy;
        var w = mireEl.querySelector('.vd-mire-win');
        if (w) w.textContent = 'Fenêtre du navigateur : ' + innerWidth + ' × ' + innerHeight;
    }
    /** Affiche, change ou retire la mire de réglage (full : fond sombre, light : repères sur la page). */
    function syncMire(mode, until) {
        mireUntil = until || 0;
        mode = PREVIEW ? '' : (mode || '');
        if (mode && mireUntil && now() > mireUntil) mode = '';   /* mire expirée */
        if (mode === mireMode) { mireInfo(); return; }
        mireMode = mode;
        if (mireEl) { mireEl.remove(); mireEl = null; }
        if (mireVp) { mireVp.remove(); mireVp = null; }
        if (!mode) return;
        mireEl = document.createElement('div');
        mireEl.className = 'vd-mire';
        mireEl.innerHTML = VD.mireSvg(mode, SCREEN);
        stage.appendChild(mireEl);
        /* cadre de la fenêtre du navigateur (non calé) : montre ce que le téléviseur coupe ou non */
        mireVp = document.createElement('div');
        mireVp.className = 'vd-mire-vp';
        mireVp.innerHTML = '<span>LIMITE DE LA FENÊTRE DU NAVIGATEUR</span>';
        document.body.appendChild(mireVp);
        mireInfo();
    }
    addEventListener('resize', fit); fit();
    document.addEventListener('dblclick', function () {
        if (PREVIEW) return;
        if (!document.fullscreenElement && document.documentElement.requestFullscreen) document.documentElement.requestFullscreen();
        else if (document.exitFullscreen) document.exitFullscreen();
    });

    /** Affiche un message d'état discret (connexion, erreur). */
    function setStatus(t) { statusEl.textContent = t || ''; }
    /** Renvoie l'heure serveur estimée (ms). */
    function now() { return Date.now() + offset; }
    VD.serverNow = now;

    /** Applique un message du serveur : état de l'écran, thème, scène, calques, extinction ou rechargement. */
    function apply(msg) {
        if (msg.now) offset = msg.now - Date.now();
        if (msg.etag === curEtag) return;
        curEtag = msg.etag;
        var p = msg.payload;
        if (p.missing) { cur = null; setStatus('Écran ' + SCREEN + ' inconnu'); return; }
        setStatus('');
        var tok = p.screen.refresh_token;
        if (refreshToken !== null && tok !== refreshToken) { location.reload(); return; }
        refreshToken = tok;
        cur = p;
        VD.displays = p.displays || [];
        VD.banners = p.banners || [];
        var rv = p.screen.reveal || { n: 0, step: -1 };
        if (!VD.reveal || VD.reveal.n !== rv.n || VD.reveal.step !== rv.step || VD.reveal.at !== rv.at) { VD.reveal = rv; document.dispatchEvent(new Event('vd-reveal')); }
        var firstApply = !document.body.classList.contains('vd-ready');
        if (firstApply) document.body.classList.add('vd-first');
        CAL = p.calib || CAL; fit();
        syncMire(p.screen.mire, p.screen.mire_until);
        document.body.classList.toggle('vd-off', !!p.screen.blank);
        if (firstApply) { document.body.classList.add('vd-ready'); requestAnimationFrame(function () { requestAnimationFrame(function () { document.body.classList.remove('vd-first'); }); }); }
        /* mode legacy (Internet Explorer 11, anciennes TV) : URL legacy=1/0, sinon réglage de l'écran ; mémorisé pour le chargement suivant, et la page se recharge si le réglage change */
        var wantLegacy = VD.legacyUrl !== null ? VD.legacyUrl : (!!p.screen.legacy || !!VD.noVars);
        if (VD.legacyUrl === null) VD.legacyStore(!!p.screen.legacy);
        if (wantLegacy !== !!VD.legacy) { location.reload(); return; }
        VD.compat = COMPAT_URL !== null ? COMPAT_URL : !!p.screen.compat;
        if (VD.legacy) VD.compat = true;   /* le mode legacy inclut le mode compatible */
        /* le mode compatible inclut le mode lite ; un changement de mode recharge la page (mises en page de secours) */
        if (compatSeen !== null && compatSeen !== VD.compat) { location.reload(); return; }
        if (compatSeen === null) { compatSeen = VD.compat; VD.forceFallback && VD.forceFallback(VD.compat); }
        VD.lite = VD.compat || (LITE_URL !== null ? LITE_URL : !!p.screen.lite);
        document.body.classList.toggle('vd-lite', VD.lite);
        document.body.classList.toggle('vd-compat', VD.compat);
        if (VD.compat && !pollTimer && !PREVIEW) startPolling();
        VD.applyTheme(stage, p.theme && p.theme.vars);
        VD.applyFrame(stage, layersEl, document.getElementById('vd-frame'), p.scene && p.scene.frame);
        syncOverlays(p.screen.overlays || []);
        tick();
    }

    /** Synchronise les calques affichés (ajout, mise à jour, retrait) avec la liste du serveur. */
    function syncOverlays(list) {
        var seen = {};
        list.forEach(function (o) {
            if (o.until && +o.until <= now()) return;   /* masquage automatique échu */
            seen[o.id] = true;
            var sig = JSON.stringify([o, o.banner_id ? VD.findBanner(o.banner_id) : null]);
            var node = overlayNodes[o.id];
            if (node && node.sig === sig) return;
            if (node) node.el.remove();
            var def = VD.overlays[o.type];
            if (!def) return;
            var el = VD.el('div');
            def.render(el, o);
            ovEl.appendChild(el);
            overlayNodes[o.id] = { el: el, sig: sig, until: +o.until || 0 };
        });
        Object.keys(overlayNodes).forEach(function (id) {
            if (!seen[id]) { overlayNodes[id].el.remove(); delete overlayNodes[id]; }
        });
    }

    /** Renvoie le pas actuellement joué par l'écran. */
    function currentStepDef() {
        if (!cur || !cur.scene) return null;
        var i = VD.currentStep(cur.scene, cur.screen, now());
        return i < 0 ? null : cur.scene.steps[i];
    }

    /** Boucle d'une seconde : change de pas quand la durée est écoulée. */
    function tick() {
        Object.keys(overlayNodes).forEach(function (id) {   /* masquage automatique des bandeaux */
            var n = overlayNodes[id];
            if (n.until && n.until <= now()) { n.el.remove(); delete overlayNodes[id]; }
        });
        var step = currentStepDef();
        var wd = step ? VD.widgets[step.widget] : null;
        var key = step ? (cur.scene.id + '|' + step.id + '|' + JSON.stringify(step.options) + '|' + step.widget + (wd && wd.sig ? '|' + wd.sig(VD.withDefaults(wd, step.options)) : '') + (cur.scene.loop && !PREVIEW ? '|' + VD.visitStart(cur.scene, cur.screen, now()) : '')) : 'idle';
        if (key === activeKey) return;
        showStep(step);
        activeKey = key;
    }

    /** Affiche un pas avec sa transition et retire l'ancien. */
    function showStep(step) {
        var def = step ? VD.widgets[step.widget] : { fields: [], render: function () {} };
        if (!def) def = { fields: [], render: function (el) { el.appendChild(VD.el('div', 'lw-empty', 'Widget inconnu : ' + step.widget)); } };
        var opts = VD.withDefaults(def, step ? step.options : {});
        var layer = VD.el('div', 'vd-layer');
        var trN = step ? step.transition : 'none', msN = step ? +step.transition_ms : 0;
        var stepIdx = cur && cur.scene ? cur.scene.steps.indexOf(step) : -1, stepAt = cur ? cur.screen.started_at : 0;
        var lead = (activeLayer && trN && trN !== 'none' && msN) ? msN : 0;
        try { def.render(layer, opts, { theme: cur && cur.theme, tourId: cur && cur.tour_id, lead: lead, step: cur && cur.scene ? cur.scene.steps.indexOf(step) : -1, visitStart: cur && cur.scene ? VD.visitStart(cur.scene, cur.screen, now()) : 0, untilEnd: !!(step && step.until_end), duration: step ? +step.duration || 0 : 0, finish: function (afterMs) { requestNext(layer, stepIdx, stepAt, afterMs); } }); }
        catch (e) { layer.textContent = 'Erreur widget : ' + e.message; }

        var old = activeLayer;

        Array.prototype.slice.call(layersEl.children).forEach(function (c) { if (c !== old) c.remove(); });

        var tr = (step && !VD.compat) ? step.transition : 'none';
        var ms = (step && !VD.compat) ? +step.transition_ms : 0;
        if (!old || !tr || tr === 'none' || !ms) {
            if (old) destroy(old);
            layersEl.appendChild(layer);
        } else {
            VD.setVar(layer, '--tdur', ms + 'ms');
            VD.setVar(old, '--tdur', ms + 'ms');
            layer.classList.add('vd-in-' + tr);
            old.classList.add('vd-out-' + tr);
            layersEl.appendChild(layer);
            setTimeout(function () { destroy(old); }, ms + 80);
        }
        activeLayer = layer;
    }
    /** Demande au serveur de passer au pas suivant (fin du défilement) ; renouvelle la demande tant que le pas n'a pas changé. */
    function requestNext(layer, idx, at, afterMs) {
        clearTimeout(layer._fin);
        layer._fin = setTimeout(function send() {
            if (!cur || String(cur.screen.started_at) !== String(at) || layer !== activeLayer) return;
            if (PREVIEW) {   /* miniature : avance localement, sans modifier l'état de l'écran (le vrai écran, s'il est connecté, reprend la main au prochain changement) */
                var n = cur.scene ? cur.scene.steps.length : 0;
                if (!n || (cur.screen.hold !== null && cur.screen.hold !== undefined) || VD.currentStep(cur.scene, cur.screen, now()) !== idx) return;
                var t = idx + 1;
                if (t >= n) { if (!cur.scene.loop) return; t = 0; }
                cur.screen = Object.assign({}, cur.screen, { base: t, started_at: now() });
                tick();
                return;
            }
            fetch(API + '&mode=done&step=' + idx + '&at=' + at + '&_=' + Date.now(), { cache: 'no-store' }).catch(function () {});
            layer._fin = setTimeout(send, 4000);
        }, Math.max(0, afterMs));
    }
    /** Retire une couche d'affichage en libérant son widget. */
    function destroy(l) { clearTimeout(l._fin); if (l._destroy) try { l._destroy(); } catch (e) {} l.remove(); }

    setInterval(function () { if (cur) tick(); if (mireMode && mireUntil && now() > mireUntil) syncMire(''); }, 250);

    var es = null, fails = 0, lastEvent = Date.now(), pollTimer = null;

    /** Interroge le serveur à intervalle régulier (mode de secours ou aperçu). */
    function poll() {
        fetch(API + '&mode=state&_=' + Date.now(), { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (m) { lastEvent = Date.now(); apply(m); })
            .catch(function () {});
    }
    /** Passe en mode interrogation périodique. */
    function startPolling() {
        if (pollTimer) return;
        if (es) { es.close(); es = null; }
        poll(); pollTimer = setInterval(poll, 2000);
    }
    /** Ouvre le flux d'événements du serveur ; bascule en interrogation après plusieurs échecs. */
    function startStream() {
        if (!window.EventSource || PREVIEW || COMPAT_URL) return startPolling();
        es = new EventSource(API + '&mode=stream');
        es.onopen = function () { fails = 0; };
        es.addEventListener('state', function (e) { lastEvent = Date.now(); apply(JSON.parse(e.data)); });
        es.addEventListener('tick', function (e) { lastEvent = Date.now(); offset = JSON.parse(e.data).now - Date.now(); });
        es.onerror = function () { if (++fails > 6) startPolling(); };
    }

    setInterval(function () {
        if (pollTimer || Date.now() - lastEvent < 20000) return;
        if (es) es.close();
        lastEvent = Date.now();
        startStream();
    }, 5000);

    startStream();
})();
