"""Run with the directory of local HTML fixtures rendered by stability.php as argument. Optionally pass the local WordPress TinyMCE directory second."""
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
        if len(sys.argv)>2:
            base='https://fixture.test/tinymce/'
            page.route(base+'**', lambda r:r.fulfill(path=Path(sys.argv[2])/r.request.url[len(base):].split('?')[0]))
            page.add_script_tag(url=base+'tinymce.min.js')
            page.evaluate("window.wp={editor:{getDefaultSettings:()=>({tinymce:{skin:false,content_css:false}})}}")
        page.add_style_tag(path=assets / 'dashboard.css')
        page.evaluate("""()=>{
        const dir=document.querySelector('[data-grit-pending-outlets]');
        dir.dataset.url='/ajax';
        window.ajaxurl='/ajax';window.calls=[];window.firstDraft=false;
        window.fetch=async(url,{body})=>{
    if(body.get('action')==='grit_pending_outlet'){
      const a=body.get('account');
      const author=window.firstDraft?'Sam':'Zoë';
      window.firstDraft=true;
      return {ok:true,json: async()=>({success:true,data:{count:1,html:'<ul class="grit-draft-list"><li class="grit-result-row"><div class="grit-result-main"><label><input type="checkbox" hidden data-edit-post="5" data-destination="'+a+'" data-outlet="My Site"> Article</label><small>'+author+' · Edited yesterday · News</small></div><div class="grit-result-side">Edit</div></li></ul>'}})};
    }
    if(body.get('action')==='grit_refresh_publication')return {json:async()=>({success:true,data:{apple_news_url:'https://apple.news/delayed'}})};
    if(body.get('action')==='grit_featured_media')return {json:async()=>({success:true,data:{image:'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=='}})};
    const controls=`<figure class="grit-featured-preview" data-media="5"><span role="status"></span></figure>
      <div class="grit-bulk-metadata" data-grit-revision-author>
      <label data-existing-credit><input data-meta="featured_credit" data-previous="hash" value="Credit"></label>
      <select name="indexing"><option selected value="index">Index</option><option value="noindex">Noindex</option></select>
      <input type="url" name="canonical_url"><input data-meta="slug" value="previous"><input data-meta="tags" value="Old">
      <textarea data-meta="seo">Original</textarea>
      <details><summary>Choose categories</summary><p data-grit-category-search hidden><input type="search"></p>
      <div class="grit-category-grid"><label><input type="checkbox" value="2" checked>News</label><label><input type="checkbox" value="7">Technology</label></div></details></div>
      <input type="file" name="images[0]" data-limit="2048">
      <div hidden data-replacement><input data-caption><button data-undo-image>Undo replacement</button></div>
      <div data-grit-revision-author><input hidden data-grit-publishing-account>
      <div data-grit-author-search hidden><input type="search" data-grit-author-query><input hidden data-grit-author-label>
      <div data-grit-author-results hidden><small data-grit-author-status></small><div data-grit-author-options></div></div></div>
      <div data-grit-author-fallback><select data-grit-author-select><option value="">Keep current</option><option data-name="Jane" value="9">Jane</option></select></div></div>`;
    if(body.get('operation')==='load')return {json:async()=>({success:true,data:{controls,backdate:true,title:'Article',content:'<p>Body</p>',version:'snapshot'}})};
    if(body.get('operation')==='validate'){
        window.dates=JSON.parse(body.get('dates'));
        return {json:async()=>dates.includes('2030-03-10T02:30') ? {success:false,data:{index:1,message:'Invalid Eastern time'}}:{success:true}};
    }
    if(body.get('operation')==='publish'){
        const url=window.published++?'':'https://apple.news/immediate';
        return {json:async()=>({success:true,data:{status:'publish',link:'https://example.org/live',apple:{url,record:1,destination:'test',nonce:'fixture'}}})};
    }
    calls.push(Object.fromEntries(body));
    return {json:async()=>calls.length===2?{success:false,data:'Stale edit'}:{success:true,data:{status:body.get('status'),message:'Confirmed'}}};
        }
    }""")
        for script in ['body-editor.js','author-search.js','featured-preview.js','embeds.js','revision-tools.js','pending.js']:
            page.add_script_tag(path=assets / script)
        boxes=page.locator('[data-edit-post]')
        assert boxes.count()==19
        search=page.locator('[data-draft-filter] input')
        boxes.nth(1).check()
        search.fill('zoe')
        assert page.locator('[data-edit-post]:visible').count()==1
        assert page.locator('[data-edit-post]:checked').count()==0
        page.locator('[data-all]').check()
        assert page.locator('[data-edit-post]:checked').count()==1
        search.fill('no matches here')
        assert page.locator('[data-publish]').is_disabled()
        search.fill('')
        page.locator('[data-all]').check()
        assert page.locator('[data-edit-post]:checked').count()==19
        page.locator('[data-all]').uncheck()
        boxes.nth(0).check()
        boxes.nth(1).check()
        page.locator('[data-edit]').click()
        card=page.locator('[data-items] section:visible')
        card.locator('[name=indexing]').select_option('noindex')
        card.locator('[name=canonical_url]').fill('https://example.org/source')
        card.locator('[data-meta=featured_credit]').fill('Updated')
        card.locator('[data-meta=slug]').fill('updated')
        card.locator('[data-meta=tags]').fill('')
        card.locator('[data-meta=seo]').fill('Description')
        card.locator('summary').click()
        card.locator('[data-grit-category-search] input').fill('tech')
        assert not card.get_by_text('News',exact=True).is_visible()
        card.locator('[value="7"]').check()
        card.locator('[type=text]').fill('A new title')
        card.locator('.grit-featured-preview img').wait_for()
        card.locator('[data-grit-author-query]').click()
        card.get_by_role('button',name='Jane').click()
        if len(sys.argv)>2:
            card.frame_locator('iframe').locator('body').fill('New copy')
            card.get_by_role('button',name='HTML').click()
            assert 'New copy' in card.locator('.grit-body-editor textarea:visible').input_value()
            card.get_by_role('button',name='Visual').click()
        else:
            card.locator('.grit-body-editor textarea:visible').fill('New copy')
        if len(sys.argv)>2:
            card.get_by_role('button',name='HTML').click()
        source=card.locator('.grit-body-editor textarea:visible')
        source.fill('New copy [caption width="300"]<img src="data:,"> <a href="https://example.test/">Byline</a>[/caption]<figure><img src="data:,"></figure>')
        card.locator('[data-credits-button]').click()
        page.get_by_label('Body image 1 credit').fill('Photographer')
        page.get_by_label('Body image 2 credit').fill('Second')
        page.get_by_role('button',name='Apply credits').click()
        assert 'https://example.test/">Photographer</a>' in source.input_value()
        assert '<figcaption>Second</figcaption>' in source.input_value()
        page.route('https://www.youtube-nocookie.com/**',lambda route:route.fulfill(body='Test video'))
        source.fill(source.input_value()+'<p>https://youtu.be/dQw4w9WgXcQ</p>')
        card.locator('[data-preview]').click()
        page.locator('iframe[title="YouTube player"]').wait_for()
        page.get_by_role('button',name='Close preview').click()
        card.locator('[data-action]').select_option('backdate')
        assert card.locator('[data-when]').is_visible()
        card.locator('[data-action]').select_option('future')
        card.locator('[data-when] input').fill('2099-07-01T18:00')
        card.locator('[data-copy]').click()
        page.locator('[data-next]').click()
        import base64
        image={'name':'new.gif','mimeType':'image/gif','buffer':base64.b64decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==')}
        upload=card.locator('[type=file]')
        upload.set_input_files(image)
        card.locator('img[src^="blob:"]').wait_for()
        card.locator('[data-undo-image]').click()
        card.locator('img[src^="data:"]').wait_for()
        upload.set_input_files(image)
        card.locator('[data-caption]').fill('Credit')
        assert card.locator('[data-when] input').input_value()=='2099-07-01T18:00'
        card.locator('[data-when] input').fill('2030-03-10T02:30')
        page.locator('[data-save]').click()
        assert page.evaluate("calls.length===0")
        assert card.locator('[data-item-error]').text_content()=='Invalid Eastern time'
        card.locator('[data-when] input').fill('2099-12-02T09:15')
        page.locator('[data-prev]').click()
        assert card.locator('[data-when] input').input_value()=='2099-07-01T18:00'
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
        page.locator('[data-save]').click()
        assert page.locator('[data-items] section').count()==1
        assert page.evaluate("calls[0].indexing==='noindex' && calls[0].canonical_url==='https://example.org/source' && calls[0].featured_credit==='Updated' && calls[0].previous_credit==='hash' && !calls[1].featured_credit && !calls[1].indexing")
        assert page.evaluate("calls[0].slug==='updated' && calls[0].tags==='' && calls[0].seo==='Description' && calls[0].categories==='[2,7]' && !('categories' in calls[1]) && !('slug' in calls[1]) && !('seo' in calls[1]) && !('tags' in calls[1])")
        assert page.evaluate("calls[0].content.includes('New copy') && calls[0].author==='9' && !calls[1].author && !calls[1].content && calls[0].account!==calls[1].account && calls[0].date==='2099-07-01T18:00' && calls[1].date==='2099-12-02T09:15'")
        assert card.locator('[data-when] input').input_value()=='2099-12-02T09:15'
        page.locator('[data-save]').click()
        assert page.evaluate("calls.length===3 && !calls[0].replace_image && calls[1]['images[0]'].name==='new.gif' && calls[2].replacement_caption==='Credit' && calls[2]['images[0]'].name==='new.gif' && calls[2].account===calls[1].account && calls[2].date===calls[1].date")
        assert page.evaluate('!window.tinymce || !tinymce.editors.length')
        page.evaluate('window.published=0')
        boxes.nth(0).check()
        boxes.nth(1).check()
        page.locator('[data-publish]').click()
        page.locator('a[href="https://apple.news/immediate"]').wait_for()
        page.get_by_role('button',name='Apple News pending · Check again').click()
        page.locator('a[href="https://apple.news/delayed"]').wait_for()
        assert not errors,errors
        print('PASS',tab,w)
    browser.close()
