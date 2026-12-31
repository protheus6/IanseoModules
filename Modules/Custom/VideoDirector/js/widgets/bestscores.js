/** VideoDirector - Widget « Meilleurs scores » : meilleur total ou plus grand nombre de 10 et X, par arme et genre (moteur de liste commun). */
(function (VD) {
    /** Définition des colonnes à la taille donnée. */
    function defs(d, k) {
        var nd = d.ndist, dw = [], dh = [];
        for (var i = 0; i < nd; i++) { dw.push(VD.px(130, k)); dh.push('Dist. ' + (i + 1)); }
        return {
            rank: { w: [VD.px(90, k)], h: ['Rang'], cell: function (r) { return [{ t: r.rank, cls: 'c-rank' }]; } },
            cat: { w: ['minmax(0,1.2fr)'], h: ['Arme et genre'], cell: function (r) { return [{ t: r.cat, cls: 'c-cat' }]; } },
            cat_abbr: { w: [VD.px(170, k)], h: ['Arme et genre'], cell: function (r) { return [{ t: r.catabbr || r.cat, cls: 'c-cat' }]; } },
            cl: { w: [VD.px(240, k)], h: ['Catégorie'], cell: function (r) { return [{ t: r.cl, cls: 'c-cat' }]; } },
            cl_abbr: { w: [VD.px(120, k)], h: ['Catégorie'], cell: function (r) { return [{ t: r.clabbr || r.cl, cls: 'c-cat' }]; } },
            name: { w: ['minmax(0,1.4fr)'], h: ['Archer'], cell: function (r) { return [{ t: r.name, cls: 'c-name' }]; } },
            club: { w: ['minmax(0,0.8fr)'], h: ['Club'], cell: function (r) { return [{ t: r.club, cls: 'c-club', club: true, logo: r.logo ? r.ccode : '' }]; } },
            dists: nd > 1 ? { w: dw, h: dh, hr: true, cell: function (r) { return r.dists.map(function (s) { return { t: s, cls: 'c-dist' }; }); } } : null,
            tens: { w: [VD.px(150, k)], h: [VD.tensLabel(d)], hr: true, cell: function (r) { return [{ t: r.gold + ' / ' + r.xnine, cls: 'c-dist' }]; } },
            avg: { w: [VD.px(120, k)], h: ['Moy.'], hr: true, cell: function (r) { return [{ t: r.hits > 0 ? (r.score / r.hits).toFixed(2).replace('.', ',') : '–', cls: 'c-dist' }]; } },
            score: { w: [VD.px(140, k)], h: ['Total'], hr: true, cell: function (r) { return [{ t: r.score, cls: 'c-score' }]; } }
        };
    }
    var COLUMN_CHOICES = [['rank', 'Rang'], ['cat', 'Arme et genre (nom complet)'], ['cat_abbr', 'Arme et genre (abrégé)'], ['cl', 'Catégorie, classe d\'âge (nom complet)'], ['cl_abbr', 'Catégorie, classe d\'âge (abrégé)'], ['name', 'Archer'], ['club', 'Club'], ['dists', 'Score par distance'], ['tens', '10 / X'], ['avg', 'Moyenne par flèche'], ['score', 'Total']];

    /** Compare deux lignes par nombre de 10, puis de X (ou 9), puis total. */
    function byTens(a, b) { return (b.gold - a.gold) || (b.xnine - a.xnine) || (b.score - a.score); }

    /** Regroupe les catégories (arme + classe d'âge + sexe) par arme et genre, toutes classes d'âge confondues : « Arc Classique - Homme »… */
    function byWeapon(d) {
        var map = {}, list = [];
        (d.groups || []).forEach(function (g) {
            var sx = g.sex === 0 ? 0 : g.sex === 1 ? 1 : 2, key = (g.div || g.name) + '|' + sx;
            if (!map[key]) { map[key] = { name: (g.divname || g.name) + (sx === 0 ? ' - Homme' : sx === 1 ? ' - Femme' : ' - Mixte'), abbr: (g.div || g.divname || g.name) + (sx === 0 ? ' H' : sx === 1 ? ' F' : ' Mixte'), sx: sx, di: list.length, rows: [] }; list.push(map[key]); }
            map[key].rows = map[key].rows.concat((g.rows || []).map(function (r) { return Object.assign({}, r, { cl: g.clname || g.name, clabbr: g.clcode || g.clname || g.name, catabbr: map[key].abbr }); }));
        });
        list.sort(function (a, b) { return (a.di - b.di) || (a.sx - b.sx); });
        return list;
    }

    /** Comparateur du classement choisi : nombre de 10 et X, ou total. */
    function cmp(o) { return o.kind === 'tens' ? byTens : function (a, b) { return (b.score - a.score) || byTens(a, b); }; }

    /** Construit les groupes (une arme et un genre chacun) avec les N meilleurs, ou une seule liste si demandé. */
    function build(d, o) {
        var n = Math.max(1, +o.per_cat || 3), c = cmp(o), groups = byWeapon(d).map(function (g) {
            var rows = g.rows.filter(function (r) { return r.score > 0; }).sort(c).slice(0, n).map(function (r) { return Object.assign({}, r, { cat: g.name, catabbr: g.abbr }); });
            return { name: g.name, rows: rows };
        }).filter(function (g) { return g.rows.length; });
        if (o.sort === 'score') {   /* une seule liste, du meilleur au moins bon */
            var all = [];
            groups.forEach(function (g) { all = all.concat(g.rows); });
            all.sort(c).forEach(function (r, i) { r.rank = i + 1; });
            return [{ name: null, rows: all }];
        }
        groups.forEach(function (g) { g.rows.forEach(function (r, i) { r.rank = i + 1; }); });
        return groups;
    }
    VD.register('bestscores', {
        label: 'Meilleurs scores (records du concours)',
        fields: [
            { key: 'title', label: 'Titre', type: 'text', default: 'Meilleurs scores' },
            { key: 'kind', label: 'Classement', type: 'select', default: 'total', options: [['total', 'Meilleur total'], ['tens', 'Plus grand nombre de 10 / X']] },
            { key: 'per_cat', label: 'Archers par arme et genre', type: 'number', default: 3 },
            { key: 'sort', label: 'Présentation', type: 'select', default: 'cat', options: [['cat', 'Par arme et genre (les N meilleurs de chacun)'], ['score', 'Une seule liste, du meilleur au moins bon']] },
            { key: 'group_mode', label: 'Regroupement', type: 'select', default: 'pack', options: [['pack', 'Regrouper les petits groupes'], ['one', 'Un groupe par page']], when: ['sort', 'cat'] },
            { key: 'categories', label: 'Catégories (arme, sexe, âge ; vide = toutes)', type: 'categories', default: [] },
            { key: 'mode', label: 'Affichage', type: 'select', default: 'pages', options: [['pages', 'Page par page'], ['scroll', 'Défilement continu']] },
            { key: 'cols', label: 'Colonnes d\'affichage', type: 'select', default: '1', options: [['1', '1 Colonne'], ['2', '2 Colonnes, En alternance'], ['2m', '2 Colonnes, coupé au milieu']] },
            { key: 'per_page', label: 'Lignes par colonne (page par page)', type: 'number', default: 10 },
            { key: 'page_seconds', label: 'Secondes par page', type: 'number', default: 8 },
            VD.pageFields(['mode', 'pages'])[0], VD.pageFields(['mode', 'pages'])[1],
            { key: 'scroll_speed', label: 'Vitesse de défilement (px/s)', type: 'number', default: 50 },
            { key: 'scroll_delay', label: 'Délai de défilement (s, avant le départ)', type: 'number', default: 2 },
            { key: 'row_height', label: 'Hauteur de ligne (défilement, px)', type: 'number', default: 64 },
            { key: 'columns', label: 'Colonnes (ordre)', type: 'columns', default: ['rank', 'name', 'club', 'cl', 'tens', 'score'], choices: COLUMN_CHOICES },
            { key: 'show_header', label: 'En-têtes de colonnes', type: 'select', default: '0', options: [['0', 'Non'], ['1', 'Oui']] },
            { key: 'show_logo', label: 'Logo du club (s\'il existe)', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'top3', label: 'Mettre en évidence le top 3', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'refresh', label: 'Rafraîchir toutes les (s)', type: 'number', default: 30 }
        ],
        /** Affiche les meilleurs scores avec le moteur de liste. */
        render: function (el, o, ctx) {
            var tl = '10 / X';   /* libellé des 10 et X du concours, d'après les données */
            VD.listWidget(el, o, {
                ctx: ctx,
                /** Paramètres de la requête à l'API de données. */
                params: function (o) { return { type: 'results_cat', cat: (Array.isArray(o.categories) ? o.categories : []).join(',') }; },
                /** Un groupe par arme et genre (ou une seule liste). */
                groups: function (d) { tl = VD.tensLabel(d); return build(d, o); },
                defaultColumns: ['rank', 'name', 'club', 'cl', 'tens', 'score'],
                defaultTitle: 'Meilleurs scores',
                emptyText: 'Aucun score pour le moment',
                /** Sous-titre de page : type de classement et numéro de partie. */
                subtitle: function (p) { return (o.kind === 'tens' ? 'Plus de ' + tl : 'Meilleur total') + (p.parts > 1 ? '  ·  ' + p.part + '/' + p.parts : ''); },
                defs: defs
            });
        }
    });
})(window.VD);
