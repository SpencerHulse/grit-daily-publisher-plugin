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
