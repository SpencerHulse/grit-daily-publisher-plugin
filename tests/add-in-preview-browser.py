"""Test batch and single add-in placement. Optionally pass a WordPress TinyMCE folder."""
from pathlib import Path
from shutil import which
from playwright.sync_api import sync_playwright
import sys

assets = Path(__file__).resolve().parents[1] / 'plugins/grit-daily-publishing-dashboard'
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=which('chromium'))
    page = browser.new_page()
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.set_default_timeout(6000)
    picker = """<div data-add-ins><select><option value="">Choose</option><option value="show">Show</option></select>
        <button type="button" data-add-closing disabled>Add to end</button><small data-closing-status></small>
        <a href="#">Manage</a><p hidden><textarea name="closing" data-closing></textarea></p></div>"""
    page.set_content(f"""<form><input name="title"><input name="image_caption"><input type="file" name="document">
        <textarea name="content"><p>Manual</p></textarea>{picker}<button type="button" data-grit-preview>Preview</button></form>
        <form><div class="grit-batch-article"><input name="articles[7][title]"><input name="articles[7][image_caption]">
        {picker.replace('name="closing"', 'name="articles[7][closing]"')}
        <details open class="grit-body-editor"><summary>Body</summary>
        <div class="grit-body-modes" hidden><button type="button">Visual</button><button type="button">HTML</button></div>
        <textarea name="articles[7][body]"><p>Imported</p></textarea><div hidden><textarea id="test_body"></textarea></div>
        </details><button type="button" data-grit-preview="7">Preview</button></div></form>
        <dialog data-grit-preview-dialog><button data-grit-preview-close>Close</button>
        <p data-grit-preview-status></p><iframe sandbox="allow-same-origin" hidden></iframe></dialog>""")
    page.evaluate("""() => {
        window.gritAddIns = {show:{name:'Show',html:'<p>Listen <a href="https://example.org/show">now</a></p>'}};
        window.fetch = async (_, {body}) => ({json: async () => ({success:true,data:{
            html:body.get('body') + body.get('closing'), title:'Test', credits:{}}})});
    }""")
    if len(sys.argv)>1:
        base='https://fixture.test/tinymce/'
        page.route(base+'**',lambda r:r.fulfill(path=Path(sys.argv[1])/r.request.url[len(base):].split('?')[0]))
        page.add_script_tag(url=base+'tinymce.min.js')
        page.evaluate("window.wp={editor:{getDefaultSettings:()=>({tinymce:{skin:false,content_css:false}})}}")
    for script in ['closings.js','body-editor.js','embeds.js','preview.js']:
        page.add_script_tag(path=assets/script)
    page.evaluate("window.dispatchEvent(new Event('load'))")
    if len(sys.argv)>1:
        page.frame_locator('details iframe').locator('body').fill('Latest edit')
    for index in [1,0]:
        form = page.locator('form').nth(index)
        form.locator('select').select_option('show')
        form.locator('[data-add-closing]').click()
        if index and len(sys.argv)>1:
            assert page.frame_locator('details iframe').locator('body p:last-child a').inner_text() == 'now'
        data = form.evaluate("f => Object.fromEntries(new FormData(f))")
        body = data['articles[7][body]' if index else 'content']
        assert data['articles[7][closing]' if index else 'closing'] == ''
        assert 'Latest edit' in body if index and len(sys.argv)>1 else 'Imported' in body if index else 'Manual' in body
        assert body.count('https://example.org/show') == 1
        form.locator('[data-grit-preview]').click()
        preview = page.frame_locator('dialog iframe')
        assert preview.locator('article p:last-child').inner_text() == 'Listen now'
        assert preview.locator('article a').count() == 1
        page.locator('[data-grit-preview-close]').click()
    form = page.locator('form').first
    form.locator('[name="content"]').fill('')
    form.locator('[name="document"]').set_input_files({'name':'story.txt','mimeType':'text/plain','buffer':b'Headline'})
    form.locator('select').select_option('show')
    form.locator('[data-add-closing]').click()
    assert form.locator('[name="content"]').input_value() == ''
    assert form.locator('[name="closing"]').input_value().count('https://example.org/show') == 1
    assert not errors, errors
    browser.close()
    print('PASS linked closing in editor, preview and form data')
