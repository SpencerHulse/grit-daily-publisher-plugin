<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const PACED_HOOK = 'grit_paced_delivery';

function paced_job(array $job, string $token): array {
    $job['state'] = 'Waiting';
    $job['progress_token'] = $token;
    $job['detail'] = 'Waiting in Submission progress.';
    return $job;
}

function paced_run(string $token): ?array {
    if (!wp_is_uuid($token, 4)) return null;
    $run = get_option('grit_paced_' . $token);
    return is_array($run) ? $run : null;
}

function submission_items(string $token) {
    if (!wp_is_uuid($token, 4)) return false;
    $run = paced_run($token);
    if ($run) return $run['owner'] === get_current_user_id() ? $run['items'] : false;
    return get_transient('grit_auto_send_' . get_current_user_id() . '_' . $token);
}

function schedule_paced_tick(string $token, int $delay): void {
    if (!wp_next_scheduled(PACED_HOOK, [$token])) {
        wp_schedule_single_event(time() + $delay, PACED_HOOK, [$token]);
    }
}

function start_submission(array $items, string $token): string {
    if (!$items) return 'submit';
    $run = ['owner' => get_current_user_id(), 'items' => $items, 'index' => 0,
        'retry' => false, 'paused' => false, 'due' => 0];
    if (!add_option('grit_paced_' . $token, $run, '', false)) {
        finish('submit', 'Could not start delivery. Check Recent Publications before resubmitting.');
    }
    add_user_meta($run['owner'], '_grit_submission_run', $token);
    schedule_paced_tick($token, 15);
    return 'submit&send_submission=' . $token;
}

function submission_run_links(): void {
    foreach (get_user_meta(get_current_user_id(), '_grit_submission_run') as $token) {
        if ($token === ($_GET['send_submission'] ?? '')) continue;
        $run = paced_run($token);
        if (!$run || $run['owner'] !== get_current_user_id()) continue;
        $item = $run['items'][$run['index']];
        printf('<p><a class="button" href="%s">%s · %d of %d · %s</a></p>',
            esc_url(add_query_arg(['page' => PAGE, 'tab' => 'submit', 'send_submission' => $token], admin_url('admin.php'))),
            $run['paused'] ? 'Review paused submission' : 'View submission progress', $run['index'] + 1,
            count($run['items']), esc_html(get_the_title($item['record'])));
    }
}

function submission_confirmed(array $job): bool {
    $wanted = $job['post']['status'] ?? '';
    $actual = $job['remote_status'] ?? '';
    return empty($job['status_error']) && $job['state'] === 'Delivered' && !empty($job['remote_id']) &&
        in_array($wanted, ['publish', 'future', 'draft', 'pending'], true) &&
        ($wanted === $actual || ($wanted === 'future' && $actual === 'publish' && schedule_due($job)));
}

add_action(PACED_HOOK, __NAMESPACE__ . '\paced_step');

// The browser and WP-Cron drive the same cursor. Only one may advance it, and
// a retried request cannot act on a different outlet than the one displayed.
function paced_step(string $token, string $action = 'step', ?array $expected = null): void {
    global $wpdb;
    if (!wp_is_uuid($token, 4)) return;
    $lock = 'grit-run-' . $token;
    if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) return;
    try {
        $key = 'grit_paced_' . $token;
        wp_cache_delete($key, 'options');
        $run = paced_run($token);
        if (!$run) return;
        $item = $run['items'][$run['index']];
        if ($expected !== null && ($item !== $expected || $run['owner'] !== get_current_user_id())) return;
        if ($run['paused'] !== in_array($action, ['again', 'skip'], true)) return;
        if ($run['due'] > microtime(true)) {
            schedule_paced_tick($token, 3);
            return;
        }
        $record = $item['record'];
        $destination = $item['destination'];
        $advance = $action === 'skip';
        $retry = false;
        if ($advance) {
            $job = delivery_job_for($record, $destination);
            if (($job['state'] ?? '') === 'Waiting' && ($job['progress_token'] ?? '') === $token) {
                $failed = $job;
                $failed['state'] = 'Failed';
                $failed['detail'] = 'Skipped after the outlet was unavailable.';
                update_post_meta($record, '_grit_job_' . $destination, wp_slash($failed), $job);
            }
        } else {
            $sent = run_locked_delivery($record, $destination, static function ($id, $account) use ($token, $run, $action) {
                $job = delivery_job_for($id, $account);
                if (($job['progress_token'] ?? '') !== $token || !isset(sites()[$account])) return;
                $revision = (array) get_post_meta($id, '_grit_revision_' . $account, true);
                $state = campaign_result($job, $revision);
                if ($job['state'] === 'Waiting' || ($state['retry'] && ($run['retry'] || $action === 'again'))) {
                    dispatch_queued_post($id, $account, true);
                } elseif ($state['repair'] && ($run['retry'] || $action === 'again')) {
                    campaign_retry_status($id, $account, $job);
                }
            });
            $job = delivery_job_for($record, $destination);
            if ($job && ($job['progress_token'] ?? '') === $token) {
                $advance = $sent && submission_confirmed($job);
                $state = campaign_result($job, (array) get_post_meta($record, '_grit_revision_' . $destination, true));
                $retry = !$run['retry'] && $action === 'step' &&
                    ($state['retry'] || $state['repair'] || $job['state'] === 'Waiting');
            }
        }
        if ($advance) ++$run['index'];
        if (!isset($run['items'][$run['index']])) {
            set_transient('grit_auto_send_' . $run['owner'] . '_' . $token, $run['items'], HOUR_IN_SECONDS);
            delete_option($key);
            delete_user_meta($run['owner'], '_grit_submission_run', $token);
            wp_clear_scheduled_hook(PACED_HOOK, [$token]);
            return;
        }
        $run['retry'] = $retry;
        $run['paused'] = !$advance && !$retry;
        $run['due'] = $run['paused'] ? 0 : microtime(true) + ($retry ? 3 : 1.5);
        update_option($key, $run, false);
        if (!$run['paused']) schedule_paced_tick($token, 4);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}
