<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('admin_post_grit_open_pending', __NAMESPACE__ . '\open_pending_article');

add_action('wp_ajax_grit_pending_outlet', __NAMESPACE__ . '\load_pending_outlet');

function default_pending_destination(array $sites): string {
    foreach ($sites as $id => $site) {
        $host = strtolower((string) wp_parse_url($site['url'], PHP_URL_HOST));
        if (in_array($host, ['gritdaily.com', 'www.gritdaily.com'], true)) {
            return (string) $id;
        }
    }
    return '';
}

function pending_articles_url(string $destination, int $page = 1): string {
    return add_query_arg(['page' => PAGE, 'tab' => 'pending', 'destination' => $destination, 'pending_page' => $page], admin_url('admin.php'));
}

function pending_articles_screen(): void {
    $sites = sites();
    $destination = is_string($_GET['destination'] ?? null) ? sanitize_key($_GET['destination']) : default_pending_destination($sites);
    $page = is_scalar($_GET['pending_page'] ?? null) ? max(1, min(10000, absint($_GET['pending_page']))) : 1;
    echo '<section class="grit-panel"><h2>Pending articles</h2>';
    if (!$sites) {
        echo '<p>Connect a WordPress destination in Settings to review its pending articles.</p></section>';
        return;
    }
    printf('<form method="get" action="%s"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="pending">',
        esc_url(admin_url('admin.php')), esc_attr(PAGE));
    echo '<p class="grit-field"><label><span>Destination account</span><select name="destination" required><option value="">Choose an outlet</option>';
    printf('<option value="all-outlets"%s>All outlets</option>', selected($destination, 'all-outlets', false));
    $groups = destination_groups($sites);
    foreach ($groups as $accounts) {
        foreach ($accounts as $id => $site) {
            printf('<option value="%s"%s>%s</option>', esc_attr($id), selected($destination, $id, false),
                esc_html($site['label'] . ' — ' . $site['user']));
        }
    }
    echo '</select></label></p><button type="submit" class="button button-primary">Show pending articles</button></form>';
    if ($destination === 'all-outlets') {
        printf('<div data-grit-pending-outlets data-url="%s" data-nonce="%s">',
            esc_url(admin_url('admin-ajax.php')), esc_attr(wp_create_nonce('grit_pending_outlet')));
        foreach ($groups as $accounts) {
            $account = default_pending_destination($accounts) ?: (string) array_key_first($accounts);
            printf('<section class="grit-panel"><h3>%s</h3><div data-account="%s" aria-live="polite"><p>Waiting to check…</p></div></section>',
                esc_html($accounts[$account]['label']), esc_attr($account));
        }
        echo '</div><noscript><p>Enable JavaScript to check all outlets, or choose an individual account above.</p></noscript>';
    } elseif (isset($sites[$destination])) {
        pending_outlet_posts($destination, $sites[$destination], $page);
    }
    echo '</section>';
}

function load_pending_outlet(): void {
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access is required.', 403);
    }
    check_ajax_referer('grit_pending_outlet', 'nonce');
    $destination = sanitize_key(input('account'));
    $site = sites()[$destination] ?? null;
    if (!$site) {
        wp_send_json_error('This outlet is no longer connected.', 404);
    }
    ob_start();
    pending_outlet_posts($destination, $site, 1, true);
    wp_send_json_success(ob_get_clean());
}

function pending_outlet_posts(string $destination, array $site, int $page, bool $all = false): void {
    $size = 20;
    $posts = request($site, 'posts', query: [
        'status' => 'pending', 'context' => 'edit', 'per_page' => $size + 1, 'offset' => ($page - 1) * $size,
        'orderby' => 'id', 'order' => 'desc', '_fields' => 'id,title,modified_gmt',
    ], namespace: 'wp/v2', timeout: $all ? 8 : 25);
    if (is_wp_error($posts) || !is_array($posts) || !array_is_list($posts)) {
        echo '<p>' . esc_html(is_wp_error($posts) ? $posts->get_error_message() : 'The destination did not return a list of posts.') . '</p>';
        return;
    }

    if (!$posts) {
        echo '<p>No pending articles on this page.</p>';
    } else {
        echo '<ul class="grit-result-list">';
        foreach (array_slice($posts, 0, $size) as $post) {
            $id = absint($post['id'] ?? 0);
            if (!$id) {
                continue;
            }
            $title = sanitize_text_field($post['title']['raw'] ?? '') ?: 'Post #' . $id;
            $modified = !empty($post['modified_gmt']) ? strtotime($post['modified_gmt'] . ' UTC') : false;
            $url = add_query_arg(['action' => 'grit_open_pending', 'destination' => $destination, 'post_id' => $id,
                'pending_page' => $page, 'pending_scope' => $all ? 'all-outlets' : ''], admin_url('admin-post.php'));
            printf('<li class="grit-result-row"><div class="grit-result-main"><h3>%s</h3><small>%s</small></div>
                <div class="grit-result-side"><span class="grit-status" data-state="pending-review">Pending review</span>
                <div class="grit-result-actions"><a class="button" href="%s">Edit and resend</a></div></div></li>',
                esc_html($title), esc_html($modified ? 'Edited ' . wp_date(get_option('date_format'), $modified) : $site['label']),
                esc_url(wp_nonce_url($url, 'grit_open_pending_' . $destination . '_' . $id)));
        }
        echo '</ul>';
    }
    echo '<nav class="grit-publication-actions" aria-label="Pending article pages">';
    if ($page > 1) {
        printf('<a class="button" href="%s">Previous page</a>', esc_url(pending_articles_url($destination, $page - 1)));
    }
    if (count($posts) > $size && $page < 10000) {
        printf('<a class="button" href="%s">%s</a>', esc_url(pending_articles_url($destination, $page + 1)),
            $all ? 'More from this outlet' : 'Next page');
    }
    echo '</nav>';
}

function open_pending_article(): void {
    $destination = is_string($_GET['destination'] ?? null) ? sanitize_key($_GET['destination']) : '';
    $id = is_scalar($_GET['post_id'] ?? null) ? absint($_GET['post_id']) : 0;
    authorize('grit_open_pending_' . $destination . '_' . $id);
    $page = is_scalar($_GET['pending_page'] ?? null) ? max(1, min(10000, absint($_GET['pending_page']))) : 1;
    $scope = ($_GET['pending_scope'] ?? '') === 'all-outlets' ? 'all-outlets' : $destination;
    $return = 'pending&' . http_build_query(['destination' => $scope, 'pending_page' => $page]);
    $site = sites()[$destination] ?? null;
    if (!$site || !$id) {
        finish($return, 'Choose a pending post on a connected site.');
    }
    $post = request($site, 'post/' . $id);
    if (is_wp_error($post)) {
        finish($return, $post->get_error_message());
    }
    if ((int) ($post['id'] ?? 0) !== $id || ($post['status'] ?? '') !== 'pending' ||
        !is_string($post['version'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $post['version'])) {
        finish($return, 'This article is no longer available for pending review. Refresh the list.');
    }
    $record = track_article_for_edit($destination, $site, $post);
    if (is_wp_error($record)) {
        finish($return, $record->get_error_message());
    }
    wp_safe_redirect(revision_url($record, $destination));
    exit;
}
