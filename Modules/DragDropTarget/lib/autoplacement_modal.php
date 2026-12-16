<?php /* "Placement Auto" modal (logic in autoplacement.js). */ ?>
<script>
var AP_LNG = <?= json_encode([
    'computing'     => get_text('AutoPlacementComputing', 'DragDropTarget'),
    'applying'      => get_text('AutoPlacementApplying', 'DragDropTarget'),
    'errCompute'    => get_text('AutoPlacementErrCompute', 'DragDropTarget'),
    'errApply'      => get_text('AutoPlacementErrApply', 'DragDropTarget'),
    'noBlason'      => get_text('AutoPlacementNoBlason', 'DragDropTarget'),
    'nonPlaced'     => get_text('AutoPlacementNonPlaced', 'DragDropTarget'),
    'nonPlacedNow'  => get_text('AutoPlacementNonPlacedNow', 'DragDropTarget'),
    'loseSeat'      => get_text('AutoPlacementLoseSeat', 'DragDropTarget'),
    'optimal'       => get_text('AutoPlacementAlreadyOptimal', 'DragDropTarget'),
    'selected'      => get_text('AutoPlacementSelected', 'DragDropTarget'),
    'cascadeOn'     => get_text('AutoPlacementCascadeOn', 'DragDropTarget'),
    'cascadeOff'    => get_text('AutoPlacementCascadeOff', 'DragDropTarget'),
    'moved'         => get_text('AutoPlacementMoved', 'DragDropTarget'),
    'skipped'       => get_text('AutoPlacementSkipped', 'DragDropTarget'),
    'current'       => get_text('AutoPlacementCurrent', 'DragDropTarget'),
    'proposed'      => get_text('AutoPlacementProposed', 'DragDropTarget'),
    'archer'        => get_text('Archer'),
    'club'          => get_text('Country'),
    'face'          => get_text('TargetFace'),
    'distance'      => get_text('Distance', 'Tournament'),
], JSON_UNESCAPED_UNICODE) ?>;
</script>
<style>
#apModal { display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); align-items:center; justify-content:center; padding:1rem; z-index:2500; }
#apCard { position:relative; background:#fff; width:min(900px,96vw); max-height:92vh; display:flex; flex-direction:column; border-radius:4px; box-shadow:0 6px 24px rgba(0,0,0,.3); padding:1rem; }
#apCard h3 { text-align:center; margin:0 0 .5rem 0; font-size:1.1em; }
#apClose { position:absolute; top:.5rem; right:.5rem; border:none; background:transparent; font-size:1.2rem; cursor:pointer; }
#apBody { overflow:auto; flex:1; min-height:80px; }
#apOpts { display:flex; gap:1.2rem; align-items:center; flex-wrap:wrap; margin-bottom:.5rem; padding:.4rem .6rem; background:#f3f6fa; border:1px solid #cdd7e3; font-size:.9em; }
#apBar { display:flex; gap:1rem; align-items:center; flex-wrap:wrap; margin-bottom:.5rem; font-size:.9em; }
#apBar .ap-count { font-weight:bold; }
.ap-table { border-collapse:collapse; width:100%; font-size:.88em; }
.ap-table th, .ap-table td { border:1px solid #ccc; padding:2px 8px; text-align:left; }
.ap-table th { background:#e8edf3; position:sticky; top:0; }
.ap-table tr.ap-changed td { background:#fff4d6; }
.ap-table tr.ap-changed.ap-off td { background:#f4f4f4; color:#999; text-decoration:line-through; }
.ap-table tr.ap-same td { color:#888; }
.ap-warn { margin:6px 0; padding:6px 10px; background:#fde8e8; border:1px solid #e0a0a0; font-size:.88em; }
.ap-warn ul { margin:.3em 0 0 1.2em; padding:0; }
#apFooter { display:flex; justify-content:space-between; align-items:center; margin-top:.6rem; gap:1rem; }
#apStatus { font-size:.88em; }
#apStatus.ap-err { color:#c00; font-weight:bold; }
</style>

<div id="apModal">
  <div id="apCard">
    <button type="button" id="apClose" onclick="closeAutoPlacement()">✕</button>
    <h3><?= get_text('AutoPlacement', 'DragDropTarget') ?></h3>
    <div id="apOpts">
      <label><?= get_text('AutoPlacementOptCategories', 'DragDropTarget') ?> :
        <select id="apOptCat">
          <option value="mixed"><?= get_text('AutoPlacementCatMixed', 'DragDropTarget') ?></option>
          <option value="grouped"><?= get_text('AutoPlacementCatGrouped', 'DragDropTarget') ?></option>
        </select>
      </label>
      <label><?= get_text('AutoPlacementOptOrder', 'DragDropTarget') ?> :
        <select id="apOptOrder">
          <option value="default"><?= get_text('AutoPlacementOrderDefault', 'DragDropTarget') ?></option>
          <option value="alpha"><?= get_text('AutoPlacementOrderAlpha', 'DragDropTarget') ?></option>
          <option value="random"><?= get_text('AutoPlacementOrderRandom', 'DragDropTarget') ?></option>
        </select>
        <input type="button" class="Button" id="apNewDraw" style="display:none;" value="<?= htmlspecialchars(get_text('AutoPlacementNewDraw', 'DragDropTarget')) ?>">
      </label>
      <label><?= get_text('AutoPlacementOptClubs', 'DragDropTarget') ?> :
        <select id="apOptClub">
          <option value="spread"><?= get_text('AutoPlacementClubsSpread', 'DragDropTarget') ?></option>
          <option value="grouped"><?= get_text('AutoPlacementClubsGrouped', 'DragDropTarget') ?></option>
          <option value="free"><?= get_text('AutoPlacementClubsFree', 'DragDropTarget') ?></option>
        </select>
      </label>
      <label><?= get_text('AutoPlacementOptFaces', 'DragDropTarget') ?> :
        <select id="apOptFace">
          <option value="mixed"><?= get_text('AutoPlacementFacesMixed', 'DragDropTarget') ?></option>
          <option value="identical"><?= get_text('AutoPlacementFacesIdentical', 'DragDropTarget') ?></option>
        </select>
      </label>
      <?php
        $apAth   = isset($session) ? intval($session->ath) : 4;
        $apFirst = isset($session) ? intval($session->firstTarget) : 1;
        $apLast  = isset($session) ? $apFirst + intval($session->targets) - 1 : 0;
      ?>
      <label><?= get_text('AutoPlacementOptMax', 'DragDropTarget') ?> :
        <select id="apOptMax">
          <option value="0"><?= get_text('AutoPlacementMaxAll', 'DragDropTarget') ?> (<?= $apAth ?>)</option>
          <?php for ($i = $apAth - 1; $i >= 1; $i--): ?>
            <option value="<?= $i ?>"><?= $i ?></option>
          <?php endfor; ?>
        </select>
      </label>
      <label><?= get_text('AutoPlacementOptRange', 'DragDropTarget') ?> :
        <?= get_text('AutoPlacementRangeFrom', 'DragDropTarget') ?>
        <input type="number" id="apOptFrom" min="<?= $apFirst ?>" max="<?= $apLast ?>" placeholder="<?= $apFirst ?>" style="width:4.5em;">
        <?= get_text('AutoPlacementRangeTo', 'DragDropTarget') ?>
        <input type="number" id="apOptTo" min="<?= $apFirst ?>" max="<?= $apLast ?>" placeholder="<?= $apLast ?>" style="width:4.5em;">
      </label>
      <label><input type="checkbox" id="apOptKeep"> <?= get_text('AutoPlacementKeep', 'DragDropTarget') ?></label>
    </div>
    <div id="apBar">
      <label><input type="checkbox" id="apCheckAll" onchange="apToggleAll(this.checked)"> <?= get_text('SelectAll') ?></label>
      <label><input type="checkbox" id="apShowSame" onchange="apRenderRows()"> <?= get_text('AutoPlacementShowSame', 'DragDropTarget') ?></label>
      <span class="ap-count" id="apCount"></span>
    </div>
    <div id="apBody"></div>
    <div id="apFooter">
      <span id="apStatus"></span>
      <span>
        <input type="button" class="Button" id="apValidate" value="<?= htmlspecialchars(get_text('AutoPlacementValidate', 'DragDropTarget')) ?>" style="font-weight:bold;" onclick="apValidate()">
        <input type="button" class="Button" value="<?= htmlspecialchars(get_text('Close')) ?>" onclick="closeAutoPlacement()">
      </span>
    </div>
  </div>
</div>
