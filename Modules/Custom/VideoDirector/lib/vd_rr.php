<?php
/**
 * VideoDirector - Données des épreuves en poules (Round Robin) : niveaux, poules, classements et rencontres de chaque tour.
 */

/**
 * Condition SQL « le club/pays possède un logo » pour un code de club.
 *
 * @param string $codeExpr expression SQL du code de club
 * @param string $tourExpr expression SQL de la compétition
 * @return string
 */
function vd_rr_logo_sql($codeExpr, $tourExpr) {
    return "EXISTS(SELECT 1 FROM Flags FL WHERE FL.FlCode=$codeExpr AND FL.FlTournament=$tourExpr AND (FL.FlJPG<>'' OR FL.FlSVG<>''))";
}

/**
 * Décompose une chaîne de points par volée (« 3|1|2 ») en liste d'entiers.
 *
 * @param string $v
 * @return array
 */
function vd_rr_ends($v) {
    $o = array();
    foreach (explode('|', (string)$v) as $x) { if ($x !== '' && ctype_digit($x)) $o[] = (int)$x; }
    return $o;
}

/**
 * Valeur de départage telle qu'Ianseo l'affiche (système 6 : moyenne stockée x1000).
 *
 * @param int $val
 * @param int $sys système de départage du niveau
 * @return string
 */
function vd_rr_tb_format($val, $sys) {
    if (!$sys) return '';
    return $sys == 6 ? number_format((int)$val / 1000, 3, ',', '') : (string)(int)$val;
}

/**
 * Libellé court d'un système de départage Round Robin d'Ianseo.
 *
 * @param int $sys
 * @return string
 */
function vd_rr_tb_label($sys) {
    $t = array(1 => 'Sets G.', 2 => 'Pts sets', 3 => 'Cumul', 4 => 'S-O', 5 => 'Diff.', 6 => 'Moy.');
    return isset($t[$sys]) ? $t[$sys] : '';
}

/**
 * Lit les épreuves en poules d'une compétition : pour chaque épreuve, ses niveaux, leurs poules avec classement et rencontres par tour.
 *
 * @param int $tourId compétition
 * @param int $team 0 individuel, 1 équipes
 * @param string $evIn liste de codes d'épreuves échappés (« 'A','B' »), vide = toutes
 * @return array liste d'épreuves
 */
function vd_rr_events($tourId, $team, $evIn) {
    $tourId = (int)$tourId;
    $team = $team ? 1 : 0;
    $evCond = $evIn !== '' ? " AND EvCode IN ($evIn)" : '';

    $events = array();
    $q = safe_r_sql("SELECT EvCode, EvEventName, EvProgr FROM Events WHERE EvTournament=$tourId AND EvTeamEvent=$team AND EvElimType=5 $evCond ORDER BY EvProgr, EvCode");
    while ($r = safe_fetch($q)) $events[$r->EvCode] = array('event' => $r->EvCode, 'name' => $r->EvEventName, 'team' => $team, 'levels' => array());
    if (!$events) return array();
    $codes = implode(',', array_map('StrSafe_DB', array_keys($events)));

    $q = safe_r_sql("SELECT RrLevEvent ev, RrLevLevel lev, RrLevName nm, RrLevMatchMode mm, RrLevTieBreakSystem tb1
        FROM RoundRobinLevel WHERE RrLevTournament=$tourId AND RrLevTeam=$team AND RrLevLevel>0 AND RrLevEvent IN ($codes) ORDER BY RrLevEvent, RrLevLevel");
    $lev = array();
    while ($r = safe_fetch($q)) {
        $lev[$r->ev][(int)$r->lev] = array('level' => (int)$r->lev, 'name' => (string)$r->nm, 'mode' => (int)$r->mm, 'tb' => (int)$r->tb1, 'tb_label' => vd_rr_tb_label((int)$r->tb1), 'groups' => array());
    }

    $q = safe_r_sql("SELECT RrGrEvent ev, RrGrLevel lev, RrGrGroup grp, RrGrName nm FROM RoundRobinGroup
        WHERE RrGrTournament=$tourId AND RrGrTeam=$team AND RrGrLevel>0 AND RrGrEvent IN ($codes) ORDER BY RrGrEvent, RrGrLevel, RrGrGroup");
    $groups = array();
    while ($r = safe_fetch($q)) {
        if (!isset($lev[$r->ev][(int)$r->lev])) continue;
        $groups[$r->ev][(int)$r->lev][(int)$r->grp] = array('group' => (int)$r->grp, 'name' => (string)$r->nm, 'participants' => array(), 'rounds' => array());
    }

    $lg = vd_rr_logo_sql('%s', 'RrPartTournament');
    $q = safe_r_sql("SELECT RrPartEvent ev, RrPartLevel lev, RrPartGroup grp, RrPartDestItem item, RrPartParticipant pid, RrPartSubTeam sub,
            RrPartPoints pts, RrPartGroupRank gr, RrPartIrmType irm, RrPartTieBreaker tb1,
            IF(RrPartTeam=0, TRIM(CONCAT_WS(' ', UPPER(EnFirstName), EnName)), CONCAT(COALESCE(tc.CoName, ''), IF(RrPartSubTeam>0, CONCAT(' ', RrPartSubTeam+1), ''))) AS name,
            IF(RrPartTeam=0, COALESCE(ec.CoName, ''), COALESCE(tc.CoName, '')) AS club,
            IF(RrPartTeam=0, COALESCE(ec.CoCode, ''), COALESCE(tc.CoCode, '')) AS ccode,
            IF(RrPartTeam=0, " . sprintf($lg, 'ec.CoCode') . ", " . sprintf($lg, 'tc.CoCode') . ") AS logo
        FROM RoundRobinParticipants p
        INNER JOIN Events ON EvTournament=RrPartTournament AND EvCode=RrPartEvent AND EvTeamEvent=RrPartTeam AND EvElimType=5
        LEFT JOIN Entries ON RrPartTeam=0 AND EnId=RrPartParticipant AND EnTournament=RrPartTournament
        LEFT JOIN Countries ec ON ec.CoTournament=RrPartTournament AND ec.CoId=
            CASE EvTeamCreationMode WHEN 0 THEN IF(EnCountry2=0, EnCountry, EnCountry2) WHEN 1 THEN EnCountry WHEN 2 THEN EnCountry2 WHEN 3 THEN EnCountry3 ELSE EnCountry END
        LEFT JOIN Countries tc ON RrPartTeam=1 AND tc.CoId=RrPartParticipant AND tc.CoTournament=RrPartTournament
        WHERE RrPartTournament=$tourId AND RrPartTeam=$team AND RrPartLevel>0 AND RrPartEvent IN ($codes) AND RrPartParticipant>0
        ORDER BY RrPartEvent, RrPartLevel, RrPartGroup, RrPartDestItem");
    $byKey = array();
    while ($r = safe_fetch($q)) {
        if (!isset($groups[$r->ev][(int)$r->lev][(int)$r->grp])) continue;
        $tb = (int)($lev[$r->ev][(int)$r->lev]['tb'] ?? 0);
        $p = array(
            'item' => (int)$r->item, 'id' => (int)$r->pid, 'sub' => (int)$r->sub, 'name' => trim((string)$r->name), 'club' => (string)$r->club,
            'ccode' => (string)$r->ccode, 'logo' => (int)$r->logo, 'points' => (int)$r->pts, 'rank' => (int)$r->gr, 'irm' => (int)$r->irm,
            'tb' => vd_rr_tb_format($r->tb1, $tb), 'played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0,
        );
        $groups[$r->ev][(int)$r->lev][(int)$r->grp]['participants'][] = $p;
        $byKey[$r->ev . '|' . (int)$r->lev . '|' . (int)$r->grp . '|' . (int)$r->pid . '|' . (int)$r->sub] = array((string)$r->ev, (int)$r->lev, (int)$r->grp, count($groups[$r->ev][(int)$r->lev][(int)$r->grp]['participants']) - 1);
    }

    $q = safe_r_sql("SELECT m1.RrMatchEvent ev, m1.RrMatchLevel lev, m1.RrMatchGroup grp, m1.RrMatchRound rnd, m1.RrMatchMatchNo no,
            m1.RrMatchTarget tg1, m2.RrMatchTarget tg2, m1.RrMatchScheduledDate sdate, m1.RrMatchScheduledTime stime,
            m1.RrMatchAthlete a1, m1.RrMatchSubTeam s1, m1.RrMatchSetPoints sp1, m2.RrMatchSetPoints sp2, m1.RrMatchScore sc1, m1.RrMatchSetScore ss1, m1.RrMatchWinLose w1, m1.RrMatchTie t1, m1.RrMatchLive l1, m1.RrMatchConfirmed c1,
            m2.RrMatchAthlete a2, m2.RrMatchSubTeam s2, m2.RrMatchScore sc2, m2.RrMatchSetScore ss2, m2.RrMatchWinLose w2, m2.RrMatchTie t2, m2.RrMatchLive l2, m2.RrMatchConfirmed c2
        FROM RoundRobinMatches m1
        INNER JOIN RoundRobinMatches m2 ON m2.RrMatchTournament=m1.RrMatchTournament AND m2.RrMatchTeam=m1.RrMatchTeam AND m2.RrMatchEvent=m1.RrMatchEvent
            AND m2.RrMatchLevel=m1.RrMatchLevel AND m2.RrMatchGroup=m1.RrMatchGroup AND m2.RrMatchRound=m1.RrMatchRound AND m2.RrMatchMatchNo=m1.RrMatchMatchNo+1
        WHERE m1.RrMatchTournament=$tourId AND m1.RrMatchTeam=$team AND m1.RrMatchLevel>0 AND m1.RrMatchMatchNo%2=0 AND m1.RrMatchEvent IN ($codes)
        ORDER BY m1.RrMatchEvent, m1.RrMatchLevel, m1.RrMatchGroup, m1.RrMatchRound, m1.RrMatchMatchNo");
    while ($r = safe_fetch($q)) {
        $ev = (string)$r->ev; $lv = (int)$r->lev; $gp = (int)$r->grp;
        if (!isset($groups[$ev][$lv][$gp])) continue;
        $ka = $ev . '|' . $lv . '|' . $gp . '|' . (int)$r->a1 . '|' . (int)$r->s1;
        $kb = $ev . '|' . $lv . '|' . $gp . '|' . (int)$r->a2 . '|' . (int)$r->s2;
        $pa = isset($byKey[$ka]) ? $byKey[$ka][3] : -1;
        $pb = isset($byKey[$kb]) ? $byKey[$kb][3] : -1;
        $both = $pa >= 0 && $pb >= 0;
        $winA = ((int)$r->w1 > 0) || ((int)$r->t1 === 1);
        $winB = ((int)$r->w2 > 0) || ((int)$r->t2 === 1);
        $bye = ((int)$r->t1 === 2) || ((int)$r->t2 === 2) || !$both;
        $decided = !$bye && ($winA || $winB || ((int)$r->c1 > 0 && (int)$r->c2 > 0));
        $side = function ($pi) use (&$groups, $ev, $lv, $gp) {
            if ($pi < 0) return array('known' => false, 'name' => '', 'club' => '', 'ccode' => '', 'logo' => 0);
            $p = $groups[$ev][$lv][$gp]['participants'][$pi];
            return array('known' => true, 'name' => $p['name'], 'club' => $p['club'], 'ccode' => $p['ccode'], 'logo' => $p['logo']);
        };
        $a = $side($pa); $b = $side($pb);
        $a['score'] = (int)$r->sc1; $b['score'] = (int)$r->sc2;
        $a['set'] = (int)$r->ss1; $b['set'] = (int)$r->ss2;
        $a['ends'] = vd_rr_ends($r->sp1); $b['ends'] = vd_rr_ends($r->sp2);
        $a['win'] = $winA; $b['win'] = $winB;
        $tg = trim((string)$r->tg1);
        if ($decided && $both) {
            $ga =& $groups[$ev][$lv][$gp]['participants'][$pa];
            $gb =& $groups[$ev][$lv][$gp]['participants'][$pb];
            $ga['played']++; $gb['played']++;
            if ($winA && !$winB) { $ga['won']++; $gb['lost']++; }
            elseif ($winB && !$winA) { $gb['won']++; $ga['lost']++; }
            else { $ga['drawn']++; $gb['drawn']++; }
            unset($ga, $gb);
        }
        $rn = (int)$r->rnd;
        $groups[$ev][$lv][$gp]['rounds'][$rn]['round'] = $rn;
        $groups[$ev][$lv][$gp]['rounds'][$rn]['matches'][] = array(
            'no' => (int)$r->no, 'target' => $tg, 'date' => (string)$r->sdate, 'time' => substr((string)$r->stime, 0, 5),
            'a' => $a, 'b' => $b, 'bye' => $bye, 'decided' => $decided, 'live' => ((int)$r->l1 > 0 || (int)$r->l2 > 0),
        );
    }

    foreach ($events as $code => &$e) {
        foreach (($lev[$code] ?? array()) as $ln => $lv) {
            foreach (($groups[$code][$ln] ?? array()) as $g) {
                usort($g['participants'], function ($x, $y) {
                    $rx = $x['rank'] > 0 ? $x['rank'] : 1000 + $x['item'];
                    $ry = $y['rank'] > 0 ? $y['rank'] : 1000 + $y['item'];
                    if ($x['rank'] <= 0 && $y['rank'] <= 0 && $x['points'] !== $y['points']) return $y['points'] - $x['points'];
                    return $rx - $ry;
                });
                foreach ($g['participants'] as $i => &$p) if ($p['rank'] <= 0) $p['rank'] = $i + 1;
                unset($p);
                ksort($g['rounds']);
                $g['rounds'] = array_values($g['rounds']);
                $lv['groups'][] = $g;
            }
            $e['levels'][] = $lv;
        }
    }
    unset($e);
    return array_values($events);
}
