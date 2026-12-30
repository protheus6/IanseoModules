/** VideoDirector - Widget « À suivre » : prochains matchs de phases finales et appel des archers (moteur de liste commun : pages ou défilement). */
(function (VD) {
    /** Abréviation d'une phase : Finale, Bronze, 1/2, 1/4, 1/8… */
    function phaseShort(n) { return n === 0 ? 'Finale' : n === 1 ? 'Bronze' : '1/' + n; }
    /** Complète un nombre sur deux chiffres. */
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    /** Libellé court d'un jour (AAAA-MM-JJ), vide pour le jour courant. */
    function dayLabel(iso) {
        var n = new Date(VD.serverNow ? VD.serverNow() : Date.now());
        if (iso === n.getFullYear() + '-' + pad(n.getMonth() + 1) + '-' + pad(n.getDate())) return '';
        var p = iso.split('-');
        return new Date(+p[0], +p[1] - 1, +p[2]).toLocaleDateString('fr-FR', { weekday: 'short', day: 'numeric', month: 'short' });
    }
    /** Nom d'un adversaire (« À déterminer » tant qu'il n'est pas connu). */
    function nm(x) { return x.known ? x.name : 'À déterminer'; }

    /** Définition des colonnes à la taille donnée. */
    function defs(d, k) {
        return {
            time: { w: [VD.px(190, k)], h: ['Heure'], cell: function (r) { return [{ t: r.live ? 'EN COURS' : r.time, cls: 'c-target' + (r.next ? '' : ' c-nolive'), live: !!r.hlOn }]; } },
            day: { w: [VD.px(190, k)], h: ['Jour'], cell: function (r) { return [{ t: dayLabel(r.date), cls: 'c-cat' }]; } },
            target: { w: [VD.px(130, k)], h: ['Cible'], cell: function (r) { return [{ t: r.target, cls: 'c-target' }]; } },
            ab: { w: ['minmax(0,2fr)'], h: ['Archers'], cell: function (r) { return [{ t: nm(r.a).length > nm(r.b).length ? nm(r.a) : nm(r.b), lines: [nm(r.a), nm(r.b)], cls: 'c-two' }]; } },
            a: { w: ['minmax(0,1fr)'], h: ['Archer 1'], cell: function (r) { return [{ t: nm(r.a), cls: 'c-name' }]; } },
            b: { w: ['minmax(0,1fr)'], h: ['Archer 2'], cell: function (r) { return [{ t: nm(r.b), cls: 'c-name' }]; } },
            clubs: { w: ['minmax(0,0.9fr)'], h: ['Clubs'], cell: function (r) { return [{ t: r.team ? '' : (r.a.club || '?') + ' / ' + (r.b.club || '?'), cls: 'c-club' }]; } },
            event: { w: [VD.px(190, k)], h: ['Épreuve'], cell: function (r) { return [{ t: r.event, cls: 'c-cat' }]; } },
            ename: { w: ['minmax(0,1.3fr)'], h: ['Épreuve'], cell: function (r) { return [{ t: r.ename, cls: 'c-cat' }]; } },
            phase: { w: [VD.px(150, k)], h: ['Phase'], cell: function (r) { return [{ t: phaseShort(r.ph), cls: 'c-cat' }]; } }
        };
    }
    var COLUMN_CHOICES = [['time', 'Heure'], ['day', 'Jour'], ['target', 'Cible'], ['ab', 'Les deux archers (2 lignes)'], ['a', 'Archer 1'], ['b', 'Archer 2'], ['clubs', 'Clubs'], ['event', 'Épreuve (code)'], ['ename', 'Épreuve (nom)'], ['phase', 'Phase']];
    var DEFAULT_COLUMNS = ['time', 'target', 'ab', 'event', 'phase'];

    VD.register('nextmatches', {
        label: 'À suivre (appel des archers)',
        fields: [
            { key: 'title', label: 'Titre', type: 'text', default: 'À suivre' },
            { key: 'team', label: 'Matchs', type: 'select', default: '2', options: [['2', 'Individuels et équipes'], ['0', 'Individuels'], ['1', 'Équipes']] },
            { key: 'events', label: 'Épreuves individuelles (vide = toutes)', type: 'events', default: [] },
            { key: 'team_events', label: 'Épreuves par équipes (vide = toutes)', type: 'team_events', default: [] },
            { key: 'day', label: 'Jours', type: 'select', default: 'all', options: [['all', 'Tous les prochains matchs'], ['today', 'Aujourd\'hui seulement']] },
            { key: 'max_slots', label: 'Nombre de prochains horaires affichés (0 = tous ; tous les matchs d\'un même horaire)', type: 'number', default: 0 },
            { key: 'highlight_next', label: 'Point vert clignotant devant l\'heure du prochain créneau', type: 'select', default: '1', options: [['1', 'Oui'], ['0', 'Non']] },
            { key: 'mode', label: 'Affichage', type: 'select', default: 'pages', options: [['pages', 'Page par page'], ['scroll', 'Défilement continu']] },
            { key: 'cols', label: 'Colonnes d\'affichage', type: 'select', default: '1', options: [['1', '1 Colonne'], ['2', '2 Colonnes, En alternance'], ['2m', '2 Colonnes, coupé au milieu']] },
            { key: 'per_page', label: 'Lignes par colonne (page par page)', type: 'number', default: 8 },
            { key: 'page_seconds', label: 'Secondes par page', type: 'number', default: 8 },
            VD.pageFields(['mode', 'pages'])[0], VD.pageFields(['mode', 'pages'])[1],
            { key: 'scroll_speed', label: 'Vitesse de défilement (px/s)', type: 'number', default: 50 },
            { key: 'scroll_delay', label: 'Délai de défilement (s, avant le départ)', type: 'number', default: 2 },
            { key: 'row_height', label: 'Hauteur de ligne (défilement, px)', type: 'number', default: 84 },
            { key: 'columns', label: 'Colonnes (ordre)', type: 'columns', default: DEFAULT_COLUMNS, choices: COLUMN_CHOICES },
            { key: 'show_header', label: 'En-têtes de colonnes', type: 'select', default: '0', options: [['0', 'Non'], ['1', 'Oui']] },
            { key: 'refresh', label: 'Rafraîchir toutes les (s)', type: 'number', default: 20 }
        ],
        /** Affiche les prochains matchs avec le moteur de liste. */
        render: function (el, o, ctx) {
            VD.listWidget(el, o, {
                ctx: ctx,
                /** Paramètres de la requête à l'API de données. */
                params: function (o) {
                    return { type: 'next', team: (o.team === undefined || o.team === '') ? 2 : o.team, event: [].concat(o.events || [], o.team_events || []).join(','), limit: 300, slots: (+o.max_slots > 0 ? Math.floor(+o.max_slots) : 0), today: o.day === 'today' ? 1 : 0 };
                },
                /** Un seul groupe : tous les matchs, dans l'ordre du planning. */
                groups: function (d) {
                    var on = o.highlight_next !== '0' && o.highlight_next !== false, first = d.matches.length ? d.matches[0].date + ' ' + d.matches[0].time : '';
                    d.matches.forEach(function (m) { m.hlOn = on; m.next = on && (m.date + ' ' + m.time) === first; });
                    return [{ name: null, rows: d.matches }];
                },
                altKey: function () { return null; },
                /** Une ligne séparatrice entre les créneaux horaires. */
                sepKey: function (r) { return r.date + ' ' + r.time; },
                defaultColumns: DEFAULT_COLUMNS,
                defaultTitle: 'À suivre',
                emptyText: 'Aucun match à venir',
                /** Sous-titre : numéro de page s'il y en a plusieurs. */
                subtitle: function (p) { return p.parts > 1 ? p.part + '/' + p.parts : ''; },
                minRefresh: 10,
                defs: defs
            });
        }
    });
})(window.VD);
