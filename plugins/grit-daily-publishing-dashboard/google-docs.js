(() => {
    const form = document.querySelector('[data-grit-google-docs]');
    if (!form) return;
    const button = form.querySelector('button');
    const review = form.querySelector('[data-grit-google-review]');
    const status = form.querySelector('[data-grit-google-status]');
    const errors = form.querySelector('[data-grit-google-errors]');
    form.hidden = false;
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (button.disabled) return;
        const links = [...new Set(form.elements.links.value.split(/\r?\n/).map(link => link.trim()).filter(Boolean))];
        errors.replaceChildren();
        if (!links.length || links.length > Number(form.dataset.gritLimit)) {
            status.textContent = 'Enter up to ' + form.dataset.gritLimit + ' Google Docs links.';
            return;
        }
        button.disabled = true;
        const failed = [];
        for (const [index, link] of links.entries()) {
            status.textContent = 'Importing ' + (index + 1) + ' of ' + links.length + ' documents…';
            try {
                const response = await fetch(window.ajaxurl, {
                    method: 'POST', body: new URLSearchParams({action: 'grit_import_google_doc', nonce: form.dataset.gritNonce, link,
                        caption_next_line: form.elements.caption_next_line?.checked ? '1' : '0'}),
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(typeof result.data === 'string' ? result.data : 'The import failed.');
                }
            } catch (error) {
                failed.push(link);
                const line = document.createElement('li');
                line.textContent = 'Link ' + (index + 1) + ': ' + error.message;
                errors.append(line);
            }
        }
        const count = links.length - failed.length;
        status.textContent = count + ' document(s) ready for review.';
        form.dataset.gritLimit = String(Number(form.dataset.gritLimit) - count);
        form.elements.links.value = failed.join('\n');
        if (count) review.hidden = false;
        if (!failed.length) {
            window.location.reload();
            return;
        }
        button.disabled = Number(form.dataset.gritLimit) < 1;
    });
})();
