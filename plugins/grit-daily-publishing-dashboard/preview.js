(() => {
    for (const panel of document.querySelectorAll('.grit-sheet-email')) {
        const toggle = panel.querySelector('[name="notify_sheet"]');
        const fields = panel.querySelector('fieldset');
        const sync = () => { fields.disabled = fields.hidden = !toggle.checked; };
        toggle.addEventListener('change', sync);
        sync();
    }
    const pickers = document.querySelectorAll('[data-add-ins]');
    // Refresh after managing the library in another tab without reloading unsaved articles.
    function refreshLibrary() {
        window.addEventListener('focus', async () => {
            try {
                const response = await fetch(window.ajaxurl, {method: 'POST', body: new URLSearchParams({
                    action: 'grit_saved_add_ins', nonce: dialog.dataset.nonce,
                })});
                const result = await response.json();
                if (!result.success) throw new Error();
                window.gritAddIns = result.data;
                for (const picker of pickers) {
                    const select = picker.querySelector('select');
                    const previous = select.value;
                    select.length = 1;
                    for (const [key, item] of Object.entries(result.data)) select.add(new Option(item.name, key));
                    select.value = result.data[previous] ? previous : '';
                    picker.querySelector('[data-add-closing]').disabled = !select.value;
                }
            } catch {
                window.alert('Could not refresh saved add-ins. Your article edits are unchanged.');
            }
        }, {once: true});
    }
    for (const picker of pickers) {
        picker.querySelector('a').addEventListener('click', refreshLibrary);
        const select = picker.querySelector('select');
        const add = picker.querySelector('[data-add-closing]');
        const closing = picker.querySelector('textarea');
        const message = picker.querySelector('[data-closing-status]');
        select.addEventListener('change', () => {
            add.disabled = !select.value;
            message.textContent = select.value ? 'Click Add to end to include this closing.' : '';
        });
        add.addEventListener('click', () => {
            const item = window.gritAddIns?.[select.value];
            if (!item?.html) {
                message.textContent = 'Could not load this closing. Refresh the saved add-ins and try again.';
                return;
            }
            const card = picker.closest('.grit-batch-article');
            const panel = card?.querySelector('.grit-body-editor');
            const body = panel?.querySelector('textarea[name]') || picker.closest('form').querySelector('[name="content"]');
            const documentFile = picker.closest('form').querySelector('[name="document"]')?.files[0];
            const editor = !card && window.tinymce?.get('grit_content');
            const visual = editor && !editor.isHidden();
            panel?.dispatchEvent(new Event('grit:sync'));
            const current = visual ? editor.getContent() : body.value;
            if (documentFile || !current.trim() || closing.value.trim()) {
                // A source file replaces the manual body on the server. Keep its
                // closing separate, and preserve the order of existing presets.
                closing.value = [closing.value.trim(), item.html].filter(Boolean).join('\n\n');
                closing.closest('p').hidden = false;
                closing.dispatchEvent(new Event('input', {bubbles: true}));
                closing.dispatchEvent(new Event('grit-edit'));
                message.textContent = 'Closing added after the article. Check Preview article to review it.';
            } else {
                const updated = current.trimEnd() + '\n\n' + item.html;
                body.value = updated;
                if (visual) {
                    editor.undoManager.transact(() => editor.setContent(updated));
                    editor.save();
                }
                panel?.dispatchEvent(new Event('grit:refresh'));
                body.dispatchEvent(new Event('input', {bubbles: true}));
                message.textContent = 'Added to the end of the article body.';
            }
            select.value = '';
            add.disabled = true;
        });
    }
    const dialog = document.querySelector('[data-grit-preview-dialog]');
    if (!dialog || !dialog.showModal) return;
    const frame = dialog.querySelector('iframe');
    const status = dialog.querySelector('[data-grit-preview-status]');
    let active;

    dialog.querySelector('[data-grit-preview-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        active?.abort();
        frame.removeAttribute('srcdoc');
    });

    for (const file of document.querySelectorAll('input[name="document"], input[name="image"]')) {
        file.addEventListener('change', () => {
            const selector = file.name === 'document' ? 'input[data-grit-image-caption]' : 'input[name="replacement_caption"]';
            file.form.querySelectorAll(selector).forEach(input => input.remove());
        });
    }

    for (const button of document.querySelectorAll('[data-grit-preview]')) {
        button.addEventListener('click', async () => {
            const id = button.dataset.gritPreview;
            const scope = button.closest(id ? '.grit-batch-article' : 'form');
            const prefix = id ? 'articles[' + id + ']' : '';
            const field = name => scope.querySelector('[name="' + (id ? prefix + '[' + name + ']' : name) + '"]');
            const editor = !id && window.tinymce?.get('grit_content');
            if (editor && !editor.isHidden()) editor.save();
            const image = scope.querySelector('[name="' + (id ? 'images[' + id + ']' : 'image') + '"]');
            const data = new FormData();
            for (const [name, value] of Object.entries({
                action: 'grit_article_preview', nonce: dialog.dataset.nonce, record: id || '',
                title: field('title').value, body: field(id ? 'body' : 'content').value,
                caption: field('image_caption').value, closing: field('closing')?.value || '',
            })) data.set(name, value);
            const outlet = scope.querySelector('[data-preview-outlet]')?.value;
            if (outlet) {
                data.set('outlet',outlet);
                const override = scope.querySelector('[data-grit-group="'+outlet+'"] [name$="[title]"]');
                if (override?.value.trim()) data.set('title',override.value);
            }
            if (image?.files[0]) data.set('preview_image[0]', image.files[0]);
            {
                data.set('replacement_caption', field('replacement_caption')?.value || '');
                for (const caption of scope.querySelectorAll('[data-grit-image-caption]')) {
                    data.set('image_captions[' + caption.dataset.gritImageCaption + ']', caption.value);
                }
            }
            const doc = !id && field('document')?.files[0];
            if (doc) data.set('preview_document[0]', doc);

            const request = new AbortController();
            active = request;
            frame.hidden = true;
            status.textContent = 'Preparing preview…';
            dialog.showModal();
            try {
                const response = await fetch(window.ajaxurl, {method: 'POST', body: data, signal: request.signal});
                const result = await response.json();
                if (!result.success) throw new Error(result.data || 'Preview unavailable.');
                if (request.signal.aborted) return;

                const article = document.createElement('article');
                const {title, image, credits, featuredKey, html} = result.data;
                const heading = document.createElement('h1');
                heading.textContent = title || 'Untitled article';
                article.append(heading);
                if (image) {
                    const figure = document.createElement('figure');
                    const picture = document.createElement('img');
                    picture.src = image;
                    picture.alt = '';
                    figure.append(picture);
                    picture.dataset.gritDocImage = featuredKey;
                    article.append(figure);
                }

                frame.onload = () => {
                    if (request.signal.aborted) return;
                    const preview = frame.contentDocument;
                    const local = scope.querySelector('.grit-inline-tools')?.localImages;
                    for (const picture of preview.querySelectorAll('img[data-grit-inline]')) {
                        const key = picture.dataset.gritInline;
                        if (!/^[a-f0-9-]{36}$/.test(key)) continue;
                        const src = local?.get(key);
                        if (src?.startsWith('blob:')) picture.src = src;
                        const input = scope.querySelector('[data-inline-credit="' + key + '"]');
                        if (input) {
                            credits[key] = {text:input.value, html:''};
                            picture.dataset.gritDocImage = key;
                        }
                    }
                    const controls = new Map();
                    for (const picture of preview.querySelectorAll('img[data-grit-doc-image]')) {
                        const key = picture.dataset.gritDocImage;
                        if (!Object.hasOwn(credits, key)) continue;
                        let target = key === 'replacement' ? field('replacement_caption') :
                            scope.querySelector('[data-grit-image-caption="' + key + '"], [data-inline-credit="' + key + '"]');
                        if (!target && !id) {
                            target = document.createElement('input');
                            target.type = 'hidden';
                            target.name = key === 'replacement' ? 'replacement_caption' : 'image_captions[' + key + ']';
                            if (key !== 'replacement') target.dataset.gritImageCaption = key;
                            scope.append(target);
                        }
                        if (!target) continue;
                        const box = preview.createElement('span');
                        box.className = 'credit';
                        const label = preview.createElement('label');
                        label.textContent = key === featuredKey ? 'Featured image caption' : 'Image caption';
                        const editor = preview.createElement('input');
                        editor.value = credits[key].text;
                        editor.placeholder = picture.dataset.gritInline ? field('image_caption').value || 'Use default caption' : 'Add a caption';
                        label.append(editor);
                        box.append(label);
                        const sources = new DOMParser().parseFromString(credits[key].html, 'text/html');
                        for (const link of sources.querySelectorAll('a[href]')) {
                            const source = preview.createElement('small');
                            source.textContent = 'Linked credit · ' + link.getAttribute('href');
                            box.append(source);
                        }
                        const peers = controls.get(key) || [];
                        peers.push(editor);
                        controls.set(key, peers);
                        editor.addEventListener('input', () => {
                            target.value = editor.value;
                            target.dispatchEvent(new Event('input', {bubbles: true}));
                            for (const peer of peers) peer.value = editor.value;
                        });
                        editor.addEventListener('keydown', event => {
                            if (event.key === 'Enter') event.preventDefault();
                        });
                        (picture.closest('a') || picture).after(box);
                    }
                    window.gritPreviewMedia(frame);
                };
                frame.srcdoc = `<!doctype html><html lang="en"><head><meta charset="utf-8">
                    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data: blob: https:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
                    <meta name="referrer" content="no-referrer"><style>
                    body{margin:0;color:#172638;background:#fff;font:17px/1.65 Georgia,serif;overflow-wrap:anywhere}
                    article{max-width:720px;margin:auto;padding:24px}h1{font:700 clamp(26px,5vw,42px)/1.15 system-ui;margin:0 0 24px}
                    img{max-width:100%;height:auto}figure{margin:0 0 24px}figcaption{font-size:14px;color:#465771}
                    .credit{display:block;margin:6px 0 18px;font:13px/1.5 system-ui;color:#465771}
                    .credit input{display:block;box-sizing:border-box;width:100%;margin:4px 0;padding:8px 10px;border:1px solid #bdcbe5;border-radius:6px;font:italic 15px Georgia}
                    .credit small{display:block;color:#184bc6}
                    table{border-collapse:collapse;width:100%}td,th{border:1px solid #cbd5e1;padding:6px 10px;text-align:left}
                    th{background:#eef3fa}td p,th p{margin:0}a{color:#184bc6;text-decoration:underline}
                    </style></head><body>${article.outerHTML.replace('</article>', () => html + '</article>')}</body></html>`;
                status.textContent = '';
                frame.hidden = false;
            } catch (error) {
                if (!request.signal.aborted) status.textContent = error.message || 'Preview unavailable.';
            }
        });
    }
})();
