<?php
require_once(dirname(__FILE__, 3) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');

CheckTourSession(true);
checkFullACL(AclRoot, '', AclReadOnly);

require_once(__DIR__ . '/lib/Fun_CustomUpdater.inc.php');

header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? '';
$repo = (string)($_REQUEST['repo'] ?? '');
if (!CU_Repo($repo)) {
    http_response_code(400);
    echo json_encode(array('error' => 'Dépôt inconnu.'));
    exit;
}
$branch = CU_NormalizeBranch($repo, (string)($_REQUEST['branch'] ?? ''));

switch ($action) {

    case 'status':
        echo json_encode(CU_GetStatus($repo, $branch));
        break;

    case 'update':
        checkFullACL(AclRoot, '', AclReadWrite);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(array('error' => 'POST requis.'));
            break;
        }
        $name = (string)($_POST['module'] ?? '');
        list($ok, $msg) = CU_Install($repo, $name, $branch);
        echo json_encode(array('ok' => $ok, 'message' => $msg));
        break;

    default:
        http_response_code(400);
        echo json_encode(array('error' => 'Action inconnue.'));
}
