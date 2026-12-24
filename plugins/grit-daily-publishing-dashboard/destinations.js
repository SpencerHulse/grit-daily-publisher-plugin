(() => {
    function initialize(root) {
        for (const picker of root.querySelectorAll('[data-grit-destinations]')) {
            const checklist = picker.querySelector('[data-grit-outlets]');
            const count = picker.querySelector('[data-grit-outlet-count]');
            const outlets = Array.from(checklist.querySelectorAll('[data-grit-outlet]'), control => {
                const card = document.getElementById(control.getAttribute('aria-controls'));
                const account = card.querySelector('[data-grit-publishing-account]');
                const options = card.querySelector('.grit-destination-options');
                account.options[0].textContent = 'Choose a publishing account';
                account.required = !picker.closest('.grit-batch-article');
                control.checked = Boolean(account.value) || control.checked;
                return {control, card, account, options};
            });

            const search = checklist.querySelector('[data-find-outlets]');
            if (search) {
                search.hidden = outlets.length < 5;
                search.addEventListener('keydown',event => {
                    if (event.key==='Enter') event.preventDefault();
                });
                search.oninput = () => {
                    for (const {control} of outlets) {
                        const label = control.closest('label');
                        label.hidden = !control.checked && !label.textContent.toLowerCase().includes(search.value.trim().toLowerCase());
                    }
                };
            }
            const preview = picker.querySelector('[data-preview-outlet]');
            function update() {
                const previous = preview?.value;
                if (preview) preview.replaceChildren();
                let selected = 0;
                for (const {control, card, account, options} of outlets) {
                    if (control.checked) {
                        selected++;
                        if (preview) preview.add(new Option(card.querySelector('legend').textContent, card.dataset.gritGroup));
                        if (card.hidden && !account.value) {
                            options.open = true;
                        }
                        if (account.options.length === 2 && !account.value) {
                            account.selectedIndex = 1;
                            options.open = true;
                        }
                    }
                    card.hidden = !control.checked;
                    card.disabled = !control.checked;
                }
                if (preview) {
                    if ([...preview.options].some(o=>o.value===previous)) preview.value = previous;
                    preview.parentElement.hidden = selected < 2;
                }
                count.textContent = selected === 1 ? '1 outlet selected' : selected + ' outlets selected';
            }

            for (const {control, options, card} of outlets) {
                const overrides = card.querySelector('.grit-overrides');
                if (overrides) {
                    const fields = [...overrides.querySelectorAll('[name]')];
                    const summarize = () => {
                        const labels = fields.filter(f => f.tagName === 'SELECT' ? f.value === 'noindex' : f.value.trim())
                            .map(f => f.tagName === 'SELECT' ? 'noindex' : f.closest('label').querySelector('span').textContent.split(/ override| URL/)[0]);
                        overrides.querySelector('summary').textContent = labels.length ? 'Overrides · '+labels.join(', ') : 'Outlet overrides & SEO';
                    };
                    overrides.addEventListener('input',summarize);
                    overrides.addEventListener('change',summarize);
                    overrides.querySelector('button').onclick = () => {
                        fields.forEach(f => f.value = f.tagName === 'SELECT' ? 'index' : '');
                        overrides.dispatchEvent(new Event('change',{bubbles:true}));
                    };
                    summarize();
                }
                control.addEventListener('change', () => {
                    if (control.checked) options.open = true;
                    update();
                });
            }
            update();
            checklist.hidden = false;
            window.addEventListener('pageshow', update);
        }
    }
    initialize(document);
    document.addEventListener('grit:outlets-loaded', event => initialize(event.target));
})();
