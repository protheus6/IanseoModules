/** VideoDirector - Widget « Score en direct » : liste des cibles avec les flèches de la volée en cours (au fil de la saisie dans ISK), le score de la volée, de la distance, le total et les 10 / X. */
(function (VD) {
    var FLASH_MS = 8000;

    /** Classe de couleur d'une flèche selon sa valeur (couleurs du blason : or, rouge, bleu, noir, blanc ; M = manqué). */
    function arrowClass(v) {
        if (v === '') return 'c-a-e';
        if (v === 'M') return 'c-a-m';
        if (v === 'X' || v === '10' || v === '9') return 'c-a-g';
        var n = parseInt(v, 10);
        if (isNaN(n)) return 'c-a-m';
        if (n >= 7) return 'c-a-r';
        if (n >= 5) return 'c-a-b';
        if (n >= 3) return 'c-a-k';
        return 'c-a-w';
    }

    /** Compare deux archers par cible (départ, numéro puis lettre). */
    function byTarget(a, b) { return (a.session - b.session) || (a.tnum - b.tnum) || String(a.target).localeCompare(String(b.target)); }
    /** Compare deux archers par ordre alphabétique. */
    function byName(a, b) { return a.name.localeCompare(b.name, 'fr'); }

    var COLUMN_CHOICES = [['target', 'Cible'], ['name', 'Archer'], ['club', 'Club'], ['cat', 'Catégorie (abrégé)'], ['cat_full', 'Catégorie (nom complet)'], ['arrows', 'Flèches de la volée'], ['prog', 'Avancement (distance · volée)'], ['end', 'Score de la volée'], ['dist', 'Score de la série (distance)'], ['total', 'Total'], ['tens', '10 / X']];

    VD.register('livescore', {
        label: 'Score en direct (liste des cibles)',
        fields: [
            { key: 'session', label: 'Départ', type: 'session', default: '0' },
            { key: 'title', label: 'Titre', type: 'text', default: 'Score en direct' },
            { key: 'sort', label: 'Tri', type: 'select', default: 'target', options: [['target', 'Par cible'], ['alpha', 'Alphabétique']] },
            { key: 'mode', label: 'Affichage', type: 'select', default: 'pages', options: [['pages', 'Page par page'], ['scroll', 'Défilement continu']] },
            { key: 'cols', label: 'Colonnes d\'affichage', type: 'select', default: '1', options: [['1', '1 Colonne'], ['2', '2 Colonnes, En alternance'], ['2m', '2 Colonnes, coupé au milieu']] },
            { key: 'per_page', label: 'Lignes par colonne (page par page)', type: 'number', default: 12 },
            { key: 'overflow', label: 'Liste trop longue pour une page', type: 'select', default: 'split', options: [['split', 'La découper en plusieurs pages'], ['scroll', 'La faire défiler dans la page']], when: ['mode', 'pages'] },
            { key: 'page_seconds', label: 'Secondes par page', type: 'number', default: 10 },
            VD.pageFields(['mode', 'pages'])[0], VD.pageFields(['mode', 'pages'])[1],
            { key: 'scroll_speed', label: 'Vitesse de défilement (px/s)', type: 'number', default: 50 },
            { key: 'scroll_delay', label: 'Délai de défilement (s, avant le départ)', type: 'number', default: 2 },
            { key: 'row_height', label: 'Hauteur de ligne (défilement, px)', type: 'number', default: 64 },
            { key: 'columns', label: 'Colonnes (ordre)', type: 'columns', default: ['target', 'name', 'arrows', 'end', 'dist', 'total', 'tens'], choices: COLUMN_CHOICES },
            { key: 'show_header', label: 'En-têtes de colonnes', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'show_logo', label: 'Logo du club (s\'il existe)', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'refresh', label: 'Actualisation des données (s)', type: 'number', default: 3 }
        ],
        /** Affiche les archers du départ avec leurs flèches saisies en direct. */
        render: function (el, o, ctx) {
            var track = { prev: null, at: {} };
            var resolved = 0;    /* départ réellement affiché (utile pour « Prochain ») */
            VD.listWidget(el, o, {
                ctx: ctx,
                minRefresh: 2,
                /** Paramètres de la requête à l'API de données. */
                params: function (o) { return { type: 'live', session: o.session || 0 }; },
                /** Un seul groupe : tous les archers du départ, triés. */
                groups: function (d) { resolved = d.session; return [{ name: null, rows: d.rows.slice().sort(o.sort === 'alpha' ? byName : byTarget) }]; },
                /** Par cible : une cible entière par colonne, en alternance. */
                altKey: function (r) { return o.sort === 'alpha' ? null : r.session + '|' + r.tnum; },
                defaultColumns: ['target', 'name', 'arrows', 'end', 'dist', 'total', 'tens'],
                defaultTitle: 'Score en direct',
                emptyText: 'Aucun archer',
                /** Sous-titre de page : départ choisi et numéro de partie. */
                subtitle: function (p) { return (+o.session > 0 ? 'Départ ' + o.session : (+o.session < 0 ? (resolved > 0 ? 'Départ ' + resolved : 'Prochain départ') : 'Tous les départs')) + (p.parts > 1 ? '  ·  ' + p.part + '/' + p.parts : ''); },
                /** Définition des colonnes ; repère aussi les flèches nouvellement saisies (mise en évidence quelques secondes). */
                defs: function (d, k) {
                    var na = d.narrows || 3, now = Date.now(), cur = {};
                    d.rows.forEach(function (r) {
                        cur[r.id] = { end: r.end, arrows: r.arrows };
                        var p = track.prev && track.prev[r.id];
                        if (!p) return;
                        r.arrows.forEach(function (v, i) {
                            if (v !== '' && (p.end !== r.end || p.arrows[i] !== v)) track.at[r.id + ':' + i] = now;
                        });
                    });
                    track.prev = cur;
                    var aw = [], ah = [];
                    for (var i = 0; i < na; i++) { aw.push(VD.px(68, k)); ah.push(String(i + 1)); }
                    return {
                        target: { w: [VD.px(105, k)], h: ['Cible'], cell: function (r) { return [{ t: r.target, cls: 'c-target' }]; } },
                        name: { w: ['minmax(0,1.5fr)'], h: ['Archer'], cell: function (r) { return [{ t: r.name, cls: 'c-name' }]; } },
                        club: { w: ['minmax(0,0.7fr)'], h: ['Club'], cell: function (r) { return [{ t: r.club, cls: 'c-club', club: true, logo: r.logo ? r.ccode : '' }]; } },
                        cat: { w: [VD.px(170, k)], h: ['Catégorie'], cell: function (r) { return [{ t: r.cat, cls: 'c-cat' }]; } },
                        cat_full: { w: ['minmax(0,1fr)'], h: ['Catégorie'], cell: function (r) { return [{ t: r.catname || r.cat, cls: 'c-cat' }]; } },
                        arrows: {
                            w: aw, h: ah, hc: true,
                            /** Une cellule par flèche de la volée en cours (vide tant que la flèche n'est pas saisie). */
                            cell: function (r) {
                                var out = [];
                                for (var i = 0; i < na; i++) {
                                    var v = r.arrows[i] || '', t = track.at[r.id + ':' + i];
                                    out.push({ t: v, cls: 'c-arrow ' + arrowClass(v) + (t && Date.now() - t < FLASH_MS ? ' c-new' : '') });
                                }
                                return out;
                            }
                        },
                        prog: { w: [VD.px(135, k)], h: ['Volée n°'], hr: true, cell: function (r) { return [{ t: r.end > 0 ? (d.ndist > 1 ? 'D' + r.dist + ' · ' : '') + r.end + '/' + r.ends : '–', cls: 'c-dist' }]; } },
                        end: { w: [VD.px(95, k)], h: ['Volée'], hr: true, cell: function (r) { return [{ t: r.end > 0 ? r.enda : '', cls: 'c-dist c-endsc' }]; } },
                        dist: { w: [VD.px(100, k)], h: ['Série'], hr: true, cell: function (r) { return [{ t: r.end > 0 ? r.dscore : '', cls: 'c-dist' }]; } },
                        total: { w: [VD.px(115, k)], h: ['Total'], hr: true, cell: function (r) { return [{ t: r.end > 0 ? r.score : '', cls: 'c-score' }]; } },
                        tens: { w: [VD.px(115, k)], h: [VD.tensLabel(d)], hr: true, cell: function (r) { return [{ t: r.end > 0 ? r.gold + ' / ' + r.xnine : '', cls: 'c-dist' }]; } }
                    };
                }
            });
        }
    });
})(window.VD);
