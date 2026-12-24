<?php
require_once(dirname(__FILE__, 3) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');
require_once(dirname(__DIR__) . '/Qualification/models.php'); // QP_Blason, used by lib/order_modal.php

CheckTourSession(true);
checkACL(AclCompetition, AclReadOnly);

// Tournament info
$tourId = intval($_SESSION['TourId']);
$rsTour = safe_r_sql("SELECT ToName, ToCode, ToWhenFrom FROM Tournament WHERE ToId=" . $tourId);
$tour   = safe_fetch($rsTour);
$tourName = $tour ? htmlspecialchars($tour->ToName) : '';
$tourCode = $tour ? htmlspecialchars($tour->ToCode) : '';

// Date range (from DistanceInformation or FinSchedule)
$dateRange = '';
$rsDates = safe_r_sql("SELECT MIN(DiDay) minD, MAX(DiDay) maxD
                        FROM DistanceInformation
                        WHERE DiTournament=" . $tourId
                        . " AND DiDay IS NOT NULL AND DiDay != '0000-00-00'");
if ($rd = safe_fetch($rsDates)) {
    if ($rd->minD) $dateRange = $rd->minD . ($rd->maxD && $rd->maxD !== $rd->minD ? ' — ' . $rd->maxD : '');
}
if (!$dateRange) {
    $rsDates2 = safe_r_sql("SELECT MIN(FSScheduledDate) minD, MAX(FSScheduledDate) maxD
                             FROM FinSchedule WHERE FSTournament=" . $tourId
                             . " AND FSScheduledDate IS NOT NULL");
    if ($rd2 = safe_fetch($rsDates2)) {
        if ($rd2->minD) $dateRange = $rd2->minD . ($rd2->maxD && $rd2->maxD !== $rd2->minD ? ' — ' . $rd2->maxD : '');
    }
}

// Default duration parameters for the configuration
$equipeEchauffement = 15;
$equipeMatch        = 30;
$indivEchauffement  = 5;
$indivMatch         = 30;

$PAGE_TITLE    = 'Plan de cible — Finales';
$IncludeJquery = true;

//$svgBase = $CFG->ROOT_DIR . 'Modules/Custom/PlanFinales/svg/';
$svgBase = $CFG->ROOT_DIR . 'Common/Images/Targets/';
$pfRoot  = $CFG->ROOT_DIR . 'Modules/DragDropTarget/Final/';


$JS_SCRIPT = [
    '<link rel="stylesheet" href="' . $CFG->ROOT_DIR . 'Modules/DragDropTarget/lib/dragula.min.css">',
    '<link rel="stylesheet" href="' . $pfRoot . 'final.css?v=' . @filemtime(__DIR__ . '/final.css') . '">',
    '<link rel="stylesheet" href="' . $CFG->ROOT_DIR . 'Modules/DragDropTarget/lib/autoplan.css?v=' . @filemtime(dirname(__DIR__) . '/lib/autoplan.css') . '">',
    '<script src="' . $CFG->ROOT_DIR . 'Modules/DragDropTarget/lib/dragula.min.js"></script>',
    phpVars2js([
        'PF_ROOT' => $pfRoot,
        'PF_SVG' => $svgBase,
        'PF_AJAX' => $pfRoot . 'ajax.php',
        'PF_TOUR_DATE' => $tour ? $tour->ToWhenFrom : '',
    ]),
	phpVars2js([
		'Lng_CmdOk' => get_text('CmdOk'),
		'Lng_Close' => get_text('Close'),
		'Lng_Error' => get_text('Error'),
		'Lng_Target' => get_text('Target'),
		'Lng_Date' => get_text('Date', 'Tournament'),
		'Lng_Hour' => get_text('Hour', 'Tournament'),
		'Lng_Length' => get_text('Length', 'Tournament'),
		'Lng_OrisFinals' => get_text('OrisFinals', 'Tournament'),
		'Lng_Print' => get_text('Print', 'Tournament'),
		'Lng_PrintFOP' => get_text('PrintFOP', 'Tournament'),
		'Lng_PrintBlasonPlan' => get_text('PrintBlasonPlan', 'DragDropTarget'),
		'Lng_WarmUp' => get_text('WarmUp', 'Tournament'),
		'Lng_AddSlot' => get_text('AddSlot', 'DragDropTarget'),
		'Lng_AddTarget' => get_text('AddTarget', 'DragDropTarget'),
		'Lng_AlertSwitch1Wave' => get_text('AlertSwitch1Wave', 'DragDropTarget'),
		'Lng_ChangesNotSaved' => get_text('ChangesNotSaved', 'DragDropTarget'),
		'Lng_ClearSlot' => get_text('ClearSlot', 'DragDropTarget'),
		'Lng_CmdModify' => get_text('CmdModify', 'DragDropTarget'),
		'Lng_ConfirmRemoveSlot' => get_text('ConfirmRemoveSlot', 'DragDropTarget'),
		'Lng_ConfirmRemoveTarget' => get_text('ConfirmRemoveTarget', 'DragDropTarget'),
		'Lng_Conflict' => get_text('Conflict', 'DragDropTarget'),
		'Lng_LostUnsaved' => get_text('LostUnsaved', 'DragDropTarget'),
		'Lng_NotScheduled' => get_text('NotScheduled', 'DragDropTarget'),
		'Lng_TargetFree' => get_text('TargetFree', 'DragDropTarget'),
		'Lng_RemovePhase' => get_text('RemovePhase', 'DragDropTarget'),
		'Lng_RemoveSlot' => get_text('RemoveSlot', 'DragDropTarget'),
		'Lng_RemoveTarget' => get_text('RemoveTarget', 'DragDropTarget'),
		'Lng_Saved' => get_text('Saved', 'DragDropTarget'),
		'Lng_SavedWithError' => get_text('SavedWithError', 'DragDropTarget'),
		'Lng_Saving' => get_text('Saving', 'DragDropTarget'),
		'Lng_Split' => get_text('Split', 'DragDropTarget'),
		'Lng_Merge' => get_text('Merge', 'DragDropTarget'),
		'Lng_MergeNoRoom' => get_text('MergeNoRoom', 'DragDropTarget'),
		'Lng_Switch1Archer' => get_text('Switch1Archer', 'DragDropTarget'),
		'Lng_Switch1Wave' => get_text('Switch1Wave', 'DragDropTarget'),
		'Lng_Switch2Archers' => get_text('Switch2Archers', 'DragDropTarget'),
		'Lng_Switch2Waves' => get_text('Switch2Waves', 'DragDropTarget'),
		'Lng_Unknown' => get_text('Unknown', 'DragDropTarget'),
		'Lng_PopupBlocked' => get_text('PopupBlocked', 'DragDropTarget'),
		'Lng_Pause' => get_text('AutoPlanPause', 'DragDropTarget'),
		'Lng_WaitTimes' => get_text('WaitTimes', 'DragDropTarget'),
		'Lng_WaitDetail' => get_text('WaitDetail', 'DragDropTarget'),
		'Lng_WaitCategory' => get_text('WaitCategory', 'DragDropTarget'),
		'Lng_Start' => get_text('AutoPlanStart', 'DragDropTarget'),
		'Lng_End' => get_text('AutoPlanEnd', 'DragDropTarget'),
		'Lng_WaitSum' => get_text('AutoPlanWaitSum', 'DragDropTarget'),
		'Lng_WaitMax' => get_text('AutoPlanWaitMax', 'DragDropTarget'),
		'Lng_Min' => get_text('AutoPlanMin', 'DragDropTarget'),
		'Lng_DeleteWarmUp' => get_text('DeleteWarmUp', 'DragDropTarget'),
		'Lng_NoUnscheduledBlocks' => get_text('NoUnscheduledBlocks', 'DragDropTarget'),
		'Lng_TrainingExpand' => get_text('TrainingExpand', 'DragDropTarget'),
		'Lng_TrainingShrink' => get_text('TrainingShrink', 'DragDropTarget'),
		'Lng_WarmUpShort' => get_text('WarmUpShort', 'DragDropTarget'),
		'Lng_ErrorLoadingData' => get_text('ErrorLoadingData', 'Errors'),
		'Lng_ErrorSave' => get_text('ErrorSave', 'Errors'),
		'Lng_TargetFace' => get_text('TargetFace'),
		'Lng_Type' => get_text('Type', 'Tournament'),
		'Lng_GlobalRecap' => get_text('GlobalRecap', 'DragDropTarget'),
		'Lng_NoFaceInvolved' => get_text('NoFaceInvolved', 'DragDropTarget'),
		'Lng_FaceType' => get_text('FaceType', 'DragDropTarget'),
		'Lng_Quantity' => get_text('Quantity', 'DragDropTarget'),
		'Lng_Coeff' => get_text('Coeff', 'DragDropTarget'),
		'Lng_Total' => get_text('Total'),
		'Lng_GrandTotal' => get_text('GrandTotal', 'DragDropTarget'),
		'Lng_CopyCart' => get_text('CopyCart', 'DragDropTarget'),
    ]),
    '<script src="' . $CFG->ROOT_DIR . 'Modules/DragDropTarget/lib/blason.js?v=' . @filemtime(dirname(__DIR__) . '/lib/blason.js') . '"></script>',
    '<script src="' . $pfRoot . 'final.js?v=' . @filemtime(__DIR__ . '/final.js') . '"></script>',
    '<script src="' . $CFG->ROOT_DIR . 'Modules/DragDropTarget/lib/autoplan.js?v=' . @filemtime(dirname(__DIR__) . '/lib/autoplan.js') . '"></script>',
];


include('Common/Templates/head.php');
?>

<!-- =====================================================================
     Header
     ===================================================================== -->
<table class="Tabella" style="width:100%;">
  <tr>
    <th class="Title" colspan="3">
      <?= get_text('PrintFOP', 'Tournament') ?> — <?= get_text('Finals', 'Tournament') ?> — <span class="pf-tourcode"><?= $tourCode ?> / </span><?= $tourName ?>
    </th>
  </tr>
  <tr>
    <th class="Title" colspan="3"><?= htmlspecialchars($dateRange) ?></th>
  </tr>
</table>

<!-- =====================================================================
     Toolbar
     ===================================================================== -->
<div class="pf-toolbar">
  <input type="button" class="Button" id="btnSave" value="<?= htmlspecialchars(get_text('CmdSave')) ?>" onclick="pfSave()">
  <label class="pf-toolbar-lbl">
    <input type="checkbox" id="chkAutoShift" checked>
    <?= get_text('UpdateNextTimelines', 'DragDropTarget') ?>
  </label>
  <label class="pf-toolbar-lbl">
    <input type="checkbox" id="chkBlason" onchange="pfToggleBlasons(this.checked)">
    <?= get_text('ShowFaces', 'DragDropTarget') ?>
  </label>
  <input type="button" class="Button" value="🖨 <?= get_text('Print', 'Tournament') ?>" onclick="pfOpenPrintChoice()" title="<?= get_text('PrintPlan', 'DragDropTarget') ?>">
  <input type="button" class="Button" value="🎯 <?= get_text('PrintBlasonPlan', 'DragDropTarget') ?>" onclick="pfPrintBlasonPlan()" title="<?= get_text('PrintBlasonPlanTitle', 'DragDropTarget') ?>">
  <input type="button" class="Button" value="⏱ <?= htmlspecialchars(get_text('WaitTimes', 'DragDropTarget')) ?>" onclick="pfOpenWaitTimes()">
  <input type="button" class="Button" value="<?= htmlspecialchars(get_text('PrintTargetFacesSummary', 'Tournament')) ?>" onclick="pfOpenGlobalRecap()">
  <input type="button" class="Button" value="<?= htmlspecialchars(get_text('TargetFacesOrder', 'Tournament')) ?>" onclick="openOrder()">
  <input type="button" class="Button" value="⚙ <?= htmlspecialchars(get_text('AutoPlanButton', 'DragDropTarget')) ?>" onclick="fapOpen()" style="font-weight:bold;">
  <span id="pfStatus" class="pf-status"></span>
</div>

<!-- =====================================================================
     Layout: configuration | grid
     ===================================================================== -->
<div class="pf-layout">

  <!-- ---- Configuration panel (left) ---- -->
  <div class="pf-config-col">
    <div class="pf-config-panel">
      <div class="pf-config-title"><?= get_text('Configuration', 'DragDropTarget') ?></div>

      <div class="pf-config-section">
        <strong><?= get_text('Team') ?></strong>
        <div class="pf-config-row">
          <label><?= get_text('WarmUp', 'Tournament') ?></label>
          <input type="number" id="cfgEquipeEchauff" value="<?= $equipeEchauffement ?>" min="1" max="120" style="width:4em;" oninput="pfApplyConfigDuration()">
          <span>min</span>
        </div>
        <div class="pf-config-row">
          <label><?= get_text('Match', 'Tournament') ?></label>
          <input type="number" id="cfgEquipeMatch" value="<?= $equipeMatch ?>" min="1" max="120" style="width:4em;" oninput="pfApplyConfigDuration()">
          <span>min</span>
        </div>
      </div>

      <div class="pf-config-section">
        <strong><?= get_text('Individual') ?></strong>
        <div class="pf-config-row">
          <label><?= get_text('WarmUp', 'Tournament') ?></label>
          <input type="number" id="cfgIndivEchauff" value="<?= $indivEchauffement ?>" min="1" max="120" style="width:4em;" oninput="pfApplyConfigDuration()">
          <span>min</span>
        </div>
        <div class="pf-config-row">
          <label><?= get_text('Match', 'Tournament') ?></label>
          <input type="number" id="cfgIndivMatch" value="<?= $indivMatch ?>" min="1" max="120" style="width:4em;" oninput="pfApplyConfigDuration()">
          <span>min</span>
        </div>
      </div>

      <!-- Unscheduled phases -->
      <div class="pf-config-section" id="unscheduledPanel">
        <div class="pf-unsched-header">
          <strong><?= get_text('NotScheduled', 'DragDropTarget') ?></strong>
          <button class="pf-add-train-btn" onclick="pfOpenTrainModal()" title="<?= get_text('AddWarmup', 'DragDropTarget') ?>">＋ <?= get_text('WarmUp', 'Tournament') ?></button>
        </div>
        <div id="unscheduledList" class="pf-unscheduled-list">
          <em style="color:#999; font-size:.8em;"><?= get_text('Loading', 'Tournament') ?></em>
        </div>
      </div>

      <!-- Modal: choose the event for a new warm-up -->
      <div id="pfTrainModal" class="pf-train-modal" style="display:none;">
        <div class="pf-train-modal-inner">
          <div class="pf-train-modal-title"><?= get_text('AddWarmup', 'DragDropTarget') ?></div>
          <label class="pf-train-modal-lbl"><?= get_text('Event') ?>
            <select id="pfTrainEvSelect" class="pf-train-ev-select"></select>
          </label>
          <div class="pf-train-modal-btns">
            <button class="Button" onclick="pfAddTrainingConfirm()"><?= get_text('CmdAdd', 'DragDropTarget') ?></button>
            <button class="Button" onclick="pfCloseTrainModal()"><?= get_text('CmdCancel') ?></button>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- ---- Grid area (right) ---- -->
  <div class="pf-grid-col">
    <!-- Grid action buttons -->
    <div class="pf-grid-actions">
      <input type="button" class="Button" value="+ <?= get_text('Slot', 'DragDropTarget') ?>" onclick="pfAddSlot()" title="<?= get_text('AddSlot', 'DragDropTarget') ?>">
      <input type="button" class="Button" value="+ <?= get_text('Target') ?>"   onclick="pfAddTarget()" title="<?= get_text('AddTarget', 'DragDropTarget') ?>">
      <span class="pf-zoom-control" title="Zoom">
        🔍
        <input type="range" id="pfZoomSlider" min="50" max="150" step="5" value="100"
               oninput="pfSetZoom(this.value)">
        <span id="pfZoomLbl">100%</span>
      </span>
    </div>

    <!-- The grid itself -->
    <div id="pfGridWrap" class="pf-grid-wrap">
      <div id="pfLoading" style="padding:20px; color:#666;"><?= get_text('Loading', 'Tournament') ?></div>
      <div id="pfGrid"></div>
    </div>
  </div>

</div><!-- .pf-layout -->

<style>
#pfPrintChoice { display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:2500; align-items:center; justify-content:center; }
#pfPrintChoice .pfpc-box { background:#fff; width:min(520px,94vw); padding:14px 16px 12px; border-radius:6px; box-shadow:0 4px 20px #0006; }
#pfPrintChoice h3 { margin:0 0 10px; font-size:1.1em; text-align:center; }
#pfPrintChoice .pfpc-opt { display:block; width:100%; text-align:left; margin-bottom:8px; padding:8px 12px; border:1px solid #9ab; border-radius:4px; background:#f3f6fa; cursor:pointer; }
#pfPrintChoice .pfpc-opt:hover { background:#e3ecf7; border-color:#47a; }
#pfPrintChoice .pfpc-opt b { display:block; font-size:1em; }
#pfPrintChoice .pfpc-opt span { font-size:.85em; color:#555; }
#pfPrintChoice .pfpc-foot { text-align:right; }
</style>
<style>
#pfWait { display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:2500; align-items:center; justify-content:center; padding:1rem; }
#pfWait .pfw-box { background:#fff; width:min(980px,96vw); max-height:92vh; display:flex; flex-direction:column; padding:14px 16px 12px; border-radius:6px; box-shadow:0 4px 20px #0006; }
#pfWait h3 { margin:0 0 8px; font-size:1.1em; text-align:center; }
#pfWait .pfw-body { overflow:auto; flex:1; }
#pfWait table { border-collapse:collapse; width:100%; }
#pfWait th, #pfWait td { border:1px solid #bbb; padding:3px 7px; text-align:left; }
#pfWait th { background:#1e3a5a; color:#fff; }
#pfWait td.n, #pfWait th.n { text-align:right; white-space:nowrap; }
#pfWait .pfw-foot { text-align:right; margin-top:8px; }
</style>
<div id="pfWait" onclick="if(event.target===this)pfCloseWaitTimes()">
  <div class="pfw-box">
    <h3>⏱ <?= htmlspecialchars(get_text('WaitTimes', 'DragDropTarget')) ?></h3>
    <div class="pfw-body" id="pfWaitBody"></div>
    <div class="pfw-foot">
      <input type="button" class="Button" value="🖨 <?= htmlspecialchars(get_text('Print', 'Tournament')) ?>" onclick="pfPrintWaitTimes()">
      <input type="button" class="Button" value="<?= htmlspecialchars(get_text('Close')) ?>" onclick="pfCloseWaitTimes()">
    </div>
  </div>
</div>
<div id="pfPrintChoice" onclick="if(event.target===this)pfClosePrintChoice()">
  <div class="pfpc-box">
    <h3><?= htmlspecialchars(get_text('PrintFormatTitle', 'DragDropTarget')) ?></h3>
    <button type="button" class="pfpc-opt" onclick="pfClosePrintChoice(); pfPrint();">
      <b>🖨 <?= htmlspecialchars(get_text('PrintFormatCurrent', 'DragDropTarget')) ?></b>
      <span><?= htmlspecialchars(get_text('PrintFormatCurrentHint', 'DragDropTarget')) ?></span>
    </button>
    <button type="button" class="pfpc-opt" onclick="pfClosePrintChoice(); pfPrintCondensed();">
      <b>▦ <?= htmlspecialchars(get_text('PrintFormatCondensed', 'DragDropTarget')) ?></b>
      <span><?= htmlspecialchars(get_text('PrintFormatCondensedHint', 'DragDropTarget')) ?></span>
    </button>
    <div class="pfpc-foot"><input type="button" class="Button" value="<?= htmlspecialchars(get_text('Close')) ?>" onclick="pfClosePrintChoice()"></div>
  </div>
</div>

<!-- Tournament name (used by the global summary) -->

<?php include(dirname(__DIR__) . '/lib/order_modal.php'); ?>
<?php include(dirname(__DIR__) . '/lib/autoplan_modal.php'); ?>

<?php include(dirname(__DIR__) . '/module_footer.php'); ?>
<?php include('Common/Templates/tail.php'); ?>
