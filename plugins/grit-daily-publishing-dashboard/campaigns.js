(() => {
    document.querySelector('[data-sheet-guide]')?.addEventListener('click', () => {
        document.getElementById('grit-sheet-guide').showModal();
    });
    const panel = document.querySelector('[data-grit-sheet]');
    if (!panel) return;
    const check = document.querySelector('[data-check-names]');
    if (check) {
        const groups = JSON.parse(check.dataset.checkNames);
        const key = 'grit-checked-' + check.dataset.sheet;
        const message = check.querySelector('[role=status]');
        const previous = sessionStorage.getItem(key);
        if (previous) {
            sessionStorage.removeItem(key);
            message.textContent = 'Some directory checks failed. Reload to retry or import those rows for manual review.';
            for (const reason of JSON.parse(previous)) {
                const item = document.createElement('li');
                item.textContent = reason;
                check.querySelector('ul').append(item);
            }
        } else {
            panel.hidden = true;
            (async () => {
                const failures = [];
                for (const [index, group] of groups.entries()) {
                    message.textContent = 'Checking authors and categories · outlet ' + (index + 1) + ' of ' + groups.length + '…';
                    try {
                        const response = await fetch(window.ajaxurl, {method: 'POST', body: new URLSearchParams({
                            action: 'grit_sheet_names', sheet: check.dataset.sheet, nonce: check.dataset.nonce, group,
                        })});
                        const data = await response.json();
                        if (!data.success) failures.push(typeof data.data === 'string' ? data.data : 'Unable to refresh choices.');
                    } catch {
                        failures.push('Unable to reach the outlet.');
                    }
                }
                if (failures.length) sessionStorage.setItem(key, JSON.stringify(failures));
                location.reload();
            })();
            return;
        }
    }
    const all = panel.querySelector('[data-all]');
    const boxes = [...panel.querySelectorAll('tbody input')];
    const review = panel.querySelector('[data-review]');
    const queue = panel.querySelector('[data-queue]');
    const stop = panel.querySelector('[data-stop]');
    const status = panel.querySelector('[role=status]');
    let slots = Number(panel.dataset.slots);
    let stopped = false;
    const selected = () => boxes.filter(box => box.checked && !box.disabled);
    function update() {
        const rows = selected();
        status.textContent = rows.length + ' selected';
        review.disabled = !rows.length || !slots;
        queue.disabled = !rows.length || rows.some(box => box.dataset.ready !== '1');
        review.textContent = 'Import for review (' + Math.min(rows.length, slots) + ')';
        all.checked = rows.length > 0 && boxes.every(box => box.disabled || box.dataset.ready !== '1' || box.checked);
    }
    all.onchange = () => {
        for (const box of boxes) if (!box.disabled) box.checked = all.checked && box.dataset.ready === '1';
    };
    const issues = panel.querySelector('[data-issues]');
    issues.addEventListener('change', () => {
        all.disabled = issues.checked;
        for (const row of panel.querySelectorAll('tr[data-kind]')) {
            row.hidden = issues.checked && ['ready', 'existing', 'live'].includes(row.dataset.kind);
            if (row.hidden && row.querySelector('input')) row.querySelector('input').checked = false;
        }
    });
    // Keep the issues-only workflow on the next unresolved row after a save.
    const filterKey = 'grit-issues-' + panel.dataset.gritSheet;
    document.querySelector('.grit-fix-dialog')?.addEventListener('submit', () => {
        if (issues.checked) {
            try { sessionStorage.setItem(filterKey, '1'); } catch { /* Storage is optional. */ }
        }
    });
    let restoreFilter = false;
    try {
        restoreFilter = sessionStorage.getItem(filterKey);
        sessionStorage.removeItem(filterKey);
    } catch { /* Storage is optional. */ }
    if (restoreFilter) {
        issues.checked = true;
        issues.dispatchEvent(new Event('change'));
        const rows = [...panel.querySelectorAll('tr[data-row]:not([hidden])')];
        const number = Number(location.hash.split('-').pop());
        const next = rows.find(row => Number(row.dataset.row) >= number) || rows[0];
        if (next) requestAnimationFrame(() => next.scrollIntoView({block: 'center'}));
        else {
            issues.checked = false;
            issues.dispatchEvent(new Event('change'));
        }
    }
    panel.addEventListener('change', update);
    stop.onclick = () => { stopped = true; };
    panel.querySelector('[data-reload]').onclick = () => location.reload();
    let working = false;
    panel.addEventListener('click', async event => {
        const button = event.target.closest('[data-operation], [data-run]');
        if (!button || working) return;
        const action = button.dataset.operation || button.dataset.run;
        const targets = button.dataset.run ? [...panel.querySelectorAll('[data-operation="' + action + '"]')] : [button];
        if (!targets.length) {
            status.textContent = 'No eligible deliveries. Reload to see the latest queue status.';
            return;
        }
        if (action === 'retry' && !confirm('Retry ' + targets.length + ' failed delivery attempts? Successful outlets are skipped.')) return;
        if (action === 'publish' && !confirm('Publish this destination draft now?')) return;
        working = true;
        stopped = false;
        const controls = [...panel.querySelectorAll('input:enabled, button:enabled')].filter(el => el !== stop);
        controls.forEach(el => el.disabled = true);
        stop.hidden = targets.length === 1;
        let errors = 0;
        let count = 0;
        for (const target of targets) {
            if (stopped) break;
            const delivery = target.closest('[data-record]');
            const row = target.closest('tr');
            const label = target.textContent;
            target.textContent = 'Working…';
            status.textContent = 'Checking delivery ' + (++count) + ' of ' + targets.length + '…';
            try {
                const response = await fetch(window.ajaxurl, {method: 'POST', body: new URLSearchParams({
                    action: 'grit_campaign_delivery', nonce: panel.dataset.nonce, sheet: panel.dataset.gritSheet,
                    operation: action, row: row.dataset.row, record: delivery.dataset.record, account: delivery.dataset.account,
                })});
                const result = await response.json();
                if (!result.success) throw new Error(typeof result.data === 'string' ? result.data : 'Reload and check the delivery.');
                delivery.outerHTML = result.data.html;
                if (result.data.issue) errors++;
                if (targets.length === 1) status.textContent = result.data.message;
                const cards = [...row.querySelectorAll('[data-record]')];
                row.dataset.kind = cards.some(card => card.dataset.issue === '1') ? 'failed' :
                    cards.every(card => card.dataset.live === '1') ? 'live' : 'existing';
            } catch (error) {
                errors++;
                target.textContent = label;
                const message = document.createElement('small');
                message.textContent = error.message;
                delivery.append(message);
                status.textContent = error.message;
            }
        }
        if (targets.length > 1) status.textContent = count + ' checked · ' + errors + ' need attention';
        controls.forEach(el => el.disabled = false);
        stop.hidden = true;
        working = false;
        recount();
    });
    function recount() {
        for (const field of panel.querySelectorAll('[data-total]')) {
            field.textContent = panel.querySelectorAll('tr[data-kind="' + field.dataset.total + '"]').length;
        }
        panel.querySelector('[data-problems]').textContent = panel.querySelectorAll('tr:is([data-kind=failed],[data-kind=blocked],[data-kind=review])').length;
        issues.dispatchEvent(new Event('change'));
    }
    async function run(mode) {
        if (working) return;
        const rows = selected().slice(0, mode === 'queue' ? boxes.length : slots);
        if (mode === 'queue' && !confirm('Submit ' + rows.length + ' articles to the listed outlets? Past, today’s and blank dates go live now. Future dates are scheduled.')) return;
        working = true;
        stopped = false;
        const controls = [...document.querySelectorAll('.grit-dashboard input:enabled, .grit-dashboard button:enabled')].filter(el => el !== stop);
        controls.forEach(el => el.disabled = true);
        stop.hidden = false;
        let completed = 0;
        let errors = 0;
        for (const [index, box] of rows.entries()) {
            if (stopped) break;
            const result = box.closest('tr').querySelector('[data-result]');
            status.textContent = 'Processing ' + (index + 1) + ' of ' + rows.length + '…';
            const edit = result.querySelector('a');
            result.textContent = 'Importing…';
            try {
                const response = await fetch(window.ajaxurl, {method: 'POST', body: new URLSearchParams({
                    action: 'grit_sheet_row', mode, sheet: panel.dataset.gritSheet, nonce: panel.dataset.nonce,
                    row: box.value, signature: box.dataset.signature,
                })});
                const data = await response.json();
                if (!data.success) throw new Error(typeof data.data === 'string' ? data.data : 'Reload and check status.');
                result.textContent = data.data;
                box.closest('tr').dataset.kind = 'existing';
                box.checked = false;
                box.dataset.done = '1';
                completed++;
                if (mode === 'review') slots--;
            } catch (error) {
                result.textContent = error.message + ' ';
                if (edit) result.append(edit);
                box.closest('tr').dataset.kind = 'failed';
                errors++;
            }
        }
        controls.forEach(el => el.disabled = el.dataset.done === '1');
        stop.hidden = true;
        working = false;
        recount();
        update();
        status.textContent = completed + ' processed · ' + errors + ' errors · ' + selected().length + ' remaining selected · Reload campaign for delivery controls.';
    }
    review.onclick = () => run('review');
    queue.onclick = () => run('queue');
    update();
})();
