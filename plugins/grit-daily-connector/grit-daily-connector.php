<?php
/**
 * Plugin Name: Grit Daily Connector
 * Description: Connect this site to Grit Daily Publishing Dashboard to receive articles, upload featured images, and look up authors and categories.
 * Version: 0.8.86
 * Author: Spencer Hulse
 * Requires PHP: 8.1
 * Requires at least: 6.6
 * Update URI: https://github.com/SpencerHulse/grit-daily-publisher-plugin
 */
namespace GritDailyConnector;

defined('ABSPATH') || exit;

require __DIR__ . '/search-directives.php';

add_filter('get_avatar_data', static function (array $args, $identity): array {
    if (!empty($args['force_default'])) {
        return $args;
    }
    if ($identity instanceof \WP_Comment) {
        $identity = $identity->user_id ?: $identity->comment_author_email;
    }
    if (is_string($identity) && !is_numeric($identity) && is_email($identity)) {
        // Core caches users but repeats misses for guest commenters on every avatar size.
        static $missing = [];
        if (isset($missing[$identity])) return $args;
        $user = get_user_by('email', $identity);
        if (!$user) {
            $missing[$identity] = true;
            return $args;
        }
        $identity = $user;
    }
    $id = match (true) {
        $identity instanceof \WP_User => $identity->ID,
        $identity instanceof \WP_Post => $identity->post_author,
        is_numeric($identity) => (int) $identity,
        default => 0,
    };
    $attachment = $id ? (int) get_user_meta($id, '_grit_author_headshot', true) : 0;
    $url = $attachment ? wp_get_attachment_image_url($attachment, [(int) $args['width'], (int) $args['height']]) : false;
    if ($url) {
        $args['url'] = $url;
        $args['found_avatar'] = true;
    }
    return $args;
}, 10, 2);

const PLUGIN_FILE = __FILE__;

// Only sites participating in incremental sync have a generation marker.
// No reads or writes on ordinary page views. Changes during a scan invalidate
// its starting generation, so the next check cannot skip them.
function library_changed(): void {
    if (get_option('grit_library_generation',false) !== false) {
        update_option('grit_library_generation',wp_generate_uuid4(),false);
    }
}
add_action('save_post_post',__NAMESPACE__ . '\library_changed',10,0);
register_activation_hook(PLUGIN_FILE,__NAMESPACE__ . '\library_changed');

function needs_runtime(): bool {
    if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) return true;
    if (!wp_doing_ajax()) return is_admin();
    // admin-ajax.php also serves public widgets and the WordPress heartbeat.
    $action = $_POST['action'] ?? $_GET['action'] ?? '';
    if ($action === 'grit_library') return false;
    return is_string($action) && (str_starts_with($action, 'grit_') || str_contains($action, 'plugin'));
}

if (needs_runtime()) {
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

// Keep callbacks callable for REST discovery without loading the publishing code.
function connector_route(string $path, array $route): void {
    foreach (['permission_callback', 'callback'] as $key) {
        $handler = $route[$key];
        $route[$key] = static function ($request) use ($handler) {
            require_once __DIR__ . '/runtime.php';
            return $handler($request);
        };
    }
    register_rest_route('grit-daily/v1', $path, $route);
}
