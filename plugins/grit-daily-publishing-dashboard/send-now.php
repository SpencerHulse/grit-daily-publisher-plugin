<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('admin_post_grit_send_now', __NAMESPACE__ . '\send_now');

function run_locked_delivery(int $record, string $destination, callable $send): bool {
    global $wpdb;
    $site = sites()[$destination] ?? null;
    $scope = $site ? site_group($site['url']) : $destination;
    $lock = 'grit-send-' . substr(hash('sha256', DB_NAME . ':' . $wpdb->posts . ':' . $scope), 0, 48);
    if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
        return false;
    }
    try {
        // Another request may have completed this job before we acquired the lock.
        wp_cache_delete($record, 'post_meta');
        $send($record, $destination);
        return true;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function delivery_elapsed_ms($started): int {
    return (int) round((hrtime(true) - $started) / 1000000);
}

function save_delivery_attempt(int $record, string $key, array $job, array $timings, $started): void {
    $job['timing_ms'] = $timings + ['total' => delivery_elapsed_ms($started)];
    update_post_meta($record, $key, wp_slash($job));
}

function delivery_timing_summary(array $job): string {
    $timings = $job['timing_ms'] ?? [];
    if (!isset($timings['total'])) {
        return '';
    }
    $labels = ['total' => 'Attempt', 'connection' => 'Connection check', 'prepare' => 'Prepare content',
        'request' => 'Destination request', 'confirm' => 'Confirm response'];
    $parts = [];
    foreach ($labels as $key => $label) {
        if (isset($timings[$key])) {
            $milliseconds = (int) $timings[$key];
            $parts[] = $label . ' ' . ($milliseconds < 100 ? '<0.1 s' : number_format_i18n($milliseconds / 1000, 1) . ' s');
        }
    }
    return implode(' · ', $parts);
}

function send_now_button(int $record, string $destination, string $return_to, array $filters = []): void {
    printf('<form method="post" action="%s"><input type="hidden" name="action" value="grit_send_now"><input type="hidden" name="_wpnonce" value="%s"><input type="hidden" name="record" value="%d"><input type="hidden" name="destination" value="%s"><input type="hidden" name="return_to" value="%s">',
        esc_url(admin_url('admin-post.php')), esc_attr(wp_create_nonce('grit_send_' . $record . '_' . $destination)),
        $record, esc_attr($destination), esc_attr($return_to));
    publication_filter_fields($filters);
    echo '<button type="submit" class="button">Send now</button></form>';
}

function send_now(): void {
    $record = absint(input('record'));
    $destination = sanitize_key(input('destination'));
    authorize('grit_send_' . $record . '_' . $destination);
    $return_to = input('return_to') === 'publications' ? publication_return() : 'publications';
    $result = send_queued_delivery($record, $destination);
    finish($return_to, $result['message']);
}

add_action('wp_ajax_grit_queued_deliveries', __NAMESPACE__ . '\queued_deliveries_ajax');
add_action('wp_ajax_grit_send_queued_delivery', __NAMESPACE__ . '\send_queued_delivery_ajax');

function authorize_bulk_send(): void {
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access is required.', 403);
    }
    check_ajax_referer('grit_send_all', 'nonce');
}

function queued_deliveries_ajax(): void {
    authorize_bulk_send();
    $queued = serialize('state') . serialize('Queued');
    $records = get_posts([
        'post_type' => 'grit_submission', 'post_status' => 'private', 'fields' => 'ids',
        'numberposts' => -1, 'order' => 'ASC', 'orderby' => 'ID',
        'meta_query' => [
            'relation' => 'OR',
            ['key' => '_grit_job_', 'compare_key' => 'LIKE', 'value' => $queued, 'compare' => 'LIKE'],
            ['key' => '_grit_revision_', 'compare_key' => 'LIKE', 'value' => $queued, 'compare' => 'LIKE'],
        ],
    ]);
    $sites = sites();
    $deliveries = [];
    foreach ($records as $record) {
        foreach ((array) get_post_meta($record, '_grit_deliveries', true) as $destination) {
            if (isset($sites[$destination]) && queued_delivery_type((int) $record, $destination)) {
                $deliveries[] = ['record' => (int) $record, 'destination' => $destination];
            }
        }
    }
    wp_send_json_success($deliveries);
}

function send_queued_delivery_ajax(): void {
    authorize_bulk_send();
    wp_send_json_success(send_queued_delivery(absint(input('record')), sanitize_key(input('destination'))));
}

function queued_delivery_type(int $record, string $destination): ?string {
    $job = delivery_job_for($record, $destination);
    if (($job['state'] ?? '') === 'Queued') {
        return 'job';
    }
    if (($job['state'] ?? '') === 'Delivered') {
        $revision = get_post_meta($record, '_grit_revision_' . $destination, true);
        if (($revision['state'] ?? '') === 'Queued') {
            return 'revision';
        }
    }
    return null;
}

function send_queued_delivery(int $record, string $destination): array {
    $type = isset(sites()[$destination]) ? queued_delivery_type($record, $destination) : null;
    if (!$type) {
        return ['state' => 'skipped', 'message' => 'That delivery is no longer queued or is unavailable.'];
    }
    $finished = $type === 'revision' ? dispatch_revision($record, $destination) : dispatch($record, $destination);
    if (!$finished) {
        return ['state' => 'waiting', 'message' => 'This site is busy. The delivery is still queued.'];
    }
    $result = get_post_meta($record, '_grit_' . $type . '_' . $destination, true);
    if (($result['state'] ?? '') === 'Delivered') {
        $job = delivery_job_for($record, $destination);
        if (!empty($job['status_error'])) {
            return ['state' => 'review', 'message' => $job['status_error']];
        }
        return ['state' => 'sent', 'message' => 'Sent. ' . $result['detail']];
    }
    if (($result['state'] ?? '') === 'Needs review') {
        return ['state' => 'review', 'message' => 'Needs review. ' . $result['detail']];
    }
    return ['state' => 'waiting', 'message' => 'Check Recent Publications for the latest delivery status.'];
}

function auto_send_panel(): void {
    $token = $_GET['send_submission'] ?? '';
    if (!is_string($token) || !wp_is_uuid($token, 4)) {
        return;
    }
    $deliveries = submission_items($token);
    if (!$deliveries) {
        return;
    }
    printf('<button type="button" class="button" data-grit-progress-open>View current submissions</button>
        <dialog class="grit-preview grit-progress" aria-labelledby="grit-progress-title" data-grit-progress data-token="%s" data-nonce="%s">
        <div class="grit-preview-header"><div><h2 id="grit-progress-title">Submission progress</h2><p role="status"></p></div>
        <button class="button" type="button" data-grit-progress-close autofocus>Close</button></div>
        <div data-paced-decision hidden><p role="alert"></p>
        <button type="button" class="button button-primary" data-again>Retry</button>
        <button type="button" class="button" data-skip>Move on</button></div><div data-grit-progress-list></div></dialog>',
        esc_attr($token), esc_attr(wp_create_nonce('grit_send_all')));
}

add_action('wp_ajax_grit_current_delivery', __NAMESPACE__ . '\current_delivery_ajax');

function current_delivery_ajax(): void {
    authorize_bulk_send();
    $token = input('token');
    $deliveries = submission_items($token);
    if (!is_array($deliveries)) {
        wp_send_json_error('This submission session expired. Open Recent Publications to manage these deliveries.', 404);
    }
    $action = input('operation');
    $record = absint(input('record'));
    $destination = sanitize_key(input('destination'));
    $message = '';
    if ($action !== '') {
        if (!in_array(['record' => $record, 'destination' => $destination], $deliveries, true)) {
            wp_send_json_error('This delivery is outside the current submission.', 403);
        }
        if (in_array($action, ['step', 'again', 'skip'], true)) {
            paced_step($token, $action, compact('record', 'destination'));
        } elseif (paced_run($token) && $action !== 'refresh') {
            wp_send_json_error('Finish the current submission sequence first.');
        }
        if ($action === 'retry') {
            $queued = queue_delivery_retry($record, $destination);
            if (is_wp_error($queued)) {
                $message = $queued->get_error_message();
            }
        }
        if ($message === '' && in_array($action, ['send', 'retry', 'publish'], true)) {
            $result = $action === 'publish' ? publish_destination_draft($record, $destination) : send_queued_delivery($record, $destination);
            $message = $result['state'] === 'skipped' ? '' : $result['message'];
        }
        if ($action === 'refresh') {
            refresh_publication($record, $destination, true);
        }
        $deliveries = [['record' => $record, 'destination' => $destination]];
    }
    $rows = [];
    $sites = sites();
    foreach ($deliveries as $delivery) {
        $record = $delivery['record'];
        $destination = $delivery['destination'];
        $job = delivery_job_for($record, $destination);
        if (!$job) {
            $rows[] = $delivery + ['title' => 'Submission unavailable', 'outlet' => $destination,
                'status' => 'Needs review', 'detail' => 'The delivery record is missing.'];
            continue;
        }
        $revision = get_post_meta($record, '_grit_revision_' . $destination, true);
        $queued = queued_delivery_type($record, $destination);
        $failed = failed_delivery($job) ? $job : (is_array($revision) && failed_delivery($revision) ? $revision : null);
        $status = $job['state'] === 'Delivered' ? ([
            'publish' => 'Published', 'draft' => 'Draft', 'pending' => 'Pending review', 'future' => 'Scheduled', 'trash' => 'Trashed',
        ][$job['remote_status'] ?? ''] ?? 'Delivered') : $job['state'];
        $state = campaign_result($job, (array) $revision);
        $rows[] = $delivery + [
            'repair' => $state['repair'],
            'title' => get_the_title($record), 'outlet' => $job['label'],
            'site' => isset($sites[$destination]) ? site_group($sites[$destination]['url']) : $destination,
            'step' => delivery_step_label($failed ?? $job),
            'timing' => delivery_timing_summary(is_array($revision) && isset($revision['timing_ms']) &&
                !failed_delivery($job) ? $revision : $job),
            'status' => $queued ? 'Queued' : ($failed ? 'Needs review' : $status),
            'detail' => $message ?: ($failed['detail'] ?? $job['status_error'] ?? ''),
            'link' => is_live_publication($job) ? $job['link'] : '',
            'apple' => is_live_publication($job) ? ($job['apple_news_url'] ?? '') : '',
            'refresh' => isset($sites[$destination]) && $job['state'] === 'Delivered' && !empty($job['remote_id']) && (
                ($job['remote_status'] ?? '') === 'future' ||
                (!empty($job['apple_news_enabled']) && is_live_publication($job) && empty($job['apple_news_url']))),
            'retry' => isset($sites[$destination]) && $failed && !in_array($failed['error'] ?? '', ['grit_uncertain', 'grit_uncertain_post', 'grit_uncertain_media', 'grit_conflict', 'grit_remote_changed'], true),
            'manage' => isset($sites[$destination]) && $job['state'] === 'Delivered' &&
                in_array($job['remote_status'] ?? '', ['publish', 'draft', 'pending', 'future', 'private'], true) && !empty($job['remote_id'])
                ? post_actions_url($destination, (int) $job['remote_id']) : '',
            'edit' => $failed && isset($sites[$destination]) ? revision_url($record, $destination) : '',
            'publish' => !$queued && can_change_publication_status(['record' => $record, 'destination' => $destination,
                'job' => $job, 'can_check' => isset($sites[$destination]) && $job['state'] === 'Delivered' && !empty($job['remote_id'])], $revision)
                && ($job['remote_status'] ?? '') === 'draft',
        ];
    }
    if (input('paced') !== '1') wp_send_json_success($rows);
    $run = paced_run($token);
    $next = $run ? $run['items'][$run['index']] + [
        'paused' => $run['paused'], 'retry' => $run['retry'], 'index' => $run['index'],
        'delay' => max(0, (int) ceil(($run['due'] - microtime(true)) * 1000)),
    ] : null;
    wp_send_json_success(compact('rows', 'next'));
}
