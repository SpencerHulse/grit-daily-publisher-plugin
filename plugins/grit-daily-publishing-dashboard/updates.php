<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_filter('update_plugins_github.com', static function ($update, $plugin, $file) {
    if ($file !== plugin_basename(__DIR__ . '/grit-daily-publishing-dashboard.php')) {
        return $update;
    }
    $response = wp_safe_remote_get(RELEASE . 'dashboard-update.json', [
        'timeout' => 8, 'limit_response_size' => 4096,
    ]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return $update;
    }
    $manifest = json_decode(wp_remote_retrieve_body($response), true);
    $version = $manifest['version'] ?? '';
    if (!is_string($version) || !preg_match('/^\d+\.\d+\.\d+$/D', $version)) {
        return $update;
    }
    return [
        'version' => $version,
        'slug' => PAGE,
        'url' => 'https://github.com/SpencerHulse/grit-daily-publisher-plugin',
        'package' => 'https://github.com/SpencerHulse/grit-daily-publisher-plugin/releases/download/v' .
            $version . '/grit-daily-publishing-dashboard.zip',
        'requires_php' => '8.1',
        'requires' => '6.6',
    ];
}, 10, 3);

add_filter('auto_update_plugin', static function ($decision, $item) {
    return ($item->plugin ?? '') === plugin_basename(__DIR__ . '/grit-daily-publishing-dashboard.php')
        ? (bool) get_option('grit_github_updates') : $decision;
}, 10, 2);
