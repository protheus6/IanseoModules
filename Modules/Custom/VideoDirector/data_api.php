<?php
/**
 * VideoDirector - API de données Ianseo en lecture seule pour les widgets : épreuves, résultats, finales, podiums, liste de départ et programme de la compétition active.
 */
$SKIP_AUTH = true;
require_once(dirname(__FILE__, 4) . '/config.php');
require_once('Common/Lib/CommonLib.php');
require_once(__DIR__ . '/lib/vd_lib.php');
session_write_close();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$state = vd_load();
$tourId = (int)($state['tour_id'] ?? 0);
if ($tourId <= 0) {
    echo json_encode(array('status' => 'error', 'message' => 'Aucune compétition : ouvrez la régie une fois.'));
    exit;
}
$T = StrSafe_DB($tourId);
/* libellés des 10 et X du concours (ils varient selon le type : 10 / 9, 10+X / X, X / 10, 11 / 10...) : ceux d'Ianseo, jamais écrits en dur */
$goldsLbl = '10'; $xnineLbl = 'X';
$q = safe_r_sql("SELECT ToGolds, ToXNine FROM Tournament WHERE ToId=$T");
if ($r = safe_fetch($q)) { if (trim($r->ToGolds) !== '') $goldsLbl = trim($r->ToGolds); if (trim($r->ToXNine) !== '') $xnineLbl = trim($r->ToXNine); }
$goldsChars = 'L'; $xnineChars = 'K';
$q = safe_r_sql("SELECT ToGoldsChars, ToXNineChars FROM Tournament WHERE ToId=$T");
if ($r = safe_fetch($q)) { if (trim($r->ToGoldsChars) !== '') $goldsChars = trim($r->ToGoldsChars); if (trim($r->ToXNineChars) !== '') $xnineChars = trim($r->ToXNineChars); }
$type = (string)($_GET['type'] ?? 'meta');

$events = array();
foreach (explode(',', (string)($_GET['event'] ?? '')) as $e) { $e = trim($e); if ($e !== '') $events[] = StrSafe_DB($e); }
$evIn = implode(',', $events);
$liveOn = !empty($_GET['live']);
$liveCond = '0';
if ($liveOn) {
    $ndl = 1;
    $q = safe_r_sql("SELECT ToNumDist FROM Tournament WHERE ToId=$T");
    if ($r = safe_fetch($q)) $ndl = max(1, min(8, (int)$r->ToNumDist));
    $mask = 0;
    for ($i = 1; $i <= $ndl; $i++) $mask |= (1 << $i);

    $liveCond = "(Q.QuScore>0 AND (Q.QuConfirm & $mask)<>$mask AND Q.QuIrmType=0)";
}
$liveSel = "($liveCond) AS lv";

/**
 * Prochain départ de qualification : le premier départ (par numéro) qui n'est pas encore commencé, c'est-à-dire sans aucun score ni flèche saisie. Si tous ont commencé, le dernier départ.
 *
 * @param string $T concours (déjà protégé pour SQL)
 * @return int numéro de départ, ou 0 s'il n'y en a aucun
 */
function vd_next_session($T) {
    $q = safe_r_sql("SELECT Q.QuSession s, SUM(Q.QuScore>0 OR Q.QuHits>0) started FROM Qualifications Q JOIN Entries En ON En.EnId=Q.QuId WHERE En.EnTournament=$T AND Q.QuSession>0 AND Q.QuTarget>0 GROUP BY Q.QuSession ORDER BY Q.QuSession");
    $last = 0;
    while ($r = safe_fetch($q)) { $last = (int)$r->s; if ((int)$r->started === 0) return $last; }
    return $last;
}

$cats = array();
foreach (explode(',', (string)($_GET['cat'] ?? '')) as $c) { $c = trim($c); if ($c !== '' && strpos($c, '|') !== false) $cats[] = StrSafe_DB($c); }
$catIn = implode(',', $cats);

/**
 * Nom d'affichage d'un archer : NOM en majuscules suivi du prénom.
 *
 * @param string $fam nom de famille
 * @param string $giv prénom
 * @return string
 */
function vd_name($fam, $giv) {
    $fam = trim((string)$fam); $giv = trim((string)$giv);
    return trim(mb_strtoupper($fam, 'UTF-8') . ' ' . $giv);
}

/**
 * Épreuves de la compétition (individuelles ou par équipes) avec les divisions et classes qui y participent.
 *
 * @param string $T identifiant de compétition échappé
 * @param int $team 1 pour les épreuves par équipes
 * @return array
 */
function vd_events($T, $team = 0) {
    $out = array();
    $q = safe_r_sql("SELECT EvCode, EvEventName, EvCodeParent, EvFinalFirstPhase, EvElimType FROM Events WHERE EvTournament=$T AND EvTeamEvent=$team ORDER BY EvProgr");
    while ($r = safe_fetch($q)) $out[$r->EvCode] = array('code' => $r->EvCode, 'name' => $r->EvEventName, 'parent' => (string)$r->EvCodeParent, 'fph' => (int)$r->EvFinalFirstPhase, 'rr' => ((int)$r->EvElimType === 5 ? 1 : 0), 'div' => array(), 'cls' => array());

    $q = safe_r_sql("SELECT DISTINCT EcCode, EcDivision, EcClass FROM EventClass WHERE EcTournament=$T AND EcTeamEvent=$team");
    while ($r = safe_fetch($q)) {
        if (!isset($out[$r->EcCode])) continue;
        if (!in_array($r->EcDivision, $out[$r->EcCode]['div'])) $out[$r->EcCode]['div'][] = $r->EcDivision;
        if (!in_array($r->EcClass, $out[$r->EcCode]['cls'])) $out[$r->EcCode]['cls'][] = $r->EcClass;
    }
    return array_values($out);
}

/**
 * Divisions et classes de la compétition, pour les filtres de la régie.
 *
 * @param string $T identifiant de compétition échappé
 * @return array [divisions, classes], chacune liste de {id, name}
 */
function vd_filters($T) {
    $divs = array(); $cls = array();
    $q = safe_r_sql("SELECT DivId, DivDescription FROM Divisions WHERE DivTournament=$T ORDER BY DivViewOrder");
    while ($r = safe_fetch($q)) $divs[] = array('id' => $r->DivId, 'name' => $r->DivDescription);
    $q = safe_r_sql("SELECT ClId, ClDescription FROM Classes WHERE ClTournament=$T ORDER BY ClViewOrder");
    while ($r = safe_fetch($q)) $cls[] = array('id' => $r->ClId, 'name' => $r->ClDescription);
    return array($divs, $cls);
}

/**
 * Découpe une chaîne « 29|27|30 » de valeurs séparées par | en liste d'entiers (éléments non numériques ignorés).
 *
 * @param string $v
 * @return int[]
 */
function vd_ends($v) {
    $o = array();
    foreach (preg_split('/\|/', (string)$v) as $x) { if ($x !== '' && ctype_digit($x)) $o[] = (int)$x; }
    return $o;
}
/**
 * Points de chaque volée terminée (toutes distances à la suite) d'après les flèches saisies : sert à la courbe de progression.
 * @param array $r  ligne SQL (a1..aN = flèches par distance, ses = départ)
 * @param int $nd  nombre de distances
 * @param array $di  [départ][distance] = [volées, flèches par volée]
 * @param array $LP  table lettre → points d'Ianseo
 * @return int[]
 */
function vd_curve($r, $nd, $di, $LP, &$detail = null, $G = array(), $X = array()) {
    $out = array(); $detail = array();
    $ses = (int)$r->ses;
    for ($d = 1; $d <= $nd; $d++) {
        if (!isset($di[$ses][$d])) continue;
        list($ends, $arrows) = $di[$ses][$d];
        if ($ends <= 0 || $arrows <= 0) continue;
        $str = str_pad((string)$r->{"a$d"}, $ends * $arrows);
        for ($e = 0; $e < $ends; $e++) {
            $sum = 0; $n = 0; $g = 0; $x = 0;
            for ($i = 0; $i < $arrows; $i++) {
                $u = strtoupper($str[$e * $arrows + $i]);
                if ($u !== ' ' && isset($LP[$u])) { $sum += (int)$LP[$u]['N']; $n++; if (in_array($u, $G, true)) $g++; if (in_array($u, $X, true)) $x++; }
            }
            if ($n === $arrows) { $out[] = $sum; $detail[] = array($sum, $g, $x); }   /* volée complète seulement */
        }
    }
    return $out;
}
/**
 * Mouvement au classement de chaque archer d'un groupe : compare son rang actuel à son rang avant la dernière volée de chacun.
 * Calculé sur le plus petit nombre de volées tirées par tous les archers du groupe (sinon un archer qui n'a pas encore tiré paraîtrait reculer) ;
 * la flèche n'est ensuite conservée que pour les archers qui tirent encore (une distance non validée dans Ianseo).
 * Les rangs sont recalculés de la même façon des deux côtés : points, puis 10, puis 9 (égalités = même rang).
 * @param array $rows lignes du groupe, chacune avec '_d' = détail des volées terminées
 * @return void ajoute 'trend' (1 monte, -1 descend, 0 stable) aux lignes concernées
 */
function vd_trend(&$rows) {
    $ne = null;
    foreach ($rows as $r) {
        $n = count($r['_d']);
        if ($ne === null || $n < $ne) $ne = $n;
    }
    if ($ne === null || $ne < 2) return;
    $key = function ($d, $upto) { $k = array(0, 0, 0); for ($i = 0; $i < $upto; $i++) { $k[0] += $d[$i][0]; $k[1] += $d[$i][1]; $k[2] += $d[$i][2]; } return $k; };
    $rank = function ($keys) {
        $out = array();
        foreach ($keys as $i => $k) {
            $better = 0;
            foreach ($keys as $j => $o) if ($o[0] > $k[0] || ($o[0] === $k[0] && ($o[1] > $k[1] || ($o[1] === $k[1] && $o[2] > $k[2])))) $better++;
            $out[$i] = $better + 1;
        }
        return $out;
    };
    $now = array(); $prev = array();
    foreach ($rows as $i => $r) { $now[$i] = $key($r['_d'], $ne); $prev[$i] = $key($r['_d'], $ne - 1); }
    $rn = $rank($now); $rp = $rank($prev);
    foreach ($rows as $i => &$r) $r['trend'] = $rp[$i] > $rn[$i] ? 1 : ($rp[$i] < $rn[$i] ? -1 : 0);
}
switch ($type) {
    case 'meta':
        $sessions = array();
        $q = safe_r_sql("SELECT DISTINCT QuSession FROM Qualifications JOIN Entries ON EnId=QuId WHERE EnTournament=$T AND QuSession>0 ORDER BY QuSession");
        while ($r = safe_fetch($q)) $sessions[] = (int)$r->QuSession;
        list($divs, $cls) = vd_filters($T);
        $categories = array();
        $q = safe_r_sql("SELECT DISTINCT En.EnDivision dv, En.EnClass cl, D.DivDescription dd, C.ClDescription cd
            FROM Entries En JOIN Qualifications Q ON Q.QuId=En.EnId
            LEFT JOIN Divisions D ON D.DivId=En.EnDivision AND D.DivTournament=En.EnTournament
            LEFT JOIN Classes C ON C.ClId=En.EnClass AND C.ClTournament=En.EnTournament
            WHERE En.EnTournament=$T ORDER BY D.DivViewOrder, C.ClViewOrder");
        while ($r = safe_fetch($q)) $categories[] = array('code' => $r->dv . '|' . $r->cl, 'name' => trim($r->dd . ' - ' . $r->cd), 'div' => array($r->dv), 'cls' => array($r->cl));
        echo json_encode(array('status' => 'ok', 'events' => vd_events($T), 'team_events' => vd_events($T, 1), 'divisions' => $divs, 'classes' => $cls, 'categories' => $categories, 'sessions' => $sessions, 'golds' => $goldsLbl, 'xnine' => $xnineLbl));
        break;

    case 'results':
        $nd = 1;
        $q = safe_r_sql("SELECT ToNumDist FROM Tournament WHERE ToId=$T");
        if ($r = safe_fetch($q)) $nd = max(1, min(8, (int)$r->ToNumDist));
        $dcols = '';
        for ($i = 1; $i <= $nd; $i++) $dcols .= ", Q.QuD{$i}Score AS d$i";
        $curve = !empty($_GET['curve']); $trend = !empty($_GET['trend']);
        $cmask = 0; for ($i = 1; $i <= $nd; $i++) $cmask |= (1 << $i);   /* distances validées dans Ianseo : bit 2^distance de QuConfirm */
        $gch = str_split(strtoupper($goldsChars)); $xch = str_split(strtoupper($xnineChars));
        $di = array(); $emax = 0;
        if ($curve || $trend) {
            require_once('Common/Lib/ArrTargets.inc.php');
            for ($i = 1; $i <= $nd; $i++) $dcols .= ", Q.QuD{$i}Arrowstring a$i";
            $dcols .= ', Q.QuSession ses';
            $qd = safe_r_sql("SELECT DiSession, DiDistance, DiEnds, DiArrows FROM DistanceInformation WHERE DiTournament=$T AND DiType='Q'");
            while ($rd = safe_fetch($qd)) { $di[(int)$rd->DiSession][(int)$rd->DiDistance] = array((int)$rd->DiEnds, (int)$rd->DiArrows); $emax = max($emax, (int)$rd->DiArrows); }
            $pmax = 0; foreach ($LetterPoint as $lp) $pmax = max($pmax, (int)$lp['N']);
            $emax *= $pmax;
        }
        $where = "I.IndTournament=$T AND Q.QuScore>0";
        if ($evIn !== '') $where .= " AND I.IndEvent IN ($evIn)";
        $sql = "SELECT I.IndEvent ev, E.EvEventName evname, E.EvFinalFirstPhase fph, I.IndRank rk, Q.QuConfirm qconf, Q.QuIrmType qirm, I.IndSO so, TRIM(I.IndTbDecoded) tbd, (SELECT COUNT(*) FROM Individuals I2 WHERE I2.IndTournament=I.IndTournament AND I2.IndEvent=I.IndEvent AND I2.IndSO=I.IndSO AND I.IndSO<>0) ct, Q.QuScore sc, Q.QuHits hits, $liveSel, Q.QuGold gold, Q.QuXnine xn,
                En.EnFirstName fam, En.EnName giv, C.CoName club, C.CoCode ccode, EXISTS(SELECT 1 FROM Flags FL WHERE FL.FlCode=C.CoCode AND FL.FlTournament=C.CoTournament AND (FL.FlJPG<>'' OR FL.FlSVG<>'')) AS logo $dcols
            FROM Individuals I
            JOIN Events E ON E.EvCode=I.IndEvent AND E.EvTournament=I.IndTournament AND E.EvTeamEvent=0
            JOIN Entries En ON En.EnId=I.IndId
            JOIN Qualifications Q ON Q.QuId=I.IndId
            LEFT JOIN Countries C ON C.CoId=En.EnCountry AND C.CoTournament=En.EnTournament
            WHERE $where
            ORDER BY E.EvProgr, (I.IndRank=0), I.IndRank, Q.QuScore DESC, Q.QuGold DESC, Q.QuXnine DESC";
        $groups = array();
        $q = safe_r_sql($sql);
        while ($r = safe_fetch($q)) {
            if (!isset($groups[$r->ev])) $groups[$r->ev] = array('event' => $r->ev, 'name' => $r->evname, 'nq' => 2 * (int)$r->fph, 'finals' => ((int)$r->fph > 0 ? 1 : 0), 'rows' => array());
            $row = array(
                'rank' => (int)$r->rk, 'name' => vd_name($r->fam, $r->giv), 'club' => (string)$r->club, 'ccode' => (string)$r->ccode, 'logo' => (int)$r->logo,
                'score' => (int)$r->sc, 'hits' => (int)$r->hits, 'live' => (int)$r->lv, 'gold' => (int)$r->gold, 'xnine' => (int)$r->xn, 'dists' => array(),
            );
            for ($i = 1; $i <= $nd; $i++) $row['dists'][] = (int)$r->{"d$i"};
            /* départage d'Ianseo : TB = barrage à tirer (ou tiré) pour la limite de qualification, PF = égalité réglée par tirage au sort (pile ou face) parmi les qualifiés */
            if ((int)$r->fph > 0) {
                if ((int)$r->so > 0) $row['tie'] = trim('TB ' . $r->tbd);
                elseif ((int)$r->ct > 1 && (int)$r->rk > 0 && (int)$r->rk <= 2 * (int)$r->fph) $row['tie'] = 'PF';
            }
            if ($curve || $trend) { $cv = vd_curve($r, $nd, $di, $LetterPoint, $det, $gch, $xch); if ($curve) $row['curve'] = $cv; if ($trend) { $row['_d'] = $det; $row['_fin'] = !((int)$r->qirm === 0 && ((int)$r->qconf & $cmask) !== $cmask); } }
            $groups[$r->ev]['rows'][] = $row;
        }
        foreach ($groups as &$g) {
            foreach ($g['rows'] as $i => &$row) if ($row['rank'] <= 0) $row['rank'] = $i + 1;
            unset($row);
            if ($trend) { vd_trend($g['rows']); foreach ($g['rows'] as &$row) { if (!empty($row['_fin'])) unset($row['trend']); unset($row['_d'], $row['_fin']); } unset($row); }
        }
        unset($g);
        echo json_encode(array('status' => 'ok', 'ndist' => $nd, 'golds' => $goldsLbl, 'xnine' => $xnineLbl, 'emax' => $emax, 'groups' => array_values($groups)));
        break;

    case 'results_cat':
        $nd = 1;
        $q = safe_r_sql("SELECT ToNumDist FROM Tournament WHERE ToId=$T");
        if ($r = safe_fetch($q)) $nd = max(1, min(8, (int)$r->ToNumDist));
        $dcols = '';
        for ($i = 1; $i <= $nd; $i++) $dcols .= ", Q.QuD{$i}Score AS d$i";
        $curve = !empty($_GET['curve']); $trend = !empty($_GET['trend']);
        $cmask = 0; for ($i = 1; $i <= $nd; $i++) $cmask |= (1 << $i);   /* distances validées dans Ianseo : bit 2^distance de QuConfirm */
        $gch = str_split(strtoupper($goldsChars)); $xch = str_split(strtoupper($xnineChars));
        $di = array(); $emax = 0;
        if ($curve || $trend) {
            require_once('Common/Lib/ArrTargets.inc.php');
            for ($i = 1; $i <= $nd; $i++) $dcols .= ", Q.QuD{$i}Arrowstring a$i";
            $dcols .= ', Q.QuSession ses';
            $qd = safe_r_sql("SELECT DiSession, DiDistance, DiEnds, DiArrows FROM DistanceInformation WHERE DiTournament=$T AND DiType='Q'");
            while ($rd = safe_fetch($qd)) { $di[(int)$rd->DiSession][(int)$rd->DiDistance] = array((int)$rd->DiEnds, (int)$rd->DiArrows); $emax = max($emax, (int)$rd->DiArrows); }
            $pmax = 0; foreach ($LetterPoint as $lp) $pmax = max($pmax, (int)$lp['N']);
            $emax *= $pmax;
        }
        $where = "En.EnTournament=$T AND Q.QuScore>0";
        if ($catIn !== '') $where .= " AND CONCAT(En.EnDivision,'|',En.EnClass) IN ($catIn)";
        $sql = "SELECT En.EnDivision dv, En.EnClass cl, D.DivDescription dd, C.ClDescription cd, C.ClSex sx, Q.QuClRank rk, Q.QuScore sc, Q.QuHits hits, Q.QuConfirm qconf, Q.QuIrmType qirm, $liveSel,
                Q.QuGold gold, Q.QuXnine xn, En.EnFirstName fam, En.EnName giv, Co.CoName club, Co.CoCode ccode, EXISTS(SELECT 1 FROM Flags FL WHERE FL.FlCode=Co.CoCode AND FL.FlTournament=Co.CoTournament AND (FL.FlJPG<>'' OR FL.FlSVG<>'')) AS logo $dcols
            FROM Entries En
            JOIN Qualifications Q ON Q.QuId=En.EnId
            LEFT JOIN Divisions D ON D.DivId=En.EnDivision AND D.DivTournament=En.EnTournament
            LEFT JOIN Classes C ON C.ClId=En.EnClass AND C.ClTournament=En.EnTournament
            LEFT JOIN Countries Co ON Co.CoId=En.EnCountry AND Co.CoTournament=En.EnTournament
            WHERE $where
            ORDER BY D.DivViewOrder, C.ClViewOrder, (Q.QuClRank=0), Q.QuClRank, Q.QuScore DESC, Q.QuGold DESC, Q.QuXnine DESC";
        $groups = array();
        $q = safe_r_sql($sql);
        while ($r = safe_fetch($q)) {
            $key = $r->dv . '|' . $r->cl;
            if (!isset($groups[$key])) $groups[$key] = array('event' => $key, 'name' => trim($r->dd . ' - ' . $r->cd), 'div' => (string)$r->dv, 'divname' => trim((string)$r->dd), 'clcode' => (string)$r->cl, 'clname' => trim((string)$r->cd), 'sex' => (int)$r->sx, 'nq' => 0, 'rows' => array());
            $row = array(
                'rank' => (int)$r->rk, 'name' => vd_name($r->fam, $r->giv), 'club' => (string)$r->club, 'ccode' => (string)$r->ccode, 'logo' => (int)$r->logo,
                'score' => (int)$r->sc, 'hits' => (int)$r->hits, 'live' => (int)$r->lv, 'gold' => (int)$r->gold, 'xnine' => (int)$r->xn, 'dists' => array(),
            );
            for ($i = 1; $i <= $nd; $i++) $row['dists'][] = (int)$r->{"d$i"};
            if ($curve || $trend) { $cv = vd_curve($r, $nd, $di, $LetterPoint, $det, $gch, $xch); if ($curve) $row['curve'] = $cv; if ($trend) { $row['_d'] = $det; $row['_fin'] = !((int)$r->qirm === 0 && ((int)$r->qconf & $cmask) !== $cmask); } }
            $groups[$key]['rows'][] = $row;
        }
        foreach ($groups as &$g) {
            foreach ($g['rows'] as $i => &$row) if ($row['rank'] <= 0) $row['rank'] = $i + 1;
            unset($row);
            if ($trend) { vd_trend($g['rows']); foreach ($g['rows'] as &$row) { if (!empty($row['_fin'])) unset($row['trend']); unset($row['_d'], $row['_fin']); } unset($row); }
        }
        unset($g);
        echo json_encode(array('status' => 'ok', 'ndist' => $nd, 'golds' => $goldsLbl, 'xnine' => $xnineLbl, 'emax' => $emax, 'groups' => array_values($groups)));
        break;
    case 'bracket':
        $team = !empty($_GET['team']) ? 1 : 0;
        if ($evIn !== '' && !empty($_GET['updown'])) {
            // montante-descendante : ajoute les épreuves liées (descendants par EvCodeParent)
            $par = array();
            $qe = safe_r_sql("SELECT EvCode, EvCodeParent FROM Events WHERE EvTournament=$T AND EvTeamEvent=$team AND EvCodeParent<>''");
            while ($re = safe_fetch($qe)) $par[$re->EvCode] = $re->EvCodeParent;
            $sel = array_map('trim', explode(',', $evIn));
            $have = array();
            foreach ($sel as $x) $have[trim($x, "'")] = 1;
            do {
                $added = false;
                foreach ($par as $c => $p) if (!isset($have[$c]) && isset($have[$p])) { $have[$c] = 1; $added = true; }
            } while ($added);
            $evIn = implode(',', array_map('StrSafe_DB', array_keys($have)));
        }
        $lg = "EXISTS(SELECT 1 FROM Flags FL WHERE FL.FlCode=%s.CoCode AND FL.FlTournament=%s.CoTournament AND (FL.FlJPG<>'' OR FL.FlSVG<>''))";
        if (!$team) {
            $where = $evIn !== '' ? " AND f1.FinEvent IN ($evIn)" : '';
            $sql = "SELECT f1.FinEvent ev, f1.FinMatchNo mno, g.GrPhase ph, E.EvEventName evname, E.EvMatchMode mm, E.EvFinalFirstPhase fph,
                    f1.FinAthlete a1, f2.FinAthlete a2, f1.FinScore sc1, f2.FinScore sc2, f1.FinSetScore ss1, f2.FinSetScore ss2,
                    f1.FinSetPoints sp1, f2.FinSetPoints sp2, f1.FinSetPointsByEnd spe1, f2.FinSetPointsByEnd spe2, f1.FinWinLose wl1, f2.FinWinLose wl2, f1.FinLive lv1, f2.FinLive lv2, f1.FinIrmType irm1, f2.FinIrmType irm2,
                    f1.FinTie tie1, f2.FinTie tie2, TRIM(f1.FinTbDecoded) tbd1, TRIM(f2.FinTbDecoded) tbd2, f1.FinTbClosest tbc1, f2.FinTbClosest tbc2,
                    e1.EnFirstName fam1, e1.EnName giv1, c1.CoName club1, c1.CoCode cc1, " . sprintf($lg, 'c1', 'c1') . " lg1,
                    e2.EnFirstName fam2, e2.EnName giv2, c2.CoName club2, c2.CoCode cc2, " . sprintf($lg, 'c2', 'c2') . " lg2,
                    IF(fs.FSTarget IS NULL OR fs.FSTarget='', f1.FinTarget, fs.FSTarget) tgt, RIGHT(fs.FSLetter,1) let1, RIGHT(fs2.FSLetter,1) let2
                FROM Finals f1
                JOIN Finals f2 ON f2.FinTournament=f1.FinTournament AND f2.FinEvent=f1.FinEvent AND f2.FinMatchNo=f1.FinMatchNo+1
                JOIN Events E ON E.EvCode=f1.FinEvent AND E.EvTournament=f1.FinTournament AND E.EvTeamEvent=0
                JOIN Grids g ON g.GrMatchNo=f1.FinMatchNo
                LEFT JOIN FinSchedule fs ON fs.FSTournament=f1.FinTournament AND fs.FSEvent=f1.FinEvent AND fs.FSTeamEvent=0 AND fs.FSMatchNo=f1.FinMatchNo
                LEFT JOIN FinSchedule fs2 ON fs2.FSTournament=f2.FinTournament AND fs2.FSEvent=f2.FinEvent AND fs2.FSTeamEvent=0 AND fs2.FSMatchNo=f2.FinMatchNo
                LEFT JOIN Entries e1 ON e1.EnId=f1.FinAthlete
                LEFT JOIN Countries c1 ON c1.CoId=e1.EnCountry AND c1.CoTournament=f1.FinTournament
                LEFT JOIN Entries e2 ON e2.EnId=f2.FinAthlete
                LEFT JOIN Countries c2 ON c2.CoId=e2.EnCountry AND c2.CoTournament=f1.FinTournament
                WHERE f1.FinTournament=$T AND f1.FinMatchNo%2=0 $where
                ORDER BY E.EvProgr, f1.FinEvent, g.GrPhase DESC, f1.FinMatchNo";
        } else {
            $where = $evIn !== '' ? " AND f1.TfEvent IN ($evIn)" : '';
            $sql = "SELECT f1.TfEvent ev, f1.TfMatchNo mno, g.GrPhase ph, E.EvEventName evname, E.EvMatchMode mm, E.EvFinalFirstPhase fph,
                    f1.TfTeam a1, f2.TfTeam a2, f1.TfScore sc1, f2.TfScore sc2, f1.TfSetScore ss1, f2.TfSetScore ss2,
                    f1.TfSetPoints sp1, f2.TfSetPoints sp2, f1.TfSetPointsByEnd spe1, f2.TfSetPointsByEnd spe2, f1.TfWinLose wl1, f2.TfWinLose wl2, f1.TfLive lv1, f2.TfLive lv2, f1.TfIrmType irm1, f2.TfIrmType irm2,
                    f1.TfTie tie1, f2.TfTie tie2, TRIM(f1.TfTbDecoded) tbd1, TRIM(f2.TfTbDecoded) tbd2, f1.TfTbClosest tbc1, f2.TfTbClosest tbc2,
                    '' fam1, '' giv1, c1.CoName club1, c1.CoCode cc1, " . sprintf($lg, 'c1', 'c1') . " lg1,
                    '' fam2, '' giv2, c2.CoName club2, c2.CoCode cc2, " . sprintf($lg, 'c2', 'c2') . " lg2,
                    f1.TfSubTeam sub1, f2.TfSubTeam sub2,
                    IF(fs.FSTarget IS NULL OR fs.FSTarget='', f1.TfTarget, fs.FSTarget) tgt, RIGHT(fs.FSLetter,1) let1, RIGHT(fs2.FSLetter,1) let2
                FROM TeamFinals f1
                JOIN TeamFinals f2 ON f2.TfTournament=f1.TfTournament AND f2.TfEvent=f1.TfEvent AND f2.TfMatchNo=f1.TfMatchNo+1
                JOIN Events E ON E.EvCode=f1.TfEvent AND E.EvTournament=f1.TfTournament AND E.EvTeamEvent=1
                JOIN Grids g ON g.GrMatchNo=f1.TfMatchNo
                LEFT JOIN FinSchedule fs ON fs.FSTournament=f1.TfTournament AND fs.FSEvent=f1.TfEvent AND fs.FSTeamEvent=1 AND fs.FSMatchNo=f1.TfMatchNo
                LEFT JOIN FinSchedule fs2 ON fs2.FSTournament=f2.TfTournament AND fs2.FSEvent=f2.TfEvent AND fs2.FSTeamEvent=1 AND fs2.FSMatchNo=f2.TfMatchNo
                LEFT JOIN Countries c1 ON c1.CoId=f1.TfTeam AND c1.CoTournament=f1.TfTournament
                LEFT JOIN Countries c2 ON c2.CoId=f2.TfTeam AND c2.CoTournament=f1.TfTournament
                WHERE f1.TfTournament=$T AND f1.TfMatchNo%2=0 $where
                ORDER BY E.EvProgr, f1.TfEvent, g.GrPhase DESC, f1.TfMatchNo";
        }
        $out = array();
        $q = safe_r_sql($sql);
        while ($r = safe_fetch($q)) {
            $ev = $r->ev;
            if (!isset($out[$ev])) $out[$ev] = array('event' => $ev, 'name' => $r->evname, 'team' => $team, 'mode' => ((int)$r->mm === 1 ? 'set' : 'cumul'), 'known' => false, 'phases' => array());
            $ph = (int)$r->ph;
            $isSet = ((int)$r->mm === 1);
            $mk = function ($k) use ($r, $isSet, $team) {
                $nm = $team ? trim((string)$r->{"club$k"}) : vd_name($r->{"fam$k"}, $r->{"giv$k"});
                if ($team && !empty($r->{"sub$k"}) && (int)$r->{"sub$k"} > 1) $nm .= ' ' . (int)$r->{"sub$k"};
                return array(
                    'known' => ((int)$r->{"a$k"} > 0), 'name' => $nm, 'club' => (string)$r->{"club$k"}, 'ccode' => (string)$r->{"cc$k"}, 'logo' => (int)$r->{"lg$k"},
                    'score' => $isSet ? (int)$r->{"ss$k"} : (int)$r->{"sc$k"}, 'total' => (int)$r->{"sc$k"},
                    'winner' => ((int)$r->{"wl$k"} === 1), 'irm' => (int)$r->{"irm$k"},
                    'short' => ($team ? $nm : trim(mb_strtoupper(trim($r->{"fam$k"}), 'UTF-8') . ' ' . mb_substr(trim($r->{"giv$k"}), 0, 1, 'UTF-8') . (trim($r->{"giv$k"}) !== '' ? '.' : ''))),
                    'letter' => (string)$r->{"let$k"},
                    'ends' => vd_ends($r->{"sp$k"}), 'pts' => vd_ends($r->{"spe$k"}),
                );
            };
            $a = $mk(1); $b = $mk(2);
            $started = ($a['total'] > 0 || $b['total'] > 0 || $a['score'] > 0 || $b['score'] > 0);
            $status = ($a['winner'] || $b['winner']) ? 'done' : (((int)$r->lv1 || (int)$r->lv2) ? 'live' : ($started ? 'running' : 'upcoming'));
            /* barrage (TB) : égalité à l'issue du match départagée par des flèches de barrage ou par la flèche la plus proche du centre */
            $tb = '';
            if ((int)$r->tie1 || (int)$r->tie2 || $r->tbd1 !== '' || $r->tbd2 !== '' || (int)$r->tbc1 || (int)$r->tbc2) {
                $tb = 'TB';
                $dec = $r->tbd1 !== '' ? $r->tbd1 : $r->tbd2;
                if ($dec !== '') $tb .= ' ' . $dec; elseif ((int)$r->tbc1 || (int)$r->tbc2) $tb .= ' centre';
            }
            $bye = ($ph === (int)$r->fph && $ph >= 2 && (!$a['known'] xor !$b['known']));
            if ($a['known'] || $b['known']) $out[$ev]['known'] = true;
            if (!isset($out[$ev]['phases'][$ph])) $out[$ev]['phases'][$ph] = array();
            $out[$ev]['phases'][$ph][] = array('no' => (int)$r->mno, 'target' => ltrim((string)$r->tgt, '0'), 'status' => $status, 'tb' => $tb, 'bye' => $bye, 'a' => $a, 'b' => $b);
        }
        $qm = safe_r_sql("SELECT EvCode, EvCodeParent, EvWinnerFinalRank, EvFinalFirstPhase FROM Events WHERE EvTournament=$T AND EvTeamEvent=$team");
        while ($rm = safe_fetch($qm)) if (isset($out[$rm->EvCode])) { $out[$rm->EvCode]['parent'] = (string)$rm->EvCodeParent; $out[$rm->EvCode]['rank_start'] = (int)$rm->EvWinnerFinalRank; $out[$rm->EvCode]['fph'] = (int)$rm->EvFinalFirstPhase; }
        $res = array();
        foreach ($out as $e) {
            krsort($e['phases']);
            $phs = array();
            foreach ($e['phases'] as $n => $ms) $phs[] = array('n' => $n, 'matches' => $ms);
            $e['phases'] = $phs;
            $res[] = $e;
        }
        echo json_encode(array('status' => 'ok', 'events' => $res));
        break;
    case 'rr':
        require_once(__DIR__ . '/lib/vd_rr.php');
        echo json_encode(array('status' => 'ok', 'events' => vd_rr_events($tourId, !empty($_GET['team']) ? 1 : 0, $evIn)), JSON_UNESCAPED_UNICODE);
        break;
    case 'startlist':
        $session = (int)($_GET['session'] ?? 0);
        if ($session < 0) $session = vd_next_session($T);    /* -1 = prochain départ */
        $where = "En.EnTournament=$T AND Q.QuTarget>0";
        if ($session > 0) $where .= " AND Q.QuSession=$session";
        if ($catIn !== '') $where .= " AND CONCAT(En.EnDivision,'|',En.EnClass) IN ($catIn)";
        $sql = "SELECT DISTINCT Q.QuSession ses, Q.QuTarget tg, Q.QuLetter lt, En.EnFirstName fam, En.EnName giv, En.EnDivision div_, En.EnClass cl, D.DivDescription dd, Cl.ClDescription cd, (IFNULL(D.DivViewOrder,0)*1000+IFNULL(Cl.ClViewOrder,0)) cord,
                C.CoName club, C.CoCode ccode, EXISTS(SELECT 1 FROM Flags FL WHERE FL.FlCode=C.CoCode AND FL.FlTournament=C.CoTournament AND (FL.FlJPG<>'' OR FL.FlSVG<>'')) AS logo
            FROM Qualifications Q
            JOIN Entries En ON En.EnId=Q.QuId
            LEFT JOIN Divisions D ON D.DivId=En.EnDivision AND D.DivTournament=En.EnTournament
            LEFT JOIN Classes Cl ON Cl.ClId=En.EnClass AND Cl.ClTournament=En.EnTournament
            LEFT JOIN Countries C ON C.CoId=En.EnCountry AND C.CoTournament=En.EnTournament
            WHERE $where
            ORDER BY Q.QuSession, Q.QuTarget, Q.QuLetter";
        $rows = array();
        $q = safe_r_sql($sql);
        while ($r = safe_fetch($q)) {
            $rows[] = array(
                'session' => (int)$r->ses, 'target' => ((int)$r->tg) . (string)$r->lt, 'tnum' => (int)$r->tg,
                'name' => vd_name($r->fam, $r->giv), 'club' => (string)$r->club, 'ccode' => (string)$r->ccode, 'logo' => (int)$r->logo,
                'cat' => trim($r->div_ . ' ' . $r->cl), 'catcode' => $r->div_ . '|' . $r->cl, 'catname' => trim($r->dd . ' - ' . $r->cd), 'cord' => (int)$r->cord,
            );
        }
        echo json_encode(array('status' => 'ok', 'rows' => $rows, 'session' => $session));
        break;

    case 'live':
        /* Score en direct : flèches de la volée en cours, scores de volée, de distance et total, 10/X. Les flèches saisies dans ISK mais pas encore importées (table IskData) complètent celles déjà enregistrées (Qualifications), comme le fait l'import d'ISK. */
        require_once('Common/Lib/ArrTargets.inc.php');
        $session = (int)($_GET['session'] ?? 0);
        if ($session < 0) $session = vd_next_session($T);    /* -1 = prochain départ */
        $nd = 1;
        $q = safe_r_sql("SELECT ToNumDist FROM Tournament WHERE ToId=$T");
        if ($r = safe_fetch($q)) $nd = max(1, min(8, (int)$r->ToNumDist));
        $di = array();
        $maxArr = 1;
        $q = safe_r_sql("SELECT DiSession, DiDistance, DiEnds, DiArrows FROM DistanceInformation WHERE DiTournament=$T AND DiType='Q'");
        while ($r = safe_fetch($q)) { $di[(int)$r->DiSession][(int)$r->DiDistance] = array((int)$r->DiEnds, (int)$r->DiArrows); $maxArr = max($maxArr, (int)$r->DiArrows); }
        $isk = array();
        $iskAt = array();
        $q = safe_r_sql("SELECT IskDtTargetNo k, IskDtDistance d, IskDtEndNo e, IskDtArrowstring s, IskDtUpdate u FROM IskData WHERE IskDtTournament=$T AND IskDtType='Q' AND IskDtMatchNo=0 AND IskDtEvent='' AND IskDtTeamInd=0");
        while ($r = safe_fetch($q)) {
            $isk[$r->k][(int)$r->d][(int)$r->e] = (string)$r->s;
            $iskAt[$r->k] = max($iskAt[$r->k] ?? 0, (int)strtotime($r->u));
        }
        $cols = '';
        for ($i = 1; $i <= $nd; $i++) {
            $cols .= ", Q.QuD{$i}Arrowstring a$i"
                . ", IF(IFNULL(TF.TfGoldsChars$i,'')='', IF(IFNULL(TF.TfGoldsChars,'')='', T.ToGoldsChars, TF.TfGoldsChars), TF.TfGoldsChars$i) g$i"
                . ", IF(IFNULL(TF.TfXNineChars$i,'')='', IF(IFNULL(TF.TfXNineChars,'')='', T.ToXNineChars, TF.TfXNineChars), TF.TfXNineChars$i) x$i";
        }
        $where = "En.EnTournament=$T AND Q.QuTarget>0";
        if ($session > 0) $where .= " AND Q.QuSession=$session";
        if ($catIn !== '') $where .= " AND CONCAT(En.EnDivision,'|',En.EnClass) IN ($catIn)";
        $sql = "SELECT Q.QuSession ses, Q.QuTarget tg, Q.QuLetter lt, Q.QuId qid, Q.QuTimestamp ts, En.EnFirstName fam, En.EnName giv, En.EnDivision div_, En.EnClass cl, D.DivDescription dd, Cl.ClDescription cd, (IFNULL(D.DivViewOrder,0)*1000+IFNULL(Cl.ClViewOrder,0)) cord,
                C.CoName club, C.CoCode ccode, EXISTS(SELECT 1 FROM Flags FL WHERE FL.FlCode=C.CoCode AND FL.FlTournament=C.CoTournament AND (FL.FlJPG<>'' OR FL.FlSVG<>'')) AS logo $cols
            FROM Qualifications Q
            JOIN Entries En ON En.EnId=Q.QuId
            JOIN Tournament T ON T.ToId=En.EnTournament
            LEFT JOIN TargetFaces TF ON TF.TfId=En.EnTargetFace AND TF.TfTournament=En.EnTournament
            LEFT JOIN Divisions D ON D.DivId=En.EnDivision AND D.DivTournament=En.EnTournament
            LEFT JOIN Classes Cl ON Cl.ClId=En.EnClass AND Cl.ClTournament=En.EnTournament
            LEFT JOIN Countries C ON C.CoId=En.EnCountry AND C.CoTournament=En.EnTournament
            WHERE $where
            ORDER BY Q.QuSession, Q.QuTarget, Q.QuLetter";
        $rows = array();
        $q = safe_r_sql($sql);
        while ($r = safe_fetch($q)) {
            $ses = (int)$r->ses;
            $key = $ses . '.' . $r->tg . $r->lt;
            $total = 0; $gT = 0; $xT = 0;
            $curD = 0; $curE = 0; $curEnds = 0; $curStr = ''; $curDs = 0;
            for ($d = 1; $d <= $nd; $d++) {
                if (!isset($di[$ses][$d])) continue;
                list($ends, $arrows) = $di[$ses][$d];
                if ($ends <= 0 || $arrows <= 0) continue;
                if ($curD === 0) { $curD = $d; $curEnds = $ends; }
                $str = str_pad((string)$r->{"a$d"}, $ends * $arrows);
                foreach (($isk[$key][$d] ?? array()) as $e => $es) {
                    if ($e < 1 || $e > $ends) continue;
                    for ($i = 0; $i < $arrows; $i++) if (isset($es[$i]) && $es[$i] !== ' ') $str[($e - 1) * $arrows + $i] = $es[$i];
                }
                $G = str_split(strtoupper((string)$r->{"g$d"})); $X = str_split(strtoupper((string)$r->{"x$d"}));
                $sc = 0; $hits = 0;
                for ($p = 0, $n = strlen($str); $p < $n; $p++) {
                    $u = strtoupper($str[$p]);
                    if ($u === ' ' || !isset($LetterPoint[$u])) continue;
                    $sc += (int)$LetterPoint[$u]['N'];
                    $hits++;
                    if (in_array($u, $G, true)) $gT++;
                    if (in_array($u, $X, true)) $xT++;
                }
                $total += $sc;
                if ($hits > 0) {
                    $last = 1;
                    for ($e = $ends; $e >= 1; $e--) if (trim(substr($str, ($e - 1) * $arrows, $arrows)) !== '') { $last = $e; break; }
                    $curD = $d; $curEnds = $ends; $curE = $last; $curDs = $sc;
                    $curStr = str_pad(substr($str, ($last - 1) * $arrows, $arrows), $arrows);
                }
            }
            $arr = array(); $ea = 0;
            for ($i = 0; $i < $maxArr; $i++) {
                $ch = ($curStr !== '' && isset($curStr[$i])) ? strtoupper($curStr[$i]) : ' ';
                if ($ch !== ' ' && isset($LetterPoint[$ch])) { $arr[] = (string)$LetterPoint[$ch]['P']; $ea += (int)$LetterPoint[$ch]['N']; } else $arr[] = '';
            }
            $last = max((int)($iskAt[$key] ?? 0), (int)strtotime((string)$r->ts));
            $rows[] = array(
                'id' => (int)$r->qid, 'session' => $ses, 'target' => ((int)$r->tg) . (string)$r->lt, 'tnum' => (int)$r->tg,
                'name' => vd_name($r->fam, $r->giv), 'club' => (string)$r->club, 'ccode' => (string)$r->ccode, 'logo' => (int)$r->logo,
                'cat' => trim($r->div_ . ' ' . $r->cl), 'catcode' => $r->div_ . '|' . $r->cl, 'catname' => trim($r->dd . ' - ' . $r->cd), 'cord' => (int)$r->cord,
                'arrows' => $arr, 'end' => $curE, 'ends' => $curEnds, 'enda' => $ea, 'dist' => $curD, 'dscore' => $curDs,
                'score' => $total, 'gold' => $gT, 'xnine' => $xT, 'last' => $last,
            );
        }
        echo json_encode(array('status' => 'ok', 'rows' => $rows, 'narrows' => $maxArr, 'session' => $session, 'ndist' => $nd, 'golds' => $goldsLbl, 'xnine' => $xnineLbl));
        break;

    case 'podium':
        $team = !empty($_GET['team']) ? 1 : 0;
        $out = array();
        if (!$team) {
            $where = $evIn !== '' ? " AND I.IndEvent IN ($evIn)" : '';
            $sql = "SELECT I.IndEvent ev, E.EvEventName evname, I.IndRankFinal rk, En.EnFirstName fam, En.EnName giv, C.CoName club, C.CoCode ccode,
                    EXISTS(SELECT 1 FROM Flags FL WHERE FL.FlCode=C.CoCode AND FL.FlTournament=C.CoTournament AND (FL.FlJPG<>'' OR FL.FlSVG<>'')) AS logo
                FROM Individuals I
                JOIN Events E ON E.EvCode=I.IndEvent AND E.EvTournament=I.IndTournament AND E.EvTeamEvent=0
                JOIN Entries En ON En.EnId=I.IndId
                LEFT JOIN Countries C ON C.CoId=En.EnCountry AND C.CoTournament=En.EnTournament
                WHERE I.IndTournament=$T AND I.IndRankFinal BETWEEN 1 AND 4 $where
                ORDER BY E.EvProgr, I.IndRankFinal";
            $q = safe_r_sql($sql);
            while ($r = safe_fetch($q)) {
                if (!isset($out[$r->ev])) $out[$r->ev] = array('event' => $r->ev, 'name' => $r->evname, 'team' => 0, 'places' => array());
                $out[$r->ev]['places'][] = array('rank' => (int)$r->rk, 'name' => vd_name($r->fam, $r->giv), 'club' => (string)$r->club, 'ccode' => (string)$r->ccode, 'logo' => (int)$r->logo, 'members' => array());
            }
        } else {
            $where = $evIn !== '' ? " AND Te.TeEvent IN ($evIn)" : '';
            $sql = "SELECT Te.TeEvent ev, E.EvEventName evname, Te.TeRankFinal rk, Te.TeCoId coid, Te.TeSubTeam sub, C.CoName club, C.CoCode ccode,
                    EXISTS(SELECT 1 FROM Flags FL WHERE FL.FlCode=C.CoCode AND FL.FlTournament=C.CoTournament AND (FL.FlJPG<>'' OR FL.FlSVG<>'')) AS logo
                FROM Teams Te
                JOIN Events E ON E.EvCode=Te.TeEvent AND E.EvTournament=Te.TeTournament AND E.EvTeamEvent=1
                LEFT JOIN Countries C ON C.CoId=Te.TeCoId AND C.CoTournament=Te.TeTournament
                WHERE Te.TeTournament=$T AND Te.TeFinEvent=1 AND Te.TeRankFinal BETWEEN 1 AND 4 $where
                ORDER BY E.EvProgr, Te.TeRankFinal";
            $q = safe_r_sql($sql);
            $rows = array();
            while ($r = safe_fetch($q)) $rows[] = $r;
            foreach ($rows as $r) {
                if (!isset($out[$r->ev])) $out[$r->ev] = array('event' => $r->ev, 'name' => $r->evname, 'team' => 1, 'places' => array());
                $mem = array();
                $mq = safe_r_sql("SELECT En.EnFirstName fam, En.EnName giv FROM TeamFinComponent TF JOIN Entries En ON En.EnId=TF.TfcId
                    WHERE TF.TfcTournament=$T AND TF.TfcEvent=" . StrSafe_DB($r->ev) . " AND TF.TfcCoId=" . (int)$r->coid . " AND TF.TfcSubTeam=" . (int)$r->sub . " ORDER BY TF.TfcOrder");
                while ($m = safe_fetch($mq)) $mem[] = vd_name($m->fam, $m->giv);
                $nm = trim((string)$r->club);
                if ((int)$r->sub > 1) $nm .= ' ' . (int)$r->sub;
                $out[$r->ev]['places'][] = array('rank' => (int)$r->rk, 'name' => $nm, 'club' => '', 'ccode' => (string)$r->ccode, 'logo' => (int)$r->logo, 'members' => $mem);
            }
        }
        $res = array();
        foreach ($out as $e) { $e['known'] = count($e['places']) >= 3; $res[] = $e; }
        echo json_encode(array('status' => 'ok', 'events' => $res));
        break;
    case 'next':
        /* prochains matchs de phases finales (individuels et/ou équipes) non terminés, d'après le planning d'Ianseo */
        $tm = isset($_GET['team']) ? (int)$_GET['team'] : 2;
        $limit = max(1, min(300, (int)($_GET['limit'] ?? 8)));
        $onlyToday = !empty($_GET['today']);
        $items = array();
        foreach (array(0, 1) as $team) {
            if ($tm !== 2 && $tm !== $team) continue;
            $P = $team ? 'Tf' : 'Fin';
            $TB = $team ? 'TeamFinals' : 'Finals';
            $A = $team ? 'TfTeam' : 'FinAthlete';
            $where = $evIn !== '' ? " AND f1.{$P}Event IN ($evIn)" : '';
            $nm = $team
                ? "'' fam1, '' giv1, c1.CoName club1, '' fam2, '' giv2, c2.CoName club2"
                : "e1.EnFirstName fam1, e1.EnName giv1, c1.CoName club1, e2.EnFirstName fam2, e2.EnName giv2, c2.CoName club2";
            $joins = $team
                ? "LEFT JOIN Countries c1 ON c1.CoId=f1.TfTeam AND c1.CoTournament=f1.TfTournament LEFT JOIN Countries c2 ON c2.CoId=f2.TfTeam AND c2.CoTournament=f1.TfTournament"
                : "LEFT JOIN Entries e1 ON e1.EnId=f1.FinAthlete LEFT JOIN Countries c1 ON c1.CoId=e1.EnCountry AND c1.CoTournament=f1.FinTournament
                   LEFT JOIN Entries e2 ON e2.EnId=f2.FinAthlete LEFT JOIN Countries c2 ON c2.CoId=e2.EnCountry AND c2.CoTournament=f1.FinTournament";
            $day = $onlyToday ? " AND fs.FSScheduledDate=CURDATE()" : '';
            $sql = "SELECT f1.{$P}Event ev, f1.{$P}MatchNo mno, g.GrPhase ph, E.EvEventName evname, E.EvFinalFirstPhase fph,
                    f1.$A a1, f2.$A a2, f1.{$P}WinLose wl1, f2.{$P}WinLose wl2, f1.{$P}Live lv1, f2.{$P}Live lv2,
                    fs.FSScheduledDate dt, fs.FSScheduledTime tm, IF(fs.FSTarget='', f1.{$P}Target, fs.FSTarget) tgt, fs2.FSTarget tgt2, $nm
                FROM $TB f1
                JOIN $TB f2 ON f2.{$P}Tournament=f1.{$P}Tournament AND f2.{$P}Event=f1.{$P}Event AND f2.{$P}MatchNo=f1.{$P}MatchNo+1
                JOIN Events E ON E.EvCode=f1.{$P}Event AND E.EvTournament=f1.{$P}Tournament AND E.EvTeamEvent=$team
                JOIN Grids g ON g.GrMatchNo=f1.{$P}MatchNo
                JOIN FinSchedule fs ON fs.FSTournament=f1.{$P}Tournament AND fs.FSEvent=f1.{$P}Event AND fs.FSTeamEvent=$team AND fs.FSMatchNo=f1.{$P}MatchNo AND fs.FSScheduledDate>'0000-00-00'
                LEFT JOIN FinSchedule fs2 ON fs2.FSTournament=f2.{$P}Tournament AND fs2.FSEvent=f2.{$P}Event AND fs2.FSTeamEvent=$team AND fs2.FSMatchNo=f2.{$P}MatchNo
                $joins
                WHERE f1.{$P}Tournament=$T AND f1.{$P}MatchNo%2=0 AND f1.{$P}WinLose=0 AND f2.{$P}WinLose=0 $where $day";
            $q = safe_r_sql($sql);
            while ($r = safe_fetch($q)) {
                $k1 = ((int)$r->a1 > 0); $k2 = ((int)$r->a2 > 0);
                if (!$k1 && !$k2) continue;
                if ((int)$r->ph === (int)$r->fph && (int)$r->ph >= 2 && ($k1 xor $k2)) continue; // exempt
                $mk = function ($k) use ($r, $team) {
                    $known = ((int)$r->{"a$k"} > 0);
                    $club = trim((string)$r->{"club$k"});
                    return array('known' => $known, 'name' => $known ? ($team ? $club : vd_name($r->{"fam$k"}, $r->{"giv$k"})) : '', 'club' => $team ? '' : $club);
                };
                $tg1 = ltrim((string)$r->tgt, '0'); $tg2 = ltrim((string)$r->tgt2, '0');
                $items[] = array(
                    'date' => (string)$r->dt, 'time' => substr((string)$r->tm, 0, 5), 'event' => $r->ev, 'ename' => $r->evname, 'team' => $team,
                    'ph' => (int)$r->ph, 'no' => (int)$r->mno, 'target' => $tg1 . (($tg2 !== '' && $tg2 !== $tg1) ? '-' . $tg2 : ''),
                    'live' => ((int)$r->lv1 || (int)$r->lv2) ? 1 : 0, 'a' => $mk(1), 'b' => $mk(2),
                );
            }
        }
        usort($items, function ($x, $y) {
            $c = strcmp($x['date'] . ' ' . $x['time'], $y['date'] . ' ' . $y['time']);
            if ($c) return $c;
            $c = ((int)$x['target'] <=> (int)$y['target']);
            return $c ?: strcmp($x['event'], $y['event']);
        });
        $slots = max(0, (int)($_GET['slots'] ?? 0));
        if ($slots > 0) {   /* seulement les N prochains créneaux horaires (tous les matchs d'un même horaire) */
            $keep = array(); $seen = array();
            foreach ($items as $it) { $k = $it['date'] . ' ' . $it['time']; $seen[$k] = 1; if (count($seen) > $slots) break; $keep[] = $it; }
            $items = $keep;
        }
        echo json_encode(array('status' => 'ok', 'total' => count($items), 'matches' => array_slice($items, 0, $limit)), JSON_UNESCAPED_UNICODE);
        break;
    case 'schedule':
        require_once('Common/Lib/Fun_Scheduler.php');
        $evNames = array();
        $q = safe_r_sql("SELECT EvCode, EvEventName FROM Events WHERE EvTournament=$T");
        while ($r = safe_fetch($q)) $evNames[$r->EvCode] = $r->EvEventName;
        $S = new Scheduler($tourId);
        $days = array(); $warm = array();
        foreach ($S->GetSchedule() as $day => $groups) {
            if ($day === '' || $day === '0000-00-00') continue;
            foreach ($groups as $times) foreach ($times as $t => $sess) foreach ($sess as $se => $dists) foreach ($dists as $d => $items) foreach ($items as $it) {
                $wk = $day . '|' . preg_replace('/W$/', '', (string)$it->UID);
                if (!empty($it->Warmup)) { $warm[$wk] = array((string)$it->Start, (int)$it->Duration); continue; }
                $start = (string)$it->Start;
                $dur = (int)$it->Duration;
                if (isset($warm[$wk])) { $start = $warm[$wk][0]; $dur += $warm[$wk][1]; }
                $end = '';
                if ($dur > 0 && preg_match('/^(\d+):(\d+)/', $start, $m)) {
                    $mins = (int)$m[1] * 60 + (int)$m[2] + $dur;
                    $end = sprintf('%02d:%02d', intdiv($mins, 60) % 24, $mins % 60);
                }
                $evs = array();
                foreach (preg_split('/\s*,\s*/', trim((string)$it->Events)) as $c) {
                    if ($c === '') continue;
                    $evs[] = array('code' => $c, 'name' => isset($evNames[$c]) ? $evNames[$c] : $c);
                }
                $row = array(
                    'type' => (string)$it->Type, 'start' => substr($start, 0, 5), 'end' => $end, 'duration' => $dur,
                    'title' => trim((string)$it->Title), 'sub' => trim((string)$it->SubTitle), 'text' => trim((string)$it->Text),
                    'phase' => in_array($it->Type, array('I', 'T'), true) ? trim((string)$it->Text) : '',
                    'ph' => (in_array($it->Type, array('I', 'T'), true) && (float)$it->Order > 1) ? (int)round(1 / ((float)$it->Order - 1)) - 1 : -1,
                    'comment' => trim((string)$it->Comments), 'shift' => (int)$it->Shift, 'location' => trim((string)($it->RowLocation ?? '')),
                    'events' => $evs,
                );
                if (!isset($days[$day])) $days[$day] = array('date' => $day, 'items' => array());
                $days[$day]['items'][] = $row;
            }
        }
        ksort($days);
        foreach ($days as &$dd) usort($dd['items'], function ($a, $b) { return strcmp($a['start'], $b['start']); });
        unset($dd);
        echo json_encode(array('status' => 'ok', 'days' => array_values($days)), JSON_UNESCAPED_UNICODE);
        break;
    default:
        http_response_code(400);
        echo json_encode(array('status' => 'error', 'message' => 'type inconnu'));
}
