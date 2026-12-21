"""Article preview smoke test. Intercept all network traffic locally."""
from pathlib import Path
from shutil import which
from playwright.sync_api import sync_playwright

assets = Path(__file__).resolve().parents[1] / 'plugins/grit-daily-publishing-dashboard'
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=which('chromium'))
    page = browser.new_page(viewport={'width': 390, 'height': 780})
    page.set_default_timeout(5000)
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.route('**/*', lambda route: route.fulfill(body='Offline player'))
    page.set_content("""<div class="grit-dashboard"><form><input name="title"><input name="image_caption">
        <textarea name="content"></textarea><button type="button" data-grit-preview>Preview</button></form>
        <dialog class="grit-preview" data-grit-preview-dialog><button data-grit-preview-close>Close</button>
        <p data-grit-preview-status role="status"></p><iframe sandbox="allow-same-origin" hidden></iframe></dialog></div>""")
    page.add_style_tag(path=assets / 'dashboard.css')
    page.evaluate("""() => {
        window.fetch = async () => ({json:async()=>({success:true,data:{title:'Media',credits:{},html:
            '\\n[embed]https://www.youtube.com/watch?v=dQw4w9WgXcQ[/embed]\\n<p>https://vimeo.com/123456</p>'+
            '<p>https://open.spotify.com/track/0123456789012345678901</p><p>https://soundcloud.com/artist/song</p>'+
            '<p>Listen https://vimeo.com/123</p><p>https://vimeo.com.example.com/123</p>'+
            '<p>https://youtube.com/watch?v=invalid</p><script>parent.bad=true</script>'}})})
    }""")
    for script in ['embeds.js', 'preview.js']:
        page.add_script_tag(path=assets / script)
    for _ in range(2):
        page.get_by_text('Preview').click()
        players = page.locator('dialog iframe[title]')
        players.last.wait_for()
        assert players.count() == 4
        assert players.first.get_attribute('src') == 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'
        assert not page.evaluate('window.bad')
        page.locator('dialog > iframe').evaluate('(frame) => frame.contentWindow.scrollBy(0,120)')
        page.wait_for_function("document.querySelector('iframe[title]').offsetTop < 0")
        page.get_by_text('Close').click()
        players.first.wait_for(state='detached')
    assert not errors, errors
    browser.close()
    print('PASS mobile article preview, four players, scrolling, sandbox and cleanup')
