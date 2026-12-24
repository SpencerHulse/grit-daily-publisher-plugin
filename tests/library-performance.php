<?php
if (PHP_SAPI !== 'cli' || !getenv('GRIT_TEST_WP')) exit(1);
define('WP_ADMIN', true);
define('WP_PLUGIN_DIR', __DIR__);
define('DISABLE_WP_CRON', true);
require getenv('GRIT_TEST_WP').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/admin.php';
require_once __DIR__.'/grit-daily-connector/grit-daily-connector.php';
require_once __DIR__.'/grit-daily-publishing-dashboard/grit-daily-publishing-dashboard.php';
wp_set_current_user(get_users(['role'=>'administrator','number'=>1])[0]->ID);
require __DIR__.'/library.php';

// Shadow only this connection's library with a disposable 19-outlet fixture.
$table=GritDailyDashboard\library_table();
if (false===$wpdb->query("CREATE TEMPORARY TABLE $table (outlet char(64), pid bigint unsigned, PRIMARY KEY(outlet,pid)) ENGINE=InnoDB")) {
    throw new RuntimeException('Cannot create scale fixture');
}
try {
    $groups=[];
    for ($i=0;$i<19;$i++) $groups[]=hash('sha256',"outlet-$i");
    $digits='(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
    foreach ($groups as $group) {
        $wpdb->query($wpdb->prepare("INSERT INTO $table SELECT %s,a.n+10*b.n+100*c.n+1000*d.n
            FROM $digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d",$group));
    }
    $before=get_num_queries();
    $counts=GritDailyDashboard\library_counts($groups);
    if (get_num_queries()!==$before+1 || count($counts)!==19 || min($counts)!==10000) throw new RuntimeException('Progress query budget');
    echo "PASS 190,000 indexed keys across 19 outlets in one progress query\n";
} finally {
    $wpdb->query("DROP TEMPORARY TABLE $table");
}
require __DIR__.'/journal.php';
