<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const SHEET_MAIL_HOOK = 'grit_send_sheet_notices';
const SHEET_MAIL_PREFIX = 'grit_sheet_notice_';

function sheet_email_fields(): void {
    $sheet = get_option('grit_log_sheet', []);
    if (!log_submissions() || !$sheet || !get_option('grit_log_confirmed')) {
        printf('<p class="description">To email a spreadsheet update, <a href="%s" target="_blank" rel="noopener">connect Google Sheets and run the latest setup script</a>.</p>',
            esc_url(admin_url('admin.php?page=' . PAGE . '&tab=settings&section=spreadsheet')));
        return;
    }
    $addresses = array_merge([wp_get_current_user()->user_email], (array) get_user_meta(get_current_user_id(), '_grit_recent_recipients', true));
    echo '<div class="grit-sheet-email"><label class="grit-check"><input type="checkbox" name="notify_sheet" value="1"> Email once when the spreadsheet is updated</label>
        <fieldset disabled hidden><p>Wait for all logged placements in this submission to go live and sync. The email includes the spreadsheet link. Choose someone who already has access.</p>
        <p class="grit-field"><label><span>Recipient</span><input type="email" name="sheet_recipient" list="grit-recipients" required placeholder="Choose or enter an email address"></label></p>
        <datalist id="grit-recipients">';
    foreach (array_unique($addresses) as $address) {
        if (is_email($address)) printf('<option value="%s"></option>', esc_attr($address));
    }
    echo '</datalist>';
    field('Subject', 'sheet_subject', required: true, value: 'Publication spreadsheet updated');
    echo '<p class="grit-field"><label><span>Message</span><textarea rows="3" name="sheet_message" required>The publication spreadsheet has been updated.</textarea></label></p>
        </fieldset></div>';
}

function submitted_sheet_email(string $tab): array {
    if (input('notify_sheet') !== '1') return [];
    $sheet = get_option('grit_log_sheet', []);
    if (!log_submissions() || !$sheet || !get_option('grit_log_confirmed')) {
        finish($tab, 'Connect Google Sheets and run the latest setup script before requesting email.');
    }
    $recipient = trim(input('sheet_recipient'));
    $subject = sanitize_text_field(input('sheet_subject'));
    $message = sanitize_textarea_field(input('sheet_message'));
    if (!is_email($recipient) || !$subject || !$message) finish($tab, 'Enter one valid email address, subject and message.');
    return compact('recipient', 'subject', 'message') + ['sheet' => $sheet['id'], 'owner' => get_current_user_id()];
}

function queue_sheet_email(array $email, string $token, array $items): string {
    if (!$email) return '';
    $keys = [];
    $first = '';
    foreach ($items as $item) {
        $id = $item['record'];
        $account = $item['destination'];
        $job = single_value($id, '_grit_card_' . $account) ?? single_value($id, '_grit_job_' . $account);
        if (!empty($job['publication_log']) && empty($job['campaign']) && ($job['progress_token'] ?? '') === $token &&
            single_value($id, '_grit_sheet_defaults') === null) {
            $first = $first ?: get_the_title($id);
            $keys[] = $id . ':' . $account;
        }
    }
    if (!$keys) return ' No email queued. No submitted publications were selected for the spreadsheet.';
    if (!add_option(SHEET_MAIL_PREFIX . $token, $email + ['keys' => $keys, 'state' => 'waiting', 'first' => $first], '', false)) {
        return ' Could not queue the notification email.';
    }
    $recent = (array) get_user_meta($email['owner'], '_grit_recent_recipients', true);
    update_user_meta($email['owner'], '_grit_recent_recipients', array_slice(array_unique(array_filter(array_merge([$email['recipient']], $recent))), 0, 10));
    return ' One email queued for spreadsheet confirmation.';
}

function pending_sheet_emails(): array {
    global $wpdb;
    return $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like(SHEET_MAIL_PREFIX) . '%'));
}

function sheet_receipt(array $rows, array $sheet): string {
    return hash_hmac('sha256', wp_json_encode($rows), wp_salt('auth') . $sheet['hash']);
}

function schedule_sheet_emails(): void {
    if (!wp_next_scheduled(SHEET_MAIL_HOOK)) wp_schedule_single_event(time(), SHEET_MAIL_HOOK);
}

// A worker and a cancellation may race. Only the exact previous state may be changed.
function change_sheet_notice(string $name, array $previous, string $state): bool {
    global $wpdb;
    $where = ['option_name' => $name, 'option_value' => maybe_serialize($previous)];
    $previous['state'] = $state;
    $changed = $state === 'remove' ? $wpdb->delete($wpdb->options, $where) :
        $wpdb->update($wpdb->options, ['option_value' => maybe_serialize($previous)], $where);
    wp_cache_delete($name, 'options');
    return $changed === 1;
}

// Claim a notice before invoking wp_mail. Never resend an uncertain handoff automatically.
add_action(SHEET_MAIL_HOOK, static function () {
    $sheet = get_option('grit_log_sheet', []);
    $confirmed = get_option('grit_log_confirmed');
    if (!$sheet || !$confirmed || !log_submissions()) return;
    $keys = [];
    $rows = publication_log_rows($keys);
    if (!hash_equals($confirmed, sheet_receipt($rows, $sheet))) return;
    foreach (pending_sheet_emails() as $name) {
        $email = get_option($name);
        if (!$email || $email['state'] !== 'waiting' || $email['sheet'] !== $sheet['id'] || array_diff($email['keys'], $keys)) continue;
        if (!user_can($email['owner'], CAPABILITY)) continue;
        if (!change_sheet_notice($name, $email, 'sending')) continue;
        $email['state'] = 'sending';
        $link = 'https://docs.google.com/spreadsheets/d/' . $sheet['id'] . '/edit';
        if (wp_mail($email['recipient'], $email['subject'], $email['message'] . "\n\n" . $link)) {
            change_sheet_notice($name, $email, 'remove');
            set_transient('grit_email_sent_' . $email['owner'], $email['recipient'], DAY_IN_SECONDS);
        } else {
            change_sheet_notice($name, $email, 'failed');
        }
    }
});

function sheet_email_status(): void {
    $user = get_current_user_id();
    $sent = get_transient('grit_email_sent_' . $user);
    if ($sent) printf('<p>Last notification accepted by WordPress mail for %s.</p>', esc_html($sent));
    foreach (pending_sheet_emails() as $name) {
        $email = get_option($name);
        if (!is_array($email) || $email['owner'] !== $user) continue;
        $status = ['waiting' => 'Waiting for all logged placements to sync', 'sending' => 'Mail handoff in progress or unconfirmed',
            'failed' => 'Mail failed. Check WordPress mail settings.'][$email['state']];
        if ($email['sheet'] !== (get_option('grit_log_sheet')['id'] ?? '')) $status = 'Original spreadsheet disconnected';
        form('grit_sheet_email_action');
        printf('<input type="hidden" name="token" value="%s"><p><strong>%s</strong> · %s · %s (%d)</p>',
            esc_attr(substr($name, strlen(SHEET_MAIL_PREFIX))), esc_html($email['first'] ?: $email['subject']), esc_html($email['recipient']), esc_html($status), count($email['keys']));
        if ($email['state'] === 'failed') echo '<button class="button" name="retry" value="1">Retry email</button> ';
        echo '<button class="button">' . ($email['state'] === 'sending' ? 'Dismiss' : 'Cancel email') . '</button></form>';
    }
}

add_action('admin_post_grit_sheet_email_action', static function () {
    authorize('grit_sheet_email_action');
    $token = input('token');
    $name = SHEET_MAIL_PREFIX . $token;
    $email = wp_is_uuid($token, 4) ? get_option($name) : false;
    if (!$email || $email['owner'] !== get_current_user_id()) finish('submit', 'Email is no longer pending.');
    if (input('retry') && $email['state'] === 'failed') {
        if (!change_sheet_notice($name, $email, 'waiting')) finish('submit', 'Notification changed. Check its status.');
        schedule_sheet_emails();
        finish('submit', 'Email retry queued.');
    }
    if (!change_sheet_notice($name, $email, 'remove')) finish('submit', 'Notification changed. Check its status.');
    finish('submit', 'Notification removed.');
});
