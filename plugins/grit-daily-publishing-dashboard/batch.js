(() => {
    const cards = Array.from(document.querySelectorAll('.grit-batch-article'));
    if (!cards.length) return;

    const form = cards[0].closest('form');
    form.addEventListener('submit', event => {
        if (event.submitter?.name === 'discard') return;
        const loading = cards.find(card => card.querySelector('[name$="[selected]"]')?.checked &&
            card.querySelector('[data-grit-load-outlets] button:disabled'));
        if (loading) {
            event.preventDefault();
            loading.querySelector('[data-grit-load-outlets] [role="status"]').textContent =
                'Wait for these outlet settings to load before submitting.';
            return;
        }

        for (const card of cards) {
            const output = card.querySelector('[data-grit-destination-json]');
            if (!output || !card.querySelector('[data-grit-destinations]')) continue;
            const destinations = {};

            for (const outlet of card.querySelectorAll('.grit-destination:enabled')) {
                const settings = {include: '1'};
                for (const control of outlet.querySelectorAll('[name]:enabled')) {
                    if (control.type === 'checkbox' && !control.checked) continue;
                    const name = control.name.match(/\[([a-z_]+)\](\[\])?$/);
                    if (!name) continue;
                    if (name[2]) {
                        (settings[name[1]] ||= []).push(control.value);
                    } else {
                        settings[name[1]] = control.value;
                    }
                }
                destinations[outlet.dataset.gritGroup] = settings;
                outlet.disabled = true;
            }
            output.value = JSON.stringify(destinations);
        }
    });
})();

(() => {
    const navigation = document.querySelector('[data-grit-review-list]');
    if (!navigation) return;
    const buttons = [...navigation.querySelectorAll('button')];
    const cards = buttons.map(button => document.getElementById(button.getAttribute('aria-controls')));
    const active = document.querySelector('[data-grit-review-active]');
    let activeIndex = 0;

    function readiness(card) {
        const included = card.querySelector('[name$="[selected]"]')?.checked;
        const title = card.querySelector('[name$="[title]"]')?.value.trim();
        const body = card.querySelector('[name$="[body]"]')?.value.trim();
        const image = card.dataset.gritEmbeddedImage === '1' || card.querySelector('input[type="file"]')?.files.length;
        const picker = card.querySelector('[data-grit-destinations]');
        const outlets = picker ? [...picker.querySelectorAll('[data-grit-outlet]:checked')] : [];
        const count = picker ? outlets.length : Number(card.dataset.gritSavedOutlets || 0);
        const accountMissing = outlets.some(outlet => {
            const fieldset = document.getElementById(outlet.getAttribute('aria-controls'));
            return !fieldset?.querySelector('[data-grit-publishing-account]')?.value;
        });
        const missing = [];
        if (!title) missing.push('title');
        if (!body) missing.push('body');
        if (!image) missing.push('image');
        if (!count) missing.push('outlet');
        if (accountMissing) missing.push('publishing account');

        return {title, count, included, missing};
    }

    function updateReadiness(index) {
        const {title, count, included, missing} = readiness(cards[index]);
        const button = buttons[index];
        const name = button.querySelector('[data-grit-review-name]');
        const state = button.querySelector('[data-grit-review-state]');
        const outlets = count + (count === 1 ? ' outlet selected' : ' outlets selected');
        if (name) name.textContent = title || 'Untitled article';
        if (state) {
            state.dataset.state = !included ? 'excluded' : missing.length ? 'missing' : 'ready';
            state.textContent = !included ? 'Excluded' : missing.length ? 'Needs ' + missing.join(', ') : 'Ready · ' + outlets;
        }
        if (active && index === activeIndex) {
            active.querySelector('[data-grit-review-title]').textContent = title || 'Untitled article';
            active.querySelector('[data-grit-review-count]').textContent = outlets;
            active.hidden = false;
        }
    }

    function select(index) {
        activeIndex = index;
        buttons.forEach((button, position) => {
            button.setAttribute('aria-current', position === index ? 'true' : 'false');
            cards[position].hidden = position !== index;
            if (position === index) {
                cards[position].open = true;
                loadOutlets(cards[position]);
                updateReadiness(position);
            }
        });
    }
    async function loadOutlets(card) {
        const target = card.querySelector('[data-grit-load-outlets]');
        const button = target?.querySelector('button');
        if (!button || button.disabled) return;
        const status = target.querySelector('[role="status"]');
        button.disabled = true;
        status.textContent = 'Loading outlet settings…';
        try {
            const response = await fetch(window.ajaxurl, {
                method: 'POST',
                body: new URLSearchParams({
                    action: 'grit_batch_outlets', nonce: navigation.dataset.nonce, record: target.dataset.gritLoadOutlets,
                }),
            });
            const result = await response.json();
            if (!result.success) throw new Error(typeof result.data === 'string' ? result.data : 'Could not load outlet settings.');
            target.innerHTML = result.data.html;
            target.removeAttribute('data-grit-load-outlets');
            target.dispatchEvent(new Event('grit:outlets-loaded', {bubbles: true}));
            updateReadiness(cards.indexOf(card));
        } catch (error) {
            status.textContent = error.message;
            button.disabled = false;
        }
    }

    cards.forEach((card, index) => {
        card.querySelector('[data-grit-load-outlets] button')?.addEventListener('click', () => loadOutlets(card));
        card.addEventListener('input', () => updateReadiness(index));
        card.addEventListener('change', () => updateReadiness(index));
        updateReadiness(index);
    });
    buttons.forEach((button, index) => button.addEventListener('click', () => select(index)));
    navigation.closest('form').addEventListener('invalid', event => {
        const index = cards.findIndex(card => card.contains(event.target));
        if (index < 0) return;
        select(index);
        for (let element = event.target.parentElement; element && element !== cards[index]; element = element.parentElement) {
            if (element.tagName === 'DETAILS') element.open = true;
        }
    }, true);
    navigation.hidden = false;
    select(0);
})();

(async () => {
    const dialog = document.querySelector('[data-grit-progress]');
    if (!dialog) return;
    const list = dialog.querySelector('[data-grit-progress-list]');
    const status = dialog.querySelector('[role="status"]');
    const jobs = new Map();
    const keyOf = row => row.record + ':' + row.destination;
    const busy = new Set();
    const decision = dialog.querySelector('[data-paced-decision]');
    const again = decision.querySelector('[data-again]');
    const skip = decision.querySelector('[data-skip]');
    let next = null;
    let sending = true;

    const node = (tag, text, className = '') => {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = text;
        return element;
    };
    const link = (text, url) => {
        const anchor = node('a', text, 'button');
        anchor.href = url;
        anchor.target = '_blank';
        anchor.rel = 'noopener noreferrer';
        return anchor;
    };

    function render(row) {
        const key = keyOf(row);
        let card = jobs.get(key)?.card;
        if (!card) {
            card = node('article', '', 'grit-progress-row grit-result-row');
            list.append(card);
        }
        jobs.set(key, {row, card});
        const information = node('div', '', 'grit-result-main');
        information.append(node('h3', row.title), node('small', row.outlet));
        if (row.step) information.append(node('small', row.step));
        if (row.timing) information.append(node('small', row.timing, 'grit-delivery-timing'));
        if (row.detail) information.append(node('p', row.detail));
        const side = node('div', '', 'grit-result-side');
        const controls = node('div', '', 'grit-result-actions');
        const badge = node('span', busy.has(key) ? 'Working…' : row.status, 'grit-status');
        badge.dataset.state = busy.has(key) ? 'working' : row.status.toLowerCase().replaceAll(' ', '-');
        side.append(badge, controls);
        if (row.link) {
            controls.append(link('Open post', row.link));
            if (navigator.clipboard) {
                const copy = node('button', 'Copy link', 'button');
                copy.type = 'button';
                copy.addEventListener('click', async () => {
                    try {
                        await navigator.clipboard.writeText(row.link);
                        copy.textContent = 'Copied';
                    } catch {
                        copy.textContent = 'Copy unavailable';
                    }
                });
                controls.append(copy);
            }
        }
        if (row.apple) controls.append(link('Apple News', row.apple));
        if (row.manage) controls.append(link('Change status or trash', row.manage));
        if (row.edit) controls.append(link('Edit delivery', row.edit));
        for (const [enabled, operation, label] of [
            [row.status === 'Queued', 'send', 'Send now'], [row.retry, 'retry', 'Retry'], [row.publish, 'publish', 'Publish now'], [row.refresh, 'refresh', 'Refresh links'],
        ]) {
            if (!enabled) continue;
            const button = node('button', label, 'button');
            button.type = 'button';
            button.disabled = busy.has(key) || Boolean(next);
            button.addEventListener('click', () => perform(row, operation));
            controls.append(button);
        }
        card.replaceChildren(information, side);
    }

    async function request(row = {}, operation = '') {
        const body = new URLSearchParams({
            action: 'grit_current_delivery', paced: '1', nonce: dialog.dataset.nonce, token: dialog.dataset.token, operation,
        });
        if (row.record) {
            body.set('record', row.record);
            body.set('destination', row.destination);
        }
        const response = await fetch(window.ajaxurl, {method: 'POST', body});
        const result = await response.json();
        if (!result.success) throw new Error(typeof result.data === 'string' ? result.data : 'Could not load submission progress.');
        next = result.data.next;
        return result.data.rows;
    }

    function summarize() {
        const rows = [...jobs.values()].map(job => job.row);
        const count = value => rows.filter(row => row.status === value).length;
        status.textContent = rows.length + ' deliveries · ' + count('Published') + ' published · ' +
            count('Scheduled') + ' scheduled · ' + count('Draft') + ' drafts · ' + count('Pending review') + ' pending · ' + (count('Waiting') + count('Queued')) + ' waiting · ' + count('Needs review') + ' need review';
    }

    async function perform(row, operation) {
        const key = keyOf(row);
        if (busy.size || next) return;
        busy.add(key);
        render(row);
        try {
            const [updated] = await request(row, operation);
            busy.delete(key);
            render(updated || row);
        } catch (error) {
            busy.delete(key);
            render({...row, detail: error.message});
        }
        summarize();
    }

    async function readProgress() {
        const rows = await request();
        for (const row of rows) {
            const previous = jobs.get(keyOf(row));
            if (!busy.has(keyOf(row)) && JSON.stringify(previous?.row) !== JSON.stringify(row)) render(row);
        }
        summarize();
        return rows;
    }

    dialog.querySelector('[data-grit-progress-close]').addEventListener('click', () => dialog.close());
    document.querySelector('[data-grit-progress-open]').addEventListener('click', () => dialog.showModal());
    dialog.showModal();
    status.textContent = 'Loading delivery status…';
    async function drive(operation = 'step') {
        sending = true;
        decision.hidden = true;
        try {
            if (!jobs.size || operation === 'reload') {
                await readProgress();
                operation = 'step';
            }
            while (next) {
                const key = keyOf(next);
                const {row, card} = jobs.get(key);
                if (next.paused && operation === 'step') {
                    decision.hidden = false;
                    decision.querySelector('p').textContent = 'Paused · ' + row.outlet + ' · ' + row.title + ' — ' +
                        (row.detail || 'The requested status was not confirmed.') + ' Move on leaves this item for review.';
                    again.hidden = !(row.retry || row.repair || row.status === 'Waiting');
                    again.textContent = row.repair ? 'Retry status' : 'Retry';
                    if (dialog.open) card.scrollIntoView({block: 'nearest'});
                    return;
                }
                status.textContent = (next.index + 1) + ' of ' + jobs.size + ' · ' + row.outlet +
                    (next.retry ? ' · Retrying…' : ' · Sending…');
                if (next.delay) await new Promise(resolve => setTimeout(resolve, next.delay));
                busy.add(key);
                render(row);
                const [updated] = await request(row, operation);
                busy.delete(key);
                render(updated);
                operation = 'step';
                if (next && keyOf(next) === key && !next.paused && !next.delay) {
                    await new Promise(resolve => setTimeout(resolve, 1000));
                }
            }
            // A background tick may have completed other deliveries while this tab slept.
            await readProgress();
            for (const {row} of jobs.values()) render(row);
        } catch (error) {
            busy.clear();
            decision.hidden = false;
            decision.querySelector('p').textContent = 'Unable to confirm progress. ' + error.message;
            again.hidden = false;
            again.textContent = 'Check progress';
            skip.hidden = true;
        } finally {
            sending = false;
        }
    }
    again.onclick = () => {
        if (sending) return;
        const action = skip.hidden ? 'reload' : 'again';
        skip.hidden = false;
        drive(action);
    };
    skip.onclick = () => { if (!sending) drive('skip'); };
    await drive();
    let ticks = 0;
    setInterval(async () => {
        if (sending || next || !dialog.open || busy.size || document.hidden) return;
        const rows = [...jobs.values()].map(job => job.row);
        if (!rows.some(row => row.status === 'Queued' || row.refresh)) return;
        sending = true;
        try {
            await readProgress();
            if (++ticks % 8 === 0) {
                for (const {row} of jobs.values()) {
                    if (row.refresh && !row.apple) await perform(row, 'refresh');
                }
            }
        } catch (error) {
            status.textContent = error.message;
        } finally {
            sending = false;
        }
    }, 8000);
})();

// Keep the submitted HTML separate from TinyMCE's automatic form serialization.
// Opening an imported document without editing must leave the source untouched.
window.addEventListener('load', () => {
    const defaults = window.wp?.editor?.getDefaultSettings?.().tinymce;
    if (!defaults || !window.tinymce) return;

    for (const panel of document.querySelectorAll('.grit-body-editor')) {
        const [source, mirror] = panel.querySelectorAll('textarea');
        const modes = panel.querySelector('.grit-body-modes');
        const [visual, html] = modes.querySelectorAll('button');
        let started = false;
        let baseline;

        function initialize() {
            if (!panel.open || started) return;
            started = true;
            mirror.value = source.value;
            mirror.parentElement.hidden = false;
            window.tinymce.init({
                ...defaults,
                selector: '#' + mirror.id,
                plugins: 'lists paste link',
                toolbar1: 'formatselect | bold italic | bullist numlist blockquote | link unlink | undo redo | removeformat',
                height: 380,
                convert_urls: false,
                paste_data_images: false,
                content_style: 'body{font:17px/1.65 Georgia,serif;margin:20px}img{max-width:100%}img[data-grit-doc-image]{display:block;background:#eef2f8;padding:12px;min-width:100px;min-height:24px}table{border-collapse:collapse}td,th{border:1px solid #ccc;padding:6px}',
                setup(editor) {
                    editor.on('init', () => {
                        editor.setContent(source.value);
                        baseline = editor.getContent();
                        modes.hidden = false;
                        source.hidden = true;
                        function sync() {
                            if (!source.hidden) return;
                            const content = editor.getContent();
                            if (content === baseline) return;
                            source.value = baseline = content;
                            source.dispatchEvent(new Event('input', {bubbles: true}));
                        }
                        editor.on('input change undo redo blur', sync);
                        source.form.addEventListener('submit', sync, true);
                        panel.closest('.grit-batch-article').querySelector('[data-grit-preview]')
                            .addEventListener('click', sync, true);

                        function switchView(showVisual) {
                            if (showVisual === source.hidden) return;
                            if (showVisual) {
                                editor.setContent(source.value);
                                editor.undoManager.clear();
                                editor.undoManager.add();
                                baseline = editor.getContent();
                            } else {
                                sync();
                            }
                            source.hidden = showVisual;
                            mirror.parentElement.hidden = !showVisual;
                            visual.setAttribute('aria-pressed', String(showVisual));
                            html.setAttribute('aria-pressed', String(!showVisual));
                            if (showVisual) editor.focus();
                            else source.focus();
                        }
                        visual.addEventListener('click', () => switchView(true));
                        html.addEventListener('click', () => switchView(false));
                    });
                },
            });
        }
        panel.addEventListener('toggle', initialize);
        initialize();
    }
});
