(() => {
    let serial = 0;
    function searchable(select) {
        const input = document.createElement('input');
        const list = document.createElement('div');
        list.id = 'grit-picks-' + ++serial;
        list.className = 'grit-picks';
        list.role = 'listbox';
        list.hidden = true;
        input.type = 'search';
        input.autocomplete = 'off';
        input.role = 'combobox';
        input.setAttribute('aria-controls', list.id);
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-autocomplete', 'list');
        input.placeholder = 'Search ' + select.previousElementSibling.textContent.toLowerCase();
        const choices = [...select.options].filter(o => !o.disabled);
        select.hidden = true;
        select.after(input);
        select.closest('label').after(list);
        const replacement = select.closest('.grit-field').querySelector('.grit-replace');
        function resetReplacement(option) {
            if (!replacement) return;
            replacement.hidden = !option?.value;
            replacement.querySelector('input').checked = false;
            replacement.querySelector('strong').textContent = option?.text || '';
        }
        let index;
        function close() {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
        }
        function choose(option) {
            resetReplacement(option);
            select.value = option.value;
            input.value = option.text;
            input.setCustomValidity('');
            close();
        }
        function show(query) {
            index = -1;
            list.replaceChildren();
            input.removeAttribute('aria-activedescendant');
            for (const option of choices) {
                if (!(option.text + ' ' + (option.dataset.aliases || '')).toLowerCase().includes(query)) continue;
                const item = document.createElement('div');
                item.role = 'option';
                item.id = list.id + '-' + option.index;
                item.textContent = option.text;
                item.onmousedown = e => e.preventDefault();
                item.onclick = () => choose(option);
                list.append(item);
                if (list.childElementCount === 60) {
                    list.append('Showing 60 results. Type to narrow the list.');
                    break;
                }
            }
            if (!list.childElementCount) list.textContent = 'No matches. Clear your search to see defaults.';
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        }
        const current = select.selectedOptions[0];
        if (current.disabled) input.setCustomValidity(current.text);
        else choose(current);
        input.onfocus = () => { input.select(); show(''); };
        input.onclick = () => { if (list.hidden) { input.select(); show(''); } };
        input.onblur = close;
        input.oninput = () => {
            resetReplacement();
            input.setCustomValidity('Select a result or choose the default.');
            show(input.value.trim().toLowerCase());
        };
        input.onkeydown = e => {
            if (e.key === 'Escape' && !list.hidden) {
                e.preventDefault();
                e.stopPropagation();
                close();
            } else if (['ArrowDown', 'ArrowUp'].includes(e.key)) {
                e.preventDefault();
                if (list.hidden) show('');
                const items = list.children;
                if (!items.length) return;
                items[index]?.removeAttribute('aria-selected');
                index = Math.max(0, Math.min(items.length - 1, index + (e.key === 'ArrowDown' ? 1 : -1)));
                items[index].setAttribute('aria-selected', 'true');
                input.setAttribute('aria-activedescendant', items[index].id);
                items[index].scrollIntoView({block: 'nearest'});
            } else if (e.key === 'Enter' && !list.hidden) {
                e.preventDefault();
                list.children[Math.max(index, 0)]?.click();
            }
        };
    }

    function enhance(editor) {
        const filter = editor?.querySelector('[data-outlet-filter]');
        if (!filter) return;
        const outlets = editor.querySelectorAll('.grit-campaign-outlet');
        for (const outlet of outlets) {
            const box = outlet.querySelector('input[type=checkbox]');
            function sync() {
                if (box.checked) outlet.querySelectorAll('select:not([hidden])').forEach(searchable);
                outlet.querySelectorAll('select, input[type=search]').forEach(el => el.disabled = !box.checked);
                if (!box.checked) outlet.querySelectorAll('.grit-replace input').forEach(el => el.checked = false);
                outlet.hidden = !box.checked && !box.parentElement.textContent.toLowerCase().includes(filter.value.trim().toLowerCase());
            }
            box.onchange = sync;
            filter.addEventListener('input', sync);
            sync();
        }
        filter.onkeydown = e => { if (e.key === 'Enter') e.preventDefault(); };
    }
    enhance(document.querySelector('[data-campaign-editor]'));
    const panel = document.querySelector('[data-grit-sheet]');
    const dialog = document.querySelector('.grit-fix-dialog');
    if (!panel || !dialog) return;
    const body = dialog.querySelector('[data-fix-body]');
    const close = dialog.querySelector('[data-close-fix]');
    const guide = panel.querySelector('[data-guide-fixes]');
    const progress = dialog.querySelector('[data-fix-progress]');
    const error = dialog.querySelector('[data-fix-error]');
    const skipped = new Set();
    let pending;
    let saving = false;

    function problems() {
        return [...panel.querySelectorAll('tr:is([data-kind=review],[data-kind=blocked],[data-kind=failed])')]
            .filter(row => row.querySelector('[data-fix]'));
    }
    function countIssues() {
        const count = problems().length;
        guide.hidden = !count;
        guide.textContent = 'Resolve issues (' + count + ')';
    }
    panel.addEventListener('grit:recount', countIssues);
    countIssues();
    close.onclick = () => dialog.close();
    dialog.oncancel = e => { if (saving) e.preventDefault(); };
    dialog.onclose = () => {
        pending?.abort();
        body.replaceChildren();
        progress.textContent = '';
        panel.removeAttribute('data-guiding');
    };
    function advance() {
        const rows = problems();
        const next = rows.find(row => !skipped.has(row.dataset.row));
        progress.textContent = rows.length + ' editable ' + (rows.length === 1 ? 'issue' : 'issues') + ' remaining';
        if (next) return openRow(next.dataset.row, true);
        const remaining = Number(panel.querySelector('[data-problems]').textContent);
        progress.textContent = 'Review complete';
        body.textContent = remaining ? 'Some rows still need attention. Check the campaign table for details.' :
            'All spreadsheet checks passed. Nothing was submitted.';
        if (rows.length) {
            const again = document.createElement('button');
            again.className = 'button button-primary';
            again.textContent = 'Review skipped rows (' + rows.length + ')';
            again.onclick = start;
            body.append(document.createElement('p'), again);
        }
        dialog.scrollTop = 0;
        close.focus();
    }
    function start() {
        skipped.clear();
        panel.setAttribute('data-guiding', '');
        advance();
    }
    guide.onclick = start;
    panel.addEventListener('click', e => {
        const link = e.target.closest('[data-fix]');
        if (!link || e.ctrlKey || e.metaKey) return;
        e.preventDefault();
        if (!panel.querySelector('[data-issues]').disabled) openRow(link.closest('tr').dataset.row, false);
    });
    async function openRow(number, guided) {
        error.hidden = true;
        body.textContent = 'Loading row…';
        if (!dialog.open) dialog.showModal();
        dialog.scrollTop = 0;
        pending = new AbortController();
        try {
            const response = await fetch(window.ajaxurl, {method: 'POST', signal: pending.signal,
                body: new URLSearchParams({action: 'grit_campaign_editor', nonce: panel.dataset.nonce,
                    sheet: panel.dataset.gritSheet, row: number})});
            const result = await response.json();
            if (!result.success) {
                body.textContent = result.data || 'Reload the campaign and try again.';
                return;
            }
            body.innerHTML = result.data;
            enhance(body);
            const form = body.querySelector('form');
            if (!guided || !form) return;
            const save = form.querySelector('[type=submit]');
            save.value = 'Save and next →';
            const skip = document.createElement('button');
            skip.type = 'button';
            skip.className = 'button';
            skip.textContent = 'Skip for now';
            skip.onclick = () => {
                skipped.add(number);
                error.hidden = true;
                advance();
            };
            save.parentElement.classList.add('grit-guide-actions');
            save.after(skip);
            form.onsubmit = async event => {
                event.preventDefault();
                if (saving) return;
                const data = new FormData(form);
                saving = close.disabled = true;
                form.inert = true;
                save.value = 'Saving…';
                error.hidden = true;
                try {
                    const response = await fetch(window.ajaxurl, {method: 'POST', body: data});
                    const result = await response.json();
                    if (!result.success) throw new Error(result.data || 'Reload the campaign to verify this row.');
                    const updated = document.createElement('tbody');
                    updated.innerHTML = result.data.rows;
                    for (const row of [...updated.rows]) {
                        const old = panel.querySelector('#' + row.id);
                        const box = row.querySelector('input:enabled');
                        if (box && old.querySelector('input:checked')) box.checked = true;
                        old.replaceWith(row);
                    }
                    panel.dispatchEvent(new Event('grit:rows-updated'));
                    advance();
                } catch (reason) {
                    error.textContent = reason.message || 'Unable to confirm the save. Reload the campaign.';
                    error.hidden = false;
                    dialog.scrollTop = 0;
                } finally {
                    saving = close.disabled = false;
                    form.inert = false;
                    save.value = 'Save and next →';
                }
            };
        } catch (reason) {
            if (reason.name !== 'AbortError') body.textContent = 'Unable to load the editor. Reload and try again.';
        }
    }
})();
