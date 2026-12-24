(() => {
    const config = window.gritWorkspace;
    if (!config) return;
    async function call(action, args = {}) {
        const response = await fetch(window.ajaxurl, {method:'POST', body:new URLSearchParams({action, nonce:config.nonce, ...args})});
        const result = await response.json();
        if (!result.success) throw new Error(result.data || 'Reload the dashboard and try again.');
        return result.data;
    }

    document.querySelector('[data-check-sites]')?.addEventListener('click', async event => {
        const button = event.currentTarget;
        button.disabled = true;
        for (const item of document.querySelectorAll('[data-health]')) {
            item.textContent = 'Checking…';
            try { item.textContent = await call('grit_health', {account:item.dataset.health}); }
            catch (error) { item.textContent = error.message; }
        }
        button.disabled = false;
    });
    document.querySelectorAll('[data-verify]').forEach(button => button.addEventListener('click', async () => {
        const status = button.nextElementSibling;
        status.textContent = 'Checking…';
        button.disabled = true;
        try { status.textContent = await call('grit_verify_live', {account:button.dataset.account, record:button.dataset.verify}); }
        catch (error) { status.textContent = error.message; }
        button.disabled = false;
    }));

    const bars = [...document.querySelectorAll('[data-work]')];
    const prefix = 'grit-work:' + config.scope + ':';
    try {
        for (const id of config.sent || []) sessionStorage.removeItem(prefix + id);
        const sent = sessionStorage.getItem(prefix + 'submitted');
        if (sent && config.sent?.length && !document.querySelector('[data-work="0"]')) {
            if (sessionStorage.getItem(prefix + '0') === sent) sessionStorage.removeItem(prefix + '0');
            sessionStorage.removeItem(prefix + 'submitted');
        }
    } catch {}
    const refreshMenus = () => bars.forEach(bar => {
        const menu = bar.querySelector('select');
        menu.length = 1;
        for (const name of Object.keys(config.presets)) menu.add(new Option(name, name));
    });
    refreshMenus();
    const forms = new Map();
    for (const bar of bars) {
        const id = Number(bar.dataset.work);
        const key = prefix + id;
        const form = bar.closest('form');
        const card = bar.closest('.grit-batch-article') || form;
        const status = bar.querySelector('small');
        const root = id ? 'articles[' + id + ']' : '';
        const field = name => card.querySelector('[name="' + (id ? root + '[' + name + ']' : name) + '"]');
        const editor = () => window.tinymce?.get(id ? 'grit_visual_' + id : 'grit_content');
        const body = field(id ? 'body' : 'content');
        const menu = bar.querySelector('select');
        const restore = bar.querySelector('[data-restore]');
        const clear = bar.querySelector('[data-clear]');
        const outlets = () => [...card.querySelectorAll('[data-grit-group]')];
        const control = node => card.querySelector('[aria-controls="' + node.id + '"][data-grit-outlet]');
        const changed = node => node.dispatchEvent(new Event('change', {bubbles:true}));
        let timer;
        const read = () => {
            const result = {outlets:{}, fields:{}};
            const visual = editor();
            for (const el of card.querySelectorAll('input[name],textarea[name],select[name]')) {
                if (el.closest('[data-grit-group]') || el.type === 'file' || el.type === 'hidden' || el.closest('.grit-sheet-email')) continue;
                if (id && !el.name.startsWith(root)) continue;
                result.fields[el.name] = el.type === 'checkbox' ? el.checked : el.value;
            }
            if (visual && !visual.isHidden() && (!id || body.hidden)) result.fields[body.name] = visual.getContent();
            for (const node of outlets()) {
                if (!control(node)?.checked) continue;
                const data = {categories:[]};
                for (const el of node.querySelectorAll('[name]')) {
                    const name = el.name.match(/\[([a-z_]+)\](?:\[\])?$/)?.[1];
                    if (name === 'categories') {
                        if (el.checked) data.categories.push(el.value);
                    } else if (name) data[name] = el.value;
                }
                result.outlets[node.dataset.gritGroup] = data;
            }
            return result;
        };
        function apply(data, full = false) {
            if (card.querySelector('[data-grit-load-outlets]')) {
                status.textContent = 'Wait for the outlet settings to load first.';
                return;
            }
            const missing = new Set(Object.keys(data.outlets));
            if (full) {
                for (const el of card.querySelectorAll('input[name],textarea[name],select[name]')) {
                    if (el.type === 'hidden' || el.type === 'file' || !Object.hasOwn(data.fields, el.name)) continue;
                    if (el.type === 'checkbox') el.checked = data.fields[el.name];
                    else el.value = data.fields[el.name];
                }
                const visual = editor();
                if (visual && (!id || body.hidden)) visual.setContent(body.value);
            } else {
                field('tags').value = data.tags || '';
                field('closing').value = data.closing || '';
            }
            field('closing').dispatchEvent(new Event('grit-refresh'));
            field('closing').closest('p').hidden = !field('closing').value;
            for (const node of outlets()) {
                const group = node.dataset.gritGroup;
                const saved = data.outlets[group];
                const check = control(node);
                if (!check) continue;
                check.checked = !!saved;
                changed(check);
                if (!saved) continue;
                missing.delete(group);
                const remaining = new Set(saved.categories || []);
                for (const el of node.querySelectorAll('[name]')) {
                    const name = el.name.match(/\[([a-z_]+)\](?:\[\])?$/)?.[1];
                    if (name === 'categories') {
                        el.checked = remaining.delete(el.value);
                    } else if (name && Object.hasOwn(saved,name)) {
                        if (name === 'author' && saved.author && ![...el.options].some(o => o.value === saved.author)) {
                            el.add(new Option((saved.author_label || 'Author') + ' (#' + saved.author + ')',saved.author));
                        }
                        el.value = saved[name];
                        if (name === 'account' && !el.value) missing.add(group);
                    }
                }
                const overrides = node.querySelector('.grit-overrides');
                if (overrides) changed(overrides);
                const input = node.querySelector('[data-grit-author-query]');
                const author = node.querySelector('[data-grit-author-select]');
                if (input) input.value = author.value ? author.selectedOptions[0].text : '';
                if (remaining.size) missing.add(group);
            }
            changed(field('tags'));
            status.textContent = missing.size ? 'Some outlets, accounts or categories are unavailable. Review your choices.' :
                full ? 'Restored. Reselect any local files and inline images.' : 'Routing applied. Review dates and status before submitting.';
        }
        let blocked = false;
        function persist() {
            clearTimeout(timer);
            timer = null;
            if (blocked || card.querySelector('[data-grit-load-outlets]')) return;
            try {
                sessionStorage.setItem(key, JSON.stringify({...read(), at:Date.now()}));
                clear.hidden = false;
                status.textContent = 'Saved in this tab · ' + new Date().toLocaleTimeString() + ' · Files excluded';
            } catch { status.textContent = 'Browser storage is full or unavailable. Save your work before leaving.'; }
        }
        function dirty() {
            clearTimeout(timer);
            timer = setTimeout(persist, 800);
        }
        try {
            const saved = JSON.parse(sessionStorage.getItem(key));
            if (saved) {
                restore.hidden = clear.hidden = false;
                blocked = true;
                status.textContent = 'Unsaved work from ' + new Date(saved.at).toLocaleString() + '. Restore or clear it to resume autosaving.';
                restore.onclick = () => {
                    if (card.querySelector('[data-grit-load-outlets]')) return;
                    restore.hidden = true;
                    blocked = false;
                    // Autosaves from before 1.0.5 held UTC wall times.
                    for (const outlet of Object.values(saved.outlets)) {
                        if (!outlet.date || outlet.eastern) continue;
                        const instant = new Date(outlet.date + 'Z');
                        const formatter = new Intl.DateTimeFormat('sv-SE', {timeZone:'America/New_York',
                            year:'numeric', month:'2-digit', day:'2-digit', hour:'2-digit', minute:'2-digit', hourCycle:'h23'});
                        outlet.date = formatter.format(instant).replace(' ', 'T');
                        outlet.eastern = '1';
                    }
                    apply(saved, true);
                };
            }
        } catch { status.textContent = 'Browser autosave unavailable.'; }
        clear.onclick = () => {
            clearTimeout(timer);
            timer = null;
            sessionStorage.removeItem(key);
            blocked = false;
            restore.hidden = clear.hidden = true;
            status.textContent = 'Autosave cleared.';
        };
        if (!id) form.addEventListener('submit', () => {
            if (blocked) return;
            persist();
            try { sessionStorage.setItem(prefix + 'submitted', sessionStorage.getItem(key)); } catch {}
        });
        card.addEventListener('input',dirty);
        card.addEventListener('change',dirty);
        window.addEventListener('pagehide', () => { if (timer) persist(); });
        const attach = ed => {
            if (ed.id === (id ? 'grit_visual_' + id : 'grit_content')) ed.on('input change undo redo',dirty);
        };
        if (editor()) attach(editor());
        window.tinymce?.on('AddEditor', event => attach(event.editor));
        bar.querySelector('[data-apply]').onclick = () => {
            if (menu.value && confirm('Replace selected outlets, bylines, categories, tags and closing with this preset?')) apply(config.presets[menu.value]);
        };
        for (const operation of ['save','remove']) {
            bar.querySelector('[data-' + operation + ']').onclick = async () => {
                const remove = operation === 'remove';
                const name = remove ? menu.value : prompt('Preset name', menu.value)?.trim();
                if (!name || (remove && !confirm('Delete this preset?')) ||
                    (!remove && Object.hasOwn(config.presets,name) && !confirm('Replace this preset?'))) return;
                const data = {outlets:read().outlets, tags:field('tags').value, closing:field('closing').value};
                if (!remove && !Object.keys(data.outlets).length) { status.textContent = 'Select an outlet first.'; return; }
                try {
                    config.presets = await call('grit_preset',{name,remove:remove?'1':'0',data:JSON.stringify(data)});
                    refreshMenus();
                    if (!remove) menu.value = name;
                    status.textContent = remove ? 'Preset deleted.' : 'Preset saved.';
                } catch (error) { status.textContent = error.message; }
            };
        }
        if (!id && config.copy?.outlets) apply(config.copy);
        if (!forms.has(form)) forms.set(form, []);
        const feedback=document.createElement('p');
        feedback.className='description';
        feedback.setAttribute('role','status');
        bar.after(feedback);
        function inspect() {
            const data=read();
            const issues=new Set();
            const doc=document.createElement('template');
            doc.innerHTML=data.fields[body.name] ?? body.value;
            const root=doc.content;
            const value=name=>field(name)?.value.trim() || '';
            if (!value('meta') && (!Object.keys(data.outlets).length ||
                Object.values(data.outlets).some(site=>!site.meta?.trim()))) issues.add('Missing SEO description');
            let level=1;
            for (const h of root.querySelectorAll('h1,h2,h3,h4,h5,h6')) {
                const next=Number(h.tagName[1]);
                if (!h.textContent.trim()) issues.add('Empty heading');
                if (next===1) issues.add('Extra H1 in body');
                if (next>level+1) issues.add('Skipped heading level');
                level=next;
            }
            const hrefs=[];
            for (const a of root.querySelectorAll('a[href]')) {
                const url=a.getAttribute('href').trim();
                if (!url || url==='#' || /^(javascript|data):/i.test(url)) { issues.add('Empty or unsafe link'); continue; }
                try {new URL(url,'https://example.org/');} catch {issues.add('Malformed link');continue;}
                if (hrefs.length<40 && url.length<=1500 && !/^(#|mailto:|tel:)/i.test(url))
                    hrefs.push({url:url.replace(/#.*$/,'').replace(/\?(?!p=\d+$).*$/,''),scope:a.dataset.gritOutlet || ''});
            }
            if (!value('image_caption')) {
                const uploaded=card.querySelector('input[type=file][name^="images["],input[type=file][name="image"]')?.files.length;
                const missing=[...card.querySelectorAll('[data-grit-image-caption],[data-inline-credit]')].some(el=>
                    !el.value.trim() && (!el.placeholder || el.placeholder==='Use default caption') &&
                    !(uploaded && el===card.querySelector('[data-grit-image-caption]')));
                if (missing || (uploaded && !value('replacement_caption')) ||
                    [...root.querySelectorAll('img')].some(img=>!img.closest('figure')?.querySelector('figcaption') &&
                        !card.querySelector('[data-grit-image-caption],[data-inline-credit]'))) issues.add('Check missing image credits');
            }
            feedback.textContent=issues.size?'Review · '+[...issues].join(' · '):'';
            return {id,title:value('title'),slug:value('slug'),outlets:data.outlets,hrefs,issues:[...issues],
                lazy:!!card.querySelector('[data-grit-load-outlets]')};
        }
        const review=document.createElement('button');
        review.type='button';
        review.className='button';
        review.textContent='Check article';
        review.onclick=async()=>{
            const row=inspect();
            review.disabled=true;
            try {
                const warnings=await call('grit_duplicates',{data:JSON.stringify([row])});
                feedback.textContent=[...row.issues,...warnings].join(' · ') || 'No issues detected. Link checks use the local index only.';
            } catch {feedback.textContent+=' Index checks unavailable.';}
            finally {review.disabled=false;}
        };
        (bar.querySelector('.grit-publication-actions') || bar).append(review);
        forms.get(form).push(() => {
            if (id && !field('selected').checked) return null;
            return inspect();
        });
    }
    if (forms.size) {
        const edited = new Set();
        for (const form of forms.keys()) {
            const mark = e => {
                if (e.target.name || e.target.matches('[data-grit-outlet]')) edited.add(form);
            };
            form.addEventListener('input',mark);
            form.addEventListener('change',mark);
        }
        window.addEventListener('submit', event => {
            if (!event.defaultPrevented && event.submitter?.name !== 'discard') edited.delete(event.target);
        });
        window.addEventListener('beforeunload', event => {
            if (!edited.size) return;
            event.preventDefault();
            event.returnValue = '';
        });
    }
    for (const [form, collect] of forms) {
        let approved = '', busy = false;
        form.addEventListener('submit', async event => {
            if (event.submitter?.name === 'discard') return;
            const rows = collect.map(read => read()).filter(Boolean);
            const file = form.elements.document?.files[0];
            const snapshot = JSON.stringify([rows,file?.name,file?.lastModified]);
            if (approved === snapshot) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            if (busy) return;
            busy = true;
            try {
                if (file && rows[0] && crypto.subtle && file.size <= 40 * 1024 * 1024) {
                    const hash = await crypto.subtle.digest('SHA-256',await file.arrayBuffer());
                    rows[0].source = Array.from(new Uint8Array(hash),x => x.toString(16).padStart(2,'0')).join('');
                }
                const warnings = await call('grit_duplicates',{data:JSON.stringify(rows)});
                for (const row of rows) if (row.issues.length) warnings.push((row.title || 'Article')+' — '+row.issues.join(', '));
                const extra=warnings.length>12?'\n… and '+(warnings.length-12)+' more. Use Check article for details.':'';
                if (warnings.length && !confirm('Publication checks\n\n' + warnings.slice(0,12).join('\n') + extra + '\n\nContinue anyway?')) return;
            } catch {
                if (!confirm('Publication checks were unavailable. Continue without checking?')) return;
            } finally { busy = false; }
            approved = snapshot;
            form.requestSubmit(event.submitter || undefined);
        }, true);
    }
})();
