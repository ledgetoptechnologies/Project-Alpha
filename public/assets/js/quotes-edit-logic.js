DocumentItemEditor.load(document.getElementById('items'), getItemData(), { label: 'Quote' });

function money(n) {
    return '$' + (Number(n) || 0).toFixed(2)
}

function getItemData() {
    const element = document.getElementById("quote-items-data");
    if (!element) {
        return [];
    }

    try {
        return JSON.parse(element.textContent);
    } catch (e) {
        console.log(e);
        return [];
    }
}

function addItem() {
    DocumentItemEditor.addRow(document.getElementById('items'), { label: 'Quote' });
}

function recalc() {
    var qtys = Array.from(document.querySelectorAll('[name=\"item_qty[]\"]')).map(e => parseFloat(e.value) || 0);
    var prices = Array.from(document.querySelectorAll('[name=\"item_price[]\"]')).map(e => parseFloat(e.value) || 0);
    var subtotal = 0;
    for (var i = 0; i < qtys.length; i++) {
        subtotal += qtys[i] * prices[i];
    }
    const recurringAmount = document.getElementById('pricePerInvoiceEditQ');
    if (recurringAmount) subtotal = Number(recurringAmount.value) || 0;
    var dtype = document.getElementById('discountType').value;
    var dval = parseFloat(document.getElementById('discountValue').value) || 0;
    var taxp = parseFloat(document.getElementById('taxPercent').value) || 0;
    var discount = 0;
    if (dtype === 'percent') {
        discount = Math.max(0, Math.min(100, dval)) * subtotal / 100;
    } else if (dtype === 'fixed') {
        discount = Math.max(0, dval);
    }
    var taxable = Math.max(0, subtotal - discount);
    var tax = Math.max(0, taxp) * taxable / 100;
    var total = Math.max(0, taxable + tax);
    document.getElementById('subtotalVal').textContent = money(subtotal);
    document.getElementById('discountVal').textContent = money(discount);
    document.getElementById('taxVal').textContent = money(tax);
    document.getElementById('totalVal').textContent = money(total);
}

['items', 'discountType', 'discountValue', 'taxPercent'].forEach(id => document.getElementById(id).addEventListener('input', recalc));

document.getElementById("addItemBtn")?.addEventListener("click", addItem);

document.getElementById('pricePerInvoiceEditQ')?.addEventListener('input', recalc);

if (document.getElementById('pricePerInvoiceEditQ')) {
  document.querySelectorAll('#items input, #items select, #items textarea, #items button').forEach(input => { input.disabled = true; });
}

recalc();
