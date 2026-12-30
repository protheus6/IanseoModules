/** VideoDirector - Widget « Informations pratiques » : diaporama d'images avec une durée par image. */
(function (VD) {
    /** Nettoie une adresse d'image pour l'utiliser dans une propriété CSS url(). */
    function cssUrl(u) { return 'url("' + String(u).replace(/["\\()\s]/g, function (c) { return encodeURIComponent(c); }) + '")'; }

    /** Affiche le diaporama : une image à la fois, chacune pendant sa durée, en boucle. */
    function render(el, o, ctx) {
        var slides = (Array.isArray(o.slides) ? o.slides : []).filter(function (s) { return VD.mediaUrl(s); });
        var box = VD.el('div', 'ss' + (o.full === '1' || o.full === true ? ' ss-full' : ''));
        el.appendChild(box);
        if (!slides.length) { box.appendChild(VD.el('div', 'lw-empty', 'Aucune image dans le diaporama')); return; }
        var defSec = Math.max(1, +o.seconds || 8);
        var secs = slides.map(function (s) { return Math.max(1, +s.seconds || defSec); });
        var total = secs.reduce(function (a, b) { return a + b; }, 0);
        /** Heure serveur (heure locale dans l'aperçu de la régie, qui n'a pas d'heure serveur). */
        function now() { return VD.serverNow ? VD.serverNow() : Date.now(); }
        var start = (ctx && ctx.visitStart) || now(), shown = -1, timer = null, done = false;

        /** Construit la page d'une image. */
        function page(i) {
            var s = slides[i], inner = VD.el('div', 'ss-slide');
            var im = VD.el('div', 'ss-img' + (s.fit === 'cover' ? ' ss-cover' : ''));
            im.style.backgroundImage = cssUrl(VD.mediaUrl(s));
            inner.appendChild(im);
            if (s.caption) inner.appendChild(VD.el('div', 'ss-cap', s.caption));
            return inner;
        }
        /** Image à afficher à l'instant donné (les écrans qui jouent le même pas restent synchronisés). */
        function tick() {
            var t = (now() - start) / 1000;
            if (ctx && ctx.untilEnd && ctx.finish && t >= total && !done) { done = true; ctx.finish(0); }
            var m = (ctx && ctx.untilEnd) ? Math.min(t, total - 0.001) : (t % total), i = 0;
            if (m < 0) m = 0;
            while (i < secs.length - 1 && m >= secs[i]) { m -= secs[i]; i++; }
            if (i !== shown) { var first = shown < 0; shown = i; VD.swapPage(box, page(i), o, !first && slides.length > 1); }
        }
        tick();
        timer = setInterval(tick, 250);
        /** Libère la minuterie. */
        el._destroy = function () { clearInterval(timer); };
    }

    VD.register('slideshow', {
        label: 'Informations pratiques (diaporama d\'images)',
        endLabel: 'Fin du diaporama',
        fields: [
            { key: 'slides', label: 'Images', type: 'slides', default: [] },
            { key: 'seconds', label: 'Durée par défaut d\'une image (s)', type: 'number', default: 8 },
            { key: 'full', label: 'Image', type: 'select', default: '0', options: [['0', 'Dans la zone de contenu (marges du thème)'], ['1', 'Plein écran']] }
        ].concat(VD.pageFields()),
        /** Affiche le diaporama. */
        render: function (el, o, ctx) { render(el, o, ctx); }
    });
})(window.VD);
