"""Offline browser test for manual and batch publication checks."""
from pathlib import Path
from shutil import which
from playwright.sync_api import sync_playwright

script = Path(__file__).resolve().parents[1]/'plugins/grit-daily-publishing-dashboard/workspace.js'
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=which('chromium'))
    for record in (0, 1):
        page = browser.new_page()
        page.set_default_timeout(3000)
        def name(key):
            return f'articles[1][{key}]' if record else key
        page.set_content(f"""<form><div class="grit-batch-article">
            <div data-work="{record}"><small></small><select></select>
            <button data-save></button><button data-remove></button><button data-apply></button>
            <button data-restore></button><button data-clear></button></div>
            <input name="{name('selected')}" type="checkbox" checked>
            <input name="{name('title')}" value="Test"><input name="{name('slug')}" value="test">
            <input name="{name('meta')}"><input name="{name('image_caption')}">
            <textarea name="{name('body' if record else 'content')}"><h1>Title</h1><h4>Test</h4>
            <img><a href="#">bad</a><a href="/story">story</a></textarea>
            <button id="send">Send</button></div></form>""")
        page.evaluate("""()=>{
            window.gritWorkspace={scope:'test',presets:{}};
            window.fetch=async (_, {body})=>{
                window.rows=JSON.parse(body.get('data'));
                return {json:async()=>({success:true,data:['slug already indexed']})}
            };
            window.confirm=text=>{window.notice=text;return false};
        }""")
        page.add_script_tag(path=script)
        page.get_by_text('Check article',exact=True).click()
        text=page.locator('[role=status]').inner_text()
        for warning in ['SEO','image credits','H1','Skipped','unsafe','slug already indexed']:
            assert warning in text, text
        assert page.evaluate("rows[0].hrefs[0].url")=='/story'
        page.locator('#send').click()
        page.wait_for_function("window.notice?.includes('Missing SEO')")
        page.close()
    browser.close()
    print('PASS manual and batch preflight')
