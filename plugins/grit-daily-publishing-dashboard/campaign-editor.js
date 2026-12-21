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
        let index;
        function close() {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
        }
        function choose(option) {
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
    dialog.querySelector('[data-close-fix]').onclick = () => dialog.close();
    let pending;
    dialog.onclose = () => { pending?.abort(); body.replaceChildren(); };
    panel.addEventListener('click', async e => {
        const link = e.target.closest('[data-fix]');
        if (!link || e.ctrlKey || e.metaKey) return;
        e.preventDefault();
        if (panel.querySelector('[data-issues]').disabled) return;
        body.textContent = 'Loading row…';
        dialog.showModal();
        pending = new AbortController();
        try {
            const response = await fetch(window.ajaxurl, {method: 'POST', signal: pending.signal,
                body: new URLSearchParams({action: 'grit_campaign_editor', nonce: panel.dataset.nonce,
                    sheet: panel.dataset.gritSheet, row: link.closest('tr').dataset.row})});
            const result = await response.json();
            if (!result.success) {
                body.textContent = result.data || 'Reload the campaign and try again.';
                return;
            }
            body.innerHTML = result.data;
            enhance(body);
        } catch (error) {
            if (error.name !== 'AbortError') body.textContent = 'Unable to load the editor. Reload and try again.';
        }
    });
})();
