// Terms card on the document editors: pick a set, edit the text (which makes it custom),
// flag terms that differ from the default, and save them as the client's or organization's.
(function () {
    function clean(text) { return String(text || '').replace(/\r\n/g, '\n').trim(); }

    function init(root) {
        var select = root.querySelector('[data-terms-select]');
        var text = root.querySelector('[data-terms-text]');
        var badge = root.querySelector('[data-terms-custom]');
        var status = root.querySelector('[data-terms-status]');
        var orgButton = root.querySelector('[data-terms-save="organization"]');
        var data = JSON.parse(root.querySelector('[data-terms-data]').textContent || '{}');
        // Only text the user typed (or a saved document's own text) survives a client or project change.
        var edited = !root.hasAttribute('data-new') && select.value === '' && clean(text.value) !== '';

        function body(id) {
            var set = (data.options || []).filter(function (s) { return String(s.id) === String(id); })[0];
            return set ? set.body : null;
        }
        function refresh() {
            badge.hidden = clean(text.value) === clean(data.global);
            orgButton.hidden = !data.organization_id;
            root.querySelectorAll('[data-terms-save]').forEach(function (b) { b.disabled = !root.dataset.clientId; });
        }
        function render(defaultId, force, defaultText) {
            select.querySelectorAll('option[value]:not([value=""])').forEach(function (o) { o.remove(); });
            (data.options || []).forEach(function (s) {
                var o = document.createElement('option');
                o.value = s.id;
                o.textContent = ({ client: 'Client', organization: 'Organization', global: 'Default' })[s.scope] + ': ' + s.name;
                select.appendChild(o);
            });
            // An edited document keeps its text; otherwise it follows the client's default.
            if (force || !edited) {
                if (defaultId != null) { select.value = String(defaultId); text.value = body(defaultId); }
                else { select.value = ''; text.value = defaultText || ''; }
                edited = false;
            }
            refresh();
        }

        select.addEventListener('change', function () {
            var b = body(select.value);
            if (b !== null) text.value = b;
            edited = false;
            refresh();
        });
        text.addEventListener('input', function () {
            edited = true;
            if (select.value && clean(body(select.value)) !== clean(text.value)) select.value = '';
            refresh();
        });
        root.querySelectorAll('[data-terms-save]').forEach(function (button) {
            button.addEventListener('click', function () {
                var form = new FormData();
                form.append('csrf', root.dataset.csrf);
                form.append('scope', button.dataset.termsSave);
                form.append('client_id', root.dataset.clientId);
                form.append('body', text.value);
                status.textContent = 'Saving…';
                fetch('/?page=document/terms-save', { method: 'POST', body: form, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        if (res.error) throw new Error(res.error);
                        status.textContent = 'Saved.';
                        return load(root.dataset.clientId, res.id);
                    })
                    .catch(function (e) { status.textContent = e.message || 'Could not save.'; });
            });
        });

        function load(clientId, selectId) {
            root.dataset.clientId = clientId || '';
            var projectSelect = (root.closest('form') || document).querySelector('select[name="project_id"]');
            return fetch('/?page=document/terms-options&kind=' + encodeURIComponent(root.dataset.kind) + '&client_id=' + encodeURIComponent(clientId || '') + '&project_id=' + encodeURIComponent(projectSelect ? projectSelect.value : ''), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    data = res;
                    render(selectId || res.default_id, !!selectId, res.default_text);
                });
        }
        root._termsPicker = {
            setClient: function (id) { if (String(id || '') !== root.dataset.clientId) load(id); },
            setProject: function () { if (root.dataset.clientId) load(root.dataset.clientId); }
        };
        refresh();
    }

    window.TermsPicker = {
        setClient: function (id) {
            document.querySelectorAll('[data-terms-picker]').forEach(function (root) { if (root._termsPicker) root._termsPicker.setClient(id); });
        }
    };
    function start() { document.querySelectorAll('[data-terms-picker]').forEach(init); }
    document.addEventListener('change', function (event) {
        if (!event.target.matches) return;
        if (event.target.matches('[data-document-client-id]')) window.TermsPicker.setClient(event.target.value);
        // Only the New page has no saved terms yet; a picked project can bring its old Job Terms.
        if (event.target.matches('select[name="project_id"]')) document.querySelectorAll('[data-terms-picker][data-new]').forEach(function (root) { root._termsPicker.setProject(); });
    });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
