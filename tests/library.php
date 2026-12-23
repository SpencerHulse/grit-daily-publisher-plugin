<?php
namespace GritDailyDashboard;
if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !current_user_can(CAPABILITY)) exit;
(static function(){
    global $wpdb;
    $check = static function($value,$why){ if(!$value) throw new \RuntimeException($why); };
    $sites=['local'=>['url'=>'https://fixture.test','label'=>'Local','user'=>'one'],'other'=>['url'=>'https://other.test','label'=>'Other','user'=>'two']];
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $sites['local']['secret']=base64_encode($nonce.sodium_crypto_secretbox('local',$nonce,hash('sha256',wp_salt('auth'),true)));
    $sites['duplicate']=$sites['local'];
    $accounts=static fn()=>$sites;
    add_filter('pre_option_grit_sites',$accounts);
    $group=site_group($sites['local']['url']);
    $table=library_table();
    $ids=[];
    $ajax=static function($args) {
        $_POST=$_REQUEST=wp_slash($args+['nonce'=>wp_create_nonce('grit_library')]);
        $stop=static fn()=>static function(){throw new \RuntimeException('done');};
        add_filter('wp_doing_ajax','__return_true');
        add_filter('wp_die_ajax_handler',$stop);
        ob_start();
        try { do_action('wp_ajax_grit_library'); }
        catch (\RuntimeException $e){if($e->getMessage()!=='done')throw $e;}
        finally {
            $result=json_decode(ob_get_clean(),true);
            remove_filter('wp_doing_ajax','__return_true');
            remove_filter('wp_die_ajax_handler',$stop);
        }
        return $result['data']['rows'] ?? $result['data'];
    };
    try {
        $check(library_install(),'schema');
        $pace=library_pace(['checked'=>100],160,25);
        $check(library_pace(['checked'=>160,'pace'=>$pace],280,0)===[[60,25],[120,0]],'pace includes sparse pages');
        $check(!library_pace(['checked'=>160,'pace'=>$pace],5000,25),'reset stale pace');
        foreach (['Older post','Solar battery technology','Secret'] as $i=>$title) {
            $ids[]=wp_insert_post(['post_type'=>'post','post_title'=>$title,'post_status'=>'publish',
                'post_content'=>'Solar battery technology and emerging trends.',
                'post_password'=>$i===2?'hidden':'','post_date'=>date('Y-m-d H:i:s',time()-86400*(5-$i))]);
        }
        $original=$GLOBALS['wp_query'];
        $GLOBALS['wp_query']=new \WP_Query(['p'=>$ids[0]]);
        try {
            $robots=['index'=>'index','follow'=>'follow'];
            $check(apply_filters('rank_math/frontend/robots',$robots)===$robots,'respect Rank Math defaults');
            update_post_meta($ids[0],'_grit_indexing','noindex');
            update_post_meta($ids[0],'_grit_canonical_url','https://fixture.test/source');
            $check(apply_filters('rank_math/frontend/canonical','original')==='https://fixture.test/source','canonical override');
            $check(apply_filters('rank_math/frontend/robots',$robots)===['follow'=>'follow','index'=>'noindex'],'preserve follow');
            delete_post_meta($ids[0],'_grit_indexing');
            delete_post_meta($ids[0],'_grit_canonical_url');
        } finally {
            $GLOBALS['wp_query']=$original;
        }
        delete_transient('grit_library_total');
        $result=rest_do_request(new \WP_REST_Request('GET','/grit-daily/v1/library'));
        $page=$result->get_data();
        $check($result->get_status()===200 && count($page['rows'])<=25,'route');
        $check(!empty($page['rows'][0]['modified']),'connector supplies modification date');
        $count = (int)$wpdb->get_var("SELECT COUNT(*) FROM $wpdb->posts WHERE post_type='post' AND post_status IN ('publish','future','pending','draft') AND post_password=''");
        $check($page['total']===$count && (int)get_transient('grit_library_total')===$count,'archive total');
        $check(!in_array($ids[2],array_column($page['rows'],'id')),'password leak');
        $check(count(library_accounts())===2,'duplicate accounts');
        $calls=0;
        $loop=static function($initial,$args,$url) use (&$calls,$page) {
            $calls++;
            return ['response'=>['code'=>200],'headers'=>[], 'body'=>wp_json_encode($page)];
        };
        $enable=static fn()=>1;
        $previous=get_option('grit_library_progress',[]);
        $scheduled=wp_next_scheduled('grit_library_tick');
        add_filter('pre_option_grit_library_enabled',$enable);
        add_filter('pre_http_request',$loop,10,3);
        try {
            update_option('grit_library_progress',[],false);
            library_tick();
            library_tick();
            $check(wp_next_scheduled('grit_library_tick') && get_option('grit_library_progress')['sites'][$group]['total']===$count,'cron and progress');
            ob_start();
            library_screen();
            $check(str_contains(ob_get_clean(),'data-index-start'),'progress panel');
            $check($calls===1,'sync request limit');
            $now=time();
            $other=site_group($sites['other']['url']);
            $mixed=['sites'=>[$group=>['cursor'=>190],$other=>['complete'=>$now,'due'=>$now+7200]]];
            $check(library_plan([$group,$other],$mixed,$now)===[$group,0,false],'unfinished outlet');
            $check(library_plan([$group,$other],$mixed,$now+7200)===[$other,1,true],'incremental due');
            $mixed['sites'][$other]['due']=$now+31*DAY_IN_SECONDS;
            $mixed['sites'][$other]['weekly']=$now+WEEK_IN_SECONDS;
            $check(!library_plan([$other],$mixed,$now+WEEK_IN_SECONDS),'legacy weekly deadline ignored');
            $check(library_plan([$other],$mixed,$now+30*DAY_IN_SECONDS)===[$other,0,false],'monthly');
            update_option('grit_library_progress',$mixed,false);
            $check(run_locked_delivery($ids[0],'local',static function() use ($check) {
                $check(publishing_busy(),'delivery visible');
                library_tick();
                do_action('grit_repair_tick');
                do_action('grit_verify_tick');
            }),'publishing lock');
            foreach (['grit_verify_tick','grit_repair_tick'] as $hook) {
                $check(wp_next_scheduled($hook),'maintenance rescheduled');
                wp_clear_scheduled_hook($hook);
            }
            wp_schedule_single_event($now+10,'grit_paced_delivery',['fixture']);
            library_tick();
            wp_clear_scheduled_hook('grit_paced_delivery',['fixture']);
            update_option('grit_maintenance_after',$now+600,false);
            library_tick();
            delete_option('grit_maintenance_after');
            $check($calls===1 && get_option('grit_library_progress')===$mixed,'no cursor movement or requests during deferral');
            $check(!publishing_busy(),'priority released');
            $peer=new \wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
            try {
                $lock='grit-maint-'.md5(DB_NAME.':'.library_table());
                $check($peer->get_var($peer->prepare('SELECT GET_LOCK(%s,0)',$lock)),'parallel worker');
                library_tick();
                $check($calls===1 && get_option('grit_library_progress')===$mixed,'shared maintenance exclusion');
            } finally {
                $peer->close();
            }
            $check(maintenance_step('grit_library_tick',static function() use ($check,$ids) {
                $check(run_locked_delivery($ids[0],'local',static fn()=>true),'maintenance never blocks delivery');
            }),'maintenance resumes');
            $mixed['sites'][$other]['retry']=$now+600;
            $check(!library_plan([$other],$mixed,$now),'backoff');
            wp_update_post(['ID'=>$ids[1],'post_content'=>'Solar battery technology revised.']);
            $req=new \WP_REST_Request('GET','/grit-daily/v1/library/changes');
            $req->set_param('since',$now-600);
            $delta=rest_do_request($req)->get_data();
            $check(!empty($delta['delta']) && in_array($ids[1],array_column($delta['rows'],'id')),'recent changes');
            $local=library_fetch(['user'=>wp_get_current_user()->user_login],true,0,$now-600);
            $check($calls===1 && $local===$delta && library_local(site_group(home_url())),'local parity without HTTP');
            $req->set_param('generation',$delta['generation']);
            $guard=static function($sql) use ($wpdb) {
                if (str_contains($sql,$wpdb->posts)) throw new \RuntimeException('Idle sync queried posts');
                return $sql;
            };
            add_filter('query',$guard);
            try {
                $idle=rest_do_request($req)->get_data();
            } finally {
                remove_filter('query',$guard);
            }
            $check(!empty($idle['unchanged']) && !$idle['rows'],'idle scan skipped');
            wp_update_post(['ID'=>$ids[1],'post_content'=>'Solar battery technology revised again.']);
            $changed=rest_do_request($req)->get_data();
            $check(!empty($changed['rows']) && $changed['generation']!==$delta['generation'],'post save invalidates scan');
            $req->set_param('generation','');
            $req->set_param('after',$ids[0]-1);
            $recent=rest_do_request($req)->get_data();
            $check(in_array($ids[0],array_column($recent['rows'],'id')),'new backdated article');
            $check(library_store($group,0,['next'=>0,'rows'=>[],'delta'=>true,'removed'=>[]],true) &&
                library_key($group.':'.$ids[0]),'unchanged index survives delta');
            $check(!library_store($group,0,$page,true),'wrong response must not delete archive');
            $mixed['last']=$now;
            update_option('grit_library_progress',$mixed,false);
            library_tick('all');
            $pending=get_option('grit_library_progress')['sites'];
            $check($pending[$group]['manual'] && $pending[$other]['manual'] && $pending[$group]['cursor']===190,'queued without losing cursor');
            $check($calls===1,'manual throttle');
            $mixed['last']=0;
            $mixed['sites'][$group]=['complete'=>$now-400,'cursor'=>190,'due'=>$now+600];
            update_option('grit_library_progress',$mixed,false);
            // Simulate a pre-upgrade remote returning a full page to a change request.
            library_tick($group);
            $failed=get_option('grit_library_progress')['sites'][$group];
            $check($failed['retry']>=$now+600 && $failed['cursor']===190,'backoff preserves archive position');
            $page=$delta;
            $loopDelta=static fn()=>['response'=>['code'=>200],'headers'=>[], 'body'=>wp_json_encode($page)];
            add_filter('pre_http_request',$loopDelta,11,3);
            update_option('grit_library_progress',$mixed,false);
            library_tick($group);
            remove_filter('pre_http_request',$loopDelta,11);
            $done=get_option('grit_library_progress')['sites'][$group];
            $check($done['due']>=$now+7200 && $done['cursor']===190 && !$done['error'],'remote schedule after manual check');
            $host=site_group(home_url());
            $check(!$wpdb->get_var($wpdb->prepare("SELECT 1 FROM $table WHERE outlet=%s LIMIT 1",$host)),"Use a disposable test site with no local library entries");
            $hostAccounts=static fn()=>['host'=>['url'=>home_url(),'user'=>wp_get_current_user()->user_login]];
            add_filter('pre_option_grit_sites',$hostAccounts,11);
            try {
                update_option('grit_library_progress',['sites'=>[$host=>['complete'=>$now-400]]],false);
                $beforeCalls=$calls;
                library_tick();
                $done=get_option('grit_library_progress')['sites'][$host];
                $check($done['due']>=$now+900 && $done['due']<=$now+960 && $calls===$beforeCalls,'local schedule');
            } finally {
                remove_filter('pre_option_grit_sites',$hostAccounts,11);
                $wpdb->delete($table,['outlet'=>$host]);
            }
        } finally {
            update_option('grit_library_progress',$previous,false);
            if (!$scheduled) wp_clear_scheduled_hook('grit_library_tick');
            remove_filter('pre_http_request',$loop,10);
            remove_filter('pre_option_grit_library_enabled',$enable);
        }
        $key=$group.':'.$ids[1];
        $check(library_key($key)['title']==='Solar battery technology','lookup');
        $check(count($ajax(['keyword'=>'battery','state'=>'publish']))>=2,'keyword');
        $check(count($ajax(['mode'=>'links','outlet'=>$group,'text'=>'solar battery technology','internal'=>'1']))>0,'suggestions');
        $check(in_array($ids[0],array_column($ajax(['reverse'=>$key]),'pid')),'reverse');
        $html=normalize_article('<p>Read <a href="https://fixture.test/solar" data-grit-outlet="'.$group.'">solar news</a>.</p>');
        foreach ($sites as $account=>$site) {
            $job=delivery_job($site,['status'=>'draft'],'Test',$html);
            $content=$job['post']['content'];
            $check(!str_contains($content,'data-grit') && str_contains($content,'solar news') && str_contains($content,'href=')===($account!=='other'),'scope');
        }
        $wpdb->update($table,['blocked'=>1],['outlet'=>$group,'pid'=>$ids[1]]);
        $check(!$ajax(['mode'=>'links','outlet'=>$group,'keyword'=>'Solar battery technology','internal'=>'1','target'=>$key]),'excluded target');
        $urls=\GritDailyLibrary\article_links('<a href="/solar/#top">go</a><a href="mailto:x">skip</a><a href="https://other.test/gone">missing</a>');
        $check(count($urls)===2,'extract links');
        $fixture=[];
        foreach (['old','solar'] as $i=>$slug) {
            $fixture[]=['id'=>$ids[$i],'title'=>'Solar battery technology','slug'=>$slug,'url'=>"https://fixture.test/$slug/",
                'stamp'=>gmdate('Y-m-d H:i:s',$now-100+$i),'links'=>$i?[]:$urls]+$delta['rows'][0];
        }
        $fixture[0]['modified']=gmdate('Y-m-d H:i:s',time()-800*DAY_IN_SECONDS);
        $fixture[1]['modified']=gmdate('Y-m-d H:i:s',time()-250*DAY_IN_SECONDS);
        $check(library_store($group,0,['next'=>0,'rows'=>$fixture]),'index graph');
        foreach ([6=>2,12=>1,24=>1,36=>0] as $age=>$expected)
            $check(count($ajax(['age'=>(string)$age,'outlet'=>$group]))===$expected,'modified date filter '.$age);
        $wpdb->update($table,['status'=>'future','stamp'=>time()-1800,'modified'=>0],['outlet'=>$group,'pid'=>$ids[0]]);
        $check(count($ajax(['audit'=>'overdue','outlet'=>$group]))===1,'late schedule');
        $wpdb->update($table,['status'=>'publish'],['outlet'=>$group,'pid'=>$ids[0]]);
        $check(count($ajax(['age'=>'unknown']))===1,'unknown date');
        library_store($group,0,['next'=>0,'rows'=>$fixture]);
        $check(array_column($ajax(['audit'=>'orphan']),'pid')==[$ids[0]],'orphan filter');
        $missing=$ajax(['audit'=>'missing']);
        $check(count($missing)===1 && array_column($missing[0]['missing'],'href')===['https://other.test/gone'],'missing link');
        $wpdb->update($table,['blocked'=>0],['outlet'=>$group,'pid'=>$ids[1]]);
        $check(!$ajax(['reverse'=>$key]),'already linked');
        $preflight=link_preflight([['title'=>'Solar','slug'=>'solar','outlets'=>[$group=>['account'=>'local']],
            'hrefs'=>[['url'=>'/solar/'],['url'=>'https://other.test/gone']]]]);
        $check(count($preflight)===2 && str_contains($preflight[0],'slug already indexed') && str_contains($preflight[1],'gone'),'local checks');
        $_POST['dest']=$other;
        $gone='https://other.test/gone';
        delete_transient('grit_head_'.md5($gone));
        $heads=0;
        $head=static function($result,$args,$url) use (&$heads,$gone,$check) {
            $check($args['method']==='HEAD' && !$args['redirection'] && $url===$gone,'scoped HEAD');
            $heads++;
            return ['response'=>['code'=>404]];
        };
        add_filter('pre_http_request',$head,10,3);
        try {
            $check(str_contains($ajax(['mode'=>'verify','url'=>$gone,'dest'=>$other]),'404'),'individual verification');
            $check(link_verify('https://outside.test/')==='Unavailable','reject unconnected URL');
            $check(str_contains(link_verify($gone),'404') && str_contains(link_verify($gone),'404') && $heads===1,'cached verification');
        } finally {
            remove_filter('pre_http_request',$head);
            delete_transient('grit_head_'.md5($gone));
        }
        $check(count($ajax(['audit'=>'broken']))===1,'confirmed from single check');
        $body='<!-- wp:paragraph --><p><a class="vendor" href="'.$gone.'"><em>Visit</em></a> and <a href="'.$gone.'#section">read</a> <a href="https://example.org/">other</a></p><!-- /wp:paragraph -->';
        wp_update_post(['ID'=>$ids[0],'post_content'=>$body]);
        $rest=static function($initial,$args,$url) {
            parse_str(wp_parse_url($url,PHP_URL_QUERY),$params);
            $req=new \WP_REST_Request('POST',$params['rest_route']);
            $req->set_header('Content-Type','application/json');
            $req->set_body($args['body']);
            $response=rest_do_request($req);
            return ['response'=>['code'=>$response->get_status()],'body'=>wp_json_encode($response->get_data()),'headers'=>[]];
        };
        add_filter('pre_http_request',$rest,10,3);
        try {
            $args=['mode'=>'repair','url'=>$gone,'key'=>$group.':'.$ids[0]];
            $preview=$ajax($args+['operation'=>'preview']);
            $check(($preview['count'] ?? 0)===2,'preview both occurrences '.wp_json_encode($preview));
            wp_update_post(['ID'=>$ids[0],'post_content'=>$body.' changed']);
            $error=$ajax($args+['operation'=>'remove','version'=>$preview['version']]);
            $check(is_string($error) && str_contains($error,'changed') && get_post($ids[0])->post_content===$body.' changed','stale repair rejected');
            $preview=$ajax($args+['operation'=>'preview']);
            $replace=$args+['operation'=>'replace','version'=>$preview['version']];
            $check(is_string($ajax($replace+['replacement'=>'javascript:alert(1)'])),'unsafe replacement');
            $saved=$ajax($replace+['replacement'=>'https://example.org/new']);
            $expected=str_replace([$gone.'#section',$gone],'https://example.org/new',$body).' changed';
            $check(!empty($saved['indexed']) && get_post($ids[0])->post_content===$expected,'replace with formatting '.wp_json_encode($saved));
            $check(!$ajax(['audit'=>'broken']),'replacement clears report');
            wp_update_post(['ID'=>$ids[0],'post_content'=>$body]);
            library_store($group,0,['next'=>0,'rows'=>$fixture]);
            $preview=$ajax($args+['operation'=>'preview']);
            $saved=$ajax($args+['operation'=>'remove','version'=>$preview['version']]);
            $expected='<!-- wp:paragraph --><p><em>Visit</em> and read <a href="https://example.org/">other</a></p><!-- /wp:paragraph -->';
            $check(!empty($saved['indexed']) && get_post($ids[0])->post_content===$expected,'unwrap without changing markup '.wp_json_encode($saved));
            $fixture[0]['links']=$fixture[1]['links']=[$gone];
            $restore=function() use ($fixture,$group,$body) {
                foreach ($fixture as $article) wp_update_post(['ID'=>$article['id'],'post_content'=>$body]);
                library_store($group,0,['next'=>0,'rows'=>$fixture]);
            };
            $restore();
            $bulk=['mode'=>'bulk_repair','url'=>$gone];
            $review=$ajax($bulk+['step'=>'review']);
            $check(count($review['articles'])===2,'all matching posts');
            $queue=$bulk+['step'=>'start','token'=>$review['token']];
            $check(is_string($ajax($bulk+['step'=>'start','token'=>'stale','operation'=>'remove'])),'review required');
            $check(is_string($ajax($queue+['operation'=>'replace','replacement'=>'javascript:alert(1)'])),'unsafe bulk replacement');
            $advance=static function() {
                $run=get_option('grit_repair_run');
                $run['next']=time()-1;
                update_option('grit_repair_run',$run,false);
                wp_clear_scheduled_hook('grit_repair_tick');
                do_action('grit_repair_tick');
                return get_option('grit_repair_run');
            };
            $run=$ajax($queue+['operation'=>'remove']);
            $check($run['running'] && !$run['done'] && wp_next_scheduled('grit_repair_tick'),'deferred repair');
            $check(is_string($ajax($queue+['operation'=>'remove'])),'duplicate bulk start');
            $run=$advance();
            $check($run['done']===1 && !$run['issues'] && get_post($ids[0])->post_content===$expected &&
                get_post($ids[1])->post_content===$body,'one removal per tick '.wp_json_encode($run));
            do_action('grit_repair_tick');
            $check(get_post($ids[1])->post_content===$body,'repair cooldown');
            $stop=$ajax($bulk+['step'=>'stop','id'=>$run['id']]);
            $check(!$stop['running'] && !wp_next_scheduled('grit_repair_tick'),'stop remaining repairs');
            $check(is_string($ajax($queue+['operation'=>'remove'])),'changed targets require review');
            $restore();
            $run=$ajax($queue+['operation'=>'replace','replacement'=>'https://example.org/fixed']);
            $advance();
            $run=$advance();
            $check(!$run['running'] && $run['done']===2 && !$run['issues'] && !$ajax(['audit'=>'broken']),'complete bulk replacement');
            foreach ($fixture as $article) {
                $check(substr_count(get_post($article['id'])->post_content,'https://example.org/fixed')===2,'both occurrences updated');
            }
            $history=$ajax(['mode'=>'history']);
            $check($history[0]['batch']===$run['id'] && !isset($history[0]['receipt']),'batch history');
            $undo=['mode'=>'bulk_repair','step'=>'start','operation'=>'undo'];
            $queued=$ajax($undo+['batch'=>$run['id']]);
            $check($queued['total']===2,'undo batch queued');
            $advance();
            $undone=$advance();
            $check(!$undone['issues'] && get_post($ids[1])->post_content===$body && get_post($ids[0])->post_content===$body,'restore exact tags and fragments');
            $restore();
            $ajax($queue+['operation'=>'remove']);
            wp_update_post(['ID'=>$ids[0],'post_content'=>'New text without that link']);
            $advance();
            $run=$advance();
            $check(count($run['issues'])===1 && get_post($ids[0])->post_content==='New text without that link' &&
                get_post($ids[1])->post_content===$expected,'preserve changed post and continue');
            $entry=$ajax(['mode'=>'history'])[0];
            $ajax($undo+['change'=>$entry['id']]);
            wp_update_post(['ID'=>$ids[1],'post_content'=>'Later editorial change']);
            $check(count($advance()['issues'])===1 && get_post($ids[1])->post_content==='Later editorial change','undo refuses later edits');
            wp_update_post(['ID'=>$ids[1],'post_content'=>$expected]);
            $ajax($undo+['change'=>$entry['id']]);
            $check(!$advance()['issues'] && get_post($ids[1])->post_content===$body,'single removal undo');
            $restore();
            $redirectMock=static function($response,$args,$url) use ($gone,$check) {
                $check($url===$gone && $args['method']==='HEAD' && !$args['redirection'],'no redirect follow');
                return ['response'=>['code'=>301],'headers'=>['location'=>'/destination']];
            };
            delete_transient('grit_head_'.md5($gone));
            add_filter('pre_http_request',$redirectMock,5,3);
            remove_filter('pre_http_request',$rest);
            try {
                $check(str_contains($ajax(['mode'=>'verify','url'=>$gone,'dest'=>$other]),'301'),'verify redirect');
            } finally {
                remove_filter('pre_http_request',$redirectMock,5);
                add_filter('pre_http_request',$rest,10,3);
                delete_transient('grit_head_'.md5($gone));
            }
            $redirects=$ajax(['audit'=>'redirect']);
            $check(count($redirects)===2 && $redirects[0]['missing'][0]['location']==='https://other.test/destination','relative redirect');
            $check(!redirect_location($gone,'javascript:alert(1)') && !redirect_location($gone,'https://user:pass@example.org'), 'unsafe redirect');
            $red=$bulk+['kind'=>'redirect'];
            $token=$ajax($red+['step'=>'review'])['token'];
            $job=$ajax($red+['step'=>'start','operation'=>'replace','token'=>$token,'replacement'=>'https://other.test/destination']);
            $advance();
            $check(!$advance()['issues'] && !$ajax(['audit'=>'redirect']) && str_contains(get_post($ids[0])->post_content,'other.test/destination'),'redirect repairs');
            $ajax($undo+['batch'=>$job['id']]);
            $advance();
            $check(!$advance()['issues'] && get_post($ids[0])->post_content===$body,'undo redirects');
            $restore();
            $source='<h2>Solar battery</h2><p>See <a href="https://other.test/">Solar battery</a> and Solar battery technology.</p>';
            $candidates=$fixture;
            foreach ($candidates as $i=>$candidate) {
                $candidates[$i]['sample']='New Solar battery technology today.';
                $candidates[$i]['links']=[];
                wp_update_post(['ID'=>$candidate['id'],'post_content'=>$source]);
            }
            $dest=$ids[1]+1000;
            $candidates[]=['id'=>$dest,'stamp'=>gmdate('Y-m-d H:i:s',$now),'url'=>'https://fixture.test/target','links'=>[]]+$fixture[1];
            library_store($group,0,['next'=>0,'rows'=>$candidates]);
            $insert=$bulk;
            $insert['url']='https://fixture.test/target';
            $insert+=['step'=>'start','destination'=>$group.':'.$dest,'operation'=>'insert','limit'=>1,
                'selected'=>wp_json_encode([$group.':'.$ids[0]=>'Solar battery',$group.':'.$ids[1]=>'Solar battery'])];
            $job=$ajax($insert);
            $check(($job['total'] ?? 0)===2,'approved insertion '.wp_json_encode($job));
            $linked=str_replace('and Solar battery','and <a href="https://fixture.test/target">Solar battery</a>',$source);
            $step=$advance();
            $check(get_post($ids[0])->post_content===$linked && get_post($ids[1])->post_content===$source,'first eligible span only '.wp_json_encode($step));
            $check(!$advance()['issues'] && get_post($ids[1])->post_content===$linked,'second article linked');
            $ajax($insert);
            $check(count($advance()['issues'])===1 && count($advance()['issues'])===2,'per article cap');
            $insert['limit']=3;
            $ajax($insert);
            $check(count($advance()['issues'])===1 && count($advance()['issues'])===2 && get_post($ids[1])->post_content===$linked,'prevent live duplicates');
            $ajax($undo+['batch'=>$job['id']]);
            $advance();
            $check(!$advance()['issues'] && get_post($ids[0])->post_content===$source && get_post($ids[1])->post_content===$source,'undo both insertions');
            $wpdb->update($table,['cats'=>'Sponsored Content'],['outlet'=>$group,'pid'=>$ids[1]]);
            $check(is_string($ajax($insert)),'exclude sponsored article');
        } finally {
            $wpdb->query($wpdb->prepare('DELETE FROM '.library_table().'_history WHERE source LIKE %s',$group.':%'));
            wp_clear_scheduled_hook('grit_repair_tick');
            delete_option('grit_repair_run');
            delete_option('grit_repair_targets');
            remove_filter('pre_http_request',$rest);
        }
        $fixture[0]['links']=[$gone,'https://other.test/second'];
        $fixture[1]['links']=[$gone];
        $check(library_store($group,0,['next'=>0,'rows'=>$fixture]),'queue fixtures');
        $start=['audit'=>'missing','mode'=>'verify_start','outlet'=>$group];
        $requests=[];
        $mock=static function($initial,$args,$url) use (&$requests,$check) {
            $check($args['method']==='HEAD' && !$args['redirection'],'safe queue request');
            $requests[]=$url;
            return ['response'=>['code'=>404]];
        };
        add_filter('pre_http_request',$mock,10,3);
        try {
            $run=$ajax($start+['keyword'=>'absentfixture']);
            $check($run['total']===0,'respect search filters');
            $run=$ajax($start);
            $check($run['total']===2 && !$requests && wp_next_scheduled('grit_verify_tick'),'deduplicate and defer');
            $tick=static function() {
                $run=get_option('grit_verify_run');
                $run['next']=time()-1;
                update_option('grit_verify_run',$run,false);
                wp_clear_scheduled_hook('grit_verify_tick');
                do_action('grit_verify_tick');
                return get_option('grit_verify_run');
            };
            $run=$tick();
            $check($run['done']===1 && count($requests)===1 && $run['next']>=time()+59,'single check');
            do_action('grit_verify_tick');
            $check(count($requests)===1 && $ajax($start)['done']===1,'cooldown and repeated start');
            $run=$tick();
            $check(!$run['running'] && $run['broken']===2 && count(array_unique($requests))===2,'completed scan');
            $check(count($ajax(['audit'=>'broken']))===2,'confirmed after bulk run');
            $metrics=['mode'=>'health','refresh'=>'1'];
            $stats=$ajax($metrics)['counts'];
            $check($stats[$group]['broken']===2 && !$stats[$other]['broken'],'count affected source articles once');
            $wpdb->update($table.'_verify',['result'=>'Redirect · HTTP 301'],['digest'=>hash('sha256','https://other.test/second')]);
            $fixture[0]['links'][]='/solar/';
            library_store($group,0,['next'=>0,'rows'=>$fixture]);
            $stats=$ajax($metrics)['counts'];
            foreach (['orphan'=>1,'opportunity'=>1,'broken'=>2,'redirect'=>1] as $audit=>$expected) {
                $matches=$ajax(['audit'=>$audit,'outlet'=>$group]);
                $check($stats[$group][$audit]===$expected && count($matches)===$expected,'health drilldown '.$audit.' '.wp_json_encode($stats));
                $check(!$ajax(['audit'=>$audit,'outlet'=>$other]),'outlet isolation');
            }
            $redirects=$ajax(['audit'=>'redirect']);
            $check(array_column($redirects[0]['missing'],'href')===['https://other.test/second'],'only redirect details');
            $wpdb->update($table,['blocked'=>1],['outlet'=>$group,'pid'=>$ids[1]]);
            $check(!$ajax($metrics)['counts'][$group]['opportunity'] && !$ajax(['audit'=>'opportunity']),'exclude blocked opportunities');
            $wpdb->update($table,['blocked'=>0],['outlet'=>$group,'pid'=>$ids[1]]);
            array_pop($fixture[0]['links']);
            library_store($group,0,['next'=>0,'rows'=>$fixture]);
            $check(str_contains($ajax(['audit'=>'missing'])[0]['missing'][0]['result'],'404'),'show result');
            $ajax($start);
            $check(!$ajax(['mode'=>'verify_stop'])['running'] && !wp_next_scheduled('grit_verify_tick'),'stop queue');
            $ajax($start);
            foreach ($fixture as &$article) $article['links']=[];
            unset($article);
            library_store($group,0,['next'=>0,'rows'=>$fixture]);
            $check($tick()['broken']===0 && count($requests)===2,'removed link skipped');
        } finally {
            remove_filter('pre_http_request',$mock);
            wp_clear_scheduled_hook('grit_verify_tick');
            delete_option('grit_verify_run');
            foreach ($requests as $url) delete_transient('grit_head_'.md5($url));
        }
        $batch=[];
        for ($i=1;$i<=25;$i++) $batch[]=['id'=>$i]+$delta['rows'][0];
        $queries=get_num_queries();
        $check(library_store($group,0,['next'=>0,'rows'=>$batch]) && get_num_queries()-$queries<=4,'bounded page writes');
        $check(library_store($group,0,['next'=>0,'rows'=>[]]) && !library_key($key),'cleanup');
        echo "PASS library sync, private exclusion, local search, suggestions, reverse, outlet scoping and reconciliation\n";
    } finally {
        delete_transient('grit_library_total');
        foreach ($ids as $id) wp_delete_post($id,true);
        $wpdb->delete($table,['outlet'=>$group]);
        if (function_exists(__NAMESPACE__.'\link_table')) $wpdb->delete(link_table(),['src'=>$group]);
        remove_filter('pre_option_grit_sites',$accounts);
    }
})();
