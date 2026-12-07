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
