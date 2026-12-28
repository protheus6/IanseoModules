<?php
require_once(dirname(__FILE__, 3) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');

CheckTourSession(true);
checkFullACL(AclRoot, '', AclReadOnly);

$PAGE_TITLE    = 'CustomUpdater — Mise à jour des modules';
$IncludeJquery = true;

require_once(__DIR__ . '/lib/Fun_CustomUpdater.inc.php');

$cuRoot = $CFG->ROOT_DIR . 'Modules/Custom/CustomUpdater/';

$JS_SCRIPT = array(
    '<link rel="stylesheet" href="' . $cuRoot . 'customupdater.css">',
    '<script>var CU_AJAX = ' . json_encode($cuRoot . 'ajax.php') . ';</script>',
    '<script src="' . $cuRoot . 'customupdater.js"></script>',
);

include('Common/Templates/head.php');
?>

<table class="Tabella" style="width:100%;">
  <tr><th class="Title">CustomUpdater — Mise à jour des modules</th></tr>
</table>

<div class="cu-info">
  Les modules sont téléchargés depuis les releases GitHub des dépôts ci-dessous. Les fichiers actuels du module sont
  sauvegardés dans <code>Modules/Custom/CustomUpdater/backup/</code> avant chaque mise à jour.
  <br>Racine iAnseo : <code id="cuRoot">…</code>
  <span id="cuStatus"></span>
</div>

<?php
$cuH = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
foreach (CU_Repos() as $cuRepo => $cuCfg) { ?>
<div class="cu-repo" data-repo="<?= $cuH($cuRepo) ?>" data-type="<?= $cuH($cuCfg['type']) ?>">
  <h3><?= $cuH($cuCfg['label']) ?> <span class="cu-repo-id"><?= $cuH($cuCfg['repository']) ?><?= $cuCfg['type'] === 'git' ? ' → ' . $cuH($cuCfg['target']) . ' (contenu remplacé)' : '' ?></span></h3>
  <label>Branche :
    <select class="cu-branch">
      <?php foreach ($cuCfg['branches'] as $cuB) { ?>
      <option value="<?= $cuH($cuB) ?>"><?= $cuH($cuB) ?></option>
      <?php } ?>
    </select>
  </label>
  <input type="button" class="Button cu-check" value="Vérifier">
  <table class="Tabella cu-table">
    <thead>
      <tr><th><?= $cuCfg['type'] === 'git' ? 'Dossier' : 'Module' ?></th><th>Installée</th><th>Disponible</th><th>Date</th><th></th></tr>
    </thead>
    <tbody class="cu-body"><tr><td colspan="5">Chargement…</td></tr></tbody>
  </table>
</div>
<?php } ?>
<?php if (!CU_Repos()) { ?>
<p class="cu-error"><?= $cuH(isset($GLOBALS['CU_CONFIG_ERROR']) ? $GLOBALS['CU_CONFIG_ERROR'] : 'Aucun dépôt configuré (voir modules.json).') ?></p>
<?php } ?>

<?php include(__DIR__ . '/module_footer.php'); ?>
<?php include('Common/Templates/tail.php'); ?>
