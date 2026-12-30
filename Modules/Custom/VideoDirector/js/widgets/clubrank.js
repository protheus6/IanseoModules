/** VideoDirector - Widget « Classement des clubs » : moyenne des archers de chaque club, par arme (moteur de liste commun). */
(function (VD) {
    /** Formate un nombre avec une virgule décimale. */
    function fmt(v, dec) { return v.toFixed(dec).replace('.', ','); }

    /** Définition des colonnes à la taille donnée. */
    function defs(d, k) {
        return {
            rank: { w: [VD.px(90, k)], h: ['Rang'], cell: function (r) { return [{ t: r.rank, cls: 'c-rank' }]; } },
            club: { w: ['minmax(0,1.6fr)'], h: ['Club'], cell: function (r) { return [{ t: r.club, cls: 'c-name', club: true, logo: r.logo ? r.ccode : '' }]; } },
            n: { w: [VD.px(150, k)], h: ['Archers'], hr: true, cell: function (r) { return [{ t: r.n, cls: 'c-dist' }]; } },
            avg: { w: [VD.px(190, k)], h: ['Moy. archer'], hr: true, cell: function (r) { return [{ t: fmt(r.avg, 1), cls: 'c-score' }]; } },
            arrow: { w: [VD.px(190, k)], h: ['Moy. flèche'], hr: true, cell: function (r) { return [{ t: r.arrow > 0 ? fmt(r.arrow, 2) : '–', cls: 'c-dist' }]; } },
            total: { w: [VD.px(160, k)], h: ['Total'], hr: true, cell: function (r) { return [{ t: r.total, cls: 'c-dist' }]; } }
        };
    }
    var COLUMN_CHOICES = [['rank', 'Rang'], ['club', 'Club'], ['n', 'Nombre d\'archers'], ['avg', 'Moyenne par archer'], ['arrow', 'Moyenne par flèche'], ['total', 'Total des archers retenus']];

    /** Calcule le classement des clubs de chaque arme à partir des résultats par catégorie. */
    function build(d, o) {
        var best = Math.max(0, Math.floor(+o.best_n || 0)), minN = Math.max(1, Math.floor(+o.min_archers || 1)), top = Math.max(0, Math.floor(+o.top || 0));
        var split = o.split_sex === '1' || o.split_sex === true, byArrow = o.by === 'arrow';
        var map = {}, list = [];
        (d.groups || []).forEach(function (g) {
            var sx = g.sex === 0 ? ' - Homme' : g.sex === 1 ? ' - Femme' : (g.sex === -1 ? ' - Mixte' : '');
            var key = (g.div || g.name) + (split ? '|' + g.sex : '');
            if (!map[key]) { map[key] = { name: (g.divname || g.name) + (split ? sx : ''), clubs: {}, ord: list.length, sx: g.sex }; list.push(map[key]); }
            (g.rows || []).forEach(function (r) {
                if (!(r.score > 0)) return;
                var ck = r.ccode || r.club, c = map[key].clubs[ck] || (map[key].clubs[ck] = { club: r.club, ccode: r.ccode, logo: r.logo, archers: [] });
                c.archers.push({ s: r.score, h: r.hits || 0 });
            });
        });
        list.sort(function (a, b) { return (a.ord - b.ord) || (a.sx - b.sx); });
        var groups = [];
        list.forEach(function (g) {
            var rows = [];
            Object.keys(g.clubs).forEach(function (k) {
                var c = g.clubs[k], a = c.archers.sort(function (x, y) { return y.s - x.s; });
                if (best > 0) a = a.slice(0, best);
                if (a.length < minN) return;
                var tot = 0, hits = 0; a.forEach(function (x) { tot += x.s; hits += x.h; });
                rows.push({ club: c.club, ccode: c.ccode, logo: c.logo, n: a.length, total: tot, avg: tot / a.length, arrow: hits > 0 ? tot / hits : 0 });
            });
            rows.sort(function (x, y) { return byArrow ? (y.arrow - x.arrow) || (y.avg - x.avg) : (y.avg - x.avg) || (y.arrow - x.arrow); });
            if (top > 0) rows = rows.slice(0, top);
            rows.forEach(function (r, i) { r.rank = i + 1; });
            if (rows.length) groups.push({ name: g.name, rows: rows });
        });
        return groups;
    }

    VD.register('clubrank', {
        label: 'Classement des clubs (par arme)',
        fields: [
            { key: 'title', label: 'Titre', type: 'text', default: 'Classement des clubs' },
            { key: 'by', label: 'Classer selon', type: 'select', default: 'archer', options: [['archer', 'La moyenne par archer (total moyen)'], ['arrow', 'La moyenne par flèche']] },
            { key: 'best_n', label: 'Meilleurs archers retenus par club (0 = tous)', type: 'number', default: 0 },
            { key: 'min_archers', label: 'Nombre minimum d\'archers pour figurer', type: 'number', default: 1 },
            { key: 'top', label: 'Nombre de clubs par arme (0 = tous)', type: 'number', default: 0 },
            { key: 'split_sex', label: 'Séparer hommes et femmes', type: 'select', default: '0', options: [['0', 'Non'], ['1', 'Oui']] },
            { key: 'group_mode', label: 'Regroupement', type: 'select', default: 'one', options: [['one', 'Une arme par page'], ['pack', 'Regrouper les petits groupes']] },
            { key: 'categories', label: 'Catégories prises en compte (arme, sexe, âge ; vide = toutes)', type: 'categories', default: [] },
            { key: 'mode', label: 'Affichage', type: 'select', default: 'pages', options: [['pages', 'Page par page'], ['scroll', 'Défilement continu']] },
            { key: 'cols', label: 'Colonnes d\'affichage', type: 'select', default: '1', options: [['1', '1 Colonne'], ['2', '2 Colonnes, En alternance'], ['2m', '2 Colonnes, coupé au milieu']] },
            { key: 'per_page', label: 'Lignes par colonne (page par page)', type: 'number', default: 10 },
            { key: 'page_seconds', label: 'Secondes par page', type: 'number', default: 8 },
            VD.pageFields(['mode', 'pages'])[0], VD.pageFields(['mode', 'pages'])[1],
            { key: 'scroll_speed', label: 'Vitesse de défilement (px/s)', type: 'number', default: 50 },
            { key: 'scroll_delay', label: 'Délai de défilement (s, avant le départ)', type: 'number', default: 2 },
            { key: 'row_height', label: 'Hauteur de ligne (défilement, px)', type: 'number', default: 64 },
            { key: 'columns', label: 'Colonnes (ordre)', type: 'columns', default: ['rank', 'club', 'n', 'avg', 'arrow'], choices: COLUMN_CHOICES },
            { key: 'show_header', label: 'En-têtes de colonnes', type: 'select', default: '0', options: [['0', 'Non'], ['1', 'Oui']] },
            { key: 'show_logo', label: 'Logo du club (s\'il existe)', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'top3', label: 'Mettre en évidence le top 3', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'refresh', label: 'Rafraîchir toutes les (s)', type: 'number', default: 30 }
        ],
        /** Affiche le classement des clubs avec le moteur de liste. */
        render: function (el, o, ctx) {
            VD.listWidget(el, o, {
                ctx: ctx,
                /** Paramètres de la requête à l'API de données. */
                params: function (o) { return { type: 'results_cat', cat: (Array.isArray(o.categories) ? o.categories : []).join(',') }; },
                /** Un groupe par arme (ou par arme et genre). */
                groups: function (d) { return build(d, o); },
                defaultColumns: ['rank', 'club', 'n', 'avg', 'arrow'],
                defaultTitle: 'Classement des clubs',
                emptyText: 'Aucun score pour le moment',
                /** Sous-titre de page : critère de classement et numéro de partie. */
                subtitle: function (p) { return (o.by === 'arrow' ? 'Moyenne par flèche' : 'Moyenne par archer') + (p.parts > 1 ? '  ·  ' + p.part + '/' + p.parts : ''); },
                defs: defs
            });
        }
    });
})(window.VD);
