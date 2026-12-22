<?php
require_once(dirname(__FILE__, 3) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');

CheckTourSession(true);
checkFullACL(AclRoot, '', AclReadOnly);

require_once(__DIR__ . '/lib/Fun_FillPhase.inc.php');
require_once(__DIR__ . '/lib/Fun_FillPhase_RR.inc.php');

header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? '';
$tourId = intval($_SESSION['TourId']);

switch ($action) {

    // ------------------------------------------------------------------
    // status : retourne l'état des départs de qualification et des finales
    // ------------------------------------------------------------------
    case 'status':
        echo json_encode(array(
            'qual'  => FP_GetQualSessionsStatus($tourId),
            'final' => FP_GetFinalEventsStatus($tourId),
            'rr'    => FP_RR_GetStatus($tourId),
            'rrGrid' => FP_RR_GetGrid($tourId),
        ));
        break;

    // ------------------------------------------------------------------
    // fillQual : remplit un départ de qualification
    // ------------------------------------------------------------------
    case 'fillQual':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['session']) || !is_numeric($_REQUEST['session'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètre session manquant.'));
            break;
        }
        echo json_encode(FP_FillQualSession($_REQUEST['session'], $tourId));
        break;

    // ------------------------------------------------------------------
    // fillQualDist : remplit une seule série (distance) d'un départ
    // ------------------------------------------------------------------
    case 'fillQualDist':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['session']) || !is_numeric($_REQUEST['session'])
            || !isset($_REQUEST['dist']) || !is_numeric($_REQUEST['dist'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètres session/dist manquants.'));
            break;
        }
        echo json_encode(FP_FillQualDistance($_REQUEST['session'], $_REQUEST['dist'], $tourId));
        break;

    // ------------------------------------------------------------------
    // clearQual : supprime les scores (toutes séries) d'un départ déjà saisi, sans désaffecter
    // les archers de leur cible
    // ------------------------------------------------------------------
    case 'clearQual':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['session']) || !is_numeric($_REQUEST['session'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètre session manquant.'));
            break;
        }
        echo json_encode(FP_ClearQualSession($_REQUEST['session'], $tourId));
        break;

    // ------------------------------------------------------------------
    // clearQualDist : supprime les scores d'une seule série (distance) déjà saisie
    // ------------------------------------------------------------------
    case 'clearQualDist':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['session']) || !is_numeric($_REQUEST['session'])
            || !isset($_REQUEST['dist']) || !is_numeric($_REQUEST['dist'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètres session/dist manquants.'));
            break;
        }
        echo json_encode(FP_ClearQualDistance($_REQUEST['session'], $_REQUEST['dist'], $tourId));
        break;

    // ------------------------------------------------------------------
    // fillQualAll : remplit tous les départs de qualification restants
    // ------------------------------------------------------------------
    case 'fillQualAll':
        checkFullACL(AclRoot, '', AclReadWrite);
        $total = 0;
        foreach (FP_GetQualSessionsStatus($tourId) as $ses) {
            $res = FP_FillQualSession($ses['session'], $tourId);
            if (!empty($res['error'])) {
                echo json_encode($res);
                exit;
            }
            $total += $res['filled'];
        }
        echo json_encode(array('filled' => $total));
        break;

    // ------------------------------------------------------------------
    // qualFilterOptions : catégories d'âge et armes actives du tournoi (pour le formulaire
    // "Compléter le départ")
    // ------------------------------------------------------------------
    case 'qualFilterOptions':
        echo json_encode(FP_GetQualFilterOptions($tourId));
        break;

    // ------------------------------------------------------------------
    // completeQualSession : inscrit sur un départ des archers pris au hasard (filtrés par
    // catégorie/genre/arme/club), parmi ceux déjà inscrits au tournoi mais pas encore affectés à
    // un départ, et les licenciés de la base fédérale (LookUpEntries) pas encore inscrits à ce
    // tournoi (nouvelle inscription créée à la volée pour ceux-là) — ne leur affecte PAS de
    // cible/lettre, voir assignQualTargets
    // ------------------------------------------------------------------
    case 'completeQualSession':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['session']) || !is_numeric($_REQUEST['session'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètre session manquant.'));
            break;
        }
        echo json_encode(FP_CompleteQualSession(
            $_REQUEST['session'],
            $tourId,
            $_REQUEST['class'] ?? array(),
            $_REQUEST['sex'] ?? array(),
            $_REQUEST['division'] ?? array(),
            $_REQUEST['clubPrefix'] ?? '',
            $_REQUEST['count'] ?? 0
        ));
        break;

    // ------------------------------------------------------------------
    // assignQualTargets : affecte une cible+lettre aux archers du départ qui n'en ont pas encore
    // (ajoutés via completeQualSession, qui ne fait plus qu'inscrire sur le départ)
    // ------------------------------------------------------------------
    case 'assignQualTargets':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['session']) || !is_numeric($_REQUEST['session'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètre session manquant.'));
            break;
        }
        echo json_encode(FP_AssignQualTargets($_REQUEST['session'], $tourId));
        break;

    // ------------------------------------------------------------------
    // unassignQualTargets : retire la cible/lettre de tous les archers d'un départ, sans les
    // désinscrire (inverse de assignQualTargets)
    // ------------------------------------------------------------------
    case 'assignUnsessioned':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['session']) || !is_numeric($_REQUEST['session'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètre session manquant.'));
            break;
        }
        echo json_encode(FP_AssignUnsessionedToSession($_REQUEST['session'], $tourId));
        break;

    case 'unassignQualTargets':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['session']) || !is_numeric($_REQUEST['session'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètre session manquant.'));
            break;
        }
        echo json_encode(FP_UnassignQualTargets($_REQUEST['session'], $tourId));
        break;

    // ------------------------------------------------------------------
    // emptyQualSession : supprime complètement (Entries+Qualifications) tous les archers d'un
    // départ, quelle que soit leur origine — action irréversible
    // ------------------------------------------------------------------
    case 'emptyQualSession':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['session']) || !is_numeric($_REQUEST['session'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètre session manquant.'));
            break;
        }
        echo json_encode(FP_EmptyQualSession($_REQUEST['session'], $tourId));
        break;

    // ------------------------------------------------------------------
    // validateQualDist : valide (ou dévalide si value=0) une seule série d'un départ
    // ------------------------------------------------------------------
    case 'validateQualDist':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['session']) || !is_numeric($_REQUEST['session'])
            || !isset($_REQUEST['dist']) || !is_numeric($_REQUEST['dist'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètres session/dist manquants.'));
            break;
        }
        $validate = !isset($_REQUEST['value']) || $_REQUEST['value'] != '0';
        echo json_encode(FP_SetQualDistValidation($_REQUEST['session'], $_REQUEST['dist'], $tourId, $validate));
        break;

    // ------------------------------------------------------------------
    // validateQual : valide (ou dévalide si value=0) toutes les séries remplies d'un départ
    // ------------------------------------------------------------------
    case 'validateQual':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['session']) || !is_numeric($_REQUEST['session'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètre session manquant.'));
            break;
        }
        $validate = !isset($_REQUEST['value']) || $_REQUEST['value'] != '0';
        echo json_encode(FP_SetQualSessionValidation($_REQUEST['session'], $tourId, $validate));
        break;

    // ------------------------------------------------------------------
    // fillFinal : fait avancer un tour de finale pour une catégorie
    // ------------------------------------------------------------------
    case 'fillFinal':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['event']) || !isset($_REQUEST['team'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètres event/team manquants.'));
            break;
        }
        echo json_encode(FP_FillFinalRound($_REQUEST['event'], $_REQUEST['team'], $tourId));
        break;

    // ------------------------------------------------------------------
    // fillFinalAll : fait avancer une catégorie jusqu'à la fin du tableau
    // ------------------------------------------------------------------
    case 'fillFinalAll':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['event']) || !isset($_REQUEST['team'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètres event/team manquants.'));
            break;
        }
        $rounds = 0;
        do {
            $res = FP_FillFinalRound($_REQUEST['event'], $_REQUEST['team'], $tourId);
            if (!empty($res['error'])) {
                echo json_encode($res);
                exit;
            }
            $rounds++;
        } while ($res['status'] === 'ongoing' && $rounds < 10);
        echo json_encode(array('rounds' => $rounds, 'status' => $res['status']));
        break;

    // ------------------------------------------------------------------
    // rrFill : remplit + valide les matchs RR d'un niveau (ou d'une seule ronde si round=1)
    // ------------------------------------------------------------------
    case 'rrFill':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['event']) || !isset($_REQUEST['team']) || !isset($_REQUEST['level'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètres event/team/level manquants.'));
            break;
        }
        // group / roundNo (facultatifs) : ne remplir que cette poule / ce tour ; sinon tout le niveau
        echo json_encode(FP_RR_FillLevel($_REQUEST['event'], $_REQUEST['team'], $_REQUEST['level'], $tourId,
            !empty($_REQUEST['round']), intval($_REQUEST['group'] ?? 0), intval($_REQUEST['roundNo'] ?? 0)));
        break;

    // ------------------------------------------------------------------
    // rrStep : exécute la prochaine étape d'un événement RR.
    //   fill  -> remplit tout le niveau en cours (réponse JSON de FillPhase)
    //   resolveGroup / resolveLevel -> pilote AbsRobin-action.php 'buildSoTable' avec le même $_REQUEST que
    //            l'écran "Contrôler les ex-aequo" ; ce script répond lui-même (JsonOut) puis s'arrête :
    //            sa réponse contient 'event','level','group' (clés de buildSoTable) et PAS 'step'.
    //   done / waiting -> rien à faire
    // ------------------------------------------------------------------
    case 'rrStep':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['event']) || !isset($_REQUEST['team'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètres event/team manquants.'));
            break;
        }
        $rrEvent = $_REQUEST['event'];
        $rrTeam  = intval($_REQUEST['team']) ? 1 : 0;
        $next    = FP_RR_NextStep($rrEvent, $rrTeam, $tourId);

        if ($next['step'] === 'fill') {
            $res = FP_RR_FillLevel($rrEvent, $rrTeam, $next['level'], $tourId, false);
            $res['step']  = 'fill';
            $res['level'] = $next['level'];
            echo json_encode($res);
            break;
        }
        if ($next['step'] === 'resolveGroup' || $next['step'] === 'resolveLevel') {
            $grp = intval($next['group']);
            $R   = FP_RR_BuildResolveRequest($rrEvent, $rrTeam, $next['level'], $grp, $tourId);
            $_REQUEST = array(
                'act' => 'buildSoTable', 'team' => $rrTeam,
                'event' => $rrEvent, 'level' => $next['level'], 'group' => $grp,
                'soEvent' => $rrEvent, 'soLevel' => $next['level'], 'soGroup' => $grp,
                'R' => $R,
            );
            chdir(dirname(__FILE__, 3) . '/RoundRobin');   // AbsRobin-action.php fait require_once('./Lib.php')
            require(dirname(__FILE__, 3) . '/RoundRobin/AbsRobin-action.php');
            exit;
        }
        echo json_encode(array('step' => $next['step'], 'level' => $next['level'] ?? 0, 'why' => $next['why'] ?? ''));
        break;

    // ------------------------------------------------------------------
    // rrReset : remet à zéro le round robin (tout le tournoi, ou un événement)
    // ------------------------------------------------------------------
    case 'rrReset':
        checkFullACL(AclRoot, '', AclReadWrite);
        echo json_encode(FP_RR_Reset($tourId, (isset($_REQUEST['event']) && $_REQUEST['event'] !== '') ? $_REQUEST['event'] : null));
        break;

    // ------------------------------------------------------------------
    // resetTournament : remet à zéro qualifications et finales du tournoi
    // ------------------------------------------------------------------
    case 'resetTournament':
        checkFullACL(AclRoot, '', AclReadWrite);
        echo json_encode(FP_ResetTournament($tourId));
        break;

    // ------------------------------------------------------------------
    // resetFinalsAll : remet à zéro les finales d'un type (team=0/1) ; sans "team", les deux
    // ------------------------------------------------------------------
    case 'resetFinalsAll':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (isset($_REQUEST['team'])) {
            echo json_encode(FP_ResetFinals($tourId, $_REQUEST['team']));
        } else {
            echo json_encode(FP_ResetAllFinals($tourId));
        }
        break;

    // ------------------------------------------------------------------
    // initFinalPhases : initialise (tirage) les catégories de finales pas encore tirées
    // (ind. ou équipe), en pilotant directement Final/Individual/AbsIndividual.php ou
    // Final/Team/AbsTeam.php — mêmes écritures en base qu'un usage manuel de ces écrans.
    // ------------------------------------------------------------------
    case 'initFinalPhases':
        if (!isset($_REQUEST['team'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètre team manquant.'));
            break;
        }
        $teamFlag = intval($_REQUEST['team']) ? 1 : 0;
        checkFullACL($teamFlag ? AclTeams : AclIndividuals, '', AclReadWrite);

        $built = FP_BuildFinalInitRequest($teamFlag, $tourId);
        if (!count($built['R']) && !count($built['bSO'])) {
            echo json_encode(array('initialized' => array(), 'unresolved' => array(), 'skipped' => $built['skipped']));
            break;
        }

        $EventHandled     = array();
        $UnresolvedEvents = array();

        $_REQUEST['EventCodes'] = array_unique(array_merge(array_keys($built['R']), array_keys($built['bSO'])));
        $_REQUEST['R']          = $built['R'];
        if (count($built['bSO'])) {
            $_REQUEST['bSO'] = $built['bSO'];
        } else {
            unset($_REQUEST['bSO']);
        }
        unset($_REQUEST['Advanced'], $_REQUEST['T'], $_REQUEST['C']);

        ob_start();
        require_once($teamFlag ? 'Final/Team/AbsTeam.php' : 'Final/Individual/AbsIndividual.php');
        ob_end_clean();
        // le script requis ci-dessus affiche sa propre page HTML (jetée via ob_*) et peut avoir
        // redéfini le Content-Type au passage : on le réaffirme avant notre réponse JSON.
        header('Content-Type: application/json; charset=utf-8');

        echo json_encode(array(
            'initialized' => array_keys($EventHandled),
            'unresolved'  => $UnresolvedEvents,
            'skipped'     => $built['skipped'],
        ));
        break;

    // ------------------------------------------------------------------
    // resetFinalEvent : remet à zéro les finales d'une seule catégorie
    // ------------------------------------------------------------------
    case 'resetFinalEvent':
        checkFullACL(AclRoot, '', AclReadWrite);
        if (!isset($_REQUEST['event']) || !isset($_REQUEST['team'])) {
            http_response_code(400);
            echo json_encode(array('error' => 'Paramètres event/team manquants.'));
            break;
        }
        echo json_encode(FP_ResetFinalEvent($_REQUEST['event'], $_REQUEST['team'], $tourId));
        break;

    // ------------------------------------------------------------------
    // vegasFRStatus : état d'installation du blason "Vegas FR" (indépendant du tournoi)
    // ------------------------------------------------------------------
    case 'vegasFRStatus':
        echo json_encode(FP_VegasFRStatus());
        break;

    // ------------------------------------------------------------------
    // installVegasFRTarget : crée/répare le blason "Vegas FR" (catalogue global des types de
    // blason, hors tournoi)
    // ------------------------------------------------------------------
    case 'installVegasFRTarget':
        checkFullACL(AclRoot, '', AclReadWrite);
        echo json_encode(FP_InstallVegasFRTarget());
        break;

    default:
        http_response_code(400);
        echo json_encode(array('error' => 'Unknown action'));
        break;
}
