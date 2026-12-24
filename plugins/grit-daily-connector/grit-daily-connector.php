<?php
/**
 * Plugin Name: Grit Daily Connector
 * Description: Connect this site to Grit Daily Publishing Dashboard to receive articles, upload featured images, and look up authors and categories.
 * Version: 0.8.89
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
function journal_event(string $new,string $old,\WP_Post $post): void {
    if ($post->post_type!=='post' || $new==='auto-draft') return;
    library_changed();
    if (!get_option('grit_journal_epoch')) return;
    require_once __DIR__.'/journal.php';
    journal_append($post->ID,$old==='future' && $new==='publish');
}
function journal_page(string $token): ?array {
    require_once __DIR__.'/journal.php';
    return journal_read($token);
}
add_action('transition_post_status',__NAMESPACE__ . '\journal_event',10,3);
add_action('deleted_post',static function($id,$post) {
    journal_event('deleted',$post->post_status,$post);
},10,2);
register_deactivation_hook(PLUGIN_FILE,static function(){ delete_option('grit_journal_epoch'); });
register_activation_hook(PLUGIN_FILE,__NAMESPACE__ . '\library_changed');

// A generated address is not proof of mailbox ownership.
add_filter('allow_password_reset',static function($allowed,$id) {
    $user=get_userdata($id);
    if ($user && str_ends_with(strtolower($user->user_email),'@placeholder.com') &&
        get_user_meta($id,'_grit_placeholder',true)) return false;
    return $allowed;
},10,2);
add_filter('send_email_change_email',static function($send,$user) {
    return str_ends_with(strtolower($user['user_email'] ?? ''),'@placeholder.com') &&
        get_user_meta($user['ID'],'_grit_placeholder',true) ? false : $send;
},10,2);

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
