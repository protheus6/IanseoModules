<?php
/**
 * VideoDirector - Nettoyage et validation des éléments avant enregistrement (enregistrements unitaires et import), et enregistrement des images.
 */
/**
 * Ne garde que les caractères autorisés dans un identifiant (lettres, chiffres, _ et -).
 *
 * @param mixed $s
 * @return string
 */
function vd_clean_id($s) { return substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$s), 0, 27); }
/**
 * Génère un nouvel identifiant unique avec un préfixe.
 *
 * @param string $prefix
 * @return string
 */
function vd_new_id($prefix) { return $prefix . '_' . base_convert((string)vd_now_ms(), 10, 36) . substr(md5(uniqid('', true)), 0, 3); }
/**
 * Valide une couleur hexadécimale ; chaîne vide si invalide.
 *
 * @param mixed $c
 * @return string
 */
function vd_san_color($c) { $c = trim((string)$c); return preg_match('/^#[0-9a-fA-F]{3,8}$/', $c) ? $c : ''; }
/**
 * Valide une adresse d'image : refuse les schémas dangereux (javascript, data, vbscript) et les adresses trop longues.
 *
 * @param mixed $u
 * @return string
 */
function vd_san_url($u) { $u = trim((string)$u); return (preg_match('/^(javascript|data|vbscript):/i', $u) || strlen($u) > 500) ? '' : $u; }
/**
 * Renvoie la valeur si elle fait partie de la liste, sinon la valeur par défaut.
 *
 * @param mixed $v
 * @param array $list
 * @param mixed $def
 * @return mixed
 */
function vd_san_pick($v, $list, $def) { return in_array($v, $list, true) ? $v : $def; }

/**
 * Nettoie un thème brut (variables complétées par les valeurs par défaut).
 *
 * @param mixed $t
 * @return array|null
 */
function vd_san_theme($t) {
    if (!is_array($t)) return null;
    $id = vd_clean_id($t['id'] ?? '');
    if ($id === '') $id = vd_new_id('theme');
    $vars = array_merge(vd_default_theme()['vars'], is_array($t['vars'] ?? null) ? $t['vars'] : array());
    return array('id' => $id, 'name' => mb_substr(trim((string)($t['name'] ?? 'Thème')), 0, 60), 'vars' => $vars);
}

/**
 * Nettoie une scène brute : nom, boucle, cadre et pas (widget, options, durée, transition).
 *
 * @param mixed $scene
 * @return array|null
 */
function vd_san_scene($scene) {
    if (!is_array($scene)) return null;
    $id = vd_clean_id($scene['id'] ?? '');
    if ($id === '') $id = vd_new_id('scene');
    $steps = array();
    foreach (($scene['steps'] ?? array()) as $st) {
        if (!is_array($st)) continue;
        $sid = vd_clean_id($st['id'] ?? '');
        if ($sid === '') $sid = vd_new_id('st');
        $steps[] = array(
            'id' => $sid,
            'widget' => vd_clean_id($st['widget'] ?? 'display'),
            'options' => (isset($st['options']) && is_array($st['options'])) ? $st['options'] : new stdClass(),
            'enabled' => (!isset($st['enabled']) || !empty($st['enabled'])),
            'until_end' => !empty($st['until_end']),
            'duration' => max(0, (float)($st['duration'] ?? 10)),
            'transition' => vd_clean_id($st['transition'] ?? 'fade'),
            'transition_ms' => max(0, min(5000, (int)($st['transition_ms'] ?? 700))),
        );
    }
    return array(
        'id' => $id,
        'name' => mb_substr(trim((string)($scene['name'] ?? 'Scène')), 0, 80),
        'loop' => !empty($scene['loop']),
        'frame' => array('tl' => !empty($scene['frame']['tl']), 'tr' => !empty($scene['frame']['tr']), 'b' => !empty($scene['frame']['b'])),
        'steps' => $steps,
    );
}

/**
 * Nettoie un bandeau prédéfini : texte, position, couleurs, taille, défilement, avec bornes sur les valeurs numériques.
 *
 * @param mixed $b
 * @return array|null
 */
function vd_san_banner($b) {
    if (!is_array($b)) return null;
    $id = vd_clean_id($b['id'] ?? '');
    if ($id === '') $id = vd_new_id('ban');
    return array(
        'id' => $id,
        'name' => mb_substr(trim((string)($b['name'] ?? 'Bandeau')), 0, 80),
        'text' => mb_substr((string)($b['text'] ?? ''), 0, 500),
        'position' => vd_san_pick($b['position'] ?? 'bottom', array('bottom', 'middle', 'top', 'full'), 'bottom'),
        'bg_color' => vd_san_color($b['bg_color'] ?? ''),
        'bg_opacity' => max(0.1, min(1, (float)($b['bg_opacity'] ?? 1))),
        'pattern' => vd_san_pick($b['pattern'] ?? '', array('', 'diag', 'diag2', 'diagf', 'vert', 'horiz', 'check', 'dots', 'chev', 'diam', 'grid', 'cross', 'tri', 'wave'), ''),
        'pattern_color' => vd_san_color($b['pattern_color'] ?? '') ?: '#111111',
        'pattern_plate' => !empty($b['pattern_plate']),
        'pattern_size' => max(6, min(120, (int)($b['pattern_size'] ?? 24))),
        'text_color' => vd_san_color($b['text_color'] ?? '') ?: '#111111',
        'font_size' => max(24, min(120, (int)($b['font_size'] ?? 52))),
        'bold' => !empty($b['bold']),
        'uppercase' => !empty($b['uppercase']),
        'align' => vd_san_pick($b['align'] ?? 'center', array('left', 'center', 'right'), 'center'),
        'pad_y' => max(4, min(80, (int)($b['pad_y'] ?? 18))),
        'scroll' => !empty($b['scroll']),
        'scroll_speed' => max(40, min(500, (int)($b['scroll_speed'] ?? 160))),
    );
}

/**
 * Nettoie un preset : un nom et une liste « écran (numéro ou « others » = tous les autres) → scène (ou « __blank » = page noire) ».
 *
 * @param mixed $p
 * @return array|null
 */
function vd_san_preset($p) {
    if (!is_array($p)) return null;
    $id = vd_clean_id($p['id'] ?? '');
    if ($id === '') $id = vd_new_id('pre');
    $entries = array(); $seen = array();
    foreach ((is_array($p['entries'] ?? null) ? $p['entries'] : array()) as $e) {
        if (!is_array($e)) continue;
        $scr = (string)($e['screen'] ?? '');
        $scr = ($scr === 'others') ? 'others' : (string)(int)$scr;
        if ($scr === '0' || isset($seen[$scr])) continue;
        $sc = (string)($e['scene'] ?? '');
        $sc = ($sc === '__blank') ? '__blank' : vd_clean_id($sc);
        if ($sc === '') continue;
        $seen[$scr] = true;
        $entries[] = array('screen' => $scr, 'scene' => $sc);
    }
    return array('id' => $id, 'name' => mb_substr(trim((string)($p['name'] ?? 'Preset')), 0, 80), 'entries' => $entries);
}

/**
 * Nettoie un affichage personnalisé : fond, panneau et blocs (titre, texte, image, espace).
 *
 * @param mixed $d
 * @return array|null
 */
function vd_san_display($d) {
    if (!is_array($d)) return null;
    $id = vd_clean_id($d['id'] ?? '');
    if ($id === '') $id = vd_new_id('disp');
    $blocks = array();
    foreach (($d['blocks'] ?? array()) as $b) {
        if (!is_array($b)) continue;
        $t = vd_san_pick($b['type'] ?? '', array('title', 'text', 'image', 'spacer'), '');
        if ($t === '') continue;
        $nb = array('type' => $t, 'align' => vd_san_pick($b['align'] ?? 'center', array('left', 'center', 'right'), 'center'));
        if ($t === 'title' || $t === 'text') {
            $nb['text'] = mb_substr((string)($b['text'] ?? ''), 0, 4000);
            $nb['size'] = vd_san_pick($b['size'] ?? 'm', array('s', 'm', 'l', 'xl'), 'm');
            $nb['color'] = vd_san_color($b['color'] ?? '');
            $nb['bold'] = !empty($b['bold']);
        } elseif ($t === 'image') {
            $nb['src'] = vd_san_pick($b['src'] ?? 'url', array('url', 'theme', 'ianseo_L', 'ianseo_R', 'ianseo_B', 'media'), 'url');
            $nb['url'] = vd_san_url($b['url'] ?? '');
            $nb['media'] = preg_match('/^[a-f0-9]{16}\.(png|jpg|gif|webp|svg)$/', (string)($b['media'] ?? '')) ? $b['media'] : '';
            $nb['height'] = max(20, min(900, (int)($b['height'] ?? 300)));
        } else {
            $nb['height'] = max(0, min(600, (int)($b['height'] ?? 40)));
        }
        $blocks[] = $nb;
        if (count($blocks) >= 40) break;
    }
    return array(
        'id' => $id,
        'name' => mb_substr(trim((string)($d['name'] ?? 'Affichage')), 0, 80),
        'bg_color' => vd_san_color($d['bg_color'] ?? ''),
        'bg_image' => vd_san_url($d['bg_image'] ?? ''),
        'panel' => !empty($d['panel']),
        'valign' => vd_san_pick($d['valign'] ?? 'center', array('top', 'center', 'bottom'), 'center'),
        'blocks' => $blocks,
    );
}

/**
 * Ajoute un élément à l'état ou remplace celui qui a le même identifiant.
 *
 * @param array $s état (par référence)
 * @param string $kind type d'élément
 * @param array $new élément nettoyé
 */
function vd_put(&$s, $kind, $new) {
    if (!isset($s[$kind])) $s[$kind] = array();
    $i = vd_find($s[$kind], $new['id']);
    if ($i >= 0) vd_guard_default($s, $kind, $new['id']);
    if ($i >= 0) $s[$kind][$i] = $new; else $s[$kind][] = $new;
}

/**
 * Enregistre une image reçue en data URL dans data/media/ sous le nom de son empreinte ; refuse les formats inconnus, les images illisibles ou trop lourdes (3 Mo) et les SVG contenant un script.
 *
 * @param string $data data URL base64
 * @return string nom du fichier
 * @throws Exception si l'image est refusée
 */
function vd_store_media($data) {
    $data = (string)$data;
    if (!preg_match('#^data:image/(png|jpeg|gif|webp|svg\+xml);base64,#', $data, $m)) throw new Exception('format d\'image non pris en charge (PNG, JPG, GIF, WEBP, SVG)');
    $bin = base64_decode(substr($data, strpos($data, ',') + 1), true);
    if ($bin === false || $bin === '' || strlen($bin) > 3 * 1024 * 1024) throw new Exception('image invalide ou trop lourde (3 Mo maximum)');
    $ext = array('png' => 'png', 'jpeg' => 'jpg', 'gif' => 'gif', 'webp' => 'webp', 'svg+xml' => 'svg');
    $e = $ext[$m[1]];
    if ($e === 'svg' && (stripos($bin, '<script') !== false || stripos($bin, 'onload') !== false)) throw new Exception('SVG non autorisé (script détecté)');
    if ($e !== 'svg' && !@getimagesizefromstring($bin)) throw new Exception('fichier image illisible');
    $dir = vd_data_dir() . '/media';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $name = substr(md5($bin), 0, 16) . '.' . $e;
    file_put_contents($dir . '/' . $name, $bin);
    return $name;
}
