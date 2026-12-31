<?php
/**
 * VideoDirector - Bibliothèque du module : stockage des éléments (un fichier JSON chacun dans data/), état de la régie, calcul du pas courant d'un écran et commandes de pilotage.
 */
/**
 * Dossier des données du module (créé au besoin).
 *
 * @return string chemin absolu
 */
function vd_data_dir() {
    $d = dirname(__DIR__) . '/data';
    if (!is_dir($d)) @mkdir($d, 0775, true);
    return $d;
}

/**
 * Heure serveur courante en millisecondes.
 *
 * @return int
 */
function vd_now_ms() {
    return (int)round(microtime(true) * 1000);
}

/**
 * Thème par défaut (Bleu classique) : toutes les variables de style avec leur valeur initiale.
 *
 * @return array
 */
function vd_default_theme() {
    return array(
        'id' => 'default',
        'name' => 'Bleu classique',
        'vars' => array(
            'bg' => '#0b1d33',
            'bg_image' => '',
            'logo' => '',
            'logo_opacity' => 0.12,
            'panel' => '#10568c',
            'panel_opacity' => 0.88,
            'panel_text' => '#ffffff',
            'text' => '#ffffff',
            'accent' => '#f5b301',
            'win' => '#ffffff',
            'cut' => '#ff5a4d',
            'lose_opacity' => 0.5,
            'font' => '"Titillium Web","Segoe UI",Arial,sans-serif',
            'title_weight' => 300,
            'radius' => 0,
            'frame_tl_h' => 110,
            'frame_tr_h' => 110,
            'frame_b_h' => 100,
        ),
    );
}

/**
 * Dossier de la configuration par défaut (même structure que data/), fourni avec le module.
 *
 * @return string chemin absolu
 */
function vd_default_dir() { return dirname(__DIR__) . '/default'; }

/**
 * Configuration minimale de secours, utilisée si le dossier default/ est absent : un thème, aucune scène et un écran.
 *
 * @return array
 */
function vd_builtin_state() {
    return array(
        'rev' => 1,
        'tour_id' => 0,
        'themes' => array(vd_default_theme()),
        'scenes' => array(),
        'displays' => array(),
        'banners' => array(),
        'presets' => array(),
        'screens' => array(
            array(
                'id' => 1, 'name' => 'Écran 1', 'theme_id' => 'default', 'scene_id' => '',
                'started_at' => 0, 'base' => 0, 'hold' => null, 'refresh_token' => 0, 'overlays' => array(),
            ),
        ),
    );
}

/**
 * Types d'éléments stockés, chacun dans son sous-dossier de data/.
 *
 * @return string[]
 */
function vd_kinds() { return array('themes', 'scenes', 'displays', 'banners', 'screens', 'presets'); }

/**
 * Nom de fichier sûr correspondant à un identifiant d'élément.
 *
 * @param string|int $id
 * @return string
 */
function vd_file_id($id) { return preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$id); }

/**
 * Écrit un fichier de façon atomique (fichier temporaire puis renommage).
 *
 * @param string $path destination
 * @param string $data contenu
 */
function vd_write_atomic($path, $data) {
    $tmp = $path . '.tmp' . getmypid();
    file_put_contents($tmp, $data);
    if (!@rename($tmp, $path)) { @unlink($path); rename($tmp, $path); }
}

/**
 * Encode une valeur en JSON lisible (indenté, accents et barres non échappés).
 *
 * @param mixed $v
 * @return string
 */
function vd_json($v) { return json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }

/**
 * Normalise un élément lu ou écrit : les options d'un pas vide restent un objet JSON {} et non un tableau [].
 *
 * @param string $kind type d'élément
 * @param array $it élément
 * @return array
 */
function vd_norm_item($kind, $it) {
    if ($kind === 'scenes') {
        foreach (($it['steps'] ?? array()) as $i => $st) {
            if (!isset($st['options']) || (is_array($st['options']) && !$st['options'])) $it['steps'][$i]['options'] = new stdClass();
        }
    }
    return $it;
}

/**
 * Lit les éléments d'un dossier (un fichier JSON chacun, dans l'ordre mémorisé dans meta.json) : data/ pour les écrans et l'ancien stockage, default/ pour la configuration par défaut.
 *
 * @param string|null $dir dossier à lire (data/ par défaut)
 * @param string[]|null $only types à lire (tous par défaut)
 * @return array|null l'état, ou null si le stockage n'existe pas encore
 */
function vd_files_read($dir = null, $only = null) {
    if ($dir === null) $dir = vd_data_dir();
    $meta = json_decode((string)@file_get_contents($dir . '/meta.json'), true);
    if (!is_array($meta)) return null;
    $s = array('rev' => (int)($meta['rev'] ?? 0), 'tour_id' => (int)($meta['tour_id'] ?? 0));
    foreach (vd_kinds() as $k) {
        if ($only !== null && !in_array($k, $only, true)) continue;
        $items = array();
        foreach (glob($dir . '/' . $k . '/*.json') ?: array() as $p) {
            $it = json_decode((string)@file_get_contents($p), true);
            if (is_array($it) && isset($it['id'])) $items[(string)$it['id']] = vd_norm_item($k, $it);
        }
        $out = array();
        foreach (($meta['order'][$k] ?? array()) as $id) if (isset($items[(string)$id])) { $out[] = $items[(string)$id]; unset($items[(string)$id]); }
        foreach ($items as $it) $out[] = $it;
        $s[$k] = $out;
    }
    return $s;
}

/**
 * Copie les images du dossier default/media/ dans data/media/ (sans écraser les images existantes).
 */
function vd_copy_default_media() {
    $src = vd_default_dir() . '/media';
    if (!is_dir($src)) return;
    $dst = vd_data_dir() . '/media';
    if (!is_dir($dst)) @mkdir($dst, 0775, true);
    foreach (glob($src . '/*') ?: array() as $p) {
        if (is_file($p) && !is_file($dst . '/' . basename($p))) @copy($p, $dst . '/' . basename($p));
    }
}

/**
 * Remplace les types d'éléments donnés par ceux de la configuration par défaut, puis corrige les références des écrans (thème ou scène disparus).
 *
 * @param array $s état (par référence)
 * @param string[] $kinds types à réinitialiser (themes, scenes, displays, banners, screens)
 */
function vd_reset_kinds(&$s, $kinds) {
    $def = vd_default_state();
    foreach ($kinds as $k) $s[$k] = $def[$k];
    foreach ($s['screens'] as &$scr) {
        if (vd_find($s['themes'], $scr['theme_id']) < 0) $scr['theme_id'] = $s['themes'][0]['id'];
        if ($scr['scene_id'] !== '' && vd_find($s['scenes'], $scr['scene_id']) < 0) { $scr['scene_id'] = ''; $scr['hold'] = null; }
    }
    unset($scr);
}

/**
 * Codes des types d'éléments stockés dans la table ModulesParameters (paramètre « code.identifiant », 30 caractères au plus).
 *
 * @return array type => code sur 2 lettres
 */
function vd_db_codes() { return array('themes' => 'th', 'scenes' => 'sc', 'displays' => 'di', 'banners' => 'ba', 'presets' => 'pr'); }

/**
 * Nom du paramètre ModulesParameters d'un élément.
 *
 * @param string $code code du type
 * @param string|int $id identifiant de l'élément
 * @return string
 */
function vd_db_param($code, $id) { return substr($code . '.' . vd_file_id($id), 0, 30); }

/**
 * Encode un élément pour la table : JSON compact en ASCII, sans le marqueur « default ».
 *
 * @param string $kind type d'élément
 * @param array $it élément
 * @return string
 */
function vd_db_json($kind, $it) {
    unset($it['default']);
    return json_encode(vd_norm_item($kind, $it), JSON_UNESCAPED_SLASHES);
}

/**
 * Écrit (ou remplace) un paramètre du module pour un concours.
 *
 * @param int $tour concours
 * @param string $param nom du paramètre
 * @param string $value valeur (JSON)
 */
function vd_db_put($tour, $param, $value) {
    safe_w_sql("INSERT INTO ModulesParameters (MpModule, MpParameter, MpTournament, MpValue) VALUES ('VideoDirector', " . StrSafe_DB($param) . ", " . (int)$tour . ", " . StrSafe_DB($value) . ") ON DUPLICATE KEY UPDATE MpValue=VALUES(MpValue)");
}

/**
 * Supprime un paramètre du module pour un concours.
 *
 * @param int $tour concours
 * @param string $param nom du paramètre
 */
function vd_db_del($tour, $param) {
    safe_w_sql("DELETE FROM ModulesParameters WHERE MpModule='VideoDirector' AND MpTournament=" . (int)$tour . " AND MpParameter=" . StrSafe_DB($param));
}

/**
 * Lit les éléments personnalisés d'un concours dans ModulesParameters.
 *
 * @param int $tour concours
 * @return array ['items' => type => [id => élément], 'order' => type => [ids]]
 */
function vd_db_read($tour) {
    $codes = array_flip(vd_db_codes());
    $out = array('items' => array(), 'order' => array());
    $q = safe_r_sql("SELECT MpParameter, MpValue FROM ModulesParameters WHERE MpModule='VideoDirector' AND MpTournament=" . (int)$tour);
    while ($r = safe_fetch($q)) {
        $p = (string)$r->MpParameter;
        $v = json_decode((string)$r->MpValue, true);
        if (!is_array($v)) continue;
        if (strncmp($p, 'o.', 2) === 0) {
            $k = $codes[substr($p, 2)] ?? null;
            if ($k) $out['order'][$k] = array_map('strval', $v);
            continue;
        }
        $k = $codes[substr($p, 0, 2)] ?? null;
        if ($k && substr($p, 2, 1) === '.' && isset($v['id'])) $out['items'][$k][(string)$v['id']] = vd_norm_item($k, $v);
    }
    return $out;
}

/**
 * Contenu du dossier default/ (lecture seule, mémorisé pour la durée de la requête).
 *
 * @return array type => liste d'éléments
 */
function vd_defaults($reset = false) {
    static $d = null;
    if ($reset) $d = null;
    if ($d === null) $d = vd_files_read(vd_default_dir()) ?: array();
    return $d;
}

/**
 * Indique si le mode développeur est actif : le fichier default/.dev existe (il n'est pas versionné) et le dossier default/ est inscriptible. Ce mode permet de publier un élément personnalisé dans default/.
 *
 * @return bool
 */
function vd_dev_mode() { return is_file(vd_default_dir() . '/.dev') && is_writable(vd_default_dir()); }

/**
 * Mode développeur : si l'élément enregistré est actuellement un Default, l'écrit directement dans default/ (au lieu de refuser).
 *
 * @param string $kind type d'élément
 * @param array $new élément nettoyé
 * @return bool true si l'élément a été écrit dans default/
 */
function vd_dev_save_default($kind, $new) {
    if (!vd_dev_mode() || !in_array($kind, vd_dev_kinds(), true)) return false;
    $cur = vd_load();
    $i = vd_find($cur[$kind] ?? array(), $new['id']);
    if ($i < 0 || empty($cur[$kind][$i]['default'])) return false;
    vd_dev_publish($kind, $new);
    vd_defaults(true);
    return true;
}

/**
 * Types d'éléments qui peuvent être publiés dans default/ (les écrans n'en font pas partie).
 *
 * @return string[]
 */
function vd_dev_kinds() { return array('themes', 'scenes', 'displays', 'banners', 'presets'); }

/**
 * Publie un élément dans default/ : écrit son fichier JSON (en remplaçant celui de même identifiant s'il existe), l'ajoute à l'ordre de meta.json et copie ses images dans default/media/.
 *
 * @param string $kind type d'élément
 * @param array $it élément
 * @throws Exception si le mode développeur est inactif ou le type refusé
 */
function vd_dev_publish($kind, $it) {
    if (!vd_dev_mode()) throw new Exception('mode développeur inactif (fichier default/.dev absent)');
    if (!in_array($kind, vd_dev_kinds(), true)) throw new Exception('type non publiable');
    $bases = array(vd_default_dir());
    /* le fichier .dev peut contenir le chemin du dossier default/ du dépôt git : la publication y est recopiée aussi */
    $extra = trim((string)@file_get_contents(vd_default_dir() . '/.dev'));
    if ($extra !== '' && is_dir($extra) && is_writable($extra) && realpath($extra) !== realpath(vd_default_dir())) $bases[] = $extra;
    foreach ($bases as $b) vd_dev_publish_to($b, $kind, $it);
}

/**
 * Écrit un élément dans un dossier default/ donné (voir vd_dev_publish).
 *
 * @param string $base dossier default/ cible
 * @param string $kind type d'élément
 * @param array $it élément
 */
function vd_dev_publish_to($base, $kind, $it) {
    unset($it['default']);
    $it = vd_norm_item($kind, $it);
    $id = (string)$it['id'];
    $dir = $base . '/' . $kind;
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $file = null;
    foreach (glob($dir . '/*.json') ?: array() as $p) {
        $x = json_decode((string)@file_get_contents($p), true);
        if (is_array($x) && (string)($x['id'] ?? '') === $id) { $file = $p; break; }
    }
    if ($file === null) $file = $dir . '/' . vd_file_id($id) . '.json';
    vd_write_atomic($file, vd_json($it) . "\n");

    $mp = $base . '/meta.json';
    $meta = json_decode((string)@file_get_contents($mp), true);
    if (!is_array($meta)) $meta = array('rev' => 1, 'tour_id' => 0);
    $ord = array_map('strval', $meta['order'][$kind] ?? array());
    if (!in_array($id, $ord, true)) { $ord[] = $id; $meta['order'][$kind] = $ord; vd_write_atomic($mp, vd_json($meta) . "\n"); }

    preg_match_all('/[a-f0-9]{16}\.(?:png|jpg|gif|webp|svg)/', json_encode($it), $mm);
    $md = $base . '/media';
    foreach (array_unique($mm[0]) as $f) {
        $src = vd_data_dir() . '/media/' . $f;
        if (!is_file($src) || is_file($md . '/' . $f)) continue;
        if (!is_dir($md)) @mkdir($md, 0775, true);
        @copy($src, $md . '/' . $f);
    }
}

/**
 * Fusionne les éléments Default (marqués « default ») et les éléments personnalisés : un élément personnalisé de même identifiant remplace le Default.
 *
 * @param array $def éléments du dossier default/
 * @param array $cust éléments personnalisés (id => élément)
 * @param string[] $order ordre des éléments personnalisés
 * @return array
 */
function vd_merge_kind($def, $cust, $order) {
    $out = array();
    foreach ($def as $d) {
        $id = (string)$d['id'];
        if (isset($cust[$id])) { $out[] = $cust[$id]; unset($cust[$id]); } else { $d['default'] = true; $out[] = $d; }
    }
    foreach ($order as $id) if (isset($cust[$id])) { $out[] = $cust[$id]; unset($cust[$id]); }
    foreach ($cust as $it) $out[] = $it;
    return $out;
}

/**
 * Lit l'état : écrans et révision dans data/, éléments Default dans default/, éléments personnalisés du concours actif dans ModulesParameters.
 *
 * @return array|null l'état, ou null si le stockage n'existe pas encore
 */
function vd_store_read() {
    $dir = vd_data_dir();
    $meta = json_decode((string)@file_get_contents($dir . '/meta.json'), true);
    if (!is_array($meta)) return null;
    if (empty($meta['storage'])) {
        vd_migrate();
        $meta = json_decode((string)@file_get_contents($dir . '/meta.json'), true);
        if (!is_array($meta)) return null;
    }
    $s = array('rev' => (int)($meta['rev'] ?? 0), 'tour_id' => (int)($meta['tour_id'] ?? 0));
    $f = vd_files_read($dir, array('screens'));
    $s['screens'] = $f['screens'];
    $defs = vd_defaults();
    $db = vd_db_read($s['tour_id']);
    foreach (vd_db_codes() as $k => $c) $s[$k] = vd_merge_kind($defs[$k] ?? array(), $db['items'][$k] ?? array(), $db['order'][$k] ?? array());
    if (empty($s['themes'])) { $t = vd_default_theme(); $t['default'] = true; $s['themes'] = array($t); }
    return $s;
}

/**
 * Écrit l'état : écrans en fichiers (seuls les fichiers modifiés sont réécrits), éléments personnalisés dans ModulesParameters (seules les différences), meta.json en dernier.
 *
 * @param array $s nouvel état
 * @param array $before état précédent, pour ne réécrire que les différences
 * @param bool $withItems false pour ne pas toucher aux éléments personnalisés (changement de concours)
 */
function vd_store_write($s, $before, $withItems = true) {
    $dir = vd_data_dir();
    $order = array();
    $k = 'screens';
    $kd = $dir . '/' . $k;
    if (!is_dir($kd)) @mkdir($kd, 0775, true);
    $old = array();
    foreach (($before[$k] ?? array()) as $it) $old[(string)$it['id']] = vd_json(vd_norm_item($k, $it));
    $keep = array(); $order[$k] = array();
    foreach (($s[$k] ?? array()) as $it) {
        $id = (string)$it['id'];
        $order[$k][] = $id;
        $keep[vd_file_id($id) . '.json'] = true;
        $j = vd_json(vd_norm_item($k, $it));
        if (!isset($old[$id]) || $old[$id] !== $j || !is_file($kd . '/' . vd_file_id($id) . '.json')) vd_write_atomic($kd . '/' . vd_file_id($id) . '.json', $j);
    }
    foreach (glob($kd . '/*.json') ?: array() as $p) if (!isset($keep[basename($p)])) @unlink($p);

    if ($withItems) {
        $tour = (int)($s['tour_id'] ?? 0);
        foreach (vd_db_codes() as $kind => $c) {
            $old = array();
            foreach (($before[$kind] ?? array()) as $it) if (empty($it['default'])) $old[(string)$it['id']] = vd_db_json($kind, $it);
            $ids = array();
            foreach (($s[$kind] ?? array()) as $it) {
                if (!empty($it['default'])) continue;
                $id = (string)$it['id'];
                $ids[] = $id;
                $j = vd_db_json($kind, $it);
                if (!isset($old[$id]) || $old[$id] !== $j) vd_db_put($tour, vd_db_param($c, $id), $j);
            }
            foreach ($old as $id => $j) if (!in_array((string)$id, $ids, true)) vd_db_del($tour, vd_db_param($c, $id));
            if ($ids !== array_map('strval', array_keys($old))) {
                if ($ids) vd_db_put($tour, 'o.' . $c, json_encode($ids)); else vd_db_del($tour, 'o.' . $c);
            }
        }
    }
    $meta = array('rev' => (int)($s['rev'] ?? 0), 'tour_id' => (int)($s['tour_id'] ?? 0), 'storage' => 'db', 'order' => $order);
    vd_write_atomic($dir . '/meta.json', vd_json($meta));
}

/**
 * Migration unique de l'ancien stockage (un fichier JSON par élément dans data/) : les éléments différents du dossier default/ passent dans ModulesParameters pour le concours actif, les anciens dossiers sont déplacés dans data/_migre_fichiers/.
 */
function vd_migrate() {
    $dir = vd_data_dir();
    $lock = fopen($dir . '/.lock', 'c');
    if (!$lock) return;
    flock($lock, LOCK_EX);
    $meta = json_decode((string)@file_get_contents($dir . '/meta.json'), true);
    if (is_array($meta) && empty($meta['storage'])) {
        $old = vd_files_read($dir);
        $defs = vd_defaults();
        $tour = (int)($old['tour_id'] ?? 0);
        foreach (vd_db_codes() as $k => $c) {
            $dmap = array();
            foreach (($defs[$k] ?? array()) as $d) $dmap[(string)$d['id']] = vd_db_json($k, $d);
            $ids = array();
            foreach (($old[$k] ?? array()) as $it) {
                $id = (string)$it['id'];
                if (isset($dmap[$id]) && $dmap[$id] === vd_db_json($k, $it)) continue;
                vd_db_put($tour, vd_db_param($c, $id), vd_db_json($k, $it));
                $ids[] = $id;
            }
            if ($ids) vd_db_put($tour, 'o.' . $c, json_encode($ids));
        }
        $bk = $dir . '/_migre_fichiers';
        if (!is_dir($bk)) @mkdir($bk, 0775, true);
        foreach (array_keys(vd_db_codes()) as $k) if (is_dir($dir . '/' . $k)) @rename($dir . '/' . $k, $bk . '/' . $k);
        $meta['storage'] = 'db';
        $meta['order'] = array('screens' => $meta['order']['screens'] ?? array());
        vd_write_atomic($dir . '/meta.json', vd_json($meta));
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}

/**
 * Indique si un élément est un élément Default (lecture seule).
 *
 * @param array $s état
 * @param string $kind type d'élément
 * @param string|int $id identifiant
 * @return bool
 */
function vd_is_default($s, $kind, $id) {
    $i = vd_find($s[$kind] ?? array(), $id);
    return $i >= 0 && !empty($s[$kind][$i]['default']);
}

/**
 * Refuse la modification ou la suppression d'un élément Default.
 *
 * @param array $s état
 * @param string $kind type d'élément
 * @param string|int $id identifiant
 * @throws Exception si l'élément est un Default
 */
function vd_guard_default($s, $kind, $id) {
    if (vd_is_default($s, $kind, $id)) throw new Exception('élément Default en lecture seule : dupliquez-le pour le personnaliser');
}

/**
 * Corrige les références des écrans vers un thème ou une scène qui n'existent plus (après un changement de concours par exemple).
 *
 * @param array $s état (par référence)
 * @return bool true si un écran a été modifié
 */
function vd_fix_refs(&$s) {
    $ch = false;
    foreach ($s['screens'] as &$scr) {
        if (vd_find($s['themes'], $scr['theme_id']) < 0) { $scr['theme_id'] = $s['themes'][0]['id']; $ch = true; }
        if ($scr['scene_id'] !== '' && vd_find($s['scenes'], $scr['scene_id']) < 0) { $scr['scene_id'] = ''; $scr['hold'] = null; $ch = true; }
    }
    unset($scr);
    return $ch;
}

/**
 * Configuration initiale de la régie : les éléments Default (marqués « default ») et les écrans du dossier default/ ; à défaut, un thème et un écran.
 *
 * @return array
 */
function vd_default_state() {
    $d = vd_defaults();
    $s = array('rev' => 1, 'tour_id' => 0);
    foreach (vd_db_codes() as $k => $c) {
        $s[$k] = array();
        foreach (($d[$k] ?? array()) as $it) { $it['default'] = true; $s[$k][] = $it; }
    }
    if (empty($s['themes'])) { $t = vd_default_theme(); $t['default'] = true; $s['themes'] = array($t); }
    $s['screens'] = !empty($d['screens']) ? $d['screens'] : vd_builtin_state()['screens'];
    foreach ($s['screens'] as &$scr) {
        $scr += array('started_at' => 0, 'base' => 0, 'hold' => null, 'refresh_token' => 0, 'overlays' => array(), 'scene_id' => '', 'theme_id' => $s['themes'][0]['id']);
    }
    unset($scr);
    return $s;
}
/**
 * Lecture, modification et écriture atomiques de l'état sous verrou. Si la fonction renvoie false, rien n'est écrit ; sinon la révision augmente. Un changement de concours recharge les éléments personnalisés du nouveau concours.
 *
 * @param callable $fn reçoit l'état par référence
 * @return array l'état résultant
 */
function vd_mutate($fn) {
    $lock = fopen(vd_data_dir() . '/.lock', 'c');
    if (!$lock) throw new Exception('verrou inaccessible');
    flock($lock, LOCK_EX);
    $s = vd_store_read();
    $fresh = ($s === null);
    if ($s === null || empty($s['screens'])) $s = vd_default_state();
    $before = unserialize(serialize($s));
    $res = $fn($s);
    if ($res !== false) {
        $s['rev'] = (int)($s['rev'] ?? 0) + 1;
        $moved = ((int)$s['tour_id'] !== (int)$before['tour_id']);
        vd_store_write($s, $before, !$moved);
        if ($fresh) vd_copy_default_media();
        if ($moved) {
            $s = vd_store_read();
            $b2 = unserialize(serialize($s));
            if (vd_fix_refs($s)) vd_store_write($s, $b2, false);
        }
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $s;
}
/**
 * Nettoie le dossier data/ : fichiers temporaires abandonnés (plus d'une heure), fichiers « clients connectés » des écrans supprimés ou inactifs depuis plus de 7 jours (y compris l'ancien format .txt), noms de machine en cache depuis plus de 30 jours, images non utilisées (ni par un élément Default, ni par un élément personnalisé de n'importe quel concours) et vieilles de plus de 30 jours. Les sauvegardes de migration (_migre_fichiers) ne sont jamais supprimées.
 *
 * @return array nombre de fichiers supprimés par catégorie
 */
function vd_clean_data() {
    $dir = vd_data_dir();
    $now = time();
    $n = array('tmp' => 0, 'seen' => 0, 'hosts' => 0, 'media' => 0);
    foreach (array_merge(glob($dir . '/*.tmp*') ?: array(), glob($dir . '/*/*.tmp*') ?: array()) as $p) {
        if (is_file($p) && $now - filemtime($p) > 3600 && @unlink($p)) $n['tmp']++;
    }
    $ids = array();
    foreach (glob($dir . '/screens/*.json') ?: array() as $p) {
        $it = json_decode((string)@file_get_contents($p), true);
        if (is_array($it) && isset($it['id'])) $ids[(int)$it['id']] = true;
    }
    foreach (glob($dir . '/seen_*') ?: array() as $p) {
        if (!preg_match('/seen_(\d+)\.(json|txt)$/', $p, $m)) continue;
        if ((!isset($ids[(int)$m[1]]) || $now - filemtime($p) > 7 * 86400) && @unlink($p)) $n['seen']++;
    }
    $hf = $dir . '/hosts.json';
    $cache = json_decode((string)@file_get_contents($hf), true);
    if (is_array($cache)) {
        $keep = array();
        foreach ($cache as $ip => $c) if (is_array($c) && $now - (int)($c['t'] ?? 0) <= 30 * 86400) $keep[$ip] = $c; else $n['hosts']++;
        if ($n['hosts']) @file_put_contents($hf, json_encode($keep), LOCK_EX);
    }
    $old = array();
    foreach (glob($dir . '/media/*') ?: array() as $p) if (is_file($p) && $now - filemtime($p) > 30 * 86400) $old[] = $p;
    if ($old && function_exists('safe_r_sql')) {
        $blob = '';
        $q = safe_r_sql("SELECT MpValue FROM ModulesParameters WHERE MpModule='VideoDirector'");
        while ($r = safe_fetch($q)) $blob .= (string)$r->MpValue;
        foreach (array(vd_default_dir(), $dir) as $base) foreach (glob($base . '/{themes,scenes,displays,banners,presets,screens}/*.json', GLOB_BRACE) ?: array() as $p) $blob .= (string)@file_get_contents($p);
        $blob = str_replace('\\/', '/', $blob);
        foreach ($old as $p) if (strpos($blob, basename($p)) === false && @unlink($p)) $n['media']++;
    }
    return $n;
}

/**
 * Lance le nettoyage de data/ au plus une fois par jour, à l'arrivée sur la page principale de la régie (sans attente si un autre processus s'en charge déjà).
 *
 * @param bool $force true pour ignorer le délai d'un jour
 * @return array|null résultat du nettoyage, ou null s'il n'était pas dû
 */
function vd_clean_if_due($force = false) {
    $f = vd_data_dir() . '/.clean';
    $fp = @fopen($f, 'c+');
    if (!$fp) return null;
    if (!flock($fp, LOCK_EX | LOCK_NB)) { fclose($fp); return null; }
    $res = null;
    if ($force || filesize($f) === 0 || time() - filemtime($f) >= 86400) {
        $res = vd_clean_data();
        ftruncate($fp, 0);
        fwrite($fp, json_encode(array('t' => time(), 'removed' => $res)));
        fflush($fp);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $res;
}

/**
 * Lecture seule de l'état (crée le stockage au besoin).
 *
 * @return array
 */
function vd_load() {
    $s = vd_store_read();
    if ($s === null) { vd_mutate(function (&$s) {}); $s = vd_store_read(); }
    if ($s === null || empty($s['screens'])) $s = vd_default_state();
    return $s;
}

/**
 * Cherche un élément par identifiant dans une liste.
 *
 * @param array $list
 * @param string|int $id
 * @return int position, ou -1 si absent
 */
function vd_find($list, $id) {
    foreach ($list as $i => $it) {
        if ((string)$it['id'] === (string)$id) return $i;
    }
    return -1;
}

/**
 * Pas activés d'une scène (un pas désactivé est conservé mais jamais joué).
 *
 * @param array $scene
 * @return array
 */
function vd_active_steps($scene) {
    $o = array();
    foreach (($scene['steps'] ?? array()) as $st) if (!isset($st['enabled']) || $st['enabled']) $o[] = $st;
    return $o;
}

/**
 * Durée effective d'un pas en secondes ; 0 = attente (manuelle, ou fin du défilement si le pas est réglé « fin de défilement » en mode défilement).
 *
 * @param array $st pas
 * @return float
 */
function vd_step_duration($st) {
    $mode = (isset($st['options']) && is_array($st['options'])) ? ($st['options']['mode'] ?? '') : '';
    if (!empty($st['until_end']) && $mode === 'scroll') return 0;
    return max(0, (float)($st['duration'] ?? 0));
}

/**
 * Durée en secondes de chaque pas actif ; 0 = attente.
 *
 * @param array $scene
 * @return float[]
 */
function vd_steps_durations($scene) {
    $d = array();
    foreach (vd_active_steps($scene) as $st) $d[] = vd_step_duration($st);
    return $d;
}

/**
 * Index du pas actif à jouer pour un écran à un instant donné (tient compte de la boucle, du pas figé et des pas manuels).
 *
 * @param array $scene
 * @param array $screen
 * @param int $nowMs heure en millisecondes
 * @return int
 */
function vd_current_step($scene, $screen, $nowMs) {
    $dur = vd_steps_durations($scene);
    $n = count($dur);
    if ($n === 0) return -1;
    if (isset($screen['hold']) && $screen['hold'] !== null) return max(0, min($n - 1, (int)$screen['hold']));
    $base = max(0, min($n - 1, (int)($screen['base'] ?? 0)));
    $loop = !empty($scene['loop']);
    $seq = array();
    for ($j = 0; $j < $n; $j++) {
        $i = $base + $j;
        if ($i >= $n) { if (!$loop) break; $i -= $n; }
        $seq[] = $i;
    }
    $manual = false; $total = 0;
    foreach ($seq as $i) { if ($dur[$i] <= 0) $manual = true; $total += $dur[$i]; }
    $elapsed = max(0, ($nowMs - (float)$screen['started_at']) / 1000);
    if ($loop && !$manual && $total > 0) $elapsed = fmod($elapsed, $total);
    $acc = 0;
    foreach ($seq as $i) {
        if ($dur[$i] <= 0) return $i;
        $acc += $dur[$i];
        if ($elapsed < $acc) return $i;
    }
    return end($seq);
}

/**
 * Données envoyées à un écran : état de l'écran, scène (pas actifs seulement), thème, affichages et bandeaux.
 *
 * @param array $state
 * @param int $screenId
 * @return array
 */
function vd_player_payload($state, $screenId) {
    $i = vd_find($state['screens'], $screenId);
    if ($i < 0) return array('missing' => true, 'screen_id' => (int)$screenId);
    $screen = $state['screens'][$i];
    $scene = null;
    $si = vd_find($state['scenes'], $screen['scene_id'] ?? '');
    if ($si >= 0) { $scene = $state['scenes'][$si]; $scene['steps'] = vd_active_steps($scene); }
    $ti = vd_find($state['themes'], $screen['theme_id'] ?? '');
    $theme = $ti >= 0 ? $state['themes'][$ti] : vd_default_theme();
    return array(
        'missing' => false,
        'tour_id' => (int)($state['tour_id'] ?? 0),
        'screen' => $screen,
        'calib' => isset($screen['calib']) ? vd_calib_clean($screen['calib']) : (vd_calib_saved_all((int)($state['tour_id'] ?? 0))[(int)$screenId] ?? vd_calib_neutral()),
        'scene' => $scene,
        'theme' => $theme,
        'displays' => array_values($state['displays'] ?? array()),
        'banners' => array_values($state['banners'] ?? array()),
    );
}

/**
 * Note qu'un client (adresse IP + navigateur) vient de se connecter à un écran (pour la pastille de statut de la régie). Les clients inactifs depuis plus d'une minute sont oubliés.
 *
 * @param int $screenId
 */
function vd_touch_seen($screenId) {
    $f = vd_data_dir() . '/seen_' . (int)$screenId . '.json';
    $now = time();
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $list = json_decode((string)@file_get_contents($f), true);
    if (!is_array($list)) $list = array();
    foreach ($list as $k => $c) if (!is_array($c) || $now - (int)($c['t'] ?? 0) > 60) unset($list[$k]);
    $list[md5($ip . '|' . $ua)] = array('ip' => $ip, 'ua' => vd_browser_label($ua), 't' => $now);
    @file_put_contents($f, json_encode($list), LOCK_EX);
}

/**
 * Nom de la machine d'un client d'après son adresse IP (résolution inverse), vide si inconnu.
 * Résultat mis en cache par adresse (une heure en cas d'échec) ; la résolution peut durer plusieurs secondes
 * quand l'adresse n'a pas de nom : elle n'est donc faite que pour la régie, une seule fois par appel.
 *
 * @param string $ip
 * @return string
 */
function vd_client_host($ip) {
    static $budget = 1;
    if ($ip === '') return '';
    if ($ip === '::1' || strpos($ip, '127.') === 0) return (string)gethostname();
    $f = vd_data_dir() . '/hosts.json';
    $cache = json_decode((string)@file_get_contents($f), true);
    if (!is_array($cache)) $cache = array();
    if (isset($cache[$ip]) && ($cache[$ip]['host'] !== '' || time() - (int)$cache[$ip]['t'] < 3600)) return (string)$cache[$ip]['host'];
    if ($budget <= 0) return '';
    $budget--;
    $h = @gethostbyaddr($ip);
    $host = (!$h || $h === $ip || filter_var($h, FILTER_VALIDATE_IP)) ? '' : preg_replace('/\..*$/', '', $h);
    $cache[$ip] = array('host' => $host, 't' => time());
    @file_put_contents($f, json_encode($cache), LOCK_EX);
    return $host;
}

/**
 * Nom court du navigateur d'après son User-Agent.
 *
 * @param string $ua
 * @return string
 */
function vd_browser_label($ua) {
    foreach (array('Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Safari' => 'Safari', 'Silk' => 'Silk', 'SMART-TV' => 'TV', 'Tizen' => 'Tizen TV', 'Web0S' => 'webOS TV') as $k => $n) {
        if (stripos($ua, $k) !== false) return $n;
    }
    return $ua === '' ? '' : 'Navigateur';
}

/**
 * Clients vus récemment sur un écran.
 *
 * @param int $screenId
 * @param int $maxAge ancienneté maximale en secondes
 * @return array liste de {ip, ua, t}
 */
function vd_seen_clients($screenId, $maxAge = 15) {
    $list = json_decode((string)@file_get_contents(vd_data_dir() . '/seen_' . (int)$screenId . '.json'), true);
    $out = array();
    if (is_array($list)) foreach ($list as $c) if (is_array($c) && time() - (int)($c['t'] ?? 0) <= $maxAge) { $c['host'] = vd_client_host((string)($c['ip'] ?? '')); $out[] = $c; }
    usort($out, function ($x, $y) { return strcmp($x['ip'], $y['ip']); });
    return $out;
}

/**
 * Date de la dernière connexion d'un écran.
 *
 * @param int $screenId
 * @return int horodatage Unix, 0 si jamais vu
 */
function vd_last_seen($screenId) {
    $list = json_decode((string)@file_get_contents(vd_data_dir() . '/seen_' . (int)$screenId . '.json'), true);
    $t = 0;
    if (is_array($list)) foreach ($list as $c) if (is_array($c)) $t = max($t, (int)($c['t'] ?? 0));
    return $t;
}

/**
 * Applique un preset : chaque écran reçoit la scène prévue pour lui (ou celle de la ligne « autres écrans »), ou une page noire ; les écrans sans ligne ne sont pas modifiés.
 *
 * @param array $s état complet (par référence)
 * @param array $preset
 * @return int nombre d'écrans modifiés
 */
function vd_apply_preset(&$s, $preset) {
    $byScreen = array(); $others = null;
    foreach (($preset['entries'] ?? array()) as $e) {
        if ((string)$e['screen'] === 'others') $others = $e['scene']; else $byScreen[(string)$e['screen']] = $e['scene'];
    }
    $n = 0;
    foreach ($s['screens'] as &$scr) {
        $target = array_key_exists((string)$scr['id'], $byScreen) ? $byScreen[(string)$scr['id']] : $others;
        if ($target === null) continue;
        if ($target === '__blank') { vd_apply_command($scr, $s, 'blank', array('on' => true)); $n++; continue; }
        if (vd_find($s['scenes'], $target) < 0) continue;
        vd_apply_command($scr, $s, 'blank', array('on' => false));
        vd_apply_command($scr, $s, 'scene', array('scene_id' => $target));
        $n++;
    }
    unset($scr);
    return $n;
}

/**
 * Applique une commande de pilotage à un écran : scene, next, prev, hold, resume, restart, refresh, blank, reveal, overlay_set, overlay_clear.
 *
 * @param array $screen écran modifié (par référence)
 * @param array $state état complet
 * @param string $cmd nom de la commande
 * @param array $args paramètres de la commande
 */
function vd_apply_command(&$screen, $state, $cmd, $args) {
    $now = vd_now_ms();
    $si = vd_find($state['scenes'], $screen['scene_id'] ?? '');
    $scene = $si >= 0 ? $state['scenes'][$si] : null;
    $n = $scene ? count(vd_active_steps($scene)) : 0;
    $cur = $scene ? vd_current_step($scene, $screen, $now) : -1;

    /* retire les bandeaux dont le masquage automatique est arrivé à échéance */
    $screen['overlays'] = array_values(array_filter($screen['overlays'] ?? array(), function ($o) use ($now) { return empty($o['until']) || (float)$o['until'] > $now; }));
    if (in_array($cmd, array('scene', 'next', 'prev', 'resume', 'restart'), true)) unset($screen['reveal']);
    switch ($cmd) {
        case 'scene':
            $screen['scene_id'] = (string)($args['scene_id'] ?? '');
            $screen['started_at'] = $now;
            $screen['base'] = 0;
            $screen['hold'] = null;
            break;
        case 'next':
        case 'prev':
            if (!$scene || $n === 0) return;
            $t = ($cmd === 'next') ? $cur + 1 : $cur - 1;
            if ($t >= $n) $t = !empty($scene['loop']) ? 0 : $n - 1;
            if ($t < 0) $t = !empty($scene['loop']) ? $n - 1 : 0;
            if ($screen['hold'] !== null) $screen['hold'] = $t;
            $screen['base'] = $t;
            $screen['started_at'] = $now;
            break;
        case 'hold':
            if ($scene && $n > 0) $screen['hold'] = $cur;
            break;
        case 'resume':
            if ($scene && $screen['hold'] !== null) {
                $screen['base'] = (int)$screen['hold'];
                $screen['started_at'] = $now;
                $screen['hold'] = null;
            }
            break;
        case 'restart':
            $screen['base'] = 0;
            $screen['started_at'] = $now;
            $screen['hold'] = null;
            break;
        case 'refresh':
            $screen['refresh_token'] = $now;
            break;
        case 'blank':
            $screen['blank'] = !empty($args['on']);
            break;
        case 'compat':
            $screen['compat'] = !empty($args['on']);   // mode compatible : player simplifié pour navigateurs anciens ou simples
            break;
        case 'calib':    // calage en direct (non enregistré) ; clear = revenir au calage enregistré dans le concours
            if (!empty($args['clear'])) unset($screen['calib']);
            else $screen['calib'] = vd_calib_clean($args);
            break;
        case 'mire':     // mire de réglage : simple (contrastée), full (quadrillage), light (repères sur la page) ou vide
            $m = (string)($args['mode'] ?? '');
            if ($m === 'simple' || $m === 'full' || $m === 'light') { $screen['mire'] = $m; $screen['mire_until'] = $now + 20 * 60000; }   // s'éteint seule au bout de 20 min (renouvelée par la régie tant que l'onglet Calage est ouvert)
            else { unset($screen['mire']); unset($screen['mire_until']); }
            break;
        case 'legacy':
            $screen['legacy'] = !empty($args['on']);   // mode legacy : style sans variables CSS pour Internet Explorer 11 et les anciennes télévisions (inclut le mode compatible)
            break;
        case 'lite':
            $screen['lite'] = !empty($args['on']);   // mode allégé (effets coûteux remplacés par des équivalents légers) pour les navigateurs peu puissants
            break;
        case 'reveal':
            $rv = (isset($screen['reveal']) && is_array($screen['reveal']) && (int)($screen['reveal']['step'] ?? -1) === $cur) ? (int)$screen['reveal']['n'] : 0;
            $mode = (string)($args['mode'] ?? 'next');
            $cyc = max(2, (int)($args['cycle'] ?? 4));
            if ($mode === 'next') $rv++;
            elseif ($mode === 'prev') $rv = max(0, $rv - 1);
            elseif ($mode === 'all') $rv = intdiv($rv, $cyc) * $cyc + ($cyc - 1);
            else $rv = 0;
            $screen['reveal'] = array('n' => $rv, 'step' => $cur, 'at' => $now);
            break;
        case 'overlay_set':
            $ov = $args['overlay'] ?? null;
            if (!is_array($ov) || empty($ov['id'])) return;
            $ov['id'] = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$ov['id']);
            /* masquage automatique d'un bandeau : « auto_hide » secondes (0 = manuel) ; « until » = heure serveur (ms) de la fin, recalculée à chaque affichage / mise à jour */
            unset($ov['until']);
            if ($ov['id'] === 'banner' || ($ov['type'] ?? '') === 'banner') {
                $ah = max(0, min(86400, (int)($ov['auto_hide'] ?? 0)));
                $ov['auto_hide'] = $ah;
                if ($ah > 0) $ov['until'] = $now + $ah * 1000;
            }
            $j = vd_find($screen['overlays'], $ov['id']);
            if ($j >= 0) $screen['overlays'][$j] = $ov; else $screen['overlays'][] = $ov;
            break;
        case 'overlay_clear':
            $id = (string)($args['id'] ?? '');
            $out = array();
            foreach ($screen['overlays'] as $o) {
                if ($id === '' || (string)$o['id'] !== $id) $out[] = $o;
            }
            $screen['overlays'] = $out;
            break;
    }
}

/* ---------- Calage de l'écran (taille et position de la page sur le téléviseur), enregistré par concours ---------- */

/** Calage neutre : page à 100 % de la taille, sans décalage. */
function vd_calib_neutral() { return array('sx' => 100, 'sy' => 100, 'dx' => 0, 'dy' => 0); }

/**
 * Nettoie un calage : échelles en % (50 à 150, une décimale) et décalages en pixels de la scène 1920x1080 (-960 à 960).
 *
 * @param mixed $c
 * @return array
 */
function vd_calib_clean($c) {
    $n = vd_calib_neutral();
    if (!is_array($c)) return $n;
    foreach (array('sx', 'sy') as $k) if (isset($c[$k]) && is_numeric($c[$k])) $n[$k] = round(max(50, min(150, (float)$c[$k])), 1);
    foreach (array('dx', 'dy') as $k) if (isset($c[$k]) && is_numeric($c[$k])) $n[$k] = (int)round(max(-960, min(960, (float)$c[$k])));
    return $n;
}

/**
 * Calages enregistrés dans le concours (table ModulesParameters, paramètre « ca.<écran> »), par numéro d'écran.
 *
 * @param int $tour
 * @return array
 */
function vd_calib_saved_all($tour) {
    $out = array();
    $q = safe_r_sql("SELECT MpParameter, MpValue FROM ModulesParameters WHERE MpModule='VideoDirector' AND MpTournament=" . (int)$tour . " AND MpParameter LIKE 'ca.%'");
    while ($r = safe_fetch($q)) {
        $v = json_decode((string)$r->MpValue, true);
        if (is_array($v)) $out[(int)substr((string)$r->MpParameter, 3)] = vd_calib_clean($v);
    }
    return $out;
}

/**
 * Enregistre (ou supprime s'il est neutre) le calage d'un écran pour le concours.
 *
 * @param int $tour
 * @param int $screenId
 * @param array $c calage déjà nettoyé
 */
function vd_calib_put($tour, $screenId, $c) {
    $p = 'ca.' . (int)$screenId;
    if ($c == vd_calib_neutral()) vd_db_del($tour, $p);
    else vd_db_put($tour, $p, json_encode($c));
}
