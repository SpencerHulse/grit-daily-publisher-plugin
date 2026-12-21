<?php
// Disposable local WP only. Stage both plugin ZIPs and their manifest beside this
// file and unzip the target into a private plugins/ directory with an older version.
if (PHP_SAPI !== 'cli' || !defined('GRIT_LOCAL_UPDATE_TEST')) exit;
define('WP_PLUGIN_DIR', __DIR__.'/plugins');
define('DISABLE_WP_CRON', true);
define('WP_ADMIN', true);
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/admin.php';
require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
wp_set_current_user(get_users(['role'=>'administrator','number'=>1])[0]->ID);
$slug = $argv[1];
$file = "$slug/$slug.php";
$path = WP_PLUGIN_DIR.'/'.$file;
require_once $path;
add_filter('option_active_plugins',static fn()=>[$file]);
add_filter('filesystem_method',static fn()=>'direct');
add_filter('pre_http_request',static fn()=>new WP_Error('offline','Local fixture only'));
$versions = json_decode(file_get_contents(__DIR__.'/dashboard-update.json'),true);
$version = $versions[$slug==='grit-daily-connector'?'connector_version':'version'];
$offer = ['version'=>$version,'new_version'=>$version,'slug'=>$slug,'package'=>'https://example.test/test.zip'];
$check = static function($ok, $message) { if (!$ok) throw new RuntimeException($message); };
$stages = [];
$observe = static function($stage) use (&$stages) {
    clearstatcache();
    $stages[$stage] = wp_is_maintenance_mode();
};
add_filter('upgrader_pre_download',static function($value) use ($observe,$slug) {
    $observe('download');
    $copy = wp_tempnam('local.zip');
    copy(__DIR__."/$slug.zip",$copy);
    return $copy;
});
add_filter('upgrader_source_selection',static function($source) use ($observe) {
    $observe('extracted');
    return $source;
},15);
add_filter('upgrader_clear_destination',static function($value) use ($observe) {
    $observe('replace');
    return $value;
});
$check(!wp_is_maintenance_mode(),'Fixture already in maintenance');
$rollback = ($argv[2] ?? '') === 'rollback';
if ($rollback) add_filter('upgrader_post_install',static fn()=>new WP_Error('test_install','Simulated failure'),99);
$bad = ($argv[2] ?? '') === 'invalid';
if ($bad) $offer['version'] = $offer['new_version'] = '99.99.99';
$result = $slug==='grit-daily-connector' ?
    GritDailyConnector\install_connector_release($slug,$file,$path,$offer) :
    GritDailyDashboard\install_suite_release($path,$offer);
if ($rollback) {
    $check(is_wp_error($result) && wp_is_maintenance_mode(), 'Rollback should still be protected');
    add_action('shutdown',static function() use ($path,$check,$slug) {
        clearstatcache();
        $check(!wp_is_maintenance_mode() && get_file_data($path,['version'=>'Version'])['version']==='0.0.1','Rollback failed');
        echo "$slug rollback restored original version and cleared maintenance\n";
    }, 30);
    return;
}
$observe('done');
echo "$slug ".json_encode($stages)."\n";
$check(!$stages['download'] && !$stages['extracted'] && !$stages['done'],'Unexpected maintenance window');
$check(is_plugin_active($file),'Plugin deactivated');
if ($bad) {
    $check(is_wp_error($result) && !isset($stages['replace']),'Invalid package installed');
} else {
    $check(!is_wp_error($result) && !empty($stages['replace']), 'Update failed or replacement was unprotected');
    $check(get_file_data($path,['version'=>'Version'])['version']===$version,'Wrong installed version');
}
