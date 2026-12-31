/** VideoDirector - Calques affichés par-dessus la scène : bandeau et horloge. */
/** Retrouve un bandeau prédéfini par son identifiant. */
VD.findBanner = function (id) {
    var l = VD.banners || [];
    for (var i = 0; i < l.length; i++) if (String(l[i].id) === String(id)) return l[i];
    return null;
};
/** Construit l'image (SVG en data URI) d'un motif de bandeau : diag / diag2 / diagf rayures diagonales, vert / horiz rayures, check damier, dots pois, chev chevrons, diam losanges, grid quadrillage, cross croix, tri triangles, wave vagues. Taille = largeur d'une rayure ou d'une case. */
VD.patternUri = function (kind, color, size) {
    var s = Math.max(2, +size || 24), P = s * 2, COL = String(color || '#111111').replace(/[^#0-9a-zA-Z]/g, ''), body;
    if (kind === 'diag' || kind === 'diag2') body = "<polygon points='0,0 " + s + ",0 0," + s + "'/><polygon points='" + P + ",0 " + P + "," + s + " " + s + "," + P + " 0," + P + "'/>";
    else if (kind === 'diagf') { var q = Math.round(s / 2); body = "<polygon points='0,0 " + q + ",0 0," + q + "'/><polygon points='" + P + ",0 " + P + "," + q + " " + q + "," + P + " 0," + P + "'/>"; }
    else if (kind === 'vert') body = "<rect x='0' y='0' width='" + s + "' height='" + P + "'/>";
    else if (kind === 'horiz') body = "<rect x='0' y='0' width='" + P + "' height='" + s + "'/>";
    else if (kind === 'check') body = "<rect x='0' y='0' width='" + s + "' height='" + s + "'/><rect x='" + s + "' y='" + s + "' width='" + s + "' height='" + s + "'/>";
    else if (kind === 'chev') { var w = Math.round(s * 0.6); body = "<polyline fill='none' stroke='" + COL + "' stroke-width='" + w + "' points='" + (-s) + "," + (P * 0.25) + " 0," + (P * 0.75) + " " + s + "," + (P * 0.25) + " " + P + "," + (P * 0.75) + " " + (P + s) + "," + (P * 0.25) + "'/>"; }
    else if (kind === 'diam') body = "<polygon points='" + s + "," + (s * 0.2) + " " + (s * 1.8) + "," + s + " " + s + "," + (s * 1.8) + " " + (s * 0.2) + "," + s + "'/>";
    else if (kind === 'grid') { var g = Math.max(1, Math.round(s * 0.4)); body = "<rect x='0' y='0' width='" + P + "' height='" + g + "'/><rect x='0' y='0' width='" + g + "' height='" + P + "'/>"; }
    else if (kind === 'cross') { var cw = Math.max(2, Math.round(s * 0.5)); body = "<rect x='" + (s - cw / 2) + "' y='" + (s * 0.2) + "' width='" + cw + "' height='" + (s * 1.6) + "'/><rect x='" + (s * 0.2) + "' y='" + (s - cw / 2) + "' width='" + (s * 1.6) + "' height='" + cw + "'/>"; }
    else if (kind === 'tri') body = "<polygon points='" + s + "," + (s * 0.2) + " " + (s * 1.8) + "," + (s * 1.8) + " " + (s * 0.2) + "," + (s * 1.8) + "'/>";
    else if (kind === 'wave') { var ww = Math.round(s * 0.5); body = "<path fill='none' stroke='" + COL + "' stroke-width='" + ww + "' d='M" + (-s) + "," + s + " Q" + (-s * 0.5) + "," + (s * 1.8) + " 0," + s + " T" + s + "," + s + " T" + P + "," + s + " T" + (P + s) + "," + s + "'/>"; }
    else body = "<circle cx='" + s + "' cy='" + s + "' r='" + Math.round(s * 0.5) + "'/>";
    var tr = kind === 'diag2' ? " transform='translate(" + P + ",0) scale(-1,1)'" : '';
    var svg = "<svg xmlns='http://www.w3.org/2000/svg' width='" + P + "' height='" + P + "'><g fill='" + COL + "'" + tr + ">" + body + "</g></svg>";
    return 'data:image/svg+xml,' + encodeURIComponent(svg);
};
VD.registerOverlay('banner', {
    label: 'Bandeau de message',
    /** Affiche le bandeau (style du bandeau prédéfini, texte et position éventuellement modifiés, défilement facultatif). */
    render: function (el, o) {
        var b = VD.findBanner(o.banner_id) || {};
        var pp = o.position || b.position, pos = (pp === 'top' || pp === 'middle' || pp === 'full') ? pp : 'bottom';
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
        if (b.pattern) {   /* motif par-dessus la couleur de fond (image SVG : fonctionne aussi sur les anciens navigateurs) */
            var pat = VD.el('div', 'ov-pat');
            pat.style.backgroundImage = 'url("' + VD.patternUri(b.pattern, b.pattern_color || '#111111', b.pattern_size || 24) + '")';
            box.appendChild(pat);
        }
        var text = o.text != null ? o.text : (b.text || '');
        if (b.scroll) {
            box.className += ' ov-scroll';
            var track = VD.el('span', 'ov-track', text);
            box.appendChild(track);
            var w = Math.max(1920, text.length * (b.font_size || 52) * 0.55);
            track.style.animationDuration = Math.round((w + 1920) / (b.scroll_speed || 160)) + 's';
        } else {
            var tsp = VD.el('span', b.pattern && b.pattern_plate ? 'ov-plate' : '', text);
            if (b.pattern && b.pattern_plate) tsp.style.background = b.bg_color || 'var(--accent)';   /* pastille unie derrière le texte, pour qu'il reste lisible sur le motif */
            box.appendChild(tsp);
        }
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
