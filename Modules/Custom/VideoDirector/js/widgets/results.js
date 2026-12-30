/** VideoDirector - Widgets de résultats de qualification par épreuve et par catégorie. */
(function (VD) {

    /** Champs d'options communs aux résultats par épreuve et par catégorie. */
    function resultsFields(selector) {
        return [
            selector,
            { key: 'title', label: 'Titre (sinon nom de la catégorie)', type: 'text', default: '' },
            { key: 'mode', label: 'Affichage', type: 'select', default: 'pages', options: [['pages', 'Page par page'], ['scroll', 'Défilement continu']] },
            { key: 'group_mode', label: 'Regroupement', type: 'select', default: 'one', options: [['one', 'Un groupe par page'], ['pack', 'Regrouper les petits groupes']] },
            { key: 'cols', label: 'Colonnes d\'affichage', type: 'select', default: '1', options: [['1', '1 Colonne'], ['2', '2 Colonnes, En alternance'], ['2m', '2 Colonnes, coupé au milieu']] },
            { key: 'per_page', label: 'Lignes par colonne (page par page)', type: 'number', default: 10 },
            { key: 'overflow', label: 'Liste trop longue pour une page', type: 'select', default: 'split', options: [['split', 'La découper en plusieurs pages'], ['scroll', 'La faire défiler dans la page']], when: ['mode', 'pages'] },
            { key: 'page_seconds', label: 'Secondes par page', type: 'number', default: 8 },
            VD.pageFields(['mode', 'pages'])[0], VD.pageFields(['mode', 'pages'])[1],
            { key: 'scroll_speed', label: 'Vitesse de défilement (px/s)', type: 'number', default: 50 },
            { key: 'scroll_delay', label: 'Délai de défilement (s, avant le départ)', type: 'number', default: 2 },
            { key: 'row_height', label: 'Hauteur de ligne (défilement, px)', type: 'number', default: 64 },
            { key: 'columns', label: 'Colonnes (ordre)', type: 'columns', default: ['rank', 'name', 'club', 'dists', 'score'],
              choices: [['rank', 'Rang'], ['name', 'Archer'], ['club', 'Club'], ['dists', 'Score par distance'], ['tens', '10 / X'], ['avg', 'Moyenne par flèche'], ['score', 'Total'], ['tie', 'Départage (TB / PF)']] },
            { key: 'show_header', label: 'En-têtes de colonnes', type: 'select', default: '0', options: [['0', 'Non'], ['1', 'Oui']] },
            { key: 'show_logo', label: 'Logo du club (s\'il existe)', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'show_curve', label: 'Courbe de progression des volées (en fond de ligne)', type: 'select', default: '0', options: [['0', 'Non'], ['1', 'Oui']] },
            { key: 'show_trend', label: 'Flèche de montée / descente au classement (vert / rouge, sur le rang)', type: 'select', default: '0', options: [['0', 'Non'], ['1', 'Oui']] },
            { key: 'show_live', label: 'Pastille verte : archer en train de tirer (points saisis, feuille de marque non validée)', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'top3', label: 'Mettre en évidence le top 3', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'show_tie', label: 'Départage des égalités (TB : barrage, PF : tirage au sort)', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'refresh', label: 'Rafraîchir toutes les (s)', type: 'number', default: 20 }
        ];
    }
    var QUAL = [
        { key: 'qualified', label: 'Qualifiés (ligne de coupure)', type: 'select', default: '0', options: [['0', 'Aucun'], ['event', 'Selon la première phase de l\'épreuve'], ['custom', 'Nombre fixe']] },
        { key: 'qualified_n', label: 'Nombre de qualifiés (fixe)', type: 'number', default: 8 }
    ];
    var QUAL_CAT = [
        { key: 'qualified', label: 'Ligne de coupure', type: 'select', default: '0', options: [['0', 'Aucune'], ['custom', 'Nombre fixe']] },
        { key: 'qualified_n', label: 'Nombre de qualifiés (fixe)', type: 'number', default: 8 }
    ];

    /** Indique si la courbe de progression est demandée (1) ou non (0). */
    function curveOf(o) { return (o.show_curve === '1' || o.show_curve === true) ? 1 : 0; }

    /** Indique si les flèches de montée et de descente au classement sont demandées (1) ou non (0). */
    function trendOf(o) { return (o.show_trend === '1' || o.show_trend === true) ? 1 : 0; }

    /** Indique si la pastille « en train de tirer » est demandée (1) ou non (0). */
    function liveOf(o) { return (o.show_live === '0' || o.show_live === false) ? 0 : 1; }

    /** Définition des colonnes disponibles (rang, nom, club, distances, moyenne, total...) à la taille donnée. */
    function defs(d, k) {
        var nd = d.ndist;
        var anyTie = (d.groups || []).some(function (g) { return (g.rows || []).some(function (r) { return r.tie; }); });
        var dw = [], dh = []; for (var i = 0; i < nd; i++) { dw.push(VD.px(130, k)); dh.push('Dist. ' + (i + 1)); }
        return {
            rank: { w: [VD.px(90, k)], h: ['Rang'], cell: function (r) { return [{ t: r.rank, cls: 'c-rank', trend: r.trend || 0 }]; } },
            name: { w: ['minmax(0,1.5fr)'], h: ['Archer'], cell: function (r) { return [{ t: r.name, cls: 'c-name', live: !!r.live }]; } },
            club: { w: ['minmax(0,0.7fr)'], h: ['Club'], cell: function (r) { return [{ t: r.club, cls: 'c-club', club: true, logo: r.logo ? r.ccode : '' }]; } },
            dists: nd > 1 ? { w: dw, h: dh, hr: true, cell: function (r) { return r.dists.map(function (s) { return { t: s, cls: 'c-dist' }; }); } } : null,
            tens: { w: [VD.px(130, k)], h: [VD.tensLabel(d)], hr: true, cell: function (r) { return [{ t: r.gold + ' / ' + r.xnine, cls: 'c-dist' }]; } },
            avg: { w: [VD.px(120, k)], h: ['Moy.'], hr: true, cell: function (r) { return [{ t: r.hits > 0 ? (r.score / r.hits).toFixed(2).replace('.', ',') : '–', cls: 'c-dist' }]; } },
            score: { w: [VD.px(140, k)], h: ['Total'], hr: true, cell: function (r) { return [{ t: r.score, cls: 'c-score' }]; } },
            tie: anyTie ? { w: [VD.px(130, k)], h: ['Départage'], cell: function (r) { return [{ t: r.tie || '', cls: 'c-tie' }]; } } : null
        };
    }

    /** Rendu commun des résultats : branche le moteur de liste sur les données de qualification. */
    function render(el, o, params, ctx) {
        /* départage (TB / PF) : colonne ajoutée à la fin si elle n'est pas déjà placée, sauf si l'option est désactivée */
        if (o.show_tie !== '0' && o.show_tie !== false) {
            var cols = (Array.isArray(o.columns) && o.columns.length) ? o.columns.slice() : ['rank', 'name', 'club', 'dists', 'score'];
            if (cols.indexOf('tie') < 0) cols.push('tie');
            o = Object.assign({}, o, { columns: cols });
        }
        VD.listWidget(el, o, {
            ctx: ctx,
            params: params,
            /** Extrait les groupes de résultats de la réponse de l'API. */
            groups: function (d) { return d.groups; },
            defaultColumns: ['rank', 'name', 'club', 'dists', 'score'],
            defaultTitle: 'Résultats',
            emptyText: 'Aucun résultat pour le moment',
            /** Sous-titre de page : « Qualifications » et numéro de partie. */
            subtitle: function (p) { return 'Qualifications' + (p.parts > 1 ? '  ·  ' + p.part + '/' + p.parts : ''); },
            defs: defs
        });
    }

    VD.register('results', {
        label: 'Résultats de qualification (par épreuve)',
        fields: resultsFields({ key: 'events', label: 'Épreuves', type: 'events', default: [] }).concat(QUAL, [{ key: 'show_finals', label: 'Pastille « Phases finales » sur le nom de l\'épreuve', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] }]),
        /** Affiche les résultats par épreuve. */
        render: function (el, o, ctx) { render(el, o, function (o) { return { type: 'results', event: VD.eventsOf(o).join(','), live: liveOf(o), curve: curveOf(o), trend: trendOf(o) }; }, ctx); }
    });

    VD.register('results_cat', {
        label: 'Résultats de qualification (par catégorie)',
        fields: resultsFields({ key: 'categories', label: 'Catégories (arme, sexe, âge)', type: 'categories', default: [] }).concat(QUAL_CAT),
        /** Affiche les résultats par catégorie d'archer. */
        render: function (el, o, ctx) {
            render(el, o, function (o) { return { type: 'results_cat', cat: (Array.isArray(o.categories) ? o.categories : []).join(','), live: liveOf(o), curve: curveOf(o), trend: trendOf(o) }; }, ctx);
        }
    });
})(window.VD);
