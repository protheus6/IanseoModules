/** VideoDirector - Mire de réglage du calage : repères dans les angles et sur les côtés, quadrillage, zones de sécurité, cercle (contrôle du rapport largeur/hauteur). */
(function (VD) {
    /** Mire simple et contrastée (noir sur blanc) : limite de l'image, limite de la zone utile (5 %), équerres des angles, repères du milieu des côtés, croix et cercle centraux. */
    function simple(screenNo) {
        var W = 1920, H = 1080, o = [];
        function rect(x, y, w, h, st) { o.push('<rect x="' + x + '" y="' + y + '" width="' + w + '" height="' + h + '" ' + st + '/>'); }
        function line(x1, y1, x2, y2, c, w) { o.push('<line x1="' + x1 + '" y1="' + y1 + '" x2="' + x2 + '" y2="' + y2 + '" stroke="' + c + '" stroke-width="' + w + '"/>'); }
        function text(x, y, s, size, fill, anchor) { o.push('<text x="' + x + '" y="' + y + '" font-family="Arial,sans-serif" font-weight="700" font-size="' + size + '" fill="' + fill + '" text-anchor="' + (anchor || 'middle') + '">' + s + '</text>'); }
        o.push('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + W + ' ' + H + '" width="' + W + '" height="' + H + '">');
        rect(0, 0, W, H, 'fill="#fff"');
        line(0, 0, W, H, '#bbb', 3); line(W, 0, 0, H, '#bbb', 3);
        /* croix et cercle centraux */
        line(W / 2, 0, W / 2, H, '#000', 6); line(0, H / 2, W, H / 2, '#000', 6);
        o.push('<circle cx="' + W / 2 + '" cy="' + H / 2 + '" r="330" fill="#fff" stroke="#000" stroke-width="10"/>');
        /* limite de la zone utile (5 %) en rouge */
        rect(96, 54, W - 192, H - 108, 'fill="none" stroke="#e00000" stroke-width="8"');
        text(W / 2, 54 + 46, 'LIMITE DE LA ZONE UTILE (5 %)', 34, '#e00000');
        /* limite de l'image : cadre noir épais */
        rect(12, 12, W - 24, H - 24, 'fill="none" stroke="#000" stroke-width="24"');
        /* angles : triangles noirs avec libellé blanc */
        var cs = [['HG', 0, 0, 1, 1], ['HD', W, 0, -1, 1], ['BG', 0, H, 1, -1], ['BD', W, H, -1, -1]];
        cs.forEach(function (c) {
            var x = c[1], y = c[2], dx = c[3], dy = c[4];
            o.push('<polygon points="' + x + ',' + y + ' ' + (x + dx * 260) + ',' + y + ' ' + x + ',' + (y + dy * 260) + '" fill="#000"/>');
            text(x + dx * 78, y + dy * 78 + 14, c[0], 44, '#fff');
        });
        /* milieu de chaque côté : barre noire avec libellé blanc */
        var ms = [['HAUT', W / 2 - 90, 24, 180, 56], ['BAS', W / 2 - 90, H - 80, 180, 56], ['GAUCHE', 24, H / 2 - 28, 190, 56], ['DROITE', W - 214, H / 2 - 28, 190, 56]];
        ms.forEach(function (m) { rect(m[1], m[2], m[3], m[4], 'fill="#000"'); text(m[1] + m[3] / 2, m[2] + 40, m[0], 32, '#fff'); });
        /* texte central */
        rect(W / 2 - 300, H / 2 - 100, 600, 200, 'fill="#fff" stroke="#000" stroke-width="6"');
        text(W / 2, H / 2 - 20, 'ÉCRAN ' + screenNo, 84, '#000');
        text(W / 2, H / 2 + 30, 'Cercle rond = proportions justes', 28, '#000');
        o.push('<text class="vd-mire-vals" x="' + W / 2 + '" y="' + (H / 2 + 70) + '" font-family="Arial,sans-serif" font-weight="700" font-size="24" fill="#000" text-anchor="middle"></text>');
        o.push('<text class="vd-mire-win" x="' + W / 2 + '" y="' + (H / 2 + 98) + '" font-family="Arial,sans-serif" font-size="20" fill="#444" text-anchor="middle"></text>');
        o.push('</svg>');
        return o.join('');
    }

    /** Renvoie le SVG de la mire en coordonnées de la scène 1920x1080 : simple (contrastée), full (fond sombre avec quadrillage) ou light (repères seuls sur la page). */
    VD.mireSvg = function (mode, screenNo) {
        if (mode === 'simple') return simple(screenNo);
        var full = mode === 'full';
        var W = 1920, H = 1080, o = [];
        function line(x1, y1, x2, y2, c, w, d) { o.push('<line x1="' + x1 + '" y1="' + y1 + '" x2="' + x2 + '" y2="' + y2 + '" stroke="' + c + '" stroke-width="' + w + '"' + (d ? ' stroke-dasharray="' + d + '"' : '') + '/>'); }
        function rect(x, y, w, h, st) { o.push('<rect x="' + x + '" y="' + y + '" width="' + w + '" height="' + h + '" ' + st + '/>'); }
        function text(x, y, s, size, fill, anchor, extra) { o.push('<text x="' + x + '" y="' + y + '" font-family="Arial,sans-serif" font-weight="700" font-size="' + size + '" fill="' + fill + '" text-anchor="' + (anchor || 'middle') + '" ' + (extra || '') + '>' + s + '</text>'); }
        o.push('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + W + ' ' + H + '" width="' + W + '" height="' + H + '">');
        if (full) rect(0, 0, W, H, 'fill="#14181f"');
        var i, gc = full ? 'rgba(255,255,255,.28)' : 'rgba(255,255,255,.55)';
        /* quadrillage : cases carrées de 120 px (16 x 9) */
        for (i = 120; i < W; i += 120) line(i, 0, i, H, gc, i === W / 2 ? 0 : 2);
        for (i = 120; i < H; i += 120) line(0, i, W, i, gc, i === H / 2 ? 0 : 2);
        line(W / 2, 0, W / 2, H, '#ffffff', 4); line(0, H / 2, W, H / 2, '#ffffff', 4);
        line(0, 0, W, H, 'rgba(255,255,255,.35)', 2); line(W, 0, 0, H, 'rgba(255,255,255,.35)', 2);
        /* cercles centrés : ronds si le rapport largeur/hauteur est bon */
        o.push('<circle cx="' + W / 2 + '" cy="' + H / 2 + '" r="480" fill="none" stroke="#fff" stroke-width="4"/>');
        o.push('<circle cx="' + W / 2 + '" cy="' + H / 2 + '" r="240" fill="none" stroke="#fff" stroke-width="3"/>');
        /* zones de sécurité 5 % et 10 % */
        rect(96, 54, W - 192, H - 108, 'fill="none" stroke="#ffd400" stroke-width="4" stroke-dasharray="24 12"');
        rect(192, 108, W - 384, H - 216, 'fill="none" stroke="#00e5ff" stroke-width="4" stroke-dasharray="24 12"');
        text(110, 92, '5 %', 26, '#ffd400', 'start'); text(206, 146, '10 %', 26, '#00e5ff', 'start');
        /* graduations le long des bords (tous les 60 px, numéro tous les 120 px) */
        for (i = 60; i < W; i += 60) {
            var big = i % 120 === 0, len = big ? 40 : 22;
            line(i, 0, i, len, '#fff', 3); line(i, H, i, H - len, '#fff', 3);
            if (big) { text(i, 72, String(i), 22, '#fff'); text(i, H - 50, String(i), 22, '#fff'); }
        }
        for (i = 60; i < H; i += 60) {
            var bg = i % 120 === 0, ln = bg ? 40 : 22;
            line(0, i, ln, i, '#fff', 3); line(W, i, W - ln, i, '#fff', 3);
            if (bg) { text(58, i + 8, String(i), 22, '#fff', 'start'); text(W - 58, i + 8, String(i), 22, '#fff', 'end'); }
        }
        /* repères d'angle : équerre de couleur + libellé (HG rouge, HD vert, BG bleu, BD jaune) */
        var cs = [['HG', 0, 0, 1, 1, '#ff3b30'], ['HD', W, 0, -1, 1, '#34c759'], ['BG', 0, H, 1, -1, '#0a84ff'], ['BD', W, H, -1, -1, '#ffd60a']];
        cs.forEach(function (c) {
            var x = c[1], y = c[2], dx = c[3], dy = c[4], col = c[5];
            var ax = x + dx * 11, ay = y + dy * 11;   /* décalé de la moitié du trait pour rester entièrement visible */
            o.push('<path d="M' + ax + ' ' + (y + dy * 220) + ' L' + ax + ' ' + ay + ' L' + (x + dx * 220) + ' ' + ay + '" fill="none" stroke="' + col + '" stroke-width="22"/>');
            rect(x + (dx > 0 ? 18 : -88), y + (dy > 0 ? 18 : -88), 70, 70, 'fill="' + col + '"');
            text(x + dx * 53, y + dy * 53 + 12, c[0], 34, '#000');
        });
        /* repères du milieu de chaque côté : triangle vers l'intérieur */
        var ms = [['HAUT', W / 2, 0, 0, 1], ['BAS', W / 2, H, 0, -1], ['GAUCHE', 0, H / 2, 1, 0], ['DROITE', W, H / 2, -1, 0]];
        ms.forEach(function (m) {
            var x = m[1], y = m[2], dx = m[3], dy = m[4];
            var p = dx === 0 ? [x - 40, y, x + 40, y, x, y + dy * 70] : [x, y - 40, x, y + 40, x + dx * 70, y];
            o.push('<polygon points="' + p.join(' ') + '" fill="#ff9500"/>');
            if (dx === 0) text(x, y + dy * 112 + (dy > 0 ? 0 : 0), m[0], 30, '#ff9500');
            else text(dx > 0 ? 10 : W - 10, y + 96, m[0], 24, '#ff9500', dx > 0 ? 'start' : 'end');
        });
        /* cadre extérieur */
        rect(3, 3, W - 6, H - 6, 'fill="none" stroke="#ff2d2d" stroke-width="6"');
        /* bloc d'informations au centre */
        rect(W / 2 - 430, H / 2 - 120, 860, 240, 'fill="rgba(0,0,0,.72)" stroke="#fff" stroke-width="2"');
        text(W / 2, H / 2 - 52, 'ÉCRAN ' + screenNo, 64, '#fff');
        text(W / 2, H / 2 - 6, '1920 × 1080  ·  16:9', 34, '#ffd400');
        o.push('<text class="vd-mire-vals" x="' + W / 2 + '" y="' + (H / 2 + 44) + '" font-family="Arial,sans-serif" font-weight="700" font-size="30" fill="#fff" text-anchor="middle"></text>');
        o.push('<text class="vd-mire-win" x="' + W / 2 + '" y="' + (H / 2 + 88) + '" font-family="Arial,sans-serif" font-size="26" fill="#bbb" text-anchor="middle"></text>');
        o.push('</svg>');
        return o.join('');
    };
})(window.VD);
