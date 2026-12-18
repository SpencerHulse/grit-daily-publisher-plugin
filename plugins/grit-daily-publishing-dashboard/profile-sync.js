(() => {
    const find = document.querySelector('#grit-profile-find');
    if (!find) return;
    const form = document.querySelector('#grit-profile-sync');
    const status = document.querySelector('#grit-sync-status');
    const fields = form.querySelector('fieldset');
    const all = form.querySelector('[data-all]');
    const rows = [...form.querySelectorAll('.grit-author-row')];
    const email = find.elements.email;
    let matchedEmail = '';

    email.addEventListener('input', () => {
        matchedEmail = '';
        form.reset();
        form.hidden = true;
        fields.disabled = true;
        status.textContent = '';
    });
    all.addEventListener('change', () => {
        for (const row of rows) {
            const box = row.querySelector('input');
            if (!box.disabled) box.checked = all.checked;
        }
    });
    form.addEventListener('change', () => {
        const boxes = rows.map(row => row.querySelector('input')).filter(box => !box.disabled);
        all.checked = boxes.length > 0 && boxes.every(box => box.checked);
        all.indeterminate = !all.checked && boxes.some(box => box.checked);
    });

    async function run(save) {
        const targets = save ? rows.filter(row => row.querySelector('input:checked:not(:disabled)')) : rows;
        if (save && (!matchedEmail || matchedEmail !== email.value.trim() || !targets.length)) {
            status.textContent = 'Find accounts and select at least one match.';
            return;
        }
        const data = new FormData(find);
        data.set('action', 'grit_profile_sync');
        if (save) {
            const changes = new FormData(form);
            const photo = changes.get('headshot[0]');
            if (photo.size > 5 * 1024 * 1024 || (!photo.size && !changes.get('bio').trim())) {
                status.textContent = 'Enter a bio or select a headshot up to 5 MB.';
                return;
            }
            data.set('operation', 'save');
            data.set('bio', changes.get('bio'));
            if (photo.size) data.set('headshot[0]', photo);
        } else {
            matchedEmail = email.value.trim();
            for (const row of rows) {
                const box = row.querySelector('input');
                box.disabled = true;
                box.checked = false;
                delete box.dataset.id;
                row.querySelector('span').textContent = 'Waiting';
            }
        }
        form.hidden = false;
        fields.disabled = email.disabled = find.querySelector('button').disabled = true;
        let completed = 0;
        let errors = 0;
        for (const [index, row] of targets.entries()) {
            const box = row.querySelector('input');
            const label = row.querySelector('span');
            status.textContent = (save ? 'Updating ' : 'Checking ') + (index + 1) + ' of ' + targets.length + '…';
            label.textContent = 'Working…';
            data.set('outlet', box.value);
            if (save) data.set('profile', box.dataset.id);
            try {
                const response = await fetch(window.ajaxurl, {method: 'POST', body: data});
                const result = await response.json();
                if (!result.success) throw new Error(typeof result.data === 'string' ? result.data : 'Reload and try again.');
                if (save) {
                    label.textContent = 'Updated';
                    box.checked = false;
                    box.disabled = true;
                } else if (result.data.matched && result.data.id) {
                    box.dataset.id = result.data.id;
                    box.disabled = false;
                    label.textContent = result.data.name + ' @' + result.data.login;
                } else {
                    label.textContent = 'No editable match';
                    continue;
                }
                completed++;
            } catch (error) {
                label.textContent = error.message || 'Request failed';
                errors++;
            }
        }
        fields.disabled = email.disabled = find.querySelector('button').disabled = false;
        form.dispatchEvent(new Event('change'));
        status.textContent = completed + (save ? ' updated' : ' matched') + ' out of ' + targets.length +
            (errors ? ' · ' + errors + ' failed. See outlet details.' : '.');
    }
    find.addEventListener('submit', event => { event.preventDefault(); run(false); });
    form.addEventListener('submit', event => { event.preventDefault(); run(true); });
})();
