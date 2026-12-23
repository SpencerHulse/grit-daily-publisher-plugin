(() => {
    const marker = /^grit-local-([a-f0-9-]{36})$/;
    const imageLimit = 5 * 1024 * 1024;

    for (const tools of document.querySelectorAll('.grit-inline-tools')) {
        const form = tools.closest('form');
        const card = tools.closest('.grit-batch-article');
        const panel = tools.closest('.grit-body-editor');
        const textarea = panel ? panel.querySelector('textarea[name]') : document.getElementById(tools.dataset.gritEditor);
        const picker = tools.querySelector('[data-grit-image-file]');
        const button = tools.querySelector('[data-grit-insert-image]');
        const status = tools.querySelector('[data-grit-inline-status]');
        const references = tools.querySelector('input[type="hidden"]');
        const images = new Map();
        tools.localImages = new Map();
        let selection;
        let uploading = false;
        let refs = {};
        try { refs = JSON.parse(references.value || '{}') || {}; } catch { references.value = ''; }
        const editor = () => (!panel || textarea.hidden) && window.tinymce?.get(tools.dataset.gritEditor);

        const replaceBody = form.elements.replace_body;
        if (replaceBody) {
            textarea.addEventListener('input', () => {
                replaceBody.checked = true;
            });
            form.addEventListener('submit', () => {
                const visual = editor();
                if (visual && !visual.isHidden() && visual.isDirty()) {
                    replaceBody.checked = true;
                }
            }, true);
        }

        button.addEventListener('click', () => {
            const visual = editor();
            selection = visual && !visual.isHidden() ? visual.selection.getBookmark() : textarea.selectionStart;
            picker.click();
        });

        picker.addEventListener('change', async () => {
            let file = picker.files[0];
            picker.value = '';
            if (!file) return;
            if (!['image/jpeg', 'image/png', 'image/gif', 'image/webp'].includes(file.type) || file.size > 20 * 1024 * 1024 || !file.size) {
                status.textContent = 'Choose a JPEG, PNG, GIF, or WebP image up to 20 MB.';
                return;
            }
            if (!window.crypto?.randomUUID || !window.crypto?.subtle) {
                status.textContent = 'Open the dashboard over HTTPS to insert local images.';
                return;
            }
            button.disabled = true;
            let bitmap;
            try {
                bitmap = await createImageBitmap(file);
                const scale = 1500 / Math.max(bitmap.width, bitmap.height);
                if (scale < 1) {
                    const canvas = document.createElement('canvas');
                    canvas.width = Math.max(1, Math.round(bitmap.width * scale));
                    canvas.height = Math.max(1, Math.round(bitmap.height * scale));
                    canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
                    const blob = await new Promise(resolve => canvas.toBlob(resolve, file.type, 0.9));
                    if (!blob) throw new Error();
                    const name = blob.type === file.type ? file.name : file.name + '.png';
                    file = new File([blob], name, {type: blob.type});
                }
            } catch {
                status.textContent = 'Could not resize this image. Try a different file.';
                return;
            } finally {
                bitmap?.close();
                button.disabled = false;
            }
            if (file.size > imageLimit) {
                status.textContent = 'This image still exceeds 5 MB after resizing.';
                return;
            }
            const id = crypto.randomUUID();
            const img = document.createElement('img');
            img.className = 'grit-local-' + id;
            img.src = URL.createObjectURL(file);
            tools.localImages.set(id, img.src);
            img.alt = '';
            images.set(id, file);
            if (card) {
                const row = document.createElement('label');
                row.className = 'grit-field';
                const thumb = document.createElement('img');
                thumb.src = img.src;
                thumb.alt = '';
                thumb.style.cssText = 'width:56px;height:42px;object-fit:contain;vertical-align:middle;margin-right:8px';
                const credit = document.createElement('input');
                credit.type = 'text';
                credit.dataset.inlineCredit = id;
                credit.name = references.name.replace('[inline_refs]', '[inline_credits][' + id + ']');
                credit.placeholder = 'Use default caption';
                row.append(thumb, 'Image credit · ' + file.name, credit);
                tools.append(row);
                const sync = () => {
                    row.hidden = !textarea.value.includes('grit-local-' + id);
                    credit.disabled = row.hidden;
                };
                textarea.addEventListener('input', sync);
            }
            const visual = editor();
            if (visual && !visual.isHidden()) {
                visual.focus();
                visual.selection.moveToBookmark(selection);
                visual.insertContent(img.outerHTML);
            } else {
                textarea.setRangeText(img.outerHTML, selection, selection, 'end');
                textarea.focus();
            }
            panel?.dispatchEvent(new Event('grit:sync'));
            textarea.dispatchEvent(new Event('input', {bubbles:true}));
            if (form.elements.replace_body) form.elements.replace_body.checked = true;
            status.textContent = 'Image inserted. It will upload when you queue the article.';
        });

        form.addEventListener('submit', async (event) => {
            if (event.submitter?.name === 'discard' || (card && !card.querySelector('[name$="[selected]"]')?.checked)) return;
            if (uploading || button.disabled) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
            }
            const documentFile = form.elements.document?.files[0];
            if (documentFile && /\.docx$/i.test(documentFile.name)) return;
            if (form.elements.replace_body && !form.elements.replace_body.checked) return;
            const visual = editor();
            const content = visual && !visual.isHidden() ? visual.getContent() : textarea.value;
            if (!content.includes('grit-local-')) return;
            const html = new DOMParser().parseFromString(content, 'text/html');
            const selectedImages = new Map();
            for (const img of html.querySelectorAll('img')) {
                for (const cls of img.classList) {
                    const item = cls.match(marker);
                    if (item && images.has(item[1])) selectedImages.set(item[1], [images.get(item[1]), img.getAttribute('alt') || '']);
                }
            }
            if (!selectedImages.size) return;
            if (card && !card.querySelector('select[name$="[account]"]:enabled')) {
                event.preventDefault();
                event.stopImmediatePropagation();
                alert('Select an outlet for the article with inline images before submitting.');
                return;
            }
            const destinations = form.elements.destination ? [form.elements.destination.value] :
                Array.from((card || form).querySelectorAll('select[name$="[account]"]:enabled'), select => select.value).filter(Boolean);
            // Resume through the same form after each card, before batch.js disables outlet fields.
            if (destinations.length && destinations.every(site => [...selectedImages.keys()].every(id => refs[site]?.[id]))) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            if (!destinations.length) {
                status.textContent = 'Choose a destination before uploading inline images.';
                return;
            }
            const size = [...selectedImages.values()].reduce((total, [file]) => total + file.size, 0);
            if (selectedImages.size > 25 || size > 15 * 1024 * 1024) {
                status.textContent = 'Use up to 25 inline images totaling no more than 15 MB per article.';
                return;
            }
            uploading = true;
            button.disabled = true;
            try {

                for (const [id, [file, alt]] of selectedImages) {
                    status.textContent = 'Uploading ' + file.name + ' to the selected destinations…';
                    const digest = await crypto.subtle.digest('SHA-256', await file.arrayBuffer());
                    const sha256 = Array.from(new Uint8Array(digest), n => n.toString(16).padStart(2, '0')).join('');
                    await Promise.all([...new Set(destinations)].map(async destination => {
                        if (refs[destination]?.[id]) return;
                        const response = await fetch(window.ajaxurl, {
                            method: 'POST',
                            body: new URLSearchParams({
                                action: 'grit_inline_ticket', nonce: tools.dataset.gritNonce, destination,
                                origin: window.location.origin, id, sha256, size: file.size,
                            }),
                        });
                        const result = await response.json();
                        if (!result.success) throw new Error(typeof result.data === 'string' ? result.data : 'Could not authorize the destination upload.');
                        const body = new FormData();
                        body.append('ticket', result.data.ticket);
                        body.append('alt', alt);
                        body.append('file', file);
                        const uploaded = await fetch(result.data.upload_url, {method: 'POST', body, credentials: 'omit', redirect: 'error'});
                        const uploadedData = await uploaded.json();
                        if (!uploaded.ok || uploadedData.reference !== result.data.reference) {
                            throw new Error(uploadedData.message || 'The destination did not confirm the upload.');
                        }
                        (refs[destination] ||= {})[id] = uploadedData.reference;
                    }));
                }
                references.value = JSON.stringify(refs);
                uploading = false;
                button.disabled = false;
                status.textContent = 'Inline images uploaded.';
                form.requestSubmit(event.submitter || undefined);
            } catch (error) {
                status.textContent = 'Inline image upload failed. ' + error.message;
                if (card) alert(status.textContent);
            } finally {
                uploading = false;
                button.disabled = false;
            }
        }, !!card);
    }
})();
