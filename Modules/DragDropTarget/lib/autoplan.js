/* Final target plan - "Auto placement" modal.
 * Needs: pfData / pfRender / pfLoadUnscheduled / pfRefreshDragula / pfDeletedTrainings / pfDirty (final.js),
 *        PF_AJAX, FAP_LNG (autoplan_modal.php). Nothing is written to the database here:
 *        the generated plan is loaded in the editor and saved with the usual "Save" button. */
var fapCfg = null, fapLast = null;

function fapQ(id) { return document.getElementById(id); }
function fapStatus(t) { fapQ('fapStatus').textContent = t || ''; }
function fapEsc(s) { return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

function fapFill(sel, opts, def) {
    sel.innerHTML = opts.map(function (o) {
        return '<option value="' + o[0] + '"' + (o[0] == def ? ' selected' : '') + '>' + fapEsc(o[1]) + '</option>';
    }).join('');
}

function fapOpen() {
    var go = function () { fapQ('fapModal').style.display = 'block'; if (!fapLast) fapToggleForm(true); };
    if (fapCfg) return go();
    fapStatus(FAP_LNG.computing);
    fetch(PF_AJAX + '?action=autoPlanConfig').then(function (r) { return r.json(); }).then(function (d) {
        fapStatus('');
        if (d.error) { alert(FAP_LNG.errCompute); return; }
        fapCfg = d;
        fapQ('fapDate').value = d.date || '';
        fapQ('fapTargets').value = d.targets;
        ['team', 'young', 'adult'].forEach(function (b) {
            fapQ('fapEv_' + b).innerHTML = d.events[b].map(function (e) {
                return '<label title="' + fapEsc(e.name + ' — ' + FAP_LNG.firstPhase + ' ' + e.fp) + '"><input type="checkbox" data-b="' + b + '" value="' + fapEsc(e.code) + '" checked> ' + fapEsc(e.code) + '</label>';
            }).join('') || '<em>' + fapEsc(FAP_LNG.noEvents) + '</em>';
        });
        var ph = [[0, FAP_LNG.never], [16, '1/16'], [8, '1/8'], [4, '1/4'], [2, '1/2'], [1, FAP_LNG.goldBronze]];
        var wv = [[9999, FAP_LNG.oneWaveAlways], [8, '1/8'], [4, '1/4'], [2, '1/2'], [1, FAP_LNG.goldBronze]];
        ['young', 'adult'].forEach(function (b) {
            fapFill(fapQ('fapOne_' + b), ph, 2);
            fapFill(fapQ('fapWave_' + b), wv, 4);
        });
        go();
    }).catch(function () { fapStatus(''); alert(FAP_LNG.errCompute); });
}
function fapToggleForm(show) {
    var f = fapQ('fapForm');
    var open = (typeof show === 'boolean') ? show : f.style.display === 'none';
    f.style.display = open ? '' : 'none';
    fapQ('fapAccArrow').textContent = open ? '▼' : '▶';
}
function fapClose() { fapQ('fapModal').style.display = 'none'; }
function fapAll(b, on) {
    document.querySelectorAll('#fapModal input[data-b="' + b + '"]').forEach(function (c) { c.checked = !!on; });
}

function fapAddPause(at, dur) {
    var box = fapQ('fapPauses');
    var none = box.querySelector('.fap-none'); if (none) none.remove();
    var div = document.createElement('div');
    div.className = 'fap-pause';
    div.innerHTML = fapEsc(FAP_LNG.pauseAt) + ' <input type="time" class="fap-pz-at" value="' + (at || '12:00') + '"> ' + fapEsc(FAP_LNG.pauseDur) +
        ' <input type="number" class="fap-pz-dur" value="' + (dur || 30) + '" min="5"> ' + fapEsc(FAP_LNG.min) + ' <a href="#" title="' + fapEsc(FAP_LNG.remove) + '">✕</a>';
    div.querySelector('a').onclick = function () {
        div.remove();
        if (!box.querySelector('.fap-pause')) box.innerHTML = '<em class="fap-none">' + fapEsc(FAP_LNG.noPause) + '</em>';
        return false;
    };
    box.appendChild(div);
}

function fapOptions() {
    var blocks = {};
    ['team', 'young', 'adult'].forEach(function (b) {
        blocks[b] = {
            events: Array.prototype.map.call(document.querySelectorAll('#fapModal input[data-b="' + b + '"]:checked'), function (c) { return c.value; }),
            structure: document.querySelector('input[name=fapStruct_' + b + ']:checked').value
        };
        if (b !== 'team') {
            blocks[b].oneArcher = +fapQ('fapOne_' + b).value;
            blocks[b].oneWave = +fapQ('fapWave_' + b).value;
        }
    });
    var pauses = Array.prototype.map.call(document.querySelectorAll('#fapPauses .fap-pause'), function (d) {
        return { at: d.querySelector('.fap-pz-at').value, dur: +d.querySelector('.fap-pz-dur').value };
    }).filter(function (p) { return p.at && p.dur > 0; });
    return {
        date: fapQ('fapDate').value, start: fapQ('fapStart').value, targets: +fapQ('fapTargets').value,
        respectOthers: fapQ('fapRespect').checked,
        warmThreshold: +fapQ('fapWarmThr').value,
        order: fapQ('fapOrder').value.split(','),
        align: fapQ('fapAlign').checked,
        syncYoung: fapQ('fapSync').checked,
        center: fapQ('fapCenter').checked,
        mix: fapQ('fapMix').checked,
        pauses: pauses,
        ind:  { match: +fapQ('fapMatchInd').value,  warm: +fapQ('fapWarmInd').value },
        team: { match: +fapQ('fapMatchTeam').value, warm: +fapQ('fapWarmTeam').value },
        blocks: blocks
    };
}

function fapGenerate() {
    var o = fapOptions();
    if (!o.date) { alert(FAP_LNG.pickDate); return; }
    if (!o.blocks.team.events.length && !o.blocks.young.events.length && !o.blocks.adult.events.length) { alert(FAP_LNG.pickEvent); return; }
    fapStatus(FAP_LNG.computing);
    fetch(PF_AJAX + '?action=autoPlanGenerate', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(o) })
        .then(function (r) { return r.json(); }).then(function (d) {
            fapStatus('');
            if (d.error) { alert(d.msg || FAP_LNG.errCompute); return; }
            fapLast = { opt: o, res: d };
            fapQ('fapApplyBtn').disabled = false;
            fapRender(d);
            fapToggleForm(false);
        }).catch(function () { fapStatus(''); alert(FAP_LNG.errCompute); });
}

function fapRender(d) {
    var N = d.targets, rows = {}, keys = [];
    d.cells.forEach(function (c) {
        var k = c.start;
        if (!rows[k]) { rows[k] = { t: c.time, e: c.endTime, cells: {} }; keys.push(k); }
        c.targets.forEach(function (t) { rows[k].cells[t] = c; });
    });
    (d.pauses || []).forEach(function (pz) {
        rows[pz.start] = { t: pz.time, e: pz.endTime, pause: pz.dur, cells: {} };
        keys.push(pz.start);
    });
    (d.gaps || []).forEach(function (g) {
        rows[g.start] = { t: g.time, e: g.endTime, gap: true, cells: {} };
        keys.push(g.start);
    });
    keys.sort(function (a, b) { return a - b; });
    var s = d.summary;
    var sum = '<b>' + fapEsc(FAP_LNG.summary.replace('__END__', s.end).replace('__ROWS__', s.rows).replace('__WAIT__', s.totalWait).replace('__MAX__', s.maxWait)) + '</b>';
    d.warnings.forEach(function (w) { sum += '<div class="warn">⚠ ' + fapEsc(w) + '</div>'; });
    fapQ('fapSummary').innerHTML = sum;

    var h = '<div class="fap-preview-wrap"><table class="fap-grid"><tr><th>' + fapEsc(FAP_LNG.time) + '</th>';
    for (var t = 1; t <= N; t++) h += '<th>' + t + '</th>';
    h += '</tr>';
    keys.forEach(function (k) {
        var r = rows[k];
        h += '<tr><td class="fap-time">' + r.t + '–' + r.e + '</td>';
        if (r.gap) { h += '<td colspan="' + N + '" class="fap-gap"></td></tr>'; return; }
        if (r.pause) { h += '<td colspan="' + N + '" class="pause">' + fapEsc(FAP_LNG.pause) + ' — ' + r.pause + ' ' + fapEsc(FAP_LNG.min) + '</td></tr>'; return; }
        for (var t = 1; t <= N;) {
            var c = r.cells[t];
            if (!c) { h += '<td></td>'; t++; continue; }
            var span = 1;
            while (t + span <= N && r.cells[t + span] === c) span++;
            h += '<td colspan="' + span + '" class="' + (c.kind === 'warm' ? 'warm' : '') + '" style="background-color:' + c.color + '" title="' + fapEsc(c.label + ' ' + c.time + '–' + c.endTime) + '">' + fapEsc(c.label) + (c.wave ? ' ' + fapEsc(FAP_LNG.wave2) : '') + '</td>';
            t += span;
        }
        h += '</tr>';
    });
    h += '</table></div>';

    h += '<table class="fap-stats"><tr><th>' + fapEsc(FAP_LNG.event) + '</th><th>' + fapEsc(FAP_LNG.start) + '</th><th>' + fapEsc(FAP_LNG.end) + '</th><th>' + fapEsc(FAP_LNG.waitSum) + '</th><th>' + fapEsc(FAP_LNG.waitMax) + '</th></tr>';
    d.stats.forEach(function (x) {
        h += '<tr><td>' + (x.team ? '👥 ' : '') + fapEsc(x.code) + '</td><td>' + x.first + '</td><td>' + x.last + '</td><td>' + x.wait + ' ' + fapEsc(FAP_LNG.min) + '</td><td>' + x.maxWait + ' ' + fapEsc(FAP_LNG.min) + '</td></tr>';
    });
    h += '</table>';
    fapQ('fapPreview').innerHTML = h;
}

/** Loads the generated plan in the editor (replacing the slots/warm-ups of the selected events). Saved with the usual Save button. */
function fapApply() {
    if (!fapLast || typeof pfData === 'undefined' || !pfData) return;
    if (!confirm(FAP_LNG.confirm.replace(/\\n/g, '\n'))) return;
    var plan = JSON.parse(JSON.stringify(fapLast.res.plan)), o = fapLast.opt, sel = {};
    o.blocks.team.events.forEach(function (c) { sel['1|' + c] = 1; });
    ['young', 'adult'].forEach(function (b) { o.blocks[b].events.forEach(function (c) { sel['0|' + c] = 1; }); });
    var evKey = function (b) { return ((b.teamEvent === true || b.teamEvent == 1) ? 1 : 0) + '|' + b.event; };

    // seats of the existing blocks (pos1/pos2), kept for the new ones
    var old = {};
    var collect = function (b) {
        if (b.type !== 'phase' || b.rr) return;   // Round Robin blocks share matchNos with the bracket: ignore
        (b.matches || []).forEach(function (m) { old[evKey(b) + '|' + m.matchNo] = m; });
    };
    pfData.slots.forEach(function (s) { s.blocks.forEach(collect); });
    pfData.unscheduled.forEach(collect);

    // remove the previous blocks of the selected events (warm-ups of the DB are deleted on save)
    var drop = function (b) {
        if (b.rr) return true;   // Round Robin rounds are not generated by the auto-placement: keep them
        if (!sel[evKey(b)]) return true;
        if (b.type === 'training' && b.fwKey && pfDeletedTrainings.indexOf(b.fwKey) < 0) pfDeletedTrainings.push(b.fwKey);
        return false;
    };
    pfData.slots = pfData.slots.filter(function (s) {
        var before = s.blocks.length;
        s.blocks = s.blocks.filter(drop);
        return !(before > 0 && s.blocks.length === 0);
    });
    pfData.unscheduled = pfData.unscheduled.filter(drop);

    // previous empty slots (gaps) located inside the span of the new plan are replaced by the new ones
    var spanStart = null, spanEnd = null;
    plan.slots.forEach(function (ps) {
        var k = plan.date + ' ' + ps.time;
        if (spanStart === null || k < spanStart) spanStart = k;
        if (spanEnd === null || k > spanEnd) spanEnd = k;
    });
    pfData.slots = pfData.slots.filter(function (s) {
        if (s.blocks.length) return true;
        var k = s.date + ' ' + s.time;
        return !(spanStart !== null && k >= spanStart && k <= spanEnd);
    });

    // add the generated slots (merged into an existing slot with the same date/time/duration)
    plan.slots.forEach(function (ps) {
        ps.blocks.forEach(function (b) {
            (b.matches || []).forEach(function (m) {
                var om = old[evKey(b) + '|' + m.matchNo];
                if (om) { m.pos1 = om.pos1; m.pos2 = om.pos2; if (om.mirrorTarget) m.mirrorTarget = om.mirrorTarget; }
            });
        });
        var ex = pfData.slots.filter(function (s) {
            return s.date === ps.date && s.time === ps.time && parseInt(s.duration, 10) === ps.duration && (parseInt(s.waves, 10) || 1) === (ps.waves || 1);
        })[0];
        if (ex) ex.blocks = ex.blocks.concat(ps.blocks);
        else pfData.slots.push(ps);
    });
    pfData.slots.sort(function (a, b) { return (a.date + ' ' + a.time) < (b.date + ' ' + b.time) ? -1 : ((a.date + ' ' + a.time) > (b.date + ' ' + b.time) ? 1 : 0); });

    // columns: at least the generated ones
    var maxT = Math.max.apply(null, [fapLast.res.targets].concat(pfData.targets));
    var tg = [];
    for (var t = 1; t <= maxT; t++) tg.push(t);
    if (maxT > pfData.targets.length || pfData.targets.some(function (v, i) { return v !== i + 1; })) {
        pfData.targets = pfData.targets.concat(tg).filter(function (v, i, a) { return a.indexOf(v) === i; }).sort(function (a, b) { return a - b; });
    }

    fapFillGaps();
    pfDirty = true;
    fapClose();
    pfRender();
    pfLoadUnscheduled();
    pfRefreshDragula();
    pfStatus(FAP_LNG.applied, 'ok');
}

/** Materialises each gap between two consecutive slots of the same day (breaks, idle time) by an empty slot.
 *  Empty slots are not stored in the database, so this is done at every load of the plan. */
function fapFillGaps() {
    if (!pfData || !pfData.slots || pfData.slots.length < 2) return;
    var slots = pfData.slots.filter(function (s) { return s.blocks.length || !/^slot_gap_/.test(String(s.id)); });
    slots.sort(function (a, b) { return pfSlotStartMs(a) - pfSlotStartMs(b); });
    var out = [], maxEnd = null, maxEndDate = null;
    slots.forEach(function (s) {
        var st = pfSlotStartMs(s);
        if (maxEnd !== null && maxEndDate === s.date && st > maxEnd) {
            var d = new Date(maxEnd);
            var hh = ('0' + d.getHours()).slice(-2), mm = ('0' + d.getMinutes()).slice(-2);
            out.push({ id: 'slot_gap_' + s.date + '_' + hh + mm, date: s.date, time: hh + ':' + mm, duration: Math.round((st - maxEnd) / 60000), waves: 1, blocks: [] });
        }
        out.push(s);
        var en = pfSlotEndMs(s);
        if (maxEnd === null || en > maxEnd || maxEndDate !== s.date) { maxEnd = en; maxEndDate = s.date; }
    });
    pfData.slots = out;
}
