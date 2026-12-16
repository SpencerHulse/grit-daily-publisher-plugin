(() => {
    const form = document.querySelector('[data-grit-publication-refresh]');
    if (!form) return;

    const rows = [...document.querySelectorAll('[data-grit-publication-check]')]
        .sort((first, second) => Number(first.dataset.checked) - Number(second.dataset.checked));
    if (!rows.length) return;

    form.addEventListener('submit', async event => {
        event.preventDefault();
        const button = form.querySelector('button');
        if (button.disabled) return;
        button.disabled = true;
        const status = form.querySelector('[data-grit-refresh-status]');
        const pending = rows.slice(0, 30);
        let complete = 0;
        let failed = 0;
        const total = pending.length;
        status.textContent = 'Checking destination posts…';
        async function check() {
            while (pending.length) {
                const row = pending.shift();
                try {
                    const response = await fetch(window.ajaxurl, {
                        method: 'POST',
                        body: new URLSearchParams({
                            action: 'grit_refresh_publication',
                            nonce: form.dataset.gritNonce,
                            record: row.dataset.record,
                            destination: row.dataset.destination,
                        }),
                    });
                    if (!response.ok) failed++;
                } catch {
                    failed++;
                }
                status.textContent = ++complete + ' of ' + total + ' destination checks finished…';
            }
        }
        await Promise.all(Array.from({length: Math.min(4, total)}, check));
        if (failed) {
            status.textContent = 'Some checks could not start. Try refreshing again.';
            button.disabled = false;
            return;
        }
        window.location.reload();
    });
})();

(() => {
    const panel = document.querySelector('[data-grit-send-all]');
    if (!panel) return;
    const button = panel.querySelector('[data-grit-send-all-button]');
    const status = panel.querySelector('[data-grit-send-all-status]');
    const summaryKey = 'grit-send-all-result';
    panel.hidden = false;
    try {
        status.textContent = sessionStorage.getItem(summaryKey) || '';
        sessionStorage.removeItem(summaryKey);
    } catch {}

    async function request(action, fields = {}) {
        const response = await fetch(window.ajaxurl, {
            method: 'POST',
            body: new URLSearchParams({action, nonce: button.dataset.gritNonce, ...fields}),
        });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error('Could not reach the delivery queue.');
        return result.data;
    }

    button.addEventListener('click', async () => {
        button.disabled = true;
        status.textContent = 'Finding queued deliveries…';
        try {
            const jobs = await request('grit_queued_deliveries');
            if (!jobs.length) {
                status.textContent = 'No queued deliveries to send.';
                return;
            }
            const counts = {sent: 0, review: 0, skipped: 0, waiting: 0};
            for (const [index, job] of jobs.entries()) {
                status.textContent = 'Sending ' + (index + 1) + ' of ' + jobs.length + ' deliveries…';
                try {
                    const result = await request('grit_send_queued_delivery', job);
                    counts[result.state]++;
                } catch {
                    counts.waiting++;
                }
            }
            const summary = counts.sent + ' sent, ' + counts.review + ' need review, ' +
                counts.waiting + ' unconfirmed, ' + counts.skipped + ' skipped.';
            status.textContent = summary;
            try {
                sessionStorage.setItem(summaryKey, summary);
                window.location.reload();
            } catch {}
        } catch (error) {
            status.textContent = error.message;
        } finally {
            button.disabled = false;
        }
    });
})();

(() => {
    const panel = document.querySelector('[data-grit-bulk-drafts]');
    if (!panel) return;

    const choices = [...document.querySelectorAll('[data-grit-draft-choice]')];
    if (!choices.length) return;

    const selectPage = panel.querySelector('[data-grit-select-page]');
    const publish = panel.querySelector('[data-grit-publish-selected]');
    const status = panel.querySelector('[data-grit-bulk-status]');
    const refresh = panel.querySelector('[data-grit-bulk-refresh]');
    const results = document.querySelector('[data-grit-bulk-results]');
    const available = () => choices.map(label => label.querySelector('input')).filter(box => !box.disabled);
    const updateSelection = () => {
        const boxes = available();
        const count = boxes.filter(box => box.checked).length;
        selectPage.disabled = boxes.length === 0;
        selectPage.checked = count > 0 && count === boxes.length;
        selectPage.indeterminate = count > 0 && count < boxes.length;
        publish.disabled = count === 0;
        publish.textContent = count ? 'Publish selected (' + count + ')' : 'Publish selected';
    };

    panel.hidden = false;
    for (const label of choices) {
        label.hidden = false;
        label.addEventListener('change', updateSelection);
    }
    selectPage.addEventListener('change', () => {
        for (const box of available()) box.checked = selectPage.checked;
        updateSelection();
    });
    publish.addEventListener('click', async () => {
        const boxes = available();
        const selected = boxes.filter(box => box.checked);
        if (!selected.length) return;
        boxes.forEach(box => { box.disabled = true; });
        selectPage.disabled = publish.disabled = true;
        results.replaceChildren();

        let published = 0;
        for (const [index, box] of selected.entries()) {
            const row = box.closest('[data-grit-publication-check]');
            status.textContent = 'Publishing ' + (index + 1) + ' of ' + selected.length + '…';
            let message = 'Publication could not be confirmed. Refresh to check the destination.';
            try {
                const response = await fetch(window.ajaxurl, {
                    method: 'POST',
                    body: new URLSearchParams({
                        action: 'grit_publish_selected_draft', nonce: panel.dataset.nonce,
                        record: row.dataset.record, destination: row.dataset.destination,
                    }),
                });
                const result = await response.json();
                if (response.ok && result.success) {
                    message = result.data.message;
                    if (result.data.state === 'sent') {
                        published++;
                        row.remove();
                    }
                }
            } catch {
                // A request can time out after WordPress has started the delivery.
            }
            const item = document.createElement('li');
            item.textContent = box.getAttribute('aria-label').replace(/^Select /, '') + ' — ' + message;
            results.append(item);
        }
        boxes.forEach(box => {
            box.checked = false;
            box.disabled = !box.isConnected;
        });
        refresh.hidden = false;
        status.textContent = published + ' of ' + selected.length + ' confirmed published.';
        updateSelection();
    });
})();


(() => {
    if (!navigator.clipboard) return;
    for (const button of document.querySelectorAll('[data-grit-copy-link]')) {
        button.hidden = false;
        button.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(button.dataset.gritCopyLink);
                button.textContent = 'Copied';
            } catch {
                button.textContent = 'Copy unavailable';
            }
        });
    }
})();
