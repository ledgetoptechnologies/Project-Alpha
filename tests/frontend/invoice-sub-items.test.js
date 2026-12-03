const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const editor = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/document-item-editor.js'), 'utf8');
const logic = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/invoices-create-logic.js'), 'utf8');
const invoiceItems = logic.slice(0, logic.indexOf("['itemsInv',"));

test('invoice totals count sub-items and drop them with their parent', () => {
    const rows = [];
    const value = (row, name) => (row.html.match(new RegExp('name="' + name.replace(/[[\]]/g, '\\$&') + '"[^>]*value="([^"]*)"')) || [])[1];
    const fields = new Map(['discountTypeInv', 'discountValueInv', 'taxPercentInv', 'subtotalValInv', 'discountValInv', 'taxValInv', 'totalValInv']
        .map(id => [id, { value: id === 'discountTypeInv' ? 'none' : '0' }]));
    let recalc = () => {};
    const container = {
        children: rows,
        insertBefore(row, next) { row.parent = this; rows.splice(next ? rows.indexOf(next) : rows.length, 0, row); },
        dispatchEvent() { recalc(); },
    };
    fields.set('itemsInv', container);
    const document = {
        getElementById: id => fields.get(id),
        querySelectorAll: selector => rows.map(row => ({ value: value(row, selector.match(/"([^"]+)"/)[1]) })),
        createElement() {
            const handlers = {};
            return {
                dataset: {}, setAttribute() {}, addEventListener() {},
                set innerHTML(html) { this.html = html; },
                get nextElementSibling() { return rows[rows.indexOf(this) + 1] || null; },
                remove() { rows.splice(rows.indexOf(this), 1); },
                querySelector(selector) {
                    if (selector === '[data-add-sub-item]' && !this.html.includes('data-add-sub-item')) return null;
                    return handlers[selector] || (handlers[selector] = { addEventListener(type, fn) { this.fn = fn; }, focus() {} });
                },
                click(selector) { handlers[selector].fn(); },
            };
        },
    };
    const context = vm.createContext({ document, confirm: () => true, Event: class {}, Object, Array, String, Number, Math, parseFloat });
    context.window = context;
    vm.runInContext(editor + '\n' + invoiceItems + '\nthis.addItemInv = addItemInv; this.recalcInv = recalcInv;', context);
    recalc = context.recalcInv;

    context.addItemInv('2D Map', '', 1, 300);
    context.addItemInv('Standard Photo package', '', 1, 150);
    context.addItemInv('Mileage', '', 32, 1);
    const parent = rows[0];
    context.addItemInv('Additional acres', '', 30, 10, null, 'each', null, parent);
    context.addItemInv('Extra export', '', 1, 25, null, 'each', null, parent);

    assert.deepEqual(rows.map(row => value(row, 'item[]')), ['2D Map', 'Additional acres', 'Extra export', 'Standard Photo package', 'Mileage']);
    assert.equal(value(rows[1], 'item_parent_key[]'), parent.dataset.itemKey);
    assert.equal(fields.get('totalValInv').textContent, '$807.00');

    parent.click('[data-remove-item]');
    assert.equal(rows.length, 2);
    assert.equal(fields.get('totalValInv').textContent, '$182.00');
});
