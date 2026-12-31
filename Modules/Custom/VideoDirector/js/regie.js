/** VideoDirector - Interface de la régie : écrans, scènes, affichages personnalisés, bandeaux, thèmes et import / export. */
document.addEventListener('DOMContentLoaded', function () {
    var API = VD_BASE + 'api.php';
    var root = document.getElementById('vd-app');
    var S = null, seen = {}, clients = {}, srvOffset = 0, DEV = false, DEFIDS = {}, devOpen = {};
    var tab = 'screens';
    var cards = {};
    var sceneDraft = null, sceneSel = null, stepPrev = 0, prevTheme = null;
    var themeDraft = null, themeSel = null;
    var busy = false;
    var META = { events: [], sessions: [] };

    /** Crée un élément HTML avec ses attributs, ses événements (onclick...) et ses enfants. */
    function h(tag, attrs, kids) {
        var e = document.createElement(tag);
        for (var k in (attrs || {})) {
            if (k === 'class') e.className = attrs[k];
            else if (k === 'text') e.textContent = attrs[k];
            else if (k.slice(0, 2) === 'on') e.addEventListener(k.slice(2), attrs[k]);
            else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) e.setAttribute(k, attrs[k]);
        }
        (kids || []).forEach(function (c) { if (c != null) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
        return e;
    }
    /** Affiche un message temporaire (erreur en rouge). */
    function toast(t, err) {
        var m = document.getElementById('vd-msg');
        m.textContent = t; m.className = 'vd-msg on' + (err ? ' err' : '');
        clearTimeout(toast.t); toast.t = setTimeout(function () { m.className = 'vd-msg'; }, 2500);
    }
    /** Génère un identifiant unique avec un préfixe. */
    function uid(p) { return p + '_' + Date.now().toString(36) + Math.random().toString(36).slice(2, 5); }
    /** Copie profonde d'un objet. */
    function clone(o) { return JSON.parse(JSON.stringify(o)); }
    /** Retrouve un élément d'une liste par son identifiant. */
    function byId(list, id) { for (var i = 0; i < list.length; i++) if (String(list[i].id) === String(id)) return list[i]; return null; }
    /** Heure serveur estimée (ms). */
    function srvNow() { return Date.now() + srvOffset; }

    /** Appelle l'API de la régie, met à jour l'état local avec la réponse et affiche les erreurs. */
    function call(body, quiet) {
        return fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify(body) })
            .then(function (r) { return r.json().then(function (j) { if (!r.ok || j.status !== 'ok') throw new Error(j.message || 'Erreur'); return j; }); })
            .then(function (j) { S = j.state; sortByName(S); S.scenes.forEach(function (sc) { (sc.steps || []).forEach(function (st) { if (!st.options || Array.isArray(st.options)) st.options = {}; }); }); VD.displays = S.displays || []; VD.banners = S.banners || []; seen = j.seen; clients = j.clients || {}; srvOffset = j.now - Date.now(); DEV = !!j.dev; DEFIDS = j.default_ids || {}; if (/_save$/.test(body.action)) devOpen = {}; if (!quiet) refresh(); return j; })
            .catch(function (e) { toast(e.message, true); throw e; });
    }
    /** Trie les listes (éléments Default d'abord, puis par nom sans tenir compte de la casse ni des accents) affichées : scènes, affichages, bandeaux, presets et thèmes. */
    function sortByName(st) {
        ['scenes', 'displays', 'banners', 'presets', 'themes'].forEach(function (k) {
            if (st[k]) st[k].sort(function (a, b) { return (b.default ? 1 : 0) - (a.default ? 1 : 0) || String(a.name || '').localeCompare(String(b.name || ''), 'fr', { sensitivity: 'base', numeric: true }); });
        });
    }
    /** Duplique un élément (scène, affichage, bandeau, preset ou thème) tel qu'il est dans l'éditeur : copie renommée « (copie) », enregistrée aussitôt puis sélectionnée. */
    function duplicate(action, key, prefix, draft, select) {
        var copy = clone(draft);
        delete copy._src; delete copy.default;
        copy.id = uid(prefix);
        copy.name = (copy.name || '') + ' (copie)';
        var body = { action: action }; body[key] = copy;
        call(body, true).then(function () { select(copy.id); toast('Copie créée : ' + copy.name); refresh(); });
    }
    /** Ajoute la pastille « Default » aux éléments Default d'une liste (les éléments suivent l'ordre de la liste affichée). */
    function tagList(list, items) {
        var els = list.querySelectorAll('.it');
        items.forEach(function (x, i) { if (x.default && els[i]) els[i].appendChild(h('span', { class: 'vd-tag', text: 'Default' })); });
    }
    /** Éditeur en lecture seule pour un élément Default : champs désactivés, seul « Dupliquer » reste actif (les aperçus restent utilisables). */
    function lockDefault(ed, d) {
        if (!d || !d.default) return;
        if (DEV && devOpen[d.id]) { ed.insertBefore(h('div', { class: 'vd-ro-note', text: 'Mode développeur : édition du Default ; « Enregistrer » écrit directement dans le dossier default/ du module (à commiter).' }), ed.firstChild); return; }
        ed.classList.add('vd-ro');
        Array.prototype.forEach.call(ed.querySelectorAll('input,select,textarea,button'), function (c) {
            if (c.closest('.vd-prev-sticky, .vd-prev, .vd-fold')) return;
            var bar = c.closest('.vd-bar'), t = c.textContent || '';
            if (bar && /^Dupliquer/.test(t)) return;
            if (bar && (c.classList.contains('pri') || c.classList.contains('dng') || c.id === 'vd-addw' || /^\+ Ajouter/.test(t))) { c.style.display = 'none'; return; }
            c.disabled = true;
        });
        ed.insertBefore(h('div', { class: 'vd-ro-note', text: 'Élément Default : lecture seule. Cliquez sur « Dupliquer » pour créer votre propre version, modifiable et propre à ce concours.' }), ed.firstChild);
    }
    /**
     * Mode développeur (fichier default/.dev) : ajoute à la barre de l'éditeur « Publier dans Default » (écrit l'élément enregistré dans default/ et retire la copie personnalisée) et, si un Default de même identifiant existe, « Revenir au Default ».
     */
    function devBar(ed, kind, d, reset) {
        if (!DEV || !d) return;
        var bt = Array.prototype.filter.call(ed.querySelectorAll('.vd-bar button'), function (b) { return b.title === 'Dupliquer'; })[0];
        var bar = bt && bt.parentNode;
        if (!bar) return;
        if (d.default) {
            if (!devOpen[d.id]) {
                bar.appendChild(h('button', { class: 'vd-dev', text: 'Éditer le Default', title: 'Mode développeur : déverrouille cet élément ; « Enregistrer » écrira directement dans le dossier default/ du module', onclick: function () { devOpen[d.id] = true; refresh(); } }));
            } else {
                Array.prototype.forEach.call(bar.querySelectorAll('button'), function (b) { if (/^Supprimer/.test(b.textContent)) b.style.display = 'none'; });
                bar.appendChild(h('button', { class: 'vd-dev', text: 'Verrouiller', title: 'Annule l\'édition du Default', onclick: function () { devOpen = {}; reset(); refresh(); } }));
            }
            return;
        }
        if (d._src === '__new' || !byId(S[kind] || [], d.id)) return;
        var isOver = (DEFIDS[kind] || []).indexOf(String(d.id)) >= 0;
        bar.appendChild(h('button', { class: 'vd-dev', text: 'Publier dans Default', title: 'Mode développeur : écrit la version enregistrée dans le dossier default/ du module (à commiter) et supprime la copie personnalisée de ce concours' + (isOver ? ' ; remplace le Default de même identifiant' : ''), onclick: function () {
            if (!confirm('Publier « ' + d.name + ' » dans le dossier default/ du module ?\n\nLa version ENREGISTRÉE est écrite dans default/' + kind + '/' + (isOver ? ' (elle remplace le Default existant)' : '') + ', puis votre copie personnalisée de ce concours est supprimée.')) return;
            call({ action: 'dev_publish', kind: kind, id: d.id }, true).then(function () { reset(); toast('Publié dans default/ : ' + d.name); refresh(); });
        } }));
        if (isOver) bar.appendChild(h('button', { class: 'vd-dev', text: 'Revenir au Default', title: 'Mode développeur : supprime votre copie personnalisée pour retrouver le Default de même identifiant', onclick: function () {
            if (!confirm('Supprimer votre copie personnalisée de « ' + d.name + ' » et revenir à la version Default ?')) return;
            call({ action: 'dev_revert', kind: kind, id: d.id }, true).then(function () { reset(); toast('Retour au Default : ' + d.name); refresh(); });
        } }));
    }
    /** Envoie une commande de pilotage (scène, pas, bandeau...) à un écran ou à tous. */
    function cmd(screen, c, args) { return call({ action: 'cmd', screen: screen, cmd: c, args: args || {} }); }

    /** Adapte un aperçu 1920x1080 à la largeur de son conteneur. */
    function scaleTo(box) {
        var st = box.firstChild;
        if (!st) return;
        st.style.transform = 'scale(' + (box.clientWidth / 1920) + ')';
    }

    /** Crée une zone d'aperçu (scène, cadre, calque) rendue avec un thème. */
    function previewBox(cls) {
        var box = h('div', { class: 'vd-prev ' + (cls || '') });
        var lw = h('div', { class: 'vd-layers-w' }, [h('div', { class: 'vd-layer' })]);
        var fr = h('div', { class: 'vd-frame' });
        var ovl = h('div', { class: 'vd-ovl' });
        var st = h('div', { class: 'vd-stage' }, [h('div', { class: 'vd-bg' }), lw, fr, ovl]);
        box.appendChild(st);
        /** Affiche (ou retire) un calque d'aperçu : bandeau ou horloge. */
        box._overlay = function (o) { ovl.innerHTML = ''; var def = o && VD.overlays[o.type]; if (!def) return; var e = VD.el('div'); def.render(e, o); ovl.appendChild(e); };
        /** Affiche un pas dans l'aperçu avec les variables du thème donné. */
        box._render = function (step, themeVars) {
            VD.applyTheme(st, themeVars);
            VD.applyFrame(st, lw, fr, box._frame);
            var layer = lw.firstChild;
            if (layer._destroy) { layer._destroy(); layer._destroy = null; }
            layer.innerHTML = '';
            if (!step) return;
            var def = VD.widgets[step.widget] || VD.widgets.display;
            try { def.render(layer, VD.withDefaults(def, step.options)); } catch (e) { layer.textContent = e.message; }
            scaleTo(box);
        };
        setTimeout(function () { scaleTo(box); }, 0);
        return box;
    }
    /**
     * Garde l'aperçu visible pendant le défilement sans masquer le formulaire : dès que la moitié de l'aperçu est masquée par le haut, il devient une petite vignette fixe en bas à gauche (un clic remonte à l'aperçu).
     *
     * @param {Element} box zone d'aperçu à remettre à l'échelle
     * @param {Element} el bloc contenant l'aperçu (et ses réglages)
     * @return {Element} conteneur à insérer dans la page
     */
    function floatPrev(box, el) {
        var ph = h('div', { class: 'vd-prev-ph' }, [el]);
        var on = false;
        function check() {
            if (!ph.isConnected) { window.removeEventListener('scroll', check, true); return; }
            var r = ph.getBoundingClientRect();
            var sc = document.getElementById('Content'), edge = sc ? sc.getBoundingClientRect().top : 0;
            var want = r.height > 0 && r.top + r.height / 2 < edge;    /* au moins la moitié de l'aperçu est masquée */
            if (want === on) return;
            on = want;
            if (on) { ph.style.height = r.height + 'px'; el.classList.add('vd-floating'); el.title = 'Cliquer pour remonter à l\'aperçu'; }
            else { el.classList.remove('vd-floating'); el.removeAttribute('title'); ph.style.height = ''; }
            scaleTo(box);
        }
        el.addEventListener('click', function () { if (on) ph.scrollIntoView({ block: 'start' }); });
        window.addEventListener('scroll', check, true);
        return ph;
    }
    /** Renvoie les variables d'un thème (le premier thème par défaut). */
    function themeVarsOf(id) { var t = byId(S.themes, id) || S.themes[0]; return t.vars; }

    /** Réaffiche l'onglet actif. */
    function refresh() {
        var bar = root.querySelector('.vd-tabs');
        if (!bar) build();
        Array.prototype.forEach.call(root.querySelectorAll('.vd-tab'), function (t) { t.classList.toggle('on', t.dataset.tab === tab); });
        ['screens', 'scenes', 'displays', 'banners', 'presets', 'themes', 'calib', 'transfer'].forEach(function (t) { root.querySelector('#vd-pane-' + t).style.display = (t === tab) ? '' : 'none'; });
        if (tab === 'screens') renderScreens();
        if (tab === 'scenes') renderScenes(false);
        if (tab === 'presets') renderPresets(false);
        if (tab === 'calib') renderCalib(); else calMireOff();
        VD.sampleOn = (tab === 'themes');
        VD.sampleFallback = (tab === 'scenes');
        if (tab === 'displays') renderDisplays(false);
        if (tab === 'banners') renderBanners(false);
        if (tab === 'themes') renderThemes(false);
        if (tab === 'transfer') { if (!xferBuilt) renderTransfer(); } else xferBuilt = false;
    }
    /** Construit la structure de la page : onglets et volets. */
    function build() {
        root.innerHTML = '';
        var tabs = h('div', { class: 'vd-tabs' }, [['screens', 'Écrans'], ['scenes', 'Scènes'], ['displays', 'Affichages personnalisés'], ['banners', 'Bandeaux'], ['presets', 'Presets'], ['themes', 'Thèmes'], ['calib', 'Calage écran'], ['transfer', 'Import / Export']].map(function (t) {
            return h('div', { class: 'vd-tab', 'data-tab': t[0], text: t[1], onclick: function () { tab = t[0]; refresh(); } });
        }));
        root.appendChild(tabs);
        ['screens', 'scenes', 'displays', 'banners', 'presets', 'themes', 'calib', 'transfer'].forEach(function (t) { root.appendChild(h('div', { id: 'vd-pane-' + t })); });
        buildScreensPane();
    }

    var KIND_LABEL = { presets: 'Presets', screens: 'Écrans (nom, thème, scène)', calib: 'Calage des écrans (taille et position)', scenes: 'Scènes', displays: 'Affichages personnalisés', banners: 'Bandeaux', themes: 'Thèmes' };
    var KIND_ORDER = ['themes', 'scenes', 'displays', 'banners', 'presets', 'screens', 'calib'];
    /** Libellé d'un calage d'écran (nom de l'écran et valeurs) pour les arbres d'export et d'import. */
    function calibItem(it) { return { id: it.id, name: (it.name || ('Écran ' + it.id)) + ' — largeur ' + it.sx + ' %, hauteur ' + it.sy + ' %, X ' + it.dx + ', Y ' + it.dy }; }
    var xferBuilt = false, xferBundle = null, xferFile = '';

    /** Arbre de cases à cocher par type d'élément, pour choisir ce qu'on exporte ou importe. */
    function selTree(itemsOf, badge) {
        var boxes = {}, wrap = h('div', { class: 'vd-xf-tree' });
        KIND_ORDER.forEach(function (k) {
            var list = itemsOf(k) || [];
            if (!list.length) return;
            boxes[k] = [];
            var all = h('input', { type: 'checkbox' });
            var body = h('div', { class: 'vd-xf-items' });
            var count = h('span', { class: 'vd-xf-n' });
            /** Met à jour le compteur et l'état de la case « tout cocher » du groupe. */
            function upd() {
                var n = boxes[k].filter(function (b) { return b.cb.checked; }).length;
                count.textContent = n + ' / ' + list.length;
                all.checked = n === list.length; all.indeterminate = n > 0 && n < list.length;
            }
            list.forEach(function (it) {
                var cb = h('input', { type: 'checkbox' });
                cb.checked = true; cb.addEventListener('change', upd);
                boxes[k].push({ id: it.id, cb: cb });
                var b = badge ? badge(k, it) : null;
                body.appendChild(h('label', { class: 'vd-xf-it' }, [cb, h('span', { text: ' ' + (it.name || it.id) }), b ? h('em', { class: 'vd-xf-b ' + b[1], text: b[0] }) : null]));
            });
            all.checked = true;
            all.addEventListener('change', function () { boxes[k].forEach(function (b) { b.cb.checked = all.checked; }); upd(); });
            var fold = h('span', { class: 'vd-xf-fold', text: '▾' });
            var head = h('div', { class: 'vd-xf-head' }, [all, h('strong', { text: ' ' + KIND_LABEL[k] + ' ' }), count, h('span', { style: 'flex:1' }), fold]);
            fold.addEventListener('click', function () { var c = body.style.display === 'none'; body.style.display = c ? '' : 'none'; fold.textContent = c ? '▾' : '▸'; });
            wrap.appendChild(h('div', { class: 'vd-xf-group' }, [head, body]));
            upd();
        });
        return {
            el: wrap,
            /** Renvoie les éléments cochés par type et leur nombre total. */
            selection: function () {
                var sel = {}, n = 0;
                Object.keys(boxes).forEach(function (k) { sel[k] = boxes[k].filter(function (b) { return b.cb.checked; }).map(function (b) { return b.id; }); n += sel[k].length; });
                return { sel: sel, n: n };
            }
        };
    }

    /* ---------- Onglet Calage : mire et réglage de la taille / position de la page sur le téléviseur ---------- */
    var calScreen = null, calVals = null, calTimer = null, calUi = {}, calAuto = {}, calRenew = null;
    /** Allume (ou change) la mire d'un écran. */
    function calMire(id, mode) { return call({ action: 'cmd', screen: id, cmd: 'mire', args: { mode: mode } }, true).catch(function () {}); }
    /** Éteint la mire des écrans où elle a été allumée automatiquement (en quittant l'onglet ou en changeant d'écran). */
    function calMireOff(onlyId) {
        Object.keys(calAuto).forEach(function (id) {
            if (onlyId !== undefined && String(onlyId) !== String(id)) return;
            delete calAuto[id];
            calMire(id, '');
        });
    }
    /* la mire s'éteint seule côté écran au bout de 20 minutes : on la renouvelle tant que l'onglet Calage est ouvert */
    setInterval(function () {
        if (tab !== 'calib' || !S || !calScreen) return;
        var sc = byId(S.screens, calScreen);
        if (sc && sc.mire) calMire(calScreen, sc.mire);
    }, 4 * 60000);
    /* fermeture de la régie : on éteint les mires allumées automatiquement */
    window.addEventListener('pagehide', function () {
        Object.keys(calAuto).forEach(function (id) {
            try { fetch(API, { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'cmd', screen: id, cmd: 'mire', args: { mode: '' } }) }); } catch (e) {}
        });
    });

    /** Calage affiché pour un écran : en direct (non enregistré) sinon enregistré dans le concours, sinon neutre. */
    function calOf(sc) { return Object.assign({ sx: 100, sy: 100, dx: 0, dy: 0 }, (S.calib_saved || {})[sc.id] || {}, sc.calib || {}); }

    /** Affiche l'onglet Calage. */
    function renderCalib() {
        var pane = root.querySelector('#vd-pane-calib');
        pane.innerHTML = '';
        calUi = {};
        if (!S.screens.length) { pane.appendChild(h('p', { text: 'Aucun écran.' })); return; }
        if (!calScreen || !byId(S.screens, calScreen)) calScreen = S.screens[0].id;
        var sc = byId(S.screens, calScreen);
        calVals = calOf(sc);
        var linked = h('input', { type: 'checkbox', checked: 'checked' });
        var status = h('span', { class: 'vd-cal-status' });
        var pad = h('select', {}, [['1', '1 px'], ['5', '5 px'], ['20', '20 px']].map(function (o) { return h('option', { value: o[0], text: o[1] }); }));

        /** Met à jour l'indication « enregistré / modifié ». */
        function updStatus() {
            var cur = byId(S.screens, calScreen), saved = (S.calib_saved || {})[calScreen];
            mireBtn.textContent = cur && cur.mire ? '🎯 Masquer la mire' : '🎯 Afficher la mire';
            mireBtn.className = cur && cur.mire ? 'on' : '';
            status.className = 'vd-cal-status ' + (cur && cur.calib ? 'dirty' : 'ok');
            status.textContent = cur && cur.calib ? '● Modifié, non enregistré'
                : (saved ? '✓ Enregistré dans le concours (largeur ' + saved.sx + ' %, hauteur ' + saved.sy + ' %, X ' + saved.dx + ', Y ' + saved.dy + ')' : 'Aucun calage enregistré (valeurs par défaut)');
        }
        /** Envoie le calage en direct à l'écran (légèrement différé pour ne pas inonder le serveur pendant un glissement). */
        function send() {
            clearTimeout(calTimer);
            calTimer = setTimeout(function () { call({ action: 'cmd', screen: calScreen, cmd: 'calib', args: calVals }, true).then(updStatus).catch(function () {}); }, 120);
        }
        /** Affiche les valeurs courantes dans les champs. */
        function showVals() { Object.keys(calUi).forEach(function (k) { calUi[k].num.value = calVals[k]; calUi[k].rng.value = calVals[k]; }); }
        /** Modifie une valeur (bornée), en la liant à l'autre échelle si demandé, puis l'envoie à l'écran. */
        function setVal(k, v) {
            var d = calUi[k], n = parseFloat(v);
            if (isNaN(n)) return;
            n = Math.max(d.min, Math.min(d.max, n));
            n = d.step < 1 ? Math.round(n * 10) / 10 : Math.round(n);
            calVals[k] = n;
            if (linked.checked && (k === 'sx' || k === 'sy')) calVals[k === 'sx' ? 'sy' : 'sx'] = n;
            showVals(); send();
        }
        /** Ligne de réglage : boutons -grand / -petit, champ numérique, +petit / +grand et curseur. */
        function ctl(label, k, min, max, step, unit, small, big) {
            var num = h('input', { type: 'number', min: min, max: max, step: step, value: calVals[k], onchange: function () { setVal(k, num.value); } });
            var rng = h('input', { type: 'range', min: min, max: max, step: step, value: calVals[k], oninput: function () { setVal(k, rng.value); } });
            calUi[k] = { num: num, rng: rng, min: min, max: max, step: step };
            function b(t, d) { return h('button', { text: t, onclick: function () { setVal(k, calVals[k] + d); } }); }
            return h('div', { class: 'vd-cal-row' }, [h('label', { text: label }), b('−' + big, -big), b('−' + small, -small), num, h('span', { text: unit }), b('+' + small, small), b('+' + big, big), rng]);
        }
        function nudge(k, sign) { setVal(k, calVals[k] + sign * parseInt(pad.value, 10)); }

        var scSel = h('select', { onchange: function () { calMireOff(calScreen); calScreen = scSel.value; renderCalib(); } }, S.screens.map(function (x) { return h('option', { value: x.id, text: x.name || ('Écran ' + x.id), selected: String(x.id) === String(calScreen) ? 'selected' : null }); }));
        var mireSel = h('select', { onchange: function () {
                var cur = byId(S.screens, calScreen);
                if (cur && cur.mire) calMire(calScreen, mireSel.value).then(updStatus);   /* mire affichée : on change de type en direct */
            } },
            [['simple', 'Simple (fond blanc contrasté)'], ['full', 'Complète (fond sombre, quadrillage)'], ['light', 'Légère (transparente, sur la page affichée)']].map(function (o) { return h('option', { value: o[0], text: o[1], selected: (sc.mire || 'simple') === o[0] ? 'selected' : null }); }));
        /* bouton qui affiche ou masque la mire sur l'écran choisi */
        var mireBtn = h('button', { onclick: function () {
            var cur = byId(S.screens, calScreen);
            if (cur && cur.mire) { delete calAuto[calScreen]; calMire(calScreen, '').then(updStatus); }
            else { calAuto[calScreen] = true; calMire(calScreen, mireSel.value).then(updStatus); }
        } });

        pane.appendChild(h('div', { class: 'vd-panel' }, [
            h('h3', { text: 'Calage de l\'écran sur le téléviseur' }),
            h('p', { class: 'vd-xf-help', text: 'Affiche la mire sur l\'écran choisi, puis ajuste la taille et la position jusqu\'à voir en entier les équerres des quatre angles, les repères du milieu des côtés et un cercle bien rond. Les réglages sont appliqués en direct (environ 1 seconde) ; « Enregistrer dans le concours » les conserve pour ce concours. Le cadre magenta pointillé marque la limite de la fenêtre du navigateur (il n\'est pas déplacé par le calage).' }),
            h('div', { class: 'vd-cal-row' }, [h('label', { text: 'Écran' }), scSel, status]),
            h('div', { class: 'vd-cal-row' }, [h('label', { text: 'Mire' }), mireSel, mireBtn]),
            ctl('Largeur de la page', 'sx', 50, 150, 0.1, '%', 0.5, 5),
            ctl('Hauteur de la page', 'sy', 50, 150, 0.1, '%', 0.5, 5),
            h('div', { class: 'vd-cal-row' }, [h('label', { text: '' }), h('label', { class: 'vd-chk' }, [linked, ' lier la largeur et la hauteur (conserve les proportions)'])]),
            ctl('Position horizontale', 'dx', -960, 960, 1, 'px', 1, 10),
            ctl('Position verticale', 'dy', -960, 960, 1, 'px', 1, 10),
            h('div', { class: 'vd-cal-row' }, [h('label', { text: 'Déplacer' }),
                h('button', { text: '◀', title: 'Vers la gauche', onclick: function () { nudge('dx', -1); } }),
                h('button', { text: '▲', title: 'Vers le haut', onclick: function () { nudge('dy', -1); } }),
                h('button', { text: '▼', title: 'Vers le bas', onclick: function () { nudge('dy', 1); } }),
                h('button', { text: '▶', title: 'Vers la droite', onclick: function () { nudge('dx', 1); } }),
                h('span', { text: 'par pas de' }), pad]),
            h('div', { class: 'vd-cal-row vd-cal-actions' }, [
                h('button', { class: 'pri', text: 'Enregistrer', title: 'Enregistrer', onclick: function () {
                    call({ action: 'calib_save', id: calScreen, calib: calVals }, true).then(function () { toast('Calage enregistré dans le concours'); updStatus(); }).catch(function () {});
                } }),
                h('button', { text: 'Annuler', title: 'Annuler les modifications', onclick: function () {
                    call({ action: 'cmd', screen: calScreen, cmd: 'calib', args: { clear: true } }, true).then(function () { calVals = calOf(byId(S.screens, calScreen)); showVals(); updStatus(); }).catch(function () {});
                } }),
                h('button', { text: 'Réinitialiser (100 %, 0, 0)', onclick: function () { calVals = { sx: 100, sy: 100, dx: 0, dy: 0 }; showVals(); send(); } }),
                h('button', { text: 'Appliquer à tous les écrans', title: 'Appliquer à tous les écrans', onclick: function () {
                    if (confirm('Appliquer ces valeurs à tous les écrans ?')) call({ action: 'cmd', screen: 'all', cmd: 'calib', args: calVals }, true).then(function () { toast('Valeurs appliquées à tous les écrans (non enregistrées)'); updStatus(); }).catch(function () {});
                } })
            ])
        ]));
        updStatus();
    }

    /** Affiche l'onglet Import / Export. */
    function renderTransfer() {
        var pane = root.querySelector('#vd-pane-transfer');
        pane.innerHTML = '';
        xferBuilt = true;

        var tree = selTree(function (k) {
            if (k === 'calib') return Object.keys(S.calib_saved || {}).map(function (id) { var c = S.calib_saved[id], sc = byId(S.screens, id); return calibItem({ id: id, name: sc ? sc.name : '', sx: c.sx, sy: c.sy, dx: c.dx, dy: c.dy }); });
            return (S[k] || []).filter(function (x) { return !x.default; });
        });
        var exp = h('div', { class: 'vd-panel' }, [
            h('h3', { text: 'Exporter' }),
            h('p', { class: 'vd-xf-help', text: 'Sauvegarde dans un fichier la configuration cochée (tout ou partie). Les images téléversées utilisées par les éléments sont incluses. L\'état en cours des écrans (page noire, bandeau affiché…) n\'est pas exporté.' }),
            tree.el,
            h('div', { class: 'vd-row' }, [h('button', { class: 'pri', text: '⬇ Télécharger la sauvegarde', onclick: function () {
                var s = tree.selection();
                if (!s.n) { toast('Cochez au moins un élément', true); return; }
                fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify({ action: 'export', selection: s.sel }) })
                    .then(function (r) { return r.json().then(function (j) { if (!r.ok || j.status !== 'ok') throw new Error(j.message || 'Erreur'); return j; }); })
                    .then(function (j) {
                        var d = new Date(), p = function (x) { return (x < 10 ? '0' : '') + x; };
                        var name = 'videodirector_' + d.getFullYear() + p(d.getMonth() + 1) + p(d.getDate()) + '_' + p(d.getHours()) + p(d.getMinutes()) + '.json';
                        var a = document.createElement('a');
                        a.href = URL.createObjectURL(new Blob([JSON.stringify(j.bundle, null, 1)], { type: 'application/json' }));
                        a.download = name; document.body.appendChild(a); a.click();
                        setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
                        toast('Sauvegarde téléchargée (' + s.n + ' élément' + (s.n > 1 ? 's' : '') + ')');
                    }).catch(function (e) { toast(e.message, true); });
            } })])
        ]);

        var imp = h('div', { class: 'vd-panel' }, [h('h3', { text: 'Importer' })]);
        var impBody = h('div');
        var file = h('input', { type: 'file', accept: '.json,application/json' });
        file.addEventListener('change', function () {
            var f = file.files && file.files[0];
            if (!f) return;
            var rd = new FileReader();
            rd.onload = function () {
                try {
                    var b = JSON.parse(rd.result);
                    if (!b || b.format !== 'videodirector-config' || !b.items) throw new Error('Ce fichier n\'est pas une sauvegarde VideoDirector');
                    xferBundle = b; xferFile = f.name; showImport();
                } catch (e) { xferBundle = null; impBody.innerHTML = ''; toast(e.message || 'Fichier illisible', true); }
            };
            rd.readAsText(f);
        });
        imp.appendChild(h('p', { class: 'vd-xf-help', text: 'Choisissez un fichier exporté depuis la régie, puis cochez ce que vous voulez récupérer.' }));
        imp.appendChild(h('div', { class: 'vd-row' }, [file]));
        imp.appendChild(impBody);

        var resetChecks = {};
        var resetBox = h('div', { class: 'vd-xf-reset' }, [
            h('h3', { text: 'Réinitialiser' }),
            h('p', { class: 'vd-xf-help', text: 'Supprime, pour ce concours, les éléments personnalisés des types cochés : seuls les éléments Default (dossier default/ du module) restent. Pour les écrans, la configuration par défaut est restaurée.' }),
            h('div', { class: 'vd-xf-kinds' }, KIND_ORDER.map(function (k) {
                var cb = h('input', { type: 'checkbox' });
                cb.checked = true; resetChecks[k] = cb;
                return h('label', { class: 'vd-chk' }, [cb, ' ' + KIND_LABEL[k]]);
            })),
            h('div', { class: 'vd-row' }, [h('button', { class: 'dng', text: '↺ Réinitialiser la configuration', onclick: function () {
                var kinds = KIND_ORDER.filter(function (k) { return resetChecks[k].checked; });
                if (!kinds.length) { toast('Cochez au moins un type', true); return; }
                if (!confirm('Supprimer les éléments personnalisés de ce concours : ' + kinds.map(function (k) { return KIND_LABEL[k].replace(/ \(.*\)/, ''); }).join(', ') + ' ?\n\nVos copies personnalisées de ces types seront SUPPRIMÉES (les éléments Default restent). Pensez à exporter une sauvegarde avant.')) return;
                call({ action: 'reset', kinds: kinds }).then(function () { toast('Configuration réinitialisée'); xferBundle = null; renderTransfer(); });
            } })])
        ]);
        imp.appendChild(resetBox);

        /** Affiche le contenu du fichier choisi et les options d'import. */
        function showImport() {
            impBody.innerHTML = '';
            var b = xferBundle;
            var itree = selTree(function (k) { return k === 'calib' ? (b.items.calib || []).map(calibItem) : b.items[k]; }, function (k, it) {
                var exists = k === 'calib' ? !!(S.calib_saved || {})[it.id] : (k === 'screens' ? !!byId(S.screens, it.id) : !!byId(S[k], it.id));
                return exists ? ['existe déjà', 'ex'] : ['nouveau', 'new'];
            });
            var nImg = b.media ? Object.keys(b.media).length : 0;
            var mode = h('select', {}, [h('option', { value: 'replace', text: 'Remplacer les éléments qui existent déjà' }), h('option', { value: 'skip', text: 'Conserver les éléments existants (n\'ajouter que les nouveaux)' })]);
            var prune = h('input', { type: 'checkbox' });
            impBody.appendChild(h('p', { class: 'vd-xf-help', text: 'Fichier : ' + xferFile + (b.exported_at ? ' — exporté le ' + new Date(b.exported_at).toLocaleString('fr-FR') : '') + (nImg ? ' — ' + nImg + ' image(s) incluse(s)' : '') }));
            impBody.appendChild(itree.el);
            impBody.appendChild(h('div', { class: 'vd-row' }, [h('label', { text: 'Si un élément existe déjà' }), mode]));
            impBody.appendChild(h('div', { class: 'vd-row' }, [h('label', { class: 'vd-chk' }, [prune, ' Supprimer aussi les éléments existants absents du fichier (restauration complète des types cochés ; les écrans ne sont jamais supprimés)'])]));
            impBody.appendChild(h('div', { class: 'vd-row' }, [h('button', { class: 'pri', text: '⬆ Importer la sélection', onclick: function () {
                var s = itree.selection();
                if (!s.n) { toast('Cochez au moins un élément', true); return; }
                if (prune.checked && !confirm('Les éléments existants (des types cochés) qui ne sont pas dans la sélection seront SUPPRIMÉS. Continuer ?')) return;
                call({ action: 'import', bundle: b, selection: s.sel, mode: mode.value, prune: prune.checked }).then(function (j) {
                    var c = j.counts || {};
                    toast('Import terminé : ' + (c.added || 0) + ' ajouté(s), ' + (c.replaced || 0) + ' remplacé(s)' + (c.skipped ? ', ' + c.skipped + ' ignoré(s)' : '') + (c.deleted ? ', ' + c.deleted + ' supprimé(s)' : ''));
                    xferBundle = null; file.value = ''; renderTransfer();
                });
            } }), h('button', { text: 'Annuler', onclick: function () { xferBundle = null; file.value = ''; impBody.innerHTML = ''; } })]));
        }
        if (xferBundle) showImport();

        pane.appendChild(h('div', { class: 'vd-xf-cols' }, [exp, imp]));
    }

    /** Construit la barre d'outils de l'onglet Écrans (ajout, actions groupées, vue). */
    function buildScreensPane() {
        var pane = root.querySelector('#vd-pane-screens');
        var allScene = h('select', { id: 'vd-all-scene' });
        pane.appendChild(h('div', { class: 'vd-bar' }, [
            h('button', { class: 'pri', text: '+ Ajouter un écran', onclick: function () { call({ action: 'screen_add' }); } }),
            h('span', { text: 'Tous les écrans :' }),
            allScene,
            h('button', { text: 'Lancer la scène', onclick: function () { if (allScene.value) cmd('all', 'scene', { scene_id: allScene.value }); } }),
            h('button', { text: '↻ Rafraîchir tous les écrans', onclick: function () { if (confirm('Recharger la page de tous les écrans ?')) cmd('all', 'refresh').then(function () { toast('Rafraîchissement envoyé'); }); } }),
            h('button', { text: '⏻ Tout éteindre', title: 'Page noire sur tous les écrans', onclick: function () { if (confirm('Éteindre (page noire) tous les écrans ?')) cmd('all', 'blank', { on: true }); } }),
            h('button', { text: '⏻ Tout rallumer', onclick: function () { cmd('all', 'blank', { on: false }); } }),
            h('span', { class: 'vd-hint', text: 'Chaque écran = une URL ; plusieurs téléviseurs peuvent ouvrir la même URL.' }),
            h('span', { style: 'flex:1' }),
            h('span', { text: 'Vue :' }),
            viewBtn.cards = h('button', { text: '▤ Cartes', onclick: function () { setView('cards'); } }),
            viewBtn.mosaic = h('button', { text: '▦ Mosaïque', onclick: function () { setView('mosaic'); } })
        ]));
        pane.appendChild(h('div', { class: 'vd-bar vd-presetbar', id: 'vd-presetbar' }));
        pane.appendChild(h('div', { class: 'vd-grid', id: 'vd-grid' }));
        mosGrid = h('div', { class: 'vd-mos-grid' });
        mosPanel = h('div', { class: 'vd-mos-panel vd-card' });
        pane.appendChild(h('div', { class: 'vd-mosaic', id: 'vd-mosaic' }, [mosGrid, mosPanel]));
    }

    /** Signature d'une liste d'options, pour ne reconstruire un menu que s'il a changé. */
    function optionsSig(list) { return list.map(function (x) { return x.id + ':' + x.name; }).join('|'); }
    /** Remplit un menu déroulant avec une liste d'éléments et sélectionne une valeur. */
    function fillSelect(sel, list, value, withEmpty) {
        var sig = (withEmpty ? '-|' : '') + optionsSig(list);
        if (sel._sig !== sig) {
            sel.innerHTML = '';
            if (withEmpty) sel.appendChild(h('option', { value: '', text: '— aucune —' }));
            list.forEach(function (x) { sel.appendChild(h('option', { value: x.id, text: x.name })); });
            sel._sig = sig;
        }
        if (document.activeElement !== sel) sel.value = value;
    }

    var viewBtn = {}, mosGrid, mosPanel, selScreen = null, panelFor = null;
    var view = (function () { try { return localStorage.getItem('vd_view') === 'mosaic' ? 'mosaic' : 'cards'; } catch (e) { return 'cards'; } })();
    /** Choisit la vue des écrans (cartes ou mosaïque) et la mémorise. */
    function setView(v) { view = v; try { localStorage.setItem('vd_view', v); } catch (e) {} renderScreens(); }
    /** Dispose les écrans dans la vue choisie (grille de cartes, ou mosaïque et panneau d'édition). */
    function layoutScreens() {
        var grid = root.querySelector('#vd-grid'), mos = root.querySelector('#vd-mosaic');
        var mosaic = view === 'mosaic';
        root.classList.toggle('vd-is-mosaic', mosaic);
        if (!mosaic) S.screens.forEach(function (sc) { if (cards[sc.id]) cards[sc.id].bAll.checked = false; });
        grid.style.display = mosaic ? 'none' : ''; mos.style.display = mosaic ? '' : 'none';
        viewBtn.cards.className = mosaic ? '' : 'on'; viewBtn.mosaic.className = mosaic ? 'on' : '';
        if (!byId(S.screens, selScreen)) selScreen = S.screens.length ? S.screens[0].id : null;
        var n = S.screens.length;
        mosGrid.style.gridTemplateColumns = 'repeat(' + (n <= 1 ? 1 : n <= 4 ? 2 : n <= 9 ? 3 : 4) + ', 1fr)';
        S.screens.forEach(function (sc) {
            var c = cards[sc.id];
            var want = mosaic ? 'tile' : 'card';
            if (c.placed !== want) {
                if (want === 'tile') { c.tile.insertBefore(c.prev, c.tile.firstChild); mosGrid.appendChild(c.tile); }
                else {
                    if (c.headEl.parentNode !== c.el) c.el.insertBefore(c.headEl, c.el.firstChild);
                    if (c.ctrl.parentNode !== c.el) c.el.appendChild(c.ctrl);
                    c.el.insertBefore(c.prev, c.ctrl); root.querySelector('#vd-grid').appendChild(c.el); c.tile.remove(); }
                c.placed = want;
            }
            if (mosaic) c.tile.classList.toggle('sel', sc.id === selScreen);
        });
        if (mosaic) {
            if (panelFor !== selScreen || mosPanel.childNodes.length === 0) {
                while (mosPanel.firstChild) mosPanel.removeChild(mosPanel.firstChild);
                var c = cards[selScreen];
                if (c) { mosPanel.appendChild(c.headEl); mosPanel.appendChild(c.ctrl); }
                panelFor = selScreen;
            }
        } else {
            S.screens.forEach(function (sc) { var c = cards[sc.id]; if (c.headEl.parentNode !== c.el) { c.el.insertBefore(c.headEl, c.el.firstChild); } if (c.ctrl.parentNode !== c.el) c.el.appendChild(c.ctrl); });
            panelFor = null;
        }
    }

    /** Applique un preset (une scène par écran, en une seule fois). */
    function applyPreset(p) {
        call({ action: 'preset_apply', id: p.id }).then(function (j) { toast('Preset « ' + p.name + ' » appliqué (' + j.applied + ' écran' + (j.applied > 1 ? 's' : '') + ')'); });
    }
    /** Reconstruit la zone des presets (un bouton par preset) si la liste a changé. */
    function renderPresetBar() {
        var bar = root.querySelector('#vd-presetbar'), list = S.presets || [];
        var sig = list.map(function (p) { return p.id + ':' + p.name; }).join('|');
        if (bar._sig === sig) return;
        bar._sig = sig; bar.innerHTML = '';
        bar.appendChild(h('b', { text: 'Presets :' }));
        if (!list.length) bar.appendChild(h('span', { class: 'vd-hint', text: 'Aucun preset — à créer dans l\'onglet Presets.' }));
        list.forEach(function (p) { bar.appendChild(h('button', { class: 'pri', title: 'Appliquer le preset', text: '▶ ' + p.name, onclick: function () { applyPreset(p); } })); });
    }

    /** Affiche ou met à jour tous les écrans. */
    function renderScreens() {
        renderPresetBar();
        fillSelect(root.querySelector('#vd-all-scene'), S.scenes, S.scenes.length ? S.scenes[0].id : '', false);
        var grid = root.querySelector('#vd-grid');
        var ids = {};
        S.screens.forEach(function (sc) {
            ids[sc.id] = true;
            if (!cards[sc.id]) { cards[sc.id] = makeCard(sc); }
            updateCard(cards[sc.id], sc);
        });
        Object.keys(cards).forEach(function (id) { if (!ids[id]) { cards[id].el.remove(); cards[id].tile.remove(); delete cards[id]; if (panelFor == id) panelFor = null; } });
        layoutScreens();
    }

    /** Crée la carte d'un écran : aperçu et bloc de contrôle. */
    function makeCard(sc) {
        var c = { id: sc.id };
        var url = location.origin + VD_BASE + 'player.php?s=' + sc.id;
        c.dot = h('span', { class: 'vd-dot' });
        c.name = h('input', { type: 'text', onchange: function () { call({ action: 'screen_update', id: sc.id, name: c.name.value }); } });
        c.prev = h('div', { class: 'vd-prev' }, [h('iframe', { src: VD_BASE + 'player.php?s=' + sc.id + '&preview=1', tabindex: '-1' })]);
        c.scene = h('select', { onchange: function () { cmd(sc.id, 'scene', { scene_id: c.scene.value }); } });
        c.theme = h('select', { onchange: function () { call({ action: 'screen_update', id: sc.id, theme_id: c.theme.value }); } });
        c.info = h('span', { class: 'vd-hint' });
        c.hold = h('button', { onclick: function () { cmd(sc.id, c.held ? 'resume' : 'hold'); } });
        c.bSel = h('select', { onchange: function () {
            var b = byId(S.banners || [], c.bSel.value);
            if (b) { c.bText.value = b.text; c.bPos.value = b.position; }
        } });
        c.bText = h('input', { type: 'text', placeholder: 'Message du bandeau…', style: 'flex:1;min-width:0' });
        c.bPos = h('select', {}, [['bottom', 'Bas'], ['middle', 'Milieu'], ['top', 'Haut'], ['full', 'Plein écran']].map(function (p) { return h('option', { value: p[0], text: p[1] }); }));
        c.bAuto = h('input', { type: 'number', min: 0, max: 3600, value: 0, style: 'width:64px', title: 'Masquage automatique après ce nombre de secondes ; 0 = masquage manuel' });
        c.bBtn = h('button', { onclick: function () {
            var t = c.bText.value.trim();
            if (t) cmd(c.bAll.checked ? 'all' : sc.id, 'overlay_set', { overlay: { id: 'banner', type: 'banner', banner_id: c.bSel.value, text: t, position: c.bPos.value, auto_hide: Math.max(0, +c.bAuto.value || 0) } });
        } });
        c.bOff = h('button', { text: 'Retirer', onclick: function () { cmd(c.bAll.checked ? 'all' : sc.id, 'overlay_clear', { id: 'banner' }); } });
        c.bAll = h('input', { type: 'checkbox' });
        c.bAllLbl = h('label', { class: 'vd-chk vd-mos-only', title: 'Afficher / mettre à jour / retirer le bandeau sur tous les écrans à la fois' }, [c.bAll, ' sur tous les écrans']);
        c.cPos = h('select', {}, [['top-right', 'Haut droite'], ['top-left', 'Haut gauche'], ['top-center', 'Haut centre'], ['bottom-right', 'Bas droite'], ['bottom-left', 'Bas gauche'], ['bottom-center', 'Bas centre']].map(function (p) { return h('option', { value: p[0], text: p[1] }); }));
        c.cDate = h('input', { type: 'checkbox', checked: true });
        c.cTime = h('input', { type: 'checkbox', checked: true });
        c.cSec = h('input', { type: 'checkbox' });
        c.cBtn = h('button', { onclick: function () {
            if (c.cActive) cmd(sc.id, 'overlay_clear', { id: 'clock' });
            else cmd(sc.id, 'overlay_set', { overlay: { id: 'clock', type: 'clock', position: c.cPos.value, show_date: c.cDate.checked, show_time: c.cTime.checked || !c.cDate.checked, seconds: c.cSec.checked } });
        } });
        c.headEl = h('div', { class: 'vd-card-head' }, [c.dot, c.name, h('label', { class: 'vd-hint', text: 'Thème' }), c.theme,
                h('button', { class: 'dng', text: '✕', title: 'Supprimer cet écran', onclick: function () { if (confirm('Supprimer cet écran ?')) call({ action: 'screen_delete', id: sc.id }); } })]);
        c.ctrl = h('div', {}, [
            h('div', { class: 'vd-url' }, [h('a', { href: url, target: '_blank', text: url }), ' ',
                h('button', { text: 'Copier', onclick: function () { navigator.clipboard && navigator.clipboard.writeText(url); toast('URL copiée'); } })]),
            h('div', { class: 'vd-row' }, [h('label', { text: 'Scène' }), c.scene, c.info]),
            h('div', { class: 'vd-row' }, [h('label', { text: 'Affichage' }), c.power = h('button', { onclick: function () { cmd(sc.id, 'blank', { on: !c.off }); } })]),
            h('div', { class: 'vd-row' }, [h('label', { text: 'Contrôle' }),
                h('button', { text: '⏮', title: 'Pas précédent', onclick: function () { cmd(sc.id, 'prev'); } }),
                c.hold,
                h('button', { text: '⏭', title: 'Pas suivant', onclick: function () { cmd(sc.id, 'next'); } }),
                h('button', { text: '↺', title: 'Recommencer la scène', onclick: function () { cmd(sc.id, 'restart'); } }),
                h('button', { text: '↻ Rafraîchir', title: 'Recharge la page de cet écran', onclick: function () { cmd(sc.id, 'refresh').then(function () { toast('Rafraîchissement envoyé'); }); } })]),
            c.podRow = h('div', { class: 'vd-row vd-pod' }, [h('label', { text: 'Podium' }),
                h('button', { text: '◀', title: 'Masquer la dernière marche', onclick: function () { cmd(sc.id, 'reveal', { mode: 'prev' }); } }),
                h('button', { class: 'pri', text: 'Révéler ▶', title: 'Marche suivante', onclick: function () { cmd(sc.id, 'reveal', { mode: 'next' }); } }),
                h('button', { text: 'Tout', title: 'Révéler tout le podium', onclick: function () { cmd(sc.id, 'reveal', { mode: 'all', cycle: podCycle(sc) }); } }),
                h('button', { text: 'RAZ', title: 'Masquer tout', onclick: function () { cmd(sc.id, 'reveal', { mode: 'reset' }); } })]),
            h('div', { class: 'vd-row vd-banrow' }, [h('label', { text: 'Bandeau' }), c.bSel, c.bPos, h('span', { class: 'vd-hint', text: 'Timer (s)', title: 'Masquage automatique après ce nombre de secondes ; 0 = masquage manuel' }), c.bAuto]),
            h('div', { class: 'vd-row vd-banmsg' }, [c.bText, c.bBtn, c.bOff]),
            h('div', { class: 'vd-row vd-mos-only' }, [h('label', { text: '' }), c.bAllLbl]),
            h('div', { class: 'vd-row vd-clockrow' }, [h('label', { text: 'Date / heure' }), c.cPos,
                h('label', { class: 'vd-chk' }, [c.cDate, ' date']), h('label', { class: 'vd-chk' }, [c.cTime, ' heure']), h('label', { class: 'vd-chk' }, [c.cSec, ' sec.']), c.cBtn]),
            h('div', { class: 'vd-row vd-perfrow' }, [
                c.lite = h('button', { onclick: function () { cmd(sc.id, 'lite', { on: !c.liteOn }); } }),
                c.compat = h('button', { onclick: function () { cmd(sc.id, 'compat', { on: !c.compatOn }); } }),
                c.legacy = h('button', { onclick: function () { cmd(sc.id, 'legacy', { on: !c.legacyOn }); } })])
        ]);
        c.el = h('div', { class: 'vd-card' }, [c.headEl, c.prev, c.ctrl]);
        c.tdot = h('span', { class: 'vd-dot' });
        c.tname = h('span', { class: 'vd-tile-name' });
        c.tile = h('div', { class: 'vd-tile', onclick: function () { selScreen = sc.id; layoutScreens(); } }, [
            h('div', { class: 'vd-tile-bar' }, [c.tdot, c.tname])]);
        c.placed = 'card';
        addToGrid(c);
        new ResizeObserver(function () { c.prev.firstChild.style.transform = 'scale(' + (c.prev.clientWidth / 1920) + ')'; }).observe(c.prev);
        return c;
    }

    /** Ajoute la carte d'un écran dans la grille. */
    function addToGrid(c) { root.querySelector('#vd-grid').appendChild(c.el); }

    /** Met à jour la carte d'un écran d'après l'état (scène, thème, calques, boutons). */
    function updateCard(c, sc) {
        c.sc = sc;
        if (document.activeElement !== c.name) c.name.value = sc.name;
        fillSelect(c.scene, S.scenes, sc.scene_id, true);
        fillSelect(c.theme, S.themes, sc.theme_id, false);
        c.off = !!sc.blank;
        c.liteOn = !!sc.lite;
        c.lite.textContent = c.liteOn ? '⚡ Mode lite : activé' : '⚡ Mode lite';
        c.lite.className = c.liteOn ? 'on' : '';
        c.lite.title = 'Navigateur peu puissant';
        c.compatOn = !!sc.compat;
        c.compat.textContent = c.compatOn ? '🧓 Mode compatible : activé' : '🧓 Mode compatible';
        c.compat.className = c.compatOn ? 'on' : '';
        c.compat.title = 'Navigateur ancien';
        c.legacyOn = !!sc.legacy;
        c.legacy.textContent = c.legacyOn ? '🕰 Mode legacy : activé' : '🕰 Mode legacy';
        c.legacy.className = c.legacyOn ? 'on' : '';
        c.legacy.title = 'Internet Explorer 11';
        c.power.textContent = c.off ? '⏻ Rallumer l\'écran' : '⏻ Éteindre l\'écran';
        c.power.className = c.off ? 'dng on' : '';
        c.tile.classList.toggle('off', c.off);
        c.tname.textContent = sc.name + (c.off ? '  ·  ÉTEINT' : '');
        c.held = sc.hold !== null;
        c.hold.textContent = c.held ? '▶ Reprendre' : '⏸ Figer';
        c.hold.className = c.held ? 'on' : '';
        var ban = byId(sc.overlays || [], 'banner');
        if (ban && ban.until && +ban.until <= srvNow()) ban = null;   /* masqué automatiquement */
        c.bActive = !!ban;
        var bl = S.banners || [], bsig = bl.map(function (x) { return x.id + ':' + x.name; }).join('|');
        if (c.bSel._sig !== bsig) { c.bSel.innerHTML = ''; c.bSel.appendChild(h('option', { value: '', text: 'Message libre' })); bl.forEach(function (x) { c.bSel.appendChild(h('option', { value: x.id, text: x.name })); }); c.bSel._sig = bsig; }
        if (ban && document.activeElement !== c.bText && document.activeElement !== c.bSel) {
            if (c.bShown !== ban.text + '|' + ban.banner_id) { c.bText.value = ban.text || ''; c.bSel.value = ban.banner_id || ''; c.bPos.value = ban.position || 'bottom'; c.bAuto.value = ban.auto_hide || 0; c.bShown = ban.text + '|' + ban.banner_id; }
        } else if (!ban) c.bShown = null;
        c.bBtn.textContent = ban ? 'Mettre à jour' : 'Afficher';
        c.bBtn.className = 'pri';
        c.bOff.style.display = ban ? '' : 'none';
        var clk = byId(sc.overlays || [], 'clock');
        c.cActive = !!clk;
        c.cBtn.textContent = clk ? 'Retirer' : 'Afficher';
        c.cBtn.className = clk ? 'on' : 'pri';
        c.dot.className = 'vd-dot' + (isOnline(sc.id) ? ' on' : '');
        c.dot.title = clientsLabel(sc.id);
        c.tdot.className = c.dot.className; c.tdot.title = c.dot.title;
        updateInfo(c);
    }

    /** Nombre de marches d'un cycle de révélation du podium pour l'écran. */
    function podCycle(sc) {
        var scene = byId(S.scenes, sc.scene_id); if (!scene) return 4;
        var stp = VD.activeSteps(scene)[VD.currentStep(scene, sc, srvNow())]; if (!stp) return 4;
        var o = stp.options || {};
        return (o.mixed === 'pair' && o.mixed_reveal === 'sequential' ? 6 : 3) + 1;
    }
    /** Texte d'info-bulle de la pastille : liste des clients connectés (adresse IP et navigateur). */
    function clientsLabel(id) {
        var l = isOnline(id) ? (clients[id] || []) : [];
        if (!l.length) return isOnline(id) ? 'Écran connecté' : 'Aucun écran connecté';
        return l.length + ' client' + (l.length > 1 ? 's' : '') + ' connecté' + (l.length > 1 ? 's' : '') + ' :\n' + l.map(function (c) { return '• ' + (c.host ? c.host + ' · ' : '') + c.ip + (c.ua ? ' (' + c.ua + ')' : ''); }).join('\n');
    }
    /** Indique si un écran s'est connecté récemment. */
    function isOnline(id) { return seen[id] && (srvNow() / 1000 - seen[id]) < 15; }
    /** Met à jour l'état de connexion et l'avancement du pas d'une carte. */
    function updateInfo(c) {
        var sc = c.sc, scene = byId(S.scenes, sc.scene_id);
        var act = VD.activeSteps(scene);
        if (!scene || !act.length) { c.info.textContent = scene ? (scene.steps.length ? 'aucun pas actif' : 'scène vide') : ''; c.podRow.style.display = 'none'; return; }
        var i = VD.currentStep(scene, sc, srvNow());
        var stp = act[i];
        c.podRow.style.display = (stp && /^podium/.test(stp.widget)) ? '' : 'none';
        c.info.textContent = 'pas ' + (i + 1) + '/' + act.length + (c.held ? ' · figé' : '');
    }
    setInterval(function () { if (S && tab === 'screens') Object.keys(cards).forEach(function (id) { if (cards[id].sc) updateInfo(cards[id]); }); }, 1000);

    setInterval(function () {
        if (!S || busy || document.hidden) return;
        if (tab === 'screens') call({ action: 'get' }, true).then(function () { renderScreens(); }).catch(function () {});
    }, 3000);

    /** Crée le champ de saisie d'une option de widget selon son type (texte, nombre, choix, épreuves, colonnes...). */
    function fieldInput(f, value, onChange, getOpt, onOptChange) {
        var inp;
        if (f.type === 'event' || f.type === 'session') {
            var opts = f.type === 'event'
                ? [['', 'Toutes les épreuves']].concat(META.events.map(function (e) { return [e.code, e.name + ' (' + e.code + ')']; }))
                : [['0', 'Tous les départs'], ['-1', 'Prochain (premier départ non commencé)']].concat(META.sessions.map(function (s) { return [String(s), 'Départ ' + s]; }));
            f = { type: 'select', options: opts };
        }
        if (f.type === 'events' || f.type === 'team_events' || f.type === 'categories') {
            var items = f.type === 'events' ? META.events : (f.type === 'team_events' ? (META.team_events || []) : (META.categories || []));
            var isCat = f.type === 'categories';
            var sel = Array.isArray(value) ? value.slice() : [];
            var fDiv = [], fCls = [];
            var boxEv = h('div', { style: 'max-height:200px;overflow:auto;border:1px solid #9ab;border-radius:4px;padding:4px 8px;background:#fff' });
            var info = h('div', { class: 'vd-hint' });
            var rows = {};
            /** Indique si une épreuve passe les filtres par division et classe. */
            function visible(ev) {
                if (f.only === 'phases' && (!(ev.fph > 0) || ev.rr)) return false;
                if (f.only === 'rr' && !ev.rr) return false;
                if (f.hideChildrenWhen && getOpt && ev.parent && (getOpt(f.hideChildrenWhen) === '1' || getOpt(f.hideChildrenWhen) === true)) return false;
                return (!fDiv.length || ev.div.some(function (d) { return fDiv.indexOf(d) >= 0; }))
                    && (!fCls.length || ev.cls.some(function (c) { return fCls.indexOf(c) >= 0; }));
            }
            /** Met à jour le compteur de sélection et le message d'aide. */
            function upd() {
                var vis = items.filter(visible).length;
                info.textContent = (sel.length ? sel.length + ' sélectionnée(s)' : (isCat ? 'Aucune sélection = toutes les catégories' : 'Aucune sélection = toutes les épreuves')) + ' · ' + vis + ' affichée(s)';
            }
            /** Affiche ou masque les épreuves selon les filtres. */
            function applyFilter() {
                items.forEach(function (ev) { rows[ev.code].style.display = visible(ev) ? 'block' : 'none'; });
                upd();
            }
            /** Coche ou décoche toutes les épreuves visibles. */
            function setVisible(on) {
                items.filter(visible).forEach(function (ev) {
                    var i = sel.indexOf(ev.code);
                    if (on && i < 0) sel.push(ev.code); else if (!on && i >= 0) sel.splice(i, 1);
                    rows[ev.code].querySelector('input').checked = on;
                });
                upd(); onChange(sel.slice());
            }
            /** Boutons de filtre par division ou classe. */
            function chips(title, list, active, used) {
                var items = list.filter(function (x) { return used[x.id]; });
                if (items.length < 2) return null;
                var row = h('div', { class: 'vd-row', style: 'margin:2px 0' }, [h('b', { text: title, style: 'font-size:13px;min-width:80px' })]);
                items.forEach(function (x) {
                    var b = h('button', { text: x.name, style: 'padding:2px 8px;font-size:12px', onclick: function () {
                        var i = active.indexOf(x.id);
                        if (i >= 0) active.splice(i, 1); else active.push(x.id);
                        b.className = i >= 0 ? '' : 'on';
                        applyFilter();
                    } });
                    row.appendChild(b);
                });
                return row;
            }
            var usedDiv = {}, usedCls = {};
            items.forEach(function (ev) { ev.div.forEach(function (d) { usedDiv[d] = 1; }); ev.cls.forEach(function (c) { usedCls[c] = 1; }); });
            items.forEach(function (ev) {
                var cb = h('input', { type: 'checkbox', checked: sel.indexOf(ev.code) >= 0 ? 'checked' : null, onchange: function () {
                    var i = sel.indexOf(ev.code);
                    if (cb.checked && i < 0) sel.push(ev.code); else if (!cb.checked && i >= 0) sel.splice(i, 1);
                    upd(); onChange(sel.slice());
                } });
                rows[ev.code] = h('label', { style: 'display:block;font-size:13px;color:#222;min-width:0' }, [cb, ' ' + ev.name + (isCat ? '' : ' (' + ev.code + ')')]);
                boxEv.appendChild(rows[ev.code]);
            });
            upd();
            if (f.hideChildrenWhen && onOptChange) onOptChange(function () {
                var before = sel.length;
                if (getOpt(f.hideChildrenWhen) === '1' || getOpt(f.hideChildrenWhen) === true) {
                    sel = sel.filter(function (c) { return !items.some(function (e) { return e.code === c && e.parent; }); });
                    items.forEach(function (e) { if (e.parent) rows[e.code].querySelector('input').checked = false; });
                    if (sel.length !== before) onChange(sel.slice());
                }
                applyFilter();
            });
            if (f.hideChildrenWhen || f.only) applyFilter();
            return h('div', {}, [
                chips('Arme', META.divisions || [], fDiv, usedDiv),
                chips('Catégorie', META.classes || [], fCls, usedCls),
                boxEv,
                h('div', { class: 'vd-row' }, [
                    h('button', { text: 'Cocher les éléments affichés', onclick: function () { setVisible(true); } }),
                    h('button', { text: 'Décocher les éléments affichés', onclick: function () { setVisible(false); } }),
                    info])
            ]);
        }
        if (f.type === 'columns') {
            var enabled = Array.isArray(value) && value.length ? value.slice() : f.default.slice();
            var wrap = h('div', { style: 'border:1px solid #9ab;border-radius:4px;padding:4px 8px;background:#fff' });
            var label = {}; f.choices.forEach(function (c) { label[c[0]] = (c[0] === 'tens' && META.golds) ? VD.tensLabel(META) : c[1]; });
            /** Ordre complet des colonnes : cochées d'abord, puis les autres. */
            function order() { return enabled.concat(f.choices.map(function (c) { return c[0]; }).filter(function (k) { return enabled.indexOf(k) < 0; })); }
            /** Affiche la liste des colonnes avec cases à cocher et boutons de déplacement. */
            function drawCols() {
                wrap.innerHTML = '';
                var all = order();
                all.forEach(function (key, i) {
                    var on = enabled.indexOf(key) >= 0;
                    var cb = h('input', { type: 'checkbox', checked: on ? 'checked' : null, onchange: function () {
                        if (cb.checked) enabled.push(key); else enabled.splice(enabled.indexOf(key), 1);
                        drawCols(); onChange(enabled.slice());
                    } });
                    /** Déplace une colonne vers le haut ou le bas. */
                    function move(d) {
                        var a = order(), j = i + d;
                        if (j < 0 || j >= a.length) return;
                        a.splice(j, 0, a.splice(i, 1)[0]);
                        enabled = a.filter(function (k) { return enabled.indexOf(k) >= 0; });
                        drawCols(); onChange(enabled.slice());
                    }
                    wrap.appendChild(h('div', { class: 'vd-row', style: 'margin:2px 0;opacity:' + (on ? 1 : .5) }, [
                        cb, h('span', { text: label[key], style: 'min-width:150px' }),
                        h('button', { text: '↑', onclick: function () { move(-1); } }), h('button', { text: '↓', onclick: function () { move(1); } })]));
                });
            }
            drawCols();
            return wrap;
        }
        if (f.type === 'slides') {
            var list = Array.isArray(value) ? value.map(function (s) { return Object.assign({}, s); }) : [];
            var wrapS = h('div', { style: 'border:1px solid #9ab;border-radius:4px;padding:6px 8px;background:#fff' });
            /** Envoie la liste d'images modifiée. */
            function emitS() { onChange(list.map(function (s) { return Object.assign({}, s); })); }
            /** Envoie un fichier image au serveur ; renvoie le nom enregistré. */
            function sendFile(file) {
                return new Promise(function (ok, ko) {
                    var fr = new FileReader();
                    fr.onload = function () { call({ action: 'media_upload', data: fr.result }, true).then(function (j) { ok(j.file); }, ko); };
                    fr.readAsDataURL(file);
                });
            }
            /** Dessine la liste des images avec leurs réglages. */
            function drawS() {
                wrapS.innerHTML = '';
                list.forEach(function (s, i) {
                    var url = VD.mediaUrl(s);
                    var up = h('input', { type: 'file', accept: 'image/png,image/jpeg,image/gif,image/webp,image/svg+xml', style: 'display:none', onchange: function () {
                        if (!up.files[0]) return;
                        sendFile(up.files[0]).then(function (fn) { s.media = fn; s.src = 'media'; toast('Image envoyée'); drawS(); emitS(); });
                    } });
                    var srcSel = h('select', { onchange: function () { s.src = srcSel.value; drawS(); emitS(); } }, [['media', 'Image envoyée'], ['url', 'Adresse (URL)'], ['ianseo_L', 'Ianseo : haut gauche'], ['ianseo_R', 'Ianseo : haut droite'], ['ianseo_B', 'Ianseo : bandeau du bas']].map(function (x) { return h('option', { value: x[0], text: x[1] }); }));
                    srcSel.value = s.src || 'media';
                    var sec = h('input', { type: 'number', min: 1, max: 600, style: 'width:60px', value: s.seconds || '', placeholder: String(+getOpt('seconds') || 8), title: 'Durée (s)', oninput: function () { s.seconds = +sec.value || 0; emitS(); } });
                    var fit = h('select', { onchange: function () { s.fit = fit.value; emitS(); } }, [h('option', { value: 'contain', text: 'Entière' }), h('option', { value: 'cover', text: 'Remplir' })]);
                    fit.value = s.fit === 'cover' ? 'cover' : 'contain';
                    var cap = h('input', { type: 'text', style: 'min-width:160px', placeholder: 'Légende (facultative)', value: s.caption || '', oninput: function () { s.caption = cap.value; emitS(); } });
                    var src = [srcSel];
                    if (s.src === 'url') src.push(h('input', { type: 'text', style: 'min-width:200px', placeholder: 'https://… ou /chemin/image.png', value: s.url || '', oninput: function (e) { s.url = e.target.value; emitS(); } }));
                    else if (!s.src || s.src === 'media') src.push(h('button', { text: s.media ? 'Remplacer…' : 'Choisir un fichier…', onclick: function () { up.click(); } }), up);
                    wrapS.appendChild(h('div', { class: 'vd-row', style: 'margin:4px 0;align-items:center;gap:6px;flex-wrap:wrap;border-bottom:1px solid #dde;padding-bottom:4px' }, [
                        h('b', { text: (i + 1) + '.', style: 'min-width:22px' }),
                        url ? h('img', { src: url, style: 'height:38px;width:60px;object-fit:contain;background:#eee;border-radius:3px' }) : h('span', { style: 'width:60px' }),
                    ].concat(src, [h('label', { text: 'Durée (s)' }), sec, fit, cap,
                        h('button', { text: '↑', onclick: function () { if (i > 0) { list.splice(i - 1, 0, list.splice(i, 1)[0]); drawS(); emitS(); } } }),
                        h('button', { text: '↓', onclick: function () { if (i < list.length - 1) { list.splice(i + 1, 0, list.splice(i, 1)[0]); drawS(); emitS(); } } }),
                        h('button', { class: 'dng', text: '✕', title: 'Retirer cette image', onclick: function () { list.splice(i, 1); drawS(); emitS(); } })])));
                });
                var multi = h('input', { type: 'file', multiple: 'multiple', accept: 'image/png,image/jpeg,image/gif,image/webp,image/svg+xml', style: 'display:none', onchange: function () {
                    var files = Array.prototype.slice.call(multi.files);
                    (function next() {
                        var fl = files.shift(); if (!fl) { drawS(); emitS(); return; }
                        sendFile(fl).then(function (fn) { list.push({ src: 'media', media: fn, seconds: 0, fit: 'contain', caption: '' }); next(); }, function () { next(); });
                    })();
                } });
                wrapS.appendChild(h('div', { class: 'vd-row', style: 'margin-top:6px;gap:6px' }, [
                    h('button', { class: 'pri', text: '+ Ajouter des images…', onclick: function () { multi.click(); } }), multi,
                    h('button', { text: '+ Image par adresse', onclick: function () { list.push({ src: 'url', url: '', seconds: 0, fit: 'contain', caption: '' }); drawS(); emitS(); } }),
                    h('span', { class: 'vd-hint', text: list.length ? list.length + ' image(s)' : 'Aucune image' })]));
            }
            drawS();
            return wrapS;
        }
        if (f.type === 'display') {
            var ds = (S && S.displays) || [];
            inp = h('select', { onchange: function () { onChange(inp.value); } }, [h('option', { value: '', text: ds.length ? '— choisir un affichage —' : '— aucun affichage créé (onglet Affichages personnalisés) —' })].concat(ds.map(function (x) { return h('option', { value: x.id, text: x.name }); })));
            inp.value = value || '';
            return inp;
        }
        if (f.type === 'textarea') inp = h('textarea', { oninput: function () { onChange(inp.value); } });
        else if (f.type === 'select') inp = h('select', { onchange: function () { onChange(inp.value); } }, f.options.map(function (o) { return h('option', { value: o[0], text: o[1] }); }));
        else if (/^range/.test(f.type || '')) {
            var p = f.type.split(':');
            var val = h('span', { class: 'vd-hint' });
            inp = h('input', { type: 'range', min: p[1], max: p[2], step: p[3], oninput: function () { val.textContent = inp.value; onChange(+inp.value); } });
            inp.value = value; val.textContent = value;
            return h('span', {}, [inp, ' ', val]);
        }
        else if (f.type === 'color') inp = h('input', { type: 'color', oninput: function () { onChange(inp.value); } });
        else if (f.type === 'number') inp = h('input', { type: 'number', oninput: function () { onChange(+inp.value); } });
        else inp = h('input', { type: 'text', style: 'width:100%', oninput: function () { onChange(inp.value); } });
        inp.value = value == null ? '' : value;
        return inp;
    }

    var collapsed = {};
    /** Affiche l'onglet Scènes : liste et éditeur de pas. */
    function renderScenes(keepDraft) {
        var pane = root.querySelector('#vd-pane-scenes');
        if (!keepDraft) {
            if (sceneSel === null || (sceneSel !== '__new' && !byId(S.scenes, sceneSel))) sceneSel = S.scenes.length ? S.scenes[0].id : null;
            if (!sceneDraft || sceneDraft._src !== sceneSel) {
                if (sceneSel === '__new') {  }
                else if (sceneSel) { sceneDraft = clone(byId(S.scenes, sceneSel)); sceneDraft._src = sceneSel; }
                else sceneDraft = null;
            }
        }
        pane.innerHTML = '';
        var list = h('div', { class: 'vd-list' }, [h('button', { class: 'pri', style: 'width:100%;margin-bottom:8px', text: '+ Nouvelle scène', onclick: function () {
            sceneDraft = { id: uid('scene'), name: 'Nouvelle scène', loop: true, steps: [], _src: '__new' }; sceneSel = '__new'; renderScenes(true);
        } })]);
        S.scenes.forEach(function (sc) {
            list.appendChild(h('div', { class: 'it' + (sceneSel === sc.id ? ' on' : ''), text: sc.name + ' (' + VD.activeSteps(sc).length + (VD.activeSteps(sc).length !== sc.steps.length ? '/' + sc.steps.length : '') + ')', onclick: function () { sceneSel = sc.id; sceneDraft = null; renderScenes(false); } }));
        });
        tagList(list, S.scenes);
        var ed = h('div', { class: 'vd-panel' });
        pane.appendChild(h('div', { class: 'vd-split' }, [list, ed]));
        if (!sceneDraft) { ed.appendChild(h('p', { text: 'Créez une scène pour commencer.' })); return; }
        var d = sceneDraft;
        var thSel = h('select', { onchange: function () { prevTheme = thSel.value; showPrev(); } }, S.themes.map(function (t) { return h('option', { value: t.id, text: t.name }); }));
        thSel.value = prevTheme && byId(S.themes, prevTheme) ? prevTheme : S.themes[0].id; prevTheme = thSel.value;
        var pbox = previewBox('vd-prev-small');
        /** Met à jour l'aperçu du pas sélectionné. */
        function showPrev() { pbox._frame = d.frame; pbox._render(d.steps[stepPrev] || null, themeVarsOf(prevTheme)); }
        ed.appendChild(floatPrev(pbox, h('div', { class: 'vd-prev-sticky vd-prev-fl' }, [h('div', { class: 'vd-row' }, [h('label', { text: 'Aperçu (thème)' }), thSel, h('span', { class: 'vd-hint', text: 'Cliquez sur un pas pour le prévisualiser' })]), pbox])));
        ed.appendChild(h('div', { class: 'vd-row' }, [h('label', { text: 'Nom' }), h('input', { type: 'text', value: d.name, style: 'width:300px', oninput: function (e) { d.name = e.target.value; } }),
            h('label', {}, [h('input', { type: 'checkbox', checked: d.loop ? 'checked' : null, onchange: function (e) { d.loop = e.target.checked; } }), ' Tourner en boucle']),
            h('span', { class: 'vd-hint', text: 'Durée 0 = attente manuelle (la rotation s\'arrête sur ce pas)' })]));
        d.frame = d.frame || {};
        ed.appendChild(h('div', { class: 'vd-row' }, [h('label', { text: 'Images Ianseo' })].concat([['tl', 'haut gauche'], ['tr', 'haut droite'], ['b', 'bandeau du bas']].map(function (p) {
            return h('label', { class: 'vd-chk', title: 'Image définie dans Ianseo (Compétition > Gestion des logos)' }, [h('input', { type: 'checkbox', checked: d.frame[p[0]] ? 'checked' : null, onchange: function (e) { d.frame[p[0]] = e.target.checked; showPrev(); } }), ' ' + p[1]]);
        })).concat([h('span', { class: 'vd-hint', text: 'affichées sur tous les pas de la scène' })])));
        var stepsEl = h('div'), dragIdx = -1;
        ed.appendChild(h('div', { class: 'vd-row' }, [
            h('button', { text: '▾ Tout déplier', onclick: function () { collapsed = {}; renderScenes(true); } }),
            h('button', { text: '▸ Tout replier', onclick: function () { d.steps.forEach(function (x) { collapsed[x.id] = true; }); renderScenes(true); } }),
            h('span', { class: 'vd-hint', text: 'Glisse la poignée ⠿ pour réordonner les pas' })]));
        ed.appendChild(stepsEl);
        d.steps.forEach(function (st, idx) {
            var def = VD.widgets[st.widget] || VD.widgets.display;
            var head = h('div', { class: 'vd-step-head' }, [
                h('span', { class: 'vd-handle', title: 'Glisser pour réordonner', text: '⠿', onmousedown: function () { box.draggable = true; } }),
                h('button', { class: 'vd-fold', title: 'Replier / déplier', text: collapsed[st.id] ? '▸' : '▾', onclick: function (e) { e.stopPropagation(); collapsed[st.id] = !collapsed[st.id]; renderScenes(true); } }),
                h('b', { text: (idx + 1) + '.' }),
                h('label', { class: 'vd-chk', title: 'Décoché : le pas est conservé mais n\'est pas joué' }, [h('input', { type: 'checkbox', checked: st.enabled !== false ? 'checked' : null, onchange: function (e) { st.enabled = e.target.checked; box.classList.toggle('vd-off', !st.enabled); } }), ' actif']),
                (function () { var s = h('select', { onchange: function () { st.widget = s.value; st.options = {}; renderScenes(true); } }, Object.keys(VD.widgets).map(function (k) { return h('option', { value: k, text: VD.widgets[k].label }); })); s.value = st.widget; return s; })(),
                h('label', { text: 'Durée (s)' }), h('input', { type: 'number', min: '0', style: 'width:70px', value: st.duration, oninput: function (e) { st.duration = +e.target.value; } }),
                (def.endLabel || (def.fields || []).some(function (f) { return f.key === 'mode' && (f.options || []).some(function (o) { return o[0] === 'scroll'; }); }))
                    ? h('label', { class: 'vd-chk', title: 'Coché, en mode défilement continu : le pas se termine à la fin du défilement (la durée est ignorée). Sans défilement nécessaire, la durée s\'applique.' }, [h('input', { type: 'checkbox', checked: st.until_end ? 'checked' : null, onchange: function (e) { st.until_end = e.target.checked; } }), ' ' + (def.endLabel || 'Fin de défilement')])
                    : null,
                h('span', { class: 'vd-trgrp' }, [h('label', { text: 'Transition' }), (function () { var s = h('select', { onchange: function () { st.transition = s.value; } }, VD.transitions.map(function (t) { return h('option', { value: t[0], text: t[1] }); })); s.value = st.transition; return s; })(),
                h('input', { type: 'number', min: '0', max: '5000', step: '100', style: 'width:75px', value: st.transition_ms, title: 'Durée de la transition (ms)', oninput: function (e) { st.transition_ms = +e.target.value; } }), ' ms']),
                h('button', { text: '↑', onclick: function () { if (idx > 0) { d.steps.splice(idx - 1, 0, d.steps.splice(idx, 1)[0]); stepPrev = idx - 1; renderScenes(true); } } }),
                h('button', { text: '↓', onclick: function () { if (idx < d.steps.length - 1) { d.steps.splice(idx + 1, 0, d.steps.splice(idx, 1)[0]); stepPrev = idx + 1; renderScenes(true); } } }),
                h('button', { text: 'Dupliquer', onclick: function () { var c = clone(st); c.id = uid('st'); d.steps.splice(idx + 1, 0, c); renderScenes(true); } }),
                h('button', { class: 'dng', text: '✕', onclick: function () { d.steps.splice(idx, 1); stepPrev = 0; renderScenes(true); } })
            ]);
            var fields = h('div', { class: 'vd-fields vd-step-fields' });
            var condNodes = [], optHooks = [];
            /** Affiche ou masque les champs conditionnels (when: [clé, valeur]) selon la valeur actuelle du champ qui les commande. */
            function applyWhen() {
                optHooks.forEach(function (fn) { fn(); });
                condNodes.forEach(function (c) {
                    var cur = st.options && st.options[c.f.when[0]] !== undefined ? st.options[c.f.when[0]] : ((def.fields || []).filter(function (x) { return x.key === c.f.when[0]; })[0] || {}).default;
                    c.nodes.forEach(function (n) { n.style.display = (Array.isArray(c.f.when[1]) ? c.f.when[1].indexOf(String(cur)) >= 0 : String(cur) === c.f.when[1]) ? '' : 'none'; });
                });
            }
            (def.fields || []).forEach(function (f) {
                var v = st.options && st.options[f.key] !== undefined ? st.options[f.key] : f.default;
                var lab = h('label', { text: f.label });
                var inp = fieldInput(f, v, function (val) { st.options = st.options || {}; st.options[f.key] = val; applyWhen(); stepPrev = idx; showPrev(); }, function (k) { return st.options && st.options[k] !== undefined ? st.options[k] : ((def.fields || []).filter(function (x) { return x.key === k; })[0] || {}).default; }, function (fn) { optHooks.push(fn); });
                fields.appendChild(lab); fields.appendChild(inp);
                if (f.when) condNodes.push({ f: f, nodes: [lab, inp] });
            });
            applyWhen();
            var box = h('div', { class: 'vd-step' + (st.enabled === false ? ' vd-off' : '') + (collapsed[st.id] ? ' vd-collapsed' : ''), onclick: function () { stepPrev = idx; showPrev(); } }, [head, fields]);
            box.addEventListener('dragstart', function (e) { dragIdx = idx; e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', String(idx)); } catch (x) {} });
            box.addEventListener('dragend', function () { box.draggable = false; dragIdx = -1; Array.prototype.forEach.call(stepsEl.children, function (c) { c.classList.remove('vd-drop-before', 'vd-drop-after'); }); });
            box.addEventListener('dragover', function (e) {
                if (dragIdx < 0) return;
                e.preventDefault();
                var r = box.getBoundingClientRect(), after = e.clientY > r.top + r.height / 2;
                box.classList.toggle('vd-drop-after', after); box.classList.toggle('vd-drop-before', !after);
            });
            box.addEventListener('dragleave', function () { box.classList.remove('vd-drop-before', 'vd-drop-after'); });
            box.addEventListener('drop', function (e) {
                if (dragIdx < 0) return;
                e.preventDefault();
                var r = box.getBoundingClientRect(), to = idx + (e.clientY > r.top + r.height / 2 ? 1 : 0), from = dragIdx;
                dragIdx = -1;
                var it = d.steps.splice(from, 1)[0];
                if (to > from) to--;
                d.steps.splice(to, 0, it);
                stepPrev = to; renderScenes(true);
            });
            stepsEl.appendChild(box);
        });
        ed.appendChild(h('div', { class: 'vd-bar' }, [
            h('select', { id: 'vd-addw' }, Object.keys(VD.widgets).map(function (k) { return h('option', { value: k, text: VD.widgets[k].label }); })),
            h('button', { text: '+ Ajouter un pas', onclick: function () {
                var w = document.getElementById('vd-addw').value;
                d.steps.push({ id: uid('st'), widget: w, options: {}, duration: 10, transition: 'fade', transition_ms: 700 });
                stepPrev = d.steps.length - 1; renderScenes(true);
            } }),
            h('span', { style: 'flex:1' }),
            h('button', { class: 'pri', text: 'Enregistrer la scène', onclick: function () {
                var out = clone(d); delete out._src;
                call({ action: 'scene_save', scene: out }, true).then(function () { sceneSel = out.id; sceneDraft = null; toast('Scène enregistrée'); refresh(); });
            } }),
            h('button', { text: 'Dupliquer', title: 'Dupliquer', onclick: function () { duplicate('scene_save', 'scene', 'scene', d, function (id) { sceneSel = id; sceneDraft = null; }); } }),
            h('button', { class: 'dng', text: 'Supprimer', onclick: function () {
                if (sceneSel === '__new') { sceneDraft = null; sceneSel = null; renderScenes(false); return; }
                if (confirm('Supprimer cette scène ?')) call({ action: 'scene_delete', id: d.id }, true).then(function () { sceneDraft = null; sceneSel = null; refresh(); });
            } })
        ]));
        lockDefault(ed, d);
        devBar(ed, 'scenes', d, function () { sceneDraft = null; });
        showPrev();
    }

    var dispSel = null, dispDraft = null;
    /** Affiche l'onglet Affichages personnalisés : liste et éditeur de blocs. */
    function renderDisplays(keepDraft) {
        var pane = root.querySelector('#vd-pane-displays');
        var all = S.displays || [];
        if (!keepDraft) {
            if (dispSel === null && all.length) dispSel = all[0].id;
            if (dispSel !== '__new' && dispSel !== null && !byId(all, dispSel)) dispSel = all.length ? all[0].id : null;
            if (dispSel !== null && dispSel !== '__new' && (!dispDraft || dispDraft._src !== dispSel)) { dispDraft = clone(byId(all, dispSel)); dispDraft._src = dispSel; }
            if (dispSel === null) dispDraft = null;
        }
        pane.innerHTML = '';
        var list = h('div', { class: 'vd-list' }, [h('button', { class: 'pri', style: 'width:100%;margin-bottom:8px', text: '+ Nouvel affichage', onclick: function () {
            dispDraft = { id: uid('disp'), name: 'Nouvel affichage', bg_color: '', bg_image: '', panel: false, valign: 'center', blocks: [{ type: 'title', text: 'Titre', size: 'l', align: 'center', color: '', bold: true }], _src: '__new' };
            dispSel = '__new'; renderDisplays(true);
        } })]);
        all.forEach(function (x) { list.appendChild(h('div', { class: 'it' + (dispSel === x.id ? ' on' : ''), text: x.name, onclick: function () { dispSel = x.id; dispDraft = null; renderDisplays(false); } })); });
        tagList(list, all);
        var ed = h('div', { class: 'vd-panel' });
        pane.appendChild(h('div', { class: 'vd-split' }, [list, ed]));
        var d = dispDraft;
        if (!d) { ed.appendChild(h('p', { class: 'vd-hint', text: 'Aucun affichage. Un affichage personnalisé est un écran libre (titres, textes, images) que l\'on place ensuite dans une scène avec le widget « Affichage personnalisé ».' })); return; }
        var pbox = previewBox('vd-prev-small');
        /** Met à jour l'aperçu de l'affichage en cours d'édition. */
        function showPrev() {
            VD.displays = (S.displays || []).filter(function (x) { return x.id !== d.id; }).concat([d]);
            pbox._frame = null;
            pbox._render({ widget: 'display', options: { display_id: d.id } }, themeVarsOf(S.themes[0].id));
        }
        ed.appendChild(floatPrev(pbox, h('div', { class: 'vd-prev-sticky vd-prev-fl' }, [pbox])));
        ed.appendChild(h('div', { class: 'vd-row' }, [h('label', { text: 'Nom' }), h('input', { type: 'text', value: d.name, style: 'width:300px', oninput: function (e) { d.name = e.target.value; } })]));
        var g = h('div', { class: 'vd-fields' });
        g.appendChild(h('label', { text: 'Couleur de fond' }));
        var bgc = h('input', { type: 'color', value: d.bg_color || '#000000', oninput: function () { d.bg_color = bgc.value; showPrev(); } });
        g.appendChild(h('span', {}, [bgc, ' ', h('button', { text: 'Fond du thème', onclick: function () { d.bg_color = ''; showPrev(); } })]));
        g.appendChild(h('label', { text: 'Image de fond (URL)' }));
        g.appendChild(h('input', { type: 'text', style: 'width:100%', value: d.bg_image || '', oninput: function (e) { d.bg_image = e.target.value; showPrev(); } }));
        g.appendChild(h('label', { text: 'Encadré' }));
        g.appendChild(h('label', { class: 'vd-chk' }, [h('input', { type: 'checkbox', checked: d.panel ? 'checked' : null, onchange: function (e) { d.panel = e.target.checked; showPrev(); } }), ' contenu dans un panneau']));
        g.appendChild(h('label', { text: 'Alignement vertical' }));
        var va = h('select', { onchange: function () { d.valign = va.value; showPrev(); } }, [['top', 'Haut'], ['center', 'Centre'], ['bottom', 'Bas']].map(function (o) { return h('option', { value: o[0], text: o[1] }); }));
        va.value = d.valign || 'center'; g.appendChild(va);
        ed.appendChild(g);

        var blocksEl = h('div');
        ed.appendChild(h('h4', { text: 'Contenu' }));
        ed.appendChild(blocksEl);
        var LABEL = { title: 'Titre', text: 'Texte', image: 'Image', spacer: 'Espace' };
        /** Affiche la liste des blocs de l'affichage et leurs réglages. */
        function drawBlocks() {
            blocksEl.innerHTML = '';
            d.blocks.forEach(function (b, i) {
                /** Crée un menu de réglage lié à un champ du bloc. */
                function sel(opts, key, def, after) { var s = h('select', { onchange: function () { b[key] = s.value; if (after) after(); showPrev(); } }, opts.map(function (o) { return h('option', { value: o[0], text: o[1] }); })); s.value = b[key] || def; return s; }
                var head = h('div', { class: 'vd-row' }, [
                    h('strong', { text: LABEL[b.type], style: 'min-width:60px' }),
                    sel([['left', 'Gauche'], ['center', 'Centré'], ['right', 'Droite']], 'align', 'center'),
                    h('span', { style: 'flex:1' }),
                    h('button', { text: '↑', onclick: function () { if (i > 0) { d.blocks.splice(i - 1, 0, d.blocks.splice(i, 1)[0]); drawBlocks(); showPrev(); } } }),
                    h('button', { text: '↓', onclick: function () { if (i < d.blocks.length - 1) { d.blocks.splice(i + 1, 0, d.blocks.splice(i, 1)[0]); drawBlocks(); showPrev(); } } }),
                    h('button', { class: 'dng', text: '✕', onclick: function () { d.blocks.splice(i, 1); drawBlocks(); showPrev(); } })
                ]);
                var body = h('div', { class: 'vd-row' });
                if (b.type === 'title' || b.type === 'text') {
                    var ta = b.type === 'title' ? h('input', { type: 'text', style: 'flex:1;min-width:260px', value: b.text || '', oninput: function () { b.text = ta.value; showPrev(); } })
                        : h('textarea', { style: 'flex:1;min-width:260px;height:70px', oninput: function () { b.text = ta.value; showPrev(); } });
                    if (b.type === 'text') ta.value = b.text || '';
                    var col = h('input', { type: 'color', value: b.color || '#ffffff', oninput: function () { b.color = col.value; showPrev(); } });
                    body.appendChild(ta);
                    body.appendChild(sel([['s', 'Petit'], ['m', 'Moyen'], ['l', 'Grand'], ['xl', 'Très grand']], 'size', 'm'));
                    body.appendChild(col);
                    body.appendChild(h('button', { text: 'Couleur du thème', onclick: function () { b.color = ''; showPrev(); } }));
                    body.appendChild(h('label', { class: 'vd-chk' }, [h('input', { type: 'checkbox', checked: b.bold ? 'checked' : null, onchange: function (e) { b.bold = e.target.checked; showPrev(); } }), ' gras']));
                } else if (b.type === 'image') {
                    var url = h('input', { type: 'text', style: 'min-width:260px', placeholder: 'https://… ou /chemin/image.png', value: b.url || '', oninput: function () { b.url = url.value; showPrev(); } });
                    var up = h('input', { type: 'file', accept: 'image/png,image/jpeg,image/gif,image/webp,image/svg+xml', style: 'display:none', onchange: function () {
                        var fl = up.files[0]; if (!fl) return;
                        var fr = new FileReader();
                        fr.onload = function () { call({ action: 'media_upload', data: fr.result }, true).then(function (j) { b.media = j.file; b.src = 'media'; toast('Image envoyée'); drawBlocks(); showPrev(); }); };
                        fr.readAsDataURL(fl);
                    } });
                    var srcSel = sel([['url', 'Adresse (URL)'], ['theme', 'Logo du thème'], ['media', 'Image envoyée'], ['ianseo_L', 'Ianseo : haut gauche'], ['ianseo_R', 'Ianseo : haut droite'], ['ianseo_B', 'Ianseo : bandeau du bas']], 'src', 'url', drawBlocks);
                    body.appendChild(srcSel);
                    if (b.src === 'url' || !b.src) body.appendChild(url);
                    if (b.src === 'media') {
                        body.appendChild(h('button', { text: b.media ? 'Remplacer l\'image…' : 'Choisir un fichier…', onclick: function () { up.click(); } }));
                        if (b.media) body.appendChild(h('span', { class: 'vd-hint', text: b.media }));
                    }
                    body.appendChild(up);
                    body.appendChild(h('label', { text: 'Hauteur (px)' }));
                    var hh = h('input', { type: 'number', min: 20, max: 900, style: 'width:80px', value: b.height || 300, oninput: function () { b.height = +hh.value; showPrev(); } });
                    body.appendChild(hh);
                } else {
                    body.appendChild(h('label', { text: 'Hauteur (px)' }));
                    var sp = h('input', { type: 'number', min: 0, max: 600, style: 'width:80px', value: b.height || 40, oninput: function () { b.height = +sp.value; showPrev(); } });
                    body.appendChild(sp);
                }
                blocksEl.appendChild(h('div', { class: 'vd-step' }, [head, body]));
            });
        }
        drawBlocks();
        ed.appendChild(h('div', { class: 'vd-bar' }, ['title', 'text', 'image', 'spacer'].map(function (t) {
            return h('button', { text: '+ ' + LABEL[t], onclick: function () {
                var nb = { type: t, align: 'center' };
                if (t === 'title') { nb.text = 'Titre'; nb.size = 'l'; nb.bold = true; }
                if (t === 'text') { nb.text = 'Texte'; nb.size = 'm'; }
                if (t === 'image') { nb.src = 'url'; nb.url = ''; nb.height = 300; }
                if (t === 'spacer') nb.height = 40;
                d.blocks.push(nb); drawBlocks(); showPrev();
            } });
        })));
        ed.appendChild(h('div', { class: 'vd-bar' }, [
            h('button', { class: 'pri', text: 'Enregistrer l\'affichage', onclick: function () {
                var out = clone(d); delete out._src;
                call({ action: 'display_save', display: out }, true).then(function () { dispSel = out.id; dispDraft = null; toast('Affichage enregistré (les écrans qui l\'utilisent sont mis à jour)'); refresh(); });
            } }),
            h('button', { text: 'Dupliquer', title: 'Dupliquer', onclick: function () { duplicate('display_save', 'display', 'disp', d, function (id) { dispSel = id; dispDraft = null; }); } }),
            h('button', { class: 'dng', text: 'Supprimer', onclick: function () {
                if (dispSel === '__new') { dispDraft = null; dispSel = null; renderDisplays(false); return; }
                if (confirm('Supprimer cet affichage ?')) call({ action: 'display_delete', id: d.id }, true).then(function () { dispDraft = null; dispSel = null; refresh(); });
            } })
        ]));
        lockDefault(ed, d);
        devBar(ed, 'displays', d, function () { dispDraft = null; });
        showPrev();
    }

    var preSel = null, preDraft = null;
    /** Affiche l'onglet Presets : liste et éditeur (une scène par écran). */
    function renderPresets(keepDraft) {
        var pane = root.querySelector('#vd-pane-presets');
        var all = S.presets || [];
        if (!keepDraft) {
            if (preSel === null && all.length) preSel = all[0].id;
            if (preSel !== '__new' && preSel !== null && !byId(all, preSel)) preSel = all.length ? all[0].id : null;
            if (preSel !== null && preSel !== '__new' && (!preDraft || preDraft._src !== preSel)) { preDraft = clone(byId(all, preSel)); preDraft._src = preSel; }
            if (preSel === null) preDraft = null;
        }
        pane.innerHTML = '';
        var list = h('div', { class: 'vd-list' }, [h('button', { class: 'pri', style: 'width:100%;margin-bottom:8px', text: '+ Nouveau preset', onclick: function () {
            preDraft = { id: uid('pre'), name: 'Nouveau preset', entries: [], _src: '__new' }; preSel = '__new'; renderPresets(true);
        } })]);
        all.forEach(function (x) { list.appendChild(h('div', { class: 'it' + (preSel === x.id ? ' on' : ''), text: x.name, onclick: function () { preSel = x.id; preDraft = null; renderPresets(false); } })); });
        tagList(list, all);
        var ed = h('div', { class: 'vd-panel' });
        pane.appendChild(h('div', { class: 'vd-split' }, [list, ed]));
        var d = preDraft;
        if (!d) { ed.appendChild(h('p', { class: 'vd-hint', text: 'Aucun preset. Un preset choisit une scène pour chaque écran ; un clic dans l\'onglet Écrans l\'applique à tous les écrans en une seule fois.' })); return; }
        /** Scène choisie pour un écran (« others » = tous les autres) : '' si l'écran n'est pas modifié. */
        function getScene(key) { var e = d.entries.filter(function (x) { return String(x.screen) === String(key); })[0]; return e ? e.scene : ''; }
        /** Mémorise la scène d'un écran (vide = ne pas modifier). */
        function setScene(key, v) {
            d.entries = d.entries.filter(function (x) { return String(x.screen) !== String(key); });
            if (v) d.entries.push({ screen: String(key), scene: v });
        }
        var F = h('div', { class: 'vd-fields' });
        F.appendChild(h('label', { text: 'Nom' }));
        F.appendChild(h('input', { type: 'text', value: d.name, style: 'width:300px', oninput: function (e) { d.name = e.target.value; } }));
        /** Menu de choix de la scène pour une ligne du preset. */
        function pick(key) {
            var sel = h('select', { onchange: function () { setScene(key, sel.value); } }, [h('option', { value: '', text: '— ne pas modifier —' }), h('option', { value: '__blank', text: '⏻ Page noire' })].concat(S.scenes.map(function (x) { return h('option', { value: x.id, text: x.name }); })));
            sel.value = getScene(key);
            if (sel.value !== getScene(key)) sel.value = '';
            return sel;
        }
        S.screens.forEach(function (sc) { F.appendChild(h('label', { text: sc.name })); F.appendChild(pick(sc.id)); });
        F.appendChild(h('label', { text: 'Autres écrans' })); F.appendChild(pick('others'));
        ed.appendChild(F);
        ed.appendChild(h('p', { class: 'vd-hint', text: '« Autres écrans » concerne les écrans sans ligne propre (par exemple ceux créés plus tard).' }));
        ed.appendChild(h('div', { class: 'vd-bar' }, [
            h('button', { class: 'pri', text: 'Enregistrer le preset', onclick: function () {
                var out = clone(d); delete out._src;
                call({ action: 'preset_save', preset: out }, true).then(function () { preSel = out.id; preDraft = null; toast('Preset enregistré'); refresh(); });
            } }),
            h('button', { text: 'Dupliquer', title: 'Dupliquer', onclick: function () { duplicate('preset_save', 'preset', 'pre', d, function (id) { preSel = id; preDraft = null; }); } }),
            h('button', { class: 'dng', text: 'Supprimer', onclick: function () {
                if (preSel === '__new') { preDraft = null; preSel = null; renderPresets(false); return; }
                if (confirm('Supprimer ce preset ?')) call({ action: 'preset_delete', id: d.id }, true).then(function () { preDraft = null; preSel = null; refresh(); });
            } })
        ]));
        lockDefault(ed, d);
        devBar(ed, 'presets', d, function () { preDraft = null; });
    }

    var banSel = null, banDraft = null;
    var BAN_DEFAULT = { name: 'Nouveau bandeau', text: 'Message', position: 'bottom', bg_color: '', bg_opacity: 1, pattern: '', pattern_color: '#111111', pattern_size: 24, pattern_plate: true, text_color: '#111111', font_size: 52, bold: true, uppercase: false, align: 'center', pad_y: 18, scroll: false, scroll_speed: 160 };
    /** Affiche l'onglet Bandeaux : liste et éditeur de style. */
    function renderBanners(keepDraft) {
        var pane = root.querySelector('#vd-pane-banners');
        var all = S.banners || [];
        if (!keepDraft) {
            if (banSel === null && all.length) banSel = all[0].id;
            if (banSel !== '__new' && banSel !== null && !byId(all, banSel)) banSel = all.length ? all[0].id : null;
            if (banSel !== null && banSel !== '__new' && (!banDraft || banDraft._src !== banSel)) { banDraft = clone(byId(all, banSel)); banDraft._src = banSel; }
            if (banSel === null) banDraft = null;
        }
        pane.innerHTML = '';
        var list = h('div', { class: 'vd-list' }, [h('button', { class: 'pri', style: 'width:100%;margin-bottom:8px', text: '+ Nouveau bandeau', onclick: function () {
            banDraft = Object.assign(clone(BAN_DEFAULT), { id: uid('ban'), _src: '__new' }); banSel = '__new'; renderBanners(true);
        } })]);
        all.forEach(function (x) { list.appendChild(h('div', { class: 'it' + (banSel === x.id ? ' on' : ''), text: x.name, onclick: function () { banSel = x.id; banDraft = null; renderBanners(false); } })); });
        tagList(list, all);
        var ed = h('div', { class: 'vd-panel' });
        pane.appendChild(h('div', { class: 'vd-split' }, [list, ed]));
        var d = banDraft;
        if (!d) { ed.appendChild(h('p', { class: 'vd-hint', text: 'Aucun bandeau. Définis ici des bandeaux à l\'avance (texte et style) ; dans le bloc de contrôle d\'un écran, tu choisis un bandeau, tu peux modifier son texte, puis tu l\'affiches.' })); return; }
        var pbox = previewBox('vd-prev-small');
        var prevPos = d.position;   /* position montrée dans l'aperçu (n'enregistre rien) */
        var POS = [['bottom', 'Bas'], ['middle', 'Milieu'], ['top', 'Haut'], ['full', 'Plein écran']];
        var prevSel = h('select', { onchange: function () { prevPos = prevSel.value; showPrev(); } }, POS.map(function (p) { return h('option', { value: p[0], text: p[1] }); }));
        prevSel.value = prevPos;
        /** Met à jour l'aperçu du bandeau en cours d'édition. */
        function showPrev() {
            VD.sampleOn = true;
            VD.displays = (S.displays || []).concat([VD.sampleDisplay]);
            VD.banners = (S.banners || []).filter(function (x) { return x.id !== d.id; }).concat([d]);
            pbox._frame = null;
            pbox._render({ widget: 'display', options: { display_id: '__sample' } }, themeVarsOf(S.themes[0].id));
            pbox._overlay({ id: 'banner', type: 'banner', banner_id: d.id, text: d.text, position: prevPos });
        }
        ed.appendChild(floatPrev(pbox, h('div', { class: 'vd-prev-sticky vd-prev-fl' }, [h('div', { class: 'vd-row' }, [h('label', { text: 'Aperçu en' }), prevSel, h('span', { class: 'vd-hint', text: 'mode d\'affichage montré ici (n\'est pas enregistré)' })]), pbox])));
        var F = h('div', { class: 'vd-fields' });
        /** Ajoute une ligne « libellé + champ » à l'éditeur. */
        function add(label, node) { F.appendChild(h('label', { text: label })); F.appendChild(node); }
        /** Crée un champ texte lié à un champ du bandeau. */
        function txt(key, w) { return h('input', { type: 'text', value: d[key] || '', style: 'width:' + (w || '100%'), oninput: function (e) { d[key] = e.target.value; showPrev(); } }); }
        /** Crée un menu lié à un champ du bandeau. */
        function sel(key, opts) { var s = h('select', { onchange: function () { d[key] = s.value; showPrev(); } }, opts.map(function (o) { return h('option', { value: o[0], text: o[1] }); })); s.value = d[key]; return s; }
        /** Crée un curseur lié à un champ numérique du bandeau. */
        function rng(key, mn, mx, st) { return fieldInput({ type: 'range:' + mn + ':' + mx + ':' + st }, d[key], function (v) { d[key] = v; showPrev(); }); }
        /** Crée une case à cocher liée à un champ du bandeau. */
        function chk(key, label) { return h('label', { class: 'vd-chk' }, [h('input', { type: 'checkbox', checked: d[key] ? 'checked' : null, onchange: function (e) { d[key] = e.target.checked; showPrev(); } }), ' ' + label]); }
        add('Nom', txt('name', '300px'));
        add('Texte par défaut', txt('text'));
        var posSel = sel('position', POS);
        posSel.addEventListener('change', function () { prevPos = posSel.value; prevSel.value = prevPos; showPrev(); });
        add('Position', posSel);
        var bg = h('input', { type: 'color', value: d.bg_color || '#f5b301', oninput: function () { d.bg_color = bg.value; if (typeof drawPats === 'function') drawPats(); showPrev(); } });
        add('Couleur de fond', h('span', {}, [bg, ' ', h('button', { text: 'Couleur d\'accent du thème', onclick: function () { d.bg_color = ''; showPrev(); } })]));
        add('Opacité du fond', rng('bg_opacity', 0.1, 1, 0.05));
        /** Vignettes cliquables des motifs de fond : chacune montre le motif avec la couleur de fond, la couleur et la taille choisies. */
        var patBox = h('div', { class: 'vd-pats' });
        var PATS = [['', 'Aucun'], ['diag', 'Rayures /'], ['diag2', 'Rayures \\'], ['diagf', 'Rayures fines'], ['vert', 'Verticales'], ['horiz', 'Horizontales'], ['check', 'Damier'], ['dots', 'Pois'], ['chev', 'Chevrons'], ['diam', 'Losanges'], ['grid', 'Quadrillage'], ['cross', 'Croix'], ['tri', 'Triangles'], ['wave', 'Vagues']];
        /** Redessine les vignettes (sélection, couleurs, taille). */
        function drawPats() {
            patBox.innerHTML = '';
            PATS.forEach(function (p) {
                var sw = h('button', { type: 'button', class: 'vd-pat' + ((d.pattern || '') === p[0] ? ' on' : ''), title: p[1], onclick: function () { d.pattern = p[0]; drawPats(); showPrev(); } });
                sw.style.backgroundColor = d.bg_color || '#f5b301';
                if (p[0]) sw.style.backgroundImage = 'url("' + VD.patternUri(p[0], d.pattern_color || '#111111', Math.max(4, Math.round((d.pattern_size || 24) / 2.4))) + '")';
                else sw.appendChild(h('span', { text: 'Aucun' }));
                patBox.appendChild(sw);
            });
        }
        drawPats();
        add('Motif de fond', patBox);
        var pc = h('input', { type: 'color', value: d.pattern_color || '#111111', oninput: function () { d.pattern_color = pc.value; drawPats(); showPrev(); } });
        add('Couleur du motif', pc);
        add('Taille du motif (px)', fieldInput({ type: 'range:6:120:2' }, d.pattern_size, function (v) { d.pattern_size = v; drawPats(); showPrev(); }));
        add('Texte sur le motif', h('span', {}, [chk('pattern_plate', 'texte sur fond uni (lisible, sauf texte défilant)')]));
        var tc = h('input', { type: 'color', value: d.text_color || '#111111', oninput: function () { d.text_color = tc.value; showPrev(); } });
        add('Couleur du texte', tc);
        add('Taille du texte (px)', rng('font_size', 24, 120, 2));
        add('Épaisseur / casse', h('span', {}, [chk('bold', 'gras'), ' ', chk('uppercase', 'majuscules')]));
        add('Alignement', sel('align', [['left', 'Gauche'], ['center', 'Centré'], ['right', 'Droite']]));
        add('Hauteur (marge haut/bas)', rng('pad_y', 4, 80, 2));
        add('Défilement', h('span', {}, [chk('scroll', 'texte défilant (de droite à gauche)')]));
        add('Vitesse de défilement', rng('scroll_speed', 40, 500, 10));
        ed.appendChild(F);
        ed.appendChild(h('div', { class: 'vd-bar' }, [
            h('button', { class: 'pri', text: 'Enregistrer le bandeau', onclick: function () {
                var out = clone(d); delete out._src;
                call({ action: 'banner_save', banner: out }, true).then(function () { banSel = out.id; banDraft = null; toast('Bandeau enregistré (les écrans qui l\'affichent sont mis à jour)'); refresh(); });
            } }),
            h('button', { text: 'Dupliquer', title: 'Dupliquer', onclick: function () { duplicate('banner_save', 'banner', 'ban', d, function (id) { banSel = id; banDraft = null; }); } }),
            h('button', { class: 'dng', text: 'Supprimer', onclick: function () {
                if (banSel === '__new') { banDraft = null; banSel = null; renderBanners(false); return; }
                if (confirm('Supprimer ce bandeau ?')) call({ action: 'banner_delete', id: d.id }, true).then(function () { banDraft = null; banSel = null; refresh(); });
            } })
        ]));
        lockDefault(ed, d);
        devBar(ed, 'banners', d, function () { banDraft = null; });
        showPrev();
    }

    /** Affiche l'onglet Thèmes : liste, éditeur de variables et aperçu sur quatre écrans d'exemple. */
    function renderThemes(keepDraft) {
        var pane = root.querySelector('#vd-pane-themes');
        if (!keepDraft) {
            if (themeSel === null || (themeSel !== '__new' && !byId(S.themes, themeSel))) themeSel = S.themes[0].id;
            if (!themeDraft || themeDraft._src !== themeSel) {
                if (themeSel !== '__new') { themeDraft = clone(byId(S.themes, themeSel)); themeDraft._src = themeSel; }
            }
        }
        pane.innerHTML = '';
        var list = h('div', { class: 'vd-list' }, [h('button', { class: 'pri', style: 'width:100%;margin-bottom:8px', text: '+ Nouveau thème', onclick: function () {
            var t = clone(themeDraft || S.themes[0]); t.id = uid('theme'); t.name = 'Nouveau thème'; t._src = '__new'; themeDraft = t; themeSel = '__new'; renderThemes(true);
        } })]);
        S.themes.forEach(function (t) { list.appendChild(h('div', { class: 'it' + (themeSel === t.id ? ' on' : ''), text: t.name, onclick: function () { themeSel = t.id; themeDraft = null; renderThemes(false); } })); });
        tagList(list, S.themes);
        var ed = h('div', { class: 'vd-panel' });
        pane.appendChild(h('div', { class: 'vd-split' }, [list, ed]));
        var d = themeDraft;
        var boxes = VD.sampleScreens.map(function (sc) {
            var b = previewBox('vd-prev-tiny'); b._frame = null;
            return { box: b, sc: sc, wrap: h('div', { class: 'vd-prev-cell' }, [b, h('div', { class: 'vd-prev-cap', text: sc.label })]) };
        });
        var prevTimer = null;
        /** Met à jour les aperçus du thème en cours d'édition. */
        function showPrev() {
            clearTimeout(prevTimer);
            prevTimer = setTimeout(function () {
                VD.sampleOn = true;
                VD.displays = (S.displays || []).concat([VD.sampleDisplay]);
                boxes.forEach(function (x) { x.box._render(x.sc.step, d.vars); });
            }, 120);
        }
        ed.appendChild(h('div', { class: 'vd-prev-sticky vd-prev-grid' }, boxes.map(function (x) { return x.wrap; })));
        ed.appendChild(h('div', { class: 'vd-row' }, [h('label', { text: 'Nom' }), h('input', { type: 'text', value: d.name, style: 'width:300px', oninput: function (e) { d.name = e.target.value; } })]));
        var fields = h('div', { class: 'vd-fields' });
        VD.themeFields.forEach(function (f) {
            fields.appendChild(h('label', { text: f[1] }));
            fields.appendChild(fieldInput({ type: f[2] }, d.vars[f[0]], function (v) { d.vars[f[0]] = v; showPrev(); }));
        });
        ed.appendChild(fields);
        ed.appendChild(h('p', { class: 'vd-hint', text: 'Le logo et l\'image de fond sont des URL (ex. /Modules/Custom/VideoDirector/data/logo.png ou une image du serveur).' }));
        ed.appendChild(h('div', { class: 'vd-bar' }, [
            h('button', { class: 'pri', text: 'Enregistrer le thème', onclick: function () {
                var out = clone(d); delete out._src;
                call({ action: 'theme_save', theme: out }, true).then(function () { themeSel = out.id; themeDraft = null; toast('Thème enregistré'); refresh(); });
            } }),
            h('button', { text: 'Dupliquer', title: 'Dupliquer', onclick: function () { duplicate('theme_save', 'theme', 'theme', d, function (id) { themeSel = id; themeDraft = null; }); } }),
            h('button', { class: 'dng', text: 'Supprimer', onclick: function () {
                if (themeSel === '__new') { themeDraft = null; themeSel = null; renderThemes(false); return; }
                if (confirm('Supprimer ce thème ?')) call({ action: 'theme_delete', id: d.id }, true).then(function () { themeDraft = null; themeSel = null; refresh(); });
            } })
        ]));
        lockDefault(ed, d);
        devBar(ed, 'themes', d, function () { themeDraft = null; });
        showPrev();
    }

    call({ action: 'init' }, true)
        .then(function () { return VD.data({ type: 'meta' }).then(function (m) { if (m.status === 'ok') META = m; }).catch(function () {}); })
        .then(function () { refresh(); })
        .catch(function () { root.textContent = 'Impossible de charger la régie (droits ACL ?).'; });
});
