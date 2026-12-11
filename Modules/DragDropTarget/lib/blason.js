/* ============================================================
   Target face summary and order, shared by Qualification and Final.
   Each page provides blasonOrderItems(done), which calls
   done([{face, count, coeff}, ...]).
   ============================================================ */

/* Opens the global summary in a new window and prints it */
function printRecapWindow(tourName, data, extraCss) {
    var win = window.open('', '_blank', 'width=900,height=700');
    if (!win) {
        alert('Autorisez les popups pour imprimer.');
        return;
    }
    win.document.write(
        '<!DOCTYPE html><html><head><meta charset="utf-8">'
      + '<title>'+ Lng_GlobalRecap +'</title>'
      + '<style>'
      + 'body { font-family: Arial, sans-serif; font-size: 11pt; margin: 1cm; }'
      + 'h2 { font-size: 1.1em; margin-bottom: .4cm; border-bottom: 2px solid #000; padding-bottom: .2cm; text-align: left; }'
      + 'h2 .subtitle { display: block; text-align: center; font-size: .95em; font-weight: normal; margin-top: .1cm; }'
      + 'table { border-collapse: collapse; width: 100%; font-size: .95em; }'
      + 'th, td { border: 1px solid #999; padding: 4px 10px; text-align: left; vertical-align: middle; }'
      + 'th { background: #eee; font-weight: bold; text-align: center; }'
      + 'td.num { text-align: center; }'
      + 'tr:last-child td { font-weight: bold; background: #f0f0f0; }'
      + 'img { display: block; margin: auto; }'
      + '@media print { @page { margin: 1cm; } }'
      + (extraCss || '')
      + '</style>'
      + '</head><body>'
      + '<h2>' + tourName + '<span class="subtitle">'+ Lng_GlobalRecap +'</span></h2>'
      + data
      + '</body></html>'
    );
    win.document.close();
    win.focus();
    win.onload = function () { win.print(); };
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
            addOrderRow('Blason', 0, 1);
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

