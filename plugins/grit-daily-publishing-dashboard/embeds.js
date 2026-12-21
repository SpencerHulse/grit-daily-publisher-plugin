(() => {
    // Mirror media_link(). Only build players from fixed provider origins and IDs.
    function player(text, googleTarget = false) {
        const raw = text.trim().replace(/^\[embed\](.+)\[\/embed\]$/i, '$1');
        if (!/^https?:\/\/[a-z0-9.-]+\/[^\s<>"'\\[\]]+$/i.test(raw)) return;
        let url;
        try { url = new URL(raw); } catch { return; }
        const path = url.pathname.replace(/\/$/, '');
        if (googleTarget && ['www.google.com','google.com'].includes(url.hostname) && path === '/url') {
            return player(url.searchParams.get('q') || url.searchParams.get('url') || '');
        }
        switch (url.hostname) {
            case 'youtube.com': case 'www.youtube.com': case 'm.youtube.com': case 'music.youtube.com': case 'youtu.be': {
                const id = url.hostname === 'youtu.be' ? path.slice(1) :
                    path === '/watch' ? url.searchParams.get('v') : path.match(/^\/(?:shorts|live|embed)\/([^/]+)$/)?.[1];
                if (/^[\w-]{11}$/.test(id || '')) return ['YouTube', 'https://www.youtube-nocookie.com/embed/' + id];
                break;
            }
            case 'vimeo.com': case 'www.vimeo.com': case 'player.vimeo.com': {
                const id = path.match(/^\/(?:video\/)?(\d+)$/)?.[1];
                if (id) return ['Vimeo', 'https://player.vimeo.com/video/' + id];
                break;
            }
            case 'open.spotify.com': {
                const item = path.match(/^\/(?:intl-[a-z]+\/)?((?:track|album|artist|playlist|episode|show)\/[a-zA-Z0-9]{22})$/)?.[1];
                if (item) return ['Spotify', 'https://open.spotify.com/embed/' + item, 352];
                break;
            }
            case 'soundcloud.com': case 'www.soundcloud.com':
                if (/^\/[\w-]+\/(?:sets\/)?[\w-]+$/.test(path))
                    return ['SoundCloud', 'https://w.soundcloud.com/player/?url=' + encodeURIComponent('https://soundcloud.com' + path), 166];
        }
    }

    // Keep article HTML in its scriptless sandbox. Position trusted players over
    // reserved spaces, clipped to the article viewport even when it scrolls.
    window.gritPreviewMedia = frame => {
        const doc = frame.contentDocument;
        if (!doc) return;
        // WordPress saves [embed] shortcodes on their own lines outside paragraphs.
        const root = doc.querySelector('article') || doc.body;
        for (const node of [...root.childNodes]) {
            if (node.nodeType !== Node.TEXT_NODE || !node.data.includes('://')) continue;
            const lines = node.data.split(/(\r?\n)/);
            node.replaceWith(...lines.map(line => {
                if (!player(line)) return line;
                const paragraph = doc.createElement('p');
                paragraph.textContent = line;
                return paragraph;
            }));
        }
        const layer = document.createElement('div');
        layer.style.cssText = 'position:absolute;overflow:hidden;pointer-events:none';
        const items = [];
        for (const p of doc.querySelectorAll('p')) {
            if (p.closest('pre,code,figure,table,blockquote') || p.querySelector(':not(a,strong,em,b,i,span,u,s)')) continue;
            const media = player(p.textContent);
            if (!media) continue;
            const links = p.querySelectorAll('a');
            if (links.length && (links.length > 1 || player(links[0].getAttribute('href') || '', true)?.[1] !== media[1])) continue;
            const [name, src, height] = media;
            const embed = document.createElement('iframe');
            embed.title = name + ' player';
            embed.loading = 'lazy';
            embed.referrerPolicy = 'strict-origin';
            embed.allow = 'fullscreen; encrypted-media; picture-in-picture';
            embed.sandbox = 'allow-scripts allow-same-origin allow-presentation';
            embed.style.cssText = 'position:absolute;pointer-events:auto;border:0';
            embed.src = src;
            layer.append(embed);
            p.textContent = '';
            if (height) p.style.height = height + 'px';
            else p.style.aspectRatio = '16 / 9';
            items.push({p, embed});
        }
        if (!items.length) return;
        frame.after(layer);
        function place() {
            Object.assign(layer.style, {top:frame.offsetTop+'px',left:frame.offsetLeft+'px',
                width:frame.clientWidth+'px',height:frame.clientHeight+'px'});
            for (const {p, embed} of items) {
                const rect = p.getBoundingClientRect();
                Object.assign(embed.style, {top:rect.top+'px',left:rect.left+'px',width:rect.width+'px',height:rect.height+'px'});
            }
        }
        const observer = new ResizeObserver(place);
        observer.observe(doc.body);
        observer.observe(frame);
        doc.addEventListener('scroll', place);
        frame.closest('dialog').addEventListener('close', () => {
            observer.disconnect();
            doc.removeEventListener('scroll', place);
            layer.remove();
        }, {once:true});
        place();
    };
})();
