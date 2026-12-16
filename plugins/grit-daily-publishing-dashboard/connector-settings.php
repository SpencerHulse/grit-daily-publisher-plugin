<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('wp_ajax_grit_connector_settings', __NAMESPACE__ . '\connector_settings_ajax');

function connector_version($value): string {
    return is_string($value) && preg_match('/^\d+\.\d+\.\d+$/D', $value) ? $value : '';
}

function connector_version_cache(string $group, string $version = ''): string {
    $key = 'grit_connector_version_' . $group;
    if ($version !== '') {
        set_transient($key, $version, WEEK_IN_SECONDS);
        return $version;
    }
    return connector_version(get_transient($key));
}

function latest_connector_version(): string {
    $version = connector_version(get_transient('grit_latest_connector_version'));
    if ($version !== '') {
        return $version;
    }
    $release = \GritDailyReleaseUpdates\release('grit-daily-connector', 'connector_version');
    $version = connector_version($release['version'] ?? '');
    if ($version !== '') {
        set_transient('grit_latest_connector_version', $version, 5 * MINUTE_IN_SECONDS);
    }
    return $version;
}

function check_connector_site(array $site) {
    $result = destination_capabilities($site, refresh: true, timeout: 8);
    $version = is_wp_error($result) ? '' : connector_version($result['connector_version'] ?? '');
    if ($version !== '') {
        return $version;
    }
    $plugin = request($site, 'plugins/grit-daily-connector/grit-daily-connector',
        query: ['_fields' => 'version'], namespace: 'wp/v2', timeout: 8);
    if (is_wp_error($plugin)) {
        return $plugin;
    }
    $version = connector_version($plugin['version'] ?? '');
    return $version !== '' ? $version : new \WP_Error('grit_version_unknown', 'The destination did not report a connector version.');
}

function update_connector_site(array $site, ?string $installed = null) {
    $installed ??= check_connector_site($site);
    if (is_wp_error($installed)) {
        return $installed;
    }
    $latest = latest_connector_version();
    if ($latest === '') {
        return new \WP_Error('grit_version_unknown', 'The latest connector version could not be verified. Refresh versions before updating.');
    }
    if (version_compare($installed, $latest, '>=')) {
        $group = site_group($site['url']);
        delete_transient('grit_connector_manual_' . $group);
        return ['version' => connector_version_cache($group, $installed), 'updated' => false];
    }
    $result = request($site, 'update-connector', [], timeout: 90);
    if (is_wp_error($result)) {
        return $result->get_error_code() === 'rest_no_route'
            ? new \WP_Error('rest_no_route', 'Install Connector 0.8.16 or later once on this destination to enable remote updates.')
            : $result;
    }
    $version = connector_version($result['version'] ?? '');
    if ($version === '') {
        return new \WP_Error('grit_version_unknown', 'The destination did not confirm the installed connector version.');
    }
    $group = site_group($site['url']);
    invalidate_destination_lookups($group);
    connector_version_cache($group, $version);
    delete_transient('grit_connector_manual_' . $group);
    return ['version' => $version, 'updated' => !empty($result['updated'])];
}

function connector_settings_ajax(): void {
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access is required.', 403);
    }
    check_ajax_referer('grit_connector_settings', 'nonce');
    $group = sanitize_key(input('group'));
    $accounts = destination_groups(sites())[$group] ?? [];
    if (!$accounts) {
        wp_send_json_error('This destination is unavailable.', 404);
    }
    $update = input('mode') === 'update';
    foreach ($accounts as $site) {
        $result = check_connector_site($site);
        if ($update && !is_wp_error($result)) {
            $result = update_connector_site($site, $result);
        }
        if (!is_wp_error($result)) {
            $version = $update ? $result['version'] : connector_version_cache($group, $result);
            $latest = latest_connector_version();
            if ($latest !== '' && version_compare($version, $latest, '>=')) {
                delete_transient('grit_connector_manual_' . $group);
            }
            wp_send_json_success([
                'version' => $version, 'latest' => $latest, 'updated' => $update && $result['updated'],
                'manual' => (bool) get_transient('grit_connector_manual_' . $group),
            ]);
        }
        $code = (int) ($result->get_error_data()['status'] ?? 0);
        if ($update && !in_array($code, [401, 403], true)) {
            break;
        }
    }
    $manual = $update && remember_manual_connector_update($group, $result);
    wp_send_json_error([
        'message' => $result->get_error_message(), 'manual' => $manual,
        'show_plugins' => $update && in_array($result->get_error_code(), ['grit_busy', 'grit_update_busy', 'grit_connector_update_busy'], true),
    ]);
}

function remember_manual_connector_update(string $group, \WP_Error $error): bool {
    $manual = in_array($error->get_error_code(), [
        'rest_no_route', 'grit_update_permission', 'grit_update_filesystem', 'grit_update_compatibility',
        'grit_update_install', 'rest_forbidden', 'rest_cannot_update_plugin',
    ], true);
    if ($manual) {
        set_transient('grit_connector_manual_' . $group, 1, DAY_IN_SECONDS);
    }
    return $manual;
}
