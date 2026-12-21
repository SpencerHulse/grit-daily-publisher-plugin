<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('wp_ajax_grit_dashboard_release', static function () {
    if (!current_user_can(CAPABILITY) || !current_user_can('update_plugins') || !wp_is_file_mod_allowed('plugin_update')) {
        wp_send_json_error('Plugin updates are disabled for this account or site.', 403);
    }
    check_ajax_referer('grit_dashboard_release', 'nonce');
    $release = \GritDailyReleaseUpdates\release('grit-daily-publishing-dashboard', 'version');
    if (!$release) wp_send_json_error('Could not check GitHub. Try checking again shortly.');
    $path = __DIR__ . '/grit-daily-publishing-dashboard.php';
    if (plugin_basename($path) !== $release['slug'] . '/' . $release['slug'] . '.php') {
        wp_send_json_error('Use the standard Dashboard plugin folder for inline updates.');
    }
    $installed = get_file_data($path, ['version' => 'Version'])['version'];
    $available = version_compare($release['version'], $installed, '>');
    if ($available && (!is_php_version_compatible($release['requires_php']) || !is_wp_version_compatible($release['requires']))) {
        wp_send_json_error('Update WordPress or PHP before installing this dashboard release.');
    }
    $updated = false;
    if ($available && input('mode') === 'install') {
        if (input('version') !== $release['version']) wp_send_json_error('The release changed. Check for updates again.');
        $result = install_suite_release($path, $release);
        if (is_wp_error($result)) wp_send_json_error($result->get_error_message());
        $installed = $result;
        $available = false;
        $updated = true;
    }
    wp_send_json_success(['installed' => $installed, 'latest' => $release['version'], 'available' => $available, 'updated' => $updated]);
});

function install_suite_release(string $path, array $release) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    $file = plugin_basename($path);
    $slug = dirname($file);
    if (validate_file($file) || $slug === '.' || str_contains($slug, '/') || !is_plugin_active($file) || get_filesystem_method([], WP_PLUGIN_DIR) !== 'direct') {
        return new \WP_Error('grit_filesystem', 'Use the WordPress Plugins page to update this installation.');
    }
    if (!\WP_Upgrader::create_lock('grit_dashboard_upgrade', 300)) {
        return new \WP_Error('grit_busy', 'Another plugin update is running. Check again when it finishes.');
    }
    // Limit the offer to this request and verify the package before replacing any files.
    $offer = static function ($cached) use ($file, $release) {
        $cached = is_object($cached) ? clone $cached : new \stdClass();
        $cached->response[$file] = (object) $release;
        return $cached;
    };
    $validate = static function ($source, $remote, $upgrader, $extra) use ($file, $slug, $release) {
        if (is_wp_error($source) || ($extra['plugin'] ?? '') !== $file) return $source;
        $main = trailingslashit($source) . basename($file);
        if (basename(untrailingslashit($source)) !== $slug || !is_readable($main) ||
            get_file_data($main, ['version' => 'Version'])['version'] !== $release['version']) {
            return new \WP_Error('grit_package', 'Unexpected plugin package.');
        }
        return $source;
    };
    try {
        clearstatcache(true, $path);
        $current = get_file_data($path, ['version' => 'Version'])['version'];
        if (version_compare($current, $release['version'], '>=')) return $current;
        add_filter('site_transient_update_plugins', $offer);
        add_filter('upgrader_source_selection', $validate, 20, 4);
        $installer = __DIR__ . '/plugin-upgrader.php';
        $upgrader = require (is_readable($installer) ? $installer : dirname(__DIR__) . '/shared/plugin-upgrader.php');
        $results = $upgrader->bulk_upgrade([$file]);
        clearstatcache(true, $path);
        $version = is_readable($path) ? get_file_data($path, ['version' => 'Version'])['version'] : '';
        if (empty($results[$file]) || is_wp_error($results[$file]) || $version !== $release['version'] || !is_plugin_active($file)) {
            return new \WP_Error('grit_install', 'Unable to verify the update. Check the WordPress Plugins page.');
        }
        return $version;
    } finally {
        remove_filter('site_transient_update_plugins', $offer);
        remove_filter('upgrader_source_selection', $validate, 20);
        \WP_Upgrader::release_lock('grit_dashboard_upgrade');
    }
}
