(() => {
    const panel = document.querySelector('[data-dashboard-release]');
    if (!panel) return;
    const check = panel.querySelector('[data-dashboard-check]');
    const install = panel.querySelector('[data-dashboard-install]');
    const status = panel.querySelector('[role=status]');
    const version = document.querySelector('[data-dashboard-version]');
    let latest = '';
    async function run(mode) {
        if (check.disabled) return;
        check.disabled = install.disabled = true;
        status.dataset.state = 'working';
        status.textContent = mode === 'install' ? 'Updating dashboard…' : 'Checking for updates…';
        try {
            const response = await fetch(window.ajaxurl, {method: 'POST', body: new URLSearchParams({
                action: 'grit_dashboard_release', nonce: panel.dataset.dashboardRelease, mode, version: latest,
            })});
            const {success, data} = await response.json();
            if (!success || !data.installed) {
                throw new Error(typeof data === 'string' ? data : 'Reload Settings and check again.');
            }
            latest = data.latest;
            version.textContent = data.installed;
            install.disabled = !data.available;
            status.dataset.state = data.available ? 'attention' : 'current';
            status.textContent = data.available ? 'Version ' + latest + ' available' :
                data.updated ? 'Dashboard updated successfully' : 'Up to date';
        } catch (error) {
            status.dataset.state = 'attention';
            status.textContent = error instanceof SyntaxError ? 'Unable to verify the dashboard version. Check again.' : error.message;
        } finally {
            check.disabled = false;
        }
    }
    check.onclick = () => run('check');
    install.onclick = () => run('install');
    run('check');
})();

(async () => {
    const panel = document.querySelector('[data-grit-connector-controls]');
    if (!panel) return;

    const list = document.querySelector('[data-grit-connector-sites]');
    const sites = [...list.querySelectorAll('[data-grit-connector-site]')];
    const search = document.querySelector('[data-site-search]');
    const message = document.createElement('p');
    message.setAttribute('role','status');
    message.hidden = true;
    message.textContent = 'No matching sites. Try another label, URL or username.';
    list.after(message);
    const names = sites.map(site => Array.from(site.querySelectorAll('tbody td:not(:last-child)'), cell => cell.textContent).join(' ').toLowerCase());
    const directory = new Map(sites.map((site,i) => [site,names[i]]));
    search.hidden = false;
    search.oninput = () => {
        const query = search.value.trim().toLowerCase();
        for (const site of sites) site.hidden = !directory.get(site).includes(query);
        message.hidden = sites.some(site => !site.hidden);
    };
    const check = panel.querySelector('[data-grit-check-connectors]');
    const update = panel.querySelector('[data-grit-update-connectors]');
    const progress = panel.querySelector('[data-grit-connector-progress]');
    panel.hidden = false;
    const eligible = new Set();

    function compareVersions(first, second) {
        const other = second.split('.').map(Number);
        for (const [index, part] of first.split('.').map(Number).entries()) {
            if (part !== other[index]) return part - other[index];
        }
        return 0;
    }

    async function run(mode) {
        if (check.disabled) return;
        const updating = mode === 'update';
        const targets = updating ? sites.filter(site => eligible.has(site)) : sites;
        check.disabled = update.disabled = true;
        let completed = 0;
        let updated = 0;
        let failed = 0;

        async function process(site) {
            const result = site.querySelector('[data-grit-connector-result]');
            const version = site.querySelector('[data-grit-connector-version]');
            const plugins = site.querySelector('[data-grit-connector-plugins]');
            result.dataset.state = 'working';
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
                    if (payload.data?.show_plugins) plugins.hidden = false;
                    if (payload.data?.manual) {
                        eligible.delete(site);
                        site.dataset.outdated = '1';
                        plugins.hidden = false;
                    }
                    throw new Error(payload.data?.message || (typeof payload.data === 'string' ? payload.data : 'Check the destination’s Plugins page.'));
                }
                const data = payload.data;
                const outdated = data.latest && compareVersions(data.version, data.latest) < 0;
                const legacy = compareVersions(data.version, '0.8.16') < 0;
                const manual = legacy || data.manual;
                if (outdated && !manual) eligible.add(site);
                else eligible.delete(site);
                site.dataset.outdated = manual || outdated ? '1' : '0';
                plugins.hidden = !manual;
                version.textContent = 'Connector ' + data.version;
                result.textContent = data.updated ? 'Updated' : data.latest
                    ? (compareVersions(data.version, data.latest) < 0 ? 'Update available · ' + data.latest : 'Up to date')
                    : (updating ? 'Up to date' : 'Latest release unavailable');
                result.dataset.state = manual || outdated ? 'attention' : data.latest ? 'current' : 'unknown';
                if (manual) result.textContent = 'Manual update required';
                if (data.updated) updated++;
            } catch (error) {
                if (!updating) eligible.delete(site);
                failed++;
                result.dataset.state = 'attention';
                result.textContent = (updating ? 'Update unconfirmed. ' : 'Version check failed. ') +
                    (error.message === 'Failed to fetch' ? 'Check the destination’s Plugins page.' : error.message);
            }
            progress.textContent = ++completed + ' of ' + targets.length + ' sites processed.';
        }

        progress.classList.add('grit-signal');
        progress.dataset.state = 'working';
        progress.textContent = updating ? 'Updating connectors…' : 'Checking installed versions…';
        if (updating) {
            for (const site of targets) {
                const result = site.querySelector('[data-grit-connector-result]');
                result.textContent = 'Waiting';
                result.dataset.state = 'queued';
            }
            for (const site of targets) {
                const name = site.querySelector('summary strong')?.textContent || 'Connector';
                progress.textContent = 'Updating ' + (completed + 1) + ' of ' + targets.length + ' · ' + name;
                await process(site);
            }
        } else {
            const pending = [...targets];
            await Promise.all(Array.from({length: Math.min(4, pending.length)}, async () => {
                while (pending.length) await process(pending.shift());
            }));
        }
        sites.sort((a, b) => Number(b.dataset.outdated) - Number(a.dataset.outdated) ||
            Number(a.dataset.position) - Number(b.dataset.position));
        for (const [index, site] of sites.entries()) {
            if (list.children[index] !== site) list.insertBefore(site, list.children[index]);
        }
        progress.textContent = updating
            ? updated + ' updated, ' + (completed - updated - failed) + ' up to date, ' + failed + ' need attention.'
            : (completed - failed) + ' versions checked, ' + failed + ' unavailable.';
        delete progress.dataset.state;
        check.disabled = false;
        update.disabled = eligible.size === 0;
    }

    check.addEventListener('click', () => run('check'));
    update.addEventListener('click', () => run('update'));
    await run('check');
})();
