<?php
/**
 * Résultats par Ronde.
 *
 * Une « Ronde » est une liste de structures (clubs) choisies parmi celles du concours. Les PDF
 * reprennent les classements de qualification d'ianseo (mêmes objets, mêmes épreuves) en ne
 * gardant que les archers / équipes de ces structures. Les places sont renumérotées uniquement
 * dans le PDF : rien n'est modifié dans ianseo, rien n'est écrit dans la base.
 *
 * Stockage : un fichier par concours dans le dossier rondes/ du module, nommé d'après le code du
 * concours (le même sur un PC et sur un VPS après import). Le fichier est un .php qui commence par
 * « <?php exit; ?> » : ouvert depuis le web, il ne montre rien, même si le serveur ignore les
 * .htaccess (nginx). Le dossier reçoit aussi .htaccess (Apache), web.config (IIS) et index.php.
 */

define('RD_FORMAT', 'ianseo-rondes');
define('RD_MAX_RONDES', 50);
define('RD_MAX_CODES', 1000);
define('RD_NAME_MAX', 60);
define('RD_GUARD', "<?php exit; ?>\n");

// ── Emplacement et protection du stockage ─────────────────────────────────────

/** Dossier des fichiers de Rondes (RD_DATA_DIR permet aux tests d'utiliser un dossier temporaire). */
function rd_dataDir() {
	return defined('RD_DATA_DIR') ? RD_DATA_DIR : __DIR__ . '/rondes';
}

/** Clé de fichier : code du concours nettoyé (sinon « T » + identifiant). */
function rd_fileKey($tourCode, $tourId) {
	$k = preg_replace('/[^A-Za-z0-9_-]/', '_', trim((string)$tourCode));
	return $k !== '' ? substr($k, 0, 40) : 'T' . intval($tourId);
}

function rd_filePath($key) { return rd_dataDir() . '/rondes_' . $key . '.json.php'; }
function rd_backupPath($key) { return rd_dataDir() . '/rondes_' . $key . '.bak.php'; }
function rd_lockPath($key) { return rd_dataDir() . '/rondes_' . $key . '.lock'; }

/** Interdit tout accès web direct au dossier (Apache, IIS, liste du contenu). */
function rd_protectDir($dir) {
	$files = array(
		'.htaccess' => "# Résultats par Ronde (module Prints) : données privées, aucun accès web direct\n"
			. "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
			. "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n",
		'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
			. "<!-- Résultats par Ronde (module Prints) : données privées, aucun accès web direct -->\n"
			. "<configuration>\n    <system.webServer>\n        <security>\n            <requestFiltering>\n"
			. "                <fileExtensions allowUnlisted=\"false\" />\n            </requestFiltering>\n"
			. "        </security>\n    </system.webServer>\n</configuration>\n",
		'index.php' => "<?php\nhttp_response_code(403);\nexit;\n",
	);
	foreach ($files as $name => $content) {
		if (!is_file($dir . '/' . $name)) @file_put_contents($dir . '/' . $name, $content);
	}
}

/**
 * État du stockage : le dossier existe (ou a pu être créé) et on peut y écrire.
 * Retourne array('ok' => bool, 'path' => dossier, 'message' => explication si ko).
 */
function rd_storageStatus() {
	static $status = null;
	if ($status !== null) return $status;
	$dir = rd_dataDir();
	if (!is_dir($dir)) @mkdir($dir, 0775, true);
	if (!is_dir($dir)) {
		return $status = array('ok' => false, 'path' => $dir,
			'message' => "Le dossier des Rondes n'existe pas et n'a pas pu être créé.");
	}
	$test = $dir . '/.rd_write_test_' . getmypid();
	if (!is_writable($dir) || @file_put_contents($test, 'ok') === false) {
		return $status = array('ok' => false, 'path' => $dir,
			'message' => "Le dossier des Rondes n'est pas accessible en écriture par le serveur web.");
	}
	@unlink($test);
	rd_protectDir($dir);
	return $status = array('ok' => true, 'path' => $dir, 'message' => '');
}

// ── Validation ────────────────────────────────────────────────────────────────

/** Nom de Ronde : texte UTF-8 sur une ligne, RD_NAME_MAX caractères au plus ('' si invalide). */
function rd_cleanName($s) {
	if (!is_string($s) || !mb_check_encoding($s, 'UTF-8')) return '';
	$s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
	$s = trim(preg_replace('/\s+/u', ' ', $s));
	if (mb_strlen($s, 'UTF-8') > RD_NAME_MAX) $s = trim(mb_substr($s, 0, RD_NAME_MAX, 'UTF-8'));
	return $s;
}

/** Codes de structures (Countries.CoCode, 10 caractères au plus), sans doublon, triés. */
function rd_cleanCodes($codes) {
	$out = array();
	if (!is_array($codes)) return array();
	foreach ($codes as $c) {
		if (!is_string($c) && !is_int($c)) continue;
		$c = trim((string)$c);
		if ($c === '' || !mb_check_encoding($c, 'UTF-8') || mb_strlen($c, 'UTF-8') > 10 || preg_match('/[\x00-\x1F\x7F]/', $c)) continue;
		$out[$c] = true;
		if (count($out) >= RD_MAX_CODES) break;
	}
	$list = array_map('strval', array_keys($out));
	sort($list, SORT_STRING);
	return $list;
}

function rd_newId() {
	return 'r' . bin2hex(random_bytes(4));
}

/** Date de modification en UTC (ISO 8601) : chaque navigateur l'affiche à son heure locale (un VPS est souvent en UTC). */
function rd_now() {
	return gmdate('Y-m-d\TH:i:s\Z');
}

/** Une Ronde lue depuis un fichier, vérifiée ; null si inutilisable. */
function rd_normalizeRonde($r) {
	if (!is_array($r)) return null;
	$id = isset($r['id']) && is_string($r['id']) && preg_match('/^r[0-9a-f]{8}$/', $r['id']) ? $r['id'] : '';
	$name = rd_cleanName(isset($r['name']) ? $r['name'] : '');
	if ($id === '' || $name === '') return null;
	$updated = isset($r['updated']) && is_string($r['updated']) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $r['updated'])
		? $r['updated'] : '';
	return array(
		'id' => $id,
		'name' => $name,
		'codes' => rd_cleanCodes(isset($r['codes']) ? $r['codes'] : array()),
		'rev' => max(1, intval(isset($r['rev']) ? $r['rev'] : 1)),
		'updated' => $updated,
	);
}

// ── Lecture / écriture du fichier d'un concours ───────────────────────────────

function rd_emptyData($key) {
	return array('format' => RD_FORMAT, 'version' => 1, 'tourCode' => $key, 'tourName' => '', 'rev' => 0, 'rondes' => array());
}

/** Contenu d'un fichier (protection « <?php exit; ?> » retirée), ou null. */
function rd_decode($raw) {
	if (!is_string($raw) || $raw === '') return null;
	if (strncmp($raw, '<?php', 5) === 0) {
		$p = strpos($raw, "\n");
		$raw = $p === false ? '' : substr($raw, $p + 1);
	}
	$d = json_decode($raw, true);
	return is_array($d) ? $d : null;
}

function rd_normalizeData($d, $key) {
	$out = rd_emptyData($key);
	if (isset($d['tourName']) && is_string($d['tourName'])) $out['tourName'] = rd_cleanName($d['tourName']);
	$out['rev'] = max(0, intval(isset($d['rev']) ? $d['rev'] : 0));
	$seen = array();
	foreach ((isset($d['rondes']) && is_array($d['rondes']) ? $d['rondes'] : array()) as $r) {
		$n = rd_normalizeRonde($r);
		if ($n === null || isset($seen[$n['id']])) continue;
		$seen[$n['id']] = true;
		$out['rondes'][] = $n;
		if (count($out['rondes']) >= RD_MAX_RONDES) break;
	}
	return $out;
}

/** Rondes d'un concours (fichier absent = aucune Ronde ; fichier abîmé = dernière copie .bak). */
function rd_load($key) {
	foreach (array(rd_filePath($key), rd_backupPath($key)) as $f) {
		if (!is_file($f)) continue;
		$d = rd_decode(@file_get_contents($f));
		if ($d !== null) return rd_normalizeData($d, $key);
	}
	return rd_emptyData($key);
}

/** Écrit le fichier (copie .bak de l'ancien, écriture dans un fichier temporaire puis remplacement). */
function rd_write($key, $data) {
	$json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	if ($json === false) return false;
	$file = rd_filePath($key);
	if (is_file($file)) @copy($file, rd_backupPath($key));
	$tmp = rd_dataDir() . '/rondes_' . $key . '.tmp' . getmypid() . '.php';
	if (@file_put_contents($tmp, RD_GUARD . $json) !== false && @rename($tmp, $file)) return true;
	@unlink($tmp);
	return @file_put_contents($file, RD_GUARD . $json, LOCK_EX) !== false;
}

/**
 * Modifie les Rondes d'un concours sous verrou : $fn(&$data) retourne array('ok' => bool, ...).
 * Le fichier n'est réécrit que si 'ok' est vrai.
 */
function rd_update($key, $tourName, $fn) {
	$st = rd_storageStatus();
	if (!$st['ok']) return array('ok' => false, 'error' => $st['message']);
	$lock = @fopen(rd_lockPath($key), 'c');
	if (!$lock) return array('ok' => false, 'error' => "Impossible de verrouiller le fichier des Rondes.");
	if (!flock($lock, LOCK_EX)) {
		fclose($lock);
		return array('ok' => false, 'error' => "Impossible de verrouiller le fichier des Rondes.");
	}
	try {
		$data = rd_load($key);
		$res = $fn($data);
		if (!empty($res['ok'])) {
			$data['rev']++;
			$name = rd_cleanName((string)$tourName);
			if ($name !== '') $data['tourName'] = $name;
			if (!rd_write($key, $data)) $res = array('ok' => false, 'error' => "L'enregistrement du fichier des Rondes a échoué.");
		}
	} finally {
		flock($lock, LOCK_UN);
		fclose($lock);
	}
	return $res;
}

// ── Opérations sur les Rondes (appelées sous verrou par rd_update) ────────────

function rd_findIndex($data, $id) {
	foreach ($data['rondes'] as $i => $r) if ($r['id'] === $id) return $i;
	return -1;
}

function rd_nameTaken($data, $name, $exceptId = '') {
	$k = mb_strtolower($name, 'UTF-8');
	foreach ($data['rondes'] as $r) {
		if ($r['id'] !== $exceptId && mb_strtolower($r['name'], 'UTF-8') === $k) return true;
	}
	return false;
}

/** Nom libre : « Nom », sinon « Nom (2) », « Nom (3) »… */
function rd_uniqueName($data, $name) {
	if (!rd_nameTaken($data, $name)) return $name;
	for ($i = 2; $i < 1000; $i++) {
		$suffix = ' (' . $i . ')';
		$cand = trim(mb_substr($name, 0, RD_NAME_MAX - mb_strlen($suffix, 'UTF-8'), 'UTF-8')) . $suffix;
		if (!rd_nameTaken($data, $cand)) return $cand;
	}
	return $name;
}

/**
 * Crée (sans id) ou modifie (id + rev lue par le poste) une Ronde.
 * 'uniq' : à la création, renomme « Nom (2) » au lieu de refuser un nom déjà pris.
 */
function rd_opSave(&$data, $in) {
	$name = rd_cleanName(isset($in['name']) ? $in['name'] : '');
	if ($name === '') return array('ok' => false, 'error' => 'Donnez un nom à la Ronde.');
	$codes = rd_cleanCodes(isset($in['codes']) ? $in['codes'] : array());
	$id = isset($in['id']) && is_string($in['id']) ? $in['id'] : '';
	$now = rd_now();
	if ($id === '') {
		if (count($data['rondes']) >= RD_MAX_RONDES) {
			return array('ok' => false, 'error' => 'Nombre maximal de Rondes atteint (' . RD_MAX_RONDES . ').');
		}
		if (!empty($in['uniq'])) {
			$name = rd_uniqueName($data, $name);
		} elseif (rd_nameTaken($data, $name)) {
			return array('ok' => false, 'error' => 'Une Ronde s\'appelle déjà « ' . $name . ' ».');
		}
		$r = array('id' => rd_newId(), 'name' => $name, 'codes' => $codes, 'rev' => 1, 'updated' => $now);
		$data['rondes'][] = $r;
		return array('ok' => true, 'id' => $r['id'], 'name' => $name);
	}
	$i = rd_findIndex($data, $id);
	if ($i < 0) {
		return array('ok' => false, 'conflict' => true, 'error' => 'Cette Ronde a été supprimée sur un autre poste : vos modifications n\'ont pas été enregistrées.');
	}
	if (intval(isset($in['rev']) ? $in['rev'] : 0) !== $data['rondes'][$i]['rev']) {
		return array('ok' => false, 'conflict' => true, 'error' => 'La Ronde « ' . $data['rondes'][$i]['name']
			. ' » a été modifiée sur un autre poste pendant votre modification : vos changements n\'ont pas été enregistrés. Rouvrez-la pour les refaire.');
	}
	if (rd_nameTaken($data, $name, $id)) {
		return array('ok' => false, 'error' => 'Une Ronde s\'appelle déjà « ' . $name . ' ».');
	}
	$data['rondes'][$i] = array('id' => $id, 'name' => $name, 'codes' => $codes, 'rev' => $data['rondes'][$i]['rev'] + 1, 'updated' => $now);
	return array('ok' => true, 'id' => $id, 'name' => $name);
}

function rd_opDelete(&$data, $in) {
	$id = isset($in['id']) && is_string($in['id']) ? $in['id'] : '';
	$i = rd_findIndex($data, $id);
	if ($i < 0) return array('ok' => false, 'conflict' => true, 'error' => 'Cette Ronde a déjà été supprimée.');
	if (intval(isset($in['rev']) ? $in['rev'] : 0) !== $data['rondes'][$i]['rev']) {
		return array('ok' => false, 'conflict' => true, 'error' => 'La Ronde « ' . $data['rondes'][$i]['name']
			. ' » a été modifiée sur un autre poste : elle n\'a pas été supprimée. Vérifiez-la avant de recommencer.');
	}
	$name = $data['rondes'][$i]['name'];
	array_splice($data['rondes'], $i, 1);
	return array('ok' => true, 'name' => $name);
}

/** Ajoute des Rondes (fichier exporté ou autre concours) ; les noms déjà pris reçoivent « (2) ». */
function rd_opImport(&$data, $in) {
	$list = isset($in['rondes']) && is_array($in['rondes']) ? $in['rondes'] : array();
	$added = 0;
	$skipped = 0;
	$now = rd_now();
	foreach ($list as $r) {
		$name = rd_cleanName(is_array($r) && isset($r['name']) ? $r['name'] : '');
		if ($name === '' || count($data['rondes']) >= RD_MAX_RONDES) {
			$skipped++;
			continue;
		}
		$data['rondes'][] = array('id' => rd_newId(), 'name' => rd_uniqueName($data, $name),
			'codes' => rd_cleanCodes(isset($r['codes']) ? $r['codes'] : array()), 'rev' => 1, 'updated' => $now);
		$added++;
	}
	if (!$added) return array('ok' => false, 'error' => 'Aucune Ronde valable à importer.');
	return array('ok' => true, 'added' => $added, 'skipped' => $skipped);
}

/** Rondes des autres concours enregistrées sur ce serveur (pour « Reprendre une Ronde »). */
function rd_otherTournaments($key) {
	$out = array();
	$files = glob(rd_dataDir() . '/rondes_*.json.php');
	foreach ($files ? $files : array() as $f) {
		$k = substr(basename($f), 7, -9); // « rondes_ » … « .json.php »
		if ($k === $key || !preg_match('/^[A-Za-z0-9_-]+$/', $k)) continue;
		$d = rd_load($k);
		if (!$d['rondes']) continue;
		$rondes = array();
		foreach ($d['rondes'] as $r) $rondes[] = array('name' => $r['name'], 'codes' => $r['codes']);
		$out[] = array('code' => $k, 'name' => $d['tourName'], 'rondes' => $rondes);
	}
	usort($out, function ($a, $b) { return strcmp($a['code'], $b['code']); });
	return $out;
}

/** Rondes passées dans l'URL du PDF (stockage navigateur) : JSON [{name, codes}]. */
function rd_parseDef($json) {
	$out = array();
	if (!is_string($json) || strlen($json) > 100000) return $out;
	$list = json_decode($json, true);
	if (!is_array($list)) return $out;
	foreach ($list as $r) {
		$name = rd_cleanName(is_array($r) && isset($r['name']) ? $r['name'] : '');
		if ($name === '') continue;
		$out[] = array('id' => '', 'name' => $name, 'codes' => rd_cleanCodes(isset($r['codes']) ? $r['codes'] : array()));
		if (count($out) >= RD_MAX_RONDES) break;
	}
	return $out;
}

// ── Données ianseo (lecture seule) ────────────────────────────────────────────

/** Structures ayant des archers dans le concours : [{code, name, n}]. */
function rd_tourClubs($tourId) {
	$out = array();
	$q = safe_r_sql("SELECT CoCode, CoName, COUNT(EnId) AS n
		FROM Countries INNER JOIN Entries ON EnCountry=CoId AND EnTournament=CoTournament
		WHERE CoTournament=" . intval($tourId) . " AND EnAthlete=1
		GROUP BY CoId, CoCode, CoName ORDER BY CoCode");
	while ($r = safe_fetch($q)) $out[] = array('code' => (string)$r->CoCode, 'name' => (string)$r->CoName, 'n' => intval($r->n));
	safe_free_result($q);
	return $out;
}

/** Le concours a-t-il des épreuves par équipes ? */
function rd_hasTeamEvents($tourId) {
	$q = safe_r_sql("SELECT COUNT(*) AS n FROM Events WHERE EvTournament=" . intval($tourId) . " AND EvTeamEvent=1");
	$r = safe_fetch($q);
	safe_free_result($q);
	return $r && intval($r->n) > 0;
}

/**
 * Classement ianseo limité aux structures de la Ronde ($codes), places renumérotées :
 * nouvelle place = 1 + nombre de participants de la Ronde classés avant par ianseo
 * (les ex-aequo et les départages d'ianseo sont conservés). Sans place (IRM) : inchangé.
 * $cutRank > 0 : seulement les N premières places de la Ronde. Les épreuves vides sont retirées,
 * la ligne « qualifiés » du concours complet n'est pas tracée et la mention « Après N flèches »
 * au-dessus de chaque épreuve n'est pas imprimée. meta['rdCount'] : participants de la Ronde
 * présents dans l'épreuve, avant « Nb places » (non partants DNS exclus).
 */
function rd_filterRank(&$rankData, $codes, $cutRank = 0) {
	$set = array();
	foreach ($codes as $c) $set[(string)$c] = true;
	foreach ($rankData['sections'] as $k => $section) {
		$items = array();
		foreach ($section['items'] as $it) {
			if (isset($it['countryCode']) && isset($set[(string)$it['countryCode']])) $items[] = $it;
		}
		// Ordre d'ianseo conservé ; seulement par sécurité : classés d'abord, par place croissante
		$isRanked = function ($it) { return isset($it['rank']) && is_numeric($it['rank']) && intval($it['rank']) > 0; };
		usort($items, function ($a, $b) use ($isRanked) {
			$ra = $isRanked($a); $rb = $isRanked($b);
			if ($ra !== $rb) return $ra ? -1 : 1;
			return $ra ? intval($a['rank']) - intval($b['rank']) : 0;
		});
		$pos = 0;
		$prevOrig = null;
		$prevNew = 0;
		foreach ($items as $j => $it) {
			if (!$isRanked($it)) continue;
			$pos++;
			$orig = intval($it['rank']);
			if ($orig !== $prevOrig) {
				$prevNew = $pos;
				$prevOrig = $orig;
			}
			$items[$j]['rank'] = $prevNew;
		}
		// Participants de la Ronde présents dans l'épreuve (avant « Nb places ») : non partants (DNS) exclus
		$nPresent = 0;
		foreach ($items as $it) {
			if (!isset($it['irmText']) || $it['irmText'] !== 'DNS') $nPresent++;
		}
		if ($cutRank > 0) {
			$items = array_values(array_filter($items, function ($it) use ($isRanked, $cutRank) {
				return $isRanked($it) && intval($it['rank']) <= $cutRank;
			}));
		}
		if (!$items) {
			unset($rankData['sections'][$k]);
			continue;
		}
		$section['items'] = $items;
		$section['meta']['qualifiedNo'] = 999999;
		$section['meta']['firstQualified'] = 1;
		$section['meta']['printHeader'] = '';    // « Après N flèches » (texte fixé dans ianseo)
		$section['meta']['sesArrows'] = array(); // « Après N flèches » (calculé par départ)
		$section['meta']['rdCount'] = $nPresent; // affiché à droite du titre de l'épreuve (RdResultPDF)
		$rankData['sections'][$k] = $section;
	}
}

/** Noms des structures du concours : code => nom. */
function rd_clubNames($tourId) {
	$out = array();
	$q = safe_r_sql("SELECT CoCode, CoName FROM Countries WHERE CoTournament=" . intval($tourId));
	while ($r = safe_fetch($q)) $out[(string)$r->CoCode] = (string)$r->CoName;
	safe_free_result($q);
	return $out;
}

/** Bandeau titre d'une Ronde en tête de ses résultats. */
function rd_drawTitle($pdf, $title, $subtitle) {
	$m = IanseoPdf::sideMargin;
	$w = $pdf->getPageWidth() - 2 * $m;
	$pdf->SetDefaultColor();
	$pdf->SetFillColor(224, 224, 224);
	$pdf->SetXY($m, $pdf->GetY() + 3);
	$pdf->SetFont($pdf->FontStd, 'B', 14);
	$pdf->Cell($w, 9, $title, 1, 1, 'C', true);
	$pdf->SetFont($pdf->FontStd, '', 8);
	$pdf->SetX($m);
	$pdf->MultiCell($w, 4, $subtitle, 'LRB', 'C', false, 1);
	$pdf->Ln(3);
}

/** Rappel des structures de la Ronde, à la fin de ses résultats (même présentation que la légende ianseo). */
function rd_drawClubs($pdf, $clubs) {
	if (!$clubs) return;
	$m = IanseoPdf::sideMargin;
	$w = $pdf->getPageWidth() - 2 * $m;
	$txt = implode(', ', $clubs);
	$pdf->SetDefaultColor();
	$pdf->SetFillColor(224, 224, 224);
	$pdf->SetFont($pdf->FontStd, '', $pdf->FontSizeHead);
	$h = $pdf->getStringHeight($w, $txt);
	$pdf->SetXY($m, $pdf->GetY() + 5);
	if (!$pdf->SamePage(5 + $h)) $pdf->AddPage();
	$pdf->SetX($m);
	$pdf->SetFont($pdf->FontStd, 'B', $pdf->FontSizeLines);
	$pdf->Cell($w, 5, 'Structures de la Ronde (' . count($clubs) . ')', 1, 1, 'C', true);
	$pdf->SetFont($pdf->FontStd, '', $pdf->FontSizeHead);
	$pdf->SetX($m);
	$pdf->MultiCell($w, 4, $txt, 1, 'L', false, 1);
}

// ── Page Impressions : sous-section « Résultats par Ronde » ───────────────────

function rd_renderSection($tourId, $tourCode, $tourName) {
	$key = rd_fileKey($tourCode, $tourId);
	$st = rd_storageStatus();
	$data = $st['ok'] ? rd_load($key) : rd_emptyData($key);
	$init = array(
		'key' => $key,
		'tourCode' => (string)$tourCode,
		'tourName' => (string)$tourName,
		'storage' => array('ok' => $st['ok'], 'message' => $st['message'], 'path' => $st['ok'] ? '' : $st['path']),
		'canWrite' => hasFullACL(AclQualification, '', AclReadWrite),
		'hasTeams' => rd_hasTeamEvents($tourId),
		'rev' => $data['rev'],
		'rondes' => $data['rondes'],
		'clubs' => rd_tourClubs($tourId),
		'urls' => array('ajax' => 'AjaxRonde.php', 'pdf' => 'PrnRonde.php', 'pdfImg' => '../../../Common/Images/pdf.gif'),
	);
	$js = 'PrnRonde.js?v=' . @filemtime(__DIR__ . '/PrnRonde.js');
	// Sous-section repliée par défaut (un clic sur son titre la déplie)
	$h = '<tr class="acc-header collapsed"><th class="SubTitle">Résultats par Ronde</th></tr>';
	$h .= '<tr class="acc-body collapsed"><td style="padding:10px 14px">';
	$h .= '<style>
.rd-app { text-align:left; }
.rd-msg { margin:0 0 8px; padding:6px 10px; border-radius:4px; font-size:0.9em; }
.rd-msg.ok { background:#e6f4ea; border:1px solid #9bc9a6; color:#1e5631; }
.rd-msg.err { background:#fdecea; border:1px solid #e3a5a0; color:#8a1c14; }
.rd-msg.warn { background:#fff4e0; border:1px solid #e0b060; color:#6b4500; }
.rd-tab { width:100%; border-collapse:collapse; margin-bottom:8px; }
.rd-tab th { background:#dce8f5; font-size:0.85em; padding:5px 6px; border:1px solid #b8c8da; }
.rd-tab td { border:1px solid #c8d4e2; padding:4px 6px; font-size:0.9em; background:#fff; text-align:center; }
.rd-tab td.rd-name { text-align:left; font-weight:bold; }
.rd-tab tr.rd-editing td { background:#fff6d6; }
.rd-tab small { color:#777; font-weight:normal; }
.rd-act a { margin:0 4px; color:#0a58ca; text-decoration:underline; cursor:pointer; white-space:nowrap; }
.rd-act a.rd-del { color:#b02a37; }
.rd-bar { display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin:6px 0 10px; font-size:0.9em; }
.rd-bar .rd-sp { flex:1; }
.rd-editor { border:2px solid #d4a017; border-radius:6px; padding:8px 10px; background:#fffdf5; margin-bottom:8px; }
.rd-editor h4 { margin:0 0 8px; font-size:0.95em; color:#6b5200; }
.rd-box { border:1px solid #9bb; border-radius:4px; background:#fff; overflow:auto; max-height:360px; padding:4px 8px; }
.rd-dep { margin:4px 0 6px; }
.rd-dep-h { font-weight:bold; font-size:0.85em; color:#234; border-bottom:1px solid #cdd; padding:3px 0; display:flex; justify-content:space-between; }
.rd-dep-h a { font-weight:normal; color:#0a58ca; text-decoration:underline; cursor:pointer; margin-left:10px; }
.rd-clubs { display:grid; grid-template-columns:repeat(4, 1fr); gap:1px 10px; padding-top:3px; }
.rd-clubs label { font-size:0.84em; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; padding:1px 2px; border-radius:3px; cursor:pointer; }
.rd-clubs label.on { background:#e3f0ff; }
.rd-clubs small { color:#777; }
.rd-sum { margin:8px 0 2px; font-size:0.9em; }
.rd-dirty { color:#b26a00; font-size:0.85em; margin-left:8px; }
.rd-others { border:1px solid #9bb; border-radius:6px; padding:8px 10px; background:#f7fbff; margin-bottom:8px; font-size:0.9em; }
.rd-others li { margin:2px 0; }
</style>';
	$h .= '<div id="rdApp" class="rd-app"></div>';
	$h .= '<script>window.RD_INIT=' . json_encode($init, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . ';</script>';
	$h .= '<script src="' . htmlspecialchars($js, ENT_QUOTES, 'UTF-8') . '"></script>';
	$h .= '</td></tr>';
	return $h;
}
