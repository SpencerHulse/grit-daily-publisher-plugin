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
    const toolbar = active.closest('.grit-review-toolbar');
    const jump = toolbar.querySelector('.grit-jump');
    const selector = jump.querySelector('select');
    const summary = toolbar.querySelector('[data-batch-total]');
    const preview = toolbar.querySelector('[data-review-preview]');
    const submit = toolbar.querySelector('[type=submit]');
    const states = [];
    const switchTo = i => {
        select(i);
        toolbar.scrollIntoView({block:'start'});
    };
    cards.forEach((card,i) => selector.add(new Option('',i)));
    selector.onchange = () => switchTo(selector.selectedIndex);
    jump.querySelector('button').onclick = () => switchTo(activeIndex+1);
    preview.hidden = false;
    preview.onclick = () => cards[activeIndex].querySelector('[data-grit-preview]').click();
    function totals() {
        const chosen = states.filter(x=>x.included);
        const count = chosen.reduce((sum,x)=>sum+x.count,0);
        const issues = chosen.filter(x=>x.missing.length);
        const modes = chosen.flatMap(x=>x.modes);
        const labels = {publish:'live now',future:'scheduled',pending:'pending',backdate:'backdated',draft:'draft'};
        const breakdown = [...new Set(modes)].map(m=>modes.filter(x=>x===m).length+' '+labels[m]);
        summary.textContent = chosen.length+' selected · '+count+' '+(count===1?'delivery':'deliveries')+
            (issues.length?' · '+issues.length+' incomplete':breakdown.length?' · '+breakdown.join(', '):'');
        if (submit) {
            submit.disabled = !chosen.length;
            submit.value = issues.length ? 'Fix '+issues[0].missing[0] :
                count && modes.length===count && modes.every(m=>m==='publish') ? 'Publish now' :
                count && modes.length===count && modes.every(m=>m==='future') ? 'Schedule' : 'Submit selected';
        }
    }

    function readiness(card) {
        const included = card.querySelector('[name$="[selected]"]')?.checked;
        const title = card.querySelector('[name$="[title]"]')?.value.trim();
        const body = card.querySelector('[name$="[body]"]')?.value.trim();
        const image = card.dataset.gritEmbeddedImage === '1' || card.querySelector('input[name^="images["]')?.files.length;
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

        let invalidDate;
        const modes = outlets.map(o => {
            const fieldset = document.getElementById(o.getAttribute('aria-controls'));
            const mode = fieldset.querySelector('[name$="[status]"]')?.value;
            const date = fieldset.querySelector('[name$="[date]"]');
            if (['future','backdate'].includes(mode) && !date?.value) invalidDate = date;
            return mode;
        });
        if (invalidDate) missing.push('date');
        return {title, count, included, missing, modes, invalidDate};
    }

    function updateReadiness(index) {
        const current = readiness(cards[index]);
        const {title, count, included, missing} = current;
        states[index] = current;
        selector.options[index].text = (index+1)+'. '+(title || 'Untitled')+(included ? missing.length?' · Needs '+missing[0]:'':' · Excluded');
        totals();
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
        selector.selectedIndex = index;
        jump.querySelector('button').disabled = index === cards.length-1;
        buttons.forEach((button, position) => {
            button.setAttribute('aria-current', position === index ? 'true' : 'false');
            cards[position].hidden = position !== index;
            if (position === index) {
                cards[position].open = true;
                cards[position].setAttribute('data-active','');
                const body = cards[position].querySelector('.grit-body-editor');
                if (body && !body.dataset.visited) {
                    body.open = true;
                    body.dataset.visited = '1';
                }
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
        card.addEventListener('input', event => {
            if (event.target.matches('.grit-story [name$="[title]"], [name$="[body]"], input[type=datetime-local]')) updateReadiness(index);
        });
        card.addEventListener('change', () => updateReadiness(index));
        updateReadiness(index);
    });
    buttons.forEach((button, index) => button.addEventListener('click', () => {
        select(index);
        if (cards[index].getBoundingClientRect().top < 0) cards[index].scrollIntoView({block:'start'});
    }));
    navigation.closest('form').addEventListener('invalid', event => {
        const index = cards.findIndex(card => card.contains(event.target));
        if (index < 0) {
            const details = event.target.closest('details');
            if (details) details.open = true;
            return;
        }
        select(index);
        for (let element = event.target.parentElement; element && element !== cards[index]; element = element.parentElement) {
            if (element.tagName === 'DETAILS') element.open = true;
        }
    }, true);
    submit?.addEventListener('click', event => {
        const index = states.findIndex(x=>x.included && x.missing.length);
        if (index < 0) return;
        event.preventDefault();
        select(index);
        const card = cards[index];
        const selector = {title:'[name$="[title]"]',body:'.grit-body-editor summary',image:'input[name^="images["]',outlet:'[data-find-outlets]:not([hidden]), [data-grit-outlet], [data-grit-load-outlets] button',
            date:'fieldset.grit-destination:not([hidden]) [name$="[date]"]','publishing account':'fieldset.grit-destination:not([hidden]) [data-grit-publishing-account]'}[states[index].missing[0]];
        const field = (states[index].missing[0]==='date' && states[index].invalidDate) || [...card.querySelectorAll(selector)].find(f=>!f.value && !f.disabled) || card.querySelector(selector);
        if (field) {
            for(let el=field.parentElement; el && el!==card; el=el.parentElement) if(el.tagName==='DETAILS') el.open=true;
            field.focus();
            field.scrollIntoView({block:'center'});
        }
    });
    navigation.hidden = cards.length===1;
    jump.hidden = cards.length===1;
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
