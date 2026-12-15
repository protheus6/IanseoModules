/* ============================================================
   Placement Auto — modal: proposal, per-archer selection, validation
   Needs QP_ROOT (index.php) and the refresh helpers of qualification.js
   (getCible, loadPickingList, loadUnassignedSection, blasonRecap).
   ============================================================ */
var apData = null;   // last proposal from the server
var apOn   = {};     // [archerId] => true when its change is ticked

function apEsc(s) {
    return String(s === null || s === undefined ? '' : s).replace(/[&<>"]/g, function (c) {
        return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c];
    });
}
function apSeat(t, l) { return t > 0 ? t + l : '—'; }
function apCurKey(p)  { return p.curTarget > 0 ? p.curTarget + '-' + p.curLetter : ''; }
function apDestKey(p) { return p.target + '-' + p.letter; }

function apChanges() {
    return apData ? apData.placements.filter(function (p) { return p.changed; }) : [];
}

function openAutoPlacement() {
    apData = null;
    apOn   = {};
    $('#apBody').html('<em>' + apEsc(AP_LNG.computing) + '</em>');
    $('#apStatus').text('').removeClass('ap-err');
    $('#apCount').text('');
    $('#apValidate').prop('disabled', true);
    $('#apModal').css('display', 'flex');

    $.getJSON(QP_ROOT + 'ajax.php', {action: 'autoPlacePropose', sessId: $('#departId').val(), _ts: Date.now()})
        .done(function (r) {
            if (!r.ok) { $('#apBody').empty(); $('#apStatus').text(r.msg).addClass('ap-err'); return; }
            apData = r;
            apChanges().forEach(function (p) { apOn[p.id] = true; });   // all ticked by default
            apRenderRows();
        })
        .fail(function () {
            $('#apBody').empty();
            $('#apStatus').text(AP_LNG.errCompute).addClass('ap-err');
        });
}

function closeAutoPlacement() {
    $('#apModal').hide();
    apData = null;
}

function apRenderRows() {
    if (!apData) return;
    var showSame = $('#apShowSame').prop('checked');
    var h = '';
    if (apData.skipped && apData.skipped.length) {
        h += '<div class="ap-warn">' + apEsc(AP_LNG.noBlason) + ' ' + apEsc(apData.skipped.join(', ')) + '</div>';
    }
    if (apData.nonPlaced && apData.nonPlaced.length) {
        h += '<div class="ap-warn"><strong>' + apEsc(AP_LNG.nonPlaced.replace('__N__', apData.nonPlaced.length)) + '</strong><ul>';
        apData.nonPlaced.forEach(function (n) {
            h += '<li>' + apEsc(n.name) + ' — ' + apEsc(n.blason) +
                (n.curTarget > 0 ? ' (' + apEsc(AP_LNG.nonPlacedNow.replace('__SEAT__', apSeat(n.curTarget, n.curLetter))) +
                    (n.loseSeat ? ' : ' + apEsc(AP_LNG.loseSeat) : '') + ')' : '') + '</li>';
        });
        h += '</ul></div>';
    }
    if (!apChanges().length) {
        h += '<p><em>' + apEsc(AP_LNG.optimal) + '</em></p>';
    }
    h += '<table class="ap-table"><tr><th></th><th>' + apEsc(AP_LNG.archer) + '</th><th>' + apEsc(AP_LNG.club) + '</th><th>' +
         apEsc(AP_LNG.face) + '</th><th>' + apEsc(AP_LNG.distance) + '</th><th>' + apEsc(AP_LNG.current) + '</th><th>' + apEsc(AP_LNG.proposed) + '</th></tr>';
    apData.placements.forEach(function (p) {
        if (!p.changed && !showSame) return;
        var cls = p.changed ? 'ap-changed' + (apOn[p.id] ? '' : ' ap-off') : 'ap-same';
        h += '<tr class="' + cls + '" data-id="' + p.id + '"><td>' +
            (p.changed ? '<input type="checkbox" class="apChk" data-id="' + p.id + '"' + (apOn[p.id] ? ' checked' : '') + '>' : '') +
            '</td><td>' + apEsc(p.name) + '</td><td>' + apEsc(p.structName) + '</td><td>' + apEsc(p.blason) + '</td>' +
            '<td>' + (p.distance > 0 ? p.distance : '') + '</td>' +
            '<td>' + apSeat(p.curTarget, p.curLetter) + '</td>' +
            '<td><strong>' + apSeat(p.target, p.letter) + '</strong></td></tr>';
    });
    h += '</table>';
    $('#apBody').html(h);
    apUpdateCount();
}

function apUpdateCount() {
    var all = apChanges();
    var n   = all.filter(function (p) { return apOn[p.id]; }).length;
    $('#apCount').text(AP_LNG.selected.replace('__N__', n).replace('__TOTAL__', all.length));
    $('#apCheckAll').prop('checked', all.length > 0 && n === all.length)
                    .prop('indeterminate', n > 0 && n < all.length);
    $('#apValidate').prop('disabled', n === 0);
}

function apToggleAll(on) {
    apChanges().forEach(function (p) { apOn[p.id] = on; });
    apRenderRows();
}

/* A move only makes sense if the seat it targets is free once the plan is applied.
   - Unticking X leaves X on his current seat: whoever was going to that seat can no longer go there.
   - Ticking Y needs the archer who holds Y's target seat to move too. */
function apSetChange(id, on) {
    var changes = apChanges();
    var byId = {};
    changes.forEach(function (p) { byId[p.id] = p; });
    var seen = {};
    (function walk(cid, state) {
        if (seen[cid] || !byId[cid] || !!apOn[cid] === state) return;
        seen[cid] = true;
        apOn[cid] = state;
        var c = byId[cid];
        if (state) {
            // the occupant of the destination must also be moving
            changes.forEach(function (o) { if (apCurKey(o) === apDestKey(c)) walk(o.id, true); });
        } else {
            // whoever targets my current seat can no longer go there
            if (apCurKey(c)) changes.forEach(function (o) { if (apDestKey(o) === apCurKey(c)) walk(o.id, false); });
        }
    })(id, on);
}

$(document).on('change', '.apChk', function () {
    var before = JSON.stringify(apOn);
    apSetChange(+$(this).data('id'), this.checked);
    apRenderRows();
    var n = 0;
    $.each(JSON.parse(before), function (k, v) { if (apOn[k] !== v) n++; });
    if (n > 1) {
        $('#apStatus').removeClass('ap-err').text((this.checked ? AP_LNG.cascadeOn : AP_LNG.cascadeOff).replace('__N__', n - 1));
    } else {
        $('#apStatus').text('');
    }
});

function apRefreshTargets() {
    $('[id^=Cible-]').each(function () { getCible(this); });
    loadPickingList($('#PickingList'));
    loadUnassignedSection();
    blasonRecap();
}

function apValidate() {
    var ids = apChanges().filter(function (p) { return apOn[p.id]; }).map(function (p) { return p.id; });
    if (!ids.length) return;
    $('#apValidate').prop('disabled', true);
    $('#apStatus').removeClass('ap-err').text(AP_LNG.applying);
    $.post(QP_ROOT + 'ajax.php?action=autoPlaceApply&sessId=' + encodeURIComponent($('#departId').val()), {ids: ids}, null, 'json')
        .done(function (r) {
            if (!r.ok) { $('#apStatus').addClass('ap-err').text(r.msg || AP_LNG.errApply); $('#apValidate').prop('disabled', false); return; }
            closeAutoPlacement();
            apRefreshTargets();   // the targets on screen must reflect the new placement
            if (r.skipped && r.skipped.length) {
                alert(AP_LNG.moved.replace('__N__', r.moved) + '\n' + AP_LNG.skipped + ' ' + r.skipped.join(', '));
            }
        })
        .fail(function () {
            $('#apStatus').addClass('ap-err').text(AP_LNG.errApply);
            $('#apValidate').prop('disabled', false);
            apRefreshTargets();   // the DB may have been partly written: resync the screen
        });
}

$(document).on('keydown.apModal', function (e) {
    if (e.key === 'Escape' && $('#apModal').is(':visible')) closeAutoPlacement();
});
