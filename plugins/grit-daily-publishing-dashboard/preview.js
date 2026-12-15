(() => {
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

    for (const button of document.querySelectorAll('[data-grit-preview]')) {
        button.addEventListener('click', async () => {
            const id = button.dataset.gritPreview;
            const scope = button.closest(id ? '.grit-batch-article' : 'form');
            const prefix = id ? 'articles[' + id + ']' : '';
            const field = name => scope.querySelector('[name="' + (id ? prefix + '[' + name + ']' : name) + '"]');
            if (!id) window.tinymce?.get('grit_content')?.save();
            const image = scope.querySelector('[name="' + (id ? 'images[' + id + ']' : 'image') + '"]');
            const data = new FormData();
            for (const [name, value] of Object.entries({
                action: 'grit_article_preview', nonce: dialog.dataset.nonce, record: id || '',
                title: field('title').value, body: field(id ? 'body' : 'content').value,
                caption: field('image_caption').value,
            })) data.set(name, value);
            if (image?.files[0]) data.set('preview_image[0]', image.files[0]);
            if (id) {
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
                const {title, image, caption, html} = result.data;
                const heading = document.createElement('h1');
                heading.textContent = title || 'Untitled article';
                article.append(heading);
                if (image) {
                    const figure = document.createElement('figure');
                    const picture = document.createElement('img');
                    picture.src = image;
                    picture.alt = '';
                    figure.append(picture);
                    if (caption) {
                        const credit = document.createElement('figcaption');
                        credit.textContent = caption;
                        figure.append(credit);
                    }
                    article.append(figure);
                }

                frame.srcdoc = `<!doctype html><html lang="en"><head><meta charset="utf-8">
                    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data: https:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
                    <meta name="referrer" content="no-referrer"><style>
                    body{margin:0;color:#172638;background:#fff;font:17px/1.65 Georgia,serif;overflow-wrap:anywhere}
                    article{max-width:720px;margin:auto;padding:24px}h1{font:700 clamp(26px,5vw,42px)/1.15 system-ui;margin:0 0 24px}
                    img{max-width:100%;height:auto}figure{margin:0 0 24px}figcaption{font-size:14px;color:#465771}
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
