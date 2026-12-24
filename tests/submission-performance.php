<?php
namespace GritDailyDashboard;
if (PHP_SAPI !== 'cli' || !getenv('GRIT_TEST_WP')) exit(1);
define('WP_ADMIN',true);
define('WP_PLUGIN_DIR',__DIR__);
define('DISABLE_WP_CRON',true);
require getenv('GRIT_TEST_WP').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/admin.php';
require_once __DIR__.'/grit-daily-publishing-dashboard/grit-daily-publishing-dashboard.php';
wp_set_current_user(get_users(['role'=>'administrator','number'=>1])[0]->ID);
add_filter('pre_http_request',static function(){ throw new \RuntimeException('Unexpected outlet request'); });
$check=static function($ok,$label){ if (!$ok) throw new \RuntimeException($label); };
$sites=[];
for ($i=1; $i<=19; $i++) {
    $sites['account'.$i]=['label'=>"Outlet $i",'user'=>'editor','url'=>"https://outlet$i.example.org"];
}
add_filter('pre_option_grit_sites',static fn()=>$sites);
$ids=[];
try {
    if ($argv[1]==='review') {
        for ($i=0;$i<10;$i++) {
            $ids[]=wp_insert_post(['post_type'=>'grit_submission','post_status'=>'draft','post_title'=>"Original $i",
                'post_content'=>'Test body','meta_input'=>['_grit_review_info'=>['name'=>"file$i.txt",'images'=>0,'image_labels'=>[]],
                    '_grit_batch_source'=>['bytes'=>'excluded'],'_grit_batch_review'=>['title'=>"Edited $i"],
                    '_grit_sheet_defaults'=>[]]]);
        }
        $before=get_num_queries();
        $meta=batch_review_metadata($ids);
        $check(get_num_queries()===$before+1 && count($meta)===10,'one review query');
        foreach ($ids as $i=>$id) {
            $check(count($meta[$id])===3 && !isset($meta[$id]['_grit_batch_source']) &&
                $meta[$id]['_grit_batch_review']['title']==="Edited $i",'isolated compact metadata');
        }
    }
    remove_all_actions('admin_enqueue_scripts'); // Isolate the dashboard from core theme and Site Health callbacks.
    do_action('admin_menu');
    $hook=get_plugin_page_hookname(PAGE,SUITE_PAGE);
    set_current_screen($hook);
    do_action('admin_enqueue_scripts',$hook);
    ob_start();
    screen();
    $html=ob_get_clean();
    if (getenv('GRIT_RENDER')) file_put_contents(getenv('GRIT_RENDER')."/$argv[1].html",$html);
    $check(str_contains($html,'Submit Articles') && str_contains($html,'Maintenance'),'primary navigation');
    if ($ids) {
        $check(substr_count($html,'data-grit-load-outlets=')===9 && substr_count($html,'data-grit-outlet aria-controls=')===19,
            'render one outlet picker per batch initially');
        $check(wp_script_is('grit-body-editor') && wp_script_is('grit-preview') && wp_script_is('grit-batch'),'review assets');
        foreach ($ids as $i=>$id) $check(str_contains($html,"Edited $i"),'review titles');
    } else {
        $check(str_contains($html,'data-grit-google-docs') && wp_script_is('grit-google-docs'),'Google import');
        foreach (['grit-library','grit-body-editor','grit-preview','grit-batch','grit-workspace'] as $handle) {
            $check(!wp_script_is($handle),"unused $handle");
        }
        $_GET['send_submission']=wp_generate_uuid4();
        do_action('admin_enqueue_scripts',$hook);
        $check(wp_script_is('grit-batch') && wp_script_is('grit-workspace'),'progress assets');
    }
    echo "PASS submission $argv[1]\n";
} finally {
    foreach ($ids as $id) wp_delete_post($id,true);
}
