<?php
// Local WordPress fixture only. Mail transport is always intercepted.
namespace GritDailyDashboard;

if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !current_user_can(CAPABILITY)) exit;
(static function () {
    $check = static function ($result, $message) {
        if (!$result) throw new \Exception($message);
    };
    $token = wp_generate_uuid4();
    $sheet = ['id'=>'example_sheet', 'hash'=>hash('sha256', $token)];
    $auth = static fn() => $sheet;
    $user = get_current_user_id();
    $mail = [];
    $accept = false;
    $intercept = static function ($pre, $args) use (&$mail, &$accept) {
        $mail[] = $args;
        return $accept;
    };
    $record = wp_insert_post(['post_type'=>'grit_submission','post_status'=>'private','post_title'=>'Email test']);
    $name = SHEET_MAIL_PREFIX . $token;
    $old = get_user_meta($user, '_grit_recent_recipients', true);
    $confirmed = get_option('grit_log_confirmed');
    $last = get_option('grit_log_last_read');
    $read = static function ($receipt = null) use ($token) {
        $req = new \WP_REST_Request('POST', '/grit-publications/v1/rows');
        $req->set_header('X-Grit-Log-Key', $token);
        if ($receipt) $req->set_header('X-Grit-Receipt', $receipt);
        return rest_do_request($req);
    };
    add_filter('pre_option_grit_log_sheet', $auth);
    add_filter('pre_wp_mail', $intercept, 10, 2);
    try {
        $check(submitted_sheet_email('submit') === [], 'Email should default off');
        $read($read()->get_data()['receipt']);
        $_POST = ['notify_sheet'=>'1', 'sheet_recipient'=>'editor@example.org', 'sheet_subject'=>'Updates', 'sheet_message'=>'Good news!'];
        $email = submitted_sheet_email('submit');
        $accounts = ['a','b','off','campaign'];
        update_post_meta($record, '_grit_deliveries', $accounts);
        $items = [];
        foreach ($accounts as $destination) {
            $items[] = compact('record','destination');
            update_post_meta($record, '_grit_job_' . $destination, paced_job(['publication_log'=>$destination !== 'off',
                'campaign'=>$destination === 'campaign'], $token));
        }
        queue_sheet_email($email, $token, $items);
        $check(count(get_option($name)['keys']) === 2, 'Exclusions or grouping failed');
        $row = ['Story', 'Outlet', 'Author', '2026-06-30', 'https://example.org/first', 'manual'];
        update_post_meta($record, '_grit_log_row_a', $row);
        $partial = $read()->get_data()['receipt'];
        $read($partial);
        do_action(SHEET_MAIL_HOOK);
        $check(!$mail, 'Partial update triggered email');
        $row[4] .= '/second';
        update_post_meta($record, '_grit_log_row_b', $row);
        $check($read($partial)->get_status() === 409, 'Stale confirmation accepted');
        $data = $read()->get_data();
        do_action(SHEET_MAIL_HOOK);
        $check(!$mail, 'Read without confirmation triggered email');
        $read($data['receipt']);
        do_action(SHEET_MAIL_HOOK);
        do_action(SHEET_MAIL_HOOK);
        $check(count($mail) === 1 && get_option($name)['state'] === 'failed', 'Failed email handling');
        $check($mail[0]['to'] === 'editor@example.org' && $mail[0]['subject'] === 'Updates' &&
            $mail[0]['message'] === "Good news!\n\nhttps://docs.google.com/spreadsheets/d/example_sheet/edit", 'Unexpected email');
        $accept = true;
        $notice = get_option($name);
        $notice['state'] = 'waiting';
        update_option($name, $notice, false);
        do_action(SHEET_MAIL_HOOK);
        $read($data['receipt']);
        do_action(SHEET_MAIL_HOOK);
        $check(count($mail) === 2 && !get_option($name), 'Duplicate after retry');
        ob_start();
        sheet_email_fields();
        file_put_contents(__DIR__.'/email.html', ob_get_clean());
        echo "PASS optional set email, exclusions, sync confirmation, custom content, failure and duplicate prevention\n";
    } finally {
        remove_filter('pre_wp_mail', $intercept, 10);
        remove_filter('pre_option_grit_log_sheet', $auth);
        wp_clear_scheduled_hook(SHEET_MAIL_HOOK);
        foreach (['grit_log_confirmed'=>$confirmed,'grit_log_last_read'=>$last] as $k=>$v) {
            if ($v === false) delete_option($k);
            else update_option($k,$v,false);
        }
        delete_transient('grit_email_sent_' . $user);
        if ($old) update_user_meta($user, '_grit_recent_recipients', $old);
        else delete_user_meta($user, '_grit_recent_recipients');
        delete_option($name);
        wp_delete_post($record,true);
    }
})();
