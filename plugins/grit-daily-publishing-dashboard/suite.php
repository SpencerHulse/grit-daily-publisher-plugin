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

add_action('admin_post_grit_check_suite_updates', __NAMESPACE__ . '\check_suite_updates');

function check_suite_updates(): void {
    authorize('grit_check_suite_updates');
    if (!current_user_can('update_plugins')) {
        wp_die('You do not have permission to update plugins.', '', ['response' => 403]);
    }
    if (defined('PBP_FILE') && is_callable(['PBP_Updater', 'clear_cache'])) {
        \PBP_Updater::clear_cache();
    }
    if (defined('GRIT_DIRECTORY_FILE') && function_exists('grit_update_metadata')) {
        \grit_update_metadata(true);
    }
    wp_clean_plugins_cache();
    wp_update_plugins();
    wp_safe_redirect(admin_url('admin.php?page=' . SUITE_PAGE));
    exit;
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
    if ($installed !== '' && !empty($current->package)) {
        return ['Up to date', false, 'current'];
    }
    return ['Update status unavailable', false, 'unknown'];
}

function suite_screen(): void {
    if (!current_user_can(CAPABILITY)) {
        return;
    }
    global $submenu;
    $registered = registered_suite_plugins();
    $cards = [];
    $updates = get_site_transient('update_plugins');
    $can_update = current_user_can('update_plugins');
    $upgradable = [];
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
        [$status, $can_install, $state] = suite_update_status($file, $version, $updates);
        $update_url = '';
        if ($can_update && $can_install) {
            $upgradable[$file] = $file;
            $update_url = wp_nonce_url(add_query_arg(['action' => 'upgrade-plugin', 'plugin' => $file],
                self_admin_url('update.php')), 'upgrade-plugin_' . $file);
        }
        $cards[$slug] = [
            'url' => $url,
            'title' => sanitize_text_field($data['title'] ?? '') ?: wp_strip_all_tags($label),
            'description' => sanitize_text_field($data['description'] ?? '') ?: sanitize_text_field($headers['description'] ?? ''),
            'version' => $version,
            'status' => $status,
            'update_state' => $state,
            'update_url' => $update_url,
            'icon' => is_string($icon) && preg_match('/^dashicons-[a-z0-9-]+$/D', $icon) ? $icon : 'dashicons-admin-plugins',
        ];
    }

    echo '<div class="wrap grit-dashboard grit-suite">
        <header class="grit-masthead"><h1><span>Grit Daily</span> Plugins</h1></header>
        <section class="grit-suite-directory" aria-labelledby="grit-suite-tools"><h2 id="grit-suite-tools">Active tools</h2>';
    if ($cards && $can_update) {
        $check_url = wp_nonce_url(add_query_arg('action', 'grit_check_suite_updates', admin_url('admin-post.php')), 'grit_check_suite_updates');
        printf('<div class="grit-publication-actions"><a class="button" href="%s">Check for updates</a>', esc_url($check_url));
        if ($upgradable) {
            $bulk_url = wp_nonce_url(add_query_arg(['action' => 'update-selected',
                'plugins' => implode(',', $upgradable)], self_admin_url('update.php')), 'bulk-update-plugins');
            printf('<a class="button button-primary" href="%s">Update all available (%d)</a>', esc_url($bulk_url), count($upgradable));
        }
        echo '</div>';
    }
    if (!$cards) {
        echo '<p>No Grit Daily tools are available to this account.</p>';
    } else {
        echo '<ul class="grit-suite-grid">';
        foreach ($cards as $card) {
            printf('<li><a class="grit-suite-card" href="%s">
                <span class="grit-suite-card-top"><span class="grit-suite-icon dashicons %s" aria-hidden="true"></span>',
                esc_url($card['url']), esc_attr($card['icon']));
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
            if ($card['update_url'] !== '') {
                printf('<a class="button" aria-label="%s" href="%s">Update now</a>',
                    esc_attr('Update ' . $card['title']), esc_url($card['update_url']));
            }
            echo '</div></li>';
        }
        echo '</ul>';
    }
    echo '</section></div>';
}
