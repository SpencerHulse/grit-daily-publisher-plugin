<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const SUITE_PAGE = 'grit-daily-plugins';

add_filter('grit_daily_plugin_cards', static function (array $cards): array {
    $cards[PAGE] = [
        'file' => plugin_basename(__DIR__ . '/grit-daily-publishing-dashboard.php'),
        'title' => 'Publishing Dashboard',
        'description' => 'Review submissions and publish articles across connected WordPress sites.',
        'icon' => 'dashicons-edit-page',
    ];
    if (!isset($cards['grit-directory']) && defined('GRIT_DIRECTORY_FILE')) {
        $cards['grit-directory'] = [
            'file' => plugin_basename(GRIT_DIRECTORY_FILE),
            'title' => 'Media Database',
            'icon' => 'dashicons-media-spreadsheet',
        ];
    }
    return $cards;
}, 20);

function registered_suite_plugins(): array {
    $cards = apply_filters('grit_daily_plugin_cards', []);
    $valid = [];
    foreach (is_array($cards) ? $cards : [] as $slug => $card) {
        if (!is_string($slug) || sanitize_key($slug) !== $slug || $slug === '' || $slug === SUITE_PAGE ||
            !is_array($card) || !is_string($card['file'] ?? null) ||
            validate_file($card['file']) !== 0 || !is_plugin_active($card['file'])) {
            continue;
        }
        $valid[$slug] = $card;
    }
    return $valid;
}

add_action('admin_menu', static function (): void {
    global $submenu;
    $existing = array_column($submenu[SUITE_PAGE] ?? [], 2);
    foreach (registered_suite_plugins() as $slug => $card) {
        $callback = $card['callback'] ?? null;
        $capability = $card['capability'] ?? CAPABILITY;
        $title = sanitize_text_field($card['title'] ?? '');
        if ($title !== '' && is_callable($callback) && is_string($capability) && $capability !== '' &&
            !in_array($slug, $existing, true)) {
            $label = sanitize_text_field($card['menu_label'] ?? '') ?: $title;
            add_submenu_page(SUITE_PAGE, $title, $label, $capability, $slug, $callback);
        }
    }
}, 30);

function refresh_suite_updates(): void {
    if (defined('PBP_FILE') && is_callable(['PBP_Updater', 'clear_cache'])) {
        \PBP_Updater::clear_cache();
    }
    if (defined('GRIT_DIRECTORY_FILE') && function_exists('grit_update_metadata')) {
        \grit_update_metadata(true);
    }
    wp_clean_plugins_cache();
    wp_update_plugins();
}

function suite_update_status(string $file, string $installed, $updates): array {
    if ($file === '') {
        return ['Register this plugin to show update status.', false, 'unknown'];
    }
    $offer = $updates->response[$file] ?? null;
    $latest = $offer->new_version ?? '';
    if ($installed !== '' && is_string($latest) && version_compare($latest, $installed, '>')) {
        if (!is_wp_version_compatible($offer->requires ?? '') || !is_php_version_compatible($offer->requires_php ?? '')) {
            return ["Version $latest requires a newer WordPress or PHP version.", false, 'attention'];
        }
        return ["Update available · $latest", !empty($offer->package), 'attention'];
    }
    $current = $updates->no_update[$file] ?? null;
    if ($installed !== '' && (!empty($current->package) || ($current->new_version ?? '') === $installed)) {
        return ['Up to date', false, 'current'];
    }
    return ['Update status unavailable', false, 'unknown'];
}

add_action('wp_ajax_grit_suite_updates', static function () {
    if (!current_user_can(CAPABILITY) || !current_user_can('update_plugins') || !wp_is_file_mod_allowed('plugin_update')) {
        wp_send_json_error('Plugin updates are disabled for this account or site.', 403);
    }
    check_ajax_referer('grit_suite_updates', 'nonce');
    $files = [];
    foreach (registered_suite_plugins() as $card) {
        if (current_user_can($card['capability'] ?? CAPABILITY)) $files[$card['file']] = true;
    }
    $target = input('file');
    if (input('mode') === 'install') {
        if (!isset($files[$target])) wp_send_json_error('This plugin is no longer registered and active.');
        $files = [$target => true];
        // WordPress clears its update transient after each successful upgrade.
        wp_update_plugins();
    } else {
        $target = '';
        refresh_suite_updates();
    }
    $updates = get_site_transient('update_plugins');
    $updates = is_object($updates) ? clone $updates : new \stdClass();
    $dashboard = plugin_basename(__DIR__ . '/grit-daily-publishing-dashboard.php');
    if (isset($files[$dashboard])) {
        $release = \GritDailyReleaseUpdates\release('grit-daily-publishing-dashboard', 'version');
        unset($updates->response[$dashboard], $updates->no_update[$dashboard]);
        if ($release) {
            $updates->response[$dashboard] = $updates->no_update[$dashboard] = (object) $release;
        }
    }
    $results = [];
    foreach ($files as $file => $_) {
        $path = WP_PLUGIN_DIR . '/' . $file;
        $installed = is_readable($path) ? get_file_data($path, ['version' => 'Version'])['version'] : '';
        [$message, $available, $state] = suite_update_status($file, $installed, $updates);
        $latest = $available ? $updates->response[$file]->new_version : '';
        if ($target !== '' && $available) {
            if ($latest !== input('version')) wp_send_json_error('Release changed. Check for updates again.');
            $offer = (array) $updates->response[$file];
            $offer['version'] = $latest;
            $installed = install_suite_release($path, $offer);
            if (is_wp_error($installed)) wp_send_json_error($installed->get_error_message());
            $message = 'Updated successfully';
            $available = false;
            $state = 'current';
        }
        $results[$file] = compact('installed', 'latest', 'available', 'message', 'state');
    }
    wp_send_json_success($results);
});

function suite_screen(): void {
    if (!current_user_can(CAPABILITY)) {
        return;
    }
    global $submenu;
    $registered = registered_suite_plugins();
    $cards = [];
    $updates = get_site_transient('update_plugins');
    $can_update = current_user_can('update_plugins') && wp_is_file_mod_allowed('plugin_update');
    $entries = $submenu[SUITE_PAGE] ?? [];
    foreach ($registered as $slug => $card) {
        // A registered tool may already have a top-level admin screen.
        if (isset($GLOBALS['admin_page_hooks'][$slug]) && !in_array($slug, array_column($entries, 2), true)) {
            $entries[] = [$card['title'] ?? $slug, $card['capability'] ?? CAPABILITY, $slug];
        }
    }
    foreach ($entries as [$label, $capability, $slug]) {
        if ($slug === SUITE_PAGE || isset($cards[$slug]) || !current_user_can($capability)) {
            continue;
        }
        $url = menu_page_url($slug, false);
        if ($url === '') {
            continue;
        }
        $data = $registered[$slug] ?? [];
        $headers = $data ? get_file_data(WP_PLUGIN_DIR . '/' . $data['file'], [
            'description' => 'Description', 'version' => 'Version',
        ]) : [];
        $icon = $data['icon'] ?? '';
        $file = $data['file'] ?? '';
        $version = sanitize_text_field($headers['version'] ?? '');
        [$status, , $state] = suite_update_status($file, $version, $updates);
        $cards[$slug] = [
            'url' => $url,
            'title' => sanitize_text_field($data['title'] ?? '') ?: wp_strip_all_tags($label),
            'description' => sanitize_text_field($data['description'] ?? '') ?: sanitize_text_field($headers['description'] ?? ''),
            'version' => $version,
            'status' => $status,
            'update_state' => $state,
            'file' => $file,
            'icon' => is_string($icon) && preg_match('/^dashicons-[a-z0-9-]+$/D', $icon) ? $icon : 'dashicons-admin-plugins',
        ];
    }

    echo '<div class="wrap grit-dashboard grit-suite">
        <header class="grit-masthead"><h1><span>Grit Daily</span> Plugins</h1></header>
        <section class="grit-suite-directory" aria-labelledby="grit-suite-tools"><h2 id="grit-suite-tools">Active tools</h2>';
    if ($cards && $can_update) {
        printf('<div class="grit-publication-actions" data-suite-controls="%s">
            <button type="button" class="button" data-suite-check>Check for updates</button>
            <button type="button" class="button button-primary" data-suite-all disabled>Update all</button>
            <span role="status" class="grit-signal"></span></div>', esc_attr(wp_create_nonce('grit_suite_updates')));
    }
    if (!$cards) {
        echo '<p>No Grit Daily tools are available to this account.</p>';
    } else {
        echo '<ul class="grit-suite-grid">';
        foreach ($cards as $card) {
            printf('<li data-suite-file="%s"><a class="grit-suite-card" href="%s">
                <span class="grit-suite-card-top"><span class="grit-suite-icon dashicons %s" aria-hidden="true"></span>',
                esc_attr($card['file']), esc_url($card['url']), esc_attr($card['icon']));
            if ($card['version'] !== '') {
                echo '<span class="grit-suite-version">v' . esc_html($card['version']) . '</span>';
            }
            echo '</span><h3>' . esc_html($card['title']) . '</h3>';
            if ($card['description'] !== '') {
                echo '<p>' . esc_html($card['description']) . '</p>';
            }
            echo '<span class="grit-suite-open" aria-hidden="true">Open <span class="dashicons dashicons-arrow-right-alt"></span></span></a>';
            printf('<div class="grit-suite-update"><small class="grit-signal" data-state="%s">%s</small>',
                esc_attr($card['update_state']), esc_html($card['status']));
            if ($can_update && $card['file'] !== '') {
                printf('<button type="button" class="button" aria-label="%s" data-suite-install disabled>Update now</button>',
                    esc_attr('Update ' . $card['title']));
            }
            echo '</div></li>';
        }
        echo '</ul>';
    }
    echo '</section></div>';
}
