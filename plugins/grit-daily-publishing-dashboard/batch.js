(() => {
    const cards = Array.from(document.querySelectorAll('.grit-batch-article'));
    if (!cards.length) return;

    const form = cards[0].closest('form');
    form.addEventListener('submit', event => {
        if (event.submitter?.name === 'discard') return;

        for (const card of cards) {
            const output = card.querySelector('[data-grit-destination-json]');
            if (!output) continue;
            const destinations = {};

            for (const outlet of card.querySelectorAll('.grit-destination:enabled')) {
                const settings = {include: '1'};
                for (const control of outlet.querySelectorAll('[name]:enabled')) {
                    if (control.type === 'checkbox' && !control.checked) continue;
                    const name = control.name.match(/\[([a-z_]+)\](\[\])?$/);
                    if (!name) continue;
                    if (name[2]) {
                        (settings[name[1]] ||= []).push(control.value);
                    } else {
                        settings[name[1]] = control.value;
                    }
                }
                destinations[outlet.dataset.gritGroup] = settings;
                outlet.disabled = true;
            }
            output.value = JSON.stringify(destinations);
        }
    });
})();
