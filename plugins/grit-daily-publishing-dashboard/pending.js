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
                    result.dispatchEvent(new Event("grit:posts", {bubbles:true}));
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
    const review = get('review'), items = get('items'), save = get('save'), nav = get('articles');
    let active;
    const filter = panel.querySelector('[data-draft-filter] input');
    const normalize = text => text.normalize('NFD').replace(/\p{Diacritic}/gu,'').toLowerCase();
    const boxes = () => [...panel.querySelectorAll('[data-edit-post]')].filter(box => !box.closest('li').hidden);
    function filterArticles() {
        if (!filter) return;
        const term = normalize(filter.value.trim());
        const rows = panel.querySelectorAll('.grit-draft-list .grit-result-row');
        let matches = 0;
        for (const row of rows) {
            const box = row.querySelector('[data-edit-post]');
            if (!box) continue;
            const hide = !!term && !normalize(box.dataset.outlet + ' ' + row.querySelector('.grit-result-main').textContent).includes(term);
            row.hidden = hide;
            if (hide) box.checked = false;
            else matches++;
        }
        for (const list of panel.querySelectorAll('[data-account] .grit-draft-list')) {
            list.closest('section').hidden = !list.querySelector('li:not([hidden])');
        }
        const noun = bar.dataset.listStatus === 'draft' ? 'draft' : 'pending article';
        panel.querySelector('[data-filter-count]').textContent = matches + ' ' + noun + (matches === 1 ? '' : 's') + (term ? ' matched' : ' loaded');
    }
    if (filter) {
        filter.closest('label').hidden = false;
        filter.addEventListener('input', () => { filterArticles(); update(); });
        filterArticles();
    }
    const selected = () => boxes().filter(box => box.checked);
    let busy = false;
    const drafts = new Map();
    function update() {
        const choices = boxes(), count = choices.filter(box => box.checked).length;
        if (filter) filter.disabled = busy || !review.hidden;
        for (const box of choices) {
            box.hidden = false;
            box.disabled = busy || !review.hidden;
        }
        all.disabled = busy || !review.hidden || !choices.length;
        all.checked = count > 0 && count === choices.length;
        all.indeterminate = count > 0 && count < choices.length;
        get('count').textContent = count + ' selected';
        publish.disabled = edit.disabled = !count || busy || !review.hidden;
        review.inert = busy;
        save.disabled = busy || !drafts.size;
        const index = [...drafts.values()].indexOf(active);
        get('prev').disabled = busy || index <= 0;
        get('next').disabled = busy || index < 0 || index === drafts.size - 1;
        save.textContent = 'Apply changes (' + drafts.size + ')';
    }
    panel.addEventListener('grit:posts', () => { filterArticles(); update(); });
    panel.addEventListener('change', e => {
        if (e.target === all) for (const box of boxes()) box.checked = all.checked;
        if (e.target === all || e.target.matches('[data-edit-post]')) update();
    });
    let sequence = 0;
    const timed = action => ['future','backdate'].includes(action);
    const {metadataChanges, appleNews, bindRevision} = window.gritRevisionTools;
    function syncActive() {
        active?.card.querySelector('.grit-body-editor').dispatchEvent(new Event('grit:sync'));
    }
    function dispose(draft) {
        draft.card.dispatchEvent(new Event('grit:dispose'));
        window.tinymce?.get(draft.card.querySelector('[data-mirror]').id)?.remove();
    }
    function show(draft) {
        syncActive();
        active = draft;
        for (const d of drafts.values()) {
            d.card.hidden = d !== draft;
            d.tab.setAttribute('aria-current', String(d === draft));
        }
        update();
        if (draft.controls !== null) {
            draft.card.querySelector('[data-bulk-controls]').innerHTML = draft.controls;
            draft.controls = null;
            bindRevision(draft, syncActive, () => draft.card.querySelector('.grit-body-editor').dispatchEvent(new Event('grit:refresh')));
            draft.author = draft.card.querySelector('[data-grit-author-select]');
            for (const type of ['grit:outlets-loaded', 'grit:bulk-open']) {
                draft.card.dispatchEvent(new Event(type, {bubbles:true}));
            }
        }
        draft.tab.scrollIntoView({block:'nearest',inline:'nearest'});
    }
    function step(delta) {
        const list = [...drafts.values()];
        show(list[list.indexOf(active) + delta]);
    }
    get('prev').onclick = () => step(-1);
    get('next').onclick = () => step(1);
    function close() {
        review.hidden = true;
        for (const draft of drafts.values()) dispose(draft);
        drafts.clear();
        items.replaceChildren();
        nav.replaceChildren();
        active = null;
        update();
    }
    get('close').onclick = () => {
        syncActive();
        if (![...drafts.values()].some(d => Object.keys(metadataChanges(d)).length || d.image?.files.length || d.author?.value || d.title.value !== d.originalTitle || d.body.value !== d.originalBody || d.action.value || d.date.value)
            || confirm('Discard remaining edits?')) close();
    };
    function editor(box, data) {
        const card = document.createElement('section');
        card.hidden = true;
        card.dataset.bulkCard = '';
        card.innerHTML = `<strong></strong>
            <div class="grit-publication-actions">
                <label>Status<select data-action><option value="">Keep current status</option>
                    <option value="draft">Draft</option><option value="pending">Pending review</option>
                    ${data.backdate ? '<option value="backdate">Backdate and publish</option>' : ''}
                    <option value="future">Schedule</option><option value="publish">Publish now</option></select></label>
                <label hidden data-when>Eastern time<input type="datetime-local" required></label>
                <button type="button" class="button-link" data-copy>Copy timing to all</button>
            </div>
            <label>Title<input type="text"></label>
            <div class="grit-edit-columns"><div class="grit-edit-body"><div class="grit-body-editor">
                <div class="grit-body-modes" role="group" aria-label="Article body view" hidden>
                    <button type="button" class="button" aria-pressed="true">Visual</button>
                    <button type="button" class="button" aria-pressed="false">HTML</button>
                </div>
                <textarea aria-label="Article body (HTML)" rows="10"></textarea>
                <div hidden><textarea aria-label="Visual article body" data-mirror id="grit_bulk_visual_${++sequence}"></textarea></div>
            </div><button type="button" class="button" data-credits-button>Body image credits</button>
            <button type="button" class="button" data-preview>Preview article</button></div><div data-bulk-controls></div></div><small data-item-error role="status"></small>`;
        const title = card.querySelector('[type=text]'), body = card.querySelector('textarea');
        const action = card.querySelector('select'), date = card.querySelector('[type=datetime-local]');
        const tab = document.createElement('button');
        tab.type = 'button';
        tab.innerHTML = '<span></span><small></small>';
        title.value = data.title;
        body.value = data.content;
        card.querySelector('strong').textContent = box.dataset.outlet;
        const draft = {controls:data.controls || "", card, tab, title, body, action, date, originalTitle:title.value, originalBody:body.value, version:data.version};
        drafts.set(box, draft);
        tab.onclick = () => show(draft);
        const refresh = () => {
            date.parentElement.hidden = !timed(action.value);
            tab.firstChild.textContent = title.value || 'Untitled';
            tab.lastChild.textContent = box.dataset.outlet + ' · ' + (timed(action.value)
                ? (action.value === 'backdate' ? 'Backdate · ' : '') + (date.value ? date.value.replace('T',' ') + ' ET' : 'Choose time')
                : action.selectedOptions[0].text);
        };
        action.onchange = date.oninput = title.oninput = refresh;
        card.querySelector('[data-copy]').onclick = () => {
            if (timed(action.value) && !date.reportValidity()) return;
            if (action.value === 'backdate' && [...drafts.values()].some(d => !d.action.querySelector('[value=backdate]'))) {
                progress.textContent = 'Update all selected connectors to 0.8.74 before copying a backdate.';
                return;
            }
            if (!confirm('Replace the status and timing of all loaded articles with this selection?')) return;
            for (const d of drafts.values()) {
                d.action.value = action.value;
                d.date.value = timed(action.value) ? date.value : '';
                d.action.onchange();
            }
        };
        refresh();
        nav.append(tab);
        items.append(card);
    }
    async function run(operation) {
        if (busy) return;
        syncActive();
        const rows = operation === 'save' ? [...drafts.keys()] : selected();
        if (!rows.length) return;
        const oversized = [...drafts.values()].find(d => d.image?.files[0]?.size > Number(d.image?.dataset.limit));
        if (oversized) {
            show(oversized);
            oversized.card.querySelector('[data-item-error]').textContent =
                'Choose an image under ' + Math.ceil(oversized.image.dataset.limit / 1048576) + ' MB.';
            oversized.image.focus();
            return;
        }
        const scheduled = [...drafts.values()].filter(d => timed(d.action.value));
        const publishCount = operation === 'publish' ? rows.length : [...drafts.values()].filter(d => d.action.value === 'publish').length;
        if (scheduled.length) {
            const missing = scheduled.find(d => !d.date.validity.valid);
            if (missing) {
                show(missing);
                missing.date.reportValidity();
                return;
            }
            busy = true;
            update();
            progress.textContent = 'Checking Eastern times…';
            try {
                const response = await fetch(window.ajaxurl, {method:'POST', body:new URLSearchParams({
                    action:'grit_bulk_editorial', nonce:bar.dataset.nonce, operation:'validate',
                    backdates:JSON.stringify(scheduled.map(d => d.action.value === 'backdate')),
                    dates:JSON.stringify(scheduled.map(d => d.date.value))
                })});
                const result = await response.json();
                if (!result.success) {
                    const d = scheduled[result.data.index];
                    if (d) {
                        show(d);
                        d.card.querySelector('[data-item-error]').textContent = result.data.message;
                    }
                    throw new Error(result.data.message || 'Check the schedule.');
                }
                progress.textContent = '';
            } catch (error) {
                progress.textContent = error.message;
                return;
            } finally {
                busy = false;
                update();
            }
        }
        const backdated = scheduled.filter(d => d.action.value === 'backdate').length;
        const moved = [...drafts.values()].filter(d => ['draft','pending'].includes(d.action.value)).length;
        if ((publishCount || scheduled.length || moved) && !confirm('Apply changes to ' + rows.length + ' article(s)?' +
            '\nPublish now: ' + publishCount + '\nSchedule: ' + (scheduled.length - backdated) +
            '\nBackdate and publish: ' + backdated + '\nSet draft or pending: ' + moved +
            '\nKeep status: ' + (rows.length - publishCount - scheduled.length - moved))) return;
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
            const status = draft ? draft.action.value : operation === 'publish' ? 'publish' : '';
            const date = timed(status) ? draft.date.value : '';
            const body = new URLSearchParams({action:'grit_bulk_editorial',nonce:bar.dataset.nonce,operation,
                expected:bar.dataset.listStatus,account:box.dataset.destination,id:box.dataset.editPost,status,date});
            if (draft) {
                body.set('version',draft.version);
                for (const [key,value] of Object.entries(metadataChanges(draft))) body.set(key,value);
                if (draft.author?.value) body.set('author',draft.author.value);
                if (draft.title.value !== draft.originalTitle) body.set('title',draft.title.value);
                if (draft.body.value !== draft.originalBody) body.set('content',draft.body.value);
            }
            try {
                const file = draft?.image?.files[0];
                const payload = file ? new FormData() : body;
                if (file) {
                    body.forEach((value, key) => payload.set(key, value));
                    payload.set('replace_image','1');
                    payload.set('images[0]',file);
                    payload.set('replacement_caption',draft.caption.value);
                }
                const response = await fetch(window.ajaxurl,{method:'POST',body:payload});
                if (response.status === 413) throw new Error('Upload too large for the server. Choose a smaller image.');
                const {success,data} = await response.json();
                if (!success) throw new Error(data);
                note.textContent = '';
                if (operation === 'load') {
                    editor(box,data);
                    continue;
                }
                box.checked = false;
                if (draft) {
                    dispose(draft);
                    if (active === draft) active = null;
                    draft.card.remove();
                    draft.tab.remove();
                    drafts.delete(box);
                    if (data.status === bar.dataset.listStatus) {
                        box.parentElement.lastChild.textContent = ' ' + draft.title.value;
                        if (data.editorial_details) row.querySelector('.grit-result-main small').textContent = data.editorial_details;
                    }
                }
                note.textContent = data.message + (timed(status) ? ' · ' + date.replace('T',' ') + ' ET' : '');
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
                        appleNews(row, data);
                    }
                }
            } catch (error) {
                errors++;
                note.textContent = error.message;
                if (draft) {
                    draft.tab.lastChild.textContent = box.dataset.outlet + ' · Needs review';
                    draft.card.querySelector('[data-item-error]').textContent = error.message;
                }
            }
        }
        busy = false;
        review.hidden = !drafts.size;
        progress.dataset.state = errors ? 'attention' : 'current';
        progress.textContent = (done-errors) + (operation === 'load' ? ' loaded' : ' confirmed') + (errors ? ' · ' + errors + ' need review' : '');
        filterArticles();
        if (review.hidden) close();
        else show(drafts.values().next().value);
    }
    edit.onclick = () => run('load');
    publish.onclick = () => run('publish');
    save.onclick = () => run('save');
    bar.hidden = false;
    update();
})();
