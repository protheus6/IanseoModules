<?php
/**
 * VideoDirector - Données d'un écran : en flux d'événements (mode=stream, envoyées dès que l'état change) ou en lecture ponctuelle (interrogation et aperçus). ?preview=1 ne signale pas l'écran comme connecté.
 */
$SKIP_AUTH = true;
require_once(dirname(__FILE__, 4) . '/config.php');
require_once('Common/Lib/CommonLib.php');
require_once(__DIR__ . '/lib/vd_lib.php');
session_write_close();

$screenId = (int)($_GET['screen'] ?? 1);
$mode = $_GET['mode'] ?? 'state';

/**
 * Empreinte d'un contenu, pour n'envoyer que ce qui a changé.
 *
 * @param mixed $payload
 * @return string
 */
function vd_etag($payload) { return md5(json_encode($payload)); }

if ($mode === 'done') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $idx = (int)($_GET['step'] ?? -1);
    $at = (int)($_GET['at'] ?? 0);
    vd_mutate(function (&$s) use ($screenId, $idx, $at) {
        $i = vd_find($s['screens'], $screenId);
        if ($i < 0) return false;
        $scr =& $s['screens'][$i];
        $si = vd_find($s['scenes'], $scr['scene_id'] ?? '');
        if ($si < 0 || (isset($scr['hold']) && $scr['hold'] !== null) || (int)$scr['started_at'] !== $at) return false;
        if (vd_current_step($s['scenes'][$si], $scr, vd_now_ms()) !== $idx) return false;
        vd_apply_command($scr, $s, 'next', array());
    });
    echo json_encode(array('status' => 'ok'));
    exit;
}

if ($mode !== 'stream') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $p = vd_player_payload(vd_load(), $screenId);
    if (!isset($_GET['preview'])) vd_touch_seen($screenId);
    echo json_encode(array('etag' => vd_etag($p), 'now' => vd_now_ms(), 'payload' => $p));
    exit;
}

@set_time_limit(0);
ignore_user_abort(false);
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-store');
header('X-Accel-Buffering: no');
while (ob_get_level() > 0) @ob_end_flush();
ob_implicit_flush(true);

$lastEtag = '';
$endAt = time() + 25;
$nextTick = 0;
$file = vd_data_dir() . '/meta.json';
$lastMtime = 0;
$lastSize = -1;
$first = true;
echo "retry: 1000\n\n";
while (time() < $endAt && !connection_aborted()) {
    clearstatcache(true, $file);
    $mt = @md5_file($file);
    $sz = 0;
    if ($first || $mt !== $lastMtime) {
        $lastMtime = $mt; $first = false;
        $p = vd_player_payload(vd_load(), $screenId);
        $et = vd_etag($p);
        if ($et !== $lastEtag) {
            $lastEtag = $et;
            echo "event: state\ndata: " . json_encode(array('etag' => $et, 'now' => vd_now_ms(), 'payload' => $p)) . "\n\n";
        }
    }
    if (time() >= $nextTick) {
        $nextTick = time() + 5;
        if (!isset($_GET['preview'])) vd_touch_seen($screenId);
        echo "event: tick\ndata: " . json_encode(array('now' => vd_now_ms())) . "\n\n";
    }
    flush();
    usleep(400000);
}
