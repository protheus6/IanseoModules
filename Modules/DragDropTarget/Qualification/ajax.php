<?php
require_once(dirname(__FILE__, 3) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');

CheckTourSession(true);
checkACL(AclQualification, AclReadWrite);

require_once(__DIR__ . '/models.php');
require_once(dirname(__DIR__) . '/lib/autoplacement.inc.php');

$action   = isset($_GET['action'])   ? $_GET['action']          : '';
$sessId   = isset($_GET['sessId'])   ? intval($_GET['sessId'])   : 1;
$tourId   = $_SESSION['TourId'];

// URL to SVG files
$svgBase = $CFG->ROOT_DIR . 'Common/Images/Targets/';

$JSON=[
    'error' => 1,
    'msg' => get_text('ErrGenericError', 'Errors'),
];

switch ($action) {

    // ---------------------------------------------------------------
    //  global summarize : Array with all Session and all Faces
    // ---------------------------------------------------------------
    case 'blasonRecapGlobal':
        list($matrix, $sessLabels) = qp_blason_matrix($tourId);

        if (empty($matrix)) {
            echo '<em style="color:#999;">'.get_text('NoFaceInvolved', 'DragDropTarget').'</em>';
            break;
        }

        $maxTaille = 1;
        foreach ($matrix as $row) {
            if ($row['blason']->imgTaille > $maxTaille) $maxTaille = $row['blason']->imgTaille;
        }
        $cellSize = $maxTaille;

        $html  = '<table class="Tabella" style="border-collapse:collapse;font-size:.88em;">';
        $html .= '<thead><tr class="Main">';
        $html .= '<th>'.get_text('TargetFace').'</th><th>'.get_text('Type', 'Tournament').'</th>';
        foreach ($sessLabels as $sOrder => $label) {
            $html .= '<th style="text-align:center;">' . htmlspecialchars($label) . '</th>';
        }
        $html .= '<th style="text-align:center;">'.get_text('Total').'</th>';
        $html .= '</tr></thead><tbody>';

        foreach ($matrix as $alias => $row) {
            $blason   = $row['blason'];
            $svgUrl   = $svgBase . $blason->svgFile;
            $imgSize  = $blason->imgTaille;
            $imgStyle = 'width:' . $imgSize . 'px; height:auto; display:block; margin:auto;';
            $total    = 0;

            $html .= '<tr>';
            $html .= '<td style="text-align:center;vertical-align:middle;width:' . $cellSize . 'px;">'
                   . '<img src="' . htmlspecialchars($svgUrl) . '" style="' . $imgStyle . '" alt="' . htmlspecialchars($alias) . '">'
                   . '</td>';
            $html .= '<td style="vertical-align:middle;' . ($blason->isCO() ? 'color:#c00;' : '') . '">' . htmlspecialchars($alias) . '</td>';
            foreach ($sessLabels as $sOrder => $label) {
                $qty   = $row['sessions'][$sOrder] ?? 0;
                $total += $qty;
                $html .= '<td style="text-align:center;vertical-align:middle;font-weight:' . ($qty > 0 ? 'bold' : 'normal') . ';color:' . ($qty > 0 ? '#000' : '#bbb') . ';">' . ($qty > 0 ? $qty : '—') . '</td>';
            }
            $html .= '<td style="text-align:center;vertical-align:middle;font-weight:bold;background:#f5f5f5;">' . $total . '</td>';
            $html .= '</tr>';
        }

        // sum row per session
        $html .= '<tr style="background:#eee;">';
        $html .= '<td colspan="2" style="text-align:right;font-weight:bold;">'.get_text('Total').'</td>';
        $grandTotal = 0;
        foreach ($sessLabels as $sOrder => $label) {
            $colTotal = 0;
            foreach ($matrix as $row) { $colTotal += $row['sessions'][$sOrder] ?? 0; }
            $grandTotal += $colTotal;
            $html .= '<td style="text-align:center;font-weight:bold;">' . $colTotal . '</td>';
        }
        $html .= '<td style="text-align:center;font-weight:bold;background:#ddd;">' . $grandTotal . '</td>';
        $html .= '</tr>';

        $html .= '</tbody></table>';
        echo $html;
        break;

    // ---------------------------------------------------------------
    // Faces order : all faces of the tournament (all sessions)
    // ---------------------------------------------------------------
    case 'blasonOrder':
        list($matrix) = qp_blason_matrix($tourId);
        $items = [];
        foreach ($matrix as $alias => $row) {
            $key = $row['blason']->targetName . '-' . $row['blason']->diameter;
            $items[$alias] = ['face'  => $alias,
                              'count' => array_sum($row['sessions']),
                              'coeff' => QP_Blason::orderCoeffForKey($key)];
        }
        // Faces defined in the tournament but used by no archer → quantity 0
        $rsB = safe_r_sql("SELECT TF.TfName, TF.TfW1, T.TarDescr
                           FROM TargetFaces TF
                           INNER JOIN Targets T ON T.TarId = TF.TfT1
                           WHERE TF.TfTournament = " . intval($tourId) . "
                           ORDER BY TF.TfId");
        while ($rB = safe_fetch($rsB)) {
            $key      = $rB->TarDescr . '-' . intval($rB->TfW1);
            $b        = new QP_Blason();
            $b->name  = $rB->TfName;
            $b->alias = QP_Blason::aliasForKey($key);
            $alias    = $b->displayName();
            if (!isset($items[$alias])) {
                $items[$alias] = ['face'  => $alias,
                                  'count' => 0,
                                  'coeff' => QP_Blason::orderCoeffForKey($key)];
            }
        }
        $JSON['error'] = 0;
        $JSON['items'] = array_values($items);
        JsonOut($JSON);
        break;

    // ---------------------------------------------------------------
    // Faces Summarize
    // ---------------------------------------------------------------
    case 'blasonRecap':
        $session = new QP_Session($tourId, $sessId);
        echo qp_render_blason_recap($session);
        break;

    // ---------------------------------------------------------------
    // Printing Header Page  : Faces with SVG Picture
    // ---------------------------------------------------------------
    case 'blasonRecapPrint':
        $session = new QP_Session($tourId, $sessId);
        echo qp_render_blason_recap_print($session, $svgBase);
        break;

    // ---------------------------------------------------------------
    // Picking list : Archers (par Faces or per classes)
    // ---------------------------------------------------------------
    case 'pickingList':
        $tfId          = isset($_GET['tfId'])          ? intval($_GET['tfId'])        : 0;
        $cat           = isset($_GET['cat'])           ? trim($_GET['cat'])           : '';
        $blasonAlias   = isset($_GET['blasonAlias'])   ? trim($_GET['blasonAlias'])   : '';
        $blasonDistance = isset($_GET['blasonDistance']) ? intval($_GET['blasonDistance']) : 0;
        $sort          = isset($_GET['sort'])          ? intval($_GET['sort'])        : 0;
        $session = new QP_Session($tourId, $sessId, $tfId, 0, $cat, $blasonAlias, $blasonDistance);

        foreach ($session->participants as $item) {
            qp_render_picking_item($item, $cat, $sort);
        }
        break;

    // ---------------------------------------------------------------
    // Whole picking list (groups + archers without session), rebuilt after each
    // change: a new target face / distance / category gets its group, an emptied
    // group disappears (same rendering as index.php)
    // ---------------------------------------------------------------
    case 'pickingListAll':
        $sort    = isset($_GET['sort']) ? intval($_GET['sort']) : 0;
        $session = new QP_Session($tourId, $sessId);
        qp_render_picking_list($session, $sort, $tourId);
        break;

    // ---------------------------------------------------------------
    // Archers list without session (QuSession = 0)
    // ---------------------------------------------------------------
    case 'unassignedList':
        qp_render_unassigned_list($tourId);
        break;

    // ---------------------------------------------------------------
    // Target Detail
    // ---------------------------------------------------------------
    case 'cible':
        $cibleNum = isset($_GET['cibleNum']) ? intval($_GET['cibleNum']) : 0;
        $cible    = new QP_Cible($tourId, $sessId, $cibleNum);
        qp_render_cible($cible, $svgBase);
        break;

    // ---------------------------------------------------------------
    // Move archer
    // ---------------------------------------------------------------
    case 'moveArcher':
        $archerId = isset($_GET['archerId']) ? intval($_GET['archerId']) : 0;
        $cNum     = isset($_GET['cNum'])     ? intval($_GET['cNum'])     : 0;
        $cLetter  = isset($_GET['cLetter'])  ? intval($_GET['cLetter'])  : 0;
        $upd = new QP_UpdateParticipant($tourId, $archerId, $sessId);
        $ok  = $upd->updateParticipant($cNum, $cLetter);
        http_response_code($ok ? 200 : 409);
        break;

    // ---------------------------------------------------------------
    // Move Target (Circular move on src..dst)
    // ---------------------------------------------------------------
    case 'moveCible':
        $src  = isset($_GET['src']) ? intval($_GET['src']) : 0;
        $dst  = isset($_GET['dst']) ? intval($_GET['dst']) : 0;
        $sess = intval($sessId);
        if ($src <= 0 || $dst <= 0 || $src === $dst) { http_response_code(400); break; }
        $tmp = 99999;
        // QuSession/QuTarget are only unique within a tournament, so every one
        // of these UPDATEs must join Entries and filter by EnTournament; without
        // it, moving a target here would also shuffle another tournament's
        // archers that happen to share the same session/target numbers.
        $tId = intval($tourId);
        // Park archers to Temporary target
        safe_w_sql("UPDATE Qualifications Q INNER JOIN Entries E ON E.EnId = Q.QuId
                    SET Q.QuTarget = $tmp
                    WHERE E.EnTournament = $tId AND Q.QuSession = $sess AND Q.QuTarget = $src");
        if ($src < $dst) {
            // move to right : shift src+1..dst to left
            for ($i = $src; $i < $dst; $i++) {
                safe_w_sql("UPDATE Qualifications Q INNER JOIN Entries E ON E.EnId = Q.QuId
                            SET Q.QuTarget = $i
                            WHERE E.EnTournament = $tId AND Q.QuSession = $sess AND Q.QuTarget = " . ($i + 1));
            }
        } else {
            // move to left : shift dst..src-1 to right (reverse ordrer)
            for ($i = $src; $i > $dst; $i--) {
                safe_w_sql("UPDATE Qualifications Q INNER JOIN Entries E ON E.EnId = Q.QuId
                            SET Q.QuTarget = $i
                            WHERE E.EnTournament = $tId AND Q.QuSession = $sess AND Q.QuTarget = " . ($i - 1));
            }
        }
        // set the target source to destination
        safe_w_sql("UPDATE Qualifications Q INNER JOIN Entries E ON E.EnId = Q.QuId
                    SET Q.QuTarget = $dst
                    WHERE E.EnTournament = $tId AND Q.QuSession = $sess AND Q.QuTarget = $tmp");
        // Recalculate QuTargetNo for the complet range
        $minC = min($src, $dst);
        $maxC = max($src, $dst);
        safe_w_sql("UPDATE Qualifications Q INNER JOIN Entries E ON E.EnId = Q.QuId
                    SET Q.QuTargetNo = CONCAT($sess, LPAD(Q.QuTarget, 3, '0'), Q.QuLetter)
                    WHERE E.EnTournament = $tId AND Q.QuSession = $sess AND Q.QuTarget BETWEEN $minC AND $maxC");
        http_response_code(200);
        break;

    // ---------------------------------------------------------------
    // unaffect all target of session
    // ---------------------------------------------------------------
    case 'clearSession':
        $sql = "UPDATE Qualifications Q
                INNER JOIN Entries E ON E.EnId = Q.QuId
                SET Q.QuTarget = '0', Q.QuLetter = '', Q.QuTargetNo = ''
                WHERE E.EnTournament = " . intval($tourId) . "
                  AND Q.QuSession = " . intval($sessId) . "
                  AND Q.QuTarget > 0";
        safe_w_sql($sql);
        http_response_code(200);
        break;

    // ---------------------------------------------------------------
    // delete archer from tournament
    // ---------------------------------------------------------------
    case 'deleteArcher':
        $athId = intval($_GET['athId'] ?? 0);
        if ($athId > 0) {
            require_once('Partecipants/Fun_Partecipants.local.inc.php');
            require_once('Qualification/Fun_Qualification.local.inc.php');
            $recalc = Params4Recalc($athId);
            deleteArcher($athId, true, true);
            if ($recalc !== false) {
                list($indFEvent, $teamFEvent, $country, $div, $cl, $subCl, $zero) = $recalc;
                RecalculateShootoffAndTeams($indFEvent, $teamFEvent, $country, $div, $cl, $subCl, $zero);
                $q  = "SELECT ToNumDist FROM Tournament WHERE ToId=" . intval($tourId);
                $rr = safe_r_sql($q);
                if ($tmp = safe_fetch($rr)) {
                    for ($i = 0; $i < intval($tmp->ToNumDist); $i++) {
                        CalcQualRank($i, $div . $cl);
                    }
                }
                MakeIndAbs();
            }
        }
        $JSON['error'] = 0;
        JsonOut(array_merge($JSON, ['ok' => $athId > 0]));
        break;

    // ---------------------------------------------------------------
    // Clear a target
    // ---------------------------------------------------------------
    case 'clearCible':
        $cibleNum = isset($_GET['cibleNum']) ? intval($_GET['cibleNum']) : 0;
        $cible    = new QP_Cible($tourId, $sessId, $cibleNum);
        $cible->clear();
        http_response_code(200);
        break;

    // ---------------------------------------------------------------
    // Placement Auto : proposition (lecture seule)
    // ---------------------------------------------------------------
    case 'autoPlacePropose':
        JsonOut(ap_propose($tourId, $sessId, $_GET));
        break;

    // ---------------------------------------------------------------
    // Placement Auto : application des changements cochés (POST, ids[] = archers à déplacer)
    // ---------------------------------------------------------------
    case 'autoPlaceApply':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            JsonOut(['ok' => false, 'msg' => 'POST requis']);
            break;
        }
        $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? array_map('intval', $_POST['ids']) : [];
        JsonOut(ap_apply($tourId, $sessId, $ids, $_POST));
        break;

    default:
        http_response_code(400);
        echo 'Action inconnue';
        break;
}
