<?php
require_once(dirname(__FILE__, 4) . '/config.php');

CheckTourSession(true);
checkFullACL(AclCompetition, 'cData', AclReadWrite);

$PAGE_TITLE    = 'Blasons par catégorie';
$IncludeJquery = true;

$ccRoot = $CFG->ROOT_DIR . 'Modules/Custom/CustClass/';

$JS_SCRIPT = array(
    '<link rel="stylesheet" href="' . $ccRoot . 'custclass.css?v=' . filemtime(__DIR__ . '/custclass.css') . '">',
    '<script>var CC_AJAX = ' . json_encode($ccRoot . 'ajax.php') . ';</script>',
    '<script src="' . $ccRoot . 'custclass.js?v=' . filemtime(__DIR__ . '/custclass.js') . '"></script>',
);

include('Common/Templates/head.php');
?>

<table class="Tabella" style="width:100%;">
  <tr><th class="Title">Blasons par catégorie</th></tr>
</table>

<div id="ccCheck"></div>

<table class="Tabella cc-list">
  <thead>
    <tr id="ccHead"></tr>
  </thead>
  <tbody id="ccFaces"></tbody>
</table>

<div class="cc-actions">
  <input type="button" class="Button" id="ccNew" value="Nouveau blason">
  <input type="button" class="Button" id="ccReassign" value="Réaffecter les blasons des archers">
</div>

<div id="ccReassignBox" class="cc-box" hidden></div>

<div id="ccEditor" class="cc-box" hidden>
  <h3 id="ccEditorTitle"></h3>
  <div class="cc-row">
    <label>Nom <input type="text" id="ccName" maxlength="50" size="35"></label>
    <label><input type="checkbox" id="ccDefault"> Blason par défaut</label>
  </div>
  <div class="cc-row" id="ccDistances"></div>

  <p class="cc-help">
    Cochez les catégories qui tirent sur ce blason. Un clic sur un nom d'arme ou de catégorie coche toute
    la ligne ou la colonne. Une arme cochée en entier inclura aussi les catégories ajoutées plus tard.
  </p>
  <div class="cc-grid-wrap"><table class="cc-grid" id="ccGrid"></table></div>

  <div class="cc-row">
    <label class="cc-regexp">Filtre généré (modifiable : expression régulière)
      <input type="text" id="ccRegexp" spellcheck="false">
    </label>
    <span id="ccRegexpInfo"></span>
  </div>

  <div class="cc-row">
    <input type="button" class="Button" id="ccSave" value="Enregistrer">
    <input type="button" class="Button" id="ccCancel" value="Annuler">
    <span id="ccError" class="cc-error"></span>
  </div>
</div>

<?php
$moduleVersionFile = __DIR__ . '/version.json'; $moduleVersionInfo = is_file($moduleVersionFile) ? json_decode(file_get_contents($moduleVersionFile), true) : null; echo '<div style="text-align:right;font-size:.75em;color:#888;margin:8px 12px">CustClass ' . htmlspecialchars(isset($moduleVersionInfo['version']) ? 'v' . $moduleVersionInfo['version'] : 'dev') . '</div>';
include('Common/Templates/tail.php');
