const batchChoices = JSON.parse(document.getElementById('grit-batch-choices')?.textContent || '{}');

for (const card of document.querySelectorAll('.grit-batch-article')) {
    const account = card.querySelector('[data-grit-account]');
    const author = card.querySelector('[data-grit-author]');
    const categories = card.querySelector('[data-grit-category]');
    const status = card.querySelector('[data-grit-status]');
    const date = card.querySelector('[data-grit-date]');

    function fillChoices(authorValue = '', categoryValues = []) {
        const group = account.selectedOptions[0]?.dataset.group;
        const choices = batchChoices[group];
        author.replaceChildren(new Option('Use connected account', ''));
        categories.replaceChildren();
        for (const [value, label] of choices?.authors || []) {
            author.add(new Option(label, value, false, value === authorValue));
        }
        for (const [value, label] of choices?.categories || []) {
            categories.add(new Option(label, value, false, categoryValues.includes(value)));
        }
        categories.disabled = !categories.options.length;
    }

    function showDate() {
        date.hidden = status.value !== 'future';
    }

    fillChoices(author.dataset.value, JSON.parse(categories.dataset.values));
    showDate();
    account.addEventListener('change', () => fillChoices());
    status.addEventListener('change', showDate);
}
