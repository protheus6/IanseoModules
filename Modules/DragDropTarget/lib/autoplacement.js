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

var apSeed = 0;      // seed of the random draw (0 = the server picks a new one)
var AP_OPTS_KEY = 'apOpts';

function apGetOpts() {
    return {
        catMode:      $('#apOptCat').val(),
        order:        $('#apOptOrder').val(),
        clubMode:     $('#apOptClub').val(),
        faceMode:     $('#apOptFace').val(),
        maxPerTarget: $('#apOptMax').val(),
        targetFrom:   $('#apOptFrom').val() || 0,
        targetTo:     $('#apOptTo').val() || 0,
        keep:         $('#apOptKeep').prop('checked') ? 1 : 0,
        seed:         apSeed
    };
}

function apRestoreOpts() {
    try {
        var o = JSON.parse(localStorage.getItem(AP_OPTS_KEY) || '{}');
        // a saved value is only restored if it is still a valid choice (options may change between versions)
        var setSel = function (sel, v) {
            if (v !== undefined && $(sel).find('option[value="' + v + '"]').length) $(sel).val(v);
        };
        setSel('#apOptCat', o.catMode);
        setSel('#apOptOrder', o.order);
        setSel('#apOptClub', o.clubMode);
        setSel('#apOptFace', o.faceMode);
        setSel('#apOptMax', o.maxPerTarget);
        if (o.targetFrom > 0) $('#apOptFrom').val(o.targetFrom);
        if (o.targetTo > 0)   $('#apOptTo').val(o.targetTo);
        $('#apOptKeep').prop('checked', !!(+o.keep));
    } catch (e) {}
    $('#apNewDraw').toggle($('#apOptOrder').val() === 'random');
}

function apSaveOpts() {
    var o = apGetOpts(); delete o.seed;
    try { localStorage.setItem(AP_OPTS_KEY, JSON.stringify(o)); } catch (e) {}
}

var apGen      = 0;   // number of the current computation: the answers of an older one are ignored
var apRankWarn = '';  // error while reading the FFTA rankings, shown above the table

/* readFirst: FFTA national ranking order, first read the missing or out-of-date rankings.
   Only the click on "Read the FFTA rankings" asks for it: opening the modal or changing an
   option never contacts the FFTA (not to load the federation's servers), the copies are used. */
function apCompute(readFirst) {
    var gen = ++apGen;
    apData = null;
    apOn   = {};
    apRankWarn = '';
    $('#apBody').html('<em>' + apEsc(AP_LNG.computing) + '</em>');
    $('#apStatus').text('').removeClass('ap-err');
    $('#apCount').text('');
    $('#apValidate').prop('disabled', true);
    $('#apRank').hide().empty();

    if (readFirst === true && $('#apOptOrder').val() === 'ranking') {
        apShowProgress(AP_LNG.rankPrepare, 0, 0);
        apReadRankings(gen, function () { apPropose(gen); });
    } else {
        apPropose(gen);
    }
}

function apPropose(gen) {
    var params = $.extend({action: 'autoPlacePropose', sessId: $('#departId').val(), _ts: Date.now()}, apGetOpts());
    $.getJSON(QP_ROOT + 'ajax.php', params)
        .done(function (r) {
            if (gen !== apGen) return;
            if (!r.ok) { $('#apBody').empty(); $('#apStatus').text(r.msg).addClass('ap-err'); return; }
            apData = r;
            apSeed = r.opts.seed;   // the draw actually used: sent back as is when validating
            apChanges().forEach(function (p) { apOn[p.id] = true; });   // all ticked by default
            apRenderRank();
            apRenderRows();
        })
        .fail(function () {
            if (gen !== apGen) return;
            $('#apBody').empty();
            $('#apStatus').text(AP_LNG.errCompute).addClass('ap-err');
        });
}

/* FFTA national ranking (button click only): the server finds the archers of the competition (all
   sessions) added or changed since the last reading and says which rankings they need (none: no
   request at all); those are read one per call so the progress can be shown. Stops at the first
   failure: the archers not looked up yet are then looked up at the next click. */
function apReadRankings(gen, done) {
    var sess = $('#departId').val();
    $.getJSON(QP_ROOT + 'ajax.php', {action: 'rankingPrepare', sessId: sess, _ts: Date.now()})
        .done(function (r) {
            if (gen !== apGen) return;
            if (!r.ok) { $('#apBody').empty(); $('#apStatus').text(r.msg).addClass('ap-err'); return; }
            if (r.err) apRankWarn = r.err;
            var todo = r.todo || [], cats = r.cats || {}, i = 0;
            (function next() {
                if (gen !== apGen) return;
                if (i >= todo.length) {
                    apShowProgress(AP_LNG.computing, 1, 1);
                    done();
                    return;
                }
                // under the bar: the categories (all sessions) served by the ranking being read
                apShowProgress(AP_LNG.rankReading.replace('__N__', i + 1).replace('__TOTAL__', todo.length),
                    i, todo.length, cats[todo[i]] ? AP_LNG.rankCats.replace('__CAT__', cats[todo[i]]) : '');
                $.post(QP_ROOT + 'ajax.php?action=rankingFetch&sessId=' + encodeURIComponent(sess), {id: todo[i]}, null, 'json')
                    .done(function (f) {
                        if (f && f.ok) { i++; } else { apRankWarn = (f && f.err) || '?'; i = todo.length; }
                        next();
                    })
                    .fail(function () { apRankWarn = 'ajax'; i = todo.length; next(); });
            })();
        })
        .fail(function () {
            if (gen !== apGen) return;
            $('#apBody').empty();
            $('#apStatus').text(AP_LNG.errCompute).addClass('ap-err');
        });
}

/* Progress bar in the body of the modal: $done / $total (percentage shown), or a moving bar
   when $total is 0 (length unknown yet), and an optional line under the bar ($sub).
   The bar is kept between two calls so its width slides. */
function apShowProgress(label, done, total, sub) {
    var $p = $('#apProgress');
    if (!$p.length) {
        $('#apBody').html('<div id="apProgress"><div class="ap-progress-txt"><span class="ap-progress-label"></span>' +
            '<span class="ap-progress-pct"></span></div><div class="ap-progress"><div class="ap-progress-bar"></div></div>' +
            '<div class="ap-progress-sub"></div></div>');
        $p = $('#apProgress');
    }
    $p.find('.ap-progress-label').text(label);
    $p.find('.ap-progress-sub').text(sub || '');
    var $bar = $p.find('.ap-progress-bar');
    if (total > 0) {
        var pct = Math.round(100 * done / total);
        $bar.removeClass('ap-indeterminate').css('width', pct + '%');
        $p.find('.ap-progress-pct').text(pct + ' %');
    } else {
        $bar.addClass('ap-indeterminate').css('width', '');
        $p.find('.ap-progress-pct').text('');
    }
}

/* Line above the table: which ranking, how many archers ranked, date of the copies, what is
   left to read, and the only button that contacts the FFTA */
function apRenderRank() {
    var k = apData && apData.ranking;
    if (!k) { $('#apRank').hide().empty(); return; }
    var txt;
    if (!k.read) {
        txt = AP_LNG.rankNotRead.replace('__DISC__', k.disc).replace('__SEASON__', k.season);
    } else {
        txt = AP_LNG.rankInfo.replace('__DISC__', k.disc).replace('__SEASON__', k.season)
            .replace('__N__', k.ranked).replace('__TOTAL__', k.total);
        if (k.readAt > 0) {
            txt += ' ' + AP_LNG.rankCopy.replace('__DATE__', new Date(k.readAt * 1000).toLocaleString([], {dateStyle: 'short', timeStyle: 'short'}));
        }
        if (k.toRead > 0) txt += ' ' + AP_LNG.rankToRead.replace('__N__', k.toRead);
    }
    var h = apEsc(txt);
    h += '<input type="button" class="Button" id="apRankRead" value="' + apEsc(AP_LNG.rankRead) + '">';
    // before the click: a notice asking to wait, when the click will look archers up
    if (!k.read || k.toRead > 0) h += '<br><span class="ap-rank-long">' + apEsc(AP_LNG.rankLong) + '</span>';
    if (apRankWarn) h += '<br><span class="ap-rank-warn">' + apEsc(AP_LNG.rankErr.replace('__ERR__', apRankWarn)) + '</span>';
    // archers whose lookup table is not FRA: left out of the ranking, placed at the end
    if (k.foreign > 0) h += '<br><span class="ap-rank-foreign">⚠ ' + apEsc(AP_LNG.rankForeign.replace('__N__', k.foreign)) + '</span>';
    $('#apRank').html(h).show();
}

function apAvg(v) {
    if (v === null || v === undefined) return apEsc(AP_LNG.notRanked);
    return String(Math.round(+v * 100) / 100);
}

/* Exact average with its 2 decimals (list of the perfect ties) */
function apAvgExact(v) {
    if (v === null || v === undefined) return apEsc(AP_LNG.notRanked);
    return (Math.round(+v * 100) / 100).toFixed(2);
}

/* The scores of the FFTA ranking (3 at most), best first; a missing score is shown as a dash */
function apScores3(s) {
    var out = [], n = Math.max(3, s ? s.length : 0);
    for (var i = 0; i < n; i++) out.push(s && s[i] !== undefined && s[i] !== null ? String(+s[i]) : '–');
    return out.join(' / ');
}

/* Mark of an archer in a perfect tie (see apRenderRows), next to its average */
function apTieMark(n) {
    if (!n) return '';
    return ' <span class="ap-tie" title="' + apEsc(AP_LNG.rankTie.replace('__N__', n)) + '">⚠ ' + (+n) + '</span>';
}

// The ONLY way to contact the FFTA: the user's click
$(document).on('click', '#apRankRead', function () { apCompute(true); });

function openAutoPlacement() {
    apSeed = 0;
    apRestoreOpts();
    $('#apModal').css('display', 'flex');
    apCompute();
}

$(document).on('change', '#apOptCat, #apOptClub, #apOptFace, #apOptMax, #apOptFrom, #apOptTo, #apOptKeep', function () {
    apSaveOpts();
    apCompute();
});
$(document).on('change', '#apOptOrder', function () {
    apSeed = 0;   // a new order means a new draw
    $('#apNewDraw').toggle(this.value === 'random');
    apSaveOpts();
    apCompute();
});
$(document).on('click', '#apNewDraw', function () {
    apSeed = 0;
    apCompute();
});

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
    // FFTA national ranking: perfect ties (same average, same scores: at most 3 published) that
    // nothing else can split; the name decided, the user has to check: the rule, what to check
    // (the other scores of these archers) and its source are recalled. One line per archer:
    // exact average, its 3 scores, name, category, then the seat proposed
    if (apData.ties && apData.ties.length) {
        var byId = {};
        apData.placements.forEach(function (p) { byId[p.id] = p; });
        (apData.nonPlaced || []).forEach(function (n) { byId[n.id] = n; });
        h += '<div class="ap-warn ap-tie-warn"><strong>⚠ ' + apEsc(AP_LNG.rankTies.replace('__N__', apData.ties.length)) + '</strong>' +
             '<div class="ap-tie-rule">' + apEsc(AP_LNG.rankTiesRule) + '</div>' +
             '<div class="ap-tie-check">' + apEsc(AP_LNG.rankTiesCheck) + '</div>' +
             '<div class="ap-tie-source">' + apEsc(AP_LNG.rankTiesSource) + '</div><table class="ap-tie-list">';
        apData.ties.forEach(function (t, i) {
            var rows = t.ids.map(function (id) { return byId[id]; }).filter(Boolean);
            rows.forEach(function (p, j) {
                h += '<tr' + (j === 0 ? ' class="ap-tie-first"' : '') + '>' +
                    (j === 0 ? '<td class="ap-tie-n" rowspan="' + rows.length + '">' + apEsc(AP_LNG.rankTie.replace('__N__', i + 1)) + ' :</td>' : '') +
                    '<td class="ap-num">' + apAvgExact(p.avg) + '</td>' +
                    '<td>(' + apScores3(p.scores) + ')</td>' +
                    '<td>' + apEsc(p.name) + '</td><td>' + apEsc(p.cat || '') + '</td>' +
                    '<td>→ <strong>' + apSeat(p.target || 0, p.letter || '') + '</strong></td></tr>';
            });
        });
        h += '</table></div>';
    }
    if (!apChanges().length) {
        h += '<p><em>' + apEsc(AP_LNG.optimal) + '</em></p>';
    }
    var withAvg = !!apData.ranking;   // FFTA national ranking order: average column
    h += '<table class="ap-table"><tr><th></th><th>' + apEsc(AP_LNG.archer) + '</th><th>' + apEsc(AP_LNG.category) + '</th>' +
         (withAvg ? '<th>' + apEsc(AP_LNG.average) + '</th>' : '') + '<th>' + apEsc(AP_LNG.club) + '</th><th>' +
         apEsc(AP_LNG.face) + '</th><th>' + apEsc(AP_LNG.distance) + '</th><th>' + apEsc(AP_LNG.current) + '</th><th>' + apEsc(AP_LNG.proposed) + '</th></tr>';
    apData.placements.forEach(function (p) {
        if (!p.changed && !showSame) return;
        var cls = p.changed ? 'ap-changed' + (apOn[p.id] ? '' : ' ap-off') : 'ap-same';
        h += '<tr class="' + cls + '" data-id="' + p.id + '"><td>' +
            (p.changed ? '<input type="checkbox" class="apChk" data-id="' + p.id + '"' + (apOn[p.id] ? ' checked' : '') + '>' : '') +
            '</td><td>' + apEsc(p.name) + '</td><td>' + apEsc(p.cat) + '</td>' + (withAvg ? '<td>' + apAvg(p.avg) + apTieMark(p.tie) + '</td>' : '') +
            '<td>' + apEsc(p.structName) + '</td><td>' + apEsc(p.blason) + '</td>' +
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
    $.post(QP_ROOT + 'ajax.php?action=autoPlaceApply&sessId=' + encodeURIComponent($('#departId').val()), $.extend({ids: ids}, apGetOpts()), null, 'json')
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
