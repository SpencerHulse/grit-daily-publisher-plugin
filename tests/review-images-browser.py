"""Pass the WordPress TinyMCE directory. All requests intercepted locally."""
from pathlib import Path
from shutil import which
from playwright.sync_api import sync_playwright
import sys

assets = Path(__file__).resolve().parents[1] / 'plugins/grit-daily-publishing-dashboard'
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=which('chromium'))
    page = browser.new_page()
    page.set_default_timeout(5000)
    page.on('pageerror', lambda e:print(e))
    base='https://fixture.test/tinymce/'
    page.route('https://fixture.test/',lambda r:r.fulfill(content_type='text/html',body='<form></form>'))
    page.route(base+'**',lambda r:r.fulfill(path=Path(sys.argv[1])/r.request.url[len(base):].split('?')[0]))
    page.goto('https://fixture.test/')
    page.locator('form').evaluate("""form=>form.innerHTML=['one','two'].map(id=>`
        <section class="grit-batch-article"><input type="checkbox" name="articles[${id}][selected]" checked>
        <select name="settings[${id}][account]"><option>${id}</option></select>
        <details class="grit-body-editor" open><summary>Review</summary>
        <div class="grit-inline-tools" data-grit-editor="${id}">
        <button type="button" data-grit-insert-image>Insert</button><input type="file" data-grit-image-file hidden>
        <input type="hidden" name="articles[${id}][inline_refs]"><span data-grit-inline-status></span></div>
        <div class="grit-body-modes" hidden><button type="button">Visual</button><button type="button">HTML</button></div>
        <textarea name="articles[${id}][body]"><p>BeforeAfter</p></textarea><div hidden><textarea id="${id}"></textarea></div>
        </details></section>`).join('')+'<button>Send</button>'""")
    page.add_script_tag(url=base+'tinymce.min.js')
    page.evaluate("""()=>{
        window.wp={editor:{getDefaultSettings:()=>({tinymce:{skin:false,content_css:false}})}};
        window.uploads=[];
        window.fetch=async(url,{body})=>{
            const site=body.get('destination');
            if(site)return {json:async()=>({success:true,data:{upload_url:site,ticket:'ok',reference:'a'.repeat(64)}})};
            uploads.push([url,body.get('file').name]);
            return {ok:true,json:async()=>({reference:'a'.repeat(64)})};
        };
        document.querySelector('form').onsubmit=e=>{e.preventDefault();window.sent=true};
    }""")
    for script in ['body-editor.js','inline-media.js']:
        page.add_script_tag(path=assets/script)
    page.evaluate("window.dispatchEvent(new Event('load'))")
    for i,name in enumerate(['one','two']):
        card=page.locator('section').nth(i)
        card.get_by_text('HTML').wait_for()
        if i:
            card.get_by_text('HTML').click()
            card.locator('textarea[name]').evaluate('el=>el.setSelectionRange(9,9)')
        else:
            page.evaluate("()=>{const ed=tinymce.get('one');ed.focus();ed.selection.setCursorLocation(ed.getBody().firstChild.firstChild,6)}")
        with page.expect_file_chooser() as chooser:
            card.locator('[data-grit-insert-image]').click()
        chooser.value.set_files({'name':name+'.png','mimeType':'image/png','buffer':page.screenshot()})
        card.get_by_text('Image inserted.',exact=False).wait_for()
        card.locator('[data-inline-credit]').fill('Credit '+name)
        body=card.locator('textarea[name]').input_value()
        assert body.index('Before')<body.index('grit-local-')<body.index('After'),body
    page.evaluate('''()=>{
        document.querySelector('section').insertAdjacentHTML('beforeend',
            '<input name="articles[one][title]"><input name="articles[one][image_caption]"><button type="button" data-grit-preview="one">Preview</button>');
        document.body.insertAdjacentHTML('beforeend','<dialog data-grit-preview-dialog><button data-grit-preview-close>Close</button><p data-grit-preview-status></p><iframe sandbox="allow-same-origin"></iframe></dialog>');
        const upload=window.fetch;
        window.fetch=(url,opts)=>{
            if(opts.body.get('action')!=='grit_article_preview')return upload(url,opts);
            const id=opts.body.get('body').match(/grit-local-([a-f0-9-]{36})/)[1];
            return {json:()=>({success:true,data:{credits:{},html:'<img data-grit-inline="'+id+'">'}})};
        };
    }''')
    for script in ['embeds.js','preview.js']:
        page.add_script_tag(path=assets/script)
    page.get_by_text('Preview',exact=True).click()
    page.wait_for_function("document.querySelector('dialog iframe').contentDocument?.querySelector('img')?.naturalWidth > 0")
    caption=page.frame_locator('dialog iframe').locator('.credit input')
    assert caption.input_value()=='Credit one'
    caption.fill('Updated')
    page.locator('[data-grit-preview-close]').click()
    assert page.locator('[data-inline-credit]').evaluate_all('els=>els.map(el=>el.value)')==['Updated','Credit two']
    page.get_by_text('Send').click()
    page.wait_for_function('window.sent')
    assert page.evaluate('uploads')==[['one','one.png'],['two','two.png']]
    browser.close()
    print('PASS Visual and HTML image placement, isolated batch uploads')
