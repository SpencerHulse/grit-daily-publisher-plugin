<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('admin_post_grit_open_article', __NAMESPACE__ . '\open_article');

function edit_by_url_screen(): void {
    $groups = destination_groups(sites());
    echo '<section class="grit-panel"><h2>Edit by URL</h2>';
    if (!$groups) {
        echo '<p>Connect a WordPress destination in Settings to open one of its posts.</p></section>';
        return;
    }
    echo '<p>Paste the current URL of an article on a connected site. You can review the article before queuing any changes.</p>';
    form('grit_open_article');
    field('Article URL', 'article_url', 'url', true);
    echo '<p class="grit-field"><label for="grit-url-destination"><span>Destination account</span></label><select id="grit-url-destination" name="destination"><option value="">Match by article URL</option>';
    foreach ($groups as $accounts) {
        foreach ($accounts as $id => $site) {
            printf('<option value="%s">%s</option>', esc_attr($id), esc_html($site['label'] . ' — ' . $site['user']));
        }
    }
    echo '</select></p><p class="description">If the site has multiple connected accounts, choose one here.</p>';
    submit_button('Open article');
    echo '</form></section>';
}

function match_article_accounts(string $url, array $sites): array {
    $matches = [];
    $path_length = -1;
    foreach ($sites as $id => $site) {
        if (!\GritDailyArticleUrls\matches_site($url, $site['url'])) {
            continue;
        }
        $length = strlen(untrailingslashit((string) wp_parse_url($site['url'], PHP_URL_PATH)));
        if ($length < $path_length) {
            continue;
        }
        if ($length > $path_length) {
            $matches = [];
            $path_length = $length;
        }
        $matches[$id] = $site;
    }
    return $matches;
}

function open_article(): void {
    authorize('grit_open_article');
    $url = trim(input('article_url'));
    if ($url === '' || strlen($url) > 2048) {
        finish('open', 'Enter the current article URL.');
    }
    $accounts = match_article_accounts($url, sites());
    $destination = input('destination');
    if (!$accounts) {
        finish('open', 'That URL does not match a connected WordPress site.');
    }
    if ($destination === '' && count($accounts) === 1) {
        $destination = array_key_first($accounts);
    }
    if (!isset($accounts[$destination])) {
        finish('open', 'Choose a destination account that matches the article URL.');
    }
    $site = $accounts[$destination];
    $post = request($site, 'resolve-post', ['url' => $url]);
    if (is_wp_error($post)) {
        finish('open', $post->get_error_message());
    }
    $id = absint($post['id'] ?? 0);
    if (!$id || !is_string($post['version'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $post['version'])) {
        finish('open', 'The destination connector did not return a valid article.');
    }
    $record = track_article_for_edit($destination, $site, $post);
    if (is_wp_error($record)) {
        finish('open', $record->get_error_message());
    }
    wp_safe_redirect(revision_url($record, $destination));
    exit;
}

function find_tracked_article(string $destination, int $remote_id): int {
    $key = '_grit_job_' . $destination;
    // Include pre-0.4 deliveries that recorded the destination ID as part of the status message.
    $records = get_posts([
        'post_type' => 'grit_submission', 'post_status' => 'private', 'fields' => 'ids',
        'numberposts' => -1,
        'meta_query' => [
            'relation' => 'OR',
            ['key' => $key, 'value' => '"remote_id";i:' . $remote_id . ';', 'compare' => 'LIKE'],
            ['key' => $key, 'value' => 'Post #' . $remote_id . ' (', 'compare' => 'LIKE'],
        ],
    ]);
    foreach ($records as $record) {
        $job = delivery_job_for((int) $record, $destination);
        if ($job && $job['state'] === 'Delivered' && (int) ($job['remote_id'] ?? 0) === $remote_id) {
            return (int) $record;
        }
    }
    return 0;
}

function track_article_for_edit(string $destination, array $site, array $post) {
    $remote_id = (int) $post['id'];
    $lock = 'grit_open_article_' . hash('sha256', $destination . ':' . $remote_id);
    if (!add_option($lock, '1', '', false)) {
        return new \WP_Error('grit_article_busy', 'This article is already opening. Try again shortly.');
    }
    try {
        $existing = find_tracked_article($destination, $remote_id);
        if ($existing) {
            return $existing;
        }
        $title = sanitize_text_field($post['title'] ?? '') ?: 'Post #' . $remote_id;
        $job = record_remote_post(['state' => 'Delivered', 'label' => $site['label'], 'post' => ['title' => $title]], $site, $post);
        $record = wp_insert_post([
            'post_type' => 'grit_submission', 'post_status' => 'private', 'post_title' => wp_slash($title),
            'post_author' => get_current_user_id(),
        ], true);
        if (is_wp_error($record)) {
            return $record;
        }
        if (!add_post_meta($record, '_grit_deliveries', [$destination], true) ||
            !add_post_meta($record, '_grit_job_' . $destination, wp_slash($job), true)) {
            wp_delete_post($record, true);
            return new \WP_Error('grit_article_storage', 'Could not save the article reference.');
        }
        return $record;
    } finally {
        delete_option($lock);
    }
}
