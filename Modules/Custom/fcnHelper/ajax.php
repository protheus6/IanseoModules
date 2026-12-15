<?php
require_once(dirname(__FILE__, 3) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');

CheckTourSession(true);
checkFullACL(AclRoot, '', AclReadOnly);

require_once(__DIR__ . '/lib/models.php');

header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? '';
$catalog = new FH_Catalog();

switch ($action) {

    case 'search':
        $result = $catalog->search([
            'q'            => $_GET['q'] ?? '',
            'section'      => $_GET['section'] ?? '',
            'theme'        => $_GET['theme'] ?? '',
            'side'         => $_GET['side'] ?? '',
            'enrichedOnly' => !empty($_GET['enrichedOnly']),
            'sort'         => $_GET['sort'] ?? 'relevance',
            'limit'        => $_GET['limit'] ?? 100,
            'offset'       => $_GET['offset'] ?? 0,
        ]);
        echo json_encode($result);
        break;

    case 'detail':
        $id = $_GET['id'] ?? '';
        $entry = $catalog->getById($id);
        if (!$entry) {
            http_response_code(404);
            echo json_encode(['error' => 'not found']);
            break;
        }
        echo json_encode($entry);
        break;

    case 'meta':
        echo json_encode([
            'themes'   => $catalog->getThemes(),
            'sections' => $catalog->listSections(),
            'progress' => $catalog->getProgress(),
        ]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Unknown action']);
        break;
}
