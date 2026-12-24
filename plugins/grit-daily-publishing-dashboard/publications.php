<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const PUBLICATION_CHECK = 'grit_check_publication';

add_action('admin_post_grit_toggle_publication', __NAMESPACE__ . '\toggle_publication');
add_action(PUBLICATION_CHECK, __NAMESPACE__ . '\refresh_publication', 10, 2);

function schedule_due(array $job): bool {
    $date = $job['post']['date_gmt'] ?? '';
    $timestamp = $date ? strtotime($date . ' UTC') : ($job['scheduled_at'] ?? 0);
    return $timestamp > 0 && $timestamp <= time();
}

function record_remote_post(array $job, array $site, array $post): array {
    $job['remote_id'] = absint($post['id']);
    if (!empty($post['slug'])) $job['remote_slug'] = sanitize_title($post['slug']);
    if (!empty($post['title'])) $job['remote_title'] = sanitize_text_field($post['title']);
    if (!empty($job['publication_log'])) {
        $job['log_author'] = sanitize_text_field($post['author_name'] ?? '');
        $job['log_title'] = sanitize_text_field($post['title'] ?? $job['post']['title']);
    }
    if (!empty($post['version'])) {
        $job['remote_version'] = $post['version'];
    }
    $job['remote_status'] = sanitize_key($post['status'] ?? '');
    if (in_array($job['remote_status'], ['draft','pending'], true) && isset($post['tag_names'], $post['modified_gmt'])) {
        $job['editorial_details'] = editorial_details($post);
    }
    $job['detail'] = 'Post #' . $job['remote_id'] . ' (' . $job['remote_status'] . ')';
    $requested = $job['post']['status'] ?? '';
    unset($job['status_error']);
    if ($requested !== '' && $requested !== $job['remote_status'] &&
        !($requested === 'future' && $job['remote_status'] === 'publish' && schedule_due($job))) {
        $labels = ['publish' => 'Published', 'future' => 'Scheduled', 'draft' => 'Draft', 'pending' => 'Pending review'];
        $job['status_error'] = sprintf('Requested %s, but the outlet kept this post as %s. Review it on the outlet or use Change status in the dashboard.',
            $labels[$requested] ?? $requested, $labels[$job['remote_status']] ?? $job['remote_status']);
    }
    $job['link'] = esc_url_raw($post['link'] ?? '', ['http', 'https']);
    if (array_key_exists('apple_news_enabled', $post)) {
        $job['apple_news_enabled'] = (bool) $post['apple_news_enabled'];
        $job['apple_news_url'] = esc_url_raw($post['apple_news_url'] ?? '', ['https']);
    }
    if ($job['remote_status'] === 'future' && !empty($post['date_gmt'])) {
        $job['scheduled_at'] = strtotime($post['date_gmt'] . ' UTC');
        if ($requested === 'future' && !empty($job['post']['date_gmt']) &&
            $job['scheduled_at'] !== strtotime($job['post']['date_gmt'] . ' UTC')) {
            $job['status_error'] = 'The outlet scheduled a different time. Check the post and correct its schedule.';
        }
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
    $job = delivery_job_for($record, $destination);
    if (!$job) {
        wp_send_json_error('That delivery was not found.', 404);
    }
    if (input('apple_news_only') === '1') {
        $pending = is_live_publication($job) && !empty($job['apple_news_enabled']) && empty($job['apple_news_url']);
        if ($pending && time() - (int) ($job['publication_checked_at'] ?? 0) >= MINUTE_IN_SECONDS) {
            refresh_publication($record, $destination);
            $job = delivery_job_for($record, $destination) ?? [];
        }
        wp_send_json_success(['apple_news_url' => is_live_publication($job) ?
            esc_url_raw($job['apple_news_url'] ?? '', ['https']) : '']);
    }
    wp_send_json_success(['checked' => refresh_publication($record, $destination, true)]);
}

add_action('wp_ajax_grit_publish_selected_draft', __NAMESPACE__ . '\publish_selected_draft_ajax');

function publish_selected_draft_ajax(): void {
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access is required.', 403);
    }
    check_ajax_referer('grit_publish_selected_draft', 'nonce');
    wp_send_json_success(publish_destination_draft(absint(input('record')), sanitize_key(input('destination'))));
}

function is_live_publication(array $job): bool {
    return ($job['remote_status'] ?? '') === 'publish' && esc_url($job['link'] ?? '', ['http', 'https']) !== '';
}

function apple_news_link(array $job): void {
    $url = esc_url($job['apple_news_url'] ?? '', ['https']);
    if ($url !== '') {
        printf('<a target="_blank" rel="noopener noreferrer" href="%s">Apple News</a>', $url);
    }
}

function needs_publication_check(array $job): bool {
    if (($job['remote_status'] ?? '') === 'future' && ($job['scheduled_at'] ?? 0) > time()) return false;
    return !is_live_publication($job) || (!empty($job['apple_news_enabled']) && empty($job['apple_news_url']));
}

const PUBLICATION_VIEWS = [
    'published' => 'Published',
    'drafts' => 'Drafts',
    'failed' => 'Failed',
    'other' => 'Other deliveries',
];

function publication_view($view): string {
    return is_string($view) && isset(PUBLICATION_VIEWS[$view]) ? $view : 'published';
}

function publication_filters(): array {
    return [
        'publication_view' => publication_view($_GET['publication_view'] ?? ''),
        'publication_search' => sanitize_text_field(wp_unslash($_GET['publication_search'] ?? '')),
        'publication_page' => max(1, absint($_GET['publication_page'] ?? 1)),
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

function publication_return(): string {
    return 'publications&' . http_build_query(array_filter([
        'publication_view' => publication_view(input('publication_view')),
        'publication_page' => max(1, absint(input('publication_page'))),
        'publication_search' => sanitize_text_field(input('publication_search')),
        'show_hidden' => input('show_hidden') === '1' ? '1' : '',
    ]), '', '&');
}

function toggle_publication(): void {
    $record = absint(input('record'));
    $destination = sanitize_key(input('destination'));
    $task = input('visibility') === 'restore' ? 'restore' : 'hide';
    authorize('grit_publication_' . $task . '_' . $record . '_' . $destination);
    $return = publication_return();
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

// Keep unresolved campaign deliveries accessible after they leave the recent 50.
// Store only the account in the index. Fetch the current job without loading source DOCX files.
add_action('updated_post_meta', static function ($meta_id, $record, $key, $value) {
    if (!str_starts_with($key, '_grit_job_') || !is_array($value)) return;
    $account = substr($key, strlen('_grit_job_'));
    if (campaign_problem($value)) {
        if (!in_array($account, get_post_meta($record, '_grit_campaign_problem'), true)) {
            add_post_meta($record, '_grit_campaign_problem', $account);
        }
    } elseif (!empty($value['campaign']) || get_post_meta($record, '_grit_campaign_problem')) {
        delete_post_meta($record, '_grit_campaign_problem', $account);
    }
}, 10, 4);

function campaign_problem(array $job): bool {
    return (!empty($job['campaign']) || !empty($job['progress_token'])) && (failed_delivery($job) ||
        ($job['state'] === 'Delivered' && !empty($job['status_error'])));
}

function older_campaign_problems(array $recent, array $sites, bool $show_hidden): array {
    global $wpdb;
    $seen = [];
    foreach ($recent as $entry) $seen[$entry['record']][$entry['destination']] = true;
    $entries = [];
    $results = $wpdb->get_results("SELECT p.ID, p.post_date_gmt, i.meta_value account, j.meta_value job, h.meta_value hidden
        FROM {$wpdb->postmeta} i JOIN {$wpdb->posts} p ON p.ID=i.post_id
        JOIN {$wpdb->postmeta} j ON j.post_id=p.ID AND j.meta_key=CONCAT('_grit_job_',i.meta_value)
        LEFT JOIN {$wpdb->postmeta} h ON h.post_id=p.ID AND h.meta_key=CONCAT('_grit_publication_hidden_',i.meta_value)
        WHERE i.meta_key='_grit_campaign_problem' AND p.post_type='grit_submission' AND p.post_status='private'");
    foreach ($results as $item) {
        $record = (int) $item->ID;
        $destination = $item->account;
        $hidden = $item->hidden === '1';
        if (isset($seen[$record][$destination]) || ($hidden && !$show_hidden)) continue;
        $job = maybe_unserialize($item->job);
        if (!is_array($job) || !campaign_problem($job)) continue;
        $seen[$record][$destination] = true;
        $entries[] = compact('record', 'destination', 'job', 'hidden') + [
            'title' => $job['post']['title'], 'date' => strtotime($item->post_date_gmt . ' UTC'),
            'can_check' => !empty($job['remote_id']) && isset($sites[$destination]),
        ];
    }
    return $entries;
}

function publications_screen(): void {
    $entries = [];
    $checks = 0;
    $filters = publication_filters();
    $sites = sites();
    $records = get_posts(['post_type' => 'grit_submission', 'post_status' => 'private', 'numberposts' => 50, 'update_post_meta_cache' => false, 'update_post_term_cache' => false, 'orderby' => ['date' => 'DESC', 'ID' => 'DESC']]);
    $fields = recent_delivery_fields($records);
    foreach ($records as $record) {
        $data = $fields[$record->ID] ?? [];
        foreach ($data['_grit_deliveries'] ?? [] as $id) {
            $stored = $data['_grit_card_' . $id] ?? single_value($record->ID, '_grit_job_' . $id);
            if (!is_array($stored)) {
                continue;
            }
            $hidden = ($data['_grit_publication_hidden_' . $id] ?? '') === '1';
            if ($hidden && $filters['show_hidden'] !== '1') {
                continue;
            }
            $job = publication_job($stored);
            $can_check = $job['state'] === 'Delivered' && !empty($job['remote_id']) && isset($sites[$id]);
            $entry = [
                'job' => $job, 'title' => $job['post']['title'] ?? $record->post_title,
                'date' => max($job['published_at'] ?? 0, (int) get_post_timestamp($record)),
                'record' => $record->ID, 'destination' => $id, 'can_check' => $can_check, 'hidden' => $hidden,
            ];
            $entries[] = $entry;
            $since = time() - (int) ($job['publication_checked_at'] ?? 0);
            if (!$hidden && $can_check && needs_publication_check($job) && $checks < 30 && $since >= 5 * MINUTE_IN_SECONDS &&
                !wp_next_scheduled(PUBLICATION_CHECK, [$record->ID, $id]) &&
                wp_schedule_single_event(time(), PUBLICATION_CHECK, [$record->ID, $id])) {
                $checks++;
            }
        }
    }
    $entries = array_merge($entries, older_campaign_problems($entries, $sites, $filters['show_hidden'] === '1'));
    usort($entries, static fn(array $a, array $b) =>
        [$b['date'], $b['record'], $b['destination']] <=> [$a['date'], $a['record'], $a['destination']]);
    $groups = array_fill_keys(array_keys(PUBLICATION_VIEWS), []);
    $recent = 0;
    foreach ($entries as $entry) {
        if (!campaign_problem($entry['job']) && ++$recent > 50) continue;
        if (!publication_matches($entry, $filters['publication_search'])) {
            continue;
        }
        $status = $entry['job']['state'] === 'Delivered' ? ($entry['job']['remote_status'] ?? '') : '';
        $group = failed_delivery($entry['job']) || campaign_problem($entry['job']) ? 'failed' : match ($status) {
            'publish' => 'published',
            'draft' => 'drafts',
            default => 'other',
        };
        $groups[$group][] = $entry;
    }
    $view = $filters['publication_view'];
    $entries = $groups[$view];
    $base = add_query_arg(array_filter([
        'page' => PAGE, 'tab' => 'publications', 'publication_search' => $filters['publication_search'],
        'show_hidden' => $filters['show_hidden'],
    ]), admin_url('admin.php'));
    $pages = max(1, (int) ceil(count($entries) / 10));
    $filters['publication_page'] = min($filters['publication_page'], $pages);
    $rows = array_slice($entries, ($filters['publication_page'] - 1) * 10, 10);

    echo '<section class="grit-panel grit-publications"><h2>Recent Publications</h2>';
    echo '<div class="grit-publication-filter">';
    printf('<form method="get" action="%s" data-grit-publication-refresh data-grit-nonce="%s"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="publications"><button class="button" type="submit">Refresh</button> <span aria-live="polite" data-grit-refresh-status></span>',
        esc_url(admin_url('admin.php')), esc_attr(wp_create_nonce('grit_refresh_publication')), esc_attr(PAGE));
    publication_filter_fields($filters);
    echo '</form>';
    printf('<p data-grit-send-all hidden><button type="button" class="button button-primary" data-grit-send-all-button data-grit-nonce="%s">Send all</button> <span aria-live="polite" data-grit-send-all-status></span></p>',
        esc_attr(wp_create_nonce('grit_send_all')));
    printf('<form method="get" action="%s"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="publications">',
        esc_url(admin_url('admin.php')), esc_attr(PAGE));
    publication_filter_fields(['publication_view' => $view]);
    printf('<p><label>Search recent deliveries <input type="search" name="publication_search" value="%s" placeholder="Title, outlet, or URL"></label> <button type="submit" class="button">Search</button></p>',
        esc_attr($filters['publication_search']));
    printf('<p><label><input type="checkbox" name="show_hidden" value="1"%s> Show hidden items</label> <button type="submit" class="button">Apply</button></p></form></div>',
        checked($filters['show_hidden'], '1', false));

    echo '<nav class="grit-publication-actions" aria-label="Publication status">';
    foreach (PUBLICATION_VIEWS as $key => $label) {
        printf('<a class="button%s" href="%s"%s>%s (%d)</a>',
            $key === $view ? ' button-primary' : '',
            esc_url(add_query_arg('publication_view', $key, $base)),
            $key === $view ? ' aria-current="page"' : '',
            esc_html($label), count($groups[$key]));
    }
    echo '</nav>';

    if ($view === 'drafts' && $rows) {
        printf('<div class="grit-publication-actions" data-grit-bulk-drafts data-nonce="%s" hidden>
            <label><input type="checkbox" data-grit-select-page> Select all on this page</label>
            <button type="button" class="button button-primary" data-grit-publish-selected disabled>Publish selected</button>
            <span role="status" data-grit-bulk-status></span>
            <a href="%s" data-grit-bulk-refresh hidden>Refresh draft list</a></div>
            <ul data-grit-bulk-results></ul>',
            esc_attr(wp_create_nonce('grit_publish_selected_draft')),
            esc_url(add_query_arg(['publication_view' => $view, 'publication_page' => $filters['publication_page']], $base)));
    }
    if ($rows) {
        echo '<ul class="grit-publication-list grit-result-list">';
        foreach ($rows as $entry) {
            publication_row($entry, $entry['job']['state'] === 'Delivered' && is_live_publication($entry['job']), $filters);
        }
        echo '</ul>';
    } else {
        echo '<p>No recent deliveries match this view.</p>';
    }
    if ($pages > 1) {
        $page_url = add_query_arg('publication_view', $view, $base);
        echo '<nav class="grit-publication-actions" aria-label="Recent publications pages">';
        for ($page = 1; $page <= $pages; $page++) {
            printf('<a class="button%s" href="%s"%s>%d</a>',
                $page === $filters['publication_page'] ? ' button-primary' : '',
                esc_url(add_query_arg('publication_page', $page, $page_url)),
                $page === $filters['publication_page'] ? ' aria-current="page"' : '', $page);
        }
        echo '</nav>';
    }
    echo '</section>';
}

function can_change_publication_status(array $entry, $revision = null): bool {
    $revision ??= single_value($entry['record'], '_grit_revision_' . $entry['destination']) ?? false;
    return $entry['can_check'] && in_array($entry['job']['remote_status'] ?? '', ['publish', 'draft', 'pending', 'future', 'private'], true) &&
        (!is_array($revision) || $revision['state'] === 'Delivered' || ($revision['error'] ?? '') === 'grit_remote_changed');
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
    $revision = single_value($entry['record'], '_grit_revision_' . $entry['destination']) ?? false;
    $can_change = can_change_publication_status($entry, $revision);
    echo '<li class="grit-result-row"';
    if ($entry['can_check']) {
        printf(' data-grit-publication-check data-record="%d" data-destination="%s" data-checked="%d"',
            $entry['record'], esc_attr($entry['destination']), (int) ($job['publication_checked_at'] ?? 0));
    }
    echo '><div class="grit-result-main">';
    if ($can_change && $job['remote_status'] === 'draft') {
        printf('<label hidden data-grit-draft-choice><input type="checkbox" aria-label="%s"> Select draft</label>',
            esc_attr('Select ' . $entry['title'] . ' on ' . $job['label']));
    }
    echo '<h3>' . esc_html($entry['title']) . '</h3><small>' . esc_html($job['label']);
    if ($live && !empty($job['published_at'])) {
        echo ' · ' . esc_html(wp_date(get_option('date_format'), $job['published_at']));
    }
    echo '</small>';
    if (!$live && !empty($job['detail']) && $job['state'] !== 'Delivered') {
        echo '<small>' . esc_html($job['detail']) . '</small>';
    }
    $step = delivery_step_label(is_array($revision) && failed_delivery($revision) ? $revision : $job);
    if ($step !== '') {
        echo '<small>' . esc_html($step) . '</small>';
    }
    $timing = delivery_timing_summary(is_array($revision) && isset($revision['timing_ms']) &&
        !failed_delivery($job) ? $revision : $job);
    if ($timing !== '') {
        echo '<small class="grit-delivery-timing">' . esc_html($timing) . '</small>';
    }
    if (!empty($job['publication_error'])) {
        echo '<small>' . esc_html($job['publication_error']) . '</small>';
    }
    if (!empty($job['status_error'])) {
        echo '<small>' . esc_html($job['status_error']) . '</small>';
    } elseif (($job['post']['status'] ?? '') === 'publish' && ($job['remote_status'] ?? '') === 'draft') {
        echo '<small>Requested Published, but the destination returned Draft.</small>';
    }
    echo '</div><div class="grit-result-side">';
    printf('<span class="grit-status" data-state="%s">%s</span>', esc_attr(sanitize_title($status)), esc_html($status));
    echo '<div class="grit-result-actions grit-publication-actions">';
    if ($live) {
        printf('<button type="button" class="button" data-verify="%d" data-account="%s">Verify live page</button><small role="status"></small>', $entry['record'], esc_attr($entry['destination']));
        $site = sites()[$entry['destination']] ?? null;
        if ($site && !empty($job['remote_id']) && get_option('grit_library_enabled')) {
            $key = site_group($site['url']).':'.$job['remote_id'];
            echo '<a class="button" href="'.esc_url(library_url(['reverse'=>$key])).'">Find incoming links</a>';
        }
        $link = esc_url($job['link'], ['http', 'https']);
        printf('<a class="button" target="_blank" rel="noopener noreferrer" href="%s">Open post</a>
            <button type="button" class="button" data-grit-copy-link="%s" hidden>Copy link</button>', $link, $link);
        if (!empty($job['apple_news_url'])) {
            apple_news_link($job);
        }
    }
    if ($can_change && $job['remote_status'] === 'draft') {
        publication_status_form($entry, $filters);
        echo '<button type="submit" class="button button-primary" name="publish_now" value="1">Publish now</button></form>';
    }
    printf('<a class="button" href="%s">Copy submission settings</a>', esc_url(add_query_arg('copy',$entry['record'],ops_url('paste'))));
    $token = $job['progress_token'] ?? '';
    if ($token && ($run = paced_run($token)) && $run['owner'] === get_current_user_id()) {
        printf('<a class="button" href="%s">Submission progress</a>', esc_url(add_query_arg([
            'page' => PAGE, 'tab' => 'submit', 'send_submission' => $token,
        ], admin_url('admin.php'))));
    }
    delivery_actions($entry['record'], $entry['destination'], $job, 'publications', $filters, $revision);
    if ($entry['can_check'] && in_array($job['remote_status'] ?? '', ['publish', 'draft', 'pending', 'future', 'private'], true)) {
        post_actions_link($entry['destination'], (int) $job['remote_id']);
    }
    if ($entry['hidden'] || ($job['state'] !== 'Queued' && ($revision['state'] ?? '') !== 'Queued')) {
        $task = $entry['hidden'] ? 'restore' : 'hide';
        $label = $entry['hidden'] ? 'Restore to recent' :
            ((failed_delivery($job) || (is_array($revision) && failed_delivery($revision))) ? 'Remove from recent' : 'Hide from recent');
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="grit_toggle_publication"><input type="hidden" name="record" value="%d"><input type="hidden" name="destination" value="%s"><input type="hidden" name="visibility" value="%s"><input type="hidden" name="_wpnonce" value="%s">',
            esc_url(admin_url('admin-post.php')), $entry['record'], esc_attr($entry['destination']), esc_attr($task),
            esc_attr(wp_create_nonce('grit_publication_' . $task . '_' . $entry['record'] . '_' . $entry['destination'])));
        publication_filter_fields($filters);
        echo '<button class="button" type="submit">' . esc_html($label) . '</button></form>';
    }
    echo '</div>';
    echo '</div></li>';
}

function publication_status_form(array $entry, array $filters): void {
    form('grit_save_revision');
    wp_nonce_field('grit_status_' . $entry['record'] . '_' . $entry['destination'], 'grit_revision_token', false);
    printf('<input type="hidden" name="record" value="%d"><input type="hidden" name="destination" value="%s">
        <input type="hidden" name="status_only" value="1"><input type="hidden" name="current_status" value="%s">',
        $entry['record'], esc_attr($entry['destination']), esc_attr($entry['job']['remote_status']));
    publication_filter_fields($filters);
}
