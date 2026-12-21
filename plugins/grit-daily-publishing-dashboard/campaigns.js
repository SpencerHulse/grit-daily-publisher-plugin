(() => {
    const panel = document.querySelector('[data-grit-sheet]');
    if (!panel) return;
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
