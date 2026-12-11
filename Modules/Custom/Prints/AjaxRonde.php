<?php
/**
 * Résultats par Ronde : lecture et enregistrement des Rondes du concours ouvert
 * (fichier du dossier rondes/, jamais la base).
 *
 * GET  act=load    Rondes du concours + état du stockage
 * GET  act=others  Rondes des autres concours de ce serveur (pour « Reprendre »)
 * POST act=save    {id?, rev?, name, codes[], uniq?}  créer / modifier
 * POST act=delete  {id, rev}
 * POST act=import  {rondes: [{name, codes[]}]}
 *
 * Écritures : POST en JSON, depuis la même origine, avec le droit Qualification en écriture
 * (une page d'un autre site ne peut pas envoyer ce type de requête sans autorisation, et la réponse
 * n'autorise aucun autre site).
 */
require_once(dirname(dirname(dirname(dirname(__FILE__)))) . '/config.php');
require_once(__DIR__ . '/PrnRonde.inc.php');

function rd_jsonOut($arr, $code = 200) {
	http_response_code($code);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store, no-cache, must-revalidate');
	header('X-Content-Type-Options: nosniff');
	echo json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

/** La requête vient-elle de la même origine que la page (Origin, sinon Referer) ? */
function rd_sameOrigin() {
	$hosts = array();
	foreach (array('HTTP_HOST', 'HTTP_X_FORWARDED_HOST') as $h) {
		if (!empty($_SERVER[$h])) {
			foreach (explode(',', $_SERVER[$h]) as $v) $hosts[] = strtolower(trim($v));
		}
	}
	foreach (array('HTTP_ORIGIN', 'HTTP_REFERER') as $h) {
		if (empty($_SERVER[$h])) continue;
		$p = parse_url($_SERVER[$h]);
		if (empty($p['host'])) return false;
		$o = strtolower($p['host'] . (isset($p['port']) ? ':' . $p['port'] : ''));
		return in_array($o, $hosts, true) || in_array(strtolower($p['host']), $hosts, true);
	}
	return true; // ni Origin ni Referer : appel hors navigateur, le type JSON reste exigé
}

function rd_state($key) {
	$st = rd_storageStatus();
	$d = $st['ok'] ? rd_load($key) : rd_emptyData($key);
	return array('rev' => $d['rev'], 'rondes' => $d['rondes'],
		'storage' => array('ok' => $st['ok'], 'message' => $st['message'], 'path' => $st['ok'] ? '' : $st['path']));
}

if (!CheckTourSession()) rd_jsonOut(array('ok' => false, 'error' => 'Aucun concours ouvert.'), 401);
if (!hasFullACL(AclQualification, '', AclReadOnly)) rd_jsonOut(array('ok' => false, 'error' => 'Accès refusé.'), 403);

$key = rd_fileKey($_SESSION['TourCode'], $_SESSION['TourId']);
$act = isset($_GET['act']) ? (string)$_GET['act'] : '';
$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

if ($method === 'GET') {
	if ($act === 'load') rd_jsonOut(array('ok' => true) + rd_state($key));
	if ($act === 'others') rd_jsonOut(array('ok' => true, 'tournaments' => rd_otherTournaments($key)));
	rd_jsonOut(array('ok' => false, 'error' => 'Action inconnue.'), 400);
}

if ($method !== 'POST') rd_jsonOut(array('ok' => false, 'error' => 'Méthode non autorisée.'), 405);
$ct = isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '';
if (stripos($ct, 'application/json') !== 0) rd_jsonOut(array('ok' => false, 'error' => 'Requête refusée (JSON attendu).'), 415);
if (!rd_sameOrigin()) rd_jsonOut(array('ok' => false, 'error' => 'Requête refusée (autre site).'), 403);
if (!hasFullACL(AclQualification, '', AclReadWrite)) {
	rd_jsonOut(array('ok' => false, 'error' => 'Droits insuffisants : il faut le droit Qualification en écriture pour modifier les Rondes.'), 403);
}

$raw = file_get_contents('php://input', false, null, 0, 262145);
if ($raw === false || strlen($raw) > 262144) rd_jsonOut(array('ok' => false, 'error' => 'Requête trop volumineuse.'), 413);
$in = json_decode($raw, true);
if (!is_array($in)) rd_jsonOut(array('ok' => false, 'error' => 'Requête invalide.'), 400);

switch ($act) {
	case 'save':
		$fn = function (&$d) use ($in) { return rd_opSave($d, $in); };
		break;
	case 'delete':
		$fn = function (&$d) use ($in) { return rd_opDelete($d, $in); };
		break;
	case 'import':
		$fn = function (&$d) use ($in) { return rd_opImport($d, $in); };
		break;
	default:
		rd_jsonOut(array('ok' => false, 'error' => 'Action inconnue.'), 400);
}

$res = rd_update($key, $_SESSION['TourName'], $fn);
$code = !empty($res['ok']) ? 200 : (!empty($res['conflict']) ? 409 : 400);
rd_jsonOut(array_merge(array('ok' => false), $res, rd_state($key)), $code);
