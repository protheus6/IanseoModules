/** VideoDirector - Widget de la liste de départ. */
VD.register('startlist', {
    label: 'Liste des archers (départ)',
    fields: [
        { key: 'session', label: 'Départ', type: 'session', default: '0' },
        { key: 'events', label: 'Épreuves', type: 'events', default: [] },
        { key: 'title', label: 'Titre', type: 'text', default: 'Liste de départ' },
        { key: 'sort', label: 'Tri', type: 'select', default: 'target', options: [['target', 'Par cible'], ['alpha', 'Alphabétique']] },
        { key: 'mode', label: 'Affichage', type: 'select', default: 'pages', options: [['pages', 'Page par page'], ['scroll', 'Défilement continu']] },
        { key: 'cols', label: 'Colonnes d\'affichage', type: 'select', default: '1', options: [['1', '1 colonne'], ['2', '2 colonnes']] },
        { key: 'per_page', label: 'Lignes par colonne (page par page)', type: 'number', default: 12 },
        { key: 'page_seconds', label: 'Secondes par page', type: 'number', default: 8 },
        VD.pageFields(['mode', 'pages'])[0], VD.pageFields(['mode', 'pages'])[1],
        { key: 'scroll_speed', label: 'Vitesse de défilement (px/s)', type: 'number', default: 50 },
        { key: 'row_height', label: 'Hauteur de ligne (défilement, px)', type: 'number', default: 64 },
        { key: 'columns', label: 'Colonnes (ordre)', type: 'columns', default: ['target', 'name', 'club', 'cat'],
          choices: [['target', 'Cible'], ['name', 'Archer'], ['club', 'Club'], ['cat', 'Catégorie']] },
        { key: 'show_logo', label: 'Logo du club (s\'il existe)', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
        { key: 'refresh', label: 'Rafraîchir toutes les (s)', type: 'number', default: 60 }
    ],
    /** Affiche la liste de départ (cibles, archers, clubs) par épreuve ou par départ. */
    render: function (el, o) {
        VD.listWidget(el, o, {
            /** Paramètres de la requête à l'API de données. */
            params: function (o) { return { type: 'startlist', session: o.session || 0, event: VD.eventsOf(o).join(',') }; },
            /** Transforme la liste de départ en groupes d'affichage. */
            groups: function (d) {
                var rows = d.rows.slice();
                if (o.sort === 'alpha') rows.sort(function (a, b) { return a.name.localeCompare(b.name, 'fr'); });
                return [{ name: null, rows: rows }];
            },
            defaultColumns: ['target', 'name', 'club', 'cat'],
            defaultTitle: 'Liste de départ',
            emptyText: 'Aucun archer',
            /** Sous-titre de page : départ choisi et numéro de partie. */
            subtitle: function (p) { return (+o.session > 0 ? 'Départ ' + o.session : 'Tous les départs') + (p.parts > 1 ? '  ·  ' + p.part + '/' + p.parts : ''); },
            /** Définition des colonnes de la liste de départ (cible, archer, club). */
            defs: function (d, k) {
                return {
                    target: { w: [VD.px(130, k)], cell: function (r) { return [{ t: r.target, cls: 'c-target' }]; } },
                    name: { w: ['minmax(0,1.5fr)'], cell: function (r) { return [{ t: r.name, cls: 'c-name' }]; } },
                    club: { w: ['minmax(0,0.7fr)'], cell: function (r) { return [{ t: r.club, cls: 'c-club', club: true, logo: r.logo ? r.ccode : '' }]; } },
                    cat: { w: [VD.px(170, k)], cell: function (r) { return [{ t: r.cat, cls: 'c-cat' }]; } }
                };
            }
        });
    }
});
