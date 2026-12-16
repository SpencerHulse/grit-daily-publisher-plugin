<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('admin_post_grit_open_pending', __NAMESPACE__ . '\open_pending_article');

function pending_articles_url(string $destination, int $page = 1): string {
    return add_query_arg(['page' => PAGE, 'tab' => 'pending', 'destination' => $destination, 'pending_page' => $page], admin_url('admin.php'));
}

function pending_articles_screen(): void {
    $sites = sites();
    $destination = is_string($_GET['destination'] ?? null) ? sanitize_key($_GET['destination']) : '';
    $page = is_scalar($_GET['pending_page'] ?? null) ? max(1, min(10000, absint($_GET['pending_page']))) : 1;
    echo '<section class="grit-panel"><h2>Pending articles</h2>';
    if (!$sites) {
        echo '<p>Connect a WordPress destination in Settings to review its pending articles.</p></section>';
        return;
    }
    printf('<form method="get" action="%s"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="pending">',
        esc_url(admin_url('admin.php')), esc_attr(PAGE));
    echo '<p class="grit-field"><label><span>Destination account</span><select name="destination" required><option value="">Choose an outlet</option>';
    foreach (destination_groups($sites) as $accounts) {
        foreach ($accounts as $id => $site) {
            printf('<option value="%s"%s>%s</option>', esc_attr($id), selected($destination, $id, false),
                esc_html($site['label'] . ' — ' . $site['user']));
        }
    }
    echo '</select></label></p><button type="submit" class="button button-primary">Show pending articles</button></form>';
    if (!isset($sites[$destination])) {
        echo '</section>';
        return;
    }

    $size = 20;
    $posts = request($sites[$destination], 'posts', query: [
        'status' => 'pending', 'context' => 'edit', 'per_page' => $size + 1, 'offset' => ($page - 1) * $size,
        'orderby' => 'id', 'order' => 'desc', '_fields' => 'id,title,modified_gmt',
    ], namespace: 'wp/v2');
    if (is_wp_error($posts) || !array_is_list($posts)) {
        echo '<p>' . esc_html(is_wp_error($posts) ? $posts->get_error_message() : 'The destination did not return a list of posts.') . '</p></section>';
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
                'pending_page' => $page], admin_url('admin-post.php'));
            printf('<li class="grit-result-row"><div class="grit-result-main"><h3>%s</h3><small>%s</small></div>
                <div class="grit-result-side"><span class="grit-status" data-state="pending-review">Pending review</span>
                <div class="grit-result-actions"><a class="button" href="%s">Edit and resend</a></div></div></li>',
                esc_html($title), esc_html($modified ? 'Edited ' . wp_date(get_option('date_format'), $modified) : $sites[$destination]['label']),
                esc_url(wp_nonce_url($url, 'grit_open_pending_' . $destination . '_' . $id)));
        }
        echo '</ul>';
    }
    echo '<nav class="grit-publication-actions" aria-label="Pending article pages">';
    if ($page > 1) {
        printf('<a class="button" href="%s">Previous page</a>', esc_url(pending_articles_url($destination, $page - 1)));
    }
    if (count($posts) > $size && $page < 10000) {
        printf('<a class="button" href="%s">Next page</a>', esc_url(pending_articles_url($destination, $page + 1)));
    }
    echo '</nav></section>';
}

function open_pending_article(): void {
    $destination = is_string($_GET['destination'] ?? null) ? sanitize_key($_GET['destination']) : '';
    $id = is_scalar($_GET['post_id'] ?? null) ? absint($_GET['post_id']) : 0;
    authorize('grit_open_pending_' . $destination . '_' . $id);
    $page = is_scalar($_GET['pending_page'] ?? null) ? max(1, min(10000, absint($_GET['pending_page']))) : 1;
    $return = 'pending&' . http_build_query(['destination' => $destination, 'pending_page' => $page]);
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
