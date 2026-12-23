<?php
namespace GritDailyDashboard;
if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !current_user_can(CAPABILITY)) exit;
(static function () {
    $assert = static function($result, $label) { if (!$result) throw new \Exception($label); };
    $sites = $choices = [];
    for ($i=1;$i<=19;$i++) {
        $url = "https://outlet$i.example.org";
        $group = site_group($url);
        $account = hash('sha256', $group . ':alex');
        $sites[$account] = ['url'=>$url, 'label'=>"Outlet $i", 'user'=>'alex','secret'=>'fake-credential','capabilities'=>[]];
        $choices[$group] = ['categories'=>['Tech','Economy'],'authors'=>[42=>'Alex Jones']];
    }
    $accounts = static fn() => $sites;
    $directory = static fn() => $choices;
    add_filter('pre_option_grit_sites', $accounts);
    add_filter('pre_option_grit_destination_choices', $directory);
    add_filter('pre_http_request', static fn() => new \WP_Error('disabled','Offline test'));
    $title = 'A long story about a startup going public';
    $id = wp_insert_post(['post_type'=>'grit_submission','post_status'=>'private','post_title'=>$title]);
    $job = ['post'=>['title'=>$title,'content'=>str_repeat('a',10000),'author'=>42,'categories'=>[7]],'state'=>'Waiting','label'=>'Outlet 19','key'=>wp_generate_uuid4(),'origin'=>'document'];
    $temp = tempnam(get_temp_dir(),temp_prefix('docx'));
    touch($temp, time()-2*DAY_IN_SECONDS);
    try {
        update_post_meta($id,'_grit_deliveries',[$account]);
        update_post_meta($id,'_grit_source',['paste'=>'original']);
        update_post_meta($id,'_grit_job_'.$account,$job);
        $assert(single_value($id,'_grit_card_'.$account)['queue_since']>0,'queue time');
        $job['state']='Delivered';
        $job['remote_status']='publish';
        $job['published_at']=time();
        $job['remote_id']=25;
        $job['link']='https://outlet19.example.org/article';
        update_post_meta($id,'_grit_job_'.$account,$job);
        $assert(!isset(single_value($id,'_grit_card_'.$account)['post']['content']),'Summary includes body');
        $assert(count(get_post_meta($id,'_grit_event'))===2,'Activity');
        $assert(copy_routing($id)['outlets'][$group]['author']==='42','Copy');
        foreach (['title'=>$title.'!', 'slug'=>sanitize_title($title),'source'=>'document'] as $name=>$value) {
            $assert(duplicate_matches([[$name=>$value,'outlets'=>[$group=>['account'=>$account]]]]), $name);
        }
        $new = ['title'=>'Fresh batch fixture','outlets'=>[$group=>['account'=>$account]]];
        $assert(str_contains(duplicate_matches([$new,$new])[0], 'in this batch'), 'Repeat in batch');
        $assert(!duplicate_matches([['title'=>$title,'outlets'=>['elsewhere'=>['account'=>$account]]]]), 'Wrong outlet');
        $assert(str_contains(inspect_live_html('<h1>Test</h1><img class="wp-post-image" src="a.jpg">','Test'),'headline matched · image markup found'),'Page inspection');
        update_post_meta($id,'_grit_revision_'.$account,['state'=>'Delivered','detail'=>'Done','post'=>['content'=>'old'],'image'=>'temporary']);
        housekeeping();
        clearstatcache();
        $assert(!file_exists($temp) && !isset(single_value($id,'_grit_revision_'.$account)['post']) && single_value($id,'_grit_source')['paste']==='original', 'Cleanup');
        wp_cache_delete($id,'post_meta');
        $backup = wp_json_encode(portable_settings());
        $assert(!str_contains($backup,'fake-credential') && count(parse_backup($backup)['accounts'])===19,'Backup');
        foreach (['publications','overview','freshness','seo','library','paste','settings','pending','drafts','authors','calendar','open','campaigns','submit'] as $tab) {
            $_GET['tab']=$tab;
            ob_start();
            screen();
            $html=ob_get_clean();
            $assert(!str_contains($html, 'fake-credential'), 'Credential leak');
            if ($tab==='overview') $assert(substr_count($html,'data-health=')===19 && str_contains($html,'Publishing health'),'outlet table');
            $assert(str_contains($html,'Content Library') && str_contains($html,'Administration'),'group navigation');
            if ($tab==='publications') $assert(!wp_cache_get($id,'post_meta'),'Large metadata loaded');
            if (defined('GRIT_RENDER')) file_put_contents(GRIT_RENDER.'/'.$tab.'.html',$html);
        }
        foreach (['add-ins'=>'data-closing','spreadsheet'=>'grit-log-settings','backup'=>'Download settings JSON'] as $section=>$marker) {
            $_GET = ['tab'=>'settings','section'=>$section];
            ob_start();
            screen();
            $html=ob_get_clean();
            $assert(str_contains($html,$marker) && !str_contains($html,'data-grit-connector-site'), 'Settings section '.$section);
            if (defined('GRIT_RENDER')) file_put_contents(GRIT_RENDER.'/'.$section.'.html',$html);
        }
        echo "PASS 19 outlets, activity, compact reads, cleanup, near-duplicate and outlet scope, copy, HTML inspection\n";
    } finally {
        wp_delete_post($id,true);
        remove_filter('pre_option_grit_sites',$accounts);
        remove_filter('pre_option_grit_destination_choices',$directory);
        if (file_exists($temp)) unlink($temp);
    }
})();
