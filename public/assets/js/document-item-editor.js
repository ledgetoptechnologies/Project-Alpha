// One line-item editor for quotes, contracts and invoices: items with one level of priced sub-items.
// Rows post item[], item_desc[], item_qty[], item_price[], item_billing_unit[], item_library_id[],
// item_key[] and item_parent_key[]; a sub-item's parent key names the item above it.
(function () {
    var counter = 0;
    var UNITS = { each: 'Each', hour: 'Hours', day: 'Days', mile: 'Miles', project: 'Project' };

    function esc(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function money(n) { return '$' + (Number(n) || 0).toFixed(2); }

    function changed(container) {
        container.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function childrenOf(container, row) {
        return Array.from(container.children).filter(function (el) { return el.dataset.parentKey === row.dataset.itemKey; });
    }

    function updateTotal(row) {
        var qty = parseFloat((row.querySelector('[name="item_qty[]"]') || {}).value) || 0;
        var price = parseFloat((row.querySelector('[name="item_price[]"]') || {}).value) || 0;
        var out = row.querySelector('output');
        if (out) out.textContent = money(qty * price);
    }

    /**
     * Add a row to container and return it. opts: item, desc, qty, price, unit, libraryId,
     * parentRow (makes it a sub-item), extraHtml (hidden inputs such as time entries),
     * allowNegativeQty, label ('Invoice' etc. for screen readers).
     */
    function addRow(container, opts) {
        opts = opts || {};
        var parentRow = opts.parentRow || null;
        var n = counter++;
        var key = 'docItem_' + n;
        var unit = UNITS[opts.unit] ? opts.unit : 'each';
        var qty = opts.qty == null ? 1 : opts.qty;
        var price = opts.price == null ? 0 : opts.price;
        var noun = parentRow ? 'sub-item' : 'item';
        var row = document.createElement('div');
        row.className = 'invoice-item-editor__row';
        row.dataset.itemKey = key;
        if (parentRow) row.dataset.parentKey = parentRow.dataset.itemKey;
        row.setAttribute('role', 'group');
        row.setAttribute('aria-label', (opts.label ? opts.label + ' ' : '') + noun);
        row.innerHTML = (opts.extraHtml || '') +
            '<input type="hidden" name="item_key[]" value="' + key + '">' +
            '<input type="hidden" name="item_parent_key[]" value="' + (row.dataset.parentKey || '') + '">' +
            '<div class="invoice-item-editor__field invoice-item-editor__name">' +
              '<label for="' + key + '">' + (parentRow ? 'Sub-item' : 'Item') + '</label>' +
              '<input id="' + key + '" required name="item[]" placeholder="' + (parentRow ? 'e.g. Additional acres' : 'e.g. 2D Map') + '" value="' + esc(opts.item) + '"' +
                ' data-item-autocomplete data-description-field="' + key + '_desc" data-price-field="' + key + '_price" data-item-library-id="' + esc(opts.libraryId) + '">' +
              '<input type="hidden" name="item_library_id[]" value="' + esc(opts.libraryId) + '">' +
            '</div>' +
            '<label class="invoice-item-editor__field"><span>Quantity</span>' +
              '<input required type="number" step="0.01"' + (opts.allowNegativeQty ? '' : ' min="0"') + ' name="item_qty[]" class="qty-input" value="' + esc(qty) + '"></label>' +
            '<label class="invoice-item-editor__field"><span>Unit price</span>' +
              '<input id="' + key + '_price" required type="number" step="0.01" min="0" name="item_price[]" value="' + esc(price) + '"></label>' +
            '<label class="invoice-item-editor__field"><span>Billing unit</span><select name="item_billing_unit[]">' +
              Object.keys(UNITS).map(function (u) { return '<option value="' + u + '"' + (u === unit ? ' selected' : '') + '>' + UNITS[u] + '</option>'; }).join('') +
            '</select></label>' +
            '<div class="invoice-item-editor__field invoice-item-editor__total"><span>Line total</span><output aria-label="Line total">' + money(Number(qty) * Number(price)) + '</output></div>' +
            '<label class="invoice-item-editor__field invoice-item-editor__description"><span>Description <span class="invoice-item-editor__optional">(optional)</span></span>' +
              '<textarea id="' + key + '_desc" rows="2" name="item_desc[]">' + esc(opts.desc) + '</textarea></label>' +
            '<div class="invoice-item-editor__actions">' +
              (parentRow ? '' : '<button type="button" data-add-sub-item class="btn btn-sm">+ Add sub-item</button>') +
              '<button type="button" data-remove-item class="btn btn-sm invoice-item-editor__remove" aria-label="Remove ' + noun + '">Remove</button>' +
            '</div>';

        // A new sub-item goes after its parent's last sub-item.
        var next = null;
        if (parentRow) {
            next = parentRow.nextElementSibling;
            while (next && next.dataset.parentKey === parentRow.dataset.itemKey) next = next.nextElementSibling;
        }
        container.insertBefore(row, next);

        var addSub = row.querySelector('[data-add-sub-item]');
        if (addSub) addSub.addEventListener('click', function () {
            addRow(container, { parentRow: row, label: opts.label }).querySelector('[name="item[]"]').focus();
        });
        row.querySelector('[data-remove-item]').addEventListener('click', function () {
            var kids = childrenOf(container, row);
            if (kids.length && !window.confirm('Remove this item and its sub-items?')) return;
            kids.forEach(function (kid) { kid.remove(); });
            row.remove();
            changed(container);
        });
        row.addEventListener('input', function () { updateTotal(row); });

        if (window.ItemAutocomplete) {
            var input = row.querySelector('[name="item[]"]');
            input._itemAutocomplete = new ItemAutocomplete(input, {
                descriptionField: row.querySelector('textarea'),
                priceField: row.querySelector('[name="item_price[]"]')
            });
        }
        changed(container);
        return row;
    }

    /** Render saved items (with id and parent_item_id) in order, keeping sub-items under their parent. */
    function load(container, items, opts) {
        var rowsById = {};
        (items || []).forEach(function (item) {
            var parentRow = item.parent_item_id ? rowsById[String(item.parent_item_id)] : null;
            var row = addRow(container, Object.assign({}, opts, {
                item: item.item, desc: item.description, qty: Number(item.quantity), price: Number(item.unit_price),
                unit: item.billing_unit, libraryId: item.item_library_id || '', parentRow: parentRow || null
            }));
            if (!parentRow && item.id != null) rowsById[String(item.id)] = row;
        });
    }

    window.DocumentItemEditor = { addRow: addRow, load: load };
})();
