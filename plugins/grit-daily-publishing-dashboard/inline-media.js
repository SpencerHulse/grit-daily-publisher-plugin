(() => {
    const marker = /^grit-local-([a-f0-9-]{36})$/;
    const imageLimit = 5 * 1024 * 1024;

    for (const tools of document.querySelectorAll('.grit-inline-tools')) {
        const form = tools.closest('form');
        const textarea = document.getElementById(tools.dataset.gritEditor);
        const picker = tools.querySelector('[data-grit-image-file]');
        const button = tools.querySelector('[data-grit-insert-image]');
        const status = tools.querySelector('[data-grit-inline-status]');
        const references = form.elements.inline_refs;
        const images = new Map();
        let selection;
        let uploading = false;
        let ready = false;
        const editor = () => window.tinymce?.get(textarea.id);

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
            img.alt = '';
            images.set(id, file);
            const visual = editor();
            if (visual && !visual.isHidden()) {
                visual.focus();
                visual.selection.moveToBookmark(selection);
                visual.insertContent(img.outerHTML);
            } else {
                textarea.setRangeText(img.outerHTML, selection, selection, 'end');
                textarea.focus();
            }
            if (form.elements.replace_body) form.elements.replace_body.checked = true;
            status.textContent = 'Image inserted. It will upload when you queue the article.';
        });

        form.addEventListener('submit', async (event) => {
            const documentFile = form.elements.document?.files[0];
            if (documentFile && /\.docx$/i.test(documentFile.name)) return;
            if (ready || (form.elements.replace_body && !form.elements.replace_body.checked)) return;
            const visual = editor();
            const content = visual && !visual.isHidden() ? visual.getContent() : textarea.value;
            const html = new DOMParser().parseFromString(content, 'text/html');
            const selectedImages = new Map();
            for (const img of html.querySelectorAll('img')) {
                for (const cls of img.classList) {
                    const item = cls.match(marker);
                    if (item && images.has(item[1])) selectedImages.set(item[1], [images.get(item[1]), img.getAttribute('alt') || '']);
                }
            }
            if (!selectedImages.size) return;
            event.preventDefault();
            if (uploading) return;
            const destinations = form.elements.destination ? [form.elements.destination.value] :
                Array.from(form.querySelectorAll('select[name$="[account]"]:enabled'), select => select.value).filter(Boolean);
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
                const refs = {};
                for (const [id, [file, alt]] of selectedImages) {
                    status.textContent = 'Uploading ' + file.name + ' to the selected destinations…';
                    const digest = await crypto.subtle.digest('SHA-256', await file.arrayBuffer());
                    const sha256 = Array.from(new Uint8Array(digest), n => n.toString(16).padStart(2, '0')).join('');
                    await Promise.all([...new Set(destinations)].map(async destination => {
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
                ready = true;
                form.requestSubmit(event.submitter || undefined);
            } catch (error) {
                status.textContent = 'Inline image upload failed. ' + error.message;
            } finally {
                uploading = false;
                button.disabled = false;
            }
        });
    }
})();
