<?php
/**
 * VideoDirector - Page affichée sur un écran : player.php?s=<numéro>. Aucune authentification (réseau local).
 */
$screen = max(1, (int)($_GET['s'] ?? 1));
$v = '168';
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<title>Écran <?= $screen ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="css/player.css?v=<?= $v ?>">
<link rel="stylesheet" href="css/compat.css?v=<?= $v ?>">
<style>html,body{margin:0;height:100%;background:#000;overflow:hidden;cursor:none}.vd-stage{left:50%;top:50%;position:absolute}</style>
</head>
<body>
<div id="vd-blank"></div>
<div id="vd-stage" class="vd-stage">
  <div class="vd-bg"></div>
  <div id="vd-layers"></div>
  <div id="vd-frame"></div>
  <div id="vd-overlays"></div>
  <div id="vd-status"></div>
</div>
<script src="js/compat.js?v=<?= $v ?>"></script>
<script src="js/legacy.js?v=<?= $v ?>"></script>
<script src="js/core.js?v=<?= $v ?>"></script>
<script src="js/mire.js?v=<?= $v ?>"></script>
<script src="js/listengine.js?v=<?= $v ?>"></script>
<script src="js/widgets/results.js?v=<?= $v ?>"></script>
<script src="js/widgets/startlist.js?v=<?= $v ?>"></script>
<script src="js/widgets/livescore.js?v=<?= $v ?>"></script>
<script src="js/widgets/bracket.js?v=<?= $v ?>"></script>
<script src="js/widgets/roundrobin.js?v=<?= $v ?>"></script>
<script src="js/widgets/podium.js?v=<?= $v ?>"></script>
<script src="js/widgets/schedule.js?v=<?= $v ?>"></script>
<script src="js/widgets/nextmatches.js?v=<?= $v ?>"></script>
<script src="js/widgets/bestscores.js?v=<?= $v ?>"></script>
<script src="js/widgets/clubrank.js?v=<?= $v ?>"></script>
<script src="js/widgets/slideshow.js?v=<?= $v ?>"></script>
<script src="js/widgets/display.js?v=<?= $v ?>"></script>
<script src="js/overlays.js?v=<?= $v ?>"></script>
<script>window.VD_SCREEN = <?= $screen ?>;</script>
<script src="js/player.js?v=<?= $v ?>"></script>
</body>
</html>
