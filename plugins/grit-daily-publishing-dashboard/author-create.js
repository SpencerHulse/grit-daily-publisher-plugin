(() => {
    const form = document.querySelector('.grit-author-form form');
    if (!form || !window.ajaxurl) return;
    const outlets = [...form.querySelectorAll('[data-grit-author-outlet]')];
    const status = form.querySelector('[data-grit-author-progress]');
    const submit = form.querySelector('[type="submit"]');

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (submit.disabled) return;
        const selected = outlets.filter(outlet => outlet.checked);
        if (!selected.length) {
            status.textContent = 'Choose at least one outlet.';
            outlets[0]?.focus();
            return;
        }

        const data = new FormData(form);
        for (const outlet of outlets) data.delete(outlet.name);
        const controls = [...form.querySelectorAll('input:enabled, textarea:enabled, select:enabled, button:enabled')];
        controls.forEach(control => { control.disabled = true; });
        let created = 0;
        try {
            for (const [index, outlet] of selected.entries()) {
                const result = outlet.closest('p').querySelector('[data-grit-author-result]');
                status.textContent = 'Creating author on ' + outlet.dataset.gritAuthorOutlet +
                    ' (' + (index + 1) + ' of ' + selected.length + ')…';
                result.textContent = 'Working…';
                data.set('outlet', outlet.value);
                try {
                    const response = await fetch(window.ajaxurl, {method: 'POST', body: data});
                    const payload = await response.json();
                    if (!response.ok || !payload.success) {
                        result.textContent = typeof payload.data === 'string' ? payload.data :
                            'Creation could not be confirmed. Check the destination’s Users page.';
                        continue;
                    }
                    result.textContent = payload.data;
                    outlet.checked = false;
                    created++;
                } catch {
                    result.textContent = 'Creation could not be confirmed. Check the destination’s Users page.';
                }
            }
            status.textContent = created + ' created, ' + (selected.length - created) + ' need attention.';
        } finally {
            controls.forEach(control => { control.disabled = false; });
        }
    });
})();
