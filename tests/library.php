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
        return $result['data']['rows'];
    };
    try {
        $check(library_install(),'schema');
        foreach (['Older post','Solar battery technology','Secret'] as $i=>$title) {
            $ids[]=wp_insert_post(['post_type'=>'post','post_title'=>$title,'post_status'=>'publish',
                'post_content'=>'Solar battery technology and emerging trends.',
                'post_password'=>$i===2?'hidden':'','post_date'=>date('Y-m-d H:i:s',time()-86400*(5-$i))]);
        }
        delete_transient('grit_library_total');
        $result=rest_do_request(new \WP_REST_Request('GET','/grit-daily/v1/library'));
        $page=$result->get_data();
        $check($result->get_status()===200 && count($page['rows'])<=25,'route');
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
        $check(library_store($group,0,['next'=>0,'rows'=>[]]) && !library_key($key),'cleanup');
        echo "PASS library sync, private exclusion, local search, suggestions, reverse, outlet scoping and reconciliation\n";
    } finally {
        delete_transient('grit_library_total');
        foreach ($ids as $id) wp_delete_post($id,true);
        $wpdb->delete($table,['outlet'=>$group]);
        remove_filter('pre_option_grit_sites',$accounts);
    }
})();
