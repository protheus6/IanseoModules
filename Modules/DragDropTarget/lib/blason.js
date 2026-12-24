/* ============================================================
   Target face summary and order, shared by Qualification and Final.
   Each page provides blasonOrderItems(done), which calls
   done([{face, count, coeff, sessions?}, ...], sessionLabels?).
   With session labels (Qualification), one column per session and their
   total are shown before the quantity.
   ============================================================ */

/* Posts fields to a PDF script, which answers in a new tab */
function postToPdf(url, fields) {
    var form = document.createElement('form');
    form.method = 'post';
    form.action = url;
    form.target = '_blank';
    Object.keys(fields).forEach(function (name) {
        var input = document.createElement('input');
        input.type  = 'hidden';
        input.name  = name;
        input.value = fields[name];
        form.appendChild(input);
    });
    document.body.appendChild(form);
    form.submit();
    form.remove();
}

var orderSessions = [];   // session labels of the table as built
var orderDetail   = true; // per-session columns shown (kept while the page stays open)

/* One header per session, then their total, before the quantity column */
function buildOrderHead(sessions) {
    orderSessions = sessions || [];
    $('#orderTable thead .ord-sess').remove();
    var qtyHead = $('#orderTable thead .ord-qty-head');
    if (orderSessions.length) {
        orderSessions.concat([qtyHead.attr('data-total-label')]).forEach(function (label) {
            $('<th class="ord-sess">').text(label).insertBefore(qtyHead);
        });
    }
    $('#orderDetailBtn').toggle(orderSessions.length > 0);
    applyOrderDetail();
}

function toggleOrderDetail() {
    orderDetail = !orderDetail;
    applyOrderDetail();
}

/* Visibility of the per-session columns, and the widths that depend on it.
   Also called after each row is added, as new cells start visible. */
function applyOrderDetail() {
    $('#orderDetailBtn').attr('aria-pressed', orderDetail ? 'true' : 'false');
    $('#orderTable').find('.ord-sess, .ord-sess-qty, .ord-sess-total').toggle(orderDetail);
    var extra = (orderDetail && orderSessions.length) ? orderSessions.length + 1 : 0;
    $('#orderGrandLabel').attr('colspan', 3 + extra);
    $('#orderCard').css('width', 'min(' + (800 + extra * 90) + 'px, 95vw)');
}

/* ============================================================
   Target face order (pure CSS modal)
   ============================================================ */
function openOrder() {
    buildOrderTable(true);
    var modal = document.getElementById('orderModal');
    modal.style.display = 'flex';
}
function closeOrder() {
    document.getElementById('orderModal').style.display = 'none';
}
function refreshFromRecap() { buildOrderTable(true); }

function buildOrderTable(force) {
    var tbody = document.querySelector('#orderTable tbody');
    if (!force && tbody.children.length > 0) { updateGrandTotal(); return; }
    blasonOrderItems(function (items, sessions) {
        tbody.innerHTML = '';
        buildOrderHead(sessions);
        if (!items.length) {
            addOrderRow($('#orderModal [data-default-face]').attr('data-default-face'), 0, 1);
        } else {
            items.forEach(function (it) { addOrderRow(it.face, it.count, it.coeff, it.sessions); });
        }
        updateGrandTotal();
    });
}

function addOrderRow(face, count, coeff, sessions) {
    face  = face  !== undefined ? face  : '';
    count = count !== undefined ? count : 0;
    coeff = coeff !== undefined ? coeff : 1;

    var tbody = document.querySelector('#orderTable tbody');
    var tr = document.createElement('tr');

    function makeInput(type, val, w) {
        var i = document.createElement('input');
        i.type = type; i.value = val;
        if (w) i.style.width = w;
        if (type === 'number') { i.step = '1'; i.min = '0'; }
        return i;
    }

    var inpFace  = makeInput('text',   face,  '100%');
    var inpQty   = makeInput('number', count, '5em');
    var inpCoeff = makeInput('number', coeff, '4em');

    inpFace.addEventListener('input',  function () { updateRowTotal(tr); });
    inpQty.addEventListener('input',   function () { updateRowTotal(tr); });
    inpCoeff.addEventListener('input', function () { updateRowTotal(tr); });

    function td(child) { var c = document.createElement('td'); c.appendChild(child); return c; }
    var tdT = document.createElement('td'); tdT.textContent = '0';
    tdT.className   = 'ord-line';
    inpFace.className  = 'ord-face';
    inpQty.className   = 'ord-qty';
    inpCoeff.className = 'ord-coeff';

    tr.appendChild(td(inpFace));
    if (orderSessions.length) {
        // Read-only breakdown ("—" for a row added by hand)
        orderSessions.concat([null]).forEach(function (label, i) {
            var c = document.createElement('td');
            c.className = 'Center ' + (label === null ? 'Bold ord-sess-total' : 'ord-sess-qty');
            c.textContent = !sessions ? '—'
                : (label === null ? sessions.reduce(function (a, b) { return a + b; }, 0) : sessions[i]);
            tr.appendChild(c);
        });
    }
    tr.appendChild(td(inpQty)); tr.appendChild(td(inpCoeff)); tr.appendChild(tdT);
    tbody.appendChild(tr);
    applyOrderDetail();
    updateRowTotal(tr);
}

function updateRowTotal(tr, doGrand) {
    doGrand = doGrand !== false;
    var qty   = Number(tr.querySelector('.ord-qty').value) || 0;
    var coeff = Number(tr.querySelector('.ord-coeff').value) || 0;
    tr.querySelector('.ord-line').textContent = Math.round(qty * coeff);
    if (doGrand) updateGrandTotal();
}

function updateGrandTotal() {
    var sum = 0;
    document.querySelectorAll('#orderTable tbody tr').forEach(function (tr) {
        sum += Number(tr.querySelector('.ord-line').textContent) || 0;
    });
    document.getElementById('orderGrandTotal').textContent = sum;
}

function applyGlobalCoeff(val) {
    var v = Number(val);
    document.querySelectorAll('#orderTable tbody tr').forEach(function (tr) {
        tr.querySelector('.ord-coeff').value = (isFinite(v) && v >= 0) ? v : 1;
        updateRowTotal(tr, false);
    });
    updateGrandTotal();
}

function isOrderCellShown(cell) { return cell.style.display !== 'none'; }

/* Cells of a row as shown: face, sessions and their total, quantity, coeff, line total */
function orderRowValues(tr) {
    return Array.from(tr.children).filter(isOrderCellShown).map(function (td) {
        var input = td.querySelector('input');
        return input ? input.value : td.textContent;
    });
}

/* PDF of the table as typed: posted to PrnOrder.php, which answers in a new tab */
function printOrder(url) {
    var rows = Array.from(document.querySelectorAll('#orderTable tbody tr')).map(function (tr) {
        return {
            face:  tr.querySelector('.ord-face').value,
            qty:   tr.querySelector('.ord-qty').value,
            coeff: tr.querySelector('.ord-coeff').value,
            sessions: Array.from(tr.querySelectorAll('.ord-sess-qty')).map(function (td) { return td.textContent; })
        };
    });
    postToPdf(url, { rows: JSON.stringify(rows), sessions: JSON.stringify(orderDetail ? orderSessions : []) });
}

async function copyOrder() {
    var rows = Array.from(document.querySelectorAll('#orderTable tbody tr')).map(function (tr) {
        return orderRowValues(tr).join('\t');
    });
    var head = Array.from(document.querySelectorAll('#orderTable thead th')).filter(isOrderCellShown).map(function (th) { return th.textContent; });
    var text = [head.join('\t')]
               .concat(rows)
               .concat([Lng_GrandTotal + new Array(head.length).join('\t') + document.getElementById('orderGrandTotal').textContent])
               .join('\n');
    try {
        await navigator.clipboard.writeText(text);
    } catch (e) {
        var ta = document.createElement('textarea');
        ta.value = text; document.body.appendChild(ta); ta.select();
        document.execCommand('copy'); document.body.removeChild(ta);
    }
    alert(Lng_CopyCart);
}

/* Close the modal by clicking on the backdrop */
document.addEventListener('DOMContentLoaded', function () {
    var modal = document.getElementById('orderModal');
    if (modal) {
        modal.addEventListener('click', function (e) {
            if (e.target === modal) closeOrder();
        });
    }
});

