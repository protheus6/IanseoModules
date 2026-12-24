<?php /* Target face order modal (logic in blason.js). Requires QP_Blason (Qualification/models.php). */ ?>
<!-- ============================================================
     Target face order modal (pure CSS, no JS framework)
     ============================================================ -->
<div id="orderModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,.4);
     align-items:center; justify-content:center; padding:1rem; z-index:2000;">
  <div id="orderCard" style="position:relative; background:#fff; width:min(800px,95vw); max-height:90vh;
       overflow:auto; border-radius:4px; box-shadow:0 6px 24px rgba(0,0,0,.3); padding:1rem;">
    <!-- Coefficients info (tooltip) -->
    <span title="<?= htmlspecialchars(QP_Blason::aliasForKey('TrgCOIndSmall-40')) ?> → ×5&#10;40cm → ×2"
          style="position:absolute;top:.65rem;right:2.4rem;width:1.1rem;height:1.1rem;line-height:1.1rem;
                 border:1px solid #888;border-radius:50%;color:#666;text-align:center;
                 font:italic bold .8rem Georgia,serif;cursor:help;">i</span>
    <button type="button"
            style="position:absolute;top:.5rem;right:.5rem;border:none;background:transparent;font-size:1.2rem;cursor:pointer;"
            onclick="closeOrder()">✕</button>
    <h3 style="text-align:center; margin:0 0 .5rem 0; font-size:1.1em;"><?= get_text('OrderFaces', 'DragDropTarget') ?></h3>

    <div style="display:flex; gap:.5rem; align-items:center; flex-wrap:wrap; margin-bottom:.5rem;">
      <label style="font-size:.85em;"><?= get_text('GlobalCoeff', 'DragDropTarget') ?></label>
      <input id="globalCoeff" type="number" step="1" min="0" value="1" style="width:5em;"
             oninput="applyGlobalCoeff(this.value)">
      <input type="button" class="Button" value="<?= get_text('CmdRefresh') ?>" onclick="refreshFromRecap()">
      <input type="button" class="Button" value="<?= get_text('AddRow', 'DragDropTarget') ?>"    onclick="addOrderRow()">
      <!-- Shows/hides the per-session columns: only there when the screen provides them -->
      <input type="button" class="Button" id="orderDetailBtn" style="display:none;" aria-pressed="true"
             value="<?= htmlspecialchars(get_text('WaitDetail', 'DragDropTarget')) ?>" onclick="toggleOrderDetail()">
    </div>

    <table class="Tabella" id="orderTable">
      <thead>
        <tr class="Main">
          <th><?= get_text('FaceType', 'DragDropTarget') ?></th>
          <th class="ord-qty-head" data-total-label="<?= htmlspecialchars(get_text('Total') . ' ' . get_text('Session')) ?>"><?= get_text('Quantity', 'DragDropTarget') ?></th>
          <th><?= get_text('Coeff', 'DragDropTarget') ?></th>
          <th><?= get_text('Total') ?></th>
        </tr>
      </thead>
      <tbody></tbody>
      <tfoot>
        <tr>
          <td colspan="3" class="Bold Right" id="orderGrandLabel"><?= get_text('GrandTotal', 'DragDropTarget') ?></td>
          <td class="Bold" id="orderGrandTotal">0</td>
        </tr>
      </tfoot>
    </table>

    <div style="text-align:right; margin-top:.5rem;">
      <input type="button" class="Button" value="<?= htmlspecialchars(get_text('Print', 'Tournament')) ?>"
             data-url="<?= $CFG->ROOT_DIR ?>Modules/DragDropTarget/lib/PrnOrder.php?scope=<?= basename(dirname($_SERVER['SCRIPT_NAME'])) === 'Final' ? 'final' : 'qualif' ?>" data-default-face="<?= htmlspecialchars(get_text('TargetFace')) ?>" onclick="printOrder(this.getAttribute('data-url'))">
      <input type="button" class="Button" value="<?= htmlspecialchars(get_text('Copy', 'DragDropTarget')) ?>" onclick="copyOrder()">
      <input type="button" class="Button" value="<?= htmlspecialchars(get_text('Close')) ?>" onclick="closeOrder()">
    </div>
  </div>
</div>
