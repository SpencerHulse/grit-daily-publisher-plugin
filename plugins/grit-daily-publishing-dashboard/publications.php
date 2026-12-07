<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const PUBLICATION_CHECK = 'grit_check_publication';

add_action(PUBLICATION_CHECK, __NAMESPACE__ . '\refresh_publication', 10, 2);

function record_remote_post(array $job, array $site, array $post): array {
    $job['remote_id'] = absint($post['id']);
    if (!empty($post['version'])) {
        $job['remote_version'] = $post['version'];
    }
    $job['remote_status'] = sanitize_key($post['status'] ?? '');
    $job['detail'] = 'Post #' . $job['remote_id'] . ' (' . $job['remote_status'] . ')';
    $job['link'] = esc_url_raw($post['link'] ?? '', ['http', 'https']);
    if ($job['remote_status'] === 'publish') {
        if (!$job['link'] && !empty($post['slug'])) {
            $slug = sanitize_title($post['slug']);
            if ($slug !== '') {
                $job['link'] = esc_url_raw(trailingslashit($site['url']) . $slug, ['https']);
            }
        }
        $date = $post['date_gmt'] ?? '';
        $job['published_at'] = $date ? strtotime($date . ' UTC') ?: time() : time();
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

function refresh_publication(int $record, string $destination): void {
    $key = '_grit_job_' . $destination;
    $stored = get_post_meta($record, $key, true);
    $site = sites()[$destination] ?? null;
    if (!is_array($stored) || !$site || ($stored['state'] ?? '') !== 'Delivered') {
        return;
    }
    $job = publication_job($stored);
    if (empty($job['remote_id']) || (($job['remote_status'] ?? '') === 'publish' && !empty($job['link']))) {
        return;
    }
    $remote = request($site, 'posts/' . (int) $job['remote_id'], query: [
        'context' => 'edit', '_fields' => 'id,status,link,slug,date_gmt',
    ], namespace: 'wp/v2');
    if (!is_wp_error($remote) && (int) ($remote['id'] ?? 0) === (int) $job['remote_id'] && !empty($remote['status'])) {
        $job = record_remote_post($job, $site, $remote);
    }
    $job['publication_checked_at'] = time();
    update_post_meta($record, $key, wp_slash($job), $stored);
}

function publications_screen(): void {
    $publications = [];
    $checks = 0;
    $pending = false;
    $sites = sites();
    $records = get_posts(['post_type' => 'grit_submission', 'post_status' => 'private', 'numberposts' => 50]);
    foreach ($records as $record) {
        foreach ((array) get_post_meta($record->ID, '_grit_deliveries', true) as $id) {
            $stored = get_post_meta($record->ID, '_grit_job_' . $id, true);
            if (!is_array($stored) || ($stored['state'] ?? '') !== 'Delivered') {
                continue;
            }
            $job = publication_job($stored);
            if (($job['remote_status'] ?? '') === 'publish' && esc_url($job['link'] ?? '', ['http', 'https'])) {
                $job['title'] = $job['post']['title'] ?? $record->post_title;
                $job['sort_date'] = $job['published_at'] ?? (int) get_post_timestamp($record);
                $publications[] = $job;
                continue;
            }
            if (empty($job['remote_id']) || !isset($sites[$id])) {
                continue;
            }
            $pending = true;
            $since = time() - (int) ($job['publication_checked_at'] ?? 0);
            if ($checks < 30 && $since >= 5 * MINUTE_IN_SECONDS && !wp_next_scheduled(PUBLICATION_CHECK, [$record->ID, $id])) {
                if (wp_schedule_single_event(time(), PUBLICATION_CHECK, [$record->ID, $id])) {
                    $checks++;
                }
            }
        }
    }
    usort($publications, static fn(array $a, array $b) => $b['sort_date'] <=> $a['sort_date']);

    echo '<section class="grit-panel grit-publications"><h2>Recent Publications</h2>';
    if ($pending) {
        echo '<p>The dashboard checks delivered drafts and scheduled posts in the background. Refresh this tab to see new publication links.</p>';
    }
    if (!$publications) {
        echo '<p>No published articles to show yet.</p></section>';
        return;
    }
    echo '<ul class="grit-publication-list">';
    foreach (array_slice($publications, 0, 25) as $publication) {
        $url = esc_url($publication['link'], ['http', 'https']);
        echo '<li><div><h3>' . esc_html($publication['title']) . '</h3><small>' . esc_html($publication['label']);
        if (!empty($publication['published_at'])) {
            echo ' · ' . esc_html(wp_date(get_option('date_format'), $publication['published_at']));
        }
        echo '</small></div><a href="' . $url . '">' . esc_html($publication['link']) . '</a></li>';
    }
    echo '</ul></section>';
}
