(() => {
    const el = (name,text,cls='') => {
        const node = document.createElement(name);
        node.textContent = text;
        node.className = cls;
        return node;
    };
    const button = (text,run) => {
        const b = el('button',text,'button');
        b.type = 'button';
        b.onclick = run;
        return b;
    };
    function link(text,url,external=false) {
        const a = el('a',text,'button');
        if (/^https?:\/\//i.test(url)) a.href = url;
        if (external) { a.target='_blank'; a.rel='noopener'; }
        return a;
    }
    async function call(params) {
        const response = await fetch(window.ajaxurl,{method:'POST',body:new URLSearchParams({
            ...params,action:'grit_library',nonce:gritLibrary.nonce
        })});
        const result = await response.json();
        if (!result.success) throw new Error(result.data || 'Refresh the dashboard to search again.');
        return result.data;
    }
    const start = document.querySelector('[data-index-start]');
    if (start) {
        const {outlets,state} = JSON.parse(start.dataset.indexStart);
        const sync = document.querySelector('[data-sync]');
        let since = 0, busy = false;
        const fmt = n => n.toLocaleString();
        const eastern = new Intl.DateTimeFormat('en-US',{
            timeZone:'America/New_York', month:'short', day:'numeric', year:'numeric',
            hour:'numeric', minute:'2-digit', timeZoneName:'short'
        });
        const when = timestamp => eastern.format(timestamp*1000);
        function estimate(p,n) {
            if (!sync) return 'Sync paused';
            if (p.error || p.retry*1000>Date.now()) return 'Estimate paused';
            if (!Number.isInteger(p.total)) return 'Waiting for total';
            if (n>=p.total) return 'Checking remaining records';
            const samples=p.pace || [];
            let seconds=0, articles=0;
            for (const [elapsed,count] of samples) {
                seconds+=elapsed;
                articles+=count;
            }
            if (samples.length<2 || !articles) return 'Estimating time remaining…';
            const minutes=Math.ceil((p.total-n)*seconds/articles/60);
            const duration=minutes<60 ? minutes+' min' : minutes<1440 ?
                Math.floor(minutes/60)+' hr '+minutes%60+' min' :
                Math.floor(minutes/1440)+' d '+Math.floor(minutes%1440/60)+' hr';
            return 'About '+duration+' remaining';
        }
        let pollAfter=0;
        function render(progress,counts={}) {
            since = progress.last || 0;
            let indexed = 0;
            const nowSeconds = Date.now()/1000;
            let delay = 300;
            const list = document.querySelector('[data-index-rows]');
            list.replaceChildren();
            for (const [group,site] of Object.entries(outlets)) {
                const p = progress.sites?.[group] || {};
                const due = p.manual || !p.complete || p.cursor || p.changes_before ? 0 :
                    Math.min(p.due || 0,p.weekly || p.complete+604800);
                delay = Math.min(delay,Math.max(due,p.retry || 0)-nowSeconds);
                const n = site.count = counts[group] ?? site.count;
                indexed += n;
                const known = Number.isInteger(p.total);
                const row = el('li','');
                const amount = known ? fmt(n)+' / '+fmt(p.total) : fmt(n)+' indexed';
                const bar = el('progress','');
                bar.setAttribute('aria-label',site.label+' indexed');
                bar.max = Math.max(n,p.total || 0,1);
                bar.value = known && !p.total && !n ? 1 : n;
                bar.hidden = !known;
                const notes = [];
                if (p.manual) notes.push('Queued');
                if (p.error) notes.push(p.error);
                if (p.retry*1000>Date.now()) notes.push('Retry after '+when(p.retry));
                if (!known && p.checked) notes.push('Update Connector to 0.8.83');
                if (p.complete) {
                    notes.push(site.local ? 'Local · every 15 min' : 'Every 2 hours');
                    notes.push('Last full pass '+when(p.complete));
                    if (p.cursor) notes.push('Archive scan in progress');
                    if (p.changes_before) notes.push('Checking changes');
                    else if (p.due) notes.push('Next check due '+when(p.due));
                } else notes.push(estimate(p,n));
                const name = el('strong',site.label);
                if (sync) {
                    const now=button('Sync now',()=>refresh(group));
                    now.disabled=!!p.manual;
                    name.append(el('br',''),now);
                }
                const info=el('small','');
                const last=p.checked || p.complete;
                info.append(el('strong',last?'Last successful sync · '+when(last):'No successful sync yet'),
                    el('br',''),document.createTextNode(notes.join(' · ')));
                row.append(name,bar,el('span',amount),info);
                list.append(row);
            }
            pollAfter = delay>10 ? Date.now()+delay*1000 : 0;
            document.querySelector('[data-index-summary]').textContent =
                fmt(indexed)+' articles indexed across '+Object.keys(outlets).length+' outlets';
        }
        render(state);
        const all = document.querySelector('[data-sync-all]');
        if (all) all.onclick=()=>refresh('all');
        const timer = sync && setInterval(()=>refresh(),10000);
        async function refresh(manual='') {
            if (busy || document.hidden || (!manual && Date.now()<pollAfter)) return;
            busy=true;
            if (all) all.disabled=true;
            if (manual) sync.textContent='Requesting sync…';
            try {
                const update=await call({mode:'sync',since,manual});
                render(update.state,update.counts);
                sync.textContent=manual?'Sync requested. Outlets run one at a time.':'';
                if (!update.enabled) {
                    clearInterval(timer);
                    sync.textContent='Sync paused. Refresh to update controls.';
                }
            } catch (e) { sync.textContent=e.message; }
            finally {
                busy=false;
                if (all) all.disabled=false;
            }
        }
    }

    const bulkRepair=(step,params={})=>call({mode:'bulk_repair',step,...params});
    function repairProgress(results,run,refresh) {
        if (!run?.id) return;
        const box=el('div','','grit-publication-actions');
        results.append(box);
        box.append(el('strong',run.running?'Repairing links':run.done===run.total?'Repair complete':'Repair stopped'),
            el('span',run.url+(run.replacement?' → '+run.replacement:' · Remove link')),
            el('span',run.done+' / '+run.total+' processed · '+run.issues.length+' to review'));
        box.style.overflowWrap='anywhere';
        if (run.error) box.append(el('span',run.error));
        if (run.issues.length) {
            const details=el('details','');
            details.append(el('summary','Review affected articles'));
            for (const issue of run.issues) details.append(el('p',issue));
            box.append(details);
        }
        box.append(button('Refresh results',refresh));
        if (!run.running) return;
        const stop=button('Stop repairs',async()=>{
            stop.disabled=true;
            try {await bulkRepair('stop',{id:run.id});refresh();}
            catch (err) {stop.disabled=false;box.append(el('small',err.message));}
        });
        box.append(stop);
        const poll=async()=>{
            if (!box.isConnected) return;
            if (!document.hidden) {
                try {
                    const latest=await bulkRepair('status');
                    if (!box.isConnected) return;
                    if (!latest.running || latest.id!==run.id) return refresh();
                    if (latest.done!==run.done) {
                        run=latest;
                        box.querySelectorAll('span')[1].textContent=run.done+' / '+run.total+' processed · '+run.issues.length+' to review';
                    }
                } catch { /* The next poll can recover. */ }
            }
            setTimeout(poll,60000);
        };
        setTimeout(poll,60000);
    }

    function bulkControls(line,url,refresh) {
        const panel=el('div','');
        line.append(panel);
        function reset() {
            const review=button('Fix across articles',async()=>{
                review.disabled=true;
                try {
                    const {articles,token}=await bulkRepair('review',{url});
                    const list=el('ul','');
                    list.style.cssText='max-height:180px;overflow:auto';
                    for (const title of articles) list.append(el('li',title));
                    const field=el('input','');
                    field.type='url';
                    field.placeholder='https://…';
                    field.setAttribute('aria-label','New URL for all articles');
                    const note=el('small','All matching occurrences, including tracking and fragment variants. Removing keeps the text. One article per minute.');
                    note.setAttribute('role','status');
                    const actions=el('div','','grit-publication-actions');
                    async function start(operation) {
                        const replacement=operation==='replace'?field.value.trim():'';
                        if (operation==='replace' && (!/^https?:\/\//i.test(replacement) || !field.checkValidity())) {
                            note.textContent='Enter a valid HTTP or HTTPS address.';
                            field.focus();
                            return;
                        }
                        const summary=replacement?'Replace '+url+' with '+replacement:'Remove '+url+' and keep the text';
                        if (!confirm(summary+' in all '+articles.length+' listed articles?')) return;
                        const controls=[...actions.querySelectorAll('button,input')];
                        controls.forEach(b=>b.disabled=true);
                        try {
                            await bulkRepair('start',{url,token,operation,replacement});
                            refresh();
                        } catch(err) {
                            controls.forEach(b=>b.disabled=false);
                            note.textContent=err.message;
                        }
                    }
                    actions.append(field,button('Replace all',()=>start('replace')),button('Remove all',()=>start('remove')),button('Cancel',reset));
                    panel.replaceChildren(el('strong',articles.length+' matching articles across all outlets, regardless of filters'),list,note,actions);
                } catch(err) {review.disabled=false;panel.append(el('small',err.message));}
            });
            panel.replaceChildren(review);
        }
        reset();
    }

    function repairControls(row,href,line) {
        const box=el('div','','grit-publication-actions');
        const note=el('small','');
        note.setAttribute('role','status');
        const request=(operation,params={})=>call({mode:'repair',operation,url:href,key:row.key,...params});
        async function preview(operation) {
            box.replaceChildren();
            note.textContent='Checking the live article…';
            try {
                const data=await request('preview');
                const replace=operation==='replace';
                note.textContent='This article only · '+data.count+' occurrence(s) · '+data.urls.join(' · ')+
                    (replace?'':' · Text and formatting will stay.');
                const field=el('input','');
                field.type='url';
                field.placeholder='https://…';
                field.setAttribute('aria-label','Replacement URL');
                if (replace) box.append(field);
                const save=button(replace?'Save replacement':'Confirm removal',async()=>{
                    if (replace && (!/^https?:\/\//i.test(field.value.trim()) || !field.checkValidity())) {
                        note.textContent='Enter a valid HTTP or HTTPS URL.';
                        field.focus();
                        return;
                    }
                    box.replaceChildren();
                    note.textContent='Saving…';
                    try {
                        const saved=await request(operation,{version:data.version,replacement:field.value.trim()});
                        line.replaceChildren(el('strong',replace?'Link replaced':'Link removed'),
                            el('small',saved.indexed?'Saved on the outlet.':'Saved. Index will refresh at sync.'));
                    } catch(e) {reset(e.message);}
                });
                box.append(save,button('Cancel',()=>reset()));
                if (replace) field.focus();
            } catch(e) {reset(e.message);}
        }
        function reset(message='') {
            note.textContent=message;
            box.replaceChildren(button('Replace link',()=>preview('replace')),button('Remove link',()=>preview('remove')));
        }
        reset();
        line.append(note,box);
    }

    // Operate on a single text node. Never replace text inside existing links or media.
    function parse(html) {
        const template=document.createElement('template');
        template.innerHTML=html;
        const walker=document.createTreeWalker(template.content,NodeFilter.SHOW_TEXT);
        const nodes=[];
        while (walker.nextNode()) {
            const node=walker.currentNode;
            if (node.parentElement?.closest('a,pre,code,figure,figcaption,script,style,textarea,h1,h2,h3,h4,h5,h6') ||
                /https?:|\[|\]/i.test(node.data)) continue;
            nodes.push(node);
        }
        return {nodes,template};
    }
    function match(nodes,phrase) {
        if (!phrase.trim()) return;
        const safe=phrase.trim().replace(/[.*+?^${}()|[\]\\]/g,'\\$&');
        const pattern=new RegExp('(?<![\\p{L}\\p{N}])'+safe+'(?![\\p{L}\\p{N}])','iu');
        for (const node of nodes) {
            const found=pattern.exec(node.data);
            if (found) return {node,found};
        }
    }
    function normalized(url,base) {
        try {
            const u=new URL(url,base);
            return u.host+u.pathname.replace(/\/+$/,'')+(u.searchParams.has('p')?'?p='+u.searchParams.get('p'):'');
        } catch { return ''; }
    }
    function alreadyLinked(links,row,group) {
        return links.some(a=>(!a.dataset.gritOutlet || a.dataset.gritOutlet===group) &&
            normalized(a.getAttribute('href'),row.base || location.href)===normalized(row.url));
    }
    function suggestion(nodes,row) {
        const words=(row.title+' '+row.tags+' '+row.cats).match(/[\p{L}\p{N}-]+/gu)?.slice(0,45) || [];
        for (const size of [4,3,2,1]) {
            for(let i=0;i+size<=words.length;i++) {
                const phrase=words.slice(i,i+size).join(' ');
                if (phrase.length<7 || /^(the|this|with|what|about|their|which|through|between|against|another)\b|\b(the|of|to|in|for|and|on|a)$/i.test(phrase)) continue;
                const hit=match(nodes,phrase);
                if (hit) return hit.found[0];
            }
        }
        return '';
    }
    for (const panel of document.querySelectorAll('[data-library],[data-links]')) {
        const get=selector=>panel.querySelector(selector);
        const results=get('[data-results]');
        const library=panel.hasAttribute('data-library');
        const card=panel.closest('.grit-batch-article,form');
        const batch=panel.closest('.grit-body-editor');
        const field=library?null:batch?.querySelector('textarea[name]') || card.elements.content;
        const scope=get('[data-scope]');
        const editor=()=>!batch && window.tinymce?.get(field.id);
        function read() {
            batch?.dispatchEvent(new Event('grit:sync'));
            const visual=editor();
            return visual && !visual.isHidden()?visual.getContent():field.value;
        }
        function outlets() {
            const last=scope.value;
            scope.replaceChildren();
            if (panel.dataset.group) scope.add(new Option('Current outlet',panel.dataset.group));
            else for (const site of card.querySelectorAll('.grit-destination:enabled')) {
                if (site.querySelector('[data-grit-publishing-account]')?.value)
                    scope.add(new Option(site.querySelector('legend').textContent,site.dataset.gritGroup));
            }
            if ([...scope.options].some(o=>o.value===last)) scope.value=last;
            if (!scope.length) scope.add(new Option('Select an outlet first',''));
        }
        let generation=0;
        let verifyTimer;
        function verification(args,offset,run) {
            const bar=el('div','','grit-publication-actions');
            const status=el('span','');
            status.setAttribute('role','status');
            const toggle=button('Verify all',()=>update(run.running?'verify_stop':'verify_start'));
            const refresh=button('Refresh results',()=>search(offset));
            bar.append(toggle,refresh,status);
            results.append(bar);
            function render() {
                clearTimeout(verifyTimer);
                toggle.disabled=false;
                toggle.textContent=run.running?'Stop verification':'Verify all';
                const state=run.running?'Running':run.done===run.total?'Complete':'Stopped';
                const progress=run.started?state+' · '+run.done+' / '+run.total+' processed · '+run.broken+' broken. ':'';
                status.textContent=progress+(run.error || (run.running?
                    'Continues in the background. Refresh to see individual results.':
                    'Checks unique URLs across all matching pages, one per minute.'));
                for (const b of results.querySelectorAll('[data-single-check]')) b.disabled=!!run.running;
                if (run.running) verifyTimer=setTimeout(()=>{
                    if (!bar.isConnected) return;
                    if (document.hidden) render();
                    else update('verify_status');
                },60000);
            }
            async function update(mode) {
                clearTimeout(verifyTimer);
                toggle.disabled=true;
                try {
                    const next=await call(mode==='verify_start'?{...args,mode}:{mode});
                    if (!bar.isConnected) return;
                    if (next.error && !next.started) throw new Error(next.error);
                    if (mode!=='verify_status' || !next.running) return search(offset);
                    run=next;
                    render();
                } catch (err) {
                    render();
                    status.textContent=err.message;
                }
            }
            render();
        }
        const inserted = new Set();
        async function search(offset=0, target='') {
            clearTimeout(verifyTimer);
            const current=++generation;
            const group=scope?.value;
            const reverse=get('[name=reverse]')?.value || '';
            const source=library?null:parse(read());
            const args=library?{...Object.fromEntries(new FormData(get('form'))),reverse}:
                {mode:'links',pid:panel.dataset.pid,outlet:group,keyword:get('[data-keyword]').value,
                    internal:Number(get('[data-internal]').checked),cross:Number(get('[data-cross]').checked),
                    text:source.nodes.map(n=>n.data).join(' ').slice(0,12000),target};
            results.textContent='Searching the local index…';
            try {
                const data=await call({...args,offset});
                if (current!==generation) return;
                results.replaceChildren();
                if (args.audit==='broken') repairProgress(results,data.repair,()=>search(offset));
                if (args.audit==='broken') results.append(el('p','Only verified 404 and 410 responses appear here. Run Verify all under Possible broken links to check more URLs.'));
                if (args.audit==='missing') verification(args,offset,data.verification || {});
                const list=el('ul','','grit-result-list');
                results.append(list);
                for (const row of data.rows) {
                    const item=el('li','','grit-result-row');
                    const main=el('div','','grit-result-main');
                    const actions=el('div','','grit-publication-actions');
                    main.append(el('strong',row.title || 'Untitled'),el('small',
                        [row.label,row.date,row.author,row.status,row.cats,row.tags].filter(Boolean).join(' · ')));
                    if (row.status==='publish') actions.append(link('Open',row.url,true));
                    if (library) {
                        for (const {href,dest,result} of row.missing || []) {
                            const line=el('div','');
                            if (args.audit==='broken') {
                                line.style.overflowWrap='anywhere';
                                line.append(link(href,href,true),el('strong',' '+result));
                                line.firstChild.className='';
                                repairControls(row,href,line);
                                if (!data.repair?.running) bulkControls(line,href,()=>search(0));
                                main.append(line);
                                continue;
                            }
                            const check=button(result || 'Verify', async()=>{
                                check.disabled=true;
                                check.textContent='Checking…';
                                try {check.textContent=await call({mode:'verify',url:href,dest});}
                                catch(e) {check.textContent=e.message;check.disabled=false;}
                            });
                            check.dataset.singleCheck='1';
                            check.disabled=!!data.verification?.running;
                            line.append(link(href,href,true),check);
                            line.style.overflowWrap='anywhere';
                            line.firstChild.className='';
                            main.append(line);
                        }
                        if (row.topic) {
                            const anchor=suggestion([document.createTextNode(row.sample)],{title:row.topic,tags:'',cats:''});
                            if (anchor) main.append(el('small','Possible anchor · '+anchor));
                        }
                        actions.append(link(reverse?'Review link':'Edit',row.edit),link('Status or trash',row.manage));
                        if (row.status==='publish' && !Number(row.blocked)) actions.append(link('Find incoming links',row.reverse));
                        const form=document.createElement('div');
                        form.innerHTML=row.button;
                        actions.append(form);
                        const preview=el('details','');
                        preview.append(el('summary','Text preview'),el('p',row.sample));
                        main.append(preview);
                    } else {
                        if (row.url === card.querySelector('[name="canonical_url"]')?.value) continue;
                        if (alreadyLinked([...source.template.content.querySelectorAll('a[href]')],row,group)) continue;
                        const anchor=el('input','');
                        anchor.placeholder='Exact words in this article';
                        anchor.value=suggestion(source.nodes,row);
                        if (!anchor.value && !target && !args.keyword) continue;
                        item.dataset.words=anchor.value.split(/\s+/).length;
                        const hit=anchor.value && match(source.nodes,anchor.value);
                        const context=hit ? hit.node.data.slice(Math.max(0,hit.found.index-65),hit.found.index+anchor.value.length+65) : '';
                        const note=el('small',context);
                        anchor.setAttribute('aria-label','Link text for '+row.title);
                        anchor.onkeydown=e=>{if(e.key==='Enter')e.preventDefault();};
                        main.append(anchor,note);
                        actions.append(button('Insert',()=>{
                            const {nodes,template}=parse(read());
                            const hit=match(nodes,anchor.value);
                            if (!hit || !/^https?:\/\//i.test(row.url)) {note.textContent='Choose unlinked words from a paragraph.';return;}
                            const links=[...template.content.querySelectorAll('a')];
                            if (alreadyLinked(links,row,group)) {note.textContent='Already linked.';return;}
                            const limit=Math.min(10,Math.max(1,+get('[data-limit]').value || 3));
                            if (links.filter(a=>panel.dataset.group ? inserted.has(a.href) : a.dataset.gritOutlet===group).length>=limit) {note.textContent='Link limit reached.';return;}
                            if (!panel.dataset.group && ![...card.querySelectorAll('.grit-destination:enabled')].some(site=>site.dataset.gritGroup===group)) {
                                note.textContent='Outlet selection changed. Find links again.';
                                return;
                            }
                            const a=el('a',hit.found[0]);
                            a.href=row.url;
                            inserted.add(a.href);
                            if (!panel.dataset.group) a.dataset.gritOutlet=group;
                            const span=hit.node.splitText(hit.found.index);
                            span.splitText(hit.found[0].length);
                            span.replaceWith(a);
                            const visual=editor();
                            field.value=template.innerHTML;
                            if (visual && !visual.isHidden()) visual.undoManager.transact(()=>visual.setContent(field.value));
                            batch?.dispatchEvent(new Event('grit:refresh'));
                            field.dispatchEvent(new Event('input',{bubbles:true}));
                            if (card.elements?.replace_body) card.elements.replace_body.checked=true;
                            actions.replaceChildren(el('strong','Inserted · Review before saving'));
                        }),button('Dismiss',()=>item.remove()));
                    }
                    item.append(main,actions);
                    list.append(item);
                }
                if (!library) {
                    const ranked=[...list.children].sort((a,b)=>Number(b.dataset.words)-Number(a.dataset.words));
                    list.append(...ranked);
                }
                if (!list.children.length) results.append(el('p','No matches on this page. Try a keyword or check sync progress.'));
                if (offset) results.append(button('Previous',()=>search(offset-20,target)));
                if (data.more) results.append(button('Next',()=>search(offset+20,target)));
            } catch(e) {results.textContent=e.message;}
        }
        if (library) {
            const audit=get('[name=audit]');
            if (audit) audit.onchange=()=>{
                get('[name=state]').disabled=!!audit.value;
                search();
            };
            get('form').onsubmit=e=>{e.preventDefault();search();};
            search();
        } else {
            if (!panel.dataset.group) card.addEventListener('change',event=>{
                if (event.target.matches('[data-grit-outlet],[data-grit-publishing-account]')) {
                    generation++;
                    results.replaceChildren();
                    if (panel.open) queueMicrotask(outlets);
                }
            });
            panel.ontoggle=()=>{if(panel.open) outlets();};
            get('[data-find]').onclick=()=>{outlets();search();};
            get('[data-keyword]').onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();get('[data-find]').click();}};
            panel.onchange=e=>{if(e.target.matches('select,input[type=checkbox]')) {generation++;results.replaceChildren();}};
            const target=get('[data-target]');
            if (target) {
                outlets();
                get('[data-cross]').checked=true;
                search(0,target.value);
            }
        }
    }
})();
