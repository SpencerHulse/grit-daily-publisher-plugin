"""Pass the GRIT_RENDER directory from scripts/performance.sh on a disposable site."""
from pathlib import Path
from shutil import which
import sys
from playwright.sync_api import sync_playwright

assets = Path(__file__).resolve().parents[1] / 'plugins/grit-daily-publishing-dashboard'
with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=which('chromium'))
    page = browser.new_page()
    page.set_default_timeout(3500)
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.route('**/*', lambda route: route.abort())
    for name in ['upload','review']:
        page.set_content('<!doctype html><body class="wp-admin wp-core-ui">'+(Path(sys.argv[1])/(name+'.html')).read_text())
        page.add_style_tag(path=assets/'dashboard.css')
        page.evaluate(r"""() => {
            window.ajaxurl = '/ajax';
            const picker = document.querySelector('[data-grit-destinations]')?.outerHTML;
            window.fetch = async (_, {body}) => {
                if (body.get('action') === 'grit_article_preview') {
                    window.lastTitle = body.get('title');
                    return {json:async()=>({success:false,data:'Offline preview'})};
                }
                const html = picker.replaceAll(/articles-\d+-/g, 'articles-'+body.get('record')+'-');
                return {json:async()=>({success:true,data:{html}})};
            };
        }""")
        for script in (['google-docs'] if name=='upload' else ['destinations','batch','preview']):
            page.add_script_tag(path=assets/(script+'.js'))
        for width in (1440,768,360):
            page.set_viewport_size(dict(width=width,height=850))
            assert page.evaluate('document.documentElement.scrollWidth') <= width, (name,width)
            assert page.locator('.grit-nav > a').is_visible()
        if name=='upload':
            files, docs = page.locator('.grit-methods button').all()
            docs.click()
            page.locator('[name=links]').fill('example')
            files.click()
            docs.click()
            assert page.locator('[name=links]').input_value()=='example'
            page.locator('[name=links]').fill('')
    active = page.locator('.grit-batch-article:visible')
    active.locator('[data-find-outlets]').fill('Outlet 19')
    active.locator('[data-grit-outlet]:visible').check()
    active.locator('[data-find-outlets]').fill('')
    active.locator('[data-grit-outlet]').first.check()
    active.locator('[data-preview-outlet]').select_option(index=0)
    active.locator('select[name$="[status]"]:visible').first.select_option('future')
    active.locator('input[type=datetime-local]:visible').first.fill('2099-07-12T08:00')
    active.locator('.grit-overrides:visible summary').first.click()
    override = active.locator('.grit-overrides [name$="[title]"]:visible')
    override.fill('Outlet headline')
    page.locator('[data-review-preview]').click()
    assert page.evaluate('window.lastTitle') == 'Outlet headline'
    page.locator('[data-grit-preview-close]').click()
    active.locator('[data-reset-overrides]:visible').click()
    assert not override.input_value()
    active.locator('.grit-story [name$="[title]"]').fill('Edited article')
    page.locator('.grit-jump button').click()
    active.locator('[data-find-outlets]').wait_for()
    page.locator('.grit-jump select').select_option('0')
    assert active.locator('[data-grit-outlet]:checked').count()==2
    assert active.locator('.grit-story [name$="[title]"]').input_value()=='Edited article'
    assert active.locator('input[type=datetime-local]:visible').first.input_value()=='2099-07-12T08:00'
    assert not errors,errors
    print('PASS mobile navigation, import methods, outlet preview, overrides and review switching')
