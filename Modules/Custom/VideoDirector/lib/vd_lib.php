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
 * État initial de la régie : un thème, aucune scène et un écran.
 *
 * @return array
 */
function vd_default_state() {
    return array(
        'rev' => 1,
        'tour_id' => 0,
        'themes' => array(vd_default_theme()),
        'scenes' => array(),
        'displays' => array(),
        'banners' => array(),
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
function vd_kinds() { return array('themes', 'scenes', 'displays', 'banners', 'screens'); }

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
 * Lit tous les éléments (dans l'ordre mémorisé dans meta.json) et assemble l'état.
 *
 * @return array|null l'état, ou null si le stockage n'existe pas encore
 */
function vd_store_read() {
    $dir = vd_data_dir();
    $meta = json_decode((string)@file_get_contents($dir . '/meta.json'), true);
    if (!is_array($meta)) return null;
    $s = array('rev' => (int)($meta['rev'] ?? 0), 'tour_id' => (int)($meta['tour_id'] ?? 0));
    foreach (vd_kinds() as $k) {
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
 * Écrit l'état : seuls les fichiers modifiés ou créés sont réécrits, les éléments retirés sont supprimés, meta.json est écrit en dernier.
 *
 * @param array $s nouvel état
 * @param array $before état précédent, pour ne réécrire que les différences
 */
function vd_store_write($s, $before) {
    $dir = vd_data_dir();
    $order = array();
    foreach (vd_kinds() as $k) {
        $kd = $dir . '/' . $k;
        if (!is_dir($kd)) @mkdir($kd, 0775, true);
        $old = array();
        foreach (($before[$k] ?? array()) as $it) $old[(string)$it['id']] = vd_json(vd_norm_item($k, $it));
        $keep = array(); $order[$k] = array();
        foreach (($s[$k] ?? array()) as $it) {
            $id = (string)$it['id'];
            $order[$k][] = $id;
            $keep[vd_file_id($id) . '.json'] = true;
            $it = vd_norm_item($k, $it);
            $j = vd_json($it);
            if (!isset($old[$id]) || $old[$id] !== $j || !is_file($kd . '/' . vd_file_id($id) . '.json')) vd_write_atomic($kd . '/' . vd_file_id($id) . '.json', $j);
        }
        foreach (glob($kd . '/*.json') ?: array() as $p) if (!isset($keep[basename($p)])) @unlink($p);
    }
    $meta = array('rev' => (int)($s['rev'] ?? 0), 'tour_id' => (int)($s['tour_id'] ?? 0), 'order' => $order);
    vd_write_atomic($dir . '/meta.json', vd_json($meta));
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
 * Lecture, modification et écriture atomiques de l'état sous verrou. Si la fonction renvoie false, rien n'est écrit ; sinon la révision augmente.
 *
 * @param callable $fn reçoit l'état par référence
 * @return array l'état résultant
 */
function vd_mutate($fn) {
    $lock = fopen(vd_data_dir() . '/.lock', 'c');
    if (!$lock) throw new Exception('verrou inaccessible');
    flock($lock, LOCK_EX);
    $s = vd_store_read();
    if ($s === null || empty($s['screens'])) $s = vd_default_state();
    $before = unserialize(serialize($s));
    $res = $fn($s);
    if ($res !== false) {
        $s['rev'] = (int)($s['rev'] ?? 0) + 1;
        vd_store_write($s, $before);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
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
 * Durée en secondes de chaque pas actif ; 0 = attente manuelle.
 *
 * @param array $scene
 * @return float[]
 */
function vd_steps_durations($scene) {
    $d = array();
    foreach (vd_active_steps($scene) as $st) $d[] = max(0, (float)($st['duration'] ?? 0));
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
        'scene' => $scene,
        'theme' => $theme,
        'displays' => array_values($state['displays'] ?? array()),
        'banners' => array_values($state['banners'] ?? array()),
    );
}

/**
 * Note qu'un écran vient de se connecter (pour la pastille de statut de la régie).
 *
 * @param int $screenId
 */
function vd_touch_seen($screenId) {
    @file_put_contents(vd_data_dir() . '/seen_' . (int)$screenId . '.txt', (string)time());
}

/**
 * Date de la dernière connexion d'un écran.
 *
 * @param int $screenId
 * @return int horodatage Unix, 0 si jamais vu
 */
function vd_last_seen($screenId) {
    $f = vd_data_dir() . '/seen_' . (int)$screenId . '.txt';
    return is_file($f) ? (int)file_get_contents($f) : 0;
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
