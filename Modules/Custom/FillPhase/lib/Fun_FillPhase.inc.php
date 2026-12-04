<?php
/**
 * FillPhase — logique de simulation (remplissage auto des scores de qualification
 * et avancement auto des matchs de finales), pour tester un tournoi rapidement.
 *
 * Toute l'écriture en base réutilise les chemins existants du cœur d'iAnseo :
 *  - Qualifications : même requête/UPDATE que Api/ISK-NG/Lib.php::DoImportData() (case 'Q'),
 *    puis CalculateRanks() (même fichier) pour tous les recalculs de classement.
 *  - Finales : Final/Fun_MatchTotal.inc.php::UpdateArrowString() (qui appelle EvaluateMatch())
 *    puis Final/Fun_ChangePhase.inc.php::move2NextPhase()/move2NextPhaseTeam().
 */

require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/ArrTargets.inc.php');
require_once('Common/Lib/Fun_Phases.inc.php');
require_once('Common/Lib/Obj_RankFactory.php');
require_once('Qualification/Fun_Qualification.local.inc.php');
require_once('Api/ISK-NG/Lib.php');
require_once('Final/Fun_MatchTotal.inc.php');
require_once('Final/Fun_ChangePhase.inc.php');

// ═══════════════════════════════════════════════════════════════════════════
// QUALIFICATIONS
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Statut de chaque départ de qualification (nb archers / nb remplis / nb validés), détaillé
 * série par série (une série = une distance) pour permettre un remplissage fin. "Rempli" = un
 * score existe (QuD{n}ArrowString non vide) ; "validé" = feuille de marque confirmée
 * (QuConfirm), comme après un scan sur Modules/Barcodes/GetScoreBarCode.php — deux statuts
 * distincts, remplir n'implique plus valider.
 */
function FP_GetQualSessionsStatus($tourId) {
    $tourId = intval($tourId);
    $out = array();

    foreach (GetSessions('Q', false, null, $tourId) as $ses) {
        $sesOrder = intval($ses->SesOrder);
        $dists    = getArrowEnds($sesOrder, 0, $tourId);
        if (!count($dists)) continue;

        $mask = 0;
        $filledCond = array();
        foreach (array_keys($dists) as $d) {
            $d = intval($d);
            $mask |= (1 << $d);
            $filledCond[] = "QuD{$d}ArrowString!=''";
        }
        $filledCond = implode(' AND ', $filledCond);

        $rs = safe_r_sql("SELECT COUNT(*) AS Nb,
                SUM(IF((QuConfirm & {$mask})={$mask}, 1, 0)) AS NbConfirmed,
                SUM(IF({$filledCond}, 1, 0)) AS NbFilled
            FROM Entries
            INNER JOIN Qualifications ON QuId=EnId
            WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1 AND QuSession={$sesOrder}");
        $r = safe_fetch($rs);
        $total = intval($r->Nb ?? 0);

        $perDist = array();
        foreach (array_keys($dists) as $dist) {
            $dist = intval($dist);
            $bit  = 1 << $dist;
            $rsD = safe_r_sql("SELECT
                    SUM(IF((QuConfirm & {$bit})={$bit}, 1, 0)) AS NbConfirmed,
                    SUM(IF(QuD{$dist}ArrowString!='', 1, 0)) AS NbFilled
                FROM Entries
                INNER JOIN Qualifications ON QuId=EnId
                WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1 AND QuSession={$sesOrder}");
            $rD = safe_fetch($rsD);

            $perDist[] = array(
                'dist'      => $dist,
                'total'     => $total,
                'filled'    => intval($rD->NbFilled ?? 0),
                'confirmed' => intval($rD->NbConfirmed ?? 0),
            );
        }

        $out[] = array(
            'session'   => $sesOrder,
            'label'     => $ses->Descr,
            'total'     => $total,
            'filled'    => intval($r->NbFilled ?? 0),
            'confirmed' => intval($r->NbConfirmed ?? 0),
            'distances' => $perDist,
        );
    }

    return $out;
}

/**
 * Remplit toutes les séries (distances) non remplies d'un départ de qualification.
 * Idempotent (ne touche pas ce qui a déjà un score). Ne valide pas les feuilles — voir
 * FP_ValidateQualSession().
 */
function FP_FillQualSession($session, $tourId) {
    $session = intval($session);
    $tourId  = intval($tourId);

    $dists  = getArrowEnds($session, 0, $tourId);
    $filled = 0;

    foreach (array_keys($dists) as $dist) {
        $res = FP_FillQualDistance($session, intval($dist), $tourId);
        if (!empty($res['error'])) return $res;
        $filled += $res['filled'];
    }

    return array('filled' => $filled);
}

/**
 * Remplit une seule série (distance) non remplie d'un départ de qualification avec des
 * flèches valides tirées au sort, puis recalcule les classements. Idempotent (ne touche pas
 * les feuilles qui ont déjà un score). Ne valide pas les feuilles de marque — l'utilisateur
 * les valide lui-même (écran standard ou bouton "Valider" de ce module), comme dans le vrai
 * flux de travail (saisie des scores, puis validation séparée par scan de code-barres).
 */
function FP_FillQualDistance($session, $dist, $tourId) {
    $session = intval($session);
    $dist    = intval($dist);
    $tourId  = intval($tourId);

    checkFullACL(AclQualification, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_QUAL)) {
        return array('error' => 'La qualification est verrouillée pour ce tournoi.');
    }

    $dists = getArrowEnds($session, $dist, $tourId);
    if (!isset($dists[$dist])) {
        return array('error' => 'Série introuvable pour ce départ.');
    }
    $endsArrows = intval($dists[$dist]['ends']) * intval($dists[$dist]['arrows']);
    if ($endsArrows <= 0) {
        return array('filled' => 0);
    }

    $sql = "SELECT EnId, TfT{$dist} AS TargetId,
            IF(TfGoldsChars{$dist}='',IF(TfGoldsChars='',ToGoldsChars,TfGoldsChars),TfGoldsChars{$dist}) AS GoldsChars,
            IF(TfXNineChars{$dist}='',IF(TfXNineChars='',ToXNineChars,TfXNineChars),TfXNineChars{$dist}) AS XNineChars,
            EnIndClEvent, EnIndFEvent, EnTeamClEvent, (EnTeamFEvent+EnTeamMixEvent) AS EnTeamFinals,
            (ToElabTeam!=127) AS MakeTeamsFlag
        FROM Entries
        INNER JOIN Qualifications ON QuId=EnId
        INNER JOIN Tournament ON ToId=EnTournament
        LEFT JOIN TargetFaces ON TfId=EnTargetFace AND TfTournament=EnTournament
        WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1
          AND QuSession={$session} AND QuD{$dist}ArrowString=''";
    $rs = safe_r_sql($sql);

    $toRank = array('RnkIndCat' => array(), 'RnkIndFin' => array(), 'RnkTeamCat' => array(), 'RnkTeamFin' => array());
    $filled = 0;

    while ($r = safe_fetch($rs)) {
        $scoringLetters = FP_GetScoringLetters(intval($r->TargetId));

        $arrow = '';
        for ($i = 0; $i < $endsArrows; $i++) {
            // ~5% de manqués pour varier les totaux, sinon une valeur de score valide
            $arrow .= (!count($scoringLetters) || mt_rand(1, 100) <= 5)
                ? 'A'
                : $scoringLetters[array_rand($scoringLetters)];
        }

        list($score, $gold, $xnine) = ValutaArrowStringGX($arrow, $r->GoldsChars, $r->XNineChars);
        $hits = strlen(str_replace(' ', '', $arrow));

        $upd = "UPDATE Qualifications SET
                QuD{$dist}Score={$score}, QuD{$dist}Gold={$gold}, QuD{$dist}Xnine={$xnine},
                QuD{$dist}ArrowString=" . StrSafe_DB($arrow) . ", QuD{$dist}Hits={$hits},
                QuScore=QuD1Score+QuD2Score+QuD3Score+QuD4Score+QuD5Score+QuD6Score+QuD7Score+QuD8Score,
                QuGold=QuD1Gold+QuD2Gold+QuD3Gold+QuD4Gold+QuD5Gold+QuD6Gold+QuD7Gold+QuD8Gold,
                QuXnine=QuD1Xnine+QuD2Xnine+QuD3Xnine+QuD4Xnine+QuD5Xnine+QuD6Xnine+QuD7Xnine+QuD8Xnine,
                QuHits=QuD1Hits+QuD2Hits+QuD3Hits+QuD4Hits+QuD5Hits+QuD6Hits+QuD7Hits+QuD8Hits,
                QuTimestamp=" . StrSafe_DB(date('Y-m-d H:i:s')) . "
            WHERE QuId={$r->EnId}";
        safe_w_sql($upd);

        if (safe_w_affected_rows()) {
            $filled++;
            if ($r->EnIndClEvent)                        $toRank['RnkIndCat'][]  = $r->EnId;
            if ($r->EnIndFEvent)                         $toRank['RnkIndFin'][]  = $r->EnId;
            if ($r->MakeTeamsFlag && $r->EnTeamClEvent)  $toRank['RnkTeamCat'][] = $r->EnId;
            if ($r->MakeTeamsFlag && $r->EnTeamFinals)   $toRank['RnkTeamFin'][] = $r->EnId;
        }
    }

    if ($filled) {
        CalculateRanks($toRank, $tourId, $dist);
    }

    return array('filled' => $filled);
}

/**
 * Valide ou dévalide toutes les séries déjà remplies d'un départ de qualification.
 */
function FP_SetQualSessionValidation($session, $tourId, $validate) {
    $session = intval($session);
    $tourId  = intval($tourId);

    $dists   = getArrowEnds($session, 0, $tourId);
    $changed = 0;

    foreach (array_keys($dists) as $dist) {
        $res = FP_SetQualDistValidation($session, intval($dist), $tourId, $validate);
        if (!empty($res['error'])) return $res;
        $changed += $res['changed'];
    }

    return array('changed' => $changed, 'validated' => (bool) $validate);
}

/**
 * Valide (confirme) ou dévalide une série d'un départ déjà remplie : même opération que
 * Modules/Barcodes/GetScoreBarCode.php::updateArcher() (ce que fait un scan de code-barres,
 * qui ne fait que poser le bit QuConfirm — jamais QuSigned, un drapeau distinct), appliquée
 * en une fois à toute la série plutôt qu'archer par archer. Idempotent : la validation ne
 * touche que les feuilles qui ont un score saisi et pas encore confirmées ; la dévalidation ne
 * touche que celles actuellement confirmées.
 */
function FP_SetQualDistValidation($session, $dist, $tourId, $validate) {
    $session  = intval($session);
    $dist     = intval($dist);
    $tourId   = intval($tourId);
    $validate = (bool) $validate;

    checkFullACL(AclQualification, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_QUAL)) {
        return array('error' => 'La qualification est verrouillée pour ce tournoi.');
    }

    $bit = 1 << $dist;
    if ($validate) {
        safe_w_sql("UPDATE Qualifications
                INNER JOIN Entries ON EnId=QuId
                SET QuConfirm = QuConfirm | {$bit}
                WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1
                  AND QuSession={$session} AND QuD{$dist}ArrowString!='' AND (QuConfirm & {$bit})=0");
    } else {
        safe_w_sql("UPDATE Qualifications
                INNER JOIN Entries ON EnId=QuId
                SET QuConfirm = QuConfirm & ~{$bit}
                WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1
                  AND QuSession={$session} AND (QuConfirm & {$bit})!=0");
    }

    return array('changed' => safe_w_affected_rows(), 'validated' => $validate);
}

/**
 * Réinitialise toutes les qualifications du tournoi (scores, confirmations, classements)
 * comme si aucune feuille n'avait encore été saisie.
 */
function FP_ResetQualifications($tourId) {
    $tourId = intval($tourId);

    checkFullACL(AclQualification, '', AclReadWrite);
    if (IsBlocked(BIT_BLOCK_QUAL)) {
        return array('error' => 'La qualification est verrouillée pour ce tournoi.');
    }

    $clear = '';
    for ($d = 1; $d <= 8; $d++) {
        $clear .= "QuD{$d}ArrowString='', QuD{$d}Score=0, QuD{$d}Gold=0, QuD{$d}Xnine=0, QuD{$d}Hits=0, ";
    }

    safe_w_sql("UPDATE Qualifications
            INNER JOIN Entries ON EnId=QuId
            SET {$clear}
                QuScore=0, QuGold=0, QuXnine=0, QuHits=0, QuConfirm=0, QuSigned=0
            WHERE EnTournament={$tourId}");

    $toRank = array('RnkIndCat' => array(), 'RnkIndFin' => array(), 'RnkTeamCat' => array(), 'RnkTeamFin' => array());
    $rs = safe_r_sql("SELECT EnId, EnIndClEvent, EnIndFEvent, EnTeamClEvent, (EnTeamFEvent+EnTeamMixEvent) AS EnTeamFinals,
            (ToElabTeam!=127) AS MakeTeamsFlag
        FROM Entries
        INNER JOIN Tournament ON ToId=EnTournament
        WHERE EnTournament={$tourId} AND EnAthlete=1 AND EnStatus<=1");
    while ($r = safe_fetch($rs)) {
        if ($r->EnIndClEvent)                       $toRank['RnkIndCat'][]  = $r->EnId;
        if ($r->EnIndFEvent)                        $toRank['RnkIndFin'][]  = $r->EnId;
        if ($r->MakeTeamsFlag && $r->EnTeamClEvent) $toRank['RnkTeamCat'][] = $r->EnId;
        if ($r->MakeTeamsFlag && $r->EnTeamFinals)  $toRank['RnkTeamFin'][] = $r->EnId;
    }
    if (count($toRank['RnkIndCat']) || count($toRank['RnkIndFin']) || count($toRank['RnkTeamCat']) || count($toRank['RnkTeamFin'])) {
        CalculateRanks($toRank, $tourId, 0);
    }

    return array('ok' => true);
}

/**
 * Réinitialise les finales d'une seule catégorie (ind. ou équipe) : remet TOUT le tableau à l'état
 * "jamais tiré" (tous les emplacements, tirage initial compris, redeviennent vides), pour pouvoir
 * relancer "Initialiser les duels" depuis zéro. Idempotent.
 */
function FP_ResetFinalEvent($event, $team, $tourId) {
    $eventSql = StrSafe_DB($event);
    $team     = intval($team) ? 1 : 0;
    $tourId   = intval($tourId);

    checkFullACL($team ? AclTeams : AclIndividuals, '', AclReadWrite);
    if (IsBlocked($team ? BIT_BLOCK_TEAM : BIT_BLOCK_IND)) {
        return array('error' => 'Les finales sont verrouillées pour ce tournoi.');
    }

    $table      = $team ? 'TeamFinals' : 'Finals';
    $px         = $team ? 'Tf' : 'Fin';
    $athleteCol = $team ? 'TfTeam' : 'FinAthlete';

    safe_w_sql("UPDATE {$table}
            INNER JOIN Events ON EvCode={$px}Event AND EvTournament={$px}Tournament AND EvTeamEvent={$team}
            SET {$athleteCol}=0" . ($team ? '' : ", {$px}Coach=0") . ",
                {$px}ArrowString='', {$px}Tiebreak='', {$px}Score=0, {$px}SetScore=0,
                {$px}SetPoints='', {$px}SetPointsByEnd='', {$px}WinnerSet=0,
                {$px}Tie=0, {$px}TbClosest=0, {$px}TbDecoded='', {$px}WinLose=0,
                {$px}Status=0, {$px}Confirmed=0, {$px}Golds=0, {$px}XNines=0
        WHERE {$px}Tournament={$tourId} AND {$px}Event=" . $eventSql . " AND EvFinalFirstPhase!=0");

    // AbsIndividual.php/AbsTeam.php posent EvShootOff=1 une fois les ex-aequo "Initialiser les
    // duels" validés (c'est ce qui affiche le point vert sur cet écran) ; comme on efface tout,
    // on remet ce drapeau à 0 pour que l'écran redemande une validation.
    safe_w_sql("UPDATE Events SET EvShootOff=0
        WHERE EvTournament={$tourId} AND EvTeamEvent={$team} AND EvCode=" . $eventSql);

    return array('ok' => true);
}

/**
 * Réinitialise les finales (ind. ou équipe), toutes catégories confondues : délègue à
 * FP_ResetFinalEvent() pour chaque catégorie, comme FP_FillQualSession() délègue par série.
 */
function FP_ResetFinals($tourId, $team) {
    $tourId = intval($tourId);
    $team   = intval($team) ? 1 : 0;

    $table = $team ? 'TeamFinals' : 'Finals';
    $px    = $team ? 'Tf' : 'Fin';

    $rs = safe_r_sql("SELECT DISTINCT {$px}Event AS EvCode
        FROM {$table}
        INNER JOIN Events ON EvCode={$px}Event AND EvTournament={$px}Tournament AND EvTeamEvent={$team}
        WHERE {$px}Tournament={$tourId} AND EvFinalFirstPhase!=0");
    $events = array();
    while ($r = safe_fetch($rs)) $events[] = $r->EvCode;

    foreach ($events as $ev) {
        $res = FP_ResetFinalEvent($ev, $team, $tourId);
        if (!empty($res['error'])) return $res;
    }

    return array('ok' => true);
}

/**
 * Réinitialise toutes les finales (ind. + équipe), sans toucher aux qualifications.
 */
function FP_ResetAllFinals($tourId) {
    $tourId = intval($tourId);

    $res = FP_ResetFinals($tourId, 0);
    if (!empty($res['error'])) return $res;

    $res = FP_ResetFinals($tourId, 1);
    if (!empty($res['error'])) return $res;

    return array('ok' => true);
}

/**
 * Prépare les tableaux R[]/bSO[] nécessaires pour initialiser automatiquement les tableaux de
 * finales d'une catégorie (ind. ou équipe) — l'étape "Initialiser les duels" de
 * Final/Individual/AbsIndividual.php / Final/Team/AbsTeam.php, à faire une fois les
 * qualifications terminées. Réutilise la même lecture de classement (Obj_RankFactory 'Abs'/
 * 'AbsTeam') et la même logique de répartition que ces écrans, mais résout elle-même les
 * égalités simples par tirage au sort (équivalent du bouton "Tirage au sort automatique" /
 * assignAutoCT() de ces pages, même algorithme de Fisher-Yates). Les catégories qui ont un vrai
 * tir de barrage en attente (flèches à saisir manuellement, so!=0) ne sont PAS auto-résolues :
 * on les signale en "skipped" pour que l'utilisateur les traite lui-même sur l'écran standard.
 * Retourne ['R' => [event => [id => rang]], 'bSO' => [event => [id => rang]], 'ready' => [...],
 * 'skipped' => [['event'=>, 'reason'=>], ...]].
 */
function FP_BuildFinalInitRequest($team, $tourId) {
    $team   = intval($team) ? 1 : 0;
    $tourId = intval($tourId);

    $result = array('R' => array(), 'bSO' => array(), 'ready' => array(), 'skipped' => array());

    $events = array();
    $rs = safe_r_sql("SELECT EvCode FROM Events
        WHERE EvTournament={$tourId} AND EvTeamEvent={$team} AND EvFinalFirstPhase!=0 AND EvShootOff=0 AND EvCodeParent=''");
    while ($r = safe_fetch($rs)) $events[] = $r->EvCode;
    if (!count($events)) return $result;

    $rank = Obj_RankFactory::create($team ? 'AbsTeam' : 'Abs', $team
        ? array('events' => $events, 'tournament' => $tourId, 'components' => false)
        : array('events' => $events, 'tournament' => $tourId, 'dist' => 0));
    $rank->read();
    $data = $rank->getData();

    foreach ($data['sections'] as $evCode => $section) {
        $firstQualified = intval($section['meta']['firstQualified']);
        $qualifiedNo    = intval($section['meta']['qualifiedNo']);

        $R          = array();
        $bSO        = array();
        $tieGroups  = array();
        $needsManual = false;

        foreach ($section['items'] as $item) {
            $rankBeforeSO = intval($item['rankBeforeSO']);
            $ct           = intval($item['ct']);
            if ($rankBeforeSO == 0) continue;
            if (($rankBeforeSO + $ct) < $firstQualified) continue;
            if (intval($item['rank']) > ($qualifiedNo + $firstQualified - 1) && intval($item['so']) == 0) continue;

            $key = $team ? ($item['id'] . '_' . $item['subteam']) : $item['id'];

            if (intval($item['irm']) >= 10) {
                $bSO[$key] = $rankBeforeSO;
                continue;
            }

            $endRank = $rankBeforeSO + $ct - 1;
            if ($rankBeforeSO == $endRank) {
                $R[$key] = $rankBeforeSO;
            } elseif (intval($item['so']) != 0) {
                // vrai tir de barrage en attente (flèches à saisir) : on ne l'invente pas
                $needsManual = true;
            } else {
                $tieGroups[$rankBeforeSO . '|' . $ct][] = $key;
            }
        }

        if ($needsManual) {
            $result['skipped'][] = array(
                'event'  => $evCode,
                'reason' => 'Tir de barrage en attente (flèches à saisir manuellement sur l\'écran standard).',
            );
            continue;
        }

        foreach ($tieGroups as $rangeKey => $keys) {
            list($rankBeforeSO, $ct) = explode('|', $rangeKey);
            $positions = range(intval($rankBeforeSO), intval($rankBeforeSO) + intval($ct) - 1);
            shuffle($positions);
            foreach ($keys as $i => $key) {
                $R[$key] = $positions[$i];
            }
        }

        if (!count($R) && !count($bSO)) continue;

        $result['R'][$evCode] = $R;
        if (count($bSO)) $result['bSO'][$evCode] = $bSO;
        $result['ready'][] = $evCode;
    }

    return $result;
}

/**
 * Réinitialise tout le tournoi (qualifications + finales ind. et équipe) pour pouvoir
 * relancer la simulation depuis zéro.
 */
function FP_ResetTournament($tourId) {
    $tourId = intval($tourId);

    $res = FP_ResetQualifications($tourId);
    if (!empty($res['error'])) return $res;

    $res = FP_ResetAllFinals($tourId);
    if (!empty($res['error'])) return $res;

    return array('ok' => true);
}

/**
 * Lettres de score valides (hors marques de "doute" du blason 18) pour une cible,
 * sans la lettre de manqué ('A'), pour tirer au sort une flèche réaliste.
 */
function FP_GetScoringLetters($targetId) {
    if (!$targetId) return array();

    $letters = array_values(array_filter(
        GetGoodLettersFromTgtId($targetId),
        function ($l) { return preg_match('/^[A-Z0-9]$/', $l) === 1; }
    ));

    $scoring = array_values(array_diff($letters, array('A')));

    return count($scoring) ? $scoring : $letters;
}

// ═══════════════════════════════════════════════════════════════════════════
// FINALES
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Un "pair" d'athlètes (les 2 côtés d'un même match) n'a vraiment "rien de tiré" que si LES DEUX
 * côtés sont à 0. Si un seul côté est à 0, c'est un bye (adversaire absent, effectif inférieur au
 * nombre de places du tableau) : le match est valide et prêt à être traité (move2NextPhase() gère
 * le forfait automatiquement), pas "en attente de tirage".
 */
function FP_PairIsUndrawn($athletes) {
    foreach ($athletes as $a) {
        if (intval($a) !== 0) return false;
    }
    return true;
}

/**
 * true si AUCUN emplacement de la catégorie (toutes phases confondues) n'a d'athlète/équipe
 * assigné·e : le tableau n'a jamais été tiré du tout. Un tableau surdimensionné par rapport au
 * nombre de qualifiés laisse forcément des paires totalement vides (ni bye, ni match réel) même
 * une fois le tirage fait ; ces paires-là ne doivent pas être confondues avec "pas encore tiré".
 */
function FP_EventNeverDrawn($byPhase) {
    foreach ($byPhase as $pairs) {
        foreach ($pairs as $athletes) {
            if (!FP_PairIsUndrawn($athletes)) return false;
        }
    }
    return true;
}

/**
 * Statut de chaque catégorie (ind. et équipe) ayant des finales : phase en cours
 * et son statut (waiting = tirage/avancement pas encore fait, ongoing = des matchs
 * à décider, done = terminé).
 */
function FP_GetFinalEventsStatus($tourId) {
    $tourId = intval($tourId);
    $out = array();

    $tables = array(
        0 => array('Finals', 'Fin', 'FinAthlete'),
        1 => array('TeamFinals', 'Tf', 'TfTeam'),
    );

    foreach ($tables as $team => $cfg) {
        list($table, $px, $athleteCol) = $cfg;

        $sql = "SELECT DISTINCT {$px}Event AS EvCode, EvEventName, EvFinalFirstPhase
                FROM {$table}
                INNER JOIN Events ON EvCode={$px}Event AND EvTournament={$px}Tournament AND EvTeamEvent={$team}
                WHERE {$px}Tournament={$tourId} AND EvFinalFirstPhase!=0";
        $rs = safe_r_sql($sql);

        $events = array();
        while ($r = safe_fetch($rs)) {
            $events[$r->EvCode] = array('name' => $r->EvEventName, 'firstPhase' => intval($r->EvFinalFirstPhase));
        }

        foreach ($events as $ev => $data) {
            // un match est "terminé" dès qu'un des deux côtés a un vainqueur désigné (ou forfait/bye) ;
            // on réutilise IsMatchFinished() plutôt que de comparer WinLose/Tie nous-mêmes, car le côté
            // perdant garde WinLose=0/Tie=0, valeurs identiques à celles d'un match pas encore décidé.
            $rsM = safe_r_sql("SELECT GrPhase, {$px}MatchNo AS MatchNo, {$athleteCol} AS Athlete
                FROM {$table}
                INNER JOIN Grids ON GrMatchNo={$px}MatchNo
                WHERE {$px}Tournament={$tourId} AND {$px}Event=" . StrSafe_DB($ev) . "
                ORDER BY GrPhase DESC, {$px}MatchNo");
            $byPhase = array();
            while ($m = safe_fetch($rsM)) {
                $pairNo = intval($m->MatchNo / 2) * 2;
                $byPhase[intval($m->GrPhase)][$pairNo][] = intval($m->Athlete);
            }

            $currentPhase = null;
            $status       = 'done';

            if (FP_EventNeverDrawn($byPhase)) {
                $currentPhase = $data['firstPhase'];
                $status       = 'waiting';
            } else {
                // le tableau a été tiré (au moins un emplacement rempli quelque part) : on cherche
                // la première phase qui a encore un match réel ou un bye pas encore résolu, en
                // ignorant les paires totalement vides (hors gabarit, ni bye ni match possible).
                foreach ($byPhase as $phase => $pairs) {
                    $hasUndecided = false;
                    foreach ($pairs as $pairNo => $athletes) {
                        if (FP_PairIsUndrawn($athletes)) continue;
                        if (!IsMatchFinished($pairNo, $ev, $team, $tourId)) { $hasUndecided = true; break; }
                    }
                    if ($hasUndecided) { $currentPhase = $phase; $status = 'ongoing'; break; }
                }
            }

            $out[] = array(
                'event'     => $ev,
                'name'      => $data['name'],
                'team'      => $team,
                'phase'     => $currentPhase,
                'phaseName' => $currentPhase !== null ? get_text(namePhase($data['firstPhase'], $currentPhase) . '_Phase') : null,
                'status'    => $status,
            );
        }
    }

    return $out;
}

/**
 * Remplit avec des scores décisifs (pas d'égalité) tous les matchs "en cours" de la
 * phase courante d'une catégorie, puis fait avancer les vainqueurs au tour suivant.
 */
function FP_FillFinalRound($event, $team, $tourId) {
    $eventSql = StrSafe_DB($event);
    $team     = intval($team) ? 1 : 0;
    $tourId   = intval($tourId);

    checkFullACL($team ? AclTeams : AclIndividuals, '', AclReadWrite);
    if (IsBlocked($team ? BIT_BLOCK_TEAM : BIT_BLOCK_IND)) {
        return array('error' => 'Les finales sont verrouillées pour ce tournoi.');
    }

    $table      = $team ? 'TeamFinals' : 'Finals';
    $px         = $team ? 'Tf' : 'Fin';
    $athleteCol = $team ? 'TfTeam' : 'FinAthlete';

    $rsPhase = safe_r_sql("SELECT GrPhase, {$px}MatchNo AS MatchNo, {$athleteCol} AS Athlete
        FROM {$table}
        INNER JOIN Grids ON GrMatchNo={$px}MatchNo
        WHERE {$px}Tournament={$tourId} AND {$px}Event=" . $eventSql . "
        ORDER BY GrPhase DESC, {$px}MatchNo");

    $byPhase = array();
    while ($r = safe_fetch($rsPhase)) {
        $pairNo = intval($r->MatchNo / 2) * 2;
        $byPhase[intval($r->GrPhase)][$pairNo][] = intval($r->Athlete);
    }

    if (FP_EventNeverDrawn($byPhase)) {
        return array('status' => 'waiting', 'filled' => 0);
    }

    // le tableau a été tiré : on cherche la première phase qui a encore un match réel ou un bye
    // pas encore résolu, en ignorant les paires totalement vides (hors gabarit). On réutilise
    // IsMatchFinished() plutôt que de comparer WinLose/Tie nous-mêmes, car le côté perdant garde
    // WinLose=0/Tie=0, valeurs identiques à celles d'un match pas encore décidé.
    $currentPhase = null;
    foreach ($byPhase as $phase => $pairs) {
        $hasUndecided = false;
        foreach ($pairs as $pairNo => $athletes) {
            if (FP_PairIsUndrawn($athletes)) continue;
            if (!IsMatchFinished($pairNo, $event, $team, $tourId)) { $hasUndecided = true; break; }
        }
        if ($hasUndecided) { $currentPhase = $phase; break; }
    }

    if ($currentPhase === null) {
        return array('status' => 'done', 'filled' => 0);
    }

    $obj       = getEventArrowsParams($event, $currentPhase, $team, $tourId);
    $maxArrows = intval($obj->ends) * intval($obj->arrows);
    if ($maxArrows <= 0) {
        return array('error' => 'Format de match introuvable pour cette phase.');
    }

    $rsEv    = safe_r_sql("SELECT EvFinalTargetType FROM Events WHERE EvCode=" . $eventSql . " AND EvTeamEvent={$team} AND EvTournament={$tourId}");
    $evRow   = safe_fetch($rsEv);
    $letters = FP_GetScoringLetters(intval($evRow->EvFinalTargetType ?? 0));
    if (!count($letters)) $letters = array('9');

    $filled = 0;
    foreach ($byPhase[$currentPhase] as $pairNo => $athletes) {
        if (FP_PairIsUndrawn($athletes)) continue;
        if (IsMatchFinished($pairNo, $event, $team, $tourId)) continue;

        if (in_array(0, $athletes, true)) {
            // bye (un seul côté présent) : move2NextPhase()/move2NextPhaseTeam() ne résout les
            // forfaits automatiquement qu'à la toute première phase du tableau (sa condition
            // interne "FollowBye" l'exige) — un bye apparaissant plus loin (ex. un·e demi-
            // finaliste absent·e qui laisse une case vide en petite finale) resterait sinon
            // bloqué indéfiniment. On applique nous-mêmes la même convention que le cœur
            // (Tie=2/WinLose=1 côté présent, Tie=0/WinLose=0 côté vide).
            $presentSide = ($athletes[0] !== 0) ? $pairNo : $pairNo + 1;
            $absentSide  = ($presentSide == $pairNo) ? $pairNo + 1 : $pairNo;
            $now = StrSafe_DB(date('Y-m-d H:i:s'));
            safe_w_sql("UPDATE {$table} SET {$px}Tie=0, {$px}WinLose=0, {$px}DateTime={$now}
                WHERE {$px}Tournament={$tourId} AND {$px}Event=" . $eventSql . " AND {$px}MatchNo={$absentSide}");
            safe_w_sql("UPDATE {$table} SET {$px}Tie=2, {$px}WinLose=1, {$px}DateTime={$now}
                WHERE {$px}Tournament={$tourId} AND {$px}Event=" . $eventSql . " AND {$px}MatchNo={$presentSide}");
            $filled++;
            continue;
        }

        $m1 = $pairNo;
        $m2 = $pairNo + 1;
        $changes = false;

        if (intval($obj->EvMatchMode) == 1) {
            // mode "set" : simulation volée par volée (voir FP_GenerateSetMatchArrows), avec
            // tir de barrage si égalité réglementaire.
            list($arrow1, $arrow2, $tb1, $tb2) = FP_GenerateSetMatchArrows($letters, $obj);
            UpdateArrowString($m1, $event, $team, $arrow1, 1, $maxArrows, $tourId, 0, $changes);
            UpdateArrowString($m2, $event, $team, $arrow2, 1, $maxArrows, $tourId, 0, $changes);
            if ($tb1 !== null) {
                $so = max(1, intval($obj->so));
                UpdateArrowString($m1, $event, $team, $tb1, $maxArrows + 1, $maxArrows + $so, $tourId, 0, $changes);
                UpdateArrowString($m2, $event, $team, $tb2, $maxArrows + 1, $maxArrows + $so, $tourId, 0, $changes);
            }
        } else {
            list($arrow1, $arrow2) = FP_GenerateDecisiveArrows($letters, $obj, $maxArrows);
            UpdateArrowString($m1, $event, $team, $arrow1, 1, $maxArrows, $tourId, 0, $changes);
            UpdateArrowString($m2, $event, $team, $arrow2, 1, $maxArrows, $tourId, 0, $changes);
        }
        $filled++;
    }

    if ($team) {
        move2NextPhaseTeam($currentPhase, $event, null, $tourId);
    } else {
        move2NextPhase($currentPhase, $event, null, $tourId);
    }

    return array('status' => 'ongoing', 'filled' => $filled, 'phase' => $currentPhase, 'phaseName' => get_text($currentPhase . '_Phase'));
}

/**
 * Simule un match en mode "set" (EvMatchMode=1) volée par volée : chaque volée tire au sort
 * un vainqueur (2 points de set), une égalité (1 point chacun), ou l'autre vainqueur, et la
 * simulation s'arrête dès qu'un camp atteint $obj->winAt (volées restantes non tirées, comme
 * dans un vrai match). Comme chaque volée distribue exactement 2 points, ne pas atteindre
 * winAt au bout de $obj->ends volées signifie forcément une égalité N-N (ex. 5-5 pour winAt=6
 * sur 5 volées) : on génère alors un tir de barrage décisif (flèche(s) différentes de chaque
 * côté, jamais à égalité) plutôt que de laisser le match non départagé.
 * Retourne [arrowString1, arrowString2, tieBreak1 ou null, tieBreak2 ou null].
 */
function FP_GenerateSetMatchArrows($letters, $obj) {
    global $LetterPoint;

    $sorted = $letters;
    usort($sorted, function ($a, $b) use ($LetterPoint) {
        return $LetterPoint[$b]['N'] <=> $LetterPoint[$a]['N'];
    });
    $n = count($sorted);
    $high = $sorted[0];
    $low  = $sorted[$n - 1];
    $mid  = $sorted[intdiv($n, 2)];
    if ($high === $low) {
        // une seule valeur de score possible : on force le manqué côté perdant
        $low = 'A';
        $mid = $high;
    }

    $ends         = max(1, intval($obj->ends));
    $arrowsPerEnd = max(1, intval($obj->arrows));
    $winAt        = intval($obj->winAt) ?: 6;
    $so           = max(1, intval($obj->so));

    $arrow1 = '';
    $arrow2 = '';
    $pts1   = 0;
    $pts2   = 0;
    for ($e = 0; $e < $ends; $e++) {
        if ($pts1 >= $winAt || $pts2 >= $winAt) break;

        $roll = mt_rand(1, 100);
        if ($roll <= 45) {
            $arrow1 .= str_repeat($high, $arrowsPerEnd);
            $arrow2 .= str_repeat($low, $arrowsPerEnd);
            $pts1 += 2;
        } elseif ($roll <= 90) {
            $arrow1 .= str_repeat($low, $arrowsPerEnd);
            $arrow2 .= str_repeat($high, $arrowsPerEnd);
            $pts2 += 2;
        } else {
            $arrow1 .= str_repeat($mid, $arrowsPerEnd);
            $arrow2 .= str_repeat($mid, $arrowsPerEnd);
            $pts1++;
            $pts2++;
        }
    }

    $tb1 = null;
    $tb2 = null;
    if ($pts1 < $winAt && $pts2 < $winAt) {
        // égalité réglementaire (forcément pts1==pts2==$ends) : tir de barrage
        if (mt_rand(0, 1)) {
            $tb1 = str_repeat($high, $so);
            $tb2 = str_repeat($low, $so);
        } else {
            $tb1 = str_repeat($low, $so);
            $tb2 = str_repeat($high, $so);
        }
    }

    return array($arrow1, $arrow2, $tb1, $tb2);
}

/**
 * Construit deux ArrowString complets garantissant un résultat décisif (pas d'égalité), pour
 * le mode score cumulé (EvMatchMode=0) : tirage dans la moitié haute/basse des valeurs, avec
 * garde-fou qui retombe sur un écart max/min si jamais le tirage aléatoire ne départage pas
 * les scores. Le mode "set" est géré séparément par FP_GenerateSetMatchArrows().
 */
function FP_GenerateDecisiveArrows($letters, $obj, $maxArrows) {
    global $LetterPoint;

    $sorted = $letters;
    usort($sorted, function ($a, $b) use ($LetterPoint) {
        return $LetterPoint[$b]['N'] <=> $LetterPoint[$a]['N'];
    });
    $n = count($sorted);
    $high = $sorted[0];
    $low  = $sorted[$n - 1];
    if ($high === $low) {
        // une seule valeur de score possible : on force le manqué côté perdant
        $low = 'A';
    }

    $topPool    = array_slice($sorted, 0, max(1, intdiv($n, 2)));
    $bottomPool = array_slice($sorted, intdiv($n, 2));
    if (!count($bottomPool)) $bottomPool = array($low);

    $build = function ($pool) use ($maxArrows) {
        $s = '';
        for ($i = 0; $i < $maxArrows; $i++) $s .= $pool[array_rand($pool)];
        return $s;
    };

    $arrow1 = $build($topPool);
    $arrow2 = $build($bottomPool);

    if (ValutaArrowString($arrow1) <= ValutaArrowString($arrow2)) {
        $arrow1 = str_repeat($high, $maxArrows);
        $arrow2 = str_repeat($low, $maxArrows);
    }

    return array($arrow1, $arrow2);
}
