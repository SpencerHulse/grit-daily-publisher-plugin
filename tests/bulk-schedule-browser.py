"""Run with the directory of local HTML fixtures rendered by stability.php as argument."""
from pathlib import Path
from shutil import which
import sys
from playwright.sync_api import sync_playwright

renders = Path(sys.argv[1])
assets = Path(__file__).resolve().parents[1] / 'plugins/grit-daily-publishing-dashboard'
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=which('chromium'))
    page = browser.new_page()
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.set_default_timeout(5000)
    page.on('dialog',lambda d:d.accept())
    for tab,w in [('drafts',360),('pending',1280)]:
        page.set_viewport_size({'width':w,'height':850})
        page.set_content('<meta name="viewport" content="width=device-width, initial-scale=1">' + (renders / (tab + '.html')).read_text())
        page.add_style_tag(path=assets / 'dashboard.css')
        page.evaluate("""()=>{
        const dir=document.querySelector('[data-grit-pending-outlets]');
        dir.dataset.url='/ajax';
        window.ajaxurl='/ajax';window.calls=[];
        window.fetch=async(url,{body})=>{
    if(body.get('action')==='grit_pending_outlet'){
      const a=body.get('account');
      return {ok:true,json: async()=>({success:true,data:{count:1,html:'<ul><li class="grit-result-row"><div class="grit-result-main"><label><input type="checkbox" hidden data-edit-post="5" data-destination="'+a+'" data-outlet="My Site"> Article</label></div><div class="grit-result-side">Edit</div></li></ul>'}})};
    }
    if(body.get('operation')==='load')return {json:async()=>({success:true,data:{title:'Article',content:'<p>Body</p>',version:'snapshot'}})};
    if(body.get('operation')==='validate'){
        window.dates=JSON.parse(body.get('dates'));
        return {json:async()=>dates.includes('2030-03-10T02:30') ? {success:false,data:{index:1,message:'Invalid Eastern time'}}:{success:true}};
    }
    calls.push(Object.fromEntries(body));
    return {json:async()=>calls.length===2?{success:false,data:'Stale edit'}:{success:true,data:{status:body.get('status'),message:'Confirmed'}}};
        }
    }""")
        page.add_script_tag(path=assets / 'pending.js')
        boxes=page.locator('[data-edit-post]')
        assert boxes.count()==19
        page.locator('[data-all]').check()
        assert page.locator('[data-edit-post]:checked').count()==19
        page.locator('[data-all]').uncheck()
        boxes.nth(0).check()
        boxes.nth(1).check()
        page.locator('[data-edit]').click()
        card=page.locator('[data-items] section:visible')
        card.locator('[type=text]').fill('A new title')
        card.locator('textarea').fill('New copy')
        card.locator('select').select_option('future')
        card.locator('[data-when] input').fill('2099-07-01T18:00')
        card.locator('[data-copy]').click()
        page.locator('[data-next]').click()
        assert card.locator('[data-when] input').input_value()=='2099-07-01T18:00'
        card.locator('[data-when] input').fill('2030-03-10T02:30')
        page.locator('[data-save]').click()
        assert page.evaluate("calls.length===0")
        assert card.locator('small').text_content()=='Invalid Eastern time'
        card.locator('[data-when] input').fill('2099-12-02T09:15')
        page.locator('[data-prev]').click()
        assert card.locator('[data-when] input').input_value()=='2099-07-01T18:00'
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
        page.locator('[data-save]').click()
        assert page.locator('[data-items] section').count()==1
        assert page.evaluate("calls[0].content==='New copy' && calls[0].account!==calls[1].account && calls[0].date==='2099-07-01T18:00' && calls[1].date==='2099-12-02T09:15'")
        assert card.locator('[data-when] input').input_value()=='2099-12-02T09:15'
        page.locator('[data-save]').click()
        assert page.evaluate("calls.length===3 && calls[2].account===calls[1].account && calls[2].date===calls[1].date")
        assert not errors,errors
        print('PASS',tab,w)
    browser.close()
