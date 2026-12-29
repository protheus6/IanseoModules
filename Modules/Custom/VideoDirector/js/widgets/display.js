/** VideoDirector - Widget d'affichage personnalisé (titres, textes, images). */
(function (VD) {
    var TITLE = { s: 56, m: 84, l: 120, xl: 170 };
    var TEXT = { s: 34, m: 48, l: 68, xl: 96 };

    /** Retrouve un affichage personnalisé par son identifiant. */
    VD.findDisplay = function (id) {
        var list = VD.displays || [];
        for (var i = 0; i < list.length; i++) if (String(list[i].id) === String(id)) return list[i];
        return null;
    };
    /** Renvoie l'URL de l'image d'un bloc (lien, image du thème, image Ianseo ou image téléversée). */
    VD.mediaUrl = function (b) {
        var base = window.VD_BASE || '';
        if (b.src === 'ianseo_L') return base + 'tourlogo.php?t=L';
        if (b.src === 'ianseo_R') return base + 'tourlogo.php?t=R';
        if (b.src === 'ianseo_B') return base + 'tourlogo.php?t=B';
        if (b.src === 'media') return b.media ? base + 'media.php?f=' + encodeURIComponent(b.media) : '';
        return b.url || '';
    };
    /** Renvoie le libellé d'un bloc pour l'éditeur. */
    VD.displayBlockLabel = function (b) {
        return { title: 'Titre', text: 'Texte', image: 'Image', spacer: 'Espace' }[b.type] || b.type;
    };

    /** Construit l'affichage personnalisé : fond, panneau et blocs de titre, texte, image ou espace. */
    function render(el, o) {
        var d = VD.findDisplay(o.display_id);
        var box = VD.el('div', 'cd');
        if (!d) { box.appendChild(VD.el('div', 'lw-empty', o.display_id ? 'Affichage introuvable' : 'Aucun affichage choisi')); el.appendChild(box); return; }
        if (d.bg_color) box.style.background = d.bg_color;
        if (d.bg_image) { box.style.backgroundImage = 'url("' + String(d.bg_image).replace(/["\\]/g, '') + '")'; box.className += ' cd-bgimg'; }
        var col = VD.el('div', 'cd-col cd-v-' + (d.valign || 'center') + (d.panel ? ' cd-panel' : ''));
        (d.blocks || []).forEach(function (b, i) {
            var n;
            if (b.type === 'title' || b.type === 'text') {
                n = VD.el('div', b.type === 'title' ? 'cd-title' : 'cd-text', b.text || '');
                n.style.fontSize = (b.type === 'title' ? TITLE : TEXT)[b.size || 'm'] + 'px';
                if (b.color) n.style.color = b.color;
                if (b.bold) n.style.fontWeight = '800';
            } else if (b.type === 'image') {
                n = VD.el('div', 'cd-img');
                var src = VD.mediaUrl(b);
                if (b.src === 'theme') {
                    var tl = VD.el('div', 'cd-themelogo'); tl.style.height = (b.height || 300) + 'px'; tl.style.width = Math.round((b.height || 300) * 1.6) + 'px'; n.appendChild(tl);
                } else if (src) {
                    var img = Object.assign(document.createElement('img'), { decoding: 'async' });
                    img.src = src; img.style.height = (b.height || 300) + 'px';
                    img.onerror = function () { img.remove(); };
                    n.appendChild(img);
                }
            } else {
                n = VD.el('div', 'cd-space');
                n.style.height = (b.height || 40) + 'px';
            }
            n.style.textAlign = b.align || 'center';
            if (b.type === 'image') n.style.justifyContent = b.align === 'left' ? 'flex-start' : b.align === 'right' ? 'flex-end' : 'center';
            n.style.animationDelay = (i * 120) + 'ms';
            col.appendChild(n);
        });
        box.appendChild(col);
        el.appendChild(box);
    }

    VD.register('display', {
        label: 'Affichage personnalisé',
        fields: [{ key: 'display_id', label: 'Affichage', type: 'display', default: '' }],
        /** Signature du contenu, pour redessiner quand l'affichage est modifié dans la régie. */
        sig: function (o) { return JSON.stringify(VD.findDisplay(o.display_id)); },
        /** Affiche l'affichage personnalisé choisi dans le pas. */
        render: function (el, o) { render(el, o); }
    });
})(window.VD);
