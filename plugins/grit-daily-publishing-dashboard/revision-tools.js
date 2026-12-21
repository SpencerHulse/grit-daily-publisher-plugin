(() => {
    function metadataChanges(draft) {
        const changes = {};
        for (const field of draft.card.querySelectorAll('[data-meta]')) {
            if (field.dataset.meta === 'featured_credit') {
                if (draft.image.files.length || field.value === field.defaultValue) continue;
                changes.previous_credit = field.dataset.previous;
            }
            if (field.value !== field.defaultValue) changes[field.dataset.meta] = field.value;
        }
        for (const field of draft.card.querySelectorAll('[name=indexing],[name=canonical_url]')) {
            const initial = field.tagName === 'SELECT' ? field.querySelector('[selected]')?.value || 'index' : field.defaultValue;
            if (field.value !== initial) changes[field.name] = field.value;
        }
        const categories = [...draft.card.querySelectorAll('.grit-category-grid input')];
        if (categories.some(box => box.checked !== box.defaultChecked)) {
            changes.categories = JSON.stringify(categories.filter(box => box.checked).map(box => Number(box.value)));
        }
        return changes;
    }
    function appleNews(row, data) {
        if (!data.apple) return;
        const slot = document.createElement('span');
        row.append(slot);
        function showLink(url) {
            if (!url || !/^https:\/\/(apple\.news|news\.apple\.com)\//i.test(url)) return false;
            const link = document.createElement('a');
            link.href = url;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.textContent = 'Apple News ↗';
            slot.replaceChildren(link);
            return true;
        }
        if (showLink(data.apple.url)) return;
        const check = document.createElement('button');
        check.type = 'button';
        check.className = 'button-link';
        check.textContent = 'Apple News pending · Check again';
        slot.append(check);
        let attempts = 0, timer;
        async function refresh() {
            clearTimeout(timer);
            if (!slot.isConnected || check.disabled) return;
            check.disabled = true;
            check.textContent = 'Checking Apple News…';
            try {
                const response = await fetch(window.ajaxurl, {method:'POST', body:new URLSearchParams({
                    action:'grit_refresh_publication', apple_news_only:'1', nonce:data.apple.nonce,
                    record:data.apple.record, destination:data.apple.destination
                })});
                const result = await response.json();
                if (result.success && showLink(result.data.apple_news_url)) return;
                check.textContent = 'Apple News pending · Check again';
            } catch {
                check.textContent = 'Retry Apple News check';
            }
            check.disabled = false;
            if (++attempts < 5) timer = setTimeout(refresh, 61000);
        }
        check.onclick = refresh;
        timer = setTimeout(refresh, 61000);
    }
    // Edit caption ranges only. Serializing the full DOM can rewrite Gutenberg markup.
    function bodyCredits(draft, refresh) {
        const source = draft.body.value;
        const dialog = document.createElement('dialog');
        dialog.className = 'grit-preview';
        dialog.innerHTML = '<div class="grit-preview-header"><h2>Body image credits</h2><button type="button" class="button">Cancel</button></div><div style="padding:16px"><p>These credits appear in this article only. Use HTML view to edit links or custom image layouts.</p><label>Default for uncaptioned body images<input class="large-text" data-default-credit></label><div data-credits></div><button type="button" class="button button-primary">Apply credits</button></div>';
        const list = dialog.querySelector('[data-credits]');
        const fallback = dialog.querySelector('[data-default-credit]');
        const edits = [];
        const pattern = /\[caption\b[^\]]*\][\s\S]*?\[\/caption\]|<figure\b[^>]*>[\s\S]*?<\/figure>|<p>\s*<img\b[^>]*>\s*<\/p>/gi;
        let number = 0;
        for (const match of source.matchAll(pattern)) {
            const html = match[0];
            const images = html.match(/<img\b[^>]*>/gi);
            if (images?.length !== 1) continue;
            const figure = /^<figure/i.test(html);
            const paragraph = /^<p>/i.test(html);
            const caption = figure ? html.match(/(<figcaption\b[^>]*>)([\s\S]*?)<\/figcaption>/i)
                : html.match(/(<img\b[^>]*>\s*(?:<\/a>)?\s*)([\s\S]*?)\[\/caption\]/i);
            if (!caption && !figure && !paragraph) continue;
            const start = match.index + (caption ? caption.index + caption[1].length : 0);
            const raw = caption ? caption[2] : '';
            const group = document.createElement('fieldset');
            const legend = document.createElement('legend');
            legend.textContent = 'Body image ' + (++number);
            group.append(legend);
            list.append(group);
            // Separate text runs keep the original credit links and formatting intact.
            for (const part of raw ? raw.matchAll(/[^<]+|<[^>]*>/g) : [{index:0,0:''}]) {
                if (part[0].startsWith('<') || (raw && !part[0].trim())) continue;
                const input = document.createElement('input');
                input.className = 'large-text';
                input.setAttribute('aria-label', legend.textContent + ' credit');
                const decoder = document.createElement('textarea');
                decoder.innerHTML = part[0];
                input.defaultValue = decoder.value;
                group.append(input);
                edits.push(() => {
                    const value = input.value || (!raw ? fallback.value : '');
                    if (value === input.defaultValue) return;
                    const text = document.createElement('span');
                    text.textContent = value;
                    let replacement = text.innerHTML;
                    if (!caption) {
                        const credit = '<figcaption>' + replacement + '</figcaption></figure>';
                        replacement = paragraph ? '<figure>' + images[0] + credit : html.slice(0,-9) + credit;
                    }
                    const offset = start + part.index;
                    draft.body.value = draft.body.value.slice(0,offset) + replacement +
                        draft.body.value.slice(offset + (caption ? part[0].length : html.length));
                });
            }
        }
        if (!edits.length) list.textContent = 'No standard image captions found. Edit custom layouts in the article body.';
        const [cancel, apply] = dialog.querySelectorAll('button');
        cancel.onclick = () => dialog.close();
        apply.disabled = !edits.length;
        apply.onclick = () => {
            for (const edit of edits.reverse()) edit();
            if (draft.body.value !== source) refresh();
            dialog.close();
        };
        dialog.onclose = () => dialog.remove();
        draft.card.closest('.grit-dashboard, .grit-bulk').append(dialog);
        dialog.showModal();
    }
    function preview(draft) {
        const dialog = document.createElement('dialog');
        dialog.className = 'grit-preview';
        dialog.innerHTML = '<div class="grit-preview-header"><h2>Article preview</h2><button type="button" class="button">Close preview</button></div><iframe sandbox="allow-same-origin" title="Article preview" referrerpolicy="no-referrer"></iframe>';
        const escape = text => {
            const span = document.createElement('span');
            span.textContent = text;
            return span.innerHTML;
        };
        const photo = draft.card.querySelector('.grit-featured-preview img')?.cloneNode();
        const credit = draft.image.files.length ? escape(draft.caption.value) :
            draft.card.querySelector('[data-meta=featured_credit]')?.value || '';
        const body = draft.body.value.replace(/\[caption\b[^\]]*\]([\s\S]*?)\[\/caption\]/gi, '<figure>$1</figure>');
        const frame = dialog.querySelector('iframe');
        frame.onload = () => {
            if (dialog.open) window.gritPreviewMedia(frame);
        };
        frame.srcdoc = `<!doctype html><meta charset="utf-8">
            <meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data: blob: https:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
            <meta name="referrer" content="no-referrer"><style>
            body{margin:24px auto;padding:0 18px;max-width:720px;overflow-wrap:anywhere;color:#172638;font:17px/1.65 Georgia,serif}
            img{max-width:100%;height:auto}h1{font:700 30px system-ui}figure{margin:0}figcaption{font-size:14px}a{pointer-events:none}
            </style><h1>${escape(draft.title.value)}</h1>
            ${photo ? '<figure>' + photo.outerHTML + '<figcaption>' + credit + '</figcaption></figure>' : ''}${body}`;
        dialog.querySelector('button').onclick = () => dialog.close();
        dialog.onclose = () => dialog.remove();
        draft.card.closest('.grit-dashboard, .grit-bulk').append(dialog);
        dialog.showModal();
    }
    function bindRevision(draft, syncActive, refresh) {
        const card = draft.card;
        const image = draft.image = draft.card.querySelector('[data-bulk-controls] input[type=file]');
        const extra = draft.card.querySelector('[data-replacement]');
        draft.caption = draft.card.querySelector('[data-caption]');
        image.onchange = () => {
            extra.hidden = !image.files.length;
            const current = draft.card.querySelector('[data-existing-credit]');
            if (current) current.hidden = !!image.files.length;
            draft.caption.value = '';
        };
        draft.card.querySelector('[data-undo-image]').onclick = () => {
            image.value = '';
            image.dispatchEvent(new Event('change'));
            image.focus();
        };
        const append = draft.card.querySelector('[data-append]');
        if (append) {
            const choice = draft.card.querySelector('[data-closing-choice]');
            append.disabled = true;
            choice.onchange = () => append.disabled = !choice.value;
            append.onclick = () => {
                syncActive();
                draft.body.value += '\n' + choice.value;
                refresh();
                choice.value = '';
                choice.onchange();
            };
        }
        card.querySelector('[data-credits-button]').onclick = () => { syncActive(); bodyCredits(draft, refresh); };
        card.querySelector('[data-preview]').onclick = () => { syncActive(); preview(draft); };
    }

    window.gritRevisionTools = {metadataChanges, appleNews, bindRevision};
    const controls = document.querySelector('.grit-revision');
    if (!controls) return;
    const form = controls.closest('form');
    const body = form.elements.content;
    const draft = {card:form, title:form.elements.title, body};
    const visual = () => {
        const editor = window.tinymce?.get(body.id);
        return editor && !editor.isHidden() ? editor : null;
    };
    bindRevision(draft, () => {
        const editor = visual();
        if (editor) body.value = editor.getContent();
    }, () => {
        const editor = visual();
        if (editor) editor.undoManager.transact(() => editor.setContent(body.value));
        form.elements.replace_body.checked = true;
    });
    const apple = document.querySelector('[data-apple-result]');
    if (apple) appleNews(apple, {apple:apple.dataset});
    const status = form.elements.status;
    if (status) {
        const date = form.elements.date;
        const update = () => {
            date.required = ['future','backdate'].includes(status.value);
            date.closest('p').hidden = !date.required;
        };
        status.addEventListener('change', update);
        update();
    }
    // Rebuild the changed fields for each submission, including after inline uploads.
    form.addEventListener('formdata', ({formData}) => {
        for (const name of ['bulk[categories][]','indexing','canonical_url']) formData.delete(name);
        for (const [name, value] of Object.entries(metadataChanges(draft))) formData.set(name,value);
        if (draft.image.files.length) {
            formData.set('replace_image','1');
            formData.set('replacement_caption', draft.caption.value);
        }
        formData.set('revision_ready','1');
    });
})();
