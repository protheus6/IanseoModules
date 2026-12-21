<?php
require_once(dirname(__FILE__, 4) . '/config.php');
require_once('Common/Lib/CommonLib.php');

if (!CheckTourSession() || !hasFullACL(AclCompetition, 'cData', AclReadWrite)) {
    JsonOut(array('error' => 'Accès refusé ou aucun concours ouvert.'));
}

require_once(__DIR__ . '/lib/Fun_CustClass.inc.php');

$tourId = intval($_SESSION['TourId']);
$action = $_REQUEST['action'] ?? '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

// les écritures passent uniquement en POST
if (in_array($action, array('save', 'delete', 'reassign')) && !$isPost) {
    JsonOut(array('error' => 'Requête invalide.'));
}
if (in_array($action, array('save', 'delete')) && IsBlocked(BIT_BLOCK_TOURDATA)) {
    JsonOut(array('error' => 'Les données du concours sont verrouillées.'));
}

switch ($action) {
    case 'state':
        JsonOut(array('error' => '', 'state' => CC_State($tourId)));
        break;

    case 'preview':
        // soit les cases cochées (=> regex), soit une regex saisie (=> cases)
        if (isset($_REQUEST['regexp'])) {
            $regexp = trim((string)$_REQUEST['regexp']);
        } else {
            $regexp = CC_BuildRegExp((array)($_REQUEST['cells'] ?? array()), CC_Categories($tourId));
        }
        $cells = CC_Match($tourId, $regexp);
        JsonOut(array(
            'error' => $cells === null ? "L'expression régulière n'est pas valide." : '',
            'regexp' => $regexp,
            'cells' => $cells,
        ));
        break;

    case 'save':
        $error = CC_Save(
            $tourId,
            $_POST['id'] ?? 0,
            (string)($_POST['name'] ?? ''),
            !empty($_POST['isDefault']),
            (array)($_POST['dist'] ?? array()),
            isset($_POST['regexp']) ? trim((string)$_POST['regexp']) : null
        );
        JsonOut(array('error' => $error, 'state' => $error ? null : CC_State($tourId)));
        break;

    case 'delete':
        CC_Delete($tourId, $_POST['id'] ?? 0);
        JsonOut(array('error' => '', 'state' => CC_State($tourId)));
        break;

    case 'reassignPreview':
        JsonOut(array('error' => '', 'changes' => CC_Reassign($tourId, false)));
        break;

    case 'reassign':
        if (IsBlocked(BIT_BLOCK_PARTICIPANT) || !hasFullACL(AclParticipants, 'pEntries', AclReadWrite)) {
            JsonOut(array('error' => 'La liste des participants est verrouillée ou non modifiable.'));
        }
        $changes = CC_Reassign($tourId, true);
        JsonOut(array('error' => '', 'changes' => $changes, 'state' => CC_State($tourId)));
        break;

    default:
        JsonOut(array('error' => 'Action inconnue.'));
}
