(async () => {
    const calendar = document.querySelector('[data-grit-calendar]');
    if (!calendar) return;
    const outlets = Array.from(calendar.closest('section').querySelectorAll('[data-grit-calendar-outlet]:checked'));
    const status = calendar.querySelector('[data-grit-calendar-status]');
    const errors = calendar.querySelector('[data-grit-calendar-errors]');
    const days = new Map(Array.from(calendar.querySelectorAll('[data-day]'), day => [Number(day.dataset.day), day]));
    let completed = 0;
    let failures = 0;
    let count = 0;
    status.dataset.state = 'working';

    async function loadOutlets() {
        while (outlets.length) {
            const outlet = outlets.shift();
            const label = outlet.closest('label').textContent.trim();
            const seen = new Set();
            let page = 1;
            try {
                while (page) {
                    const response = await fetch(window.ajaxurl, {
                        method: 'POST',
                        body: new URLSearchParams({
                            action: 'grit_calendar_outlet', nonce: calendar.dataset.nonce,
                            month: calendar.dataset.month, outlet: outlet.value, posts_page: page,
                        }),
                    });
                    const payload = await response.json();
                    if (!response.ok || !payload.success) {
                        throw new Error(typeof payload.data === 'string' ? payload.data : 'Could not load the schedule.');
                    }
                    for (const event of payload.data.events) {
                        const day = days.get(event.day);
                        if (!day || seen.has(event.id)) continue;
                        seen.add(event.id);
                        day.classList.remove('grit-calendar-day-empty');
                        const entry = document.createElement('div');
                        entry.className = 'grit-calendar-event';
                        entry.dataset.time = event.stamp;
                        const detail = document.createElement('small');
                        detail.textContent = event.time + ' · ' + label;
                        const title = document.createElement(event.url ? 'a' : 'span');
                        if (event.url) title.href = event.url;
                        title.textContent = event.title;
                        const manage = document.createElement('a');
                        manage.href = event.manage;
                        manage.textContent = 'Change status or trash';
                        manage.className = 'grit-calendar-manage';
                        entry.append(detail, title, manage);
                        const later = Array.from(day.querySelectorAll('.grit-calendar-event'))
                            .find(existing => Number(existing.dataset.time) > event.stamp);
                        day.insertBefore(entry, later || null);
                        count++;
                    }
                    page = payload.data.next;
                }
            } catch (error) {
                failures++;
                const item = document.createElement('li');
                item.textContent = label + ' · ' + error.message;
                errors.append(item);
            }
            completed++;
            status.textContent = completed + ' outlets checked · ' + count + ' scheduled posts found';
        }
    }

    await Promise.all(Array.from({length: Math.min(3, outlets.length)}, loadOutlets));
    if (failures) {
        status.dataset.state = 'attention';
        status.textContent = count + ' scheduled posts shown · Schedule incomplete for ' + failures + (failures === 1 ? ' outlet' : ' outlets');
    } else {
        delete status.dataset.state;
        status.textContent = count ? count + (count === 1 ? ' scheduled post' : ' scheduled posts') : 'No scheduled posts this month.';
    }
})();
