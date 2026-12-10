<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('admin_post_grit_send_now', __NAMESPACE__ . '\send_now');

function run_locked_delivery(int $record, string $destination, callable $send): bool {
    global $wpdb;
    $lock = 'grit-send-' . substr(hash('sha256', DB_NAME . ':' . $wpdb->posts . ':' . $record . ':' . $destination), 0, 48);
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
    $return_to = input('return_to') === 'publications' ? publication_return() : 'submit#grit-history';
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
        return ['state' => 'waiting', 'message' => 'The delivery could not start now. If it is already sending, refresh to check the result.'];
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

function auto_send_tab(string $tab, array $deliveries): string {
    if (!$deliveries) {
        return $tab;
    }
    $token = wp_generate_uuid4();
    set_transient('grit_auto_send_' . get_current_user_id() . '_' . $token, $deliveries, 10 * MINUTE_IN_SECONDS);
    return $tab . '&send_submission=' . $token;
}

function auto_send_panel(): void {
    $token = $_GET['send_submission'] ?? '';
    if (!is_string($token) || !wp_is_uuid($token, 4)) {
        return;
    }
    $deliveries = get_transient('grit_auto_send_' . get_current_user_id() . '_' . $token);
    if (!$deliveries) {
        return;
    }
    printf('<section class="grit-panel" data-grit-auto-send="%s" data-nonce="%s"><h2>Delivery progress</h2><p role="status">Deliveries scheduled.</p><a href="#grit-history">View submission links and status</a></section>',
        esc_attr(wp_json_encode($deliveries)), esc_attr(wp_create_nonce('grit_send_all')));
}

add_action('wp_ajax_grit_submission_history', __NAMESPACE__ . '\submission_history_ajax');

function submission_history_ajax(): void {
    authorize_bulk_send();
    ob_start();
    submission_history();
    wp_send_json_success(['html' => ob_get_clean()]);
}
