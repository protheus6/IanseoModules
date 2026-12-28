/** VideoDirector - Calques affichés par-dessus la scène : bandeau et horloge. */
/** Retrouve un bandeau prédéfini par son identifiant. */
VD.findBanner = function (id) {
    var l = VD.banners || [];
    for (var i = 0; i < l.length; i++) if (String(l[i].id) === String(id)) return l[i];
    return null;
};
VD.registerOverlay('banner', {
    label: 'Bandeau de message',
    /** Affiche le bandeau (style du bandeau prédéfini, texte et position éventuellement modifiés, défilement facultatif). */
    render: function (el, o) {
        var b = VD.findBanner(o.banner_id) || {};
        var pos = (o.position || b.position) === 'top' ? 'top' : 'bottom';
        el.className += ' ov-banner ov-' + pos;
        var box = VD.el('div', 'ov-banner-text');
        /** Convertit une couleur hexadécimale et une opacité en rgba(). */
        function rgba(hex, a) {
            var m = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(hex || ''); if (!m) return null;
            var h = m[1].length === 3 ? m[1].replace(/./g, '$&$&') : m[1];
            return 'rgba(' + parseInt(h.substr(0, 2), 16) + ',' + parseInt(h.substr(2, 2), 16) + ',' + parseInt(h.substr(4, 2), 16) + ',' + a + ')';
        }
        if (b.bg_color) box.style.background = rgba(b.bg_color, b.bg_opacity != null ? b.bg_opacity : 1) || b.bg_color;
        else if (b.bg_opacity != null && b.bg_opacity < 1) box.style.opacity = b.bg_opacity;
        if (b.text_color) box.style.color = b.text_color;
        if (b.font_size) box.style.fontSize = b.font_size + 'px';
        if (b.bold === false) box.style.fontWeight = '400';
        if (b.uppercase) box.style.textTransform = 'uppercase';
        if (b.align) box.style.textAlign = b.align;
        if (b.pad_y != null) { box.style.paddingTop = b.pad_y + 'px'; box.style.paddingBottom = b.pad_y + 'px'; }
        var text = o.text != null ? o.text : (b.text || '');
        if (b.scroll) {
            box.className += ' ov-scroll';
            var track = VD.el('span', 'ov-track', text);
            box.appendChild(track);
            var w = Math.max(1920, text.length * (b.font_size || 52) * 0.55);
            track.style.animationDuration = Math.round((w + 1920) / (b.scroll_speed || 160)) + 's';
        } else box.appendChild(VD.el('span', '', text));
        el.appendChild(box);
    }
});

VD.registerOverlay('clock', {
    label: 'Date et heure',
    /** Affiche l'horloge (date et heure) à la position demandée et la met à jour chaque seconde. */
    render: function (el, o) {
        var pos = /^(top|bottom)-(left|right|center)$/.test(o.position) ? o.position : 'top-right';
        el.className += ' ov-clock ov-c-' + pos;
        var showDate = o.show_date !== false && o.show_date !== '0', showTime = o.show_time !== false && o.show_time !== '0';
        var box = VD.el('div', 'ov-clock-box');
        var dEl = VD.el('div', 'ov-clock-date'), tEl = VD.el('div', 'ov-clock-time');
        if (showDate) box.appendChild(dEl);
        if (showTime) box.appendChild(tEl);
        el.appendChild(box);
        var secs = o.seconds === true || o.seconds === '1';
        /** Complète un nombre sur deux chiffres. */
        function pad(n) { return (n < 10 ? '0' : '') + n; }
        /** Met à jour la date et l'heure affichées. */
        function upd() {
            if (!el.isConnected && el.__t) { clearInterval(el.__t); return; }
            var d = new Date(VD.serverNow ? VD.serverNow() : Date.now());
            dEl.textContent = d.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
            tEl.textContent = pad(d.getHours()) + ':' + pad(d.getMinutes()) + (secs ? ':' + pad(d.getSeconds()) : '');
        }
        upd();
        el.__t = setInterval(upd, 1000);
    }
});
