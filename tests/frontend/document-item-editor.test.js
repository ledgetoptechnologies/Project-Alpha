const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/document-item-editor.js'), 'utf8');

// Just enough DOM for the editor: rows keep their HTML and expose the controls it wires up.
function harness() {
    const listeners = [];
    const container = {
        children: [],
        insertBefore(row, next) {
            row.parent = this;
            this.children.splice(next ? this.children.indexOf(next) : this.children.length, 0, row);
        },
        dispatchEvent(event) { listeners.forEach(fn => fn(event)); },
    };
    const document = {
        createElement() {
            const controls = {};
            return {
                dataset: {},
                setAttribute() {},
                set innerHTML(html) { this.html = html; },
                addEventListener(type, fn) { this['on' + type] = fn; },
                get nextElementSibling() { return this.parent.children[this.parent.children.indexOf(this) + 1] || null; },
                remove() { this.parent.children.splice(this.parent.children.indexOf(this), 1); },
                field(name) { return (this.html.match(new RegExp('name="' + name.replace(/[[\]]/g, '\\$&') + '"[^>]*value="([^"]*)"')) || [])[1]; },
                querySelector(selector) {
                    if (selector === '[data-add-sub-item]' && !this.html.includes('data-add-sub-item')) return null;
                    if (selector === 'output') return controls.output || (controls.output = {});
                    if (selector === '[name="item_qty[]"]') return { value: this.qty ?? this.field('item_qty[]') };
                    if (selector === '[name="item_price[]"]') return { value: this.field('item_price[]') };
                    return controls[selector] || (controls[selector] = { addEventListener(type, fn) { this['on' + type] = fn; }, focus() {} });
                },
                controls,
            };
        },
    };
    const window = { confirm: () => true };
    const context = vm.createContext({ document, window, Event: class { constructor(type) { this.type = type; } }, Object, Array, String, Number });
    vm.runInContext(source, context);
    return { editor: window.DocumentItemEditor, rows: container.children, container, onChange: fn => listeners.push(fn) };
}

test('sub-items sit under their parent, post its key, and are removed with it', () => {
    const { editor, rows, container } = harness();
    let changes = 0;
    container.dispatchEvent = () => { changes++; };
    const parent = editor.addRow(container, { item: '2D Map', price: 250 });
    editor.addRow(container, { item: 'Standard Photo package', price: 150 });
    editor.addRow(container, { item: 'Additional acres', qty: 30, price: 10, parentRow: parent });
    parent.controls['[data-add-sub-item]'].onclick();

    assert.deepEqual(rows.map(row => row.dataset.parentKey || ''), ['', parent.dataset.itemKey, parent.dataset.itemKey, '']);
    assert.equal(rows[1].field('item_parent_key[]'), parent.dataset.itemKey);
    assert.equal(rows[0].field('item_parent_key[]'), '');
    assert.equal(rows[1].controls['[data-add-sub-item]'], undefined, 'sub-items cannot nest');
    assert.equal(new Set(rows.map(row => row.dataset.itemKey)).size, 4);
    assert.equal(changes, 4);

    parent.controls['[data-remove-item]'].onclick();
    assert.equal(rows.length, 1);
    assert.match(rows[0].html, /Standard Photo package/);
});

test('saved items load in order with sub-items under their parents and their values kept', () => {
    const { editor, rows, container } = harness();
    editor.load(container, [
        { id: 7, item: 'Mapping', description: 'First <b>', quantity: '2', unit_price: '3.50', billing_unit: 'hour', item_library_id: '10' },
        { id: 8, parent_item_id: 7, item: 'Extra acres', description: '', quantity: '4', unit_price: '8.75', billing_unit: 'day', item_library_id: '' },
        { id: 9, item: 'Model', description: '', quantity: '1', unit_price: '100', billing_unit: 'each', item_library_id: '11' },
    ]);
    assert.equal(rows.length, 3);
    assert.equal(rows[1].dataset.parentKey, rows[0].dataset.itemKey);
    assert.equal(rows[2].dataset.parentKey, undefined);
    assert.equal(rows[0].field('item_library_id[]'), '10');
    assert.match(rows[0].html, /First &lt;b&gt;<\/textarea>/);
    assert.match(rows[0].html, /<option value="hour" selected>/);
    assert.match(rows[1].html, /<option value="day" selected>/);
    assert.equal(rows[1].field('item_qty[]'), '4');
});

test('a row keeps its own line total current', () => {
    const { editor, rows, container } = harness();
    const row = editor.addRow(container, { item: 'Flight', qty: 2, price: 75 });
    assert.match(row.html, /\$150\.00<\/output>/);
    row.qty = '3';
    row.oninput();
    assert.equal(rows[0].querySelector('output').textContent, '$225.00');
});
