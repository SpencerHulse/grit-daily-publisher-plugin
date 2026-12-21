"""Run with Python Playwright and Chromium. Uses only local assets."""
from pathlib import Path
from shutil import which
from playwright.sync_api import sync_playwright

assets = Path(__file__).resolve().parents[1] / "plugins/grit-daily-publishing-dashboard"
with sync_playwright() as playwright:
    browser = playwright.chromium.launch(executable_path=which("chromium"))
    page = browser.new_page()
    page.set_content('<form><p><textarea name="closing" data-closing></textarea></p></form>')
    page.add_script_tag(path=assets / 'closings.js')
    editor = page.locator('[contenteditable]')
    editor.focus()
    editor.evaluate("""editor => {
        const data = new DataTransfer();
        data.setData('text/html', '<p style="color:red">Listen to <a onclick="bad()" href="https://example.org/?a=1&amp;b=2"><span>our show</span></a><img src=x></p>');
        editor.dispatchEvent(new ClipboardEvent('paste', {clipboardData:data, bubbles:true, cancelable:true}));
    }""")
    saved = page.evaluate("new FormData(document.querySelector('form')).get('closing')")
    assert 'href="https://example.org/?a=1&amp;b=2"' in saved
    assert all(value not in saved for value in ['onclick', '<img', 'style='])
    page.get_by_text('HTML').click()
    page.get_by_text('Visual').click()
    assert editor.locator('a').inner_text() == 'our show'
    browser.close()
