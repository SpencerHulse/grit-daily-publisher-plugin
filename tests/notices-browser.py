"""Run with the GRIT_RENDER directory produced by the packaged journal test."""
import sys
from pathlib import Path
from shutil import which
from playwright.sync_api import sync_playwright

root = Path(sys.argv[1])
assets = Path(__file__).resolve().parents[1]/'plugins/grit-daily-publishing-dashboard'
with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=which('chromium'))
    page = browser.new_page(viewport={'width':360,'height':800})
    page.set_default_timeout(3000)
    page.route('**/*',lambda route:route.abort())
    page.set_content('<div class="grit-dashboard">'+(root/'both.html').read_text()+'<textarea></textarea></div>')
    page.add_style_tag(path=assets/'dashboard.css')
    page.evaluate("""remaining=>{
        window.requests=[];
        window.fetch=async (url,{body})=>{
            requests.push([url,Object.fromEntries(body)]);
            const data=body.has('single')?remaining:'';
            return {ok:true,json:async()=>({success:true,data})};
        };
    }""",(root/'remaining.html').read_text().replace('<details ','<details open '))
    page.add_script_tag(path=assets/'notices.js')
    page.locator('textarea').fill('Unsaved article')
    page.locator('summary').click()
    pending=page.locator('a[href*="grit_open_pending"]')
    assert pending.get_attribute('target')=='_blank'
    single=page.locator('button[name=single]').last
    seq=single.get_attribute('value')
    single.click()
    pending.wait_for(state='detached')
    assert page.locator('li').count()==1
    page.locator('button[name=all]').click()
    page.locator('details').wait_for(state='detached')
    first,second=page.evaluate('requests')
    assert first[0].endswith('/admin-post.php') and first[1]['single']==seq and 'single' not in second[1]
    assert page.locator('textarea').input_value()=='Unsaved article'
    print('PASS single and batch checks, pending link and unsaved article')
