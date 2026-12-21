<?php
namespace GritDailyConnector;

defined('ABSPATH') || exit;

function can_update_connector() {
    if (!current_user_can('manage_options') || !current_user_can('update_plugins') ||
        !wp_is_file_mod_allowed('plugin_update')) {
        return delivery_error('grit_update_permission', 'Plugin updates are disabled for this account or site.', 403);
    }
    return true;
}

function update_connector() {
    $slug = 'grit-daily-connector';
    $file = $slug . '/' . $slug . '.php';
    $path = WP_PLUGIN_DIR . '/' . $file;
    if (plugin_basename(__DIR__ . '/' . $slug . '.php') !== $file) {
        return delivery_error('grit_update_install', 'Install the connector in its standard plugin folder.', 409);
    }

    $current = get_file_data($path, ['version' => 'Version'])['version'];
    $update = \GritDailyReleaseUpdates\release($slug, 'connector_version');
    if (!$update) {
        return delivery_error('grit_update_release', 'The GitHub release is unavailable.', 502);
    }
    if (version_compare($update['version'], $current, '<=')) {
        return ['updated' => false, 'version' => $current];
    }
    if (!is_wp_version_compatible($update['requires']) || !is_php_version_compatible($update['requires_php'])) {
        return delivery_error('grit_update_compatibility', 'Update WordPress or PHP before installing this connector release.', 409);
    }

    require_once ABSPATH . 'wp-admin/includes/admin.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    if (get_filesystem_method([], WP_PLUGIN_DIR) !== 'direct') {
        return delivery_error('grit_update_filesystem', 'This host requires filesystem credentials for plugin updates.', 409);
    }
    // WordPress's manual plugin updater does not acquire the site-wide automatic update lock.
    $lock = 'grit-connector-upgrade-' . substr(hash('sha256', DB_NAME . ':' . WP_PLUGIN_DIR), 0, 40);
    if (!lock_delivery($lock)) {
        return delivery_error('grit_connector_update_busy', 'The connector update lock is unavailable.', 409);
    }
    try {
        clearstatcache(true, $path);
        $current = get_file_data($path, ['version' => 'Version'])['version'];
        if (version_compare($update['version'], $current, '<=')) {
            return ['updated' => false, 'version' => $current];
        }
        return install_connector_release($slug, $file, $path, $update);
    } finally {
        unlock_delivery($lock);
    }
}

function install_connector_release(string $slug, string $file, string $path, array $update) {
    $offer = static function ($cached) use ($file, $update) {
        $cached = is_object($cached) ? clone $cached : new \stdClass();
        $cached->response[$file] = (object) $update;
        return $cached;
    };
    $validate_package = static function ($source, $remote_source, $upgrader, $extra) use ($file, $slug, $update) {
        if (($extra['plugin'] ?? '') !== $file) {
            return $source;
        }
        $main = trailingslashit($source) . $slug . '.php';
        $version = is_readable($main) ? get_file_data($main, ['version' => 'Version'])['version'] : '';
        if (basename(untrailingslashit($source)) !== $slug || $version !== $update['version']) {
            return delivery_error('grit_update_package', 'The downloaded package did not match the expected connector release.', 502);
        }
        return $source;
    };
    add_filter('site_transient_update_plugins', $offer);
    add_filter('upgrader_source_selection', $validate_package, 20, 4);
    try {
        $installer = __DIR__ . '/plugin-upgrader.php';
        $upgrader = require (is_readable($installer) ? $installer : dirname(__DIR__) . '/shared/plugin-upgrader.php');
        $results = $upgrader->bulk_upgrade([$file]);
    } finally {
        remove_filter('site_transient_update_plugins', $offer);
        remove_filter('upgrader_source_selection', $validate_package, 20);
    }
    clearstatcache(true, $path);
    $installed = is_readable($path) ? get_file_data($path, ['version' => 'Version'])['version'] : '';
    if (empty($results[$file]) || is_wp_error($results[$file]) || $installed !== $update['version'] || !is_plugin_active($file)) {
        return delivery_error('grit_update_failed', 'WordPress could not confirm that the updated connector is installed and active.', 500);
    }
    return ['updated' => true, 'version' => $installed];
}
