const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/document-new.js'), 'utf8');
const start = source.indexOf('function loadProjectsForClient(');
const fn = source.slice(start, source.indexOf('\n}\n', start) + 2);

function run(response) {
    const options = [];
    const el = {
        projectSection: { style: { display: 'none' } },
        projectError: { hidden: true },
        projectSelect: { options, set innerHTML(_) { options.length = 1; }, appendChild(o) { options.push(o); } },
    };
    const context = vm.createContext({
        document: { getElementById: id => el[id], createElement: () => ({}) },
        fetch: () => response,
        String,
    });
    vm.runInContext(fn, context);
    return context.loadProjectsForClient('5').then(() => el);
}

test('the project picker shows only when the client is on a project', async () => {
    const shown = await run(Promise.resolve({ json: () => [{ id: 1, name: 'Farm map', status: 'not_started' }] }));
    assert.equal(shown.projectSection.style.display, '');
    assert.equal(shown.projectSelect.options[1].textContent, 'Farm map (not started)');
    const hidden = await run(Promise.resolve({ json: () => [] }));
    assert.equal(hidden.projectSection.style.display, 'none');
    assert.equal(hidden.projectError.hidden, true);
});

test('a failed project lookup says so instead of hiding silently', async () => {
    const failed = await run(Promise.reject(new Error('offline')));
    assert.equal(failed.projectSection.style.display, 'none');
    assert.equal(failed.projectError.hidden, false);
});
