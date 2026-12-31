/** VideoDirector - Widgets de la liste de départ : liste des cibles et liste des archers par catégorie. */
(function (VD) {

    /** Définition des colonnes communes (cible, archer, club, catégorie) à la taille donnée. */
    function defs(d, k) {
        return {
            target: { w: [VD.px(130, k)], h: ['Cible'], cell: function (r) { return [{ t: r.target, cls: 'c-target' }]; } },
            name: { w: ['minmax(0,1.5fr)'], h: ['Archer'], cell: function (r) { return [{ t: r.name, cls: 'c-name' }]; } },
            club: { w: ['minmax(0,0.7fr)'], h: ['Club'], cell: function (r) { return [{ t: r.club, cls: 'c-club', club: true, logo: r.logo ? r.ccode : '' }]; } },
            cat: { w: [VD.px(170, k)], h: ['Catégorie'], cell: function (r) { return [{ t: r.cat, cls: 'c-cat' }]; } },
            cat_full: { w: ['minmax(0,1fr)'], h: ['Catégorie'], cell: function (r) { return [{ t: r.catname || r.cat, cls: 'c-cat' }]; } },
            session: { w: [VD.px(190, k)], h: ['Départ'], cell: function (r) { return [{ t: 'Départ ' + r.session, cls: 'c-cat' }]; } }
        };
    }
    var COLUMN_CHOICES = [['target', 'Cible'], ['name', 'Archer'], ['club', 'Club'], ['cat', 'Catégorie (abrégé)'], ['cat_full', 'Catégorie (nom complet)'], ['session', 'Départ']];

    /** Champs d'affichage communs aux deux listes (mode, colonnes, pagination, défilement, logos, rafraîchissement). */
    function layoutFields(defaultColumns) {
        return [
            { key: 'mode', label: 'Affichage', type: 'select', default: 'pages', options: [['pages', 'Page par page'], ['scroll', 'Défilement continu']] },
            { key: 'cols', label: 'Colonnes d\'affichage', type: 'select', default: '1', options: [['1', '1 Colonne'], ['2', '2 Colonnes, En alternance'], ['2m', '2 Colonnes, coupé au milieu']] },
            { key: 'per_page', label: 'Lignes par colonne (page par page)', type: 'number', default: 12 },
            { key: 'overflow', label: 'Liste trop longue pour une page', type: 'select', default: 'split', options: [['split', 'La découper en plusieurs pages'], ['scroll', 'La faire défiler dans la page']], when: ['mode', 'pages'] },
            { key: 'page_seconds', label: 'Secondes par page', type: 'number', default: 8 },
            VD.pageFields(['mode', 'pages'])[0], VD.pageFields(['mode', 'pages'])[1],
            { key: 'scroll_speed', label: 'Vitesse de défilement (px/s)', type: 'number', default: 50 },
            { key: 'scroll_delay', label: 'Délai de défilement (s, avant le départ)', type: 'number', default: 2 },
            { key: 'row_height', label: 'Hauteur de ligne (défilement, px)', type: 'number', default: 64 },
            { key: 'columns', label: 'Colonnes (ordre)', type: 'columns', default: defaultColumns, choices: COLUMN_CHOICES },
            { key: 'show_header', label: 'En-têtes de colonnes', type: 'select', default: '0', options: [['0', 'Non'], ['1', 'Oui']] },
            { key: 'show_logo', label: 'Logo du club (s\'il existe)', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'refresh', label: 'Rafraîchir toutes les (s)', type: 'number', default: 60 }
        ];
    }

    /** Libellé du départ pour le sous-titre. */
    function sessionLabel(o, res) { return +o.session > 0 ? 'Départ ' + o.session : (+o.session < 0 ? (res > 0 ? 'Départ ' + res : 'Prochain départ') : 'Tous les départs'); }

    /** Compare deux archers par ordre alphabétique. */
    function byName(a, b) { return a.name.localeCompare(b.name, 'fr'); }
    /** Compare deux archers par cible (numéro puis lettre). */
    function byTarget(a, b) { return (a.session - b.session) || (a.tnum - b.tnum) || String(a.target).localeCompare(String(b.target)); }

    VD.register('startlist', {
        label: 'Liste des cibles',
        fields: [
            { key: 'session', label: 'Départ', type: 'session', default: '0' },
            { key: 'title', label: 'Titre', type: 'text', default: 'Liste des cibles' },
            { key: 'sort', label: 'Tri', type: 'select', default: 'target', options: [['target', 'Par cible'], ['alpha', 'Alphabétique']] }
        ].concat(layoutFields(['target', 'name', 'club', 'cat'])),
        /** Affiche tous les archers du départ, triés par cible ou par ordre alphabétique. */
        render: function (el, o, ctx) {
            var resolved = 0;    /* départ réellement affiché (utile pour « Prochain ») */
            VD.listWidget(el, o, {
                ctx: ctx,
                /** Paramètres de la requête à l'API de données. */
                params: function (o) { return { type: 'startlist', session: o.session || 0 }; },
                /** Un seul groupe : tous les archers, triés. */
                groups: function (d) {
                    resolved = d.session;
                    var rows = d.rows.slice().sort(o.sort === 'alpha' ? byName : byTarget);
                    return [{ name: null, rows: rows }];
                },
                /** Par cible : une cible entière par colonne, en alternance. */
                altKey: function (r) { return o.sort === 'alpha' ? null : r.session + '|' + r.tnum; },
                defaultColumns: ['target', 'name', 'club', 'cat'],
                defaultTitle: 'Liste des cibles',
                emptyText: 'Aucun archer',
                /** Sous-titre de page : départ choisi et numéro de partie. */
                subtitle: function (p) { return sessionLabel(o, resolved) + (p.parts > 1 ? '  ·  ' + p.part + '/' + p.parts : ''); },
                defs: defs
            });
        }
    });

    VD.register('archers', {
        label: 'Liste des archers (par catégorie)',
        fields: [
            { key: 'categories', label: 'Catégories (arme, sexe, âge)', type: 'categories', default: [] },
            { key: 'title', label: 'Titre (sinon nom de la catégorie)', type: 'text', default: '' },
            { key: 'sort', label: 'Tri dans la catégorie', type: 'select', default: 'alpha', options: [['alpha', 'Alphabétique'], ['target', 'Par cible']] },
            { key: 'group_mode', label: 'Regroupement', type: 'select', default: 'one', options: [['one', 'Une catégorie par page'], ['pack', 'Regrouper les petites catégories']] }
        ].concat(layoutFields(['name', 'club', 'target'])),
        /** Affiche les archers regroupés par catégorie (division et classe), dans l'ordre d'Ianseo. */
        render: function (el, o, ctx) {
            VD.listWidget(el, o, {
                ctx: ctx,
                /** Paramètres de la requête à l'API de données. */
                params: function (o) { return { type: 'startlist', session: 0, cat: (Array.isArray(o.categories) ? o.categories : []).join(',') }; },
                /** Un groupe par catégorie, dans l'ordre d'affichage d'Ianseo. */
                groups: function (d) {
                    var map = {}, list = [];
                    d.rows.forEach(function (r) {
                        var key = r.catcode || r.cat;
                        if (!map[key]) { map[key] = { name: r.catname || r.cat, ord: r.cord || 0, rows: [] }; list.push(map[key]); }
                        map[key].rows.push(r);
                    });
                    list.sort(function (a, b) { return (a.ord - b.ord) || a.name.localeCompare(b.name, 'fr'); });
                    list.forEach(function (g) { g.rows.sort(o.sort === 'target' ? byTarget : byName); });
                    return list;
                },
                defaultColumns: ['name', 'club', 'target'],
                defaultTitle: 'Liste des archers',
                emptyText: 'Aucun archer',
                /** Sous-titre de page : seulement le numéro de partie, s'il y en a plusieurs. */
                subtitle: function (p) { return p.parts > 1 ? p.part + '/' + p.parts : ''; },
                defs: defs
            });
        }
    });
})(window.VD);
