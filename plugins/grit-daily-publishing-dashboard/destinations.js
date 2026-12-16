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

            function update() {
                let selected = 0;
                for (const {control, card, account, options} of outlets) {
                    if (control.checked) {
                        selected++;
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
                count.textContent = selected === 1 ? '1 outlet selected' : selected + ' outlets selected';
            }

            for (const {control, options} of outlets) {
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
