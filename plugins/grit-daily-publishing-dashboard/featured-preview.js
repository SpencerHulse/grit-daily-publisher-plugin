(() => {
function mount(root) {
    for (const panel of root.querySelectorAll('.grit-featured-preview')) {
        if (panel.dataset.mounted) continue;
        panel.dataset.mounted = '1';
        const scope = panel.closest('.grit-batch-article, [data-bulk-card], form');
        const upload = scope.querySelector('input[name="image"], input[name^="images["]');
        const doc = scope.querySelector('input[name="document"]');
        const status = panel.querySelector('[role="status"]');
        const {record, destination, media, nonce} = panel.dataset;
        let saved = panel.dataset.saved;
        let request;
        let localUrl;

        async function refresh() {
            request?.abort();
            request = new AbortController();
            const {signal} = request;
            if (localUrl) URL.revokeObjectURL(localUrl);
            panel.querySelector('img')?.remove();
            const file = upload?.files[0];
            const word = doc?.files[0];
            const imported = Number(record) || /\.docx$/i.test(word?.name || '');
            const remote = Number(media);
            const label = file ? file.name : remote ? 'Current outlet image' : imported ? 'First document image' : 'Saved image';
            status.textContent = 'Loading preview…';
            let url = saved;
            try {
                if (file) {
                    url = localUrl = URL.createObjectURL(file);
                } else if (!url && (remote || imported)) {
                    const data = new FormData();
                    data.set('action', remote ? 'grit_featured_media' : 'grit_article_preview');
                    data.set('nonce', nonce);
                    if (remote) {
                        data.set('destination', destination);
                        data.set('media', media);
                    } else {
                        data.set('record', record);
                        data.set('featured_only', '1');
                        if (word) data.set('preview_document[0]', word);
                    }
                    const response = await fetch(window.ajaxurl, {method: 'POST', body: data, signal});
                    const result = await response.json();
                    if (signal.aborted) return;
                    if (!result.success) throw new Error();
                    url = saved = result.data.image;
                }
                if (url === 'error') throw new Error();
                if (!url) {
                    status.textContent = 'No featured image selected.';
                    return;
                }
                const image = new Image();
                image.alt = 'Featured image preview';
                image.referrerPolicy = 'no-referrer';
                image.src = url;
                await image.decode();
                if (signal.aborted) return;
                panel.prepend(image);
                status.textContent = label + ' · ' + image.naturalWidth + ' × ' + image.naturalHeight + ' px';
            } catch {
                if (!signal.aborted) status.textContent = !file && remote ?
                    'Featured image set. Preview unavailable.' : 'Preview unavailable. Check the image or document.';
            }
        }

        scope.addEventListener('grit:dispose', () => {
            request?.abort();
            if (localUrl) URL.revokeObjectURL(localUrl);
        });
        upload?.addEventListener('change', refresh);
        doc?.addEventListener('change', () => {
            saved = '';
            refresh();
        });
        if (Number(record) && window.IntersectionObserver) {
            const observer = new IntersectionObserver(entries => {
                if (!entries.some(entry => entry.isIntersecting)) return;
                observer.disconnect();
                refresh();
            }, {rootMargin: '200px'});
            observer.observe(panel);
        } else {
            refresh();
        }
    }
}
mount(document);
document.addEventListener('grit:bulk-open', event => mount(event.target));
})();
