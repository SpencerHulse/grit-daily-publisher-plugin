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
