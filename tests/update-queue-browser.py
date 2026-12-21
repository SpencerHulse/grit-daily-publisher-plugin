"""Exercise both Update All buttons with deliberately stalled install responses."""
from pathlib import Path
from shutil import which
from playwright.sync_api import sync_playwright

assets = Path(__file__).resolve().parents[1] / 'plugins/grit-daily-publishing-dashboard'
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=which('chromium'))
    page = browser.new_page()
    page.set_default_timeout(5000)
    page.set_content("""
        <div data-suite-controls><button data-suite-check></button><button data-suite-all></button><span role=status></span></div>
        <input data-site-search>
        <div data-grit-connector-controls><button data-grit-check-connectors></button><button data-grit-update-connectors></button><span data-grit-connector-progress></span></div>
        <div data-grit-connector-sites></div>""")
    page.evaluate("""()=>{
        window.calls=[]; window.ajaxurl='/ajax';
        const files=['grit-daily-publishing-dashboard/grit-daily-publishing-dashboard.php','B','C'];
        for (const name of files) {
            document.body.insertAdjacentHTML('beforeend',`<li data-suite-file="${name}"><h3>${name}</h3><button data-suite-install></button><span class="grit-signal"></span></li>`);
            document.querySelector('[data-grit-connector-sites]').insertAdjacentHTML('beforeend',`<details data-grit-connector-site="${name}"><summary><strong>${name}</strong><span data-grit-connector-result></span></summary><span data-grit-connector-version></span><span data-grit-connector-plugins></span></details>`);
        }
        window.fetch=async (url,{body})=>{
            const file=body.get('file'), check=body.get('mode')==='check';
            if(!check){
                calls.push(file||body.get('group'));
                await new Promise(resolve=>window.nextInstall=resolve);
            }
            const data=file===null ? {version:check?'0.8.76':'0.8.77',latest:'0.8.77',updated:!check} :
                Object.fromEntries(files.map(key=>[key,{available:check,latest:'2.0.0',state:check?'attention':'current',message:'OK'}]));
            return {ok:true,json:async()=>({success:true,data})};
        };
    }""")
    for script,button,items in [('suite-updates.js','[data-suite-all]','.grit-signal'),
                                ('connector-settings.js','[data-grit-update-connectors]','[data-grit-connector-result]')]:
        page.evaluate('calls.length=0')
        page.add_script_tag(path=assets/script)
        page.locator(button).click()
        for n in range(1,4):
            assert page.evaluate('calls.length')==n
            assert page.locator(items+'[data-state=working]').count()==1
            assert page.locator(items+'[data-state=queued]').count()==3-n
            assert page.locator(button).is_disabled()
            page.evaluate('nextInstall()')
        assert len(set(page.evaluate('calls')))==3
        if script=='suite-updates.js':
            assert page.evaluate('calls[2].includes("publishing-dashboard")')
        print('PASS',script,'one install at a time')
    browser.close()
