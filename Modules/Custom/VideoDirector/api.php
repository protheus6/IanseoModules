<?php
/**
 * VideoDirector - API de la régie (ACL Ianseo Modules / Sorties en lecture-écriture) : lecture de l'état, enregistrement des écrans, scènes, thèmes, affichages et bandeaux, import/export, envoi d'images et commandes de pilotage.
 */
require_once(dirname(__FILE__, 4) . '/config.php');
require_once('Common/Lib/CommonLib.php');
require_once(__DIR__ . '/lib/vd_lib.php');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$tourId = !empty($_SESSION['TourId']) ? (int)$_SESSION['TourId'] : 0;
session_write_close();

if ($tourId <= 0 || !hasACL([AclModules, AclOutput], AclReadWrite, $tourId)) {
    http_response_code(403);
    echo json_encode(array('status' => 'error', 'message' => 'Accès refusé (ACL Ianseo : Modules / Sorties TV en lecture/écriture)'));
    exit;
}

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) $in = $_REQUEST;
$action = (string)($in['action'] ?? $_REQUEST['action'] ?? 'get');

require_once(__DIR__ . '/lib/vd_san.php');

$result = array('status' => 'ok');

try {
    switch ($action) {
        case 'get':
            $state = vd_load();
            break;

        case 'init':
            $state = vd_mutate(function (&$s) use ($tourId) {
                if ((int)$s['tour_id'] === $tourId) return false;
                $s['tour_id'] = $tourId;
            });
            vd_clean_if_due();    // nettoyage de data/ au plus une fois par jour, à l'arrivée sur la page principale
            break;

        case 'screen_add':
            $state = vd_mutate(function (&$s) {
                $used = array();
                foreach ($s['screens'] as $x) $used[(int)$x['id']] = true;
                $id = 1;
                while (isset($used[$id])) $id++;
                $s['screens'][] = array(
                    'id' => $id, 'name' => 'Écran ' . $id, 'theme_id' => $s['themes'][0]['id'], 'scene_id' => '',
                    'started_at' => 0, 'base' => 0, 'hold' => null, 'refresh_token' => 0, 'overlays' => array(),
                );
            });
            break;

        case 'screen_update':
            $state = vd_mutate(function (&$s) use ($in) {
                $i = vd_find($s['screens'], $in['id'] ?? 0);
                if ($i < 0) return false;
                if (isset($in['name'])) $s['screens'][$i]['name'] = mb_substr(trim((string)$in['name']), 0, 60);
                if (isset($in['theme_id']) && vd_find($s['themes'], $in['theme_id']) >= 0) $s['screens'][$i]['theme_id'] = (string)$in['theme_id'];
            });
            break;

        case 'screen_delete':
            $state = vd_mutate(function (&$s) use ($in) {
                if (count($s['screens']) <= 1) return false;
                $i = vd_find($s['screens'], $in['id'] ?? 0);
                if ($i < 0) return false;
                array_splice($s['screens'], $i, 1);
            });
            break;

        case 'scene_save':
            $new = vd_san_scene($in['scene'] ?? null);
            if (!$new) throw new Exception('scène manquante');
            if (vd_dev_save_default('scenes', $new)) { $state = vd_load(); break; }
            $state = vd_mutate(function (&$s) use ($new) {
                vd_put($s, 'scenes', $new);

                $n = count(vd_active_steps($new));
                foreach ($s['screens'] as &$scr) {
                    if ($scr['scene_id'] === $new['id'] && $scr['hold'] !== null && (int)$scr['hold'] >= $n) $scr['hold'] = max(0, $n - 1);
                }
                unset($scr);
            });
            $result['scene_id'] = null;
            break;

        case 'scene_delete':
            $state = vd_mutate(function (&$s) use ($in) {
                $id = (string)($in['id'] ?? '');
                vd_guard_default($s, 'scenes', $id);
                $i = vd_find($s['scenes'], $id);
                if ($i < 0) return false;
                array_splice($s['scenes'], $i, 1);
                foreach ($s['screens'] as &$scr) { if ($scr['scene_id'] === $id) { $scr['scene_id'] = ''; $scr['hold'] = null; } }
                unset($scr);
            });
            break;

        case 'theme_save':
            $new = vd_san_theme($in['theme'] ?? null);
            if (!$new) throw new Exception('thème manquant');
            if (vd_dev_save_default('themes', $new)) { $state = vd_load(); break; }
            $state = vd_mutate(function (&$s) use ($new) { vd_put($s, 'themes', $new); });
            break;

        case 'theme_delete':
            $state = vd_mutate(function (&$s) use ($in) {
                $id = (string)($in['id'] ?? '');
                vd_guard_default($s, 'themes', $id);
                if (count($s['themes']) <= 1) return false;
                $i = vd_find($s['themes'], $id);
                if ($i < 0) return false;
                array_splice($s['themes'], $i, 1);
                $fallback = $s['themes'][0]['id'];
                foreach ($s['screens'] as &$scr) { if ($scr['theme_id'] === $id) $scr['theme_id'] = $fallback; }
                unset($scr);
            });
            break;

        case 'banner_save':
            $new = vd_san_banner($in['banner'] ?? null);
            if (!$new) throw new Exception('bandeau manquant');
            if (vd_dev_save_default('banners', $new)) { $state = vd_load(); break; }
            $state = vd_mutate(function (&$s) use ($new) { vd_put($s, 'banners', $new); });
            break;

        case 'banner_delete':
            $state = vd_mutate(function (&$s) use ($in) {
                $id = (string)($in['id'] ?? '');
                vd_guard_default($s, 'banners', $id);
                $out = array();
                foreach (($s['banners'] ?? array()) as $x) if ((string)$x['id'] !== $id) $out[] = $x;
                $s['banners'] = $out;
            });
            break;

        case 'preset_save':
            $new = vd_san_preset($in['preset'] ?? null);
            if (!$new) throw new Exception('preset manquant');
            if (vd_dev_save_default('presets', $new)) { $state = vd_load(); break; }
            $state = vd_mutate(function (&$s) use ($new) { vd_put($s, 'presets', $new); });
            break;

        case 'preset_delete':
            $state = vd_mutate(function (&$s) use ($in) {
                vd_guard_default($s, 'presets', (string)($in['id'] ?? ''));
                $out = array();
                foreach (($s['presets'] ?? array()) as $x) if ((string)$x['id'] !== (string)($in['id'] ?? '')) $out[] = $x;
                $s['presets'] = $out;
            });
            break;

        case 'preset_apply':
            $applied = 0;
            $state = vd_mutate(function (&$s) use ($in, &$applied) {
                $i = vd_find($s['presets'] ?? array(), $in['id'] ?? '');
                if ($i < 0) return false;
                $applied = vd_apply_preset($s, $s['presets'][$i]);
            });
            $result['applied'] = $applied;
            break;

        case 'display_save':
            $new = vd_san_display($in['display'] ?? null);
            if (!$new) throw new Exception('affichage manquant');
            if (vd_dev_save_default('displays', $new)) { $state = vd_load(); break; }
            $state = vd_mutate(function (&$s) use ($new) { vd_put($s, 'displays', $new); });
            break;

        case 'display_delete':
            $state = vd_mutate(function (&$s) use ($in) {
                $id = (string)($in['id'] ?? '');
                vd_guard_default($s, 'displays', $id);
                $out = array();
                foreach (($s['displays'] ?? array()) as $x) if ((string)$x['id'] !== $id) $out[] = $x;
                $s['displays'] = $out;
            });
            break;

        case 'dev_publish':    // mode développeur : écrit l'élément personnalisé dans default/ puis retire la copie personnalisée du concours
        case 'dev_revert':     // mode développeur : retire la copie personnalisée pour retrouver le Default de même identifiant
            if (!vd_dev_mode()) throw new Exception('mode développeur inactif (fichier default/.dev absent)');
            $kind = (string)($in['kind'] ?? '');
            $id = (string)($in['id'] ?? '');
            if (!in_array($kind, vd_dev_kinds(), true)) throw new Exception('type non publiable');
            if ($action === 'dev_publish') {
                $cur = vd_load();
                $i = vd_find($cur[$kind] ?? array(), $id);
                if ($i < 0) throw new Exception('élément introuvable');
                if (!empty($cur[$kind][$i]['default'])) throw new Exception('cet élément est déjà un Default');
                vd_dev_publish($kind, $cur[$kind][$i]);
                vd_defaults(true);
            } else {
                $d = vd_defaults(true);
                if (vd_find($d[$kind] ?? array(), $id) < 0) throw new Exception('aucun Default de même identifiant');
            }
            vd_mutate(function (&$s) use ($kind, $id) {
                $out = array();
                foreach (($s[$kind] ?? array()) as $x) if ((string)$x['id'] !== $id || !empty($x['default'])) $out[] = $x;
                $s[$kind] = $out;
            });
            $state = vd_load();
            break;

        case 'media_upload':
            $result['file'] = vd_store_media($in['data'] ?? '');
            $state = vd_load();
            break;

        case 'export':
            $sel = is_array($in['selection'] ?? null) ? $in['selection'] : array();
            $state = vd_load();
            $items = array();
            foreach (vd_kinds() as $k) {
                if (!isset($sel[$k]) || !is_array($sel[$k])) continue;
                $ids = array_map('strval', $sel[$k]);
                $list = array();
                foreach ($state[$k] as $it) {
                    if (!in_array((string)$it['id'], $ids, true)) continue;
                    unset($it['default']);
                    if ($k === 'screens') $it = array('id' => $it['id'], 'name' => $it['name'], 'theme_id' => $it['theme_id'], 'scene_id' => $it['scene_id']);
                    $list[] = $it;
                }
                if ($list) $items[$k] = $list;
            }
            /* calage des écrans enregistré dans le concours (taille et position de la page) : un élément par écran */
            if (isset($sel['calib']) && is_array($sel['calib'])) {
                $saved = vd_calib_saved_all((int)($state['tour_id'] ?? 0));
                $list = array();
                foreach ($sel['calib'] as $cid) {
                    $cid = (int)$cid;
                    if (!isset($saved[$cid])) continue;
                    $si = vd_find($state['screens'], $cid);
                    $list[] = array('id' => $cid, 'name' => $si >= 0 ? $state['screens'][$si]['name'] : ('Écran ' . $cid)) + $saved[$cid];
                }
                if ($list) $items['calib'] = $list;
            }
            if (!$items) throw new Exception('rien à exporter : aucun élément sélectionné');
            $media = array();
            preg_match_all('/[a-f0-9]{16}\.(?:png|jpg|gif|webp|svg)/', json_encode($items), $mm);
            $mimes = array('png' => 'image/png', 'jpg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml');
            foreach (array_unique($mm[0]) as $mf) {
                $p = vd_data_dir() . '/media/' . $mf;
                if (is_file($p)) $media[$mf] = 'data:' . $mimes[pathinfo($mf, PATHINFO_EXTENSION)] . ';base64,' . base64_encode(file_get_contents($p));
            }
            $result['bundle'] = array('format' => 'videodirector-config', 'version' => 1, 'exported_at' => date('c'), 'items' => $items, 'media' => $media ? $media : new stdClass());
            break;

        case 'import':
            $b = $in['bundle'] ?? null;
            if (!is_array($b) || ($b['format'] ?? '') !== 'videodirector-config' || !is_array($b['items'] ?? null)) throw new Exception('fichier invalide : ce n\'est pas une sauvegarde VideoDirector');
            if ((int)($b['version'] ?? 0) > 1) throw new Exception('fichier créé par une version plus récente du module');
            $mode = (($in['mode'] ?? 'replace') === 'skip') ? 'skip' : 'replace';
            $prune = !empty($in['prune']);
            $sel = is_array($in['selection'] ?? null) ? $in['selection'] : null;

            $map = array();
            foreach ((is_array($b['media'] ?? null) ? $b['media'] : array()) as $name => $data) {
                if (!preg_match('/^[a-f0-9]{16}\.(png|jpg|gif|webp|svg)$/', (string)$name)) continue;
                try { $nn = vd_store_media($data); } catch (Exception $e) { continue; }
                if ($nn !== $name) $map[$name] = $nn;
            }
            $items = $b['items'];
            if ($map) $items = json_decode(strtr(json_encode($items), $map), true);
            $count = array('added' => 0, 'replaced' => 0, 'skipped' => 0, 'deleted' => 0);
            $san = array('themes' => 'vd_san_theme', 'scenes' => 'vd_san_scene', 'displays' => 'vd_san_display', 'banners' => 'vd_san_banner', 'presets' => 'vd_san_preset');
            $state = vd_mutate(function (&$s) use ($items, $sel, $mode, $prune, $san, &$count) {
                $want = function ($k, $id) use ($sel) { return $sel === null || (isset($sel[$k]) && is_array($sel[$k]) && in_array((string)$id, array_map('strval', $sel[$k]), true)); };
                foreach ($san as $k => $fn) {
                    $incoming = array();
                    foreach ((is_array($items[$k] ?? null) ? $items[$k] : array()) as $raw) {
                        if (!is_array($raw) || !isset($raw['id']) || !$want($k, $raw['id'])) continue;
                        $new = $fn($raw);
                        if (!$new) continue;
                        $incoming[$new['id']] = true;
                        if (vd_find($s[$k] ?? array(), $new['id']) >= 0) {
                            if (vd_is_default($s, $k, $new['id']) || $mode === 'skip') { $count['skipped']++; continue; }
                            $count['replaced']++;
                        } else $count['added']++;
                        vd_put($s, $k, $new);
                    }
                    if ($prune && $incoming) {
                        $keep = array();
                        foreach ($s[$k] as $x) { if (isset($incoming[(string)$x['id']]) || !empty($x['default'])) $keep[] = $x; else $count['deleted']++; }
                        $s[$k] = $keep;
                    }
                }

                foreach ((is_array($items['screens'] ?? null) ? $items['screens'] : array()) as $raw) {
                    if (!is_array($raw) || !isset($raw['id']) || !$want('screens', $raw['id'])) continue;
                    $id = (int)$raw['id'];
                    if ($id <= 0) continue;
                    $i = vd_find($s['screens'], $id);
                    if ($i >= 0 && $mode === 'skip') { $count['skipped']++; continue; }
                    $name = mb_substr(trim((string)($raw['name'] ?? ('Écran ' . $id))), 0, 60);
                    $theme = vd_find($s['themes'], $raw['theme_id'] ?? '') >= 0 ? (string)$raw['theme_id'] : $s['themes'][0]['id'];
                    $scene = vd_find($s['scenes'], $raw['scene_id'] ?? '') >= 0 ? (string)$raw['scene_id'] : '';
                    if ($i >= 0) {
                        $s['screens'][$i]['name'] = $name;
                        $s['screens'][$i]['theme_id'] = $theme;
                        if ($s['screens'][$i]['scene_id'] !== $scene) vd_apply_command($s['screens'][$i], $s, 'scene', array('scene_id' => $scene));
                        $count['replaced']++;
                    } else {
                        $scr = array('id' => $id, 'name' => $name, 'theme_id' => $theme, 'scene_id' => '', 'started_at' => 0, 'base' => 0, 'hold' => null, 'refresh_token' => 0, 'overlays' => array());
                        if ($scene !== '') vd_apply_command($scr, $s, 'scene', array('scene_id' => $scene));
                        $s['screens'][] = $scr;
                        $count['added']++;
                    }
                }

                /* calage des écrans : enregistré dans le concours courant pour les écrans qui existent (après l'import des écrans) */
                $savedNow = null;
                foreach ((is_array($items['calib'] ?? null) ? $items['calib'] : array()) as $raw) {
                    if (!is_array($raw) || !isset($raw['id']) || !$want('calib', $raw['id'])) continue;
                    $id = (int)$raw['id'];
                    $i = vd_find($s['screens'], $id);
                    if ($i < 0) { $count['skipped']++; continue; }
                    if ($savedNow === null) $savedNow = vd_calib_saved_all((int)$s['tour_id']);
                    if (isset($savedNow[$id]) && $mode === 'skip') { $count['skipped']++; continue; }
                    vd_calib_put((int)$s['tour_id'], $id, vd_calib_clean($raw));
                    unset($s['screens'][$i]['calib']);
                    $count[isset($savedNow[$id]) ? 'replaced' : 'added']++;
                }

                foreach ($s['screens'] as &$scr) {
                    if (vd_find($s['themes'], $scr['theme_id']) < 0) $scr['theme_id'] = $s['themes'][0]['id'];
                    if ($scr['scene_id'] !== '' && vd_find($s['scenes'], $scr['scene_id']) < 0) { $scr['scene_id'] = ''; $scr['hold'] = null; }
                }
                unset($scr);
                if (!array_sum(array_slice($count, 0, 2)) && !$count['deleted']) return false;
            });
            $result['counts'] = $count;
            break;

        case 'reset':    // réinitialise les types demandés d'après le dossier default/ ; kinds = [themes, scenes, displays, banners, screens]
            $kinds = array_values(array_intersect(vd_kinds(), is_array($in['kinds'] ?? null) ? $in['kinds'] : array()));
            if (!$kinds) throw new Exception('rien à réinitialiser : aucun type sélectionné');
            $state = vd_mutate(function (&$s) use ($kinds) { vd_reset_kinds($s, $kinds); });
            vd_copy_default_media();
            break;

        case 'clean':    // nettoie data/ tout de suite
            $result['removed'] = vd_clean_if_due(true);
            $state = vd_load();
            break;

        case 'calib_save':    // enregistre le calage de l'écran dans le concours ; le calage en direct est alors remplacé par l'enregistré
            $cid = (int)($in['id'] ?? 0);
            $cal = vd_calib_clean($in['calib'] ?? null);
            $state = vd_mutate(function (&$s) use ($cid, $cal) {
                $i = vd_find($s['screens'], $cid);
                if ($i < 0) return false;
                vd_calib_put((int)$s['tour_id'], $cid, $cal);
                unset($s['screens'][$i]['calib']);
            });
            break;

        case 'cmd':
            $cmd = (string)($in['cmd'] ?? '');
            $target = $in['screen'] ?? 'all';
            $args = is_array($in['args'] ?? null) ? $in['args'] : array();
            $state = vd_mutate(function (&$s) use ($cmd, $target, $args) {
                foreach ($s['screens'] as &$scr) {
                    if ($target !== 'all' && (string)$scr['id'] !== (string)$target) continue;
                    vd_apply_command($scr, $s, $cmd, $args);
                }
                unset($scr);
            });
            break;

        default:
            throw new Exception('action inconnue');
    }
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(array('status' => 'error', 'message' => $e->getMessage()));
    exit;
}

$seen = array();
$clients = array();
foreach ($state['screens'] as $scr) { $seen[$scr['id']] = vd_last_seen($scr['id']); $clients[$scr['id']] = vd_seen_clients($scr['id']); }
$state['calib_saved'] = vd_calib_saved_all((int)($state['tour_id'] ?? 0));
$result['state'] = $state;
$result['seen'] = $seen;
$result['clients'] = $clients;
$result['now'] = vd_now_ms();
if (vd_dev_mode()) {
    $result['dev'] = true;
    $di = array();
    foreach (vd_defaults(true) as $k => $list) if (in_array($k, vd_dev_kinds(), true)) foreach ($list as $x) $di[$k][] = (string)$x['id'];
    $result['default_ids'] = $di;
}
echo json_encode($result);
