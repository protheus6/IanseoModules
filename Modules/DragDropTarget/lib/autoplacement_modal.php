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
