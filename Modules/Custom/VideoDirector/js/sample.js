/** VideoDirector - Données d'exemple pour l'aperçu des thèmes dans la régie. */
(function (VD) {
    var ARCHERS = [
        ['DUBOIS Lucas', 'Archers de Paris'], ['MARTIN Hugo', 'Cie d\'Arc de Lyon'], ['BERNARD Louis', 'Archers du Val'], ['PETIT Arthur', 'Les Flèches Bleues'],
        ['ROBERT Jules', 'Archers de Paris'], ['RICHARD Nathan', 'Arc Club Nantais'], ['DURAND Léo', 'Archers du Val'], ['MOREAU Enzo', 'Cie d\'Arc de Lyon'],
        ['SIMON Tom', 'Les Flèches Bleues'], ['LAURENT Maël', 'Arc Club Nantais']
    ];
    /** Données d'exemple d'une liste de résultats (n groupes). */
    function results(n) {
        var rows = ARCHERS.map(function (a, i) {
            var d1 = 345 - i * 4 - (i % 3), d2 = 342 - i * 5 + (i % 2);
            return { rank: i + 1, name: a[0], club: a[1], ccode: '', logo: 0, score: d1 + d2, hits: 72, live: (i === 1 || i === 4) ? 1 : 0, gold: 22 - i, xnine: 9 - Math.floor(i / 2), dists: [d1, d2] };
        });
        var names = ['Arc Classique Hommes', 'Arc Classique Femmes', 'Arc à Poulies Hommes', 'Arc à Poulies Femmes'], groups = [];
        for (var g = 0; g < (n || 1); g++) groups.push({ event: 'G' + g, name: names[g % names.length], nq: 4, finals: 1, rows: rows.map(function (r) { return Object.assign({}, r, { live: g ? 0 : r.live }); }) });
        return { status: 'ok', ndist: 2, groups: groups };
    }
    /** Données d'exemple d'un côté de match (archer, score, volées). */
    function side(i, name, club, score, total, win, ends) {
        var s = name.split(' ');
        return { known: true, name: name, club: club, ccode: '', logo: 0, score: score, total: total, winner: win, irm: 0,
            short: s[0] + ' ' + (s[1] || '').charAt(0) + '.', letter: '', ends: ends || [], pts: [] };
    }
    /** Données d'exemple d'un tableau de finales. */
    function bracket() {
        var A = ARCHERS;
        /** Crée un match d'exemple. */
        function m(no, st, a, b) { return { no: no, target: String(no), status: st, bye: false, a: a, b: b }; }
        var q = [
            m(1, 'done', side(1, A[0][0], A[0][1], 6, 168, true, [28, 27, 29, 28, 26, 30].slice(0, 5)), side(2, A[7][0], A[7][1], 2, 160, false, [26, 28, 27, 25, 27])),
            m(2, 'done', side(1, A[3][0], A[3][1], 6, 166, true, [27, 28, 28, 29, 28]), side(2, A[4][0], A[4][1], 4, 162, false, [27, 27, 28, 28, 27])),
            m(3, 'done', side(1, A[1][0], A[1][1], 7, 170, true, [29, 28, 28, 27, 29]), side(2, A[6][0], A[6][1], 3, 164, false, [27, 27, 28, 27, 27])),
            m(4, 'done', side(1, A[5][0], A[5][1], 4, 163, false, [27, 27, 27, 28, 27]), side(2, A[2][0], A[2][1], 6, 167, true, [28, 28, 27, 28, 28]))
        ];
        var sf = [
            m(5, 'done', side(1, A[0][0], A[0][1], 6, 169, true, [28, 29, 27, 28, 29]), side(2, A[3][0], A[3][1], 4, 165, false, [27, 28, 28, 27, 27])),
            m(6, 'live', side(1, A[1][0], A[1][1], 4, 112, false, [28, 27, 28, 29]), side(2, A[2][0], A[2][1], 4, 111, false, [27, 28, 28, 28]))
        ];
        var br = [m(7, 'upcoming', side(1, 'À déterminer', '', 0, 0, false), side(2, 'À déterminer', '', 0, 0, false))];
        br[0].a.known = false; br[0].b.known = false;
        var fin = [m(8, 'upcoming', side(1, A[0][0], A[0][1], 0, 0, false), side(2, 'À déterminer', '', 0, 0, false))];
        fin[0].b.known = false;
        return { status: 'ok', events: [{ event: 'RM', name: 'Arc Classique Hommes', team: 0, mode: 'set', known: true,
            phases: [{ n: 4, matches: q }, { n: 2, matches: sf }, { n: 1, matches: br }, { n: 0, matches: fin }] }] };
    }
    /** Données d'exemple d'un podium. */
    function podium() {
        /** Crée un médaillé d'exemple. */
        function p(r, n, c) { return { rank: r, name: n, club: c, ccode: '', logo: 0, members: [] }; }
        return { status: 'ok', events: [{ event: 'RM', name: 'Arc Classique Hommes', team: 0, known: true,
            places: [p(1, ARCHERS[0][0], ARCHERS[0][1]), p(2, ARCHERS[1][0], ARCHERS[1][1]), p(3, ARCHERS[2][0], ARCHERS[2][1])] }] };
    }
    /** Données d'exemple d'une liste de départ : archers de plusieurs catégories avec leur cible. */
    function startlist() {
        var cats = [['CL|SH', 'CL S1H', 'Arc Classique - Senior 1 Homme', 1], ['CL|SF', 'CL S1F', 'Arc Classique - Senior 1 Femme', 2], ['CO|SH', 'CO S1H', 'Arc à Poulies - Senior 1 Homme', 3]];
        var rows = ARCHERS.map(function (a, i) {
            var c = cats[i % cats.length];
            return { session: 1 + (i % 2), target: (1 + Math.floor(i / 4)) + 'ABCD'.charAt(i % 4), tnum: 1 + Math.floor(i / 4), name: a[0], club: a[1], ccode: '', logo: 0, cat: c[1], catcode: c[0], catname: c[2], cord: c[3] };
        });
        return { status: 'ok', rows: rows };
    }
    /** Données d'exemple du score en direct : archers avec la volée en cours (certaines flèches pas encore saisies). */
    function live() {
        var vals = ['X', '10', '9', '9', '8', '7', '6', 'M', '10'], pts = { X: 10, M: 0 };
        var rows = ARCHERS.map(function (a, i) {
            var arr = [vals[(i * 2) % 9], vals[(i * 3 + 1) % 9], i % 3 === 0 ? '' : vals[(i + 4) % 9]];
            var ea = arr.reduce(function (s, v) { return s + (v === '' ? 0 : (v in pts ? pts[v] : +v)); }, 0), end = 3 + (i % 6), ds = end * 25 - (i % 5) * 3;
            return { id: i + 1, session: 1, target: (1 + Math.floor(i / 4)) + 'ABCD'.charAt(i % 4), tnum: 1 + Math.floor(i / 4), name: a[0], club: a[1], ccode: '', logo: 0, cat: 'CL S1H', catcode: 'CL|SH', catname: 'Arc Classique - Senior 1 Homme', cord: 1,
                arrows: arr, end: end, ends: 10, enda: ea, dist: 1, dscore: ds, score: ds, gold: 2 + (i % 5), xnine: i % 3, last: 0 };
        });
        return { status: 'ok', rows: rows, narrows: 3, ndist: 1 };
    }
    /** Données d'exemple d'un programme sur un jour. */
    function schedule() {
        var t = new Date(), d = t.getFullYear() + '-' + ('0' + (t.getMonth() + 1)).slice(-2) + '-' + ('0' + t.getDate()).slice(-2);
        /** Crée une ligne de programme d'exemple. */
        function it(type, start, end, title, sub) { return { type: type, start: start, end: end, duration: 0, title: title, sub: sub || '', text: '', phase: '', ph: -1, comment: '', shift: 0, location: '', events: [] }; }
        var fin = it('I', '14:00', '15:00', '', ''); fin.ph = 2; fin.events = [{ code: 'RM', name: 'Arc Classique Hommes' }, { code: 'RW', name: 'Arc Classique Femmes' }];
        return { status: 'ok', days: [{ date: d, items: [it('Z', '08:00', '08:30', 'Accueil des archers'), it('Q', '08:30', '10:30', 'Qualifications', 'Départ 1'), it('Q', '11:00', '13:00', 'Qualifications', 'Départ 2'), it('Z', '13:00', '14:00', 'Pause'), fin, it('Z', '16:00', '16:30', 'Remise des médailles')] }] };
    }
    /** Données d'exemple d'une épreuve en poules (Round Robin) : 6 participants, 5 tours dont 2 terminés. */
    function rr(team) {
        var n = 6, parts = [], i;
        for (i = 0; i < n; i++) parts.push({ item: i + 1, id: i + 1, sub: 0, name: ARCHERS[i][team ? 1 : 0], club: ARCHERS[i][1], ccode: '', logo: 0, points: 0, rank: 0, irm: 0, tb: '0', played: 0, won: 0, drawn: 0, lost: 0 });
        var ids = [0, 1, 2, 3, 4, 5], rounds = [];
        for (var r = 0; r < n - 1; r++) {
            var ms = [];
            for (i = 0; i < n / 2; i++) {
                var pa = parts[ids[i]], pb = parts[ids[n - 1 - i]], done = r < 2, sa = 5 + ((i + r) % 2), sb = done ? 2 + ((i + r) % 3) : 0;
                var A = { known: true, name: pa.name, club: pa.club, ccode: '', logo: 0, score: done ? 55 + sa : 0, set: done ? sa : 0, win: done };
                var B = { known: true, name: pb.name, club: pb.club, ccode: '', logo: 0, score: done ? 50 + sb : 0, set: done ? sb : 0, win: false };
                if (done) { pa.played++; pb.played++; pa.won++; pb.lost++; pa.points += 2; pa.tb = String(+pa.tb + sa); pb.tb = String(+pb.tb + sb); }
                ms.push({ no: i * 2, target: String(i * 2 + 1), date: '', time: '', a: A, b: B, bye: false, decided: done, live: r === 2 && i === 0 });
            }
            rounds.push({ round: r + 1, matches: ms });
            ids.splice(1, 0, ids.pop());
        }
        parts.sort(function (x, y) { return y.points - x.points || +y.tb - +x.tb; });
        parts.forEach(function (p, k) { p.rank = k + 1; });
        return { status: 'ok', events: [{ event: team ? 'EQ' : 'RM', name: team ? 'Équipe Arc Classique Homme' : 'Arc Classique Hommes', team: team ? 1 : 0, levels: [{ level: 1, name: 'Aller', mode: 1, tb: 2, tb_label: 'Pts sets', groups: [{ group: 1, name: 'Groupe 1', participants: parts, rounds: rounds }] }] }] };
    }
    /** Données d'exemple des prochains matchs. */
    function nextm() {
        var t = new Date(), d = t.getFullYear() + '-' + ('0' + (t.getMonth() + 1)).slice(-2) + '-' + ('0' + t.getDate()).slice(-2), ms = [];
        for (var i = 0; i < 8; i++) {
            ms.push({ date: d, time: i < 4 ? '14:10' : '14:30', event: 'RM', ename: 'Arc Classique Hommes', team: 0, ph: 4, no: i * 2, target: String(i + 1), live: i === 0 ? 1 : 0,
                a: { known: true, name: ARCHERS[(2 * i) % ARCHERS.length][0], club: ARCHERS[(2 * i) % ARCHERS.length][1] }, b: { known: true, name: ARCHERS[(2 * i + 1) % ARCHERS.length][0], club: ARCHERS[(2 * i + 1) % ARCHERS.length][1] } });
        }
        return { status: 'ok', total: 8, matches: ms };
    }
    /** Renvoie les données d'exemple correspondant à une requête de l'API (aperçu des thèmes). */
    VD.sample = function (params) {
        if (params.type === 'bracket') return bracket();
        if (params.type === 'podium') return podium();
        if (params.type === 'startlist') return startlist();
        if (params.type === 'live') return live();
        if (params.type === 'schedule') return schedule();
        if (params.type === 'next') return nextm();
        if (params.type === 'rr') return rr(+params.team);
        if (params.type === 'results_cat') return results(3);
        return results(1);
    };

    VD.sampleScreens = [
        { label: 'Affichage personnalisé', step: { widget: 'display', options: { display_id: '__sample' } } },
        { label: 'Liste', step: { widget: 'results', options: { title: 'Qualifications', qualified: 'custom', qualified_n: 4, refresh: 3600, page_seconds: 3600 } } },
        { label: 'Finale', step: { widget: 'bracket', options: { animation: 'none', show_ends: '1', refresh: 3600 } } },
        { label: 'Podium', step: { widget: 'podium', options: { control: 'auto', auto_seconds: 1, auto_hold: 3600, refresh: 3600 } } }
    ];
    VD.sampleDisplay = {
        id: '__sample', name: 'Exemple', panel: true, valign: 'center',
        blocks: [
            { type: 'image', src: 'theme', height: 150, align: 'center' },
            { type: 'text', text: 'Championnat départemental', size: 's', align: 'center' },
            { type: 'title', text: 'Bienvenue', size: 'xl', bold: true, align: 'center' },
            { type: 'spacer', height: 10 },
            { type: 'text', text: 'Début des tirs à 14 h 00\nMerci de rejoindre votre cible', size: 'm', align: 'center' }
        ]
    };
})(window.VD);
