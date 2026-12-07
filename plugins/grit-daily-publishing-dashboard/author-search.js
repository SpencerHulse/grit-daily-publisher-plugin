(() => {
    const normalize = text => text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLocaleLowerCase();

    for (const card of document.querySelectorAll('.grit-batch-article .grit-destination')) {
        const search = card.querySelector('[data-grit-author-search]');
        if (!search) continue;

        const input = search.querySelector('[data-grit-author-query]');
        const status = search.querySelector('[data-grit-author-status]');
        const select = card.querySelector('[data-grit-author-select]');
        const account = card.querySelector('[data-grit-publishing-account]');
        const nonce = card.closest('.grit-batch-article').querySelector('[data-grit-author-nonce]').dataset.gritAuthorNonce;
        const saved = new Map(Array.from(select.options, option => [option.value, option.text]));
        let timer;
        let pending;

        function showOptions(entries) {
            const current = select.selectedOptions[0];
            const options = new Map([['', saved.get('')]]);
            if (current?.value) options.set(current.value, current.text);
            for (const [id, name] of entries) options.set(id, name);
            const chosen = current?.value || '';
            select.replaceChildren(...Array.from(options, ([id, name]) => new Option(name, id, false, id === chosen)));
        }

        function filter() {
            clearTimeout(timer);
            pending?.abort();
            const term = input.value.trim();
            const local = new Map([...saved].filter(([id, name]) => id && normalize(name).includes(normalize(term))));
            showOptions(local);
            if (!term) {
                status.textContent = '';
                return;
            }
            if (term.length < 2 || !account.value) {
                status.textContent = 'Enter at least two characters and choose an account to search the outlet.';
                return;
            }
            status.textContent = 'Searching the outlet…';

            timer = setTimeout(async () => {
                const active = new AbortController();
                pending = active;
                try {
                    const response = await fetch(window.ajaxurl, {
                        method: 'POST',
                        signal: active.signal,
                        body: new URLSearchParams({
                            action: 'grit_search_authors', nonce, account: account.value, search: term,
                        }),
                    });
                    const result = await response.json();
                    if (active.signal.aborted) return;
                    if (!result.success || !Array.isArray(result.data.items)) {
                        throw new Error('Search unavailable.');
                    }
                    for (const {id, name} of result.data.items) {
                        const key = String(id);
                        if (!local.has(key)) local.set(key, name + ' (#' + key + ')');
                    }
                    showOptions(local);
                    status.textContent = result.data.next_page
                        ? 'More authors match. Keep typing to narrow the results.'
                        : local.size ? local.size + ' matching authors.' : 'No matching authors.';
                } catch (error) {
                    if (active.signal.aborted) return;
                    status.textContent = 'Live search unavailable. Saved matches are still available.';
                }
            }, 250);
        }

        search.hidden = false;
        input.addEventListener('input', filter);
        input.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                select.focus();
            }
        });
        account.addEventListener('change', filter);
    }
})();
