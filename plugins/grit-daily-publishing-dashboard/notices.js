(() => {
    const root = document.querySelector('.grit-notices')?.parentElement;
    if (!root) return;
    root.addEventListener('submit', async event => {
        const form = event.target;
        const panel = form.closest('.grit-notices');
        const button = event.submitter;
        if (!panel || !button) return;
        event.preventDefault();
        if (form.getAttribute('aria-busy') === 'true') return;
        const data = new FormData(form);
        data.set(button.name, button.value);
        data.set('refresh', '1');
        const index = [...form.querySelectorAll('button')].indexOf(button);
        form.setAttribute('aria-busy','true');
        form.querySelectorAll('button').forEach(el => el.disabled = true);
        try {
            const response = await fetch(form.getAttribute('action'), {method:'POST', body:data});
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error();
            panel.outerHTML = result.data;
            const next = root.querySelector('.grit-notices');
            (next?.querySelectorAll('button')[index] || next?.querySelector('summary') || root.querySelector('.grit-nav a'))?.focus({preventScroll:true});
        } catch {
            form.removeAttribute('aria-busy');
            form.querySelectorAll('button').forEach(el => el.disabled = false);
            form.querySelector('[role=status]').textContent = 'Could not confirm this check. Please try again.';
            button.focus();
        }
    });
})();
