<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const PUBLICATION_CHECK = 'grit_check_publication';

add_action('admin_post_grit_toggle_publication', __NAMESPACE__ . '\toggle_publication');
add_action(PUBLICATION_CHECK, __NAMESPACE__ . '\refresh_publication', 10, 2);

function record_remote_post(array $job, array $site, array $post): array {
    $job['remote_id'] = absint($post['id']);
    if (!empty($post['version'])) {
        $job['remote_version'] = $post['version'];
    }
    $job['remote_status'] = sanitize_key($post['status'] ?? '');
    $job['detail'] = 'Post #' . $job['remote_id'] . ' (' . $job['remote_status'] . ')';
    $job['link'] = esc_url_raw($post['link'] ?? '', ['http', 'https']);
    if (array_key_exists('apple_news_enabled', $post)) {
        $job['apple_news_enabled'] = (bool) $post['apple_news_enabled'];
        $job['apple_news_url'] = esc_url_raw($post['apple_news_url'] ?? '', ['https']);
    }
    if ($job['remote_status'] === 'publish') {
        if (!$job['link'] && !empty($post['slug'])) {
            $slug = sanitize_title($post['slug']);
            if ($slug !== '') {
                $job['link'] = esc_url_raw(trailingslashit($site['url']) . $slug, ['https']);
            }
        }
        $date = $post['date_gmt'] ?? '';
        $job['published_at'] = $date ? strtotime($date . ' UTC') ?: ($job['published_at'] ?? time()) : ($job['published_at'] ?? time());
    }
    return $job;
}

function publication_job(array $job): array {
    // Previous versions stored the destination post ID and status in the delivery detail.
    if (!isset($job['remote_id']) && preg_match('/^Post #([1-9]\d*) \(([a-z0-9_-]+)\)$/D', $job['detail'] ?? '', $match)) {
        $job['remote_id'] = (int) $match[1];
        $job['remote_status'] = $match[2];
    }
    return $job;
}

function refresh_publication(int $record, string $destination, bool $force = false): bool {
    $key = '_grit_job_' . $destination;
    $stored = get_post_meta($record, $key, true);
    $site = sites()[$destination] ?? null;
    if (!is_array($stored) || !$site || ($stored['state'] ?? '') !== 'Delivered') {
        return false;
    }
    $job = publication_job($stored);
    if (empty($job['remote_id']) || (!$force && !needs_publication_check($job))) {
        return false;
    }
    $remote = request($site, 'publication/' . (int) $job['remote_id']);
    if (is_wp_error($remote) && $remote->get_error_code() === 'rest_no_route') {
        $remote = request($site, 'posts/' . (int) $job['remote_id'], query: [
            'context' => 'edit', '_fields' => 'id,status,link,slug,date_gmt',
        ], namespace: 'wp/v2');
    }
    $checked = !is_wp_error($remote) && (int) ($remote['id'] ?? 0) === (int) $job['remote_id'] && !empty($remote['status']);
    if ($checked) {
        $job = record_remote_post($job, $site, $remote);
        unset($job['publication_error']);
    } elseif (is_wp_error($remote) && $remote->get_error_code() === 'rest_post_invalid_id') {
        $job['remote_status'] = 'unavailable';
        unset($job['link']);
        $job['publication_error'] = 'The destination could not find this post.';
    } else {
        $job['publication_error'] = is_wp_error($remote) ?
            $remote->get_error_message() : 'The destination did not confirm the post status.';
    }
    $job['publication_checked_at'] = time();
    update_post_meta($record, $key, wp_slash($job), $stored);
    return $checked;
}

add_action('wp_ajax_grit_refresh_publication', __NAMESPACE__ . '\refresh_publication_ajax');

function refresh_publication_ajax(): void {
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access is required.', 403);
    }
    check_ajax_referer('grit_refresh_publication', 'nonce');
    $record = absint(input('record'));
    $destination = sanitize_key(input('destination'));
    if (!delivery_job_for($record, $destination)) {
        wp_send_json_error('That delivery was not found.', 404);
    }
    wp_send_json_success(['checked' => refresh_publication($record, $destination, true)]);
}

function is_live_publication(array $job): bool {
    return ($job['remote_status'] ?? '') === 'publish' && esc_url($job['link'] ?? '', ['http', 'https']) !== '';
}

function needs_publication_check(array $job): bool {
    return !is_live_publication($job) || (!empty($job['apple_news_enabled']) && empty($job['apple_news_url']));
}

function publication_filters(): array {
    return [
        'publication_search' => sanitize_text_field(wp_unslash($_GET['publication_search'] ?? '')),
        'show_hidden' => ($_GET['show_hidden'] ?? '') === '1' ? '1' : '',
    ];
}

function publication_filter_fields(array $filters): void {
    foreach ($filters as $name => $value) {
        if ($value !== '') {
            printf('<input type="hidden" name="%s" value="%s">', esc_attr($name), esc_attr($value));
        }
    }
}

function toggle_publication(): void {
    $record = absint(input('record'));
    $destination = sanitize_key(input('destination'));
    $task = input('visibility') === 'restore' ? 'restore' : 'hide';
    authorize('grit_publication_' . $task . '_' . $record . '_' . $destination);
    $return = 'publications&' . http_build_query(array_filter([
        'publication_search' => sanitize_text_field(input('publication_search')),
        'show_hidden' => input('show_hidden') === '1' ? '1' : '',
    ]), '', '&');
    if (!delivery_job_for($record, $destination) || ($task === 'hide' && queued_delivery_type($record, $destination))) {
        finish($return, 'This item cannot be hidden while a delivery is queued.');
    }
    $key = '_grit_publication_hidden_' . $destination;
    if ($task === 'restore') {
        delete_post_meta($record, $key);
        finish($return, 'Item restored to Recent Publications.');
    }
    update_post_meta($record, $key, '1');
    finish($return, 'Item hidden from Recent Publications.');
}

function publication_matches(array $entry, string $search): bool {
    $haystack = implode(' ', [$entry['title'], $entry['job']['label'], $entry['job']['link'] ?? '', $entry['job']['apple_news_url'] ?? '']);
    return $search === '' || stripos(remove_accents($haystack), remove_accents($search)) !== false;
}

function publications_screen(): void {
    $publications = [];
    $waiting = [];
    $checks = 0;
    $filters = publication_filters();
    $sites = sites();
    $records = get_posts(['post_type' => 'grit_submission', 'post_status' => 'private', 'numberposts' => 50]);
    foreach ($records as $record) {
        foreach ((array) get_post_meta($record->ID, '_grit_deliveries', true) as $id) {
            $stored = get_post_meta($record->ID, '_grit_job_' . $id, true);
            if (!is_array($stored)) {
                continue;
            }
            $hidden = get_post_meta($record->ID, '_grit_publication_hidden_' . $id, true) === '1';
            if ($hidden && $filters['show_hidden'] !== '1') {
                continue;
            }
            $job = publication_job($stored);
            $live = $job['state'] === 'Delivered' && is_live_publication($job);
            $can_check = $job['state'] === 'Delivered' && !empty($job['remote_id']) && isset($sites[$id]);
            $entry = [
                'job' => $job, 'title' => $job['post']['title'] ?? $record->post_title,
                'date' => $job['published_at'] ?? (int) get_post_timestamp($record),
                'record' => $record->ID, 'destination' => $id, 'can_check' => $can_check, 'hidden' => $hidden,
            ];
            if ($live) {
                if (publication_matches($entry, $filters['publication_search'])) {
                    $publications[] = $entry;
                }
            } else {
                $waiting[] = $entry;
            }
            $since = time() - (int) ($job['publication_checked_at'] ?? 0);
            if (!$hidden && $can_check && needs_publication_check($job) && $checks < 30 && $since >= 5 * MINUTE_IN_SECONDS &&
                !wp_next_scheduled(PUBLICATION_CHECK, [$record->ID, $id]) &&
                wp_schedule_single_event(time(), PUBLICATION_CHECK, [$record->ID, $id])) {
                $checks++;
            }
        }
    }
    usort($publications, static fn(array $a, array $b) => $b['date'] <=> $a['date']);

    echo '<section class="grit-panel grit-publications"><h2>Recent Publications</h2>';
    printf('<form method="get" action="%s" data-grit-publication-refresh data-grit-nonce="%s"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="publications"><button class="button" type="submit">Refresh</button> <span aria-live="polite" data-grit-refresh-status></span>',
        esc_url(admin_url('admin.php')), esc_attr(wp_create_nonce('grit_refresh_publication')), esc_attr(PAGE));
    publication_filter_fields($filters);
    echo '</form>';
    printf('<p data-grit-send-all hidden><button type="button" class="button button-primary" data-grit-send-all-button data-grit-nonce="%s">Send all</button> <span aria-live="polite" data-grit-send-all-status></span></p>',
        esc_attr(wp_create_nonce('grit_send_all')));
    printf('<form method="get" action="%s"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="publications">',
        esc_url(admin_url('admin.php')), esc_attr(PAGE));
    printf('<p><label>Search published articles <input type="search" name="publication_search" value="%s" placeholder="Title, outlet, or URL"></label> <button type="submit" class="button">Search</button></p>',
        esc_attr($filters['publication_search']));
    printf('<p><label><input type="checkbox" name="show_hidden" value="1"%s> Show hidden items</label> <button type="submit" class="button">Apply</button></p></form>',
        checked($filters['show_hidden'], '1', false));

    echo '<h3>Awaiting publication</h3>';
    if ($waiting) {
        echo '<p>Use Send now to send a queued delivery immediately with its selected status.</p><ul class="grit-publication-list">';
        foreach ($waiting as $entry) {
            publication_row($entry, false, $filters);
        }
        echo '</ul>';
    } else {
        echo '<p>No recent deliveries awaiting publication.</p>';
    }
    echo '<h3>Published links</h3>';
    if (!$publications) {
        echo $filters['publication_search'] === '' ? '<p>No live links to show yet.</p>' : '<p>No published articles match your search.</p>';
    } else {
        echo '<ul class="grit-publication-list">';
        foreach (array_slice($publications, 0, 25) as $entry) {
            publication_row($entry, true, $filters);
        }
        echo '</ul>';
    }
    echo '</section>';
}

function publication_row(array $entry, bool $live, array $filters): void {
    $job = $entry['job'];
    $status = $job['state'];
    if ($status === 'Delivered') {
        $status = [
            'publish' => 'Published', 'draft' => 'Draft', 'pending' => 'Pending review',
            'future' => 'Scheduled', 'private' => 'Private', 'trash' => 'Trashed',
            'unavailable' => 'Post unavailable',
        ][$job['remote_status'] ?? ''] ?? 'Delivered';
    }
    echo '<li';
    if ($entry['can_check']) {
        printf(' data-grit-publication-check data-record="%d" data-destination="%s" data-checked="%d"',
            $entry['record'], esc_attr($entry['destination']), (int) ($job['publication_checked_at'] ?? 0));
    }
    echo '><div><h3>' . esc_html($entry['title']) . '</h3><small>' . esc_html($job['label']);
    if ($live && !empty($job['published_at'])) {
        echo ' · ' . esc_html(wp_date(get_option('date_format'), $job['published_at']));
    }
    echo '</small></div><div>';
    printf('<span class="grit-status" data-state="%s">%s</span> ', esc_attr(sanitize_title($job['state'])), esc_html($status));
    if ($live) {
        echo '<a target="_blank" rel="noopener noreferrer" href="' . esc_url($job['link'], ['http', 'https']) . '">' . esc_html($job['link']) . '</a>';
        if (!empty($job['apple_news_url'])) {
            echo ' · <a target="_blank" rel="noopener noreferrer" href="' . esc_url($job['apple_news_url'], ['https']) . '">Apple News</a>';
        }
    } elseif (!empty($job['detail']) && $job['state'] !== 'Delivered') {
        echo '<small>' . esc_html($job['detail']) . '</small>';
    }
    if (!empty($job['publication_error'])) {
        echo '<small>' . esc_html($job['publication_error']) . '</small>';
    }
    echo '<div class="grit-publication-actions">';
    delivery_actions($entry['record'], $entry['destination'], $job, 'publications');
    if ($entry['hidden'] || !queued_delivery_type($entry['record'], $entry['destination'])) {
        $task = $entry['hidden'] ? 'restore' : 'hide';
        $label = $entry['hidden'] ? 'Restore to recent' : 'Hide from recent';
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="grit_toggle_publication"><input type="hidden" name="record" value="%d"><input type="hidden" name="destination" value="%s"><input type="hidden" name="visibility" value="%s"><input type="hidden" name="_wpnonce" value="%s">',
            esc_url(admin_url('admin-post.php')), $entry['record'], esc_attr($entry['destination']), esc_attr($task),
            esc_attr(wp_create_nonce('grit_publication_' . $task . '_' . $entry['record'] . '_' . $entry['destination'])));
        publication_filter_fields($filters);
        echo '<button class="button" type="submit">' . esc_html($label) . '</button></form>';
    }
    echo '</div>';
    echo '</div></li>';
}
