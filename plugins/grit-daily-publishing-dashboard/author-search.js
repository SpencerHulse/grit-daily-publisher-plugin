(() => {
    const normalize = text => text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLocaleLowerCase();

    function initialize(root) {
        for (const card of root.querySelectorAll('.grit-destination, [data-grit-revision-author]')) {
            for (const search of card.querySelectorAll('[data-grit-category-search]')) {
                const input = search.querySelector('input');
                const options = [...search.parentElement.querySelectorAll('.grit-category-grid label')];
                search.hidden = false;
                input.addEventListener('keydown', event => {
                    if (event.key === 'Enter') event.preventDefault();
                });
                input.addEventListener('input', () => {
                    const term = normalize(input.value.trim());
                    for (const option of options) option.hidden = !normalize(option.textContent).includes(term);
                });
            }

            const picker = card.querySelector('[data-grit-author-search]');
            if (!picker) continue;
            const input = picker.querySelector('[data-grit-author-query]');
            const status = picker.querySelector('[data-grit-author-status]');
            const results = picker.querySelector('[data-grit-author-results]');
            const options = picker.querySelector('[data-grit-author-options]');
            const label = picker.querySelector('[data-grit-author-label]');
            const select = card.querySelector('[data-grit-author-select]');
            const account = card.querySelector('[data-grit-publishing-account]');
            const saved = Array.from(select.options, option => ({
                id: option.value, name: option.dataset.name || '', text: option.text, frequent: option.hasAttribute('data-frequent'),
            }));
            let timer;
            let pending;

            function close() {
                clearTimeout(timer);
                pending?.abort();
                results.hidden = true;
                input.setAttribute('aria-expanded', 'false');
                const chosen = select.selectedOptions[0];
                input.value = chosen?.value ? chosen.text : '';
            }

            function choose(entry) {
                let option = Array.from(select.options).find(item => item.value === entry.id);
                if (!option) {
                    option = new Option(entry.text, entry.id);
                    option.dataset.name = entry.name;
                    select.add(option);
                    saved.push(entry);
                }
                select.value = entry.id;
                label.value = entry.name;
                close();
            }

            function show(entries) {
                options.replaceChildren(...entries.map(entry => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.textContent = entry.text + (entry.frequent ? ' · Frequently used' : '');
                    button.addEventListener('click', () => choose(entry));
                    return button;
                }));
            }

            function filter(term) {
                clearTimeout(timer);
                pending?.abort();
                results.hidden = false;
                input.setAttribute('aria-expanded', 'true');
                const local = saved.filter(entry => !term || (entry.id && normalize(entry.text).includes(normalize(term))));
                show(local);
                status.textContent = '';
                if (term.length < 2 || !account.value) return;
                status.textContent = 'Searching the outlet…';
                timer = setTimeout(async () => {
                    const active = new AbortController();
                    pending = active;
                    try {
                        const response = await fetch(window.ajaxurl, {
                            method: 'POST',
                            signal: active.signal,
                            body: new URLSearchParams({
                                action: 'grit_search_authors', nonce: picker.dataset.nonce, account: account.value, search: term,
                            }),
                        });
                        const result = await response.json();
                        if (active.signal.aborted) return;
                        if (!result.success || !Array.isArray(result.data.items)) throw new Error();
                        const ids = new Set(local.map(entry => entry.id));
                        for (const {id, name} of result.data.items) {
                            const key = String(id);
                            if (!ids.has(key)) local.push({id: key, name, text: name + ' (#' + key + ')'});
                        }
                        show(local);
                        status.textContent = result.data.next_page ? 'Keep typing to narrow the results.' : (local.length ? '' : 'No matching authors.');
                    } catch {
                        if (!active.signal.aborted) status.textContent = 'Live search unavailable.';
                    }
                }, 250);
            }

            picker.hidden = false;
            select.closest('[data-grit-author-fallback]').hidden = true;
            label.value = select.selectedOptions[0]?.dataset.name || '';
            close();
            input.addEventListener('focus', () => {
                input.select();
                filter('');
            });
            input.addEventListener('click', () => {
                if (results.hidden) filter('');
            });
            input.addEventListener('input', () => filter(input.value.trim()));
            picker.addEventListener('focusout', event => {
                if (!picker.contains(event.relatedTarget)) close();
            });
            picker.addEventListener('keydown', event => {
                if (event.key === 'Escape' && !results.hidden) {
                    event.preventDefault();
                    if (event.target !== input) input.focus();
                    close();
                }
                if (event.target === input && (event.key === 'Enter' || event.key === 'ArrowDown')) {
                    event.preventDefault();
                    if (results.hidden) filter('');
                    options.querySelector('button')?.focus();
                }
            });
        }
    }
    initialize(document);
    document.addEventListener('grit:outlets-loaded', event => initialize(event.target));
})();
