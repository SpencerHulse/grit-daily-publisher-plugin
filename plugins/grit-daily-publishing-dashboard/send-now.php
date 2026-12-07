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

function send_now_button(int $record, string $destination): void {
    printf('<form method="post" action="%s"><input type="hidden" name="action" value="grit_send_now"><input type="hidden" name="_wpnonce" value="%s"><input type="hidden" name="record" value="%d"><input type="hidden" name="destination" value="%s"><button type="submit" class="button">Send now</button></form>',
        esc_url(admin_url('admin-post.php')), esc_attr(wp_create_nonce('grit_send_' . $record . '_' . $destination)),
        $record, esc_attr($destination));
}

function send_now(): void {
    $record = absint(input('record'));
    $destination = sanitize_key(input('destination'));
    authorize('grit_send_' . $record . '_' . $destination);
    $job = delivery_job_for($record, $destination);
    if (!$job || !isset(sites()[$destination])) {
        finish('submit#grit-history', 'That delivery is no longer available.');
    }
    $revision = get_post_meta($record, '_grit_revision_' . $destination, true);
    $editing = $job['state'] === 'Delivered' && is_array($revision) && ($revision['state'] ?? '') === 'Queued';
    if (!$editing && $job['state'] !== 'Queued') {
        finish('submit#grit-history', 'That delivery is no longer queued.');
    }
    $finished = $editing ? dispatch_revision($record, $destination) : dispatch($record, $destination);
    if (!$finished) {
        finish('submit#grit-history', 'The delivery could not start now. If it is already sending, refresh to check the result.');
    }
    $key = ($editing ? '_grit_revision_' : '_grit_job_') . $destination;
    $result = get_post_meta($record, $key, true);
    if (is_array($result) && in_array($result['state'], ['Delivered', 'Needs review'], true)) {
        finish('submit#grit-history', ($result['state'] === 'Delivered' ? 'Sent. ' : 'Needs review. ') . $result['detail']);
    }
    finish('submit#grit-history', 'Check Recent submissions for the latest delivery status.');
}
