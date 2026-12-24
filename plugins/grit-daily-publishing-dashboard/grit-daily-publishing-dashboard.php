<?php
/**
 * Plugin Name: Grit Daily Publishing Dashboard
 * Description: Write, review, and send articles and featured images to connected WordPress sites from one editorial dashboard.
 * Version: 1.0.34
 * Author: Spencer Hulse
 * Requires PHP: 8.1
 * Requires at least: 6.6
 * Update URI: https://github.com/SpencerHulse/grit-daily-publisher-plugin
 */
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const PAGE = 'grit-daily-publishing-dashboard';
const CAPABILITY = 'manage_options';

add_action('init', static function () {
    register_post_type('grit_submission', ['public' => false, 'show_ui' => false, 'supports' => ['title']]);
});

const PLUGIN_FILE = __FILE__;

function needs_runtime(): bool {
    if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) return true;
    if (!wp_doing_ajax()) return is_admin();
    // admin-ajax.php also serves public widgets and the WordPress heartbeat.
    $action = $_POST['action'] ?? $_GET['action'] ?? '';
    return is_string($action) && (str_starts_with($action, 'grit_') || str_contains($action, 'plugin'));
}

if (wp_doing_ajax() && ($_POST['action'] ?? '') === 'grit_library' && ($_POST['mode'] ?? '') === 'sync') {
    require_once __DIR__.'/connection.php';
    require_once __DIR__.'/library.php';
} elseif (needs_runtime()) {
    require_once __DIR__ . '/runtime.php';
} elseif (defined('ALTERNATE_WP_CRON') && ALTERNATE_WP_CRON) {
    // Alternate cron defines DOING_CRON after the plugins have already loaded.
    add_filter('pre_get_ready_cron_jobs', static function ($jobs) {
        if (wp_doing_cron()) require_once __DIR__ . '/runtime.php';
        return $jobs;
    });
}

add_action('rest_api_init', static function () {
    require __DIR__ . '/routes.php';
});
