<?php
/**
 * Pied de page du module : version + lien « Credits » ouvrant une fenêtre modale.
 * - version.json : écrit dans le zip par le pipeline de release ("dev" s'il est absent).
 * - credits.json : {"repository": "...", "author": "...", "contributors": ["..."]}
 * Libellés en anglais (aucune traduction standard iAnseo pour Author / Contributors).
 */
$mfName = 'DragDropTarget';
$mfRead = function ($file) {
    $path = __DIR__ . '/' . $file;
    $data = is_file($path) ? json_decode(file_get_contents($path), true) : null;
    return is_array($data) ? $data : array();
};
$mfH = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$mfVersion = $mfRead('version.json');
$mfCredits = $mfRead('credits.json');
$mfVer = isset($mfVersion['version']) ? 'v' . $mfVersion['version'] : 'dev';
$mfRepo = isset($mfCredits['repository']) ? (string)$mfCredits['repository'] : '';
$mfContrib = isset($mfCredits['contributors']) && is_array($mfCredits['contributors']) ? $mfCredits['contributors'] : array();
?>
<div style="text-align:right;font-size:.75em;color:#888;margin:8px 12px">
  <?= $mfH($mfName) ?> <?= $mfH($mfVer) ?><br>
  <a href="#" id="mfCreditsLink" style="color:#888">Credits</a>
</div>
<div id="mfCreditsModal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.45);z-index:10000;align-items:center;justify-content:center">
  <div style="background:#fff;color:#000;padding:18px 24px;border-radius:6px;min-width:280px;max-width:90%;box-shadow:0 4px 20px rgba(0,0,0,.4);font-size:14px">
    <h3 style="margin:0 0 10px">Credits</h3>
    <p style="margin:4px 0"><b>Module:</b> <?= $mfH($mfName) ?></p>
    <p style="margin:4px 0"><b>Version:</b> <?= $mfH($mfVer) ?></p>
    <?php if (preg_match('#^https?://#i', $mfRepo)) { ?>
    <p style="margin:4px 0"><b>Repository:</b> <a href="<?= $mfH($mfRepo) ?>" target="_blank" rel="noopener"><?= $mfH($mfRepo) ?></a></p>
    <?php } ?>
    <?php if (!empty($mfCredits['author'])) { ?>
    <p style="margin:4px 0"><b>Author:</b> <?= $mfH($mfCredits['author']) ?></p>
    <?php } ?>
    <?php if ($mfContrib) { ?>
    <p style="margin:4px 0"><b>Contributors:</b></p>
    <ul style="margin:2px 0 4px 20px;padding:0">
      <?php foreach ($mfContrib as $mfC) { ?><li><?= $mfH($mfC) ?></li><?php } ?>
    </ul>
    <?php } ?>
    <p style="text-align:right;margin:12px 0 0"><input type="button" class="Button" id="mfCreditsClose" value="Close"></p>
  </div>
</div>
<script>
(function () {
    var modal = document.getElementById('mfCreditsModal');
    function show(on) { modal.style.display = on ? 'flex' : 'none'; }
    document.getElementById('mfCreditsLink').addEventListener('click', function (e) { e.preventDefault(); show(true); });
    document.getElementById('mfCreditsClose').addEventListener('click', function () { show(false); });
    modal.addEventListener('click', function (e) { if (e.target === modal) show(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') show(false); });
})();
</script>
