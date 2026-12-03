const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/terms-picker.js'), 'utf8');

function listeners() {
    const map = {};
    return { map, addEventListener(type, fn) { (map[type] = map[type] || []).push(fn); }, fire(type, event) { (map[type] || []).forEach(fn => fn(event || {})); } };
}

// A New-page picker; each terms-options request answers with the next response.
function picker(responses) {
    const options = [];
    const select = Object.assign(listeners(), {
        value: '',
        appendChild(o) { options.push(o); },
        querySelectorAll() { return options.splice(0).map(o => ({ remove() {} })); },
    });
    const text = Object.assign(listeners(), { value: '' });
    const projectSelect = { value: '' };
    const nodes = {
        '[data-terms-select]': select, '[data-terms-text]': text, '[data-terms-custom]': {}, '[data-terms-status]': {},
        '[data-terms-save="organization"]': {}, '[data-terms-data]': { textContent: '{"options":[],"global":"Global terms"}' },
    };
    const root = {
        dataset: { kind: 'regular', clientId: '' },
        hasAttribute: name => name === 'data-new',
        querySelector: s => nodes[s],
        querySelectorAll: () => [],
        closest: () => ({ querySelector: () => projectSelect }),
    };
    const doc = Object.assign(listeners(), { readyState: 'complete', querySelectorAll: () => [root], createElement: () => ({}) });
    const requests = [];
    const context = vm.createContext({
        document: doc, window: {}, JSON, String, FormData: class {},
        fetch(url) { requests.push(url); const res = responses.shift(); return Promise.resolve({ json: () => res }); },
    });
    vm.runInContext(source, context);
    const settle = () => new Promise(resolve => setImmediate(resolve));
    return {
        text, projectSelect, requests,
        async change(matches, value) {
            doc.fire('change', { target: { value, matches: s => s === matches } });
            await settle();
        },
    };
}

const reply = defaultText => ({ options: [], default_id: null, default_text: defaultText, global: 'Global terms', organization_id: null });

test('switching project or client replaces terms the picker applied itself', async () => {
    const p = picker([reply('Project A job terms'), reply('Global terms'), reply('Client B terms')]);
    p.projectSelect.value = '11';
    await p.change('[data-document-client-id]', '5');
    assert.equal(p.text.value, 'Project A job terms');
    p.projectSelect.value = '12';
    await p.change('select[name="project_id"]', '12');
    assert.equal(p.text.value, 'Global terms', 'project B does not keep project A terms');
    assert.match(p.requests[1], /project_id=12/);
    await p.change('[data-document-client-id]', '6');
    assert.equal(p.text.value, 'Client B terms');
});

test('terms the user typed survive a client or project change', async () => {
    const p = picker([reply('Project A job terms'), reply('Client B terms')]);
    await p.change('[data-document-client-id]', '5');
    p.text.value = 'Typed by hand';
    p.text.fire('input');
    await p.change('[data-document-client-id]', '6');
    assert.equal(p.text.value, 'Typed by hand');
});
