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
    return $cards;
});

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

function suite_screen(): void {
    if (!current_user_can(CAPABILITY)) {
        return;
    }
    global $submenu;
    $registered = registered_suite_plugins();
    $cards = [];
    foreach ($submenu[SUITE_PAGE] ?? [] as [$label, $capability, $slug]) {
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
        $cards[$slug] = [
            'url' => $url,
            'title' => sanitize_text_field($data['title'] ?? '') ?: wp_strip_all_tags($label),
            'description' => sanitize_text_field($data['description'] ?? '') ?: sanitize_text_field($headers['description'] ?? ''),
            'version' => sanitize_text_field($headers['version'] ?? ''),
            'icon' => is_string($icon) && preg_match('/^dashicons-[a-z0-9-]+$/D', $icon) ? $icon : 'dashicons-admin-plugins',
        ];
    }

    echo '<div class="wrap grit-dashboard grit-suite">
        <header class="grit-masthead"><h1><span>Grit Daily</span> Plugins</h1></header>
        <section class="grit-suite-directory" aria-labelledby="grit-suite-tools"><h2 id="grit-suite-tools">Active tools</h2>';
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
            echo '<span class="grit-suite-open" aria-hidden="true">Open <span class="dashicons dashicons-arrow-right-alt"></span></span></a></li>';
        }
        echo '</ul>';
    }
    echo '</section><section class="grit-suite-directory" aria-labelledby="grit-suite-connectors"><h2 id="grit-suite-connectors">Outlet connectors</h2>';
    connector_directory();
    echo '</section></div>';
}
