"""Offline browser check. Pass authors.html from the stability fixtures."""
import sys
from pathlib import Path
from shutil import which
from playwright.sync_api import sync_playwright

with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=which('chromium'))
    page = browser.new_page()
    page.route('**/*', lambda request: request.abort())
    page.set_content(Path(sys.argv[1]).read_text())
    page.evaluate("window.ajaxurl='/offline'")
    page.add_script_tag(path=Path(__file__).resolve().parents[1]/'plugins/grit-daily-publishing-dashboard/author-create.js')
    create = page.locator('.grit-author-form form')
    name, login, email = [create.locator(f'input[name="{key}"]') for key in ('name','login','email')]
    name.fill('  Jordan   French ')
    assert login.input_value()=='jordan-french'
    assert email.input_value()=='jordan-french@placeholder.com'
    name.fill("Éva O’Neill")
    assert login.input_value()=='eva-oneill'
    login.fill('manual-login')
    assert email.input_value()=='manual-login@placeholder.com'
    email.fill('verified@example.org')
    name.fill('New Display')
    assert login.input_value()=='manual-login' and email.input_value()=='verified@example.org'
    print('PASS author suggestions and manual overrides')
