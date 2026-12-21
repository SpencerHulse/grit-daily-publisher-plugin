(() => {
    const controls = document.querySelector('[data-suite-controls]');
    if (!controls) return;
    const check = controls.querySelector('[data-suite-check]');
    const all = controls.querySelector('[data-suite-all]');
    const progress = controls.querySelector('[role=status]');
    const cards = new Map();
    const offers = new Map();
    for (const button of document.querySelectorAll('[data-suite-install]')) {
        const card = button.closest('[data-suite-file]');
        const file = card.dataset.suiteFile;
        if (!cards.has(file)) cards.set(file, []);
        cards.get(file).push(card);
        button.onclick = () => run([file]);
    }

    function signal(el, text, state) {
        el.textContent = text;
        el.dataset.state = state;
    }
    function show(file, result) {
        if (result.available) offers.set(file, result.latest);
        else offers.delete(file);
        for (const card of cards.get(file)) {
            signal(card.querySelector('.grit-signal'), result.message, result.state);
            const badge = card.querySelector('.grit-suite-version');
            if (badge && result.installed) badge.textContent = 'v' + result.installed;
        }
    }
    function lock(busy) {
        check.disabled = busy;
        all.disabled = busy || !offers.size;
        all.textContent = 'Update all (' + offers.size + ')';
        for (const [file, group] of cards) {
            for (const card of group) card.querySelector('[data-suite-install]').disabled = busy || !offers.has(file);
        }
    }
    async function request(file = '') {
        const response = await fetch(window.ajaxurl, {method: 'POST', body: new URLSearchParams({
            action: 'grit_suite_updates', nonce: controls.dataset.suiteControls,
            mode: file ? 'install' : 'check', file, version: offers.get(file) || '',
        })});
        const result = await response.json();
        if (!result.success) throw new Error(typeof result.data === 'string' ? result.data : 'Reload the page and check again.');
        return result.data;
    }
    async function run(targets) {
        if (check.disabled) return;
        lock(true);
        try {
            if (!targets) {
                signal(progress, 'Checking for updates…', 'working');
                for (const file of cards.keys()) show(file, {message: 'Checking…', state: 'working'});
                const results = await request();
                let attention = 0;
                for (const file of cards.keys()) {
                    const result = results[file] || {message: 'Update status unavailable', state: 'unknown'};
                    show(file, result);
                    if (result.state !== 'current' && !result.available) attention++;
                }
                signal(progress, attention ? (attention === 1 ? '1 plugin needs attention' : attention + ' plugins need attention') : offers.size ? 'Check complete' : 'Up to date',
                    attention || offers.size ? 'attention' : 'current');
                return;
            }
            let errors = 0;
            for (const file of targets) {
                for (const card of cards.get(file)) signal(card.querySelector('.grit-signal'), 'Waiting', 'queued');
            }
            for (const [index, file] of targets.entries()) {
                const name = cards.get(file)[0].querySelector('h3')?.textContent || file;
                signal(progress, 'Updating ' + (index + 1) + ' of ' + targets.length + ' · ' + name, 'working');
                for (const card of cards.get(file)) signal(card.querySelector('.grit-signal'), 'Updating…', 'working');
                try {
                    const result = (await request(file))[file];
                    if (!result) throw new Error('Unable to verify the installed version.');
                    show(file, result);
                    if (result.state !== 'current') errors++;
                } catch (error) {
                    show(file, {message: error.message, state: 'attention'});
                    errors++;
                }
            }
            signal(progress, errors ? (errors === 1 ? '1 plugin needs attention' : errors + ' plugins need attention') + '. Check again to retry.' : 'Updates complete',
                errors ? 'attention' : 'current');
        } catch {
            for (const file of cards.keys()) show(file, {message: 'Check failed', state: 'attention'});
            signal(progress, 'Unable to check updates. Try again.', 'attention');
        } finally {
            lock(false);
        }
    }
    check.onclick = () => run();
    // Keep the code serving these requests in place until the other updates finish.
    all.onclick = () => {
        const dashboard = 'grit-daily-publishing-dashboard/grit-daily-publishing-dashboard.php';
        const targets = [...offers.keys()].filter(file => file !== dashboard);
        if (offers.has(dashboard)) targets.push(dashboard);
        run(targets);
    };
    if (cards.size) run();
    else signal(progress, 'No registered plugins to check.', 'unknown');
})();
