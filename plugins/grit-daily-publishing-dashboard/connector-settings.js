(async () => {
    const panel = document.querySelector('[data-grit-connector-controls]');
    if (!panel) return;

    const sites = [...document.querySelectorAll('[data-grit-connector-site]')];
    const check = panel.querySelector('[data-grit-check-connectors]');
    const update = panel.querySelector('[data-grit-update-connectors]');
    const progress = panel.querySelector('[data-grit-connector-progress]');
    panel.hidden = false;

    function compareVersions(first, second) {
        const other = second.split('.').map(Number);
        for (const [index, part] of first.split('.').map(Number).entries()) {
            if (part !== other[index]) return part - other[index];
        }
        return 0;
    }

    async function run(mode) {
        if (check.disabled) return;
        check.disabled = update.disabled = true;
        let completed = 0;
        let updated = 0;
        let failed = 0;
        const updating = mode === 'update';

        async function process(site) {
            const result = site.querySelector('[data-grit-connector-result]');
            const version = site.querySelector('[data-grit-connector-version]');
            result.textContent = updating ? 'Updating…' : 'Checking…';
            try {
                const response = await fetch(window.ajaxurl, {
                    method: 'POST',
                    body: new URLSearchParams({
                        action: 'grit_connector_settings', nonce: panel.dataset.nonce,
                        group: site.dataset.gritConnectorSite, mode,
                    }),
                });
                const payload = await response.json();
                if (!response.ok || !payload.success) {
                    throw new Error(typeof payload.data === 'string' ? payload.data : 'Check the destination’s Plugins page.');
                }
                const data = payload.data;
                version.textContent = 'Connector ' + data.version;
                result.textContent = data.updated ? 'Updated' : data.latest
                    ? (compareVersions(data.version, data.latest) < 0 ? 'Update available · ' + data.latest : 'Up to date')
                    : (updating ? 'Up to date' : 'Latest release unavailable');
                if (data.updated) updated++;
            } catch (error) {
                failed++;
                result.textContent = (updating ? 'Update unconfirmed. ' : 'Version check failed. ') +
                    (error.message === 'Failed to fetch' ? 'Check the destination’s Plugins page.' : error.message);
            }
            progress.textContent = ++completed + ' of ' + sites.length + ' sites processed.';
        }

        progress.textContent = updating ? 'Updating connectors…' : 'Checking installed versions…';
        if (updating) {
            for (const site of sites) await process(site);
        } else {
            const pending = [...sites];
            await Promise.all(Array.from({length: Math.min(4, sites.length)}, async () => {
                while (pending.length) await process(pending.shift());
            }));
        }
        progress.textContent = updating
            ? updated + ' updated, ' + (completed - updated - failed) + ' up to date, ' + failed + ' need attention.'
            : (completed - failed) + ' versions checked, ' + failed + ' unavailable.';
        check.disabled = update.disabled = false;
    }

    check.addEventListener('click', () => run('check'));
    update.addEventListener('click', () => run('update'));
    await run('check');
})();
