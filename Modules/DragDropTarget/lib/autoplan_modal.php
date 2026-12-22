<?php
/* "Auto placement" modal of the Final target plan (logic in autoplan.js, engine in autoplan.inc.php). */
$_t = function (string $k): string { return htmlspecialchars(get_text($k, 'DragDropTarget'), ENT_QUOTES, 'UTF-8'); };
$_arrow = ' → ';
$_bl = ['team' => get_text('AutoPlanBlockTeam', 'DragDropTarget'), 'young' => get_text('AutoPlanBlockYoung', 'DragDropTarget'), 'adult' => get_text('AutoPlanBlockAdult', 'DragDropTarget')];
$_orders = [['team', 'young', 'adult'], ['team', 'adult', 'young'], ['young', 'adult', 'team'], ['adult', 'young', 'team'], ['young', 'team', 'adult'], ['adult', 'team', 'young']];
?>
<script>
var FAP_LNG = <?= json_encode([
    'computing'   => get_text('AutoPlanComputing', 'DragDropTarget'),
    'errCompute'  => get_text('AutoPlanErrCompute', 'DragDropTarget'),
    'pickDate'    => get_text('AutoPlanPickDate', 'DragDropTarget'),
    'pickEvent'   => get_text('AutoPlanPickEvent', 'DragDropTarget'),
    'confirm'     => get_text('AutoPlanConfirmApply', 'DragDropTarget'),
    'applied'     => get_text('AutoPlanApplied', 'DragDropTarget'),
    'summary'     => get_text('AutoPlanSummary', 'DragDropTarget'),
    'noEvents'    => get_text('AutoPlanNoEvents', 'DragDropTarget'),
    'firstPhase'  => get_text('AutoPlanFirstPhase', 'DragDropTarget'),
    'never'       => get_text('AutoPlanNever', 'DragDropTarget'),
    'oneWaveAlways' => get_text('AutoPlanOneWaveAlways', 'DragDropTarget'),
    'goldBronze'  => get_text('AutoPlanGoldBronze', 'DragDropTarget'),
    'noPause'     => get_text('AutoPlanNoPause', 'DragDropTarget'),
    'pauseAt'     => get_text('AutoPlanPauseAt', 'DragDropTarget'),
    'pauseDur'    => get_text('AutoPlanPauseDur', 'DragDropTarget'),
    'pause'       => get_text('AutoPlanPause', 'DragDropTarget'),
    'remove'      => get_text('RemoveSlot', 'DragDropTarget'),
    'time'        => get_text('Hour', 'Tournament'),
    'event'       => get_text('Event'),
    'start'       => get_text('AutoPlanStart', 'DragDropTarget'),
    'end'         => get_text('AutoPlanEnd', 'DragDropTarget'),
    'waitSum'     => get_text('AutoPlanWaitSum', 'DragDropTarget'),
    'waitMax'     => get_text('AutoPlanWaitMax', 'DragDropTarget'),
    'wave2'       => get_text('AutoPlanWave2', 'DragDropTarget'),
    'min'         => get_text('AutoPlanMin', 'DragDropTarget'),
], JSON_UNESCAPED_UNICODE) ?>;
</script>
<div id="fapModal" class="fap-modal" style="display:none">
 <div class="fap-box">
  <div class="fap-title"><?= $_t('AutoPlanTitle') ?> <span class="fap-x" onclick="fapClose()">✕</span></div>

  <div class="fap-acc-head" id="fapAccHead" onclick="fapToggleForm()"><span id="fapAccArrow">▼</span> <?= $_t('AutoPlanOptions') ?></div>
  <div id="fapForm">
  <div class="fap-cols">
    <fieldset class="fap-col"><legend><?= $_t('AutoPlanGeneral') ?></legend>
      <label><?= htmlspecialchars(get_text('Date', 'Tournament')) ?> <input type="date" id="fapDate"></label>
      <label><?= $_t('AutoPlanStart') ?> <input type="time" id="fapStart" value="09:30"></label>
      <label><?= $_t('AutoPlanTargets') ?> <input type="number" id="fapTargets" min="2" max="80" value="16" style="width:4em"></label>
      <label class="fap-chk"><input type="checkbox" id="fapRespect" checked> <?= $_t('AutoPlanRespect') ?></label>
      <label class="fap-chk"><?= $_t('AutoPlanWarmThr') ?> <input type="number" id="fapWarmThr" value="30" min="0" style="width:4em"> <?= $_t('AutoPlanMin') ?>
        <small>(<?= $_t('AutoPlanWarmThrNote') ?>)</small></label>
      <label class="fap-chk"><input type="checkbox" id="fapCenter" checked> <?= $_t('AutoPlanCenter') ?></label>
      <label class="fap-chk"><input type="checkbox" id="fapSync" checked> <?= $_t('AutoPlanSync') ?></label>
      <label class="fap-chk"><input type="checkbox" id="fapAlign" checked> <?= $_t('AutoPlanAlign') ?></label>
      <label class="fap-chk"><input type="checkbox" id="fapMix"> <?= $_t('AutoPlanMix') ?></label>
      <label class="fap-chk"><?= $_t('AutoPlanOrder') ?>
        <select id="fapOrder">
<?php foreach ($_orders as $o): ?>
          <option value="<?= implode(',', $o) ?>"><?= htmlspecialchars(implode($_arrow, array_map(fn($b) => $_bl[$b], $o))) ?></option>
<?php endforeach; ?>
        </select></label>
    </fieldset>
    <fieldset class="fap-col"><legend><?= $_t('AutoPlanDurations') ?></legend>
      <table class="fap-tbl">
        <tr><th></th><th><?= htmlspecialchars(get_text('Individual')) ?></th><th><?= htmlspecialchars(get_text('Team')) ?></th></tr>
        <tr><td><?= htmlspecialchars(get_text('Match', 'Tournament')) ?></td><td><input type="number" id="fapMatchInd" value="30" min="1"></td><td><input type="number" id="fapMatchTeam" value="30" min="1"></td></tr>
        <tr><td><?= htmlspecialchars(get_text('WarmUp', 'Tournament')) ?></td><td><input type="number" id="fapWarmInd" value="5" min="0"></td><td><input type="number" id="fapWarmTeam" value="15" min="0"></td></tr>
      </table>
    </fieldset>
    <fieldset class="fap-col"><legend><?= $_t('AutoPlanPauses') ?> <a href="#" onclick="fapAddPause();return false">+ <?= $_t('AutoPlanAdd') ?></a></legend>
      <div id="fapPauses"><em class="fap-none"><?= $_t('AutoPlanNoPause') ?></em></div>
      <small><?= $_t('AutoPlanPauseNote') ?></small>
    </fieldset>
  </div>

  <div class="fap-blocks">
<?php foreach (['team' => 'AutoPlanBlockTeamTitle', 'young' => 'AutoPlanBlockYoungTitle', 'adult' => 'AutoPlanBlockAdultTitle'] as $b => $k): ?>
    <fieldset class="fap-block"><legend><?= $_t($k) ?> <a href="#" onclick="fapAll('<?= $b ?>',1);return false"><?= $_t('AutoPlanAll') ?></a> / <a href="#" onclick="fapAll('<?= $b ?>',0);return false"><?= $_t('AutoPlanNone') ?></a></legend>
      <div id="fapEv_<?= $b ?>" class="fap-evlist"></div>
      <div class="fap-struct">
        <label><input type="radio" name="fapStruct_<?= $b ?>" value="flow"<?= $b !== 'adult' ? ' checked' : '' ?>> <?= $_t('AutoPlanStructFlow') ?></label>
        <label><input type="radio" name="fapStruct_<?= $b ?>" value="grand"<?= $b === 'adult' ? ' checked' : '' ?>> <?= $_t('AutoPlanStructGrand') ?></label>
      </div>
<?php if ($b === 'team'): ?>
      <small><?= $_t('AutoPlanTeamNote') ?></small>
<?php else: ?>
      <div class="fap-thr"><label><?= $_t('AutoPlanOneArcher') ?> <select id="fapOne_<?= $b ?>"></select></label>
      <label><?= $_t('AutoPlanOneWave') ?> <select id="fapWave_<?= $b ?>"></select></label></div>
<?php endif; ?>
    </fieldset>
<?php endforeach; ?>
  </div>
  </div><!-- #fapForm -->

  <div class="fap-btns">
    <span id="fapStatus"></span>
    <input type="button" class="Button" value="<?= $_t('AutoPlanGenerate') ?>" onclick="fapGenerate()">
    <input type="button" class="Button" id="fapApplyBtn" value="<?= $_t('AutoPlanApply') ?>" onclick="fapApply()" disabled>
    <input type="button" class="Button" value="<?= $_t('AutoPlanClose') ?>" onclick="fapClose()">
  </div>
  <div id="fapSummary"></div>
  <div id="fapPreview"></div>
 </div>
</div>
