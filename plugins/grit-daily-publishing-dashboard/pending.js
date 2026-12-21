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
                    result.dispatchEvent(new Event("grit:posts", {bubbles:true}));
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

(() => {
    const bar = document.querySelector('.grit-bulk');
    if (!bar) return;
    const panel = bar.parentElement;
    const get = key => bar.querySelector('[data-' + key + ']');
    const all = get('all'), edit = get('edit'), publish = get('publish'), progress = get('progress');
    const review = get('review'), items = get('items'), save = get('save'), action = get('action');
    const date = get('when').querySelector('input');
    const boxes = () => [...panel.querySelectorAll('[data-edit-post]')];
    const selected = () => boxes().filter(box => box.checked);
    let busy = false;
    const drafts = new Map();
    function update() {
        const choices = boxes(), count = selected().length;
        for (const box of choices) {
            box.hidden = false;
            box.disabled = busy || !review.hidden;
        }
        all.disabled = busy || !review.hidden || !choices.length;
        all.checked = count > 0 && count === choices.length;
        all.indeterminate = count > 0 && count < choices.length;
        get('count').textContent = count + ' selected';
        publish.disabled = edit.disabled = !count || busy || !review.hidden;
        for (const el of review.querySelectorAll('input,select,textarea,button')) el.disabled = busy;
        save.disabled = busy || !drafts.size;
    }
    panel.addEventListener('grit:posts', update);
    panel.addEventListener('change', e => {
        if (e.target === all) for (const box of boxes()) box.checked = all.checked;
        if (e.target === all || e.target.matches('[data-edit-post]')) update();
    });
    action.onchange = () => { get('when').hidden = action.value !== 'future'; };
    function close() {
        review.hidden = true;
        drafts.clear();
        items.replaceChildren();
        action.value = date.value = '';
        action.onchange();
        update();
    }
    get('close').onclick = () => {
        if (![...drafts.values()].some(d => d.title.value !== d.originalTitle || d.body.value !== d.originalBody)
            || confirm('Discard remaining edits?')) close();
    };
    function editor(box, data) {
        const card = document.createElement('details');
        card.open = !drafts.size;
        card.innerHTML = '<summary></summary><label>Title<input type="text"></label><label>Article body (HTML)<textarea rows="10"></textarea></label><small role="status"></small>';
        const title = card.querySelector('input'), body = card.querySelector('textarea');
        title.value = data.title;
        body.value = data.content;
        card.querySelector('summary').textContent = box.dataset.outlet + ' · ' + data.title;
        drafts.set(box, {card, title, body, originalTitle:title.value, originalBody:body.value, version:data.version});
        items.append(card);
    }
    async function run(operation) {
        if (busy) return;
        const rows = operation === 'save' ? [...drafts.keys()] : selected();
        const status = operation === 'publish' ? 'publish' : action.value;
        if (!rows.length) return;
        if (status === 'future' && !date.value) { date.focus(); return; }
        if (status && !confirm((status === 'publish' ? 'Publish now' : 'Schedule for ' + date.value.replace('T',' ') + ' Eastern') +
            ' — ' + rows.length + ' article(s) across ' + new Set(rows.map(b => b.dataset.destination)).size + ' account(s)?')) return;
        busy = true;
        update();
        let done = 0, errors = 0;
        progress.className = 'grit-signal';
        progress.dataset.state = 'working';
        for (const box of rows) {
            const row = box.closest('li'), draft = drafts.get(box);
            let note = row.querySelector('[data-note]');
            if (!note) {
                note = document.createElement('small');
                note.dataset.note = '';
                row.querySelector('.grit-result-main').append(note);
            }
            progress.textContent = (operation === 'load' ? 'Loading ' : 'Processing ') + (++done) + ' of ' + rows.length + ' · ' + box.dataset.outlet;
            const body = new URLSearchParams({action:'grit_bulk_editorial',nonce:bar.dataset.nonce,operation,
                expected:bar.dataset.listStatus,account:box.dataset.destination,id:box.dataset.editPost,status,date:date.value});
            if (draft) {
                body.set('version',draft.version);
                if (draft.title.value !== draft.originalTitle) body.set('title',draft.title.value);
                if (draft.body.value !== draft.originalBody) body.set('content',draft.body.value);
            }
            try {
                const response = await fetch(window.ajaxurl,{method:'POST',body});
                const {success,data} = await response.json();
                if (!success) throw new Error(data);
                note.textContent = '';
                if (operation === 'load') {
                    editor(box,data);
                    continue;
                }
                box.checked = false;
                if (draft) {
                    draft.card.remove();
                    drafts.delete(box);
                    if (data.status === bar.dataset.listStatus) box.parentElement.lastChild.textContent = ' ' + draft.title.value;
                }
                note.textContent = data.message;
                if (data.status !== bar.dataset.listStatus) {
                    row.querySelector('.grit-result-side').remove();
                    box.remove();
                    if (data.link) {
                        const link = document.createElement('a');
                        link.href = data.link;
                        link.textContent = 'Open article ↗';
                        link.target = '_blank';
                        link.rel = 'noopener';
                        row.append(link);
                    }
                }
            } catch (error) {
                errors++;
                note.textContent = error.message;
                if (draft) {
                    draft.card.open = true;
                    draft.card.querySelector('small').textContent = error.message;
                }
            }
        }
        busy = false;
        review.hidden = !drafts.size;
        progress.dataset.state = errors ? 'attention' : 'current';
        progress.textContent = (done-errors) + (operation === 'load' ? ' loaded' : ' confirmed') + (errors ? ' · ' + errors + ' need review' : '');
        if (review.hidden) close();
        else update();
    }
    edit.onclick = () => run('load');
    publish.onclick = () => run('publish');
    save.onclick = () => run('save');
    bar.hidden = false;
    update();
})();
