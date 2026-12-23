<?php
require_once(dirname(__FILE__, 3) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');

CheckTourSession(true);
checkFullACL(AclRoot, '', AclReadOnly);

require_once(__DIR__ . '/lib/models.php');
$catalog = new FH_Catalog();
$themes = $catalog->getThemes();
$sections = $catalog->listSections();
$progress = $catalog->getProgress();

$PAGE_TITLE = 'fcnHelper — iAnseo Function Helper';
$IncludeJquery = true;

$fhRoot = $CFG->ROOT_DIR . 'Modules/Custom/fcnHelper/';

$JS_SCRIPT = [
    '<link rel="stylesheet" href="' . $fhRoot . 'css/fcnHelper.css">',
    '<script>var FH_AJAX = ' . json_encode($fhRoot . 'ajax.php') . ';</script>',
    '<script src="' . $fhRoot . 'js/fcnHelper.js"></script>',
];

include('Common/Templates/head.php');
?>

<table class="Tabella" style="width:100%;">
  <tr>
    <th class="Title" colspan="3">fcnHelper — iAnseo Function Helper</th>
  </tr>
  <tr>
    <th class="Title" colspan="3" style="font-weight:normal; font-size:.85em;">
      Search iAnseo core functions for module development.
    </th>
  </tr>
</table>

<div class="fh-layout">

  <div class="fh-sidebar">
    <div class="fh-panel">
      <div class="fh-panel-title">Search</div>
      <input type="text" id="fhQuery" class="fh-search-input" placeholder="Function name, keyword, dependency…" autocomplete="off">

      <div class="fh-panel-title" style="margin-top:14px;">Side</div>
      <div class="fh-switch" id="fhSideSwitch" role="group" aria-label="Client side / Server side">
        <button type="button" class="fh-switch-opt fh-switch-opt-active" data-value="">All</button>
        <button type="button" class="fh-switch-opt" data-value="server">Server Side (PHP)</button>
        <button type="button" class="fh-switch-opt" data-value="client">Client Side (JS)</button>
      </div>

      <div class="fh-panel-title" style="margin-top:14px;">Theme</div>
      <select id="fhTheme" class="fh-select">
        <option value="">— All themes —</option>
        <?php foreach ($themes as $t): ?>
          <option value="<?= htmlspecialchars($t['id']) ?>"><?= htmlspecialchars($t['label']) ?></option>
        <?php endforeach; ?>
      </select>

      <div class="fh-panel-title" style="margin-top:14px;">Section</div>
      <select id="fhSection" class="fh-select">
        <option value="">— All sections —</option>
        <?php foreach ($sections as $s): ?>
          <option value="<?= htmlspecialchars($s) ?>"><?= htmlspecialchars($s) ?></option>
        <?php endforeach; ?>
      </select>

      <div class="fh-panel-title" style="margin-top:14px;">Sort by</div>
      <select id="fhSort" class="fh-select">
        <option value="relevance">Relevance / name</option>
        <option value="name_asc">Name (A → Z)</option>
        <option value="name_desc">Name (Z → A)</option>
        <option value="date_desc">Last modified (newest first)</option>
        <option value="date_asc">Last modified (oldest first)</option>
      </select>

      <label class="fh-checkbox-lbl" style="margin-top:14px;">
        <input type="checkbox" id="fhEnrichedOnly">
        Documented only
      </label>
    </div>

    <div class="fh-panel" id="fhProgressPanel">
      <div class="fh-panel-title">Cataloging progress</div>
      <div id="fhProgressBody">Loading…</div>
    </div>
  </div>

  <div class="fh-main">

    <div class="fh-list-col">
      <div id="fhResultsMeta" class="fh-results-meta"></div>
      <div id="fhResultsList" class="fh-results-list"></div>
    </div>

    <div class="fh-detail-col">
      <div id="fhDetail" class="fh-detail">
        <div class="fh-detail-placeholder">Select a function from the list on the left to see its details here.</div>
      </div>
    </div>

  </div>

</div>

<?php $moduleVersionFile = __DIR__ . '/version.json'; $moduleVersionInfo = is_file($moduleVersionFile) ? json_decode(file_get_contents($moduleVersionFile), true) : null; echo '<div style="text-align:right;font-size:.75em;color:#888;margin:8px 12px">fcnHelper ' . htmlspecialchars(isset($moduleVersionInfo['version']) ? 'v' . $moduleVersionInfo['version'] : 'dev') . '</div>'; ?>
<?php include('Common/Templates/tail.php'); ?>
