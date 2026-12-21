(() => {
    // Parse clipboard markup in an inert template. Only rebuild editorial elements.
    function safeURL(value) {
        if (!/^(https?:\/\/|mailto:)/i.test(value)) return false;
        try { return ['http:', 'https:', 'mailto:'].includes(new URL(value).protocol); }
        catch { return false; }
    }
    function clean(html) {
        const template = document.createElement('template');
        template.innerHTML = html;
        const output = document.createElement('div');
        function copy(source, parent) {
            for (const node of source.childNodes) {
                if (node.nodeType === 3) {
                    parent.append(node.data);
                    continue;
                }
                const tag = node.localName;
                if (!tag || ['style','script','svg','math','iframe','object','template','head'].includes(tag)) continue;
                const el = document.createElement(tag === 'div' ? 'p' :
                    ['a','b','i','strong','em','p','br'].includes(tag) ? tag : 'span');
                if (tag === 'a') {
                    const href = node.getAttribute('href')?.trim();
                    if (safeURL(href)) {
                        el.setAttribute('href', href);
                        for (const key of ['title','rel']) if (node.hasAttribute(key)) el.setAttribute(key, node.getAttribute(key));
                    }
                }
                copy(node, el);
                if (el.localName === 'span' || (tag === 'a' && !el.hasAttribute('href'))) parent.append(...el.childNodes);
                else parent.append(el);
            }
        }
        copy(template.content, output);
        return output.innerHTML;
    }

    for (const field of document.querySelectorAll('textarea[data-closing]')) {
        const row = field.closest('p');
        const tools = document.createElement('span');
        tools.className = 'grit-close-tools';
        tools.innerHTML = '<button type="button" data-cmd="bold"><b>Bold</b></button><button type="button" data-cmd="italic"><i>Italic</i></button><button type="button" data-cmd="createLink">Link</button><button type="button" data-cmd="unlink">Unlink</button><button type="button" data-source>HTML</button>';
        const editor = document.createElement('span');
        editor.className = 'grit-close-edit';
        editor.contentEditable = 'true';
        editor.setAttribute('role','textbox');
        editor.setAttribute('aria-multiline','true');
        editor.setAttribute('aria-label','Closing text');
        row.append(tools,editor);
        const toggle = tools.querySelector('[data-source]');
        const render = () => {
            if (!editor.hidden) editor.innerHTML = clean(field.value).replace(/\r?\n/g,'<br>');
        };
        field.hidden = true;
        render();
        field.addEventListener('input',render);
        field.addEventListener('grit-refresh',render);
        field.addEventListener('grit-edit',() => (editor.hidden ? field : editor).focus());
        editor.addEventListener('input', () => {
            field.value = editor.textContent.trim() ? clean(editor.innerHTML) : '';
        });
        editor.addEventListener('drop',e=>e.preventDefault());
        editor.addEventListener('paste', e => {
            e.preventDefault();
            const text = e.clipboardData.getData('text/plain');
            const html = e.clipboardData.getData('text/html');
            if (safeURL(text.trim()) && !/\s/.test(text.trim()) && !/<a\s/i.test(html)) {
                if (!getSelection().isCollapsed) document.execCommand('createLink',false,text.trim());
                else {
                    const link = document.createElement('a');
                    link.href = link.textContent = text.trim();
                    document.execCommand('insertHTML',false,link.outerHTML);
                }
            } else if (html) document.execCommand('insertHTML',false,clean(html));
            else document.execCommand('insertText',false,text);
        });
        tools.addEventListener('mousedown', e => e.preventDefault());
        tools.addEventListener('click', e => {
            const button = e.target.closest('button');
            if (!button) return;
            if (button === toggle) {
                field.hidden = !field.hidden;
                editor.hidden = !field.hidden;
                tools.querySelectorAll('[data-cmd]').forEach(b=>b.hidden=editor.hidden);
                toggle.textContent = editor.hidden ? 'Visual' : 'HTML';
                render();
                (editor.hidden ? field : editor).focus();
                return;
            }
            editor.focus();
            const cmd = button.dataset.cmd;
            if (cmd !== 'createLink') return document.execCommand(cmd);
            const current = getSelection().anchorNode?.parentElement?.closest('a');
            const url = prompt('Enter an https:// or mailto: link', current?.getAttribute('href') || 'https://')?.trim();
            if (!url) return;
            if (!safeURL(url)) return alert('Use a valid web or email link.');
            if (getSelection().isCollapsed && current && editor.contains(current)) {
                current.setAttribute('href', url);
                editor.dispatchEvent(new Event('input',{bubbles:true}));
            } else if (getSelection().isCollapsed) {
                const link = document.createElement('a');
                link.href = link.textContent = url;
                document.execCommand('insertHTML',false,link.outerHTML);
            } else document.execCommand(cmd,false,url);
        });
    }
})();
