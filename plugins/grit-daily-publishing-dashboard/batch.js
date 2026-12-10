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

(async () => {
    const panel = document.querySelector('[data-grit-auto-send]');
    if (!panel) return;
    const deliveries = JSON.parse(panel.dataset.gritAutoSend);
    const status = panel.querySelector('[role="status"]');
    let sent = 0;
    let review = 0;
    for (const [index, delivery] of deliveries.entries()) {
        status.textContent = 'Sending ' + (index + 1) + ' of ' + deliveries.length + '…';
        try {
            const response = await fetch(window.ajaxurl, {
                method: 'POST',
                body: new URLSearchParams({action: 'grit_send_queued_delivery', nonce: panel.dataset.nonce, ...delivery}),
            });
            const result = await response.json();
            if (result.success && result.data.state === 'sent') sent++;
            if (result.success && result.data.state === 'review') review++;
        } catch {
            // The scheduled queue continues processing if this request is interrupted.
        }
    }
    try {
        const response = await fetch(window.ajaxurl, {
            method: 'POST',
            body: new URLSearchParams({action: 'grit_submission_history', nonce: panel.dataset.nonce}),
        });
        const result = await response.json();
        const history = document.querySelector('#grit-history');
        if (result.success && history) history.outerHTML = result.data.html;
    } catch {
        // Reloading the page also refreshes the saved submission results.
    }
    const remaining = deliveries.length - sent - review;
    status.textContent = sent + ' sent, ' + review + ' need review, ' + remaining + ' to check in Recent submissions.';
})();

(() => {
    if (!document.querySelector('#grit-history')) return;

    async function checkAppleNews() {
        const history = document.querySelector('#grit-history');
        if (!document.hidden && history) {
            const pending = [...history.querySelectorAll('[data-grit-apple-news-pending]')];
            for (const row of pending) {
                try {
                    const response = await fetch(window.ajaxurl, {
                        method: 'POST',
                        body: new URLSearchParams({
                            action: 'grit_refresh_publication', nonce: history.dataset.gritAppleNewsNonce,
                            record: row.dataset.record, destination: row.dataset.destination, apple_news_only: '1',
                        }),
                    });
                    const result = await response.json();
                    const url = result.success && result.data.apple_news_url;
                    if (!url || new URL(url).protocol !== 'https:') continue;

                    const link = document.createElement('a');
                    link.href = url;
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer';
                    link.textContent = 'Apple News';
                    row.replaceWith(link);
                } catch {
                    // Check again while the submission screen is open.
                }
            }
        }
        setTimeout(checkAppleNews, 60_000);
    }

    checkAppleNews();
})();
