(() => {
    document.querySelector('[data-sheet-guide]')?.addEventListener('click', () => {
        document.getElementById('grit-sheet-guide').showModal();
    });
    const panel = document.querySelector('[data-grit-sheet]');
    const historyPanel = document.querySelector('[data-history]');
    historyPanel?.addEventListener('click', async event => {
        const button = event.target.closest('[data-archive]');
        if (!button) return;
        button.disabled = true;
        button.textContent = 'Preparing PDF…';
        try {
            const data = await request('grit_campaign_history', {archive: button.dataset.archive});
            const pdf = await import(historyPanel.dataset.history);
            await pdf.download(data);
        } catch (error) {
            window.alert(error.message);
        } finally {
            button.disabled = false;
            button.textContent = 'Download PDF';
        }
    });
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
    let boxes = [...panel.querySelectorAll('tbody input')];
    const review = panel.querySelector('[data-review]');
    const queue = panel.querySelector('[data-queue]');
    const stop = panel.querySelector('[data-stop]');
    const status = panel.querySelector('[role=status]');
    let slots = Number(panel.dataset.slots);
    const report = panel.querySelector('[data-report]');
    report?.addEventListener('click', async () => {
        report.disabled = true;
        report.textContent = 'Preparing PDF…';
        try {
            const data = await request('grit_campaign_report', {});
            const pdf = await import(report.dataset.report);
            await pdf.download(data);
        } catch (error) {
            window.alert('Could not download the campaign report. ' + error.message);
        } finally {
            report.disabled = false;
            report.textContent = 'Download PDF report';
        }
    });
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
        if (issues.checked && !panel.hasAttribute('data-guiding')) {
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
    function recount() {
        for (const field of panel.querySelectorAll('[data-total]')) {
            field.textContent = panel.querySelectorAll('tr[data-kind="' + field.dataset.total + '"]').length;
        }
        panel.querySelector('[data-problems]').textContent = panel.querySelectorAll('tr:is([data-kind=failed],[data-kind=blocked],[data-kind=review])').length;
        issues.dispatchEvent(new Event('change'));
        panel.dispatchEvent(new Event('grit:recount'));
    }
    panel.addEventListener('grit:rows-updated', () => {
        boxes = [...panel.querySelectorAll('tbody input')];
        panel.querySelector('[data-blank-count]').textContent = boxes.filter(box => !box.disabled && box.dataset.blank === '1').length;
        if (!panel.querySelector('tr:is([data-kind=failed],[data-kind=blocked],[data-kind=review])')) issues.checked = false;
        recount();
        update();
    });
    const decision = panel.querySelector('[data-decision]');
    const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
    async function decide(message, retryLabel = 'Retry') {
        if (stopped) return false;
        decision.querySelector('[data-reason]').textContent = message;
        const retry = decision.querySelector('[value=retry]');
        retry.hidden = !retryLabel;
        retry.textContent = retryLabel;
        decision.returnValue = 'stop';
        const choice = new Promise(resolve => decision.onclose = () => resolve(decision.returnValue));
        decision.showModal();
        const value = await choice;
        if (value === 'stop') stopped = true;
        return value === 'retry';
    }
    async function request(action, fields) {
        const response = await fetch(window.ajaxurl, {method: 'POST', body: new URLSearchParams({
            action, nonce: (panel || historyPanel).dataset.nonce, sheet: panel?.dataset.gritSheet || '', ...fields,
        })});
        const result = await response.json();
        if (!result.success) {
            const error = new Error(typeof result.data === 'string' ? result.data : result.data?.message || 'Reload and check status.');
            error.transient = result.data?.retry === true;
            throw error;
        }
        return result.data;
    }
    function classify(row) {
        const cards = [...row.querySelectorAll('[data-record]')];
        row.dataset.kind = cards.some(card => card.dataset.issue === '1') ? 'failed' :
            cards.every(card => card.dataset.live === '1') ? 'live' : 'existing';
    }
    async function deliver(target, progress) {
        const row = target.closest('tr');
        let card = target.closest('[data-record]');
        const {record, account} = card.dataset;
        const label = 'Row ' + row.dataset.row + ' · ' + card.querySelector('strong').textContent.split(' · ')[0];
        let operation = target.dataset.operation;
        const controlled = ['retry', 'release', 'repair'].includes(operation);
        let retried = false;
        while (!stopped) {
            status.textContent = progress + ' · ' + label + (retried ? ' · Retrying…' : ' · Working…');
            let data;
            try {
                data = await request('grit_campaign_delivery', {operation, row: row.dataset.row, record, account});
            } catch (error) {
                status.textContent = error.message;
                if (controlled && !retried && operation !== 'repair') {
                    retried = true;
                    await wait(3000);
                    continue;
                }
                if (controlled && await decide(label + ' · ' + error.message + ' The dashboard will check the saved state before retrying.')) continue;
                return false;
            }
            const next = document.createElement('template');
            next.innerHTML = data.html;
            card.replaceWith(next.content.firstElementChild);
            card = [...row.querySelectorAll('[data-record]')].find(el => el.dataset.account === account);
            classify(row);
            status.textContent = data.message;
            if (!controlled) return !data.issue;
            if (data.confirmed) {
                await wait(1500);
                return true;
            }
            const canRepair = card?.querySelector('[data-operation=repair]');
            const canCheck = card?.querySelector('[data-operation=refresh]');
            if (data.retry && !retried) {
                retried = true;
                operation = 'retry';
                status.textContent = label + ' · Retrying in 3 seconds…';
                await wait(3000);
                continue;
            }
            operation = data.retry ? 'retry' : canRepair ? 'repair' : 'refresh';
            const retryLabel = data.retry ? 'Retry' : canRepair ? 'Retry status' : canCheck ? 'Recheck status' : '';
            if (!await decide(label + ' · ' + data.message + ' Move on leaves this delivery for review.', retryLabel)) return false;
        }
        return false;
    }
    async function importRow(box, mode, progress) {
        const row = box.closest('tr');
        const result = row.querySelector('[data-result]');
        const edit = result.querySelector('a');
        let data;
        let retried = false;
        while (!stopped) {
            status.textContent = progress + ' · Importing row ' + box.value + '…';
            result.textContent = 'Importing…';
            try {
                data = await request('grit_sheet_row', {mode, row: box.value, signature: box.dataset.signature});
                break;
            } catch (error) {
                if (mode === 'queue' && error.transient && !retried) {
                    retried = true;
                    status.textContent = progress + ' · Retrying Google Docs in 3 seconds…';
                    await wait(3000);
                    continue;
                }
                result.textContent = error.message + ' ';
                if (edit) result.append(edit);
                row.dataset.kind = 'failed';
                if (mode === 'review' || !await decide('Row ' + box.value + ' · ' + error.message)) return false;
            }
        }
        if (!data) return false;
        row.dataset.kind = 'existing';
        box.checked = false;
        box.dataset.done = '1';
        if (mode === 'review') {
            slots--;
            result.textContent = data;
            return true;
        }
        result.innerHTML = data.html;
        const outlets = [...result.querySelectorAll('[data-operation=release]')];
        if (!outlets.length) throw new Error('No waiting outlets were confirmed.');
        let ok = true;
        for (const target of outlets) {
            if (stopped) return false;
            if (!await deliver(target, progress)) ok = false;
        }
        return ok;
    }
    async function run(targets, mode) {
        if (working) return;
        working = true;
        stopped = false;
        const controls = [...document.querySelectorAll('.grit-dashboard input:enabled, .grit-dashboard button:enabled')]
            .filter(el => el !== stop && !decision.contains(el));
        controls.forEach(el => el.disabled = true);
        stop.hidden = false;
        let completed = 0;
        let errors = 0;
        try {
            for (const [index, target] of targets.entries()) {
                if (stopped) break;
                const progress = (index + 1) + ' of ' + targets.length;
                const ok = mode ? await importRow(target, mode, progress) : await deliver(target, progress);
                if (ok) completed++;
                else errors++;
                recount();
            }
            if (historyPanel && mode !== 'review') {
                const html = await request('grit_campaign_history', {});
                if (html !== historyPanel.innerHTML) historyPanel.innerHTML = html;
            }
        } catch (error) {
            stopped = true;
            status.textContent = 'Stopped. Reload to check the last delivery. ' + error.message;
            return;
        } finally {
            controls.forEach(el => el.disabled = el.dataset.done === '1');
            stop.hidden = true;
            working = false;
            recount();
            const message = status.textContent;
            update();
            status.textContent = message;
        }
        status.textContent = (stopped ? 'Stopped · ' : '') + completed + ' completed · ' + errors + ' need attention · ' + selected().length + ' selected';
    }
    function start(targets, mode) {
        if (working) return;
        if (!targets.length) {
            status.textContent = 'No eligible deliveries. Reload to check the latest status.';
            return;
        }
        if (!navigator.locks) return run(targets, mode);
        navigator.locks.request('grit-campaign-' + panel.dataset.gritSheet, {ifAvailable: true}, lock => {
            if (lock) return run(targets, mode);
            status.textContent = 'This campaign is already running in another tab.';
        });
    }
    panel.addEventListener('click', event => {
        const button = event.target.closest('[data-operation], [data-run]');
        if (!button || working) return;
        const action = button.dataset.operation || button.dataset.run;
        const targets = button.dataset.run ? [...panel.querySelectorAll('[data-operation="' + action + '"]')] : [button];
        if (targets.length && ['retry', 'release'].includes(action) &&
            !confirm('Send ' + targets.length + ' unsubmitted deliveries one at a time? Submitted outlets are skipped.')) return;
        if (action === 'repair' && !confirm('Apply the original publication status and date to this existing draft?')) return;
        if (action === 'publish' && !confirm('Publish this destination draft now?')) return;
        start(targets);
    });
    review.onclick = () => start(selected().slice(0, slots), 'review');
    queue.onclick = () => {
        const rows = selected();
        if (confirm('Submit ' + rows.length + ' articles one outlet at a time? Past, today’s and blank dates go live now. Future dates are scheduled.')) start(rows, 'queue');
    };
    update();
})();
