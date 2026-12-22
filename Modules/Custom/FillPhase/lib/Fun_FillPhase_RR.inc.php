<?php
/**
 * FillPhase — volet ROUND ROBIN (poules toutes rondes : Modules/RoundRobin).
 *
 * Réutilise le cœur d'iAnseo, sans réimplémenter les règles :
 *  - saisie des flèches  : Modules/RoundRobin/Lib.php::RobinUpdateArrowString() (qui appelle
 *    RobinMatchTotal() -> setWinner() -> calculateGroupRank()), exactement comme Spotting/InsertPoint ;
 *  - validation du match : mêmes UPDATE que Spotting-action.php 'confirmMatch' ;
 *  - promotion vers le niveau suivant / tableau final : on pilote Modules/RoundRobin/AbsRobin-action.php
 *    (case 'buildSoTable') en lui fournissant le même $_REQUEST que l'écran "Contrôler les ex-aequo"
 *    (voir ajax.php, action rrStep).
 *
 * Vocabulaire : un "niveau" (RrLevLevel) est une phase de poules (Aller, Retour...), un "groupe" une poule
 * du niveau, une "ronde" un jeu de matchs simultanés, un "match" = une paire de lignes MatchNo 2k / 2k+1.
 */

require_once('Modules/RoundRobin/Lib.php');
require_once('Common/Lib/ArrTargets.inc.php');

/**
 * Vrai si la résolution d'une poule/niveau serait sans effet dans AbsRobin-action.php 'buildSoTable' :
 * personne n'est alimenté en aval (ni niveau suivant, ni tableau final) et ce n'est pas le cas spécial
 * D1 2026 (niveau 1 de FCL/HCL/HCO, qui alimente les play-off/play-down). C'est le cas des play-down :
 * leur dernier niveau est simplement terminé quand tous les matchs sont validés.
 */
function FP_RR_ResolveIsNoop($event, $team, $level, $group, $tourId) {
    $tourId = intval($tourId);
    $team   = intval($team) ? 1 : 0;
    if (!empty($_SESSION['TourLocSubRule']) && $_SESSION['TourLocSubRule'] == 'SetFRD12026'
        && in_array($event, array('FCL', 'HCL', 'HCO'), true) && intval($level) == 1) {
        return false;
    }
    $rs = safe_r_sql("SELECT COUNT(*) AS n FROM RoundRobinParticipants
        WHERE RrPartTournament={$tourId} AND RrPartTeam={$team} AND RrPartEvent=" . StrSafe_DB($event) . "
            AND RrPartSourceLevel=" . intval($level) . " AND RrPartSourceGroup=" . intval($group));
    $r = safe_fetch($rs);
    return !$r || intval($r->n) == 0;
}

/** Niveaux d'un événement RR, avec leurs compteurs de matchs/participants/résolution. */
function FP_RR_GetLevels($event, $team, $tourId) {
    $tourId = intval($tourId);
    $team   = intval($team) ? 1 : 0;
    $ev     = StrSafe_DB($event);

    $levels = array();
    $rs = safe_r_sql("SELECT RrLevLevel, RrLevName, RrLevSoSolved, RrLevMatchMode FROM RoundRobinLevel
        WHERE RrLevTournament={$tourId} AND RrLevTeam={$team} AND RrLevEvent={$ev} ORDER BY RrLevLevel");
    while ($r = safe_fetch($rs)) {
        $lvl = intval($r->RrLevLevel);
        $levels[$lvl] = array(
            'level'      => $lvl,
            'name'       => $r->RrLevName,
            'matchMode'  => intval($r->RrLevMatchMode),
            'soSolved'   => intval($r->RrLevSoSolved),
            'pairs'      => 0,   // matchs "réels" (2 participants connus)
            'confirmed'  => 0,   // dont validés
            'started'    => 0,   // dont au moins une flèche saisie
            'partsTotal' => 0,
            'partsSet'   => 0,
            'groups'     => array(),
        );
    }

    $rs = safe_r_sql("SELECT RrGrLevel, RrGrGroup, RrGrSoSolved FROM RoundRobinGroup
        WHERE RrGrTournament={$tourId} AND RrGrTeam={$team} AND RrGrEvent={$ev} ORDER BY RrGrLevel, RrGrGroup");
    while ($r = safe_fetch($rs)) {
        if (isset($levels[intval($r->RrGrLevel)])) {
            $levels[intval($r->RrGrLevel)]['groups'][intval($r->RrGrGroup)] = intval($r->RrGrSoSolved);
        }
    }

    $rs = safe_r_sql("SELECT m1.RrMatchLevel AS L, COUNT(*) AS n,
            SUM(m1.RrMatchConfirmed>0 AND m2.RrMatchConfirmed>0) AS conf,
            SUM(TRIM(m1.RrMatchArrowstring)!='' OR TRIM(m2.RrMatchArrowstring)!='') AS started
        FROM RoundRobinMatches m1
        INNER JOIN RoundRobinMatches m2 ON m2.RrMatchTournament=m1.RrMatchTournament AND m2.RrMatchTeam=m1.RrMatchTeam
            AND m2.RrMatchEvent=m1.RrMatchEvent AND m2.RrMatchLevel=m1.RrMatchLevel AND m2.RrMatchGroup=m1.RrMatchGroup
            AND m2.RrMatchRound=m1.RrMatchRound AND m2.RrMatchMatchNo=m1.RrMatchMatchNo+1
        WHERE m1.RrMatchTournament={$tourId} AND m1.RrMatchTeam={$team} AND m1.RrMatchEvent={$ev}
            AND m1.RrMatchMatchNo%2=0 AND m1.RrMatchAthlete>0 AND m2.RrMatchAthlete>0
        GROUP BY m1.RrMatchLevel");
    while ($r = safe_fetch($rs)) {
        $l = intval($r->L);
        if (!isset($levels[$l])) continue;
        $levels[$l]['pairs']     = intval($r->n);
        $levels[$l]['confirmed'] = intval($r->conf);
        $levels[$l]['started']   = intval($r->started);
    }

    $rs = safe_r_sql("SELECT RrPartLevel AS L, COUNT(*) AS n, SUM(RrPartParticipant>0) AS setn
        FROM RoundRobinParticipants
        WHERE RrPartTournament={$tourId} AND RrPartTeam={$team} AND RrPartEvent={$ev} AND RrPartLevel>0
        GROUP BY RrPartLevel");
    while ($r = safe_fetch($rs)) {
        $l = intval($r->L);
        if (!isset($levels[$l])) continue;
        $levels[$l]['partsTotal'] = intval($r->n);
        $levels[$l]['partsSet']   = intval($r->setn);
    }

    // niveau "terminal" : tous les matchs validés et rien à alimenter en aval -> pas de résolution à faire
    foreach ($levels as $lvl => &$L) {
        $L['terminal'] = ($L['pairs'] > 0 && $L['confirmed'] >= $L['pairs'] && !$L['soSolved']
            && FP_RR_ResolveIsNoop($event, $team, $lvl, count($L['groups']) ? 1 : 0, $tourId));
    }
    unset($L);

    return $levels;
}

/**
 * Prochaine action à faire pour un événement RR :
 *   fill          : des matchs réels ne sont pas encore joués/validés (level)
 *   resolveGroup  : tous les matchs du niveau sont validés, la poule (group) n'est pas "résolue"
 *   resolveLevel  : toutes les poules sont résolues, le niveau lui-même ne l'est pas
 *   waiting       : ce niveau n'est pas encore alimenté (qualif non faite, ou événement parent pas fini)
 *   done          : tous les niveaux sont résolus (le tableau final éventuel se joue côté "Finales")
 */
function FP_RR_NextStep($event, $team, $tourId) {
    $levels = FP_RR_GetLevels($event, $team, $tourId);
    if (!count($levels)) {
        return array('step' => 'waiting', 'level' => 0, 'why' => 'Aucun niveau RR configuré.');
    }
    foreach ($levels as $lvl => $L) {
        if ($L['partsTotal'] == 0 || $L['partsSet'] < $L['partsTotal']) {
            return array('step' => 'waiting', 'level' => $lvl, 'why' => 'Niveau ' . $lvl . ' pas encore alimenté (' . $L['partsSet'] . '/' . $L['partsTotal'] . ').');
        }
        if ($L['pairs'] > $L['confirmed']) {
            return array('step' => 'fill', 'level' => $lvl);
        }
        if (!empty($L['terminal'])) continue;
        foreach ($L['groups'] as $g => $solved) {
            if (!$solved) {
                return array('step' => 'resolveGroup', 'level' => $lvl, 'group' => $g);
            }
        }
        if (!$L['soSolved']) {
            return array('step' => 'resolveLevel', 'level' => $lvl, 'group' => 0);
        }
    }
    return array('step' => 'done');
}

/**
 * Grille des poules, même structure que le module Prints (Modules/Custom/Prints/PrnPoolGrid.inc.php) :
 * une ligne par poule (événement · niveau · poule), une colonne par tour, une case par (poule, tour) avec
 * son statut : waiting (archers/équipes pas encore connus), ongoing (matchs à valider) ou done (tous validés).
 * Retour : liste d'événements, chacun avec ses poules ; chaque poule a 'rounds' => n => {matches, confirmed, status}.
 */
function FP_RR_GetGrid($tourId) {
    $tourId = intval($tourId);
    $events = array();

    $rs = safe_r_sql("SELECT EvCode, EvEventName, EvTeamEvent, EvFinalFirstPhase
        FROM Events
        WHERE EvTournament={$tourId} AND EvElimType=5 AND EXISTS (
            SELECT 1 FROM RoundRobinLevel WHERE RrLevTournament=EvTournament AND RrLevEvent=EvCode AND RrLevTeam=EvTeamEvent)
        ORDER BY EvTeamEvent, EvProgr");
    while ($e = safe_fetch($rs)) {
        $levels = FP_RR_GetLevels($e->EvCode, $e->EvTeamEvent, $tourId);
        $next   = FP_RR_NextStep($e->EvCode, $e->EvTeamEvent, $tourId);
        $ev = StrSafe_DB($e->EvCode);
        $team = intval($e->EvTeamEvent);

        $groups = array();
        $rg = safe_r_sql("SELECT RrGrLevel, RrGrGroup, RrGrName, RrGrSoSolved FROM RoundRobinGroup
            WHERE RrGrTournament={$tourId} AND RrGrTeam={$team} AND RrGrEvent={$ev} AND RrGrLevel>0
            ORDER BY RrGrLevel, RrGrGroup");
        while ($g = safe_fetch($rg)) {
            $key = intval($g->RrGrLevel) . '|' . intval($g->RrGrGroup);
            $name = trim((string) $g->RrGrName);
            $groups[$key] = array(
                'level'    => intval($g->RrGrLevel),
                'levelName'=> $levels[intval($g->RrGrLevel)]['name'] ?? '',
                'group'    => intval($g->RrGrGroup),
                'name'     => $name !== '' ? $name : 'Poule ' . intval($g->RrGrGroup),
                'solved'   => intval($g->RrGrSoSolved),
                'terminal' => !empty($levels[intval($g->RrGrLevel)]['terminal']),
                'rounds'   => array(),
            );
        }

        $rm = safe_r_sql("SELECT m1.RrMatchLevel AS L, m1.RrMatchGroup AS G, m1.RrMatchRound AS R,
                COUNT(*) AS n,
                SUM(m1.RrMatchAthlete>0 AND m2.RrMatchAthlete>0) AS known,
                SUM(m1.RrMatchAthlete>0 AND m2.RrMatchAthlete>0 AND m1.RrMatchConfirmed>0 AND m2.RrMatchConfirmed>0) AS conf
            FROM RoundRobinMatches m1
            INNER JOIN RoundRobinMatches m2 ON m2.RrMatchTournament=m1.RrMatchTournament AND m2.RrMatchTeam=m1.RrMatchTeam
                AND m2.RrMatchEvent=m1.RrMatchEvent AND m2.RrMatchLevel=m1.RrMatchLevel AND m2.RrMatchGroup=m1.RrMatchGroup
                AND m2.RrMatchRound=m1.RrMatchRound AND m2.RrMatchMatchNo=m1.RrMatchMatchNo+1
            WHERE m1.RrMatchTournament={$tourId} AND m1.RrMatchTeam={$team} AND m1.RrMatchEvent={$ev}
                AND m1.RrMatchLevel>0 AND m1.RrMatchMatchNo%2=0
            GROUP BY m1.RrMatchLevel, m1.RrMatchGroup, m1.RrMatchRound
            ORDER BY m1.RrMatchLevel, m1.RrMatchGroup, m1.RrMatchRound");
        $maxRound = 0;
        while ($m = safe_fetch($rm)) {
            $key = intval($m->L) . '|' . intval($m->G);
            if (!isset($groups[$key])) continue;
            $known = intval($m->known); $conf = intval($m->conf);
            $status = ($known == 0) ? 'waiting' : (($conf >= $known) ? 'done' : 'ongoing');
            $groups[$key]['rounds'][intval($m->R)] = array('matches' => $known, 'confirmed' => $conf, 'status' => $status);
            $maxRound = max($maxRound, intval($m->R));
        }

        $events[] = array(
            'event'    => $e->EvCode,
            'name'     => $e->EvEventName,
            'team'     => $team,
            'next'     => $next,
            'maxRound' => $maxRound,
            'groups'   => array_values($groups),
        );
    }
    return $events;
}

/** Statut de tous les événements RR du tournoi, pour l'écran. */
function FP_RR_GetStatus($tourId) {
    $tourId = intval($tourId);
    $out = array();
    $rs = safe_r_sql("SELECT EvCode, EvEventName, EvTeamEvent, EvElim1, EvE1ShootOff, EvShootOff, EvFinalFirstPhase
        FROM Events
        WHERE EvTournament={$tourId} AND EvElimType=5 AND EXISTS (
            SELECT 1 FROM RoundRobinLevel WHERE RrLevTournament=EvTournament AND RrLevEvent=EvCode AND RrLevTeam=EvTeamEvent)
        ORDER BY EvTeamEvent, EvProgr");
    while ($r = safe_fetch($rs)) {
        $levels = FP_RR_GetLevels($r->EvCode, $r->EvTeamEvent, $tourId);
        $next   = FP_RR_NextStep($r->EvCode, $r->EvTeamEvent, $tourId);

        $pairs = 0; $conf = 0; $started = 0;
        foreach ($levels as $L) { $pairs += $L['pairs']; $conf += $L['confirmed']; $started += $L['started']; }

        if ($next['step'] === 'done')        $status = 'done';
        elseif ($next['step'] === 'waiting') $status = ($started || $conf) ? 'ongoing' : 'waiting';
        else                                 $status = ($started || $conf || $next['level'] > 1) ? 'ongoing' : 'waiting';

        $out[] = array(
            'event'    => $r->EvCode,
            'name'     => $r->EvEventName,
            'team'     => intval($r->EvTeamEvent),
            'bracket'  => intval($r->EvFinalFirstPhase) > 0,
            'status'   => $status,
            'next'     => $next,
            'levels'   => array_values($levels),
        );
    }
    return $out;
}

/**
 * Remplit (flèches aléatoires) et valide les matchs RR non encore validés d'un niveau.
 * $onlyOneRound=true : une seule ronde (la plus petite ronde en attente), sinon tout le niveau.
 */
function FP_RR_FillLevel($event, $team, $level, $tourId, $onlyOneRound = false, $onlyGroup = 0, $onlyRoundNo = 0) {
    global $LetterPoint;

    $tourId = intval($tourId);
    $team   = intval($team) ? 1 : 0;
    $level  = intval($level);
    $ev     = StrSafe_DB($event);

    checkFullACL(AclRobin, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_ROBIN)) {
        return array('error' => 'Le round robin est verrouillé pour ce tournoi.');
    }

    $rs = safe_r_sql("SELECT RrLevArrows, RrLevEnds, RrLevSO, RrLevMatchMode, EvFinalTargetType
        FROM RoundRobinLevel
        INNER JOIN Events ON EvTournament=RrLevTournament AND EvCode=RrLevEvent AND EvTeamEvent=RrLevTeam
        WHERE RrLevTournament={$tourId} AND RrLevTeam={$team} AND RrLevEvent={$ev} AND RrLevLevel={$level}");
    $lv = safe_fetch($rs);
    if (!$lv) return array('error' => 'Niveau RR introuvable.');

    $obj = (object) array(
        'ends'  => intval($lv->RrLevEnds),
        'arrows'=> intval($lv->RrLevArrows),
        'so'    => max(1, intval($lv->RrLevSO)),
        'winAt' => intval($lv->RrLevEnds) + 1,   // même règle que RobinMatchTotal() : RrLevEnds+1
    );
    $maxArrows = $obj->ends * $obj->arrows;
    if ($maxArrows <= 0) return array('error' => 'Format de match RR introuvable.');

    $letters = FP_GetScoringLetters(intval($lv->EvFinalTargetType));
    if (!count($letters)) $letters = array('9');

    $rs = safe_r_sql("SELECT m1.RrMatchGroup AS G, m1.RrMatchRound AS R, m1.RrMatchMatchNo AS N
        FROM RoundRobinMatches m1
        INNER JOIN RoundRobinMatches m2 ON m2.RrMatchTournament=m1.RrMatchTournament AND m2.RrMatchTeam=m1.RrMatchTeam
            AND m2.RrMatchEvent=m1.RrMatchEvent AND m2.RrMatchLevel=m1.RrMatchLevel AND m2.RrMatchGroup=m1.RrMatchGroup
            AND m2.RrMatchRound=m1.RrMatchRound AND m2.RrMatchMatchNo=m1.RrMatchMatchNo+1
        WHERE m1.RrMatchTournament={$tourId} AND m1.RrMatchTeam={$team} AND m1.RrMatchEvent={$ev} AND m1.RrMatchLevel={$level}
            AND m1.RrMatchMatchNo%2=0 AND m1.RrMatchAthlete>0 AND m2.RrMatchAthlete>0
            AND (m1.RrMatchConfirmed=0 OR m2.RrMatchConfirmed=0)"
            . (intval($onlyGroup)   ? " AND m1.RrMatchGroup=" . intval($onlyGroup) : '')
            . (intval($onlyRoundNo) ? " AND m1.RrMatchRound=" . intval($onlyRoundNo) : '') . "
        ORDER BY m1.RrMatchRound, m1.RrMatchGroup, m1.RrMatchMatchNo");
    $todo = array();
    while ($r = safe_fetch($rs)) $todo[] = array('g' => intval($r->G), 'r' => intval($r->R), 'n' => intval($r->N));
    if (!count($todo)) return array('status' => 'nothing', 'filled' => 0);

    if ($onlyOneRound) {
        $firstRound = $todo[0]['r'];
        $todo = array_values(array_filter($todo, function ($t) use ($firstRound) { return $t['r'] == $firstRound; }));
    }

    $filled = 0;
    $undecided = 0;
    $lastRound = 0;
    foreach ($todo as $t) {
        $m1 = $t['n'];
        $m2 = $m1 + 1;
        $lastRound = $t['r'];

        if (intval($lv->RrLevMatchMode) == 1) {
            list($a1, $a2, $tb1, $tb2) = FP_GenerateSetMatchArrows($letters, $obj);
        } else {
            list($a1, $a2) = FP_GenerateDecisiveArrows($letters, $obj, $maxArrows);
            $tb1 = $tb2 = null;
        }
        // Les flèches non tirées (match de sets arrêté avant la dernière volée) ne sont pas écrites.
        RobinUpdateArrowString($m1, $event, $team, $level, $t['g'], $t['r'], $a1, 1, strlen($a1), $tourId);
        RobinUpdateArrowString($m2, $event, $team, $level, $t['g'], $t['r'], $a2, 1, strlen($a2), $tourId);
        if ($tb1 !== null) {
            RobinUpdateArrowString($m1, $event, $team, $level, $t['g'], $t['r'], $tb1, $maxArrows + 1, $maxArrows + $obj->so, $tourId);
            RobinUpdateArrowString($m2, $event, $team, $level, $t['g'], $t['r'], $tb2, $maxArrows + 1, $maxArrows + $obj->so, $tourId);
        }

        // Vainqueur trouvé ? (WinLose=1 sur l'un des deux côtés)
        $rw = safe_r_sql("SELECT SUM(RrMatchWinLose) AS w FROM RoundRobinMatches
            WHERE RrMatchTournament={$tourId} AND RrMatchTeam={$team} AND RrMatchEvent={$ev} AND RrMatchLevel={$level}
                AND RrMatchGroup={$t['g']} AND RrMatchRound={$t['r']} AND RrMatchMatchNo IN ({$m1},{$m2})");
        $w = safe_fetch($rw);
        if (!$w || intval($w->w) < 1) { $undecided++; continue; }

        // validation : mêmes colonnes que Spotting-action.php 'confirmMatch'
        safe_w_sql("UPDATE RoundRobinMatches SET RrMatchStatus=1, RrMatchConfirmed=1, RrMatchDateTime=" . StrSafe_DB(date('Y-m-d H:i:s')) . "
            WHERE RrMatchTournament={$tourId} AND RrMatchTeam={$team} AND RrMatchEvent={$ev} AND RrMatchLevel={$level}
                AND RrMatchGroup={$t['g']} AND RrMatchRound={$t['r']} AND RrMatchMatchNo IN ({$m1},{$m2})");
        $filled++;
    }

    if ($undecided) {
        return array('error' => $undecided . ' match(s) sans vainqueur après saisie (égalité non départagée ?).', 'filled' => $filled);
    }
    return array('status' => 'filled', 'filled' => $filled, 'round' => $lastRound);
}

/**
 * Construit le $_REQUEST attendu par AbsRobin-action.php 'buildSoTable' pour résoudre une poule ou un
 * niveau : un rang distinct par participant (les égalités sont départagées au hasard, comme pour
 * "Initialiser les phases" dans FillPhase).
 */
function FP_RR_BuildResolveRequest($event, $team, $level, $group, $tourId) {
    $tourId = intval($tourId);
    $team   = intval($team) ? 1 : 0;
    $level  = intval($level);
    $group  = intval($group);
    $ev     = StrSafe_DB($event);

    if ($group) {
        $rankCol = 'RrPartGroupRank';
        $where   = "RrPartLevel={$level} AND RrPartGroup={$group}";
    } else {
        $rankCol = 'RrPartLevelRank';
        $where   = "RrPartLevel={$level}";
    }
    $rs = safe_r_sql("SELECT RrPartParticipant AS P, RrPartSubTeam AS S, {$rankCol} AS Rk FROM RoundRobinParticipants
        WHERE RrPartTournament={$tourId} AND RrPartTeam={$team} AND RrPartEvent={$ev} AND {$where} AND RrPartParticipant>0");
    $rows = array();
    while ($r = safe_fetch($rs)) {
        $rows[] = array('key' => intval($r->P) . '-' . intval($r->S), 'rk' => intval($r->Rk), 'rand' => mt_rand());
    }
    usort($rows, function ($a, $b) {
        if ($a['rk'] != $b['rk']) return ($a['rk'] ?: PHP_INT_MAX) <=> ($b['rk'] ?: PHP_INT_MAX);
        return $a['rand'] <=> $b['rand'];
    });
    $R = array();
    foreach ($rows as $i => $row) $R[$row['key']] = $i + 1;
    return $R;
}

/**
 * Remet à zéro le round robin d'un tournoi (ou d'un seul événement) : scores, classements, résolutions
 * de poules/niveaux, tableau final. Le niveau 1 des événements issus de la qualification est ré-alimenté
 * (équivalent à "résoudre le niveau 0" de AbsRobin) ; ceux alimentés par un autre événement (ex. play-off /
 * play-down de la D1 2026) sont vidés et se réalimenteront à la résolution de leur événement source.
 */
function FP_RR_Reset($tourId, $onlyEvent = null) {
    $tourId = intval($tourId);
    checkFullACL(AclRobin, '', AclReadWrite);

    $evFilter  = $onlyEvent !== null ? " AND RrMatchEvent=" . StrSafe_DB($onlyEvent) : '';
    $partFilter = $onlyEvent !== null ? " AND RrPartEvent=" . StrSafe_DB($onlyEvent) : '';
    $grFilter  = $onlyEvent !== null ? " AND RrGrEvent=" . StrSafe_DB($onlyEvent) : '';
    $levFilter = $onlyEvent !== null ? " AND RrLevEvent=" . StrSafe_DB($onlyEvent) : '';

    safe_w_sql("UPDATE RoundRobinParticipants SET RrPartGroupRank=0, RrPartGroupRankBefSO=0, RrPartLevelRank=0, RrPartLevelRankBefSO=0,
            RrPartPoints=0, RrPartTieBreaker=0, RrPartTieBreaker2=0, RrPartParticipant=0, RrPartSubTeam=0,
            RrPartGroupTieBreak='', RrPartGroupTbClosest=0, RrPartGroupTbDecoded='', RrPartLevelTieBreak='', RrPartLevelTbClosest=0, RrPartLevelTbDecoded='',
            RrPartIrmType=0, RrPartGroupTiesForSO=0, RrPartGroupTiesForCT=0, RrPartDateTime=now(), RrPartLevelTiesForSO=0, RrPartLevelTiesForCT=0
        WHERE RrPartTournament={$tourId}{$partFilter}");
    safe_w_sql("UPDATE RoundRobinMatches SET RrMatchAthlete=0, RrMatchSubTeam=0, RrMatchRank=0, RrMatchScore=0, RrMatchSetScore=0, RrMatchSetPoints='', RrMatchSetPointsByEnd='',
            RrMatchWinnerSet=0, RrMatchTie=0, RrMatchArrowstring='', RrMatchTiebreak='', RrMatchTbClosest=0, RrMatchTbDecoded='', RrMatchArrowPosition='', RrMatchTiePosition='', RrMatchWinLose=0,
            RrMatchFinalRank=0, RrMatchDateTime=0, RrMatchSyncro=0, RrMatchLive=0, RrMatchStatus=0, RrMatchShootFirst=0, RrMatchVxF=0, RrMatchConfirmed=0, RrMatchNotes='',
            RrMatchRecordBitmap=0, RrMatchIrmType=0, RrMatchCoach=0, RrMatchRoundPoints=0, RrMatchTieBreaker=0, RrMatchTieBreaker2=0
        WHERE RrMatchTournament={$tourId}{$evFilter}");
    safe_w_sql("UPDATE RoundRobinGroup SET RrGrSoSolved=0 WHERE RrGrTournament={$tourId}{$grFilter}");
    safe_w_sql("UPDATE RoundRobinLevel SET RrLevSoSolved=0 WHERE RrLevTournament={$tourId}{$levFilter}");

    // ré-alimente le niveau 1 depuis le classement de qualification (mêmes jointures que AbsRobin 'buildSoTable' niveau 0)
    $seedFilter = $onlyEvent !== null ? " AND RrPartEvent=" . StrSafe_DB($onlyEvent) : '';
    safe_w_sql("UPDATE RoundRobinParticipants
        INNER JOIN Teams ON TeTournament=RrPartTournament AND TeEvent=RrPartEvent AND TeRank=RrPartSourceRank AND TeFinEvent=1
        INNER JOIN RoundRobinGrids ON RrGridTournament=RrPartTournament AND RrGridEvent=RrPartEvent AND RrGridTeam=RrPartTeam AND RrGridLevel=RrPartLevel AND RrGridGroup=RrPartGroup AND RrGridItem=RrPartDestItem
        INNER JOIN RoundRobinMatches ON RrMatchTournament=RrGridTournament AND RrMatchTeam=RrGridTeam AND RrMatchEvent=RrGridEvent AND RrMatchLevel=RrGridLevel AND RrMatchGroup=RrGridGroup AND RrMatchRound=RrGridRound AND RrMatchMatchNo=RrGridMatchno
        SET RrPartParticipant=TeCoId, RrMatchAthlete=TeCoId, RrPartSubTeam=TeSubTeam, RrMatchSubTeam=TeSubTeam
        WHERE RrPartSourceLevel=0 AND RrPartLevel=1 AND RrPartTournament={$tourId} AND RrPartTeam=1{$seedFilter}");
    safe_w_sql("UPDATE RoundRobinParticipants
        INNER JOIN Individuals ON IndTournament=RrPartTournament AND IndEvent=RrPartEvent AND IndRank=RrPartSourceRank
        INNER JOIN RoundRobinGrids ON RrGridTournament=RrPartTournament AND RrGridEvent=RrPartEvent AND RrGridTeam=RrPartTeam AND RrGridLevel=RrPartLevel AND RrGridGroup=RrPartGroup AND RrGridItem=RrPartDestItem
        INNER JOIN RoundRobinMatches ON RrMatchTournament=RrGridTournament AND RrMatchTeam=RrGridTeam AND RrMatchEvent=RrGridEvent AND RrMatchLevel=RrGridLevel AND RrMatchGroup=RrGridGroup AND RrMatchRound=RrGridRound AND RrMatchMatchNo=RrGridMatchno
        SET RrPartParticipant=IndId, RrMatchAthlete=IndId
        WHERE RrPartSourceLevel=0 AND RrPartLevel=1 AND RrPartTournament={$tourId} AND RrPartTeam=0{$seedFilter}");

    // byes du niveau 1 (nombre impair de participants)
    $rq = safe_r_sql("SELECT r1.RrMatchEvent AS E, r1.RrMatchTeam AS T, r1.RrMatchGroup AS G, r1.RrMatchRound AS R, r1.RrMatchMatchNo AS M1, r1.RrMatchAthlete AS A1, r2.RrMatchMatchNo AS M2, r2.RrMatchAthlete AS A2
        FROM RoundRobinMatches r1
        INNER JOIN RoundRobinMatches r2 ON r2.RrMatchTournament=r1.RrMatchTournament AND r2.RrMatchTeam=r1.RrMatchTeam AND r2.RrMatchEvent=r1.RrMatchEvent AND r2.RrMatchLevel=r1.RrMatchLevel AND r2.RrMatchGroup=r1.RrMatchGroup AND r2.RrMatchRound=r1.RrMatchRound AND r2.RrMatchMatchNo=r1.RrMatchMatchNo+1
        WHERE r1.RrMatchMatchNo%2=0 AND r1.RrMatchLevel=1 AND r1.RrMatchTournament={$tourId} AND (r1.RrMatchAthlete=0 XOR r2.RrMatchAthlete=0)" .
        ($onlyEvent !== null ? " AND r1.RrMatchEvent=" . StrSafe_DB($onlyEvent) : ''));
    while ($b = safe_fetch($rq)) {
        $winner = $b->A1 ? $b->M1 : $b->M2;
        safe_w_sql("UPDATE RoundRobinMatches SET RrMatchTie=2, RrMatchWinLose=1
            WHERE RrMatchTournament={$tourId} AND RrMatchTeam={$b->T} AND RrMatchLevel=1 AND RrMatchGroup={$b->G} AND RrMatchRound={$b->R} AND RrMatchMatchNo={$winner} AND RrMatchEvent=" . StrSafe_DB($b->E));
    }

    // classements finaux d'équipe/individuel posés par le RR, et drapeaux d'événement
    $evSql = $onlyEvent !== null ? " AND TeEvent=" . StrSafe_DB($onlyEvent) : '';
    safe_w_sql("UPDATE Teams INNER JOIN RoundRobinLevel ON RrLevTournament=TeTournament AND RrLevEvent=TeEvent AND RrLevTeam=1
        SET TeRankFinal=0, TeTimestampFinal=now() WHERE TeTournament={$tourId}{$evSql}");
    $evSql = $onlyEvent !== null ? " AND IndEvent=" . StrSafe_DB($onlyEvent) : '';
    safe_w_sql("UPDATE Individuals INNER JOIN RoundRobinLevel ON RrLevTournament=IndTournament AND RrLevEvent=IndEvent AND RrLevTeam=0
        SET IndRankFinal=0, IndTimestampFinal=now() WHERE IndTournament={$tourId}{$evSql}");

    // un événement dont le niveau 1 n'est pas alimenté par la qualif attend son événement source
    safe_w_sql("UPDATE Events SET EvShootOff=0,
            EvE1ShootOff=IF(EXISTS (SELECT 1 FROM RoundRobinParticipants WHERE RrPartTournament=EvTournament AND RrPartEvent=EvCode AND RrPartTeam=EvTeamEvent AND RrPartLevel=1 AND RrPartParticipant>0), 1, 0)
        WHERE EvTournament={$tourId} AND EvElimType=5" . ($onlyEvent !== null ? " AND EvCode=" . StrSafe_DB($onlyEvent) : ''));

    // tableau final (niveau 0) : grille vidée puis recréée vide
    $evs = array();
    $rs = safe_r_sql("SELECT EvCode, EvTeamEvent FROM Events WHERE EvTournament={$tourId} AND EvElimType=5 AND EvFinalFirstPhase>0" .
        ($onlyEvent !== null ? " AND EvCode=" . StrSafe_DB($onlyEvent) : ''));
    while ($r = safe_fetch($rs)) $evs[] = array($r->EvCode, intval($r->EvTeamEvent));
    foreach ($evs as $e) {
        FP_ResetFinalEvent($e[0], $e[1], $tourId);
    }

    set_qual_session_flags();
    return array('ok' => true);
}
