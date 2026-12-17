(async () => {
    const directory = document.querySelector('[data-grit-pending-outlets]');
    if (!directory) return;

    const outlets = Array.from(directory.querySelectorAll('[data-account]'));
    const progress = directory.querySelector('[data-grit-outlet-progress]');
    const report = directory.querySelector('[data-grit-outlet-report]');
    const total = outlets.length;
    let completed = 0;
    let failures = 0;
    let withPosts = 0;
    progress.dataset.state = 'working';
    progress.textContent = 'Checking ' + total + (total === 1 ? ' outlet…' : ' outlets…');

    async function checkOutlets() {
        while (outlets.length) {
            const result = outlets.shift();
            const item = document.createElement('li');
            try {
                const response = await fetch(directory.dataset.url, {
                    method: 'POST',
                    body: new URLSearchParams({
                        action: 'grit_pending_outlet', nonce: directory.dataset.nonce,
                        account: result.dataset.account, status: directory.dataset.status,
                    }),
                });
                const payload = await response.json();
                if (!response.ok || !payload.success) {
                    throw new Error(typeof payload.data === 'string' ? payload.data : 'Could not check this outlet.');
                }
                const {html, count} = payload.data;
                if (count === null || count > 0) {
                    result.innerHTML = html;
                    result.closest('section').hidden = false;
                }
                if (count === null) failures++;
                if (count > 0) withPosts++;
                item.textContent = result.dataset.label + ' · ' +
                    (count === null ? 'Check failed' : count ? 'Posts found' : 'Empty');
            } catch (error) {
                failures++;
                result.textContent = error.message;
                result.closest('section').hidden = false;
                item.textContent = result.dataset.label + ' · Check failed';
            }
            report.querySelector('ul').append(item);
            completed++;
            progress.textContent = 'Checked ' + completed + ' of ' + total + ' outlets…';
        }
    }

    await Promise.all(Array.from({length: Math.min(3, total)}, checkOutlets));
    report.hidden = false;
    if (failures) {
        progress.dataset.state = 'attention';
        progress.textContent = (total - failures) + ' of ' + total + ' outlets checked successfully · ' + failures + ' unavailable';
    } else {
        progress.dataset.state = 'current';
        progress.textContent = 'All ' + total + (total === 1 ? ' outlet checked' : ' outlets checked') + ' · ' +
            (withPosts ? withPosts + (withPosts === 1 ? ' outlet with posts' : ' outlets with posts') :
                (directory.dataset.status === 'draft' ? 'No drafts found' : 'No pending articles found'));
    }
})();
