/* ============================================================
   QualifsP — Target plan
   Dependencies: jQuery (ianseo), Dragula (CDN)
   QP_ROOT, QP_SESS_ID, QP_SORT: injected by index.php
   ============================================================ */

/* The picking list, the "without session" section, the target cards and the
   target face recap are now rendered server-side by index.php (SSR), so the
   initial load no longer needs blasonRecap()/loadPickingList()/
   loadUnassignedSection()/getCible() — those stay in use for refreshing
   content after an action (move, delete, clear…), see moveArcher() etc. */
$(function () {
    loadDragula();
    pqInitHoverStructure();
	pqInitHoverCategory();
	pqInitHoverBlason();
	pqInitHoverArcherOnCible();
    $('#qpSearch').on('input', filterPickingList);
    hideSwitch();
    hideAffectedSwitch();
    filterPickingList();
});



/* ----------------------------------------------------------
   Native accordion (without Bootstrap)
---------------------------------------------------------- */
function qpToggle(header) {
    var item = $(header).closest('.qp-accordion-item');
    var body = item.find('.qp-accordion-body').first();
    var isOpen = item.hasClass('qp-open');

    if (isOpen) {
        body.addClass('qp-hidden');
        item.removeClass('qp-open');
    } else {
        body.removeClass('qp-hidden');
        item.addClass('qp-open');
        // Load content if not yet done (lazy loading)
        var container = body.find('[id^=blsItem-]');
        if (container.length && container.find('.blasonContent').children().length === 0) {
            if (container.attr('id') === 'blsItem-unassigned') {
                loadUnassignedSection();
            } else {
                loadOnePickingItem(container[0]);
            }
        }
    }
}

/* ----------------------------------------------------------
   Target face summary (banner + print cover page)
---------------------------------------------------------- */
function blasonRecap() {
    var sessId = $('#departId').val();
    $.get(QP_ROOT + 'ajax.php', {
        action: 'blasonRecap',
        sessId: sessId
    }, function (data) {
        $('#recapBlason').html(data);
    });
    $.get(QP_ROOT + 'ajax.php', {
        action: 'blasonRecapPrint',
        sessId: sessId
    }, function (data) {
        $('#printBlasonBody').html(data);
    });
}

/* ----------------------------------------------------------
   Full picking list (session groups)
---------------------------------------------------------- */
function loadPickingList(container) {
    $(container).find('[id^=blsItem-]').not('#blsItem-unassigned').each(function () {
        loadOnePickingItem(this);
    });
}

/* ----------------------------------------------------------
   Whole picking list rebuilt server-side ('pickingListAll'), used after
   adding an archer: his target face, distance or category may have no
   group yet, so loadPickingList() (existing groups only) cannot show him.
   Open groups, scroll position, search and "assigned" filter are kept.
---------------------------------------------------------- */
var _pickingListReq = 0;   // number of the latest request (an older answer is ignored)

function pickingGroupKey(item) {
    var $i = $(item);
    if ($i.is('#tgl-unassigned'))    return 'unassigned';
    if ($i.is('[data-pq-category]')) return 'cat:' + $i.attr('data-pq-category');
    return 'face:' + $i.attr('data-pq-blason') + '||' + $i.attr('data-pq-distance');
}

function reloadPickingList() {
    var req = ++_pickingListReq;
    $.get(QP_ROOT + 'ajax.php', {
        action: 'pickingListAll',
        sessId: $('#departId').val(),
        sort:   QP_SORT,
        _ts:    Date.now()
    }, function (html) {
        if (req !== _pickingListReq) return;
        var list = $('#PickingList');
        var open = {};
        list.find('.qp-accordion-item.qp-open').each(function () { open[pickingGroupKey(this)] = true; });
        var scroll = list.scrollTop();

        list.html(html);

        list.find('.qp-accordion-item').each(function () {
            if (open[pickingGroupKey(this)]) {
                $(this).addClass('qp-open').find('.qp-accordion-body').first().removeClass('qp-hidden');
            }
        });
        list.scrollTop(scroll);
        filterPickingList();   // search + "show assigned" toggle
        loadDragula();
    });
}

function loadOnePickingItem(elt) {
    $.get(QP_ROOT + 'ajax.php', {
        action:          'pickingList',
        sessId:          $('#departId').val(),
        tfId:            $(elt).data('blason')          || '',
        blasonAlias:     $(elt).data('blasonAlias')     || '',
        blasonDistance:  $(elt).data('blasonDistance')  || 0,
        cat:             $(elt).data('category')        || '',
        sort:            QP_SORT
    }, function (data) {
        $(elt).find('.blasonContent').html(data);
        var total    = $(elt).find('.blasonContent').children().length;
        var affected = $(elt).find('.blasonContent .affected').length;
        $(elt).closest('.qp-accordion-item').find('.memberCount').text(total);
        $(elt).closest('.qp-accordion-item').find('.memberAffectedCount').text(affected);
		if(affected != total) {
			$(elt).closest('.qp-accordion-item').find('.memberAffectedCount').addClass('memberAffectedCount-hl');
		}
		else {
			$(elt).closest('.qp-accordion-item').find('.memberAffectedCount').removeClass('memberAffectedCount-hl');
		}
        hideAffectedSwitch();
        filterPickingList();
        loadDragula();
    });
}

/* ----------------------------------------------------------
   "Without session" section
---------------------------------------------------------- */
function loadUnassignedSection() {
    var elt = document.getElementById('blsItem-unassigned');
    if (!elt) return;
    $.get(QP_ROOT + 'ajax.php', {
        action: 'unassignedList',
        sessId: $('#departId').val()
    }, function (data) {
        $(elt).find('.blasonContent').html(data);
        var total = $(elt).find('.blasonContent .qp-picker-item').length;
        var section = $('#tgl-unassigned');
        section.find('.memberCount').text(total);
        section.find('.memberAffectedCount').text(0);
        if (total > 0) {
            section.find('.memberAffectedCount').addClass('memberAffectedCount-hl');
            section.show();
        } else {
            section.find('.memberAffectedCount').removeClass('memberAffectedCount-hl');
            section.hide();
        }
        filterPickingList();
        loadDragula();
    });
}

/* ----------------------------------------------------------
   Target detail
---------------------------------------------------------- */
function getCible(item) {
    var id   = $(item).attr('id') || '';          // "Cible-2"
    var cNum = id.replace('Cible-', '');           // "2"
    if (!cNum || isNaN(parseInt(cNum))) return;
    $.get(QP_ROOT + 'ajax.php', {
        action:   'cible',
        sessId:   $('#departId').val(),
        cibleNum: cNum,
        _ts:      Date.now()
    }, function (data) {
        $(item).html(data);
        loadDragula();
    });
}

/* ----------------------------------------------------------
   Move an archer
---------------------------------------------------------- */
function moveArcher(archer, source, target) {
    var cNum    = (target && ($(target).closest('[id^=Cible-]').attr('id') || '').replace('Cible-', '')) || '0';
    var cLetter = (target && $(target).parent().find('.cibleLetter').val()) || '0';
    // .always(): even if the server refuses the move (e.g. wheelchair archer on
    // the back row — rejected with 409 as a safety net, normally already blocked
    // by dragula's accepts()), the UI must be refreshed to match the real DB
    // state, since dragula already moved the element optimistically on drop.
    $.get(QP_ROOT + 'ajax.php', {
        action:   'moveArcher',
        sessId:   $('#departId').val(),
        archerId: $(archer).find('.archerId').val(),
        cNum:     cNum,
        cLetter:  cLetter
    }).always(function () {
        if (target) getCible($(target).parent().closest('[id^=Cible-]'));
        if (source) getCible($(source).parent().closest('[id^=Cible-]'));
        var oldCible = $(archer).find('input.cibleNum').val();
        if (oldCible && oldCible !== '0') getCible($('#Cible-' + oldCible));
        loadPickingList($('#PickingList'));
        loadUnassignedSection();
        blasonRecap();
    });
}

/* ----------------------------------------------------------
   Clear a target
---------------------------------------------------------- */
function removeCible(item) {
    var cible    = $(item).closest('[id^=Cible-]');
    var cibleNum = (cible.attr('id') || '').replace('Cible-', '');
    $.get(QP_ROOT + 'ajax.php', {
        action:   'clearCible',
        sessId:   $('#departId').val(),
        cibleNum: cibleNum,
        _ts:      Date.now()
    }, function () {
        getCible(cible);
        loadPickingList($('#PickingList'));
        loadUnassignedSection();
        blasonRecap();
    });
}

/* ----------------------------------------------------------
   Target drag & drop (content swap)
---------------------------------------------------------- */
var _draggedCibleNum = null;
var _insertDst       = null;

$(document).on('dragstart', '.qp-cible-move-handle', function (e) {
    var wrap = $(this).closest('[id^=Cible-]');
    _draggedCibleNum = (wrap.attr('id') || '').replace('Cible-', '');
    _insertDst = null;
    e.originalEvent.dataTransfer.effectAllowed = 'move';
    e.originalEvent.dataTransfer.setData('text/plain', _draggedCibleNum);
    wrap.addClass('qp-cible-dragging');
});

$(document).on('dragend', '.qp-cible-move-handle', function () {
    $('.qp-cible-wrap').removeClass('qp-cible-dragging qp-cible-drop-after qp-cible-drop-before');
    _draggedCibleNum = null;
    _insertDst = null;
});

$(document).on('dragover', '.qp-cible-wrap', function (e) {
    if (!_draggedCibleNum) return;
    e.preventDefault();
    e.originalEvent.dataTransfer.dropEffect = 'move';
    var cNum    = parseInt(($(this).attr('id') || '').replace('Cible-', ''));
    var srcNum  = parseInt(_draggedCibleNum);
    $('.qp-cible-wrap').removeClass('qp-cible-drop-after qp-cible-drop-before');
    if (cNum !== srcNum) {
        // Line on the right when moving forward, on the left when moving back
        $(this).addClass(cNum > srcNum ? 'qp-cible-drop-after' : 'qp-cible-drop-before');
        _insertDst = String(cNum);
    } else {
        _insertDst = null;
    }
});

$(document).on('drop', '.qp-cible-wrap', function (e) {
    e.preventDefault();
    $('.qp-cible-wrap').removeClass('qp-cible-drop-after qp-cible-drop-before');
    var src = _draggedCibleNum;
    var dst = _insertDst;
    if (!src || !dst || src === dst) return;
    var minC = Math.min(parseInt(src), parseInt(dst));
    var maxC = Math.max(parseInt(src), parseInt(dst));
    $.get(QP_ROOT + 'ajax.php', {
        action: 'moveCible',
        sessId: $('#departId').val(),
        src:    src,
        dst:    dst
    }, function () {
        for (var c = minC; c <= maxC; c++) {
            getCible($('#Cible-' + c)[0]);
        }
        loadPickingList($('#PickingList'));
        blasonRecap();
    });
});

/* ----------------------------------------------------------
   Unassign all targets from the session
---------------------------------------------------------- */
function clearAllCibles() {
    if (!confirm(Lng_UnassignAllOfSession)) return;
    $.get(QP_ROOT + 'ajax.php', {
        action: 'clearSession',
        sessId: $('#departId').val()
    }, function () {
        $('[id^=Cible-]').each(function () { getCible(this); });
        loadPickingList($('#PickingList'));
        loadUnassignedSection();
        blasonRecap();
    });
}

/* ----------------------------------------------------------
   Clear a target with confirmation
---------------------------------------------------------- */
function removeCibleConfirm(btn) {
    var cNum = ($(btn).closest('[id^=Cible-]').attr('id') || '').replace('Cible-', '');
    if (!confirm(Lng_UnassignAllOfTarget.replace("__TARGET__", cNum))) return;
    removeCible(btn);
}

/* ----------------------------------------------------------
   Archer / assigned display toggles
---------------------------------------------------------- */
function hideSwitch() {
    if ($('#toggleArcher').prop('checked')) {
        $('.nameArcher').show();
    } else {
        $('.nameArcher').hide();
    }
}

function hideAffectedSwitch() {
    // If a search is active, let filterPickingList manage visibility
    if (($('#qpSearch').val() || '').trim()) {
        filterPickingList();
        return;
    }
    if ($('#toggleAffected').prop('checked')) {
        $('#PickingList .affected').show();
    } else {
        $('#PickingList .affected').hide();
    }
}

/* ----------------------------------------------------------
   Picking list search (live filter on name + structure)
---------------------------------------------------------- */
function filterPickingList() {
    var q            = ($('#qpSearch').val() || '').toLowerCase().trim();
    var showAffected = $('#toggleAffected').prop('checked');

    $('#qpSearchClear').toggle(q.length > 0);

    if (!q) {
        // No search: show all then apply the "assigned" filter
        $('#PickingList .qp-picker-item, #tgl-unassigned .qp-picker-item').show();
        $('#PickingList .qp-accordion-item').not('#tgl-unassigned').show();
        if (!showAffected) {
            $('#PickingList .affected').hide();
        }
        // Unassigned section: show again if not empty
        var unassignedCount = $('#tgl-unassigned .qp-picker-item').length;
        if (unassignedCount > 0) $('#tgl-unassigned').show();
        return;
    }

    // Filter each archer by name and structure (session + unassigned sections)
    $('#PickingList .qp-picker-item, #tgl-unassigned .qp-picker-item').each(function () {
		var license   = ($(this).data('pq-license')        || '').toLowerCase();
        var name   = ($(this).data('pq-name')        || '').toLowerCase();
        var struct = ($(this).data('pq-struct-name') || '').toLowerCase();
        var match  = name.indexOf(q) !== -1 || struct.indexOf(q) !== -1 || license.indexOf(q) !== -1;
        var isAffected = $(this).hasClass('affected');
        $(this).toggle(match && (showAffected || !isAffected));
    });

    // Show/hide each session group depending on whether it contains matching archers
    // NB: we check the item's inline style (not :visible which depends on ancestors)
    // #tgl-unassigned is excluded and handled separately below
    $('#PickingList .qp-accordion-item').not('#tgl-unassigned').each(function () {
        var hasMatch = $(this).find('.qp-picker-item').filter(function () {
            return this.style.display !== 'none';
        }).length > 0;
        $(this).toggle(hasMatch);
        if (hasMatch) {
            $(this).find('.qp-accordion-body').removeClass('qp-hidden');
            $(this).addClass('qp-open');
        }
    });

    // Section unassigned
    var hasUnassignedMatch = $('#tgl-unassigned .qp-picker-item').filter(function () {
        return this.style.display !== 'none';
    }).length > 0;
    $('#tgl-unassigned').toggle(hasUnassignedMatch);
    if (hasUnassignedMatch) {
        $('#tgl-unassigned .qp-accordion-body').removeClass('qp-hidden');
        $('#tgl-unassigned').addClass('qp-open');
    }
}

function clearSearch() {
    $('#qpSearch').val('').trigger('input');
}

/* ----------------------------------------------------------
   Target face hover halo
---------------------------------------------------------- */

function pqInitHoverStructure() {
    $(document).on('mouseenter', '.pq-halo-archer', function () {
        var structData = $(this).data('pq-struct');
        $('.pq-halo-archer').each(function () {
            if ($(this).data('pq-struct') === structData) {
                $(this).addClass('pq-archer-hl').removeClass('pq-archer-dim');
            } else {
                $(this).addClass('pq-archer-dim').removeClass('pq-archer-hl');
            }
        });
    });
    $(document).on('mouseleave', '.pq-halo-archer', function () {
        $('.pq-halo-archer').removeClass('pq-archer-hl pq-archer-dim');
    });
}

function pqInitHoverCategory() {
    $(document).on('mouseenter', '.pq-halo-category', function () {
        var cat = $(this).data('pq-category');
        // Libellés des blasons des archers de la catégorie survolée (pour le récapitulatif)
        var aliases = {};
        $('.pq-halo-archer').each(function () {
            if ($(this).data('pq-category') !== cat) return;
            var k = pqBlasonKey(this);
            aliases[k] = true;
        });
        $('.pq-halo-archer').each(function () {
            if ($(this).data('pq-category') === cat) {
                $(this).addClass('pq-archer-hl').removeClass('pq-archer-dim');
            } else {
                $(this).addClass('pq-archer-dim').removeClass('pq-archer-hl');
            }
        });
        // Blasons des cibles : uniquement ceux devant lesquels tire VRAIMENT un archer de la catégorie
        // (même type de blason pour plusieurs catégories => seuls ceux de la catégorie survolée s'allument).
        var hlFaces = [];
        $('.qp-cible-names').each(function () {
            var orders = {}, any = false;
            $(this).find('.pq-halo-archer').each(function () {
                if ($(this).data('pq-category') !== cat) return;
                var o = String($(this).closest('.qp-vague-slot').find('.cibleLetter').val());
                if (o) { orders[o] = true; any = true; }
            });
            if (!any) return;
            $(this).siblings('.qp-cible-card').find('.pq-halo-blason').each(function () {
                var vo = String($(this).data('vagueOrders') || '').split(',');
                for (var i = 0; i < vo.length; i++) { if (orders[vo[i]]) { hlFaces.push(this); break; } }
            });
        });
        $('.pq-halo-blason').not('.qp-accordion-item').each(function () {
            var match;
            if ($(this).closest('.qp-cible-card').length) {
                match = hlFaces.indexOf(this) !== -1;
            } else {
                // récapitulatif : pas de cible, on se base sur le libellé des blasons de la catégorie
                match = !!aliases[pqBlasonKey(this)];
            }
            if (match) {
                $(this).addClass('pq-archer-hl').removeClass('pq-archer-dim');
            } else {
                $(this).addClass('pq-archer-dim').removeClass('pq-archer-hl');
            }
        });
    });
    $(document).on('mouseleave', '.pq-halo-category', function () {
        $('.pq-halo-archer, .pq-halo-blason').removeClass('pq-archer-hl pq-archer-dim');
    });
}

// Clé de comparaison d'un blason : son libellé (alias). Les archers et les blasons de la cible portent
// l'id numérique dans data-pq-blason et le libellé dans data-pq-blason-alias ; les lignes de la liste
// « par blason » portent directement le libellé dans data-pq-blason ; le récapitulatif a data-face.
function pqBlasonKey(el) {
    var k = el.getAttribute('data-pq-blason-alias');
    if (k === null || k === '') k = el.getAttribute('data-face');
    if (k === null || k === '') k = el.getAttribute('data-pq-blason');
    return k;
}
function pqInitHoverBlason() {
    $(document).on('mouseenter', '.pq-halo-blason', function () {
        var blasonAlias = pqBlasonKey(this);
        var distance    = Number($(this).data('pq-distance')) || 0; // 0 = pas de filtre de distance
        $('.pq-halo-archer, .pq-halo-blason').each(function () {
            var aliasMatch = pqBlasonKey(this) === blasonAlias;
            var d = $(this).data('pq-distance');
            var distMatch  = !distance || d === undefined || Number(d) === distance; // récap : pas de distance
            if (aliasMatch && distMatch) {
                $(this).addClass('pq-archer-hl').removeClass('pq-archer-dim');
            } else {
                $(this).addClass('pq-archer-dim').removeClass('pq-archer-hl');
            }
        });
    });
    $(document).on('mouseleave', '.pq-halo-blason', function () {
        $('.pq-halo-archer, .pq-halo-blason').removeClass('pq-archer-hl pq-archer-dim');
    });
}

/* ----------------------------------------------------------
   Physical face highlight when hovering an archer on the target
---------------------------------------------------------- */
function pqInitHoverArcherOnCible() {
    $(document).on('mouseenter', '.qp-cible-names .pq-halo-archer', function () {
        var order = String($(this).closest('.qp-vague-slot').find('.cibleLetter').val());
        if (!order) return;
        var $card = $(this).closest('.qp-cible-names').siblings('.qp-cible-card');
        $card.find('.pq-halo-blason').each(function () {
            var orders = String($(this).data('vagueOrders') || '');
            var match  = orders.split(',').indexOf(order) !== -1;
            $(this).toggleClass('pq-blason-hl',  match);
            $(this).toggleClass('pq-blason-dim', !match && orders !== '');
        });
    });
    $(document).on('mouseleave', '.qp-cible-names .pq-halo-archer', function () {
        var $card = $(this).closest('.qp-cible-names').siblings('.qp-cible-card');
        $card.find('.pq-halo-blason').removeClass('pq-blason-hl pq-blason-dim');
    });
}




/* ----------------------------------------------------------
   Global summary (print in new window)
---------------------------------------------------------- */
function openGlobalRecap() {
    $.get(QP_ROOT + 'ajax.php', {
        action: 'blasonRecapGlobal',
        sessId: $('#departId').val()
    }, function (data) {
        var tourName = document.getElementById('tourNameOnly')
                     ? document.getElementById('tourNameOnly').textContent.trim()
                     : (document.getElementById('printHeader')
                        ? document.getElementById('printHeader').innerText.trim() : '');
        printRecapWindow(tourName, data);
    });
}

/* ----------------------------------------------------------
   Printing
---------------------------------------------------------- */
var PRINT_PER_PAGE = 16; // targets per page

function printTargets() {
    window.print();
}

(function () {
    function injectPrintHeaders() {
        $('.qp-print-page-header').remove();
        var headerHtml = document.getElementById('printHeader')
                       ? document.getElementById('printHeader').innerHTML : '';
        if (!headerHtml) return;

        // Cover page header: injected at the start of #printBlasonRecap, no break before
        var recap = document.getElementById('printBlasonRecap');
        if (recap) {
            $(recap).prepend(
                $('<div class="qp-print-page-header qp-print-page-header--first"></div>').html(headerHtml)
            );
        }

        // Target page headers: one per group of PRINT_PER_PAGE targets, with page break
        var wraps = $('#targetsArea .qp-cible-wrap');
        for (var i = 0; i < wraps.length; i += PRINT_PER_PAGE) {
            $(wraps[i]).before(
                $('<div class="qp-print-page-header"></div>').html(headerHtml)
            );
        }
    }

    window.addEventListener('beforeprint', injectPrintHeaders);
    window.addEventListener('afterprint',  function () {
        $('.qp-print-page-header').remove();
    });
})();

/* ----------------------------------------------------------
   Dragula (drag & drop)
---------------------------------------------------------- */
var drakeInstance = null;

function loadDragula() {
    if (drakeInstance) { drakeInstance.destroy(); }

    drakeInstance = dragula({
        isContainer: function (el) {
            return el.classList.contains('dragula-container');
        },
        accepts: function (el, target) {
            var dragIsWchair = $(el).attr('data-pq-wchair') === '1';
            // A wheelchair archer cannot go to a back-row slot (C/D on a 4-position
            // target): that row shoots in a second wave, behind the front row.
            if (dragIsWchair && $(target).attr('data-wchair-block') === '1') {
                return false;
            }
            // Nobody — wheelchair or not — can go to a back-row slot whose paired
            // front-row slot (same column) already holds a wheelchair archer: he
            // cannot step aside between the two waves.
            if ($(target).attr('data-wchair-paired-block') === '1') {
                return false;
            }
            // Symmetric case: a wheelchair archer cannot go to a front-row slot
            // whose paired back-row slot is already occupied by someone else.
            if (dragIsWchair && $(target).attr('data-wchair-front-block') === '1') {
                return false;
            }
            var srcCls = $(el).find('.blasonType').val();
            if (!srcCls) return true;
            if (!$(target).attr('class') || $(target).attr('class').indexOf('acc-') === -1) return true;
            return target.classList.contains(srcCls);
        },
        removeOnSpill: true
    });

    drakeInstance.on('drop', function (el, target, source) {
        moveArcher(el, source, target);
    });
    drakeInstance.on('remove', function (el, container, source) {
        moveArcher(el, source, null);
    });
}

/* ----------------------------------------------------------
   Target face order: modal logic in lib/blason.js
---------------------------------------------------------- */
function blasonOrderItems(done) {
    // All faces of the tournament, whatever the current session
    $.getJSON(QP_ROOT + 'ajax.php', { action: 'blasonOrder' }, function (data) {
        done((data && data.items) || []);
    });
}

/* ----------------------------------------------------------
   PopEdit — archer editing in a modal iframe
   opener = null in an iframe → PopEdit does not reload
   the main page. window.close() is intercepted.
---------------------------------------------------------- */
$(function () {
    var _peArcherId = 0;
    var _peCibleNum = 0;

    window.openPopEdit = function (archerId, cibleNum) {
        _peArcherId = +archerId;
        _peCibleNum = +cibleNum || 0;
        var url = QP_POPEDIT_URL
                + '?id=' + _peArcherId
                + '&ses=' + QP_SESS_ID
                + '&tar=';
        document.getElementById('qpPeIframe').src = url;
        document.getElementById('qpPeModal').style.display = 'flex';
    };

    window.closePopEditModal = function () {
        document.getElementById('qpPeModal').style.display = 'none';
        document.getElementById('qpPeIframe').src = 'about:blank';
        $('[id^=Cible-]').each(function () { getCible(this); });
        if (_peArcherId === 0) {
            // Archer added: rebuild the whole list (a new group may be needed)
            reloadPickingList();
        } else {
            loadPickingList($('#PickingList'));
            loadUnassignedSection();
        }
        blasonRecap();
    };

    /* Intercept window.close() in the iframe after each load */
    document.getElementById('qpPeIframe').addEventListener('load', function () {
        try {
            var iw = this.contentWindow;
            iw.opener = null;  // prevents PopEdit from reloading the parent page
            iw.close  = function () { window.closePopEditModal(); };
        } catch (e) {}
    });

    /* Close on ESC */
    $(document).on('keydown.qpPeModal', function (e) {
        if (e.key === 'Escape'
                && document.getElementById('qpPeModal').style.display !== 'none') {
            window.closePopEditModal();
        }
    });

    /* Close by clicking on the backdrop */
    document.getElementById('qpPeModal').addEventListener('click', function (e) {
        if (e.target === this) window.closePopEditModal();
    });

    /* Double-click on an archer in the picking list */
    $(document).on('dblclick', '.qp-src-card', function (e) {
        e.stopPropagation();
        var item     = $(this).closest('.qp-picker-item');
        var athId    = item.find('input.archerId').val();
        var cibleNum = parseInt(item.find('input.cibleNum').val()) || 0;
        if (athId) window.openPopEdit(athId, cibleNum);
    });

    /* Double-click on an archer in a target */
    $(document).on('dblclick', '#targetsArea .disptrg', function (e) {
        e.stopPropagation();
        var item     = $(this).closest('.qp-picker-item');
        var athId    = item.find('input.archerId').val();
        var cibleNum = parseInt(item.find('input.cibleNum').val()) || 0;
        if (athId) window.openPopEdit(athId, cibleNum);
    });

    /* Delete an archer — prevent drag on mousedown */
    $(document).on('mousedown', '.qp-del-archer', function (e) {
        e.stopPropagation();
    });

    $(document).on('click', '.qp-del-archer', function (e) {
        e.stopPropagation();
        var item  = $(this).closest('.qp-picker-item');
        var athId = item.find('input.archerId').val();
        var name  = item.data('pq-name') || ('archer #' + athId);
        if (!athId) return;
        if (!confirm(Lng_RemoveArcher.replace('__ARCHER__', name))) return;
        $.get(QP_ROOT + 'ajax.php', { action: 'deleteArcher', athId: athId, sessId: QP_SESS_ID })
            .always(function () {
                $('[id^=Cible-]').each(function () { getCible(this); });
                loadPickingList($('#PickingList'));
                loadUnassignedSection();
                blasonRecap();
            });
    });
});
