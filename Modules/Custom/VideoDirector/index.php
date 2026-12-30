<?php
/**
 * VideoDirector - Page de la régie : pilotage des écrans et édition des scènes, affichages, bandeaux et thèmes.
 */
require_once(dirname(__FILE__, 4) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');

CheckTourSession(true);
checkACL([AclModules, AclOutput], AclReadWrite);

$PAGE_TITLE = 'Régie vidéo';
$IncludeJquery = true;

$vdRoot = $CFG->ROOT_DIR . 'Modules/Custom/VideoDirector/';
$vdv = '167';
$JS_SCRIPT = array(
    '<link rel="stylesheet" href="' . $vdRoot . 'css/player.css?v=' . $vdv . '">',
    '<link rel="stylesheet" href="' . $vdRoot . 'css/regie.css?v=' . $vdv . '">',
    '<script>var VD_BASE = ' . json_encode($vdRoot) . ';</script>',
    '<script src="' . $vdRoot . 'js/core.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/listengine.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/widgets/results.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/widgets/startlist.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/widgets/livescore.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/widgets/bracket.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/widgets/roundrobin.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/widgets/podium.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/widgets/schedule.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/widgets/nextmatches.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/widgets/bestscores.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/widgets/clubrank.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/widgets/slideshow.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/widgets/display.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/sample.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/overlays.js?v=' . $vdv . '"></script>',
    '<script src="' . $vdRoot . 'js/regie.js?v=' . $vdv . '"></script>',
);

include('Common/Templates/head.php');
?>
<div class="vd" id="vd-app">Chargement…</div>
<div class="vd-msg" id="vd-msg"></div>
<?php
include('module_footer.php');
include('Common/Templates/tail.php');
