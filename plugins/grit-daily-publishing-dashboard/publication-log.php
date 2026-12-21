<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const LOG_COLUMNS = ['Title', 'Outlet', 'Author', 'Date published (ET)', 'Live article', 'Source'];
const LOG_CHECK = 'grit_publication_log_check';

function log_submissions(): bool {
    return (bool) get_option('grit_log_submissions', true);
}

function publication_log_checkbox(string $name, bool $enabled = true): void {
    if (!log_submissions()) return;
    printf('<label class="grit-check"><input type="hidden" name="%1$s" value="0"><input type="checkbox" name="%1$s" value="1" %2$s> Add to publication spreadsheet when live</label>',
        esc_attr($name), checked($enabled, true, false));
}

function tracked_submission(int $record, array $job): bool {
    return !empty($job['publication_log']) && empty($job['campaign']) && ($job['state'] ?? '') === 'Delivered' &&
        !empty($job['remote_id']) && log_submissions() && get_post_type($record) === 'grit_submission' &&
        !metadata_exists('post', $record, '_grit_sheet_defaults');
}

function schedule_log_check(int $record, string $account, array $job): void {
    $args = [$record, $account];
    $next = wp_next_scheduled(LOG_CHECK, $args);
    $when = time() + 30;
    if ($job['remote_status'] === 'future') {
        $due = $job['scheduled_at'] ?? strtotime(($job['post']['date_gmt'] ?? '') . ' UTC');
        $when = $due > time() ? $due + 60 : time() + 5 * MINUTE_IN_SECONDS;
    }
    if ($next && $next <= $when) return;
    if ($next) wp_unschedule_event($next, LOG_CHECK, $args);
    wp_schedule_single_event($when, LOG_CHECK, $args);
}

// Capture the confirmed destination result, never the requested publication status.
function log_delivery($meta_id, int $record, string $key, $job): void {
    if (!str_starts_with($key, '_grit_job_') || !is_array($job) || !tracked_submission($record, $job)) return;
    $account = substr($key, strlen('_grit_job_'));
    if (($job['remote_status'] ?? '') === 'future') {
        schedule_log_check($record, $account, $job);
        return;
    }
    if (!empty($job['publication_error']) || !is_live_publication($job)) return;
    if (empty($job['log_author'])) {
        // Older connectors return the byline only in their edit endpoint.
        schedule_log_check($record, $account, $job);
        return;
    }
    $source = get_post_meta($record, '_grit_source', true)['document'] ?? [];
    $origin = $source['google_url'] ?? (metadata_exists('post', $record, '_grit_google_document') ? 'Google Docs (link unavailable)' : 'manual');
    $row = [
        ($job['log_title'] ?? '') ?: $job['post']['title'], $job['label'], $job['log_author'],
        wp_date('Y-m-d', $job['published_at'], new \DateTimeZone('America/New_York')),
        $job['link'], $origin,
    ];
    // One stable slot per submission and outlet, including after a retry or edit.
    update_post_meta($record, '_grit_log_row_' . $account, wp_slash($row));
}
add_action('updated_post_meta', __NAMESPACE__ . '\log_delivery', 10, 4);
add_action('added_post_meta', __NAMESPACE__ . '\log_delivery', 10, 4);

add_action(LOG_CHECK, static function (int $record, string $account) {
    $job = delivery_job_for($record, $account);
    $site = sites()[$account] ?? null;
    if (!$job || !$site || !tracked_submission($record, $job)) return;
    if ($job['remote_status'] === 'future') {
        if (!empty($job['scheduled_at']) && $job['scheduled_at'] > time()) {
            schedule_log_check($record, $account, $job);
            return;
        }
        refresh_publication($record, $account, true);
        return;
    }
    if (!is_live_publication($job) || !empty($job['log_author'])) return;
    $remote = request($site, 'post/' . $job['remote_id']);
    if (is_wp_error($remote) || (int) ($remote['id'] ?? 0) !== (int) $job['remote_id'] || empty($remote['author_name'])) {
        wp_schedule_single_event(time() + HOUR_IN_SECONDS, LOG_CHECK, [$record, $account]);
        return;
    }
    $updated = record_remote_post($job, $site, $remote);
    unset($updated['publication_error']);
    update_post_meta($record, '_grit_job_' . $account, wp_slash($updated), $job);
}, 10, 2);

function publication_log_rows(?array &$keys = null): array {
    global $wpdb;
    $rows = [LOG_COLUMNS];
    $seen = [];
    $values = $wpdb->get_results($wpdb->prepare("SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
        WHERE meta_key LIKE %s ORDER BY meta_id", $wpdb->esc_like('_grit_log_row_') . '%'));
    foreach ($values as $value) {
        $row = maybe_unserialize($value->meta_value);
        if (!is_array($row) || count($row) !== count(LOG_COLUMNS)) continue;
        $url = untrailingslashit($row[4]);
        if (isset($seen[$url])) continue;
        if ($keys !== null) $keys[] = $value->post_id . ':' . substr($value->meta_key, strlen('_grit_log_row_'));
        $seen[$url] = true;
        $rows[] = array_map(static fn($cell) => preg_match('/^\s*[=+@-]/u', $cell) ? "'" . $cell : $cell, $row);
    }
    return $rows;
}

add_action('admin_post_grit_log_csv', static function () {
    authorize('grit_log_csv');
    nocache_headers();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="publications-' . gmdate('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    foreach (publication_log_rows() as $row) fputcsv($out, $row, ',', '"', '');
    exit;
});

require __DIR__ . '/publication-sheet.php';

add_action('admin_post_grit_recover_rows', static function () {
    authorize('grit_recover_rows');
    if (!log_submissions()) finish('settings&section=spreadsheet','Publication logging is paused.');
    $count = recover_log_rows(delivery_cards());
    finish('settings&section=spreadsheet', sprintf('%d missing placements processed. Older connectors may need a background byline check.', $count));
});

function recover_log_rows(iterable $cards): int {
    $count = 0;
    foreach ($cards as [$record,$account,$job]) {
        if (empty($job['progress_token']) || empty($job['campaign']) || empty($job['publication_log']) ||
            !empty($job['publication_error']) || single_value($record, '_grit_log_row_' . $account) ||
            single_value($record, '_grit_sheet_defaults') !== null) continue;
        $key = '_grit_job_' . $account;
        $stored = single_value($record, $key);
        if (empty($stored['campaign']) || empty($stored['progress_token']) || empty($stored['publication_log'])) continue;
        $corrected = $stored;
        unset($corrected['campaign']);
        if (!tracked_submission($record, $corrected)) continue;
        if (update_post_meta($record, $key, wp_slash($corrected), $stored)) $count++;
        wp_cache_delete($record,'post_meta');
        if ($count === 25) break;
    }
    return $count;
}
