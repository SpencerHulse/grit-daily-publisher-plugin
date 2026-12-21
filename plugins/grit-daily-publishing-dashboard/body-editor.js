(() => {
// Keep the submitted HTML separate from TinyMCE's automatic form serialization.
// Opening an imported document without editing must leave the source untouched.
function mount(root) {
    const defaults = window.wp?.editor?.getDefaultSettings?.().tinymce;
    if (!defaults || !window.tinymce) return;

    for (const panel of root.querySelectorAll('.grit-body-editor')) {
        if (panel.dataset.mounted) continue;
        panel.dataset.mounted = '1';
        const [source, mirror] = panel.querySelectorAll('textarea');
        const modes = panel.querySelector('.grit-body-modes');
        const [visual, html] = modes.querySelectorAll('button');
        let started = false;
        let baseline;

        function initialize() {
            if ((panel.matches('details') && !panel.open) || started) return;
            started = true;
            mirror.value = source.value;
            mirror.parentElement.hidden = false;
            window.tinymce.init({
                ...defaults,
                selector: '#' + mirror.id,
                plugins: 'lists paste link',
                toolbar1: 'formatselect | bold italic | bullist numlist blockquote | link unlink | undo redo | removeformat',
                height: 380,
                convert_urls: false,
                paste_data_images: false,
                content_style: 'body{font:17px/1.65 Georgia,serif;margin:20px}img{max-width:100%}img[data-grit-doc-image]{display:block;background:#eef2f8;padding:12px;min-width:100px;min-height:24px}table{border-collapse:collapse}td,th{border:1px solid #ccc;padding:6px}',
                setup(editor) {
                    editor.on('init', () => {
                        if (!panel.isConnected) return editor.remove();
                        editor.setContent(source.value);
                        baseline = editor.getContent();
                        modes.hidden = false;
                        source.hidden = true;
                        function sync() {
                            if (!source.hidden) return;
                            const content = editor.getContent();
                            if (content === baseline) return;
                            source.value = baseline = content;
                            source.dispatchEvent(new Event('input', {bubbles: true}));
                        }
                        editor.on('input change undo redo blur', sync);
                        panel.addEventListener('grit:sync', sync);
                        panel.addEventListener('grit:refresh', () => {
                            if (!source.hidden) return;
                            editor.undoManager.transact(() => editor.setContent(source.value));
                            baseline = editor.getContent();
                        });
                        source.form?.addEventListener('submit', sync, true);
                        panel.closest('.grit-batch-article')?.querySelector('[data-grit-preview]')
                            ?.addEventListener('click', sync, true);

                        function switchView(showVisual) {
                            if (showVisual === source.hidden) return;
                            if (showVisual) {
                                editor.setContent(source.value);
                                editor.undoManager.clear();
                                editor.undoManager.add();
                                baseline = editor.getContent();
                            } else {
                                sync();
                            }
                            source.hidden = showVisual;
                            mirror.parentElement.hidden = !showVisual;
                            visual.setAttribute('aria-pressed', String(showVisual));
                            html.setAttribute('aria-pressed', String(!showVisual));
                            if (showVisual) editor.focus();
                            else source.focus();
                        }
                        visual.addEventListener('click', () => switchView(true));
                        html.addEventListener('click', () => switchView(false));
                    });
                },
            });
        }
        panel.addEventListener('toggle', initialize);
        initialize();
    }

}
window.addEventListener('load', () => mount(document));
document.addEventListener('grit:bulk-open', event => mount(event.target));
})();
