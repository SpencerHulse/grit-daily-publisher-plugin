<?php
// Run from an extracted package directory on a disposable WordPress install only.
if (PHP_SAPI !== 'cli' || !getenv('GRIT_TEST_WP')) exit(1);
define('WP_PLUGIN_DIR', __DIR__ . '/inactive');
define('DISABLE_WP_CRON', true);
$mode = $argv[1] ?? 'public';
if ($mode === 'alternate') define('ALTERNATE_WP_CRON', true);
if (in_array($mode, ['widget','ajax','sync'], true)) {
    define('WP_ADMIN', true);
    define('DOING_AJAX', true);
    $_POST['action'] = $mode === 'widget' ? 'load_articles' : 'grit_duplicates';
}
if ($mode === 'sync') $_POST = ['action'=>'grit_library','mode'=>'sync'];
if ($mode === 'cron') define('DOING_CRON', true);
require getenv('GRIT_TEST_WP') . '/wp-load.php';
function check_load($ok, $message) {
    if (!$ok) throw new RuntimeException($message);
}
add_filter('pre_http_request', static function () { throw new RuntimeException('Unexpected HTTP'); });
foreach (['grit-daily-connector','grit-daily-publishing-dashboard'] as $plugin) {
    $files = count(get_included_files());
    $memory = memory_get_usage();
    $queries = get_num_queries();
    require __DIR__ . "/$plugin/$plugin.php";
    printf("%s %d files, %d bytes, %d queries\n", $plugin, count(get_included_files())-$files,
        memory_get_usage()-$memory, get_num_queries()-$queries);
    if (in_array($mode,['public','widget','sync'],true)) {
        $connector = $plugin === 'grit-daily-connector';
        $maxFiles = $connector ? 2 : ($mode === 'sync' ? 3 : 1);
        $maxBytes = $connector ? 98304 : ($mode === 'sync' ? 327680 : 49152);
        check_load(get_num_queries() === $queries, "$plugin $mode database work on include");
        check_load(count(get_included_files())-$files <= $maxFiles, "$plugin $mode exceeded $maxFiles files");
        check_load(memory_get_usage()-$memory <= $maxBytes, "$plugin $mode exceeded $maxBytes bytes");
    }
}
if ($mode === 'sync') {
    check_load(has_action('wp_ajax_grit_library') && !function_exists('GritDailyDashboard\submit') &&
        !function_exists('GritDailyConnector\deliver'), 'Heavy library poll');
    exit("PASS sync\n");
}
if ($mode === 'ajax') {
    check_load(has_action('wp_ajax_grit_duplicates'), 'AJAX hook');
    exit("PASS dashboard AJAX\n");
}
if ($mode === 'alternate') {
    define('DOING_CRON', true);
    wp_get_ready_cron_jobs();
}
if ($mode === 'cron' || $mode === 'alternate') {
    check_load(has_action('grit_housekeeping') && has_action('grit_dispatch') && has_filter('update_plugins_github.com'), 'Cron hooks');
    exit("PASS cron and updater\n");
}
$queries = get_num_queries();
for ($i=0; $i<10; $i++) get_avatar_data('guest-unknown@example.invalid');
printf("10 guest avatars: %d queries\n",get_num_queries()-$queries);
if ($mode === 'baseline') exit;
check_load(get_num_queries()-$queries <= 1, 'Repeated guest lookups');
$light = static fn() => !function_exists('GritDailyDashboard\\submit') && !function_exists('GritDailyConnector\\deliver');
check_load($light(), 'Eager loading');
check_load(has_filter('wp_robots') && has_filter('wpseo_canonical') && has_filter('rank_math/frontend/robots'), 'SEO');
$routes = rest_get_server()->get_routes();
check_load(isset($routes['/grit-daily/v1/connection'], $routes['/grit-publications/v1/rows']) && $light(), 'REST discovery');
$sheet = new WP_REST_Request('POST','/grit-publications/v1/rows');
check_load(rest_do_request($sheet)->get_status() === 401 && $light(), 'Sheet authorization');
$connection = new WP_REST_Request('GET','/grit-daily/v1/connection');
$library = new WP_REST_Request('GET','/grit-daily/v1/library');
check_load(rest_do_request($library)->get_status() === 401 && $light(), 'Library authorization');
wp_set_current_user(get_users(['role'=>'administrator','number'=>1])[0]->ID);
check_load(rest_do_request($library)->get_status() === 200 && $light(), 'Library read');
wp_set_current_user(0);
check_load(rest_do_request($connection)->get_status() === 401, "Connector authorization");
wp_set_current_user(get_users(["role"=>"administrator","number"=>1])[0]->ID);
$data = rest_do_request($connection)->get_data();
check_load(($data['connector_version'] ?? '') === get_file_data(GritDailyConnector\PLUGIN_FILE,['v'=>'Version'])['v'], 'Connection');
add_filter('pre_option_grit_log_sheet',static fn()=>['hash'=>hash('sha256','fixture')]);
add_filter('pre_option_grit_log_submissions','__return_zero');
$sheet->set_header('X-Grit-Log-Key','fixture');
check_load(rest_do_request($sheet)->get_status() === 200 && function_exists('GritDailyDashboard\\submit'), 'Sheet load');
echo "PASS public and REST\n";
