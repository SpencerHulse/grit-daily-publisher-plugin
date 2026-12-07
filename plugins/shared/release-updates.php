<?php
namespace GritDailyReleaseUpdates;

defined('ABSPATH') || exit;

const RELEASES = 'https://github.com/SpencerHulse/grit-daily-publisher-plugin/releases/';
const CHECK_ACTION = 'grit_check_release';

function release(string $slug, string $version_key) {
    static $manifest;
    if (!isset($manifest)) {
        $response = wp_safe_remote_get(RELEASES . 'latest/download/dashboard-update.json', [
            'timeout' => 8, 'limit_response_size' => 4096,
        ]);
        $manifest = !is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200
            ? json_decode(wp_remote_retrieve_body($response), true) : false;
        $manifest = is_array($manifest) ? $manifest : false;
    }
    $tag_version = $manifest['version'] ?? '';
    $version = $manifest[$version_key] ?? '';
    foreach ([$version, $tag_version] as $value) {
        if (!is_string($value) || !preg_match('/^\d+\.\d+\.\d+$/D', $value)) {
            return false;
        }
    }
    return [
        'version' => $version,
        'new_version' => $version,
        'slug' => $slug,
        'package' => RELEASES . 'download/v' . $tag_version . '/' . $slug . '.zip',
        'requires_php' => '8.1',
        'requires' => '6.6',
    ];
}

function register(string $path, string $version_key): void {
    $file = plugin_basename($path);
    $slug = basename($path, '.php');
    $headers = static fn() => get_file_data($path, [
        'name' => 'Plugin Name', 'version' => 'Version', 'description' => 'Description', 'uri' => 'Update URI',
    ]);

    add_filter('all_plugins', static function (array $plugins) use ($file): array {
        if (!current_user_can('manage_options')) {
            unset($plugins[$file],
                $plugins['grit-daily-publishing-dashboard/grit-daily-publishing-dashboard.php'],
                $plugins['grit-daily-connector/grit-daily-connector.php']);
        }
        return $plugins;
    });

    add_filter('update_plugins_github.com', static function ($update, $plugin, $candidate) use ($file, $slug, $version_key) {
        return $candidate === $file ? release($slug, $version_key) : $update;
    }, 10, 3);

    $row_links = static function (array $links) use ($file, $slug): array {
        if (!current_user_can('manage_options') || !current_user_can('update_plugins')) {
            return $links;
        }
        $check_url = wp_nonce_url(add_query_arg([
            'action' => CHECK_ACTION . '_' . $slug,
        ], admin_url('admin-post.php')), CHECK_ACTION . '_' . $slug);
        $links['grit_check_updates'] = '<a href="' . esc_url($check_url) . '">Check for updates</a>';

        $cached = get_site_transient('update_plugins');
        $offer = $cached->response[$file] ?? null;
        if (!empty($offer->package) && is_php_version_compatible($offer->requires_php ?? '') &&
            is_wp_version_compatible($offer->requires ?? '')) {
            $upgrade_url = wp_nonce_url(add_query_arg([
                'action' => 'upgrade-plugin', 'plugin' => $file,
            ], self_admin_url('update.php')), 'upgrade-plugin_' . $file);
            $links['grit_update'] = '<a href="' . esc_url($upgrade_url) . '">Update now</a>';
        }
        return $links;
    };
    add_filter('plugin_action_links_' . $file, $row_links);
    add_filter('network_admin_plugin_action_links_' . $file, $row_links);

    add_action('admin_post_' . CHECK_ACTION . '_' . $slug, static function () use ($file, $slug, $version_key, $headers) {
        if (!current_user_can('manage_options') || !current_user_can('update_plugins')) {
            wp_die('You do not have permission to update plugins.', '', ['response' => 403]);
        }
        check_admin_referer(CHECK_ACTION . '_' . $slug);
        $info = $headers();
        $update = release($slug, $version_key);
        $result = 'unavailable';
        if ($update) {
            $cached = get_site_transient('update_plugins');
            $cached = is_object($cached) ? $cached : (object) ['last_checked' => time()];
            $cached->checked[$file] = $info['version'];
            unset($cached->response[$file], $cached->no_update[$file]);
            $newer = version_compare($update['version'], $info['version'], '>');
            $bucket = $newer ? 'response' : 'no_update';
            $cached->{$bucket}[$file] = (object) ($update + ['id' => $info['uri'], 'plugin' => $file]);
            set_site_transient('update_plugins', $cached);
            $result = $newer ? 'available' : 'current';
        }
        $plugins_url = is_multisite() ? network_admin_url('plugins.php') : admin_url('plugins.php');
        wp_safe_redirect(add_query_arg(['grit_plugin' => $slug, 'grit_update_check' => $result], $plugins_url));
        exit;
    });

    $notice = static function () use ($slug, $headers): void {
        $screen = get_current_screen();
        if (!$screen || $screen->base !== 'plugins' || !current_user_can('manage_options') || !current_user_can('update_plugins') ||
            ($_GET['grit_plugin'] ?? '') !== $slug) {
            return;
        }
        $result = $_GET['grit_update_check'] ?? '';
        $messages = [
            'available' => ['success', 'An update is available. Select Update now on the plugin row.'],
            'current' => ['success', 'You have the latest version.'],
            'unavailable' => ['warning', 'The update check could not reach the release server or read its response. Try again later.'],
        ];
        if (is_string($result) && isset($messages[$result])) {
            [$type, $message] = $messages[$result];
            wp_admin_notice($headers()['name'] . ': ' . $message, ['type' => $type, 'dismissible' => true]);
        }
    };
    add_action('admin_notices', $notice);
    add_action('network_admin_notices', $notice);

    add_filter('plugins_api', static function ($result, $action, $args) use ($file, $slug, $headers) {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== $slug) {
            return $result;
        }
        if (!current_user_can('manage_options')) {
            return new \WP_Error('grit_admin_required', 'Plugin details require administrator access.');
        }
        $info = $headers();
        $cached = get_site_transient('update_plugins');
        $offer = $cached->response[$file] ?? null;
        return (object) [
            'name' => $info['name'], 'slug' => $slug, 'version' => $offer->new_version ?? $info['version'],
            'requires_php' => '8.1', 'requires' => '6.6', 'sections' => ['description' => esc_html($info['description'])],
        ];
    }, 10, 3);
}
