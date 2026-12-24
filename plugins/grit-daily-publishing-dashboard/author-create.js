(() => {
    const form = document.querySelector('.grit-author-form form');
    if (!form || !window.ajaxurl) return;
    const display = form.elements.namedItem('name');
    const login = form.elements.namedItem('login');
    const email = form.elements.namedItem('email');
    if (display && login && email) {
        let autoLogin = !login.value, autoEmail = !email.value;
        function suggestEmail() {
            if (autoEmail) email.value = login.value.trim() ? login.value.trim()+'@placeholder.com' : '';
        }
        function suggestLogin() {
            if (autoLogin) login.value = display.value.normalize('NFKD').replace(/[\u0300-\u036f]/g,'')
                .toLowerCase().replace(/['’]/g,'').replace(/[^a-z0-9]+/g,'-').slice(0,60).replace(/^-|-$/g,'');
            suggestEmail();
        }
        display.addEventListener('input',suggestLogin);
        login.addEventListener('input',()=>{ autoLogin = !login.value; suggestEmail(); });
        email.addEventListener('input',()=>{ autoEmail = !email.value; });
        suggestLogin();
    }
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
