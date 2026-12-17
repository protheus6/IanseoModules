/* Tile button icons (inline SVG, drawn in currentColor) */
var PF_ICON_SPLIT = '<svg viewBox="0 0 16 16" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="1.5" y="3" width="13" height="10" rx="1.5"/><path d="M8 3v10"/><path d="M5.5 6.5 3.5 8l2 1.5M10.5 6.5 12.5 8l-2 1.5"/></svg>';
var PF_ICON_MERGE = '<svg viewBox="0 0 16 16" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="1.5" y="3" width="13" height="10" rx="1.5"/><path d="M2.5 8h3.5M13.5 8H10"/><path d="M4.5 6 6.5 8l-2 2M11.5 6 9.5 8l2 2"/></svg>';
var PF_ICON_OK = '<svg viewBox="0 0 16 16" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 8.5l3.2 3.2L13 4.8"/></svg>';
var PF_ICON_X = '<svg viewBox="0 0 16 16" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M3.5 3.5l9 9M12.5 3.5l-9 9"/></svg>';
var PF_ICON_CLEAR = '<svg viewBox="0 0 16 16" width="13" height="13" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2v9M4.5 7.5 8 11l3.5-3.5M3 14h10"/></svg>';
var PF_ICON_PLUS = '<svg viewBox="0 0 16 16" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M8 3v10M3 8h10"/></svg>';
var PF_ICON_EDIT = '<svg viewBox="0 0 16 16" width="11" height="11" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M10.5 2.5l3 3L5 14H2v-3z"/></svg>';
var PF_ICON_ONE = '<svg viewBox="0 0 16 16" width="14" height="14" fill="currentColor"><circle cx="8" cy="5" r="2.6"/><path d="M4 14v-1.5a4 4 0 0 1 8 0V14z"/></svg>';
var PF_ICON_TWO = '<svg viewBox="0 0 20 16" width="18" height="14" fill="currentColor"><circle cx="6" cy="5" r="2.4"/><path d="M2.4 14v-1.5a3.6 3.6 0 0 1 7.2 0V14z"/><circle cx="14" cy="5" r="2.4"/><path d="M10.4 14v-1.5a3.6 3.6 0 0 1 7.2 0V14z"/></svg>';

/**
 * PlanFinales — Finals target plan
 * Dependencies: jQuery, Dragula
 */

/* ============================================================
   Global state
   ============================================================ */
var pfData              = null;   // {targets, slots, unscheduled, events}
var pfDeletedTrainings  = [];     // fwKeys of deleted trainings (sent on save)
var pfDrake             = null;   // Dragula instance
var pfShowBlason        = false;  // display SVG target faces
var pfDirty             = false;  // unsaved changes
var pfUnschedCollapsed  = {};     // {evCode: bool} — collapsed groups in the unscheduled panel
var pfZoom              = 100;    // grid zoom level in % (50–150)
var pfConflictIds       = {};     // {event|phase|teamEvent: message} — detected order conflicts
var pfEventFacesCache   = null;   // {evCode: {svg, label}} — cached result of getTargetFaces

/* ============================================================
   Layout adjustment (CSS flex handles height automatically)
   Only clears inline styles that the template might impose.
   ============================================================ */
function pfAdjustLayout() {
    // Clear any residual inline height on the layout
    var layout = document.querySelector('.pf-layout');
    if (layout) layout.style.height = '';
}

/* ============================================================
   Grid zoom (slider)
   Scales the CSS dimension variables + font.
   ============================================================ */
function pfSetZoom(val) {
    pfZoom = parseInt(val, 10);
    var f  = pfZoom / 100;

    var wSlot   = Math.round(140 * f) + 'px';
    var wTarget = Math.round(75  * f) + 'px';
    var wAdd    = Math.round(28  * f) + 'px';
    var hRow    = Math.round(90  * f) + 'px';
    var hWave   = Math.round(68  * f) + 'px';
    var font    = (0.88 * f).toFixed(3) + 'em';

    // 1. Update CSS variables (used by all non-table elements)
    var r = document.documentElement;
    r.style.setProperty('--pf-col-slot',    wSlot);
    r.style.setProperty('--pf-col-target',  wTarget);
    r.style.setProperty('--pf-col-add',     wAdd);
    r.style.setProperty('--pf-row-h',       hRow);
    r.style.setProperty('--pf-wave-row-h',  hWave);
    r.style.setProperty('--pf-font-scale',  font);

    // 2. Force width directly on <col> elements (table-layout:fixed
    //    does not always react to CSS variable changes)
    document.querySelectorAll('col.pf-col-slot').forEach(function (c) {
        c.style.width = wSlot;
    });
    document.querySelectorAll('col.pf-col-target').forEach(function (c) {
        c.style.width = wTarget;
    });
    document.querySelectorAll('col.pf-col-add').forEach(function (c) {
        c.style.width = wAdd;
    });

    // 3. Update the label and slider
    var lbl    = document.getElementById('pfZoomLbl');
    var slider = document.getElementById('pfZoomSlider');
    if (lbl)    lbl.textContent = pfZoom + '%';
    if (slider) slider.value   = pfZoom;

    // 4. Persist in localStorage
    try { localStorage.setItem('pfZoom', pfZoom); } catch (e) {}
	pfUniCellWidth();
}

/* ============================================================
   Initialisation
   ============================================================ */
$(function () {
    pfAdjustLayout();
    $(window).on('resize', pfAdjustLayout);
    // Restore zoom from localStorage
    try {
        var savedZoom = parseInt(localStorage.getItem('pfZoom'), 10);
        if (savedZoom >= 50 && savedZoom <= 150) pfZoom = savedZoom;
    } catch (e) {}
    pfSetZoom(pfZoom);
    pfInitHover();
    pfLoad();
});

/* ============================================================
   Add / delete trainings
   ============================================================ */

/** Computes the rgba color of a training block for a given evCode.
 *  First looks for an existing tile of the same event, otherwise generates via hash. */
function pfGetTrainingColor(evCode) {
    var allBlocks = [];
    (pfData.slots || []).forEach(function (s) {
        (s.blocks || []).forEach(function (b) { allBlocks.push(b); });
    });
    (pfData.unscheduled || []).forEach(function (b) { allBlocks.push(b); });

    var existing = null;
    for (var i = 0; i < allBlocks.length; i++) {
        if (allBlocks[i].event === evCode) { existing = allBlocks[i]; break; }
    }
    if (existing) {
        // Training block (rgba) → reuse directly
        if (existing.type === 'training') return existing.color;
        // Phase block (hex) → derive the rgba version
        var hex = (existing.color + '').replace('#', '');
        if (hex.length === 6) {
            var r = parseInt(hex.slice(0,2), 16);
            var g = parseInt(hex.slice(2,4), 16);
            var b = parseInt(hex.slice(4,6), 16);
            return 'rgba(' + r + ',' + g + ',' + b + ',0.45)';
        }
    }
    // Fallback: deterministic hash on evCode (mirrors PHP generatePastelColor)
    var h = 0;
    for (var j = 0; j < evCode.length; j++) {
        h = (((h << 5) - h) + evCode.charCodeAt(j)) | 0;
    }
    h = Math.abs(h);
    return 'rgba(' + (127 + (h % 128)) + ',' + (127 + ((h >>> 8) % 128)) + ',' + (127 + ((h >>> 16) % 128)) + ',0.45)';
}

/** Opens the event selection modal to add a training. */
function pfOpenTrainModal() {
    var sel = document.getElementById('pfTrainEvSelect');
    sel.innerHTML = '';
    (pfData.events || []).forEach(function (ev) {
        var opt = document.createElement('option');
        opt.value       = ev.code;
        opt.dataset.te  = ev.teamEvent;
        opt.textContent = ev.code + (ev.label ? '  — ' + ev.label : '');
        sel.appendChild(opt);
    });
    document.getElementById('pfTrainModal').style.display = '';
}

function pfCloseTrainModal() {
    document.getElementById('pfTrainModal').style.display = 'none';
}

/** Creates the training block and adds it to the unscheduled list. */
function pfAddTrainingConfirm() {
    var sel       = document.getElementById('pfTrainEvSelect');
    var evCode    = sel.value;
    var teamEvent = parseInt(sel.options[sel.selectedIndex].dataset.te) || 0;
    if (!evCode) return;

    // Unique client-side ID (empty fwKey = new → INSERT on save)
    var uid = 'trn_new_' + evCode.replace(/\W/g,'_') + '_' + Date.now();
    var block = {
        id:         uid,
        type:       'training',
        teamEvent:  teamEvent,
        event:      evCode,
        eventLabel: evCode,
        color:      pfGetTrainingColor(evCode),
        targetList: [],
        waveRow:    0,
        fwKey:      ''   // empty → server-side INSERT on next save
    };
    pfData.unscheduled.push(block);
    pfDirty = true;
    pfCloseTrainModal();
    pfLoadUnscheduled();
    pfRefreshDragula();
}

/** Permanently deletes an unscheduled training. */
function pfDeleteTraining(blockId, ev) {
    if (ev && ev.stopPropagation) ev.stopPropagation();
    var idx = pfData.unscheduled.findIndex(function (b) { return b.id === blockId; });
    if (idx === -1) return;
    var block = pfData.unscheduled[idx];
    // If fwKey is non-empty: mark for deletion in the database on next save
    if (block.fwKey) {
        pfDeletedTrainings.push(block.fwKey);
    }
    pfData.unscheduled.splice(idx, 1);
    pfDirty = true;
    pfLoadUnscheduled();
    pfRefreshDragula();
}

/* ============================================================
   Highlight tiles of the same category on hover
   ============================================================ */
function pfInitHover() {
    // Delegated on document: survives pfRender() calls that recreate tiles
    $(document).on('mouseenter', '.pf-tile', function () {
        var evCode = $(this).data('pfEvent');
        $('.pf-tile').each(function () {
            if ($(this).data('pfEvent') === evCode) {
                $(this).addClass('pf-tile-hl').removeClass('pf-tile-dim');
            } else {
                $(this).addClass('pf-tile-dim').removeClass('pf-tile-hl');
            }
        });
    });
    $(document).on('mouseleave', '.pf-tile', function () {
        $('.pf-tile').removeClass('pf-tile-hl pf-tile-dim');
    });
}

function pfLoad() {
    $.getJSON(PF_AJAX + '?action=getData', function (data) {
        pfData = data.data;
        pfDeletedTrainings = [];   // reset the deletion list after loading
        pfNormalizeWaveBlocks();   // auto-split multi-wave blocks from the database
        if (typeof fapFillGaps === 'function') fapFillGaps();   // empty row for each gap between slots (breaks...)
        $('#pfLoading').hide();
        pfRender();
        pfInitDragula();
        pfLoadUnscheduled();
    }).fail(function () {
        $('#pfLoading').text(Lng_ErrorLoadingData);
    });
}

/* ============================================================
   Multi-wave block normalisation (loading from DB)
   If a block has more matches than unique targets → split into wave sub-blocks
   ============================================================ */
function pfNormalizeWaveBlocks() {
    pfData.slots.forEach(function (slot) {
        var newBlocks = [];
        slot.blocks.forEach(function (blk) {
            if (blk.type !== 'phase' || !blk.matches || blk.matches.length === 0) {
                newBlocks.push(blk);
                return;
            }
            // Count actually assigned unique targets
            var targetSet = {};
            blk.matches.forEach(function (m) { if (m.target > 0) targetSet[m.target] = true; });
            var uniqueCount = Object.keys(targetSet).length;

            if (uniqueCount <= 1 || blk.matches.length <= uniqueCount) {
                // No wave mode (requires at least 2 distinct targets to create waves)
                newBlocks.push(blk);
                return;
            }

            // Wave mode detected.
            // Group matches BY TARGET (regardless of their order in the DB),
            // then interleave: wave 0 = 1st match of each target,
            //                  wave 1 = 2nd match of each target, etc.
            // This guarantees 1 match per target per wave, with no assumption about DB order.
            var sortedTargets = Object.keys(targetSet).map(Number).sort(function (a, b) { return a - b; });
            var targetGroups  = {};
            sortedTargets.forEach(function (t) { targetGroups[t] = []; });
            blk.matches.forEach(function (m) {
                if (m.target > 0 && targetGroups[m.target] !== undefined) {
                    targetGroups[m.target].push(m);
                }
            });

            var waveCount = Math.max.apply(null, sortedTargets.map(function (t) { return targetGroups[t].length; }));
            var baseId    = blk.id;

            for (var wv = 0; wv < waveCount; wv++) {
                var waveMatches = [];
                sortedTargets.forEach(function (t) {
                    if (targetGroups[t][wv]) waveMatches.push(targetGroups[t][wv]);
                });
                if (!waveMatches.length) continue;
                var waveBlk          = JSON.parse(JSON.stringify(blk));
                waveBlk.id           = wv === 0 ? baseId : (baseId + '_w' + wv);
                waveBlk.baseBlockId  = baseId;
                waveBlk.waveRow      = wv;
                waveBlk.matches      = waveMatches;
                waveBlk.targetList   = sortedTargets.slice();
                newBlocks.push(waveBlk);
            }
        });
        slot.blocks = newBlocks;
    });
}

/* ============================================================
   Grid rendering
   ============================================================ */
function pfRender() {
    // Save scroll position before replacing the DOM
    var container  = document.querySelector('.pf-grid-wrap');
    var scrollLeft = container ? container.scrollLeft : 0;
    var scrollTop  = container ? container.scrollTop  : 0;

    pfComputeConflicts();
    var html = pfBuildTable();
    $('#pfGrid').html(html);
    pfInitSlotEditors();
    // Re-apply zoom on the <col> elements recreated by the render
    pfSetZoom(pfZoom);

    // Restore scroll position
    if (container) {
        container.scrollLeft = scrollLeft;
        container.scrollTop  = scrollTop;
    }
}

/* ============================================================
   Order conflict detection (child phase before parent phase)
   ============================================================ */

/** Returns the prerequisite phase number for a given phase.
 *  Hierarchy: 1/16(16) → 1/8(8) → 1/4(4) → 1/2(2) → Gold(0) + Bronze(1) */
function pfGetPrereqPhase(phase) {
    if (phase === 0 || phase === 1) return 2;   // Or / Bronze ← demi-finale
    if (phase >= 2) return phase * 2;            // 1/2 ← 1/4, 1/4 ← 1/8, etc.
    return null;
}

/** Start timestamp (ms) of a time slot. */
function pfSlotStartMs(slot) {
    return new Date(slot.date + 'T' + slot.time + ':00').getTime();
}

/** End timestamp (ms) of a time slot (all waves included). */
function pfSlotEndMs(slot) {
    var waves = parseInt(slot.waves, 10) || 1;
    var dur   = parseInt(slot.duration, 10) || 0;
    return pfSlotStartMs(slot) + waves * dur * 60000;
}

/** Rebuilds pfConflictIds from pfData.
 *  Key: "event|phase|teamEvent" → conflict message.
 *  A block is in conflict if its slot starts before the end of its parent-phase slot
 *  for the same event. */
function pfComputeConflicts() {
    pfConflictIds = {};
    if (!pfData || !pfData.slots) return;

    // Collect all placed blocks (phase type only)
    var placed = [];
    pfData.slots.forEach(function (slot) {
        (slot.blocks || []).forEach(function (blk) {
            if (blk.type === 'phase') {
                placed.push({ block: blk, slot: slot });
            }
        });
    });

    placed.forEach(function (item) {
        var blk  = item.block;
        var slot = item.slot;
        var phase = parseInt(blk.phase, 10);
        var prereqPhase = pfGetPrereqPhase(phase);
        if (prereqPhase === null || isNaN(prereqPhase)) return;

        var childStart = pfSlotStartMs(slot);

        placed.forEach(function (prereqItem) {
            var pb = prereqItem.block;
            var ps = prereqItem.slot;
            if (pb === blk) return;
            if (pb.event !== blk.event) return;
            if (String(pb.teamEvent) !== String(blk.teamEvent)) return;
            if (parseInt(pb.phase, 10) !== prereqPhase) return;

            var prereqEnd = pfSlotEndMs(ps);
            if (prereqEnd > childStart) {
                var key = blk.event + '|' + blk.phase + '|' + blk.teamEvent;
                pfConflictIds[key] = (pb.phaseName || ('Phase ' + prereqPhase))
                    + ' doit se terminer avant '
                    + (blk.phaseName || ('Phase ' + phase));
            }
        });
    });
}

function pfUniCellWidth() {
	var $table = $('#pfGrid table').first();
	if(!$table.length) return;
	
	var $cells =  $table.find('.pf-th-target');
	$cells.css("width","auto");
	$cells.css("min-width","auto");
	
	let max = 0;
	$cells.each(function () {
		var w = $(this).outerWidth();
		if(w > max) max = w;
	});
	
	$cells.css("min-width", max + "px");
	$cells.css("width", max + "px");
}

function pfBuildTable() {
    var targets = pfData.targets;
    var slots   = pfData.slots;

    var h = '<table class="pf-table">';

    // Colgroup
    h += '<colgroup>';
    h += '<col class="pf-col-slot">';
    for (var cg = 0; cg < targets.length; cg++) {
        h += '<col class="pf-col-target">';
    }
    h += '<col class="pf-col-add">';
    h += '</colgroup>';

    h += '<thead><tr>';
    h += '<th class="pf-th-slot">&nbsp;</th>';
    for (var ci = 0; ci < targets.length; ci++) {
        h += '<th class="pf-th-target" data-col="' + ci + '">'
           + Lng_Target +' ' + targets[ci]
           + '<span class="pf-rm-col" onclick="pfRemoveTarget(' + ci + ')" title="'+ Lng_RemoveTarget +'">✕</span>'
           + '</th>';
    }
    h += '<th class="pf-th-add"><input type="button" class="Button" value="+" onclick="pfAddTarget()" title="'+ Lng_AddTarget +'" style="padding:1px 4px;font-size:.8em;"></th>';
    h += '</tr></thead><tbody>';

    for (var si = 0; si < slots.length; si++) {
        h += pfBuildSlotRows(slots[si], si);
    }

    h += '</tbody></table>';
    return h;
}

/* Emits one or more <tr> elements for a time slot (one per wave) */
function pfBuildSlotRows(slot, slotIdx) {
    // Group blocks by waveRow
    var waveGroups = {};
    slot.blocks.forEach(function (blk) {
        var wr = blk.waveRow || 0;
        if (!waveGroups[wr]) waveGroups[wr] = [];
        waveGroups[wr].push(blk);
    });

    var waveRowNums = Object.keys(waveGroups).map(Number).sort(function (a, b) { return a - b; });
    if (!waveRowNums.length) waveRowNums = [0];  // empty slot: still render 1 row

    // Honour the manually forced wave count (slot.waves)
    var forcedWaves = slot.waves || 1;
    // Fill in missing indices 0..forcedWaves-1.
    // NOTE: we cannot push(waveRowNums.length) because if waveRowNums=[1]
    // (only wave CD exists), this would produce [1,1] instead of [0,1].
    for (var wri = 0; wri < forcedWaves; wri++) {
        if (waveRowNums.indexOf(wri) < 0) waveRowNums.push(wri);
    }
    waveRowNums.sort(function (a, b) { return a - b; });
    var totalWaves = waveRowNums.length;

    var html = '';
    for (var wi = 0; wi < waveRowNums.length; wi++) {
        var wr = waveRowNums[wi];
        html += pfBuildWaveRow(slot, slotIdx, wr, wi, totalWaves, waveGroups[wr] || []);
    }
    return html;
}

/* Emits ONE <tr> for a wave (waveIdx = visual position, 0-based) */
function pfBuildWaveRow(slot, slotIdx, waveRow, waveIdx, totalWaves, blocks) {
    var targets = pfData.targets;
    var n       = targets.length;
    var isMultiWave = totalWaves > 1;
    var waveLabels  = ['AB', 'CD', 'EF', 'GH'];

    // Compute which targets are occupied by which blocks (in this wave)
    var colMap  = new Array(n).fill(null);
    var skipCol = new Array(n).fill(false);

    for (var bi = 0; bi < blocks.length; bi++) {
        var blk = blocks[bi];
        var tl  = blk.targetList || [];
        if (!tl.length) {
            // Training with no assigned targets → do not display in the grid
            continue;
        }

        var segs = pfGetContiguousSegments(tl, targets);
        blk._segments = segs;

        for (var sg = 0; sg < segs.length; sg++) {
            var seg    = segs[sg];
            var startC = seg.startCol;
            var span   = seg.span;
            colMap[startC] = { block: blk, segIdx: sg, segStart: seg.startTarget, segEnd: seg.endTarget, span: span };
            for (var k = startC + 1; k < startC + span; k++) {
                skipCol[k] = true;
            }
        }
    }

    var endTime = pfAddMinutes(slot.time, slot.duration * totalWaves);
    var trClass = isMultiWave ? ' class="pf-wave-row"' : '';
    var h = '<tr' + trClass + ' data-slot-idx="' + slotIdx + '" data-wave-row="' + waveRow + '">';

    // ---- Time column (first wave row only, with rowspan) ----
    if (waveIdx === 0) {
        var rowspanAttr = totalWaves > 1 ? ' rowspan="' + totalWaves + '"' : '';
        h += '<td class="pf-slot-header" data-slot-idx="' + slotIdx + '"' + rowspanAttr + '>'
           + '<span class="pf-slot-rm-btn" onclick="pfRemoveSlot(' + slotIdx + ')" title="'+ Lng_RemoveSlot +'">' + PF_ICON_X + '</span>'
           + '<span class="pf-slot-clear-btn" onclick="pfClearSlotBlocks(' + slotIdx + ')" title="'+ Lng_ClearSlot +'">' + PF_ICON_CLEAR + '</span>'
		   + '<span class="pf-slot-insert-btn" onclick="pfInsertSlot(' + slotIdx + ')" title="'+ Lng_AddSlot +'">' + PF_ICON_PLUS + '</span>'
           + '<div class="pf-slot-content">'
           +   '<div class="pf-slot-display">'
           +     '<span class="pf-slot-date">' + slot.date + '</span>'
           +     '<span class="pf-slot-timerange">'
           +       '<span>' + slot.time + '</span>'
           +       '<span>–</span>'
           +       '<span>' + endTime + '</span>'
           +     '</span>'
           +     '<span class="pf-slot-edit-btn" onclick="pfToggleSlotEdit(this, ' + slotIdx + ')">' + PF_ICON_EDIT + ' ' + Lng_CmdModify +'</span>'
           +   '</div>'
           +   '<div class="pf-slot-inputs">'
           +     '<div class="pf-in-row"><label>' + Lng_Date + '</label>'
           +     '<input type="date" class="pf-in-date" value="' + slot.date + '"></div>'
           +     '<div class="pf-in-row"><label>' + Lng_Hour + '</label>'
           +     '<input type="time" class="pf-in-time" value="' + slot.time + '"></div>'
           +     '<div class="pf-in-row"><label>' + Lng_Length + '</label>'
           +     '<span class="pf-in-dur-wrap"><input type="number" class="pf-in-dur" value="' + slot.duration + '" min="1" max="300"><em>min</em></span></div>'
           +     '<div class="pf-in-btns"><button type="button" class="pf-in-ok" onclick="pfApplySlotEdit(this, ' + slotIdx + ')">' + PF_ICON_OK + ' ' + Lng_CmdOk + '</button>'
           +     '<button type="button" class="pf-in-cancel" onclick="pfCancelSlotEdit(this)" title="' + Lng_Close + '">' + PF_ICON_X + '</button></div>'
           +   '</div>'
           + '</div>';
        // Vertical wave strip (positioned absolutely on the right edge of the cell)
        var stripTitle = isMultiWave ? Lng_Switch1Wave : Lng_Switch2Waves;
        h += '<div class="pf-slot-wave-strip" onclick="pfToggleSlotWaves(' + slotIdx + ')" title="' + stripTitle + '">';
        if (isMultiWave) {
            for (var wl = 0; wl < totalWaves; wl++) {
                h += '<div class="pf-wave-strip-lbl">' + (waveLabels[wl] || ('V' + (wl + 1))) + '</div>';
            }
        } else {
            h += '<div class="pf-wave-strip-lbl">AB</div>';
        }
        h += '</div>';
        h += '</td>';
    }

    // ---- Target columns ----
    for (var ci = 0; ci < n; ci++) {
        if (skipCol[ci]) continue;

        var cm = colMap[ci];
        if (cm) {
            var blkRef  = cm.block;
            var spanVal = cm.span;
            var tileId  = pfTileId(slotIdx, blkRef.id, cm.segIdx);
            h += '<td class="pf-cell" colspan="' + spanVal + '"'
               + ' data-slot-idx="' + slotIdx + '"'
               + ' data-col-from="' + ci + '"'
               + ' data-col-to="' + (ci + spanVal - 1) + '">'
               + '<div class="pf-drop-zone pf-dz"'
               + ' data-slot-idx="' + slotIdx + '"'
               + ' data-col="' + ci + '"'
               + ' data-wave-row="' + waveRow + '">'
               + pfBuildTile(blkRef, tileId, slotIdx, cm.segIdx, { startCol: ci, span: spanVal })
               + '</div>'
               + '</td>';
        } else {
            h += '<td class="pf-cell" data-slot-idx="' + slotIdx + '" data-col="' + ci + '">'
               + '<div class="pf-drop-zone pf-dz"'
               + ' data-slot-idx="' + slotIdx + '"'
               + ' data-col="' + ci + '"'
               + ' data-wave-row="' + waveRow + '"></div>'
               + '</td>';
        }
    }

    // + button column (empty, to match the "Add target" th)
    h += '<td class="pf-cell pf-cell-add"></td>';

    h += '</tr>';
    return h;
}

function pfBuildTile(block, tileId, slotIdx, segIdx, segInfo) {
    var color   = block.color;
    var textClr = pfContrastColor(color);
    var waveLabels = ['AB', 'CD', 'EF', 'GH'];
    var isWaveBlk  = block.baseBlockId !== undefined && block.baseBlockId !== '';

    // Pre-compute order conflict to inject class on the root div
    var conflictMsg = '';
    if (block.type === 'phase') {
        var ck = block.event + '|' + block.phase + '|' + block.teamEvent;
        conflictMsg = pfConflictIds[ck] || '';
    }
    var conflictClass = conflictMsg ? ' pf-tile--conflict' : '';

    var h = '<div class="pf-tile' + conflictClass + '" id="' + tileId + '"'
          + ' data-block-id="'  + pfEsc(block.id) + '"'
          + ' data-slot-idx="'  + slotIdx + '"'
          + ' data-seg-idx="'   + (segIdx || 0) + '"'
          + ' data-team-event="' + block.teamEvent + '"'
          + ' data-pf-event="'  + pfEsc(block.event) + '"'
          + ' style="background:' + color + '; color:' + textClr + ';">';

    // Conflict banner at the top of the tile (before the header)
    if (conflictMsg) {
        h += '<div class="pf-conflict-badge" title="' + pfEscHtml(conflictMsg) + '">⚠ '+ Lng_Conflict +'</div>';
    }

    // Action buttons (split/merge, 1-2 archers) are anchored at the bottom of the tile
    var btns = '';
    h += '<div class="pf-tile-hdr">';

    // Buttons in the header
    h += '<span class="pf-tile-rm" onclick="pfRemoveTile(\'' + pfEsc(tileId) + '\',event)" title="'+ Lng_RemovePhase +'">✕</span>';
    // Segmentation button (non-wave phase blocks only, if the tile is segmentable)
    if (block.type === 'phase' && !isWaveBlk) {
        var nM = (block.matches || []).length;
        // No segmentation on _s0/_s1 half-tiles (already segmented).
        // No segmentation on ×1 blocks with no real mirror (noMirrorMatchNo=true):
        // for these blocks, matchNo+1 belongs to another phase — creating a _s1 would corrupt
        // that other phase's data on save.
        var canSeg = !block._canonOnly && !block._mirrorOnly &&
                     ((nM > 1) || (nM === 1 && block.twoPerTarget === false && !block.noMirrorMatchNo && (block.targetList || []).length >= 2));
        // Merge button: shown on a segment (_sN) when at least one sibling segment is in the same slot
        var mSeg = /^(.+)_s\d+$/.exec(block.id);
        var canMerge = false;
        if (mSeg && pfData.slots[slotIdx]) {
            var nSib = 0;
            pfData.slots[slotIdx].blocks.forEach(function (b2) {
                var m2 = /^(.+)_s\d+$/.exec(b2.id);
                if (m2 && m2[1] === mSeg[1] && b2.type === 'phase') nSib++;
            });
            canMerge = nSib >= 2;
        }
        if (canMerge) {
            btns += '<span class="pf-tile-seg pf-tile-merge" onclick="pfMergeTile(\'' + pfEsc(block.id) + '\',' + slotIdx + ',event)" title="'+ Lng_Merge +'">' + PF_ICON_MERGE + '</span>';
        } else if (canSeg) {
            btns += '<span class="pf-tile-seg" onclick="pfSegmentTile(\'' + pfEsc(block.id) + '\',' + slotIdx + ',event)" title="'+ Lng_Split +'">' + PF_ICON_SPLIT + '</span>';
        }
    }
    // Toggle 1/2-archer-per-target button (all individual phase blocks, wave or not)
    if (block.type === 'phase' && parseInt(block.teamEvent) !== 1) {
        var twoLbl   = block.twoPerTarget === false ? PF_ICON_ONE : PF_ICON_TWO;
        var twoTitle = block.twoPerTarget === false
            ? Lng_Switch2Archers
            : Lng_Switch1Archer;
        btns += '<span class="pf-tile-two" onclick="pfToggleTwoPerTarget(\'' + pfEsc(block.id) + '\',' + slotIdx + ',event)" title="' + twoTitle + '">' + twoLbl + '</span>';
    }

    // Title + wave badge
    var waveTag = isWaveBlk
        ? ' <span class="pf-wave-tag">' + (waveLabels[block.waveRow || 0] || '') + '</span>'
        : '';
    var label = block.type === 'training'
        ? ('<span class="pf-tile-evcode">' + block.event + '</span>'
         + '<span class="pf-tile-phase">'+ Lng_WarmUp +'</span>')
        : ('<span class="pf-tile-evcode">' + block.event + '</span>'
         + '<span class="pf-tile-phase">' + block.phaseName + '</span>');
    h += label + waveTag;
    h += '</div>';

    // Target face area
    h += '<div class="pf-tile-svg"><img src="' + PF_SVG + '0.svg" alt="" style="max-height:22px;"></div>';

    // Expand/shrink buttons for training blocks
    if (block.type === 'training') {
        var curSpan   = (segInfo && segInfo.span) ? segInfo.span : 1;
        var allTgts   = pfData.targets;
        var tl        = block.targetList || [];
        var lastTgt   = tl.length ? tl[tl.length - 1] : null;
        var canExpand = lastTgt !== null && allTgts.indexOf(lastTgt) < allTgts.length - 1;
        var canShrink = curSpan > 1;
        h += '<div class="pf-training-resize">';
        h += '<span class="pf-tr-btn' + (canShrink ? '' : ' pf-tr-disabled') + '"'
           + (canShrink ? ' onclick="pfTrainingResize(' + slotIdx + ',\'' + pfEsc(block.id) + '\',-1,event)"' : '')
           + ' title="' + pfEscHtml(Lng_TrainingShrink) + '">◀</span>';
        h += '<span class="pf-tr-btn' + (canExpand ? '' : ' pf-tr-disabled') + '"'
           + (canExpand ? ' onclick="pfTrainingResize(' + slotIdx + ',\'' + pfEsc(block.id) + '\',1,event)"' : '')
           + ' title="' + pfEscHtml(Lng_TrainingExpand) + '">▶</span>';
        h += '</div>';
    }

    // Body: matches aligned to their target columns
    if (block.type === 'phase' && block.matches && block.matches.length) {
        var span     = (segInfo && segInfo.span)          ? segInfo.span     : 1;
        var startCol = (segInfo && segInfo.startCol != null) ? segInfo.startCol : 0;

        // Filter matches for this segment
        var segs = block._segments || [];
        var seg  = segs[segIdx || 0] || null;
        var matchesToShow = block.matches;
        if (seg) {
            var filtered = block.matches.filter(function (m) {
                return m.target >= seg.startTarget && m.target <= seg.endTarget;
            });
            if (filtered.length) matchesToShow = filtered;
        }

        // Build an array indexed by relative column
        var colSlots = new Array(span);
        for (var si2 = 0; si2 < span; si2++) { colSlots[si2] = []; }

        var isTeam    = parseInt(block.teamEvent) === 1;
        var anyPlaced = false;

        if (block.twoPerTarget === false && !isTeam) {
            // 1 archer per target.
            // _mirrorOnly → always pos2 in col 0 (mirror target = drop column).
            // _canonOnly  → always pos1 in col 0 (canonical target = drop column).
            // Normal tile → pos1 in the match.target column, pos2 in the next column.
            matchesToShow.forEach(function (m) {
                if (block._mirrorOnly) {
                    // Mirror = even archer (position B = top target in normal convention,
                    // or bottom target in the forced/inverted case)
                    var mirrorArcher = ((m.pos1 % 2) !== 0) ? m.pos2 : m.pos1;
                    colSlots[0].push({ pos1: mirrorArcher, _solo: true });
                    anyPlaced = true;
                } else if (block._canonOnly) {
                    // Canonical = odd archer (position A)
                    var canonArcher = ((m.pos1 % 2) !== 0) ? m.pos1 : m.pos2;
                    colSlots[0].push({ pos1: canonArcher, _solo: true });
                    anyPlaced = true;
                } else {
                    // Target assigned.
                    // iAnseo convention: the odd archer is always at the canonical target (m.target).
                    // The even archer is at the mirror target (m.mirrorTarget if known, otherwise m.target+1).
                    // The lowest target is displayed on the left.
                    var colIdx      = pfData.targets.indexOf(m.target);
                    var rel         = colIdx - startCol;
                    var oddArcher   = ((m.pos1 % 2) !== 0) ? m.pos1 : m.pos2;
                    var evenArcher  = ((m.pos1 % 2) !== 0) ? m.pos2 : m.pos1;
                    var mirTgt      = m.mirrorTarget || 0;
                    var mirColIdx   = mirTgt > 0 ? pfData.targets.indexOf(mirTgt) : colIdx + 1;
                    var relMirror   = mirColIdx - startCol;
                    // Place the odd archer at its canonical target
                    if (rel >= 0 && rel < span) {
                        colSlots[rel].push({ pos1: oddArcher, _solo: true });
                        anyPlaced = true;
                    }
                    // Place the even archer at its mirror target
                    if (relMirror >= 0 && relMirror < span && relMirror !== rel) {
                        colSlots[relMirror].push({ pos1: evenArcher, _solo: true });
                        anyPlaced = true;
                    }
                }
            });
        } else {
            matchesToShow.forEach(function (m) {
                var colIdx = pfData.targets.indexOf(m.target);
                var rel    = colIdx - startCol;
                if (rel >= 0 && rel < span) {
                    colSlots[rel].push(m);
                    anyPlaced = true;
                }
            });
        }

        // No target assigned → distribute evenly
        // For individual ×1 mode: odd=left, even=right rule (2 columns per match)
        // For ×2 and team mode: one match per slot, pos1/pos2 order handled at render time
        if (!anyPlaced) {
            if (block.twoPerTarget === false && !isTeam) {
                // ×1 unassigned: distribute in column pairs with odd on the left
                matchesToShow.forEach(function (m, mi) {
                    var leftPos  = ((m.pos1 % 2) !== 0) ? m.pos1 : m.pos2;
                    var rightPos = ((m.pos1 % 2) !== 0) ? m.pos2 : m.pos1;
                    var relL = Math.min(mi * 2,     span - 1);
                    var relR = Math.min(mi * 2 + 1, span - 1);
                    colSlots[relL].push({ pos1: leftPos,  _solo: true });
                    if (relR !== relL) colSlots[relR].push({ pos1: rightPos, _solo: true });
                });
            } else {
                var step = Math.max(1, Math.floor(span / matchesToShow.length));
                matchesToShow.forEach(function (m, mi) {
                    var rel = Math.min(mi * step, span - 1);
                    colSlots[rel].push(m);
                });
            }
        }

        h += '<div class="pf-tile-body">';
        for (var sc = 0; sc < span; sc++) {
            h += '<div class="pf-tile-slot">';
            for (var mi = 0; mi < colSlots[sc].length; mi++) {
                var m = colSlots[sc][mi];
                if (isTeam || m._solo) {
                    // Team or "1 archer/target": a single position per column
                    h += '<span class="pf-pos pf-pos-solo">' + (m.pos1 || '?') + '</span>';
                } else {
                    // ×2: convention always applied — odd position on the left (A), even on the right (B)
                    var leftPos  = ((m.pos1 % 2) !== 0) ? m.pos1 : m.pos2;
                    var rightPos = ((m.pos1 % 2) !== 0) ? m.pos2 : m.pos1;
                    h += '<span class="pf-match-box">'
                       + '<span class="pf-pos">' + (leftPos  || '?') + '</span>'
                       + '<span class="pf-pos-sep">⚔</span>'
                       + '<span class="pf-pos">' + (rightPos || '?') + '</span>'
                       + '</span>';
                }
            }
            h += '</div>';
        }
        h += '</div>';
    }

    h += btns;
    h += '</div>';
    return h;
}

/* ============================================================
   Dragula
   ============================================================ */
function pfInitDragula() {
    if (pfDrake) { pfDrake.destroy(); pfDrake = null; }

    var containers = Array.from(document.querySelectorAll('.pf-dz'));

    pfDrake = dragula(containers, {
        revertOnSpill: true,
        copy: false,
        accepts: function (el, target) {
            if (!target.classList.contains('pf-dz')) return false;

            // Unscheduled zones: always accept (multiple tiles allowed)
            var targetSlot = parseInt(target.getAttribute('data-slot-idx'), 10);
            if (targetSlot === -1) return true;

            // Grid cell: reject if already occupied by another tile
            var others = Array.from(target.querySelectorAll('.pf-tile'))
                             .filter(function (t) { return t !== el; });
            return others.length === 0;
        }
    });

    pfDrake.on('drop', function (el, target, source) {
        var blockId   = el.getAttribute('data-block-id');
        var newSlot   = parseInt(target.getAttribute('data-slot-idx'), 10);
        var newCol    = parseInt(target.getAttribute('data-col'), 10);
        var oldSlot   = parseInt(el.getAttribute('data-slot-idx'), 10);
        var segIdx    = parseInt(el.getAttribute('data-seg-idx') || '0', 10);
        var newWaveRow = parseInt(target.getAttribute('data-wave-row') || '0', 10);

        if (newSlot === -1) {
            pfRemoveTileById(blockId, oldSlot);
        } else {
            pfMoveBlock(blockId, oldSlot, segIdx, newSlot, newCol, newWaveRow);
        }
        pfDirty = true;
        pfStatus(Lng_ChangesNotSaved, '');
    });

    pfDrake.on('drag', function (el) {
        el.setAttribute('data-dragging', '1');
    });
}

function pfRefreshDragula() {
    pfInitDragula();
}

/* ============================================================
   Fetch a block (merging wave sub-blocks)
   Removes the block(s) from their location and returns a merged block.
   ============================================================ */
function pfFetchBlock(blockId, slotIdx) {
    var foundBlk    = null;
    var foundInSlot = null;

    // Look in the specified slot
    if (slotIdx >= 0 && pfData.slots[slotIdx]) {
        var slot = pfData.slots[slotIdx];
        var idx  = slot.blocks.findIndex(function (b) { return b.id === blockId; });
        if (idx >= 0) { foundBlk = slot.blocks[idx]; foundInSlot = slot; }
    }

    // Look in unscheduled if not found
    if (!foundBlk) {
        var ui = pfData.unscheduled.findIndex(function (b) { return b.id === blockId; });
        if (ui >= 0) foundBlk = pfData.unscheduled[ui];
    }

    if (!foundBlk) return null;

    // Detect whether the block is a WAVE sub-block (pattern _wN or id === baseBlockId).
    // ONLY wave blocks should be grouped by baseBlockId.
    // All others (segments _sN, original blocks) are fetched individually.
    var waveSubRx      = /^.+_w\d+$/;
    var isWaveSubBlock = waveSubRx.test(foundBlk.id);
    var isWaveMain     = !isWaveSubBlock && foundBlk.baseBlockId
                         && foundBlk.id === foundBlk.baseBlockId;
    var isWaveBlock    = isWaveSubBlock || isWaveMain;

    var baseId = isWaveBlock ? foundBlk.baseBlockId : foundBlk.id;

    // Gather siblings and remove them from their location
    var siblings = [];

    if (foundInSlot) {
        // Block in a scheduled slot: remove ONLY this block.
        // Wave sub-blocks (AB / CD) are managed independently in the grid;
        // they are not merged here to avoid accidentally moving siblings.
        foundInSlot.blocks = foundInSlot.blocks.filter(function (b) { return b.id !== foundBlk.id; });
        return foundBlk;
    } else {
        var uRemaining = [];
        pfData.unscheduled.forEach(function (b) {
            var match = isWaveBlock
                ? (b.baseBlockId === baseId && (b.id === baseId || waveSubRx.test(b.id)))
                : (b.id === foundBlk.id);
            if (match) siblings.push(b);
            else uRemaining.push(b);
        });
        pfData.unscheduled = uRemaining;
    }

    if (!siblings.length) return null;

    // Sort by waveRow to recombine in order
    siblings.sort(function (a, b) { return (a.waveRow || 0) - (b.waveRow || 0); });

    // Merge all matches
    var merged = siblings[0];
    var allMatches = [];
    siblings.forEach(function (b) {
        (b.matches || []).forEach(function (m) { allMatches.push(m); });
    });
    merged.id          = baseId;
    merged.matches     = allMatches;
    merged.targetList  = [];
    merged.waveRow     = 0;
    delete merged.baseBlockId;

    return merged;
}

/* ============================================================
   Move a block
   ============================================================ */
function pfMoveBlock(blockId, oldSlotIdx, segIdx, newSlotIdx, newColIdx, newWaveRow) {
    var dstSlot = pfData.slots[newSlotIdx];
    if (!dstSlot) return;
    if (isNaN(newWaveRow)) newWaveRow = 0;

    // === Special case: multi-segment block on the grid → move only the clicked segment ===
    var srcSlot = (oldSlotIdx >= 0) ? pfData.slots[oldSlotIdx] : null;
    if (srcSlot) {
        var blkInSlot = null;
        for (var bi2 = 0; bi2 < srcSlot.blocks.length; bi2++) {
            if (srcSlot.blocks[bi2].id === blockId) { blkInSlot = srcSlot.blocks[bi2]; break; }
        }
        if (blkInSlot && blkInSlot.type === 'phase') {
            var segsCheck = pfGetContiguousSegments(blkInSlot.targetList || [], pfData.targets);
            if (segsCheck.length > 1) {
                var movSeg    = segsCheck[segIdx] || segsCheck[0];
                var oldSegTgts = pfData.targets.slice(movSeg.startCol, movSeg.startCol + movSeg.span);
                var oldSegSet  = {};
                oldSegTgts.forEach(function (t) { oldSegSet[t] = true; });
                var newSegTgts = pfData.targets.slice(newColIdx, newColIdx + movSeg.span);
                if (!newSegTgts.length) return;

                // Matches for this segment only
                var movMatches = (blkInSlot.matches || []).filter(function (m) { return oldSegSet[m.target]; });
                for (var mi2 = 0; mi2 < movMatches.length; mi2++) {
                    movMatches[mi2].target = newSegTgts[mi2 % newSegTgts.length];
                    movMatches[mi2].mirrorTarget = 0;  // reset: canonical+1 convention applies after move
                }

                if (newSlotIdx === oldSlotIdx) {
                    // Same slot: direct update of targetList
                    blkInSlot.targetList = (blkInSlot.targetList || [])
                        .filter(function (t) { return !oldSegSet[t]; })
                        .concat(newSegTgts);
                    blkInSlot.targetList.sort(function (a, b) { return pfData.targets.indexOf(a) - pfData.targets.indexOf(b); });
                } else {
                    // Different slot: extract the segment and add it to the destination
                    var blkTpl = JSON.parse(JSON.stringify(blkInSlot));
                    blkInSlot.matches    = (blkInSlot.matches || []).filter(function (m) { return !oldSegSet[m.target]; });
                    blkInSlot.targetList = (blkInSlot.targetList || []).filter(function (t) { return !oldSegSet[t]; });
                    if (!blkInSlot.matches.length) {
                        srcSlot.blocks.splice(srcSlot.blocks.indexOf(blkInSlot), 1);
                    }
                    // Add or merge into the destination slot
                    var dstExisting = null;
                    for (var di2 = 0; di2 < dstSlot.blocks.length; di2++) {
                        if (dstSlot.blocks[di2].id === blockId) { dstExisting = dstSlot.blocks[di2]; break; }
                    }
                    if (dstExisting) {
                        movMatches.forEach(function (m) { dstExisting.matches.push(m); });
                        dstExisting.targetList = (dstExisting.targetList || []).concat(newSegTgts);
                        dstExisting.targetList.sort(function (a, b) { return pfData.targets.indexOf(a) - pfData.targets.indexOf(b); });
                    } else {
                        blkTpl.matches    = movMatches.slice();
                        blkTpl.targetList = newSegTgts.slice();
                        blkTpl.date       = dstSlot.date;
                        blkTpl.time       = dstSlot.time;
                        blkTpl.waveRow    = newWaveRow;
                        delete blkTpl.baseBlockId;
                        delete blkTpl._segments;
                        dstSlot.blocks.push(blkTpl);
                    }
                }

                pfDirty = true;
                pfRender();
                pfRefreshDragula();
                pfLoadUnscheduled();
                return;
            }
        }
    }

    // === Standard case: single-segment block or from unscheduled ===

    // Fetch the merged block (removes siblings from their source)
    var blk = pfFetchBlock(blockId, oldSlotIdx);
    if (!blk) return;

    // New date/time
    blk._newDate = dstSlot.date;
    blk._newTime = dstSlot.time;

    // For teams, the iAnseo mirror (canonical+1) does not apply:
    // each team has its own matchNo in FinSchedule.
    var isTeamBlk = parseInt(blk.teamEvent) === 1;

    // Recalculate the span
    var segs, seg, span;
    if (blk.type === 'training') {
        // Keep existing span if already placed (targetList), otherwise default to 1
        span = (blk.targetList && blk.targetList.length) ? blk.targetList.length : 1;
    } else {
        var hasTL = blk.targetList && blk.targetList.length > 0;
        if (hasTL) {
            // Block with known targets: use existing segments
            segs = blk._segments || pfGetContiguousSegments(blk.targetList, pfData.targets);
            seg  = segs[segIdx] || null;
            span = seg ? seg.span : 1;
        } else {
            // No targets assigned (merged / unscheduled block):
            // ignore _segments (stale), span = number of matches
            // × 2 if "1 archer per target" (each match occupies 2 adjacent columns)
            var matchCount = (blk.matches && blk.matches.length) || 1;
            // The mirror (×2) only applies to individuals; for teams, 1 target/match.
            // Half-tile _s0/_s1: always 1 column (do not double).
            if (blk._canonOnly || blk._mirrorOnly) {
                span = 1;
            } else {
                span = (blk.twoPerTarget === false && !isTeamBlk) ? matchCount * 2 : matchCount;
            }
        }
    }

    // Destination targets
    var newTargets = pfData.targets.slice(newColIdx, newColIdx + span);
    if (!newTargets.length) newTargets = [pfData.targets[newColIdx] || 1];

    if (blk.type === 'phase' && blk.matches) {
        // Determine the matches for this segment
        var segDef = segs ? (segs[segIdx] || null) : null;
        var segMatches = (segDef && segDef.startTarget != null && segDef.endTarget != null)
            ? blk.matches.filter(function (m) {
                return m.target >= segDef.startTarget && m.target <= segDef.endTarget;
              })
            : blk.matches;
        if (!segMatches.length) segMatches = blk.matches;

        // Assign targets.
        // For "1 archer per target" (twoPerTarget=false):
        //   each canonical match → even column (0, 2, 4…), the odd column being
        //   reserved for the iAnseo mirror (written by the server on save).
        // Special case: mirror half-tile (_s1 after splitting a ×1 match):
        //   m.target absent from targetList → the drop column is the mirror column.
        //   Canonical target = mirror column - 1.
        // For "2 archers per target" (twoPerTarget=true): standard assignment (mi % span).
        // Explicit flag takes priority over the heuristic (target absent from targetList).
        // _mirrorOnly = mirror half-tile (_s1), _canonOnly = canonical half-tile (_s0).
        var isMirrorHalf;
        if (blk._mirrorOnly) {
            isMirrorHalf = true;
        } else if (blk._canonOnly) {
            isMirrorHalf = false;
        } else {
            isMirrorHalf = (blk.twoPerTarget === false && !isTeamBlk
                            && segMatches.length === 1
                            && segMatches[0].target > 0   // target=0 = unscheduled → always canonical
                            && (blk.targetList || []).indexOf(segMatches[0].target) < 0);
        }
        for (var mi = 0; mi < segMatches.length; mi++) {
            if (isMirrorHalf) {
                // Drop column = mirror → canonical = mirror - 1
                segMatches[mi].target = (newTargets[0] || 2) - 1;
            } else {
                var tgtIdx = (blk.twoPerTarget === false && !isTeamBlk) ? (mi * 2) : (mi % newTargets.length);
                segMatches[mi].target = newTargets[tgtIdx % newTargets.length] || newTargets[0];
            }
            // Reset mirrorTarget: after a move, the standard convention
            // (mirror = canonical+1) applies — the old value would be stale.
            segMatches[mi].mirrorTarget = 0;
        }

        // Number of waves needed
        // Wave sub-rows are created only when span > 1 (multiple physical targets)
        var waveCount = (span > 1) ? Math.ceil(segMatches.length / span) : 1;

        if (waveCount > 1) {
            // Wave mode: create waveCount sub-blocks
            var baseId = blk.id;
            for (var wv = 0; wv < waveCount; wv++) {
                var waveMatchSlice = segMatches.slice(wv * span, (wv + 1) * span);
                var waveBlk          = JSON.parse(JSON.stringify(blk));
                waveBlk.id           = wv === 0 ? baseId : (baseId + '_w' + wv);
                waveBlk.baseBlockId  = baseId;
                waveBlk.waveRow      = wv;
                waveBlk.targetList   = newTargets.slice();
                waveBlk.date         = dstSlot.date;
                waveBlk.time         = dstSlot.time;
                waveBlk.matches      = waveMatchSlice.map(function (m) {
                    return { matchNo: m.matchNo, pos1: m.pos1, pos2: m.pos2, target: m.target };
                });
                dstSlot.blocks.push(waveBlk);
            }
        } else {
            // No wave: single block in the target wave row
            blk.waveRow = newWaveRow;
            // For twoPerTarget=false (1 archer/target), each canonical match occupies 2 adjacent
            // columns (its own + the iAnseo mirror column). newTargets was already computed
            // with span×2, so it is used directly as targetList.
            if (blk.twoPerTarget === false && !isTeamBlk) {
                blk.targetList = newTargets.slice();   // [col, col+1] already computed (individuals only)
            } else {
                blk.targetList = blk.matches.map(function (m) { return m.target; })
                                             .filter(function (t) { return t > 0; });
            }
            blk.date = dstSlot.date;
            blk.time = dstSlot.time;
            dstSlot.blocks.push(blk);
        }
    } else if (blk.type === 'training') {
        blk.targetList = newTargets;
        blk.waveRow    = newWaveRow;
        blk.date       = dstSlot.date;
        blk.time       = dstSlot.time;
        dstSlot.blocks.push(blk);
    }

    pfDirty = true;
    pfRender();
    pfRefreshDragula();
    pfLoadUnscheduled();
}

/* ============================================================
   Slot management (rows)
   ============================================================ */
function pfAddSlot() {
    var lastSlot = pfData.slots[pfData.slots.length - 1];
    var date = lastSlot ? lastSlot.date : pfTodayStr();
    var time = lastSlot ? pfAddMinutes(lastSlot.time, lastSlot.duration * pfSlotWaveCount(lastSlot)) : '09:00';

    var newSlot = {
        id:       'slot_new_' + Date.now(),
        date:     date,
        time:     time,
        duration: 30,
        blocks:   []
    };
    pfData.slots.push(newSlot);
    pfDirty = true;
    pfRender();
    pfRefreshDragula();
}

function pfInsertSlot(slotIdx) {
    var currentSlot = pfData.slots[slotIdx];
    var date = currentSlot ? currentSlot.date : pfTodayStr();
    var time = currentSlot ? pfAddMinutes(currentSlot.time, currentSlot.duration * pfSlotWaveCount(currentSlot)) : '09:00';
	
	var curDate=currentSlot.date;
	var curTime=pfAddMinutes(currentSlot.time, currentSlot.duration * pfSlotWaveCount(currentSlot));
	
    

    var newSlot = {
        id:       'slot_new_' + Date.now(),
        date:     date,
        time:     time,
        duration: 30,
        blocks:   []
    };


    pfData.slots.splice(slotIdx + 1, 0,newSlot);
	
	if ($('#chkAutoShift').is(':checked')  && slotIdx + 2 < pfData.slots.length) {
        for (var si = slotIdx + 2; si < pfData.slots.length; si++) {
            pfData.slots[si] = pfShiftSlot(pfData.slots[si], 30);
        }
    }
	
	
	
    pfDirty = true;
    pfRender();
    pfRefreshDragula();
}
function pfRemoveSlot(slotIdx) {
    var slot = pfData.slots[slotIdx];
	var Delta = 0 - slot.duration
    if (!slot) return;
    if (slot.blocks.length > 0) {
        if (!confirm(Lng_ConfirmRemoveSlot)) return;

        // Group wave siblings and merge before sending to unscheduled
        var baseIdMap = {};
        slot.blocks.forEach(function (b) {
            var bid = b.baseBlockId || b.id;
            if (!baseIdMap[bid]) baseIdMap[bid] = [];
            baseIdMap[bid].push(b);
        });
        Object.keys(baseIdMap).forEach(function (bid) {
            var group = baseIdMap[bid].sort(function (a, b2) { return (a.waveRow || 0) - (b2.waveRow || 0); });
            var merged      = group[0];
            var allMatches  = [];
            group.forEach(function (b) {
                (b.matches || []).forEach(function (m) { m.target = 0; allMatches.push(m); });
            });
            merged.id          = bid;
            merged.matches     = allMatches;
            merged.targetList  = [];
            merged.waveRow     = 0;
            delete merged.baseBlockId;
            pfData.unscheduled.push(merged);
        });
    }
    pfData.slots.splice(slotIdx, 1);
	
	if ($('#chkAutoShift').is(':checked') && slotIdx < pfData.slots.length - 1) {
        for (var si = slotIdx ; si < pfData.slots.length; si++) {
            pfData.slots[si] = pfShiftSlot(pfData.slots[si], Delta);
        }
    }
    pfDirty = true;
    pfRender();
    pfRefreshDragula();
    pfLoadUnscheduled();
}

/* Empty all blocks from a slot and send them to unscheduled
   (the slot itself is kept, empty) */
function pfClearSlotBlocks(slotIdx) {
    var slot = pfData.slots[slotIdx];
    if (!slot || slot.blocks.length === 0) return;

    // Group wave siblings by baseBlockId and merge before sending to unscheduled
    var baseIdMap = {};
    slot.blocks.forEach(function (b) {
        var bid = b.baseBlockId || b.id;
        if (!baseIdMap[bid]) baseIdMap[bid] = [];
        baseIdMap[bid].push(b);
    });
    Object.keys(baseIdMap).forEach(function (bid) {
        var group  = baseIdMap[bid].sort(function (a, b2) { return (a.waveRow || 0) - (b2.waveRow || 0); });
        var merged = group[0];
        var allMatches = [];
        group.forEach(function (b) {
            (b.matches || []).forEach(function (m) { m.target = 0; allMatches.push(m); });
        });
        merged.id         = bid;
        merged.matches    = allMatches;
        merged.targetList = [];
        merged.waveRow    = 0;
        delete merged.baseBlockId;
        pfData.unscheduled.push(merged);
    });

    slot.blocks = [];
    slot.waves  = 1;   // reset wave mode (empty slot → 1 wave)
    pfDirty = true;
    pfRender();
    pfRefreshDragula();
    pfLoadUnscheduled();
}

function pfToggleSlotWaves(slotIdx) {
    var slot = pfData.slots[slotIdx];
    if (!slot) return;

    // Number of currently active waves
    var currentWaves = Math.max(
        slot.waves || 1,
        slot.blocks.some(function (b) { return (b.waveRow || 0) > 0; }) ? 2 : 1
    );

    if (currentWaves >= 2) {
        // Reduce to 1 wave: check that the CD wave is empty
        var hasWave1 = slot.blocks.some(function (b) { return (b.waveRow || 0) > 0; });
        if (hasWave1) {
            alert(Lng_AlertSwitch1Wave);
            return;
        }
        slot.waves = 1;
    } else {
        slot.waves = 2;
    }

    // Cascade following slots if requested (same index approach as pfApplySlotEdit)
    var newWaves = slot.waves;
    var delta    = slot.duration * (newWaves - currentWaves);
    if ($('#chkAutoShift').is(':checked') && delta !== 0) {
        for (var si = slotIdx + 1; si < pfData.slots.length; si++) {
            pfShiftSlot(pfData.slots[si], delta);
        }
    }

    pfDirty = true;
    pfRender();
    pfRefreshDragula();
}

/** Expands or shrinks a training block by one target (delta = +1 or -1) */
function pfTrainingResize(slotIdx, blockId, delta, evt) {
    if (evt) evt.stopPropagation();
    var slot = pfData.slots[slotIdx];
    if (!slot) return;
    var blk = null;
    for (var i = 0; i < slot.blocks.length; i++) {
        if (slot.blocks[i].id === blockId) { blk = slot.blocks[i]; break; }
    }
    if (!blk || blk.type !== 'training') return;

    var tl         = (blk.targetList || []).slice();
    var allTargets = pfData.targets;

    if (delta > 0) {
        // Expand: add the next target to the right
        var lastTgt = tl.length ? tl[tl.length - 1] : null;
        var lastIdx = lastTgt !== null ? allTargets.indexOf(lastTgt) : -1;
        if (lastIdx < 0 || lastIdx >= allTargets.length - 1) return;
        tl.push(allTargets[lastIdx + 1]);
    } else {
        // Shrink: remove the rightmost target (minimum 1)
        if (tl.length <= 1) return;
        tl.pop();
    }

    blk.targetList = tl;
    pfDirty = true;
    pfRender();
    pfRefreshDragula();
}

function pfToggleSlotEdit(btn, slotIdx) {
    var cell = $(btn).closest('.pf-slot-header');
    cell.toggleClass('editing');
}

function pfCancelSlotEdit(btn) {
    var cell = $(btn).closest('.pf-slot-header');
    cell.removeClass('editing');
}

function pfApplySlotEdit(btn, slotIdx) {
    var cell    = $(btn).closest('.pf-slot-header');
    var newDate = cell.find('.pf-in-date').val();
    var newTime = cell.find('.pf-in-time').val();
    var newDur  = parseInt(cell.find('.pf-in-dur').val(), 10) || 30;

    var slot    = pfData.slots[slotIdx];
    var oldDate = slot.date;
    var oldTime = slot.time;
    var oldDur  = slot.duration;
    var waves   = pfSlotWaveCount(slot);

    // Delta = difference between old end and new end (start time + duration × waves)
    var deltaStart = pfTimeDiffMinutes(oldDate + ' ' + oldTime, newDate + ' ' + newTime);
    var deltaDur   = (newDur - oldDur) * waves;
    var delta      = deltaStart + deltaDur;

    slot.date     = newDate;
    slot.time     = newTime;
    slot.duration = newDur;

    if ($('#chkAutoShift').is(':checked') && delta !== 0) {
        for (var si = slotIdx + 1; si < pfData.slots.length; si++) {
            pfData.slots[si] = pfShiftSlot(pfData.slots[si], delta);
        }
    }

    pfDirty = true;
    pfRender();
    pfRefreshDragula();
}

/** Returns the effective wave count of a slot (forced or detected) */
function pfSlotWaveCount(slot) {
    var forced = slot.waves || 1;
    var actual = (slot.blocks || []).some(function (b) { return (b.waveRow || 0) > 0; }) ? 2 : 1;
    return Math.max(forced, actual);
}

/** Reads the 4 values from the config panel */
function pfGetConfig() {
    return {
        equipeEchauff: parseInt($('#cfgEquipeEchauff').val(), 10) || 15,
        equipeMatch:   parseInt($('#cfgEquipeMatch').val(),   10) || 30,
        indivEchauff:  parseInt($('#cfgIndivEchauff').val(),  10) || 5,
        indivMatch:    parseInt($('#cfgIndivMatch').val(),    10) || 30
    };
}

/** Returns the target duration (1 wave) of a slot based on its blocks, null if undetermined */
function pfGetSlotTargetDuration(slot, cfg) {
    var blocks = slot.blocks || [];
    if (!blocks.length) return null;
    var hasTraining = blocks.some(function (b) { return b.type === 'training'; });
    var hasTeam     = blocks.some(function (b) { return parseInt(b.teamEvent) === 1; });
    var hasIndiv    = blocks.some(function (b) { return parseInt(b.teamEvent) === 0; });
    if (hasTraining && hasTeam)   return cfg.equipeEchauff;
    if (hasTraining && hasIndiv)  return cfg.indivEchauff;
    if (!hasTraining && hasTeam)  return cfg.equipeMatch;
    if (!hasTraining && hasIndiv) return cfg.indivMatch;
    return null;
}

/** Called when a config duration value changes */
function pfApplyConfigDuration() {
    if (!pfData || !pfData.slots) return;
    var cfg       = pfGetConfig();
    var autoShift = $('#chkAutoShift').is(':checked');

    // Chronological order of slots
    var order = pfData.slots.map(function (s, i) { return i; });
    order.sort(function (a, b) {
        var sa = pfData.slots[a], sb = pfData.slots[b];
        return pfTimeDiffMinutes(sb.date + ' ' + sb.time, sa.date + ' ' + sa.time);
    });
    
    order.forEach(function (si, pos) {
        var slot      = pfData.slots[si];
        var targetDur = pfGetSlotTargetDuration(slot, cfg);
        var oldDur    = parseInt(slot.duration, 10) || 0;   // always a number
        if (targetDur === null || targetDur === oldDur) return;

        var waves = pfSlotWaveCount(slot);
        var delta = (targetDur - oldDur) * waves;
        slot.duration = targetDur;
        
        if (autoShift && delta !== 0) {
            for (var j = pos + 1; j < order.length; j++) {
                var prev = pfData.slots[order[j]].time;
                pfShiftSlot(pfData.slots[order[j]], delta);
            }
        }
    });

    pfDirty = true;
    pfRender();
    pfRefreshDragula();
}

function pfShiftSlot(slot, deltaMin) {
    var dt   = new Date(slot.date + 'T' + slot.time + ':00');
    dt.setMinutes(dt.getMinutes() + deltaMin);
    slot.date = pfDateStr(dt);
    slot.time = pfTimeStr(dt);
    return slot;
}

/* ============================================================
   Target management (columns)
   ============================================================ */
function pfAddTarget() {
    var maxT = pfData.targets.length > 0 ? Math.max.apply(null, pfData.targets) : 0;
    pfData.targets.push(maxT + 1);
    pfDirty = true;
    pfRender();
    pfRefreshDragula();
}

function pfRemoveTarget(colIdx) {
    var tgt = pfData.targets[colIdx];
    if (tgt === undefined) return;
    var used = pfData.slots.some(function (slot) {
        return slot.blocks.some(function (b) {
            return (b.targetList || []).indexOf(tgt) >= 0;
        });
    });
    if (used) {
        if (!confirm(Lng_Target +' ' + tgt + ' '+ Lng_ConfirmRemoveTarget )) return;
    }
    pfData.targets.splice(colIdx, 1);
    pfDirty = true;
    pfRender();
    pfRefreshDragula();
}

/* ============================================================
   Remove a block by its id (from drop on unscheduled zone)
   ============================================================ */
function pfRemoveTileById(blockId, slotIdx) {
    var blk = pfFetchBlock(blockId, slotIdx);
    if (!blk) return;

    blk.targetList = [];
    if (blk.type === 'phase') {
        blk.matches && blk.matches.forEach(function (m) { m.target = 0; });
        // Half-tile _s0/_s1: merge into the base block (without _s0/_s1 suffix)
        var unschId = (blk._canonOnly || blk._mirrorOnly)
            ? blockId.replace(/_s[01]$/, '')
            : blockId;
        pfAddToUnscheduled(unschId, blk, blk.matches || []);
    } else {
        pfData.unscheduled.push(blk);
    }
    pfRender();
    pfRefreshDragula();
    pfLoadUnscheduled();
}

/* ============================================================
   Helper: adds matches to an existing unscheduled block
   (same blockId) or creates a new merged entry.
   ============================================================ */
function pfAddToUnscheduled(blockId, blkTemplate, matches) {
    // Look for an existing entry with the same base id
    var existing = null;
    for (var ui = 0; ui < pfData.unscheduled.length; ui++) {
        if (pfData.unscheduled[ui].id === blockId) {
            existing = pfData.unscheduled[ui];
            break;
        }
    }
    if (existing) {
        // Merge matches into the existing entry (deduplicate by matchNo)
        matches.forEach(function (m) {
            var isDup = (existing.matches || []).some(function (em) { return em.matchNo === m.matchNo; });
            if (!isDup) {
                (existing.matches = existing.matches || []).push(
                    { matchNo: m.matchNo, pos1: m.pos1, pos2: m.pos2, target: 0 }
                );
            }
        });
        existing.matches.sort(function (a, b) { return a.matchNo - b.matchNo; });
        // Clear the half-tile flags (both halves are now reunited)
        delete existing._canonOnly;
        delete existing._mirrorOnly;
    } else {
        // Create a new entry with the original id (not _r0, _r1…)
        var unBlk = JSON.parse(JSON.stringify(blkTemplate));
        unBlk.id         = blockId;
        unBlk.matches    = matches.map(function (m) {
            return { matchNo: m.matchNo, pos1: m.pos1, pos2: m.pos2, target: 0 };
        });
        // Deduplicate by matchNo (case of _s0/_s1 with same match)
        var seenNos = {};
        unBlk.matches = unBlk.matches.filter(function (m) {
            if (seenNos[m.matchNo]) return false;
            seenNos[m.matchNo] = true;
            return true;
        });
        unBlk.targetList = [];
        delete unBlk.baseBlockId;
        delete unBlk._segments;
        // Clear half-tile flags so the block is treated normally
        delete unBlk._canonOnly;
        delete unBlk._mirrorOnly;
        pfData.unscheduled.push(unBlk);
    }
}

/* ============================================================
   Remove a tile (✕ button on the tile)
   ============================================================ */
function pfRemoveTile(tileId, e) {
    e && e.stopPropagation();
    var el = document.getElementById(tileId);
    if (!el) return;
    var blockId = el.getAttribute('data-block-id');
    var slotIdx = parseInt(el.getAttribute('data-slot-idx'), 10);
    var segIdx  = parseInt(el.getAttribute('data-seg-idx') || '0', 10);

    // Find the block without removing it (to test whether it has multiple segments)
    var slot = pfData.slots[slotIdx];
    if (!slot) return;
    var blkRef = null;
    for (var bi = 0; bi < slot.blocks.length; bi++) {
        if (slot.blocks[bi].id === blockId) { blkRef = slot.blocks[bi]; break; }
    }
    if (!blkRef) return;

    var segs = pfGetContiguousSegments(blkRef.targetList || [], pfData.targets);

    if (segs.length > 1 && blkRef.type === 'phase') {
        // Multi-segment block (non-contiguous targetList) → remove only the clicked segment
        var seg = segs[segIdx] || segs[0];

        // Targets belonging to this visual segment
        var segTgts = {};
        pfData.targets.slice(seg.startCol, seg.startCol + seg.span).forEach(function (t) {
            segTgts[t] = true;
        });

        // Split matches: those from the clicked segment → unscheduled, others → stay
        var removedMatches  = [];
        var remainingMatches = [];
        (blkRef.matches || []).forEach(function (m) {
            if (segTgts[m.target]) removedMatches.push(m);
            else remainingMatches.push(m);
        });

        // Update the block in place
        blkRef.targetList = (blkRef.targetList || []).filter(function (t) { return !segTgts[t]; });
        blkRef.matches    = remainingMatches;
        if (!blkRef.matches.length) {
            slot.blocks.splice(slot.blocks.indexOf(blkRef), 1);
        }

        // Merge the removed segment into the unscheduled block (or create one)
        if (removedMatches.length) {
            pfAddToUnscheduled(blockId, blkRef, removedMatches);
        }
    } else {
        // Single-segment block → remove the entire block
        var blk = pfFetchBlock(blockId, slotIdx);
        if (!blk) return;
        blk.targetList = [];
        if (blk.type === 'phase') {
            (blk.matches || []).forEach(function (m) { m.target = 0; });
            // Half-tile _s0/_s1: merge into the base block (without _s0/_s1 suffix)
            var unschId = (blk._canonOnly || blk._mirrorOnly)
                ? blockId.replace(/_s[01]$/, '')
                : blockId;
            pfAddToUnscheduled(unschId, blk, blk.matches || []);
        } else {
            pfData.unscheduled.push(blk);
        }
    }

    pfDirty = true;
    pfRender();
    pfRefreshDragula();
    pfLoadUnscheduled();
}

/* ============================================================
   Segmentation: 1 block per match, no popup
   ============================================================ */
function pfSegmentTile(blockId, slotIdx, e) {
    e && e.stopPropagation();
    var slot = pfData.slots[slotIdx];
    if (!slot) return;
    var blkIdx = -1;
    var blk = null;
    slot.blocks.forEach(function (b, i) { if (b.id === blockId) { blk = b; blkIdx = i; } });
    if (!blk || blk.type !== 'phase') return;

    var nMatches = blk.matches.length;
    var tl = blk.targetList || [];
    var T  = tl.length;

    var newBlocks;
    if (nMatches === 1 && blk.twoPerTarget === false) {
        // ×1 (1 archer/target): 1 match occupies 2 columns (canonical + mirror).
        // Split into 2 sub-tiles: canonical column (pos1) + mirror column (pos2).
        newBlocks = [0, 1].map(function (i) {
            var seg = JSON.parse(JSON.stringify(blk));
            seg.id         = blk.id + '_s' + i;
            seg.matches    = [JSON.parse(JSON.stringify(blk.matches[0]))];
            delete seg.baseBlockId;
            delete seg._segments;
            seg.targetList = tl.slice(i, i + 1);
            // Mark for server-side persistence
            if (i === 0) { seg._canonOnly  = true;  delete seg._mirrorOnly; }
            else          { seg._mirrorOnly = true;  delete seg._canonOnly;  }
            return seg;
        });
    } else if (nMatches >= 2) {
        // Normal case: distribute targets across segments (fair distribution)
        // Segment i receives targets at index [i*T/N … (i+1)*T/N - 1]
        var N = nMatches;
        newBlocks = blk.matches.map(function (m, i) {
        var seg = JSON.parse(JSON.stringify(blk));
        seg.id      = blk.id + '_s' + i;
        seg.matches = [JSON.parse(JSON.stringify(m))];
        // Remove inherited baseBlockId from a previous wave:
        // otherwise pfFetchBlock would use baseBlockId to group ALL segments
        delete seg.baseBlockId;
        delete seg._segments;

        var from = Math.round(i * T / N);
        var to   = Math.round((i + 1) * T / N);
        seg.targetList = (T > 0) ? tl.slice(from, to) : [];

        return seg;
        });
    } else {
        return;  // nMatches < 2 and twoPerTarget !== false → nothing to do
    }

    // Replace the original block with the segments
    slot.blocks.splice(blkIdx, 1);
    newBlocks.forEach(function (seg) { slot.blocks.push(seg); });

    pfDirty = true;
    pfRender();
    pfRefreshDragula();
    pfLoadUnscheduled();
}

/* ============================================================
   Merge the segments (_sN) of a tile back into a single block
   ============================================================ */
function pfMergeTile(blockId, slotIdx, e) {
    e && e.stopPropagation();
    var slot = pfData.slots[slotIdx];
    if (!slot) return;
    var segRx = /^(.+)_s\d+$/;
    var mm = segRx.exec(blockId);
    if (!mm) return;
    var baseId = mm[1];

    var segs = [], firstIdx = -1;
    slot.blocks.forEach(function (b, i) {
        var m = segRx.exec(b.id);
        if (m && m[1] === baseId && b.type === 'phase') {
            segs.push(b);
            if (firstIdx < 0) firstIdx = i;
        }
    });
    if (segs.length < 2) return;

    segs.sort(function (a, b) {
        return parseInt(a.id.replace(/^.+_s/, ''), 10) - parseInt(b.id.replace(/^.+_s/, ''), 10);
    });

    var merged = JSON.parse(JSON.stringify(segs[0]));
    merged.id = baseId;
    merged.matches = [];
    delete merged._canonOnly;
    delete merged._mirrorOnly;
    delete merged._segments;
    var seenMatchNos = {}, tSet = {}, tl = [];
    segs.forEach(function (sg) {
        (sg.matches || []).forEach(function (m) {
            // Deduplicate by matchNo (case of _s0/_s1 with the same ×1 match)
            if (!seenMatchNos[m.matchNo]) {
                seenMatchNos[m.matchNo] = true;
                merged.matches.push(JSON.parse(JSON.stringify(m)));
            }
        });
        (sg.targetList || []).forEach(function (t) {
            if (!tSet[t]) { tSet[t] = true; tl.push(t); }
        });
    });
    tl.sort(function (a, b) { return pfData.targets.indexOf(a) - pfData.targets.indexOf(b); });
    merged.targetList = tl;

    // Non-adjacent segments: try to pack the merged block on contiguous targets
    // so that it really becomes one tile. Other blocks are never moved.
    var allT = pfData.targets, nT = tl.length;
    var idxs = tl.map(function (t) { return allT.indexOf(t); });
    var isContig = idxs.every(function (v, i) { return i === 0 || v === idxs[i - 1] + 1; });
    var packed = true;
    if (!isContig) {
        packed = false;
        var wave = merged.waveRow || 0;
        var busy = {};
        slot.blocks.forEach(function (b) {
            if (segs.indexOf(b) >= 0 || (b.waveRow || 0) !== wave) return;
            (b.targetList || []).forEach(function (t) { busy[t] = true; });
        });
        var fits = function (st) {
            if (st < 0 || st + nT > allT.length) return false;
            for (var k = 0; k < nT; k++) if (busy[allT[st + k]]) return false;
            return true;
        };
        // Preferred starts: first segment's start, then ending at the last segment, then any free window
        var starts = [idxs[0], idxs[idxs.length - 1] - nT + 1];
        for (var st0 = 0; st0 + nT <= allT.length; st0++) starts.push(st0);
        for (var si = 0; si < starts.length && !packed; si++) {
            if (!fits(starts[si])) continue;
            var win = allT.slice(starts[si], starts[si] + nT);
            var step = (merged.twoPerTarget === false) ? 2 : 1;
            merged.matches.sort(function (a, b) {
                return allT.indexOf(a.target) - allT.indexOf(b.target);
            });
            merged.matches.forEach(function (m, k) {
                if (m.target > 0 && win[k * step] !== undefined) m.target = win[k * step];
            });
            merged.targetList = win;
            packed = true;
        }
    }

    // Replace the segments by the merged block, at the position of the first one
    slot.blocks = slot.blocks.filter(function (b) { return segs.indexOf(b) < 0; });
    slot.blocks.splice(Math.min(firstIdx, slot.blocks.length), 0, merged);

    pfDirty = true;
    pfStatus(packed ? Lng_ChangesNotSaved : Lng_MergeNoRoom, packed ? '' : 'error');
    pfRender();
    pfRefreshDragula();
    pfLoadUnscheduled();
}

/* ============================================================
   Toggle 1 archer / 2 archers per target
   ============================================================ */
function pfToggleTwoPerTarget(blockId, slotIdx, e) {
    e && e.stopPropagation();
    var blk = null;
    if (slotIdx >= 0 && pfData.slots[slotIdx]) {
        pfData.slots[slotIdx].blocks.forEach(function (b) {
            if (b.id === blockId) blk = b;
        });
    }
    if (!blk || blk.type !== 'phase') return;

    // A ×1 half-tile (_s0 canonical / _s1 mirror) going back to ×2: merge both halves
    // first, otherwise we would end up with two ×2 tiles for a single match.
    if ((blk._canonOnly || blk._mirrorOnly) && blk.twoPerTarget === false) {
        var halfBase = (/^(.+)_s\d+$/.exec(blk.id) || [])[1];
        var halfBlk = blk;
        pfMergeTile(blk.id, slotIdx, null);
        blk = null;
        pfData.slots[slotIdx].blocks.forEach(function (b) {
            if (halfBase && b.id === halfBase) blk = b;
        });
        if (!blk) {         // other half not in this slot: just drop the half flags
            blk = halfBlk;
            delete blk._canonOnly;
            delete blk._mirrorOnly;
        }
        blockId = blk.id;
    }

    // Toggle: false (×1) → true (×2) and vice versa
    var newVal = (blk.twoPerTarget === false);   // false→true, true→false

    // Apply twoPerTarget + rebuild targetList for a given block
    function applyToggle(b) {
        b.twoPerTarget = newVal;
        if (b.matches && b.matches.length > 0) {
            var tSet = {}, tl = [];
            b.matches.forEach(function (m) {
                if (m.target > 0 && !tSet[m.target]) {
                    tSet[m.target] = true;
                    tl.push(m.target);
                    if (!newVal) {                      // ×1: add the mirror column
                        var mirror = m.target + 1;
                        if (!tSet[mirror]) { tSet[mirror] = true; tl.push(mirror); }
                    }
                }
            });
            tl.sort(function (a, b) {
                return pfData.targets.indexOf(a) - pfData.targets.indexOf(b);
            });
            b.targetList = tl;
        }
    }

    applyToggle(blk);

    // Propagate to wave siblings (same baseBlockId) in the same slot
    var baseId = blk.baseBlockId || blk.id;
    pfData.slots[slotIdx].blocks.forEach(function (b) {
        if (b !== blk && b.type === 'phase') {
            var bBase = b.baseBlockId || b.id;
            if (bBase === baseId) applyToggle(b);
        }
    });

    pfDirty = true;
    pfStatus(Lng_ChangesNotSaved, '');
    pfRender();
    pfRefreshDragula();
}

/* ============================================================
   Automatic merge of all-unscheduled segments
   ============================================================ */
function pfMergeUnscheduledSegments() {
    var segRx = /^(.+)_s\d+$/;

    // Group unscheduled segments by base ID
    var groups = {};
    pfData.unscheduled.forEach(function (b) {
        var m = segRx.exec(b.id);
        if (!m) return;
        var baseId = m[1];
        if (!groups[baseId]) groups[baseId] = [];
        groups[baseId].push(b);
    });

    Object.keys(groups).forEach(function (baseId) {
        // Check that no segment for this baseId is still on the grid
        var stillOnGrid = pfData.slots.some(function (slot) {
            return slot.blocks.some(function (b) {
                var m = segRx.exec(b.id);
                return m && m[1] === baseId;
            });
        });
        if (stillOnGrid) return;

        var segs = groups[baseId];
        if (segs.length < 2) return;  // single segment, nothing to merge

        // Sort by segment index (_s0, _s1, …)
        segs.sort(function (a, b) {
            return parseInt(a.id.replace(/^.+_s/, ''), 10)
                 - parseInt(b.id.replace(/^.+_s/, ''), 10);
        });

        // Merge: recombine all matches into the first block
        var merged = JSON.parse(JSON.stringify(segs[0]));
        merged.id         = baseId;
        merged.targetList = [];
        merged.matches    = [];
        delete merged._canonOnly;
        delete merged._mirrorOnly;
        var seenMatchNos = {};
        segs.forEach(function (s) {
            (s.matches || []).forEach(function (m) {
                // Deduplicate by matchNo (case of _s0/_s1 with same match ×1)
                if (!seenMatchNos[m.matchNo]) {
                    seenMatchNos[m.matchNo] = true;
                    merged.matches.push({ matchNo: m.matchNo, pos1: m.pos1, pos2: m.pos2, target: 0 });
                }
            });
        });

        // Remove all segments and add the merged block
        pfData.unscheduled = pfData.unscheduled.filter(function (b) {
            var m = segRx.exec(b.id);
            return !(m && m[1] === baseId);
        });
        pfData.unscheduled.push(merged);
        pfDirty = true;
    });
}

/* ============================================================
   Unscheduled blocks — collapsible grouping by category
   ============================================================ */
function pfToggleUnschedGroup(evCode) {
    pfUnschedCollapsed[evCode] = !pfUnschedCollapsed[evCode];
    var body  = document.getElementById('pfUG_' + evCode);
    var arrow = document.getElementById('pfUGA_' + evCode);
    if (body)  body.style.display   = pfUnschedCollapsed[evCode] ? 'none' : '';
    if (arrow) arrow.textContent    = pfUnschedCollapsed[evCode] ? '▶' : '▼';
    pfRefreshDragula();
}

function pfLoadUnscheduled() {
    pfMergeUnscheduledSegments();   // regroup if all segments are unscheduled
    var list = pfData.unscheduled;
    var html = '';

    if (!list.length) {
        html = '<em style="color:#999;font-size:.78em;">' + pfEscHtml(Lng_NoUnscheduledBlocks) + '</em>';
    } else {
        // Group by event code preserving order of appearance
        var groups     = {};
        var groupOrder = [];
        list.forEach(function (b) {
            if (!groups[b.event]) {
                groups[b.event] = { color: b.color, blocks: [] };
                groupOrder.push(b.event);
            }
            groups[b.event].blocks.push(b);
        });

        groupOrder.forEach(function (evCode) {
            var g         = groups[evCode];
            var collapsed = !!pfUnschedCollapsed[evCode];
            var arrow     = collapsed ? '▶' : '▼';
            var bodyDisp  = collapsed ? 'display:none;' : '';

            html += '<div class="pf-unsched-grp">'
                  + '<div class="pf-unsched-grp-hdr" onclick="pfToggleUnschedGroup(\'' + pfEsc(evCode) + '\')">'
                  + '<span id="pfUGA_' + pfEsc(evCode) + '" class="pf-unsched-grp-arrow">' + arrow + '</span>'
                  + '<strong>' + pfEscHtml(evCode) + '</strong>'
                  + '<span class="pf-unsched-grp-count">(' + g.blocks.length + ')</span>'
                  + '</div>'
                  + '<div class="pf-drop-zone pf-dz" '
                  +   'id="pfUG_' + pfEsc(evCode) + '" '
                  +   'data-slot-idx="-1" data-col="-1" data-wave-row="0" '
                  +   'style="' + bodyDisp + '">';

            g.blocks.forEach(function (b) {
                var color   = b.color;
                var textClr = pfContrastColor(color);
                var label   = b.type === 'training'
                    ? (Lng_WarmUpShort + ' ' + b.event)
                    : (b.event + ' ' + (b.phaseName || ''));

                // Add match identifiers for segments (≤ 3 matches)
                var matchInfo = '';
                if (b.type === 'phase' && b.matches && b.matches.length && b.matches.length <= 3) {
                    var isTeam = parseInt(b.teamEvent) === 1;
                    matchInfo = b.matches.map(function (m) {
                        return isTeam
                            ? (m.pos1 || '?')
                            : (m.pos1 || '?') + '⚔' + (m.pos2 || '?');
                    }).join(' ');
                }

                var rmBtn = (b.type === 'training')
                    ? '<span class="pf-ut-rm" onclick="pfDeleteTraining(\'' + pfEsc(b.id) + '\',event)" title="' + pfEscHtml(Lng_DeleteWarmUp) + '">✕</span>'
                    : '';
                html += '<div class="pf-unsched-tile pf-tile" '
                      + 'id="unsched_' + pfEsc(b.id) + '" '
                      + 'data-block-id="' + pfEsc(b.id) + '" '
                      + 'data-slot-idx="-1" data-seg-idx="0" '
                      + 'data-pf-event="' + pfEsc(b.event) + '" '
                      + 'style="background:' + color + ';color:' + textClr + ';">'
                      + rmBtn
                      + '<span class="pf-ut-label">' + pfEscHtml(label) + '</span>'
                      + (matchInfo ? '<span class="pf-ut-match">' + pfEscHtml(matchInfo) + '</span>' : '')
                      + '</div>';
            });

            html += '</div>'   // .pf-dz (group body)
                  + '</div>';  // .pf-unsched-grp
        });
    }

    $('#unscheduledList').html(html);
    pfRefreshDragula();
}

/* ============================================================
   Target face display
   ============================================================ */
function pfToggleBlasons(show) {
    pfShowBlason = show;
    if (show) {
        $('body').addClass('pf-show-blason');
        pfFetchEventFaces(function (eventFaces) {
            pfApplyBlasons(eventFaces);
        });
    } else {
        $('body').removeClass('pf-show-blason');
    }
}

/** Fetches (and caches) the evCode -> svg filename map, then calls back with it. */
function pfFetchEventFaces(callback) {
    if (pfEventFacesCache) {
        callback(pfEventFacesCache);
        return;
    }
    $.getJSON(PF_AJAX + '?action=getTargetFaces', function (data) {
        pfEventFacesCache = data.eventFaces || {};
        callback(pfEventFacesCache);
    });
}

/** evCode for a tile's data-block-id: strips the phase_ prefix, wave suffixes (_w1…),
 *  segment suffixes (_seg2…) and phase suffixes (_32…). */
function pfBlockIdToEvCode(blockId) {
    return (blockId || '')
        .replace(/^phase_/, '')
        .replace(/(_w\d+|_seg\d+)*$/, '')
        .replace(/_\d+$/, '');
}

function pfApplyBlasons(eventFaces) {
    $('.pf-tile').each(function () {
        var evCode = pfBlockIdToEvCode($(this).attr('data-block-id'));
        var face = eventFaces[evCode];
        var svg = face ? face.svg : '0.svg';
        $(this).find('.pf-tile-svg img').attr('src', PF_SVG + svg);
    });
}

/* ============================================================
   Save
   ============================================================ */
function pfSave() {
    pfStatus(Lng_Saving, '');
    $('#btnSave').prop('disabled', true);

    var payload = {
        targets:          pfData.targets,
        slots:            pfData.slots,
        unscheduled:      pfData.unscheduled,
        deletedTrainings: pfDeletedTrainings
    };

    $.ajax({
        url:         PF_AJAX + '?action=save',
        method:      'POST',
        contentType: 'application/json',
        data:        JSON.stringify(payload),
        success: function (resp) {
            $('#btnSave').prop('disabled', false);
            if (resp.ok) {
                pfDirty = false;
                pfStatus(Lng_Saved +' ✔', 'ok');
                if (resp.errors && resp.errors.length) {
                    pfStatus(Lng_SavedWithError +' ' + resp.errors.length, 'error');
                }
            } else {
                pfStatus(Lng_Error +' : ' + (resp.error || Lng_Unknown), 'error');
            }
        },
        error: function () {
            $('#btnSave').prop('disabled', false);
            pfStatus(Lng_ErrorSave, 'error');
        }
    });
}

function pfStatus(msg, cls) {
    var el = $('#pfStatus');
    el.text(msg).removeClass('ok error');
    if (cls) el.addClass(cls);
}

/* ============================================================
   Inline slot editor (initialisation after render)
   ============================================================ */
function pfInitSlotEditors() {
    $('#pfGrid').find('.pf-slot-inputs input').on('keydown', function (e) {
        if (e.key === 'Enter') {
            $(this).closest('.pf-slot-header').find('button:first').trigger('click');
        } else if (e.key === 'Escape') {
            $(this).closest('.pf-slot-header').find('button:last').trigger('click');
        }
    });
}

/* ============================================================
   Utilities
   ============================================================ */

/** Computes the contiguous segments in the target list relative to the columns */
function pfGetContiguousSegments(targetList, allTargets) {
    if (!targetList || !targetList.length) return [];

    var tSet = {};
    targetList.forEach(function (t) { tSet[t] = true; });

    var segs = [];
    var inSeg = false;
    var curSeg = null;

    for (var ci = 0; ci < allTargets.length; ci++) {
        var t = allTargets[ci];
        if (tSet[t]) {
            if (!inSeg) {
                curSeg = { startCol: ci, startTarget: t, endTarget: t, span: 1 };
                inSeg = true;
            } else {
                curSeg.endTarget = t;
                curSeg.span++;
            }
        } else {
            if (inSeg) {
                segs.push(curSeg);
                inSeg = false;
                curSeg = null;
            }
        }
    }
    if (inSeg && curSeg) segs.push(curSeg);

    return segs.length ? segs : [{ startCol: 0, startTarget: allTargets[0] || 1, endTarget: allTargets[0] || 1, span: 1 }];
}

/** Unique DOM ID for a tile */
function pfTileId(slotIdx, blockId, segIdx) {
    return 'tile_' + slotIdx + '_' + pfEsc(blockId) + '_' + (segIdx || 0);
}

/** Escapes for an HTML attribute */
function pfEsc(str) {
    return (str + '').replace(/[^a-zA-Z0-9_\-]/g, '_');
}

/** Escapes for HTML text */
function pfEscHtml(str) {
    return (str + '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}

/** Contrasting text colour (black or white) based on background luminosity.
 *  Accepts '#rrggbb' and 'rgba(r,g,b,a)'. */
function pfContrastColor(color) {
    var r, g, b;
    var m = (color + '').match(/rgba?\(\s*(\d+),\s*(\d+),\s*(\d+)/i);
    if (m) {
        r = parseInt(m[1]); g = parseInt(m[2]); b = parseInt(m[3]);
    } else {
        var hex = (color + '').replace('#', '');
        if (hex.length === 3) hex = hex[0]+hex[0]+hex[1]+hex[1]+hex[2]+hex[2];
        r = parseInt(hex.slice(0,2),16);
        g = parseInt(hex.slice(2,4),16);
        b = parseInt(hex.slice(4,6),16);
    }
    var lum = (0.299*r + 0.587*g + 0.114*b) / 255;
    return lum > 0.55 ? '#222' : '#fff';
}

/** Adds minutes to HH:MM */
function pfAddMinutes(time, min) {
    var parts = (time || '00:00').split(':');
    var h = parseInt(parts[0], 10) || 0;
    var m = parseInt(parts[1], 10) || 0;
    m += parseInt(min, 10) || 0;
    h += Math.floor(m / 60);
    m = m % 60;
    return pfPad2(h % 24) + ':' + pfPad2(m);
}

function pfPad2(n) { return n < 10 ? '0' + n : '' + n; }

function pfTodayStr() {
    var d = new Date();
    return d.getFullYear() + '-' + pfPad2(d.getMonth()+1) + '-' + pfPad2(d.getDate());
}

function pfDateStr(dt) {
    return dt.getFullYear() + '-' + pfPad2(dt.getMonth()+1) + '-' + pfPad2(dt.getDate());
}

function pfTimeStr(dt) {
    return pfPad2(dt.getHours()) + ':' + pfPad2(dt.getMinutes());
}

/** Difference in minutes between two "YYYY-MM-DD HH:MM" dateTime strings */
function pfTimeDiffMinutes(dt1, dt2) {
    var a = new Date(dt1.replace(' ', 'T') + ':00');
    var b = new Date(dt2.replace(' ', 'T') + ':00');
    return Math.round((b - a) / 60000);
}

/* ============================================================
   Print — schedule plan (phases/categories per target and time slot)
   ============================================================ */
/** Printable schedule plan for the shooting director: NOT a shrunk copy of the
 *  big editing grid (unreadable once squeezed to fit a page). Instead, one
 *  section per time slot (and per wave), listing every target as a compact
 *  card: category (event code) and phase — or "Échauffement" for warm-ups —
 *  so the director can tell at a glance which phase is running and where each
 *  category currently is. */
function pfPrint() {
    if (!pfData) return;

    var targets = pfData.targets || [];
    var slots   = pfData.slots || [];

    var titleParts = [];
    document.querySelectorAll('table.Tabella .Title').forEach(function (el) {
        var t = el.textContent.trim();
        if (t) titleParts.push(t);
    });
    var titleHtml = (titleParts.length
        ? titleParts.map(function (t) { return '<div>' + t + '</div>'; }).join('')
        : '<div>'+ Lng_PrintFOP +' — '+ Lng_OrisFinals +'</div>')
        + '<div class="ps-subtitle">' + Lng_PrintFOP + '</div>';

    var body = '';
    for (var si = 0; si < slots.length; si++) {
        body += pfBuildScheduleSlotSection(slots[si], targets);
    }
    if (!body) {
        body = '<div class="ps-empty">' + Lng_NotScheduled + '</div>';
    }

    var printStyles = [
        '@page { size: A4 portrait; margin: 12mm; }',
        '*, *::before, *::after {',
        '  print-color-adjust: exact !important;',
        '  -webkit-print-color-adjust: exact !important;',
        '}',
        'html, body { background: #fff; color: #000; margin: 0; padding: 0;',
        '  font-family: sans-serif; font-size: 12px; }',
        '.ps-title { text-align: center; margin-bottom: 14px; color: #1e3a5a; line-height: 1.4; }',
        '.ps-title div:first-child { font-size: 1.5em; font-weight: bold; }',
        '.ps-title div:not(:first-child):not(.ps-subtitle) { font-size: 1.05em; }',
        '.ps-subtitle { font-size: 1.15em; font-weight: bold; margin-top: 4px; }',
        '.ps-empty { text-align: center; color: #777; margin-top: 2em; }',
        '.ps-slot { break-inside: avoid; page-break-inside: avoid; margin-bottom: 14px; }',
        '.ps-slot-hdr {',
        '  display: flex; align-items: baseline; gap: 10px;',
        '  background: #1e3a5a; color: #fff; padding: 4px 10px;',
        '  border-radius: 4px; font-weight: bold;',
        '}',
        '.ps-slot-date { font-size: .95em; }',
        '.ps-slot-time { font-size: 1.15em; }',
        '.ps-slot-wave { font-size: .85em; font-weight: normal; opacity: .85; }',
        '.ps-slot-hdr-training { background: #a85d00; }',
        '.ps-pause {',
        '  display: flex; align-items: baseline; gap: 10px; break-inside: avoid; page-break-inside: avoid;',
        '  margin-bottom: 14px; padding: 3px 10px; border: 1px dashed #999; border-radius: 4px;',
        '  background: #f0f0f0; color: #555;',
        '}',
        '.ps-pause .ps-slot-date { font-size: .9em; }',
        '.ps-pause .ps-slot-time { font-size: 1.05em; font-weight: bold; }',
        '.ps-pause-lbl { margin-left: auto; font-weight: bold; text-transform: uppercase; letter-spacing: .03em; }',
        '.ps-slot-training {',
        '  margin-left: auto; font-size: .95em; font-weight: bold; text-transform: uppercase;',
        '  letter-spacing: .03em; background: rgba(255,255,255,.25); padding: 2px 8px;',
        '  border-radius: 10px;',
        '}',
        '.ps-cards {',
        '  display: flex; flex-wrap: nowrap; gap: 4px;',
        '  border: 1px solid #ccc; border-top: 0; border-radius: 0 0 4px 4px;',
        '  padding: 8px;',
        '}',
        '.ps-card {',
        '  min-width: 0; box-sizing: border-box; border: 1px solid rgba(0,0,0,.25);',
        '  border-radius: 4px; padding: 3px 2px; text-align: center; overflow: hidden;',
        '}',
        '.ps-card-target { font-size: .72em; font-weight: bold; opacity: .85;',
        '  white-space: normal; word-break: break-word; }',
        '.ps-card-evcode { font-weight: bold; font-size: 1em; line-height: 1.1;',
        '  margin-top: 2px; white-space: normal; overflow-wrap: break-word; }',
        '.ps-card-phase { font-size: .72em; margin-top: 1px;',
        '  white-space: normal; overflow-wrap: break-word; }',
        '.ps-card-conflict { font-size: .65em; font-weight: bold; color: #fff;',
        '  background: #c00; border-radius: 3px; padding: 1px 2px; margin-bottom: 2px; }',
        '.ps-card-empty { background: #fafafa; border-style: dashed; display: flex;',
        '  flex-direction: column; justify-content: center; min-height: 50px; opacity: .7; }',
        '.ps-card-training { opacity: .55; border-style: dashed; border-width: 2px; }',
        '.ps-card-free { font-size: .75em; color: #777; font-style: italic;',
        '  white-space: normal; }',
    ].join('\n');

    var win = window.open('', '_blank', 'width=900,height=1100');
    if (!win) {
        alert(Lng_PopupBlocked);
        return;
    }

    win.document.write(
        '<!DOCTYPE html><html><head>'
      + '<meta charset="utf-8">'
      + '<title>'+ Lng_PrintFOP +' — '+ Lng_Print +'</title>'
      + '<style>' + printStyles + '</style>'
      + '</head><body>'
      + '<div class="ps-title">' + titleHtml + '</div>'
      + body
      + '<script>window.addEventListener("load", function () { window.print(); });<\/script>'
      + '</body></html>'
    );
    win.document.close();
}

/* ---- Print format choice: current plan (cards) or condensed table ---- */
function pfOpenPrintChoice() {
    if (!pfData) return;
    document.getElementById('pfPrintChoice').style.display = 'flex';
}
function pfClosePrintChoice() {
    document.getElementById('pfPrintChoice').style.display = 'none';
}
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') pfClosePrintChoice(); });

/** Condensed print: ONE table, rows = time slots (one per wave), columns = targets; adjacent targets
 *  with the same block are merged into one coloured cell, empty slots are printed as break rows.
 *  Same layout as the preview of the automatic placement (lib/autoplan.js, fapRender). */
function pfPrintCondensed() {
    if (!pfData) return;
    var targets = (pfData.targets || []).slice();
    var slots   = (pfData.slots || []).slice().sort(function (a, b) { return pfSlotStartMs(a) - pfSlotStartMs(b); });
    var waveLabels = ['AB', 'CD', 'EF', 'GH'];
    var N = targets.length;

    var titleParts = [];
    document.querySelectorAll('table.Tabella .Title').forEach(function (el) {
        // title without the tournament code (<span class="pf-tourcode">)
        var c = el.cloneNode(true);
        c.querySelectorAll('.pf-tourcode').forEach(function (x) { x.remove(); });
        var t = c.textContent.replace(/\s+/g, ' ').trim();
        if (t) titleParts.push(t);
    });
    // Title only (no sub-titles: the date line and the "plan" line are left out)
    var titleHtml = '<div>' + pfEscHtml(titleParts.length ? titleParts[0] : (Lng_PrintFOP + ' — ' + Lng_OrisFinals)) + '</div>';

    var rows = '', prevDate = null, any = false;
    var SEP = '<tr class="pc-sep"><td colspan="' + (N + 2) + '"></td></tr>';   // black separator line between rows
    slots.forEach(function (slot) {
        var blocks = slot.blocks || [];
        var dur    = Number(slot.duration) || 0;
        var rowsForSlot = '';

        if (!blocks.length) {
            // empty slot = break
            var pd = dur * (slot.waves || 1);
            var pt = '<td class="pc-time">' + slot.time + '–' + pfAddMinutes(slot.time, pd) + '</td>';   // time on both sides
            rowsForSlot = '<tr>' + pt
                        + '<td colspan="' + N + '" class="pc-pause">' + pfEscHtml(Lng_Pause) + (pd > 0 ? ' — ' + pd + ' min' : '') + '</td>'
                        + pt + '</tr>' + SEP;
        } else {
            var totalWaves = Math.max(slot.waves || 1, 1);
            blocks.forEach(function (b) { totalWaves = Math.max(totalWaves, (b.waveRow || 0) + 1); });
            for (var wr = 0; wr < totalWaves; wr++) {
                var byTarget = {}, used = false;
                blocks.forEach(function (b) {
                    if ((b.waveRow || 0) !== wr) return;
                    (b.targetList || []).forEach(function (t) { byTarget[t] = b; used = true; });
                });
                if (!used) continue;
                var st = pfAddMinutes(slot.time, dur * wr), en = pfAddMinutes(slot.time, dur * (wr + 1));
                var tag = totalWaves > 1 ? ' <span class="pc-wave">' + (waveLabels[wr] || ('V' + (wr + 1))) + '</span>' : '';
                var tds = '';
                for (var i = 0; i < N;) {
                    var blk = byTarget[targets[i]] || null;
                    if (!blk) { tds += '<td></td>'; i++; continue; }
                    var span = 1;
                    while (i + span < N && byTarget[targets[i + span]] === blk) span++;
                    var isTr  = blk.type === 'training';
                    var label = isTr ? (Lng_WarmUpShort + ' ' + (blk.event || '')) : ((blk.event || '') + ' ' + (blk.phaseName || ''));
                    var color = blk.color || '#eee';
                    tds += '<td colspan="' + span + '" class="pc-cell' + (isTr ? ' pc-warm' : '') + '" style="background:' + color + ';color:' + pfContrastColor(color) + ';">'
                         + pfEscHtml(label.trim()) + '</td>';
                    i += span;
                }
                var wt = '<td class="pc-time">' + st + '–' + en + tag + '</td>';   // time on both sides
                rowsForSlot += '<tr>' + wt + tds + wt + '</tr>' + SEP;
            }
        }
        if (!rowsForSlot) return;
        any = true;
        if (slot.date !== prevDate) {
            rows += '<tr><td colspan="' + (N + 2) + '" class="pc-date">' + pfEscHtml(slot.date) + '</td></tr>';
            prevDate = slot.date;
        }
        rows += rowsForSlot;
    });

    var head = '<tr><th>' + pfEscHtml(Lng_Hour) + '</th>';
    targets.forEach(function (t) { head += '<th>' + t + '</th>'; });
    head += '<th>' + pfEscHtml(Lng_Hour) + '</th></tr>';
    if (rows.slice(-SEP.length) === SEP) rows = rows.slice(0, -SEP.length);   // no line after the last row
    var body = any ? '<table class="pc-grid">' + head + rows + '</table>'
                   : '<div class="pc-empty">' + pfEscHtml(Lng_NotScheduled) + '</div>';

    var css = [
        '@page { size: A4 landscape; margin: 10mm; }',
        '*, *::before, *::after { print-color-adjust: exact !important; -webkit-print-color-adjust: exact !important; }',
        'html, body { background: #fff; color: #000; margin: 0; padding: 0; font-family: sans-serif; font-size: 11px; }',
        'body { width: 277mm; }',  /* = printable width (A4 landscape - margins): same layout on screen and on paper */
        '.pc-title { text-align: center; margin-bottom: 10px; color: #1e3a5a; line-height: 1.4; }',
        '.pc-title div:first-child { font-size: 1.5em; font-weight: bold; }',
        '.pc-empty { text-align: center; color: #777; margin-top: 2em; }',
        '.pc-grid { border-collapse: separate; border-spacing: 2px 1px; width: 100%; table-layout: fixed; }',  /* small gap between rows */
        '.pc-grid tr.pc-sep td { height: 0; padding: 0; border: 0; border-top: 1px solid #000; border-radius: 0; }',
        '.pc-grid th, .pc-grid td { border: 1px solid #999; border-radius: 3px; padding: 3px 4px; text-align: center; overflow: hidden; }',
        '.pc-grid th { background: #1e3a5a; color: #fff; }',
        '.pc-grid th:first-child, .pc-grid th:last-child, .pc-time { width: 15ch; }',
        '.pc-grid tr { break-inside: avoid; page-break-inside: avoid; }',
        '.pc-time { font-weight: bold; white-space: nowrap; background: #f3f6fa; }',
        '.pc-wave { font-weight: normal; font-size: .85em; color: #555; }',
        '.pc-date { background: #dde5ee; font-weight: bold; text-align: left !important; }',
        '.pc-cell { font-weight: bold; font-size: .9em; overflow-wrap: anywhere; }',
        '.pc-warm { opacity: .6; border-style: dashed !important; }',
        '.pc-pause { background: repeating-linear-gradient(45deg,#eee 0 6px,#ddd 6px 12px); font-weight: bold; color: #555; text-transform: uppercase; letter-spacing: .03em; }',
    ].join('\n');

    var win = window.open('', '_blank', 'width=1100,height=800');
    if (!win) { alert(Lng_PopupBlocked); return; }
    win.document.write(
        '<!DOCTYPE html><html><head><meta charset="utf-8">'
      + '<title>' + pfEscHtml(Lng_PrintFOP) + ' — ' + pfEscHtml(Lng_Print) + '</title>'
      + '<style>' + css + '</style></head><body>'
      + '<div id="pcWrap"><div class="pc-title">' + titleHtml + '</div>'
      + body + '</div>'
      // Fit on ONE page: if the content is taller than the printable height of an A4 landscape page
      // (210mm - 2 x 10mm margins), scale it down (never below 50%) before printing.
      + '<script>window.addEventListener("load", function () {'
      + '  var w = document.getElementById("pcWrap");'
      + '  var availH = (190 / 25.4) * 96 * 0.97, h = w.offsetHeight;'
      + '  if (h > availH) w.style.zoom = Math.max(0.5, availH / h).toFixed(3);'
      + '  window.print();'
      + '});<\/script>'
      + '</body></html>'
    );
    win.document.close();
}

/* ---- Waiting times per category (between successive phases of the same event) ---- */

/** Same definition as the auto-placement statistics (lib/autoplan.inc.php): for each phase, the wait is the gap
 *  between its start and the end of the previous phase of the same event (the smallest strictly earlier phase;
 *  Bronze/Gold (1 and 0) follow the semi-finals). Warm-ups only count for the start of the category. */
function pfComputeWaitStats() {
    var ev = {};
    (pfData.slots || []).forEach(function (slot) {
        var dur = (parseInt(slot.duration, 10) || 0) * 60000, base = pfSlotStartMs(slot);
        (slot.blocks || []).forEach(function (b) {
            var wr = b.waveRow || 0, st = base + wr * dur, en = st + dur;
            var key = (parseInt(b.teamEvent, 10) === 1 ? 'T|' : 'I|') + b.event;
            var e = ev[key] || (ev[key] = { code: b.event, team: parseInt(b.teamEvent, 10) === 1, first: st, last: en, date: slot.date, phases: {} });
            e.first = Math.min(e.first, st);
            if (b.type === 'training') return;
            e.last = Math.max(e.last, en);
            var ph = parseInt(b.phase, 10);
            var p = e.phases[ph] || (e.phases[ph] = { phase: ph, name: b.phaseName || String(ph), start: st, end: en, date: slot.date });
            p.start = Math.min(p.start, st); p.end = Math.max(p.end, en);
        });
    });
    var out = [];
    Object.keys(ev).forEach(function (k) {
        var e = ev[k], list = Object.keys(e.phases).map(function (x) { return e.phases[x]; });
        list.sort(function (a, b) { return a.start - b.start; });
        var wait = 0, mx = 0, gaps = [];
        list.forEach(function (it) {
            var pe = null, pn = '';
            list.forEach(function (o) {
                var before = it.phase <= 1 ? (o.phase >= 2) : (o.phase > it.phase);
                if (before && o.date === it.date && (pe === null || o.end > pe)) { pe = o.end; pn = o.name; }
            });
            if (pe === null) return;
            var g = Math.max(0, Math.round((it.start - pe) / 60000));
            wait += g; mx = Math.max(mx, g);
            if (g > 0) gaps.push(pn + ' → ' + it.name + ' : ' + g + ' ' + Lng_Min);
        });
        out.push({ code: e.code, team: e.team, first: e.first, last: e.last, wait: wait, max: mx, gaps: gaps });
    });
    out.sort(function (a, b) { return a.first - b.first || (a.code < b.code ? -1 : 1); });
    return out;
}

function pfWaitHm(ms) { var d = new Date(ms); return pfPad2(d.getHours()) + ':' + pfPad2(d.getMinutes()); }

/** HTML <table> of the waiting times (shared by the on-screen modal and the printout). */
function pfWaitTableHtml() {
    var rows = pfComputeWaitStats();
    if (!rows.length) return '<div style="text-align:center;color:#777;padding:1em;">' + pfEscHtml(Lng_NotScheduled) + '</div>';
    var h = '<table><tr><th>' + pfEscHtml(Lng_WaitCategory) + '</th><th class="n">' + pfEscHtml(Lng_Start) + '</th><th class="n">' + pfEscHtml(Lng_End)
          + '</th><th class="n">' + pfEscHtml(Lng_WaitSum) + '</th><th class="n">' + pfEscHtml(Lng_WaitMax) + '</th><th>' + pfEscHtml(Lng_WaitDetail) + '</th></tr>';
    rows.forEach(function (r) {
        h += '<tr><td>' + (r.team ? '👥 ' : '') + pfEscHtml(r.code) + '</td><td class="n">' + pfWaitHm(r.first) + '</td><td class="n">' + pfWaitHm(r.last)
           + '</td><td class="n">' + r.wait + ' ' + pfEscHtml(Lng_Min) + '</td><td class="n">' + r.max + ' ' + pfEscHtml(Lng_Min)
           + '</td><td>' + pfEscHtml(r.gaps.join(' ; ')) + '</td></tr>';
    });
    h += '</table>';
    return h;
}

function pfOpenWaitTimes() {
    if (!pfData) return;
    document.getElementById('pfWaitBody').innerHTML = pfWaitTableHtml();
    document.getElementById('pfWait').style.display = 'flex';
}
function pfCloseWaitTimes() { document.getElementById('pfWait').style.display = 'none'; }
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') pfCloseWaitTimes(); });

function pfPrintWaitTimes() {
    if (!pfData) return;
    var title = '';
    var el = document.querySelector('table.Tabella .Title');
    if (el) { var c = el.cloneNode(true); c.querySelectorAll('.pf-tourcode').forEach(function (x) { x.remove(); }); title = c.textContent.replace(/\s+/g, ' ').trim(); }
    var css = [
        '@page { size: A4 portrait; margin: 12mm; }',
        '*, *::before, *::after { print-color-adjust: exact !important; -webkit-print-color-adjust: exact !important; }',
        'html, body { background: #fff; color: #000; margin: 0; padding: 0; font-family: sans-serif; font-size: 12px; }',
        '.t { text-align: center; color: #1e3a5a; line-height: 1.4; margin-bottom: 12px; }',
        '.t div:first-child { font-size: 1.5em; font-weight: bold; }',
        '.t div:last-child { font-size: 1.15em; font-weight: bold; }',
        'table { border-collapse: collapse; width: 100%; }',
        'th, td { border: 1px solid #999; padding: 4px 7px; text-align: left; }',
        'th { background: #1e3a5a; color: #fff; }',
        'tr { break-inside: avoid; page-break-inside: avoid; }',
        '.n { text-align: right; white-space: nowrap; }',
    ].join('\n');
    var win = window.open('', '_blank', 'width=900,height=1100');
    if (!win) { alert(Lng_PopupBlocked); return; }
    win.document.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + pfEscHtml(Lng_WaitTimes) + '</title><style>' + css + '</style></head><body>'
        + '<div class="t"><div>' + pfEscHtml(title) + '</div><div>' + pfEscHtml(Lng_WaitTimes) + '</div></div>'
        + pfWaitTableHtml()
        + '<script>window.addEventListener("load", function () { window.print(); });<\/script></body></html>');
    win.document.close();
}

/** Builds the HTML of one or more <div class="ps-slot"> sections (one per wave
 *  that actually has something scheduled) for a single time slot. Unlike the
 *  blason plan, trainings are kept (the director needs to see warm-ups too). */
function pfBuildScheduleSlotSection(slot, targets) {
    var waveLabels = ['AB', 'CD', 'EF', 'GH'];

    // A slot with nothing scheduled in it is a break (pause zone, e.g. the gap between two slots):
    // print it as a slim band so the printed schedule shows when nothing is shot.
    if (!(slot.blocks || []).length) {
        var pauseDur = (Number(slot.duration) || 0) * (slot.waves || 1);
        return '<div class="ps-pause">'
             +   '<span class="ps-slot-date">' + pfEscHtml(slot.date) + '</span>'
             +   '<span class="ps-slot-time">' + slot.time + ' – ' + pfAddMinutes(slot.time, pauseDur) + '</span>'
             +   '<span class="ps-pause-lbl">' + pfEscHtml(Lng_Pause) + (pauseDur > 0 ? ' · ' + pauseDur + ' min' : '') + '</span>'
             + '</div>';
    }

    var waveGroups = {};
    (slot.blocks || []).forEach(function (blk) {
        var wr = blk.waveRow || 0;
        if (!waveGroups[wr]) waveGroups[wr] = [];
        waveGroups[wr].push(blk);
    });

    var waveRowNums = Object.keys(waveGroups).map(Number).sort(function (a, b) { return a - b; });
    var totalWaves  = Math.max(slot.waves || 1, waveRowNums.length || 1);
    var isMultiWave = totalWaves > 1;

    var html = '';
    for (var wr = 0; wr < totalWaves; wr++) {
        var blocks = waveGroups[wr] || [];

        var byTarget = {};
        blocks.forEach(function (blk) {
            (blk.targetList || []).forEach(function (t) { byTarget[t] = blk; });
        });
        var hasAnyUsed = targets.some(function (t) { return byTarget[t]; });
        if (!hasAnyUsed) continue; // nothing scheduled this wave: skip it entirely

        var startTime = pfAddMinutes(slot.time, slot.duration * wr);
        var endTime   = pfAddMinutes(slot.time, slot.duration * (wr + 1));
        var waveTag   = isMultiWave
            ? ('<span class="ps-slot-wave">' + (waveLabels[wr] || ('V' + (wr + 1))) + '</span>')
            : '';
        // When the whole wave is a warm-up, say so once on the slot's own header line
        // instead of repeating "Entraînement" on every single card below.
        var allTraining = blocks.length > 0 && blocks.every(function (blk) { return blk.type === 'training'; });
        var trainingTag = allTraining
            ? ('<span class="ps-slot-training">' + pfEscHtml(Lng_WarmUp) + '</span>')
            : '';

        // Merge consecutive targets sharing the same block (or all empty) into one
        // wider card, so a category spread over many adjacent targets doesn't repeat
        // the same tile over and over — the point being a condensed, readable table.
        var groups = [];
        targets.forEach(function (t) {
            var blk = byTarget[t] || null;
            var prev = groups[groups.length - 1];
            if (prev && prev.blk === blk) {
                prev.targets.push(t);
            } else {
                groups.push({ blk: blk, targets: [t] });
            }
        });

        var cardsHtml = '';
        groups.forEach(function (g) {
            var span  = g.targets.length;
            var first = g.targets[0];
            var last  = g.targets[span - 1];
            var tgtLabel = Lng_Target + (span > 1 ? 's' : '') + ' ' + first + (span > 1 ? '-' + last : '');
            // flex-grow proportional to span, flex-basis 0: all groups of one slot/wave
            // share the row's width exactly in proportion to how many targets they cover,
            // so the whole row always fits on a single printed line, never wraps.
            var cardFlex = 'flex:' + span + ' 1 0;';

            if (!g.blk) {
                cardsHtml += '<div class="ps-card ps-card-empty" style="' + cardFlex + '">'
                           + '<div class="ps-card-target">' + tgtLabel + '</div>'
                           + '<div class="ps-card-free">' + pfEscHtml(Lng_TargetFree) + '</div>'
                           + '</div>';
                return;
            }
            var blk    = g.blk;
            var evCode = blk.event || '';
            var color  = blk.color || '#eee';
            var isTraining = blk.type === 'training';
            // Already said once on the header line in that case, so skip it per-card.
            var label  = isTraining
                ? (allTraining ? '' : Lng_WarmUp)
                : (blk.phaseName || '');
            var conflictMsg = '';
            if (blk.type === 'phase') {
                var ck = blk.event + '|' + blk.phase + '|' + blk.teamEvent;
                conflictMsg = pfConflictIds[ck] || '';
            }
            // Warm-up tiles are visually toned down (faded color, dashed outline) so
            // they read as "secondary" next to the real match phases on the same sheet.
            cardsHtml += '<div class="ps-card' + (isTraining ? ' ps-card-training' : '') + '" style="' + cardFlex + 'background:' + color + ';color:' + pfContrastColor(color) + ';">'
                       + (conflictMsg ? '<div class="ps-card-conflict" title="' + pfEscHtml(conflictMsg) + '">⚠ ' + Lng_Conflict + '</div>' : '')
                       + '<div class="ps-card-target">' + tgtLabel + '</div>'
                       + '<div class="ps-card-evcode">' + pfEscHtml(evCode) + '</div>'
                       + (label ? '<div class="ps-card-phase">' + pfEscHtml(label) + '</div>' : '')
                       + '</div>';
        });

        html += '<div class="ps-slot">'
              +   '<div class="ps-slot-hdr' + (allTraining ? ' ps-slot-hdr-training' : '') + '">'
              +     '<span class="ps-slot-date">' + pfEscHtml(slot.date) + '</span>'
              +     '<span class="ps-slot-time">' + startTime + ' – ' + endTime + '</span>'
              +     waveTag
              +     trainingTag
              +   '</div>'
              +   '<div class="ps-cards">' + cardsHtml + '</div>'
              + '</div>';
    }
    return html;
}

/** Printable "target face plan": NOT a shrunk copy of the big schedule table
 *  (too large / cramped to be usable on paper). Instead, one simple section per
 *  time slot (and per wave, if the slot has two), listing only the targets that
 *  are actually in use that slot, each as a compact card: target number, large
 *  blason icon, event code. Flows and wraps naturally, breaks across as many
 *  pages as needed — built for a field crew reading it off a clipboard, not for
 *  reproducing the editing grid. */
function pfPrintBlasonPlan() {
    if (!pfData) return;
    pfFetchEventFaces(function (eventFaces) {
        pfOpenBlasonPlanWindow(eventFaces);
    });
}

function pfOpenBlasonPlanWindow(eventFaces) {
    var targets = pfData.targets || [];
    var slots   = pfData.slots || [];

    var titleParts = [];
    document.querySelectorAll('table.Tabella .Title').forEach(function (el) {
        var t = el.textContent.trim();
        if (t) titleParts.push(t);
    });
    var titleHtml = (titleParts.length
        ? titleParts.map(function (t) { return '<div>' + t + '</div>'; }).join('')
        : '<div>'+ Lng_PrintFOP +' — '+ Lng_OrisFinals +'</div>')
        + '<div class="pb-subtitle">' + Lng_PrintBlasonPlan + '</div>';

    var body = '';
    for (var si = 0; si < slots.length; si++) {
        body += pfBuildBlasonSlotSection(slots[si], targets, eventFaces);
    }
    if (!body) {
        body = '<div class="pb-empty">' + Lng_NotScheduled + '</div>';
    }

    var printStyles = [
        '@page { size: A4 portrait; margin: 12mm; }',
        '*, *::before, *::after {',
        '  print-color-adjust: exact !important;',
        '  -webkit-print-color-adjust: exact !important;',
        '}',
        'html, body { background: #fff; color: #000; margin: 0; padding: 0;',
        '  font-family: sans-serif; font-size: 12px; }',
        '.pb-title { text-align: center; margin-bottom: 14px; color: #1e3a5a; line-height: 1.4; }',
        '.pb-title div:first-child { font-size: 1.5em; font-weight: bold; }',
        '.pb-title div:not(:first-child):not(.pb-subtitle) { font-size: 1.05em; }',
        '.pb-subtitle { font-size: 1.15em; font-weight: bold; margin-top: 4px; }',
        '.pb-empty { text-align: center; color: #777; margin-top: 2em; }',
        '.pb-slot { break-inside: avoid; page-break-inside: avoid; margin-bottom: 14px; }',
        '.pb-slot-hdr {',
        '  display: flex; align-items: baseline; gap: 10px;',
        '  background: #1e3a5a; color: #fff; padding: 4px 10px;',
        '  border-radius: 4px 4px 0 0; font-weight: bold;',
        '}',
        '.pb-slot-date { font-size: .95em; }',
        '.pb-slot-time { font-size: 1.15em; }',
        '.pb-slot-wave { font-size: .85em; font-weight: normal; opacity: .85; }',
        '.pb-slot-recap {',
        '  display: flex; flex-wrap: wrap; gap: 5px;',
        '  background: #eef2f6; border: 1px solid #ccc; border-top: 0;',
        '  padding: 4px 8px; font-size: .85em;',
        '}',
        '.pb-slot-recap:empty { display: none; }',
        '.pb-recap-badge {',
        '  background: #fff; border: 1px solid #99a; border-radius: 10px;',
        '  padding: 1px 8px; font-weight: bold; white-space: nowrap;',
        '}',
        '.pb-recap-badge-co { color: #c00; border-color: #c00; }',
        '.pb-cards {',
        '  display: flex; flex-wrap: wrap; gap: 6px;',
        '  border: 1px solid #ccc; border-top: 0; border-radius: 0 0 4px 4px;',
        '  padding: 8px;',
        '}',
        '.pb-card {',
        '  width: 92px; box-sizing: border-box; border: 1px solid rgba(0,0,0,.25);',
        '  border-radius: 4px; padding: 4px; text-align: center; break-inside: avoid;',
        '}',
        '.pb-card-target { font-weight: bold; font-size: 1.05em; }',
        '.pb-card-img { display: flex; justify-content: center; align-items: center; gap: 3px; padding: 3px 0; }',
        '.pb-card-img img { max-height: 54px; width: auto; }',
        '.pb-card-img-x2 img { max-height: 42px; }', /* 2 faces on 1 target: slightly smaller so both fit side by side */
        '.pb-card-face { font-size: .9em; font-weight: bold; color: #333; line-height: 1.15; }',
        '.pb-card-face-co { color: #c00 !important; }',
        '.pb-card-empty { background: #fafafa; border-style: dashed; display: flex;',
        '  flex-direction: column; justify-content: center; min-height: 70px; opacity: .7; }',
        '.pb-card-free { font-size: .8em; color: #777; font-style: italic; }',
        '.pb-card-evcode { font-weight: bold; font-size: .88em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; margin-top: 2px; }',
        '.pb-card-phase { font-size: .78em; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }',
    ].join('\n');

    var win = window.open('', '_blank', 'width=900,height=1100');
    if (!win) {
        alert(Lng_PopupBlocked);
        return;
    }

    win.document.write(
        '<!DOCTYPE html><html><head>'
      + '<meta charset="utf-8">'
      + '<title>'+ Lng_PrintBlasonPlan +' — '+ Lng_Print +'</title>'
      + '<style>' + printStyles + '</style>'
      + '</head><body>'
      + '<div class="pb-title">' + titleHtml + '</div>'
      + body
      + '<script>window.addEventListener("load", function () { window.print(); });<\/script>'
      + '</body></html>'
    );
    win.document.close();
}

/** Builds the HTML of one or more <div class="pb-slot"> sections (one per wave
 *  that actually has something scheduled) for a single time slot. */
function pfBuildBlasonSlotSection(slot, targets, eventFaces) {
    var waveLabels = ['AB', 'CD', 'EF', 'GH'];

    var waveGroups = {};
    (slot.blocks || []).forEach(function (blk) {
        var wr = blk.waveRow || 0;
        if (!waveGroups[wr]) waveGroups[wr] = [];
        waveGroups[wr].push(blk);
    });

    var waveRowNums = Object.keys(waveGroups).map(Number).sort(function (a, b) { return a - b; });
    var totalWaves  = Math.max(slot.waves || 1, waveRowNums.length || 1);
    var isMultiWave = totalWaves > 1;

    var html = '';
    for (var wr = 0; wr < totalWaves; wr++) {
        var blocks = waveGroups[wr] || [];

        // target -> block for this wave. Trainings (warm-up) are left off the blason
        // plan: the field crew doesn't need to re-mount a face for a warm-up slot.
        var byTarget = {};
        blocks.forEach(function (blk) {
            if (blk.type === 'training') return;
            (blk.targetList || []).forEach(function (t) { byTarget[t] = blk; });
        });
        var hasAnyUsed = targets.some(function (t) { return byTarget[t]; });
        if (!hasAnyUsed) continue; // nothing to place this wave: skip it entirely

        var startTime = pfAddMinutes(slot.time, slot.duration * wr);
        var endTime   = pfAddMinutes(slot.time, slot.duration * (wr + 1));
        var waveTag   = isMultiWave
            ? ('<span class="pb-slot-wave">' + (waveLabels[wr] || ('V' + (wr + 1))) + '</span>')
            : '';

        // All targets are listed (not just the used ones), so the field crew also
        // sees which targets stay empty/free for this slot. Tally face types along
        // the way, for the per-slot recap badge row.
        var faceCounts = {}; // {label: {count, isCO}}
        var cardsHtml = '';
        targets.forEach(function (t) {
            var blk = byTarget[t];
            if (!blk) {
                cardsHtml += '<div class="pb-card pb-card-empty">'
                           + '<div class="pb-card-target">'+ Lng_Target +' ' + t + '</div>'
                           + '<div class="pb-card-free">' + pfEscHtml(Lng_TargetFree) + '</div>'
                           + '</div>';
                return;
            }
            var evCode  = blk.event || '';
            var face    = eventFaces[evCode];
            var svg     = face ? face.svg   : '0.svg';
            var faceLbl = face ? face.label : '';
            var faceIsCO = !!(face && face.isCO);
            var color   = blk.color || '#eee';
            var label   = blk.phaseName || '';
            // 2 archers per target (letters A/B, or C/D on the CD wave) means 2 faces
            // physically needed on that one target. Team events always share a single
            // target face regardless of team size, and so do full-butt faces.
            var qty = pfFaceQty(blk, face);
            if (faceLbl) {
                if (!faceCounts[faceLbl]) faceCounts[faceLbl] = { count: 0, isCO: faceIsCO };
                faceCounts[faceLbl].count += qty;
            }
            var imgTag  = '<img src="' + PF_SVG + svg + '" alt="">';
            cardsHtml += '<div class="pb-card" style="background:' + color + ';color:' + pfContrastColor(color) + ';">'
                       + '<div class="pb-card-target">'+ Lng_Target +' ' + t + '</div>'
                       + '<div class="pb-card-img' + (qty > 1 ? ' pb-card-img-x2' : '') + '">' + (qty > 1 ? (imgTag + imgTag) : imgTag) + '</div>'
                       + (faceLbl ? '<div class="pb-card-face' + (faceIsCO ? ' pb-card-face-co' : '') + '">' + pfEscHtml(faceLbl) + '</div>' : '')
                       + '<div class="pb-card-evcode">' + pfEscHtml(evCode) + '</div>'
                       + (label ? '<div class="pb-card-phase">' + pfEscHtml(label) + '</div>' : '')
                       + '</div>';
        });

        var recapHtml = Object.keys(faceCounts).sort().map(function (lbl) {
            var fc = faceCounts[lbl];
            return '<span class="pb-recap-badge' + (fc.isCO ? ' pb-recap-badge-co' : '') + '">'
                 + pfEscHtml(lbl) + ' × ' + fc.count + '</span>';
        }).join('');

        html += '<div class="pb-slot">'
              +   '<div class="pb-slot-hdr">'
              +     '<span class="pb-slot-date">' + pfEscHtml(slot.date) + '</span>'
              +     '<span class="pb-slot-time">' + startTime + ' – ' + endTime + '</span>'
              +     waveTag
              +   '</div>'
              +   '<div class="pb-slot-recap">' + recapHtml + '</div>'
              +   '<div class="pb-cards">' + cardsHtml + '</div>'
              + '</div>';
    }
    return html;
}

/* ============================================================
   Target face summary and order
   Every time slot (and each of its waves) starts with new faces, so the
   quantities add up slot after slot, like the qualification sessions.
   Computed from the grid as displayed, unsaved changes included.
   ============================================================ */

/** Calls back with {columns, faces}: columns = one per slot/wave using faces,
 *  faces = {name: {name, svg, size, coeff, isCO, counts: [qty per column], total}}.
 *  Faces of finals events with nothing scheduled are listed with total 0.
 *  Warm-ups are not counted (same rule as the target face plan). */
function pfCountFaces(done) {
    if (!pfData) return;
    $.getJSON(PF_AJAX + '?action=getTargetFaces', function (data) {
        var byEvent    = data.recapFaces || {};
        var targets    = pfData.targets || [];
        var waveLabels = ['AB', 'CD', 'EF', 'GH'];
        var columns    = [];
        var faces      = {};

        function faceRow(info) {
            if (!faces[info.name]) {
                faces[info.name] = { name: info.name, svg: info.svg, size: info.size,
                                     coeff: info.coeff, isCO: info.isCO, counts: [], total: 0 };
            }
            return faces[info.name];
        }
        Object.keys(byEvent).forEach(function (k) { faceRow(byEvent[k]); });

        (pfData.slots || []).forEach(function (slot) {
            var waveCount = slot.waves || 1;
            (slot.blocks || []).forEach(function (b) {
                waveCount = Math.max(waveCount, (b.waveRow || 0) + 1);
            });

            for (var wr = 0; wr < waveCount; wr++) {
                // target -> block, so that a target is counted only once per wave
                var byTarget = {};
                (slot.blocks || []).forEach(function (blk) {
                    if (blk.type === 'training' || (blk.waveRow || 0) !== wr) return;
                    (blk.targetList || []).forEach(function (t) { byTarget[t] = blk; });
                });

                var column = null;
                targets.forEach(function (t) {
                    var blk = byTarget[t];
                    if (!blk) return;
                    var info = byEvent[(parseInt(blk.teamEvent, 10) || 0) + '|' + blk.event];
                    if (!info) return;
                    if (column === null) {
                        column = columns.length;
                        columns.push({
                            date: slot.date,
                            time: pfAddMinutes(slot.time, slot.duration * wr),
                            wave: waveCount > 1 ? (waveLabels[wr] || ('V' + (wr + 1))) : ''
                        });
                    }
                    var row = faceRow(info);
                    var qty = pfFaceQty(blk, info);
                    row.counts[column] = (row.counts[column] || 0) + qty;
                    row.total += qty;
                });
            }
        });

        done({ columns: columns, faces: faces });
    });
}

/** Faces needed on one target of a block: 2 when 2 individual archers share
 *  the target, unless the face takes the whole butt. */
function pfFaceQty(blk, info) {
    return (parseInt(blk.teamEvent, 10) !== 1 && blk.twoPerTarget && !(info && info.full)) ? 2 : 1;
}

function pfOpenGlobalRecap() {
    var COLS_PER_TABLE = 10; // wider plans are split into several tables

    pfCountFaces(function (res) {
        var names = Object.keys(res.faces).filter(function (n) { return res.faces[n].total > 0; }).sort();
        var html  = '';

        if (!names.length) {
            html = '<em style="color:#999;">' + Lng_NoFaceInvolved + '</em>';
        } else {
            for (var from = 0; from < res.columns.length; from += COLS_PER_TABLE) {
                var cols   = res.columns.slice(from, from + COLS_PER_TABLE);
                var isLast = from + COLS_PER_TABLE >= res.columns.length;

                html += '<table><thead><tr><th>' + Lng_TargetFace + '</th><th>' + Lng_Type + '</th>';
                cols.forEach(function (c) {
                    html += '<th>' + pfEscHtml(c.date.split('-').reverse().slice(0, 2).join('/'))
                          + '<br>' + pfEscHtml(c.time) + (c.wave ? ' ' + c.wave : '') + '</th>';
                });
                html += (isLast ? '<th>' + Lng_Total + '</th>' : '') + '</tr></thead><tbody>';

                names.forEach(function (n) {
                    var f = res.faces[n];
                    html += '<tr><td><img src="' + PF_SVG + f.svg + '" style="width:' + f.size + 'px;" alt=""></td>'
                          + '<td' + (f.isCO ? ' style="color:#c00;"' : '') + '>' + pfEscHtml(n) + '</td>';
                    cols.forEach(function (c, i) {
                        html += '<td class="num">' + (f.counts[from + i] || '—') + '</td>';
                    });
                    html += (isLast ? '<td class="num"><strong>' + f.total + '</strong></td>' : '') + '</tr>';
                });

                // Sum per column (last row, styled by printRecapWindow)
                var grand = 0;
                html += '<tr><td colspan="2" style="text-align:right;">' + Lng_Total + '</td>';
                cols.forEach(function (c, i) {
                    html += '<td class="num">' + names.reduce(function (s, n) {
                        return s + (res.faces[n].counts[from + i] || 0);
                    }, 0) + '</td>';
                });
                names.forEach(function (n) { grand += res.faces[n].total; });
                html += (isLast ? '<td class="num">' + grand + '</td>' : '') + '</tr></tbody></table>';
            }
        }

        // Phases not on the grid are not counted: say which ones
        var missing = (pfData.unscheduled || [])
            .filter(function (b) { return b.type === 'phase'; })
            .map(function (b) { return b.event + ' ' + (b.phaseName || ''); });
        if (missing.length) {
            html += '<p style="color:#c00;"><strong>' + Lng_NotScheduled + ' :</strong> '
                  + pfEscHtml(missing.join(', ')) + '</p>';
        }

        var tourName = document.getElementById('tourNameOnly').textContent.trim();
        printRecapWindow(pfEscHtml(tourName), html,
            '@page { size: A4 landscape; } table { margin-bottom: .6cm; break-inside: avoid; } th, td { padding: 4px 6px; }');
    });
}

/** Rows of the order modal (lib/blason.js) */
function blasonOrderItems(done) {
    pfCountFaces(function (res) {
        done(Object.keys(res.faces).sort().map(function (n) {
            return { face: n, count: res.faces[n].total, coeff: res.faces[n].coeff };
        }));
    });
}

/* Warn when leaving with unsaved changes */
window.addEventListener('beforeunload', function (e) {
    if (pfDirty) {
        e.preventDefault();
        e.returnValue = Lng_LostUnsaved;
    }
});
