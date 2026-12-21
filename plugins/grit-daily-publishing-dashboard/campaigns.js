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
            message.textContent = 'Some author checks failed. Reload to retry or import those rows for manual review.';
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
                    message.textContent = 'Checking author names · outlet ' + (index + 1) + ' of ' + groups.length + '…';
                    try {
                        const response = await fetch(window.ajaxurl, {method: 'POST', body: new URLSearchParams({
                            action: 'grit_sheet_names', sheet: check.dataset.sheet, nonce: check.dataset.nonce, group,
                        })});
                        const data = await response.json();
                        if (!data.success) failures.push(typeof data.data === 'string' ? data.data : 'Unable to refresh names.');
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
            row.hidden = issues.checked && ['ready', 'existing'].includes(row.dataset.kind);
            if (row.hidden && row.querySelector('input')) row.querySelector('input').checked = false;
        }
    });
    panel.addEventListener('change', update);
    stop.onclick = () => { stopped = true; };
    async function run(mode) {
        const rows = selected().slice(0, mode === 'queue' ? boxes.length : slots);
        if (mode === 'queue' && !confirm('Submit ' + rows.length + ' articles to the listed outlets? Past, today’s and blank dates go live now. Future dates are scheduled.')) return;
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
            result.textContent = 'Importing…';
            try {
                const response = await fetch(window.ajaxurl, {method: 'POST', body: new URLSearchParams({
                    action: 'grit_sheet_row', mode, sheet: panel.dataset.gritSheet, nonce: panel.dataset.nonce,
                    row: box.value, signature: box.dataset.signature,
                })});
                const data = await response.json();
                if (!data.success) throw new Error(typeof data.data === 'string' ? data.data : 'Reload and check status.');
                result.textContent = data.data;
                box.checked = false;
                box.dataset.done = '1';
                completed++;
                if (mode === 'review') slots--;
            } catch (error) {
                result.textContent = error.message;
                errors++;
            }
        }
        controls.forEach(el => el.disabled = el.dataset.done === '1');
        stop.hidden = true;
        update();
        status.textContent = completed + ' processed · ' + errors + ' errors · ' + selected().length + ' remaining selected';
    }
    review.onclick = () => run('review');
    queue.onclick = () => run('queue');
    update();
})();
