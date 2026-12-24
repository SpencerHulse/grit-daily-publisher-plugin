<?php
namespace GritDailyDashboard;
if (!defined('ABSPATH') || PHP_SAPI!=='cli' || !current_user_can(CAPABILITY)) exit;
(static function(){
    global $wpdb;
    $check=static function($ok,$label){if (!$ok) throw new \RuntimeException($label);};
    $fetch=static function($token) {
        $req=new \WP_REST_Request('GET','/grit-daily/v1/library/changes');
        $req->set_param('journal',$token);
        $req->set_param('since',time()-60);
        return rest_do_request($req)->get_data();
    };
    $start=$fetch('start')['checkpoint'];
    $ids=[];
    $url='https://journal.example.test';
    $accounts=static fn()=>['test'=>['url'=>$url,'label'=>'Test journal']];
    $group=site_group($url);
    $enabled=static fn()=>true;
    add_filter('pre_option_grit_sites',$accounts);
    add_filter('pre_option_grit_library_enabled',$enabled);
    $user=get_current_user_id();
    $seen=get_user_meta($user,notice_key(),true);
    $priorSingles=get_user_meta($user,notice_key().'_single',true);
    $guard=static function($sql) use ($wpdb) {
        if (str_contains($sql,$wpdb->posts) && preg_match('/post_modified_gmt >=|COUNT\\(\\*\\)|MAX\\(ID\\)/i',$sql)) {
            throw new \RuntimeException('Tracked sync scanned posts');
        }
        return $sql;
    };
    try {
        $ids[]=$future=wp_insert_post(['post_title'=>'Scheduled test','post_status'=>'future','post_date'=>'2099-02-16 12:00:00']);
        $ids[]=$pending=wp_insert_post(['post_title'=>'Pending test','post_status'=>'pending']);
        wp_publish_post($future);
        add_filter('query',$guard);
        $page=$fetch($start);
        $check(!empty($page['tracked']) && count($page['rows'])===2,'read only journal changes');
        $check($page===$fetch($start),'retry page');
        $check(!$fetch($page['checkpoint'])['rows'],'idle feed');
        remove_filter('query',$guard);
        $check(library_store($group,0,$page,true),'store tracked page');
        sync_notices($group,$page,0,true);
        $render=static function(){ob_start();article_notices('submit');return ob_get_clean();};
        $html=$render();
        $check(str_contains($html,'Scheduled test') && str_contains($html,'Pending test'),'live and pending notices');
        preg_match('/name="through" value="(\d+)"/',$html,$match);
        preg_match('/href="([^"]+grit_open_pending[^"]+)"/',$html,$url);
        parse_str(explode("?",html_entity_decode($url[1]),2)[1],$params);
        $check($params['destination']==='test' && (int)$params['post_id']===$pending &&
            $params['list_status']==='pending' && wp_verify_nonce($params['_wpnonce'],'grit_open_pending_test_'.$pending),'signed pending editor');
        $check(substr_count($html,'name="single"')===2,'individual actions');
        $last=(int)$match[1];
        $check(check_article_notice($last,true) && check_article_notice($last,true),'check later notification twice');
        $remaining=$render();
        $check(substr_count($remaining,'name="single"')===1 && !str_contains($remaining,'name="single" value="'.$last.'"') &&
            get_post_status($pending)==='pending','earlier notice and article status preserved');
        if (getenv('GRIT_RENDER')) {
            file_put_contents(getenv('GRIT_RENDER').'/both.html',$html);
            file_put_contents(getenv('GRIT_RENDER').'/remaining.html',$remaining);
        }
        $check(check_article_notice($last,false) && !checked_exceptions($user,0),'mark batch and compact');
        sync_notices($group,$page,0,true);
        $check($render()==='','read state survives retry');
        wp_delete_post($pending,true);
        for ($i=0;$i<26;$i++) wp_update_post(['ID'=>$future,'post_title'=>'Revision '.$i]);
        $next=$fetch($page['checkpoint']);
        $check($next['more'] && in_array($pending,$next['removed'],true),'bounded page with deletion');
        $last=$fetch($next['checkpoint']);
        $check(!$last['more'] && count($last['rows'])===1 && $last['rows'][0]['title']==='Revision 25','follow-up page');
        $req=new \WP_REST_Request('POST','/grit-daily/v1/authors/create-placeholder');
        $login=uniqid('test-author-');
        $req->set_header('Content-Type','application/json');
        $req->set_body(wp_json_encode(['name'=>'Test Author','login'=>$login,'email'=>$login.'@placeholder.com']));
        $author=rest_do_request($req)->get_data()['id'] ?? 0;
        $check($author && false===apply_filters('allow_password_reset',true,$author),'protect placeholder');
        wp_delete_user($author);
        echo "PASS journal, pagination, deletion, replay, scheduled and pending notices, placeholder accounts\n";
    } finally {
        remove_filter('query',$guard);
        foreach ($ids as $id) wp_delete_post($id,true);
        foreach (['','_links','_notices'] as $suffix) $wpdb->delete(library_table().$suffix,[$suffix==='_links'?'src':'outlet'=>$group]);
        if ($priorSingles==='') delete_user_meta($user,notice_key().'_single');
        else update_user_meta($user,notice_key().'_single',$priorSingles);
        if ($seen==='') delete_user_meta($user,notice_key());
        else update_user_meta($user,notice_key(),$seen);
        remove_filter('pre_option_grit_sites',$accounts);
        remove_filter('pre_option_grit_library_enabled',$enabled);
    }
})();
