"""Offline Playwright test of per-outlet linking and reverse review."""
from pathlib import Path
from shutil import which
import sys
from playwright.sync_api import sync_playwright

script = Path(__file__).resolve().parents[1]/'plugins/grit-daily-publishing-dashboard/library.js'
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=which('chromium'))
    page=browser.new_page()
    page.set_default_timeout(4000)
    for edit in [False, True]:
        target='<input data-target value="solar">' if edit else ''
        group='a'*64
        panel=f"""<details open data-links data-group="{group if edit else ''}" data-pid="5">
        <select data-scope></select><input type="checkbox" data-internal checked><input type="checkbox" data-cross>
        <input data-limit value="3"><input data-keyword><button type="button" data-find>Find links</button>
        {target}<div data-results></div></details>"""
        page.set_content(f"""<form><div class="{'revision' if edit else 'grit-batch-article'}">
            <fieldset class="grit-destination" data-grit-group="{group}"><legend>News</legend>
            <select data-grit-publishing-account><option>user</option></select></fieldset>
            <div class="{'revision' if edit else 'grit-body-editor'}">{panel}
            <textarea name="content"><p><a href="https://existing.test/">Solar battery technology</a></p>
            <p>New solar battery technology today.</p></textarea><input type="checkbox" name="replace_body"></div></div></form>""")
        page.evaluate("""()=>{
            window.gritLibrary={nonce:'local'};
            window.fetch=async (_, {body})=>{
                window.query=Object.fromEntries(body);
                return {json:async()=>({success:true,data:{rows:[{title:'Solar battery technology',tags:'',cats:'',
                    url:'https://fixture.test/story',status:'publish',label:'News'}]}})}
            };
        }""")
        if not edit and len(sys.argv)>1:
            base='https://fixture.test/tinymce/'
            page.route(base+'**',lambda r:r.fulfill(path=Path(sys.argv[1])/r.request.url[len(base):].split('?')[0]))
            page.add_script_tag(url=base+'tinymce.min.js')
            page.evaluate('''()=>{
                window.wp={editor:{getDefaultSettings:()=>({tinymce:{skin:false,content_css:false}})}};
                const editor=document.querySelector('.grit-body-editor');
                editor.insertAdjacentHTML('beforeend','<div class="grit-body-modes"><button type="button">Visual</button><button type="button">HTML</button></div><div hidden><textarea id="mirror"></textarea></div>');
            }''')
            page.add_script_tag(path=script.parent/'body-editor.js')
            page.evaluate("window.dispatchEvent(new Event('load'))")
            page.wait_for_function("document.querySelector('[name=content]').hidden")
        page.add_script_tag(path=script)
        if not edit: page.get_by_text('Find links').click()
        page.locator('[data-results]').get_by_text('Insert',exact=True).evaluate('b=>b.click()')
        if not edit and len(sys.argv)>1:
            page.evaluate("()=>{const e=tinymce.get('mirror');e.setContent(e.getContent()+'<p>Added.</p>');e.fire('change')}")
        body=page.locator('[name=content]').input_value()
        assert body.count('<a ')==2 and 'https://existing.test/' in body and 'https://fixture.test/story' in body,body
        assert ('data-grit-outlet' in body)!=edit
        assert page.evaluate('query.outlet')==group
        if edit:
            assert page.locator('[name=replace_body]').is_checked()
            assert page.evaluate('query.target')=='solar'
    page.set_content('<div data-index-start></div><span data-index-summary></span><ul data-index-rows></ul><small data-sync></small><button data-sync-all>Sync all</button>')
    page.evaluate('''()=>{
        document.querySelector('[data-index-start]').dataset.indexStart=JSON.stringify({
            outlets:{one:{label:'News',count:25},two:{label:'Other',count:0}},
            state:{last:1,sites:{one:{checked:1,total:100},two:{checked:1,total:0}}}});
        window.setInterval=fn=>{window.refreshProgress=fn};
        window.fetch=async()=>({json:async()=>({success:true,data:{enabled:true,counts:{one:50},
            state:{last:2,sites:{one:{checked:2,total:100,pace:[[60,25],[120,25]]},two:{checked:1,total:0,complete:1}}}}})});
    }''')
    page.add_script_tag(path=script)
    assert page.locator('li span').all_text_contents()==['25 / 100','0 / 0']
    assert 'Estimating time remaining' in page.locator('li small').first.inner_text()
    page.evaluate('refreshProgress()')
    assert 'About 3 min remaining' in page.locator('li small').first.inner_text()
    assert 'Last successful sync' in page.locator('li small').last.inner_text()
    assert 'remaining' not in page.locator('li small').last.inner_text()
    assert page.locator('li span').all_text_contents()==['50 / 100','0 / 0']
    assert page.locator('progress').first.evaluate('p=>p.position')==0.5
    page.evaluate('''()=>{
        const original=window.fetch;
        window.requests=[];
        window.fetch=(url,options)=>{requests.push(options.body.get('manual'));return original(url,options)};
    }''')
    page.get_by_text('Sync now',exact=True).first.click()
    page.get_by_text('Sync all',exact=True).click()
    assert page.evaluate('requests')==['one','all']
    page.evaluate('''async()=>{
        const done={complete:Date.now()/1000,due:Date.now()/1000+600};
        window.fetch=async(url,options)=>{
            requests.push(options.body.get('manual'));
            return {json:async()=>({success:true,data:{enabled:true,state:{sites:{one:done,two:done}}}})};
        };
        await refreshProgress();
        await refreshProgress();
    }''')
    page.get_by_text('Sync all',exact=True).click()
    assert page.evaluate('requests')==['one','all','','all']
    page.set_content("""<div data-library><form><select name="audit"><option value="missing">Missing</option></select>
        <input name="keyword" value="solar"><select name="state"></select></form><div data-results></div></div>""")
    page.evaluate("""()=>{
        window.run={};
        window.fetch=async (_, {body})=>{
            const params=Object.fromEntries(body);
            if (params.mode==='verify_start') {
                window.filters=params;
                run={started:1,total:2,done:0,broken:0,running:true};
            }
            if (params.mode==='verify_stop') run.running=false;
            return {json:async()=>({success:true,data:params.mode?run:{verification:run,
                rows:[{title:'Story',button:'',missing:[{href:'https://fixture.test/gone',dest:'site'}]}]}})};
        };
    }""")
    page.add_script_tag(path=script)
    page.get_by_text('Verify all',exact=True).click()
    page.get_by_text('Stop verification',exact=True).wait_for()
    assert page.evaluate('filters.keyword')=='solar'
    assert page.locator('[data-single-check]').is_disabled()
    page.get_by_text('Refresh results',exact=True).click()
    page.get_by_text('Stop verification',exact=True).click()
    page.get_by_text('Verify all',exact=True).wait_for()
    assert 'Stopped' in page.locator('[role=status]').inner_text()
    page.evaluate("""()=>{
        document.querySelector('[name=audit]').add(new Option('Confirmed broken links','broken'));
        window.fetch=async (_, {body})=>{
            const params=Object.fromEntries(body);
            window.operation=params;
            const data=params.mode==='repair' ?
                (params.operation==='preview'?{version:'abc',count:2,urls:[params.url]}:{indexed:true}) :
                {rows:[{key:'article',title:'Story',button:'',missing:[{href:'https://fixture.test/gone',result:'Broken · HTTP 404'}]}]};
            return {json:async()=>({success:true,data})};
        };
    }""")
    page.select_option('[name=audit]','broken')
    page.get_by_text('Remove link',exact=True).click()
    page.get_by_text('Cancel',exact=True).click()
    assert page.evaluate('operation.operation')=='preview'
    page.get_by_text('Replace link',exact=True).click()
    page.get_by_label('Replacement URL').fill('https://fixture.test/fixed')
    page.get_by_text('Save replacement').click()
    page.get_by_text('Link replaced',exact=True).wait_for()
    assert page.evaluate('operation.version')=='abc'
    assert page.evaluate('operation.replacement')=='https://fixture.test/fixed'
    page.select_option('[name=audit]','broken')
    page.get_by_text('Remove link',exact=True).click()
    page.get_by_text('Confirm removal').click()
    page.get_by_text('Link removed',exact=True).wait_for()
    assert page.evaluate('operation.operation')=='remove'
    page.evaluate("""()=>{
        const old=window.fetch;
        window.confirm=()=>true;
        window.fetch=async(url,options)=>{
            const params=Object.fromEntries(options.body);
            if(params.mode==='bulk_repair'){
                window.bulk=params;
                if(params.step==='start') window.job={id:'run',url:params.url,total:2,done:0,issues:[],running:true};
                if(params.step==='stop') window.job.running=false;
                return {json:async()=>({success:true,data:params.step==='review'?
                    {articles:['Outlet A · First','Outlet B · Second'],token:'reviewed'}:window.job})};
            }
            const result=await (await old(url,options)).json();
            result.data.repair=window.job;
            return {json:async()=>result};
        };
    }""")
    page.select_option('[name=audit]','broken')
    page.get_by_text('Fix across articles').click()
    page.get_by_text('Outlet B · Second').wait_for()
    page.get_by_label('New URL for all articles').fill('https://fixture.test/new')
    page.get_by_text('Replace all',exact=True).click()
    page.get_by_text('Stop repairs').wait_for()
    assert page.evaluate('bulk.token')=='reviewed'
    assert page.evaluate('bulk.replacement')=='https://fixture.test/new'
    page.get_by_text('Stop repairs').click()
    page.get_by_text('Repair stopped').wait_for()
    page.get_by_text('Fix across articles').click()
    page.get_by_text('Remove all',exact=True).click()
    page.get_by_text('Stop repairs').wait_for()
    assert page.evaluate('bulk.operation')=='remove'
    page.set_content("""<div data-library><details data-link-history><summary>Link history and undo</summary><div></div></details>
        <input name=reverse value=dest data-url="https://fixture.test/target">
        <div data-insertion><input type="checkbox" data-include-cross><input data-cap value=3 type=number>
        <button data-approve>Queue selected links</button><span role=status></span></div>
        <form></form><div data-results></div></div>""")
    page.evaluate("""()=>{
        window.confirm=()=>true;
        window.fetch=async(_,{body})=>{
            const args=Object.fromEntries(body);
            let data;
            if (args.mode==='bulk_repair') {window.lastJob=args;data={};}
            else if (args.mode==='history') data=[{id:5,batch:'run',remaining:2,label:'Article',operation:'insert',changed:10}];
            else {
                window.query=args;
                data={rows:['a','b'].map(key=>({key,title:key,button:'',topic:'Solar battery',
                    sample:'Solar battery technology has improved.',status:'publish'}))};
            }
            return {json:async()=>({success:true,data})};
        };
    }""")
    page.add_script_tag(path=script)
    page.locator('mark').first.wait_for()
    assert page.evaluate('query.cross')=='0'
    page.get_by_label('Anchor for a').fill('battery technology')
    for box in page.locator('[data-results] input[type=checkbox]').all():
        box.check()
    page.get_by_text('Queue selected links').click()
    assert page.evaluate('JSON.parse(lastJob.selected)')=={'a':'battery technology','b':'Solar battery'}
    page.locator('[data-include-cross]').check()
    page.wait_for_function("window.query.cross==='1'")
    page.get_by_text('Link history and undo').click()
    page.get_by_text('Undo batch (2)').click()
    assert page.evaluate('lastJob.batch')=='run'
    page.get_by_text('Link history and undo').click()
    page.get_by_text('Undo',exact=True).click()
    assert page.evaluate('lastJob.change')=='5'
    page.set_content("""<div class="grit-dashboard"><div data-library>
        <details open data-link-health class="grit-link-health"><summary>Link health by outlet</summary>
        <div class="grit-publication-actions"><span role="status"></span><button data-health-refresh>Refresh counts</button></div>
        <div class="grit-health-grid" data-health-grid></div></details>
        <form><input name="keyword"><select name="outlet"><option value="">All outlets</option>
        <option value="two">Second</option><option value="one">First</option></select>
        <select name="state"><option value="publish">Published</option></select>
        <select name="audit"><option value="">All articles</option><option value="orphan">Orphans</option>
        <option value="broken">Broken</option><option value="redirect">Redirects</option>
        <option value="opportunity">Opportunities</option></select></form><div data-results></div></div></div>""")
    page.add_style_tag(path=script.parent/'dashboard.css')
    page.evaluate("""()=>{
        window.fetch=async(_,{body})=>{
            const args=Object.fromEntries(body);
            if(args.mode==='health') {
                window.refreshed=args.refresh;
                return {json:async()=>({success:true,data:{counts:{
                    one:{orphan:4,broken:1,redirect:2,opportunity:3,scanned:12},
                    two:{orphan:0,broken:2,redirect:0,opportunity:0,scanned:5}
                },time:1700000000}})};
            }
            window.query=args;
            return {json:async()=>({success:true,data:{rows:[]}})};
        };
    }""")
    page.add_script_tag(path=script)
    page.locator('tbody').wait_for()
    assert page.locator('tbody tr').nth(1).locator('th').inner_text()=='First'
    assert page.locator('tbody tr').first.locator('button').all_text_contents()==['4','3','2','3']
    for i,group in enumerate(['','one','two']):
        for metric in ['orphan','broken','redirect','opportunity']:
            page.fill('[name=keyword]','stale')
            page.locator('tbody tr').nth(i).locator('[data-metric='+metric+']').click()
            assert page.evaluate('query.outlet')==group
            assert page.evaluate('query.audit')==metric
            assert page.evaluate('query.keyword')==''
    page.locator('[data-health-refresh]').click()
    assert page.evaluate('refreshed')=='1'
    page.set_viewport_size({'width':375,'height':800})
    assert page.evaluate('document.documentElement.scrollWidth<=375')
    page.set_content("""<div data-library><button data-age="24">24+ months</button><form>
        <select name="state"><option value="publish">Published</option></select>
        <select name="age"><option value="6">6</option><option value="24">24</option></select>
        </form><div data-results></div></div>""")
    page.evaluate("""()=>{
        window.fetch=async(_,{body})=>{
            window.lastQuery=Object.fromEntries(body);
            const row={title:'Story',date:'Sep 1',updated:'Nov 15',button:'',key:'id',
                missing:[{href:'https://fixture.test/old',location:'https://fixture.test/current',result:'Redirect · HTTP 301'}]};
            const data=lastQuery.mode==='repair'?{count:1,urls:['old'],version:'abc'}:{rows:[row]};
            return {json:async()=>({success:true,data})};
        };
    }""")
    page.add_script_tag(path=script)
    page.locator('[data-age]').click()
    assert page.evaluate('lastQuery.age')=='24'
    assert 'Updated Nov 15' in page.locator('[data-results]').inner_text()
    page.set_content("""<div data-library><button data-seo-filter="redirect">Redirects</button>
        <form data-initial-audit="overdue" data-initial-group="one"><select name="state"></select>
        <select name="outlet"><option value="">All</option><option value="one">One</option></select>
        <select name="audit"><option value="overdue">Late</option><option value="redirect">Redirects</option></select>
        </form><div data-results></div></div>""")
    page.add_script_tag(path=script)
    assert page.evaluate("lastQuery.audit==='overdue' && lastQuery.outlet==='one'")
    page.locator('[data-seo-filter]').click()
    page.get_by_text('Replace link',exact=True).click()
    assert page.get_by_label('Replacement URL').input_value()=='https://fixture.test/current'
    assert page.evaluate('lastQuery.kind')=='redirect'
    browser.close()
    print('PASS protected links, scoped insertion, reverse edit staging')
