/* ============================================================
   Target face summary and order, shared by Qualification and Final.
   Each page provides blasonOrderItems(done), which calls
   done([{face, count, coeff}, ...]).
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
    blasonOrderItems(function (items) {
        tbody.innerHTML = '';
        if (!items.length) {
            addOrderRow($('#orderModal [data-default-face]').attr('data-default-face'), 0, 1);
        } else {
            items.forEach(function (it) { addOrderRow(it.face, it.count, it.coeff); });
        }
        updateGrandTotal();
    });
}

function addOrderRow(face, count, coeff) {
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

    tr.appendChild(td(inpFace)); tr.appendChild(td(inpQty));
    tr.appendChild(td(inpCoeff)); tr.appendChild(tdT);
    tbody.appendChild(tr);
    updateRowTotal(tr);
}

function updateRowTotal(tr, doGrand) {
    doGrand = doGrand !== false;
    var qty   = Number(tr.children[1].querySelector('input').value) || 0;
    var coeff = Number(tr.children[2].querySelector('input').value) || 0;
    tr.children[3].textContent = Math.round(qty * coeff);
    if (doGrand) updateGrandTotal();
}

function updateGrandTotal() {
    var sum = 0;
    document.querySelectorAll('#orderTable tbody tr').forEach(function (tr) {
        sum += Number(tr.children[3].textContent) || 0;
    });
    document.getElementById('orderGrandTotal').textContent = sum;
}

function applyGlobalCoeff(val) {
    var v = Number(val);
    document.querySelectorAll('#orderTable tbody tr').forEach(function (tr) {
        tr.children[2].querySelector('input').value = (isFinite(v) && v >= 0) ? v : 1;
        updateRowTotal(tr, false);
    });
    updateGrandTotal();
}

/* PDF of the table as typed: posted to PrnOrder.php, which answers in a new tab */
function printOrder(url) {
    var rows = Array.from(document.querySelectorAll('#orderTable tbody tr')).map(function (tr) {
        return {
            face:  tr.children[0].querySelector('input').value,
            qty:   tr.children[1].querySelector('input').value,
            coeff: tr.children[2].querySelector('input').value
        };
    });
    postToPdf(url, { rows: JSON.stringify(rows) });
}

async function copyOrder() {
    var rows = Array.from(document.querySelectorAll('#orderTable tbody tr')).map(function (tr) {
        return [
            tr.children[0].querySelector('input').value,
            tr.children[1].querySelector('input').value,
            tr.children[2].querySelector('input').value,
            tr.children[3].textContent
        ].join('\t');
    });
    var text = [Lng_FaceType +'\t'+ Lng_Quantity +'\t'+ Lng_Coeff +'\t'+ Lng_Total]
               .concat(rows)
               .concat([Lng_GrandTotal +'\t\t\t' + document.getElementById('orderGrandTotal').textContent])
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

