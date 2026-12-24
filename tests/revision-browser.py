"""Pass the local GRIT_EDIT_FIXTURE HTML path produced by eastern-bulk.php."""
from pathlib import Path
from shutil import which
import sys
from playwright.sync_api import sync_playwright

assets = Path(__file__).resolve().parents[1] / 'plugins/grit-daily-publishing-dashboard'
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=which('chromium'))
    page = browser.new_page()
    page.set_default_timeout(5000)
    errors = []
    page.on('pageerror',lambda error:errors.append(str(error)))
    page.route('**/*',lambda route:route.abort())
    page.set_content('<div class="grit-dashboard">'+Path(sys.argv[1]).read_text()+'</div>')
    page.add_style_tag(path=assets/'dashboard.css')
    page.evaluate("window.fetch=async()=>({json:async()=>({success:false})})")
    for script in ['inline-media.js','featured-preview.js','author-search.js','embeds.js','revision-tools.js']:
        page.add_script_tag(path=assets/script)
    def data():
        return page.evaluate("Object.fromEntries(new FormData(document.querySelector('.grit-revision').closest('form')))")
    assert not errors,errors
    assert data()['revision_ready']=='1'
    assert not set(data()).intersection(['indexing','canonical_url','categories','featured_credit','slug','tags','seo','replace_body'])
    page.locator('[href="https://apple.news/fixture"]').wait_for()
    page.locator('[data-meta=slug]').fill('new-slug')
    page.locator('[data-meta=featured_credit]').fill('New credit')
    page.locator('.grit-overrides:not([open]) summary').click()
    page.locator('[name=indexing]').select_option('noindex')
    page.locator('[name=canonical_url]').fill('https://example.org/original')
    page.locator('.grit-categories summary').click()
    page.locator('.grit-category-grid input:not(:checked)').first.check()
    changed=data()
    assert changed['slug']=='new-slug' and changed['categories'] and changed['indexing']=='noindex'
    assert changed['featured_credit']=='New credit' and changed['previous_credit']
    assert changed['canonical_url']=='https://example.org/original' and 'replace_body' not in changed
    page.locator('[data-credits-button]').click()
    page.get_by_label('Body image 1 credit').fill('Changed credit')
    page.get_by_role('button',name='Apply credits').click()
    assert 'Changed credit' in data()['content'] and data()['replace_body']=='1'
    page.locator('[data-preview]').click()
    page.get_by_role('button',name='Close preview').click()
    page.locator('.grit-bulk-image input[type=file]').set_input_files({'name':'fixture.jpg','mimeType':'image/jpeg','buffer':b'test'})
    page.locator('[data-caption]').fill('Replacement')
    assert data()['replacement_caption']=='Replacement' and 'featured_credit' not in data()
    page.locator('[data-undo-image]').click()
    assert data()['featured_credit']=='New credit' and 'replace_image' not in data()
    page.locator('[name=status]').select_option('backdate')
    assert page.locator('[name=date]').is_visible()
    assert not errors,errors
    print('PASS rendered revision form and submission fields')
    browser.close()
