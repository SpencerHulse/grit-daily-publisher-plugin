(() => {
    const directory = document.querySelector('[data-grit-pending-outlets]');
    if (!directory) return;

    const outlets = Array.from(directory.querySelectorAll('[data-account]'));
    async function checkOutlets() {
        while (outlets.length) {
            const result = outlets.shift();
            result.textContent = 'Checking outlet…';
            try {
                const response = await fetch(directory.dataset.url, {
                    method: 'POST',
                    body: new URLSearchParams({
                        action: 'grit_pending_outlet',
                        nonce: directory.dataset.nonce,
                        account: result.dataset.account, status: directory.dataset.status,
                    }),
                });
                const payload = await response.json();
                if (!response.ok || !payload.success) {
                    throw new Error(typeof payload.data === 'string' ? payload.data : 'Could not check this outlet.');
                }
                result.innerHTML = payload.data;
            } catch (error) {
                result.textContent = error.message;
            }
        }
    }

    // Limit simultaneous requests so the outlet list does not tie up the admin server.
    checkOutlets();
    checkOutlets();
    checkOutlets();
})();
