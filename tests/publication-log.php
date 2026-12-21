<?php
namespace GritDailyDashboard;

if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !current_user_can(CAPABILITY)) exit;
(static function () {
    $check = static function ($ok, $message) {
        if (!$ok) throw new \RuntimeException($message);
    };
    $before = count(publication_log_rows());
    $google = wp_generate_uuid4();
    $site = ['url' => 'https://example.org', 'label' => 'Daily', 'user' => 'test'];
    $sites = ['a' => $site];
    $id = store_google_document(['id' => $google], file_get_contents(__DIR__ . '/fixture.docx'), false);
    $check(is_int($id), 'Doc import failed');
    $manual = wp_insert_post(['post_type' => 'grit_submission', 'post_status' => 'private', 'post_title' => 'Manual']);
    $remote = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Local byline test']);
    $token = bin2hex(random_bytes(32));
    $auth = static fn() => ['hash' => hash('sha256', $token)];
    $disabled = static fn() => '0';
    $last = get_option('grit_log_last_read');
    try {
        $check(log_submissions(), 'Should default on');
        $fields = ['body' => get_post($id)->post_content, 'title' => 'Test article', 'publication_log' => '1',
            'destinations' => [site_group($site['url']) => ['account'=>'a', 'include'=>'1', 'status'=>'publish']]];
        $result = batch_queue_article(get_post($id), $fields, $sites, token: wp_generate_uuid4());
        $check(!is_wp_error($result), is_wp_error($result) ? $result->get_error_message() : 'batch');
        $job = delivery_job_for($id, 'a');
        $check($job['publication_log'], 'Batch selection lost');
        $post = \GritDailyConnector\delivery_result($remote);
        $check($post['author_name'] === wp_get_current_user()->display_name && $post['title'] === 'Local byline test', 'Connector result');
        $post['link'] = "https://example.org/$google/";
        $post['date_gmt'] = '2026-07-01 02:00:00';
        $job['state'] = 'Delivered';
        $job = record_remote_post($job, $site, $post);
        update_post_meta($id, '_grit_job_a', $job);
        $job['detail'] = 'retry';
        update_post_meta($id, '_grit_job_a', $job);
        $rows = publication_log_rows();
        $check(count($rows) === $before + 1 && end($rows) === ['Local byline test', 'Daily', $post['author_name'], '2026-06-30', $post['link'],
            "https://docs.google.com/document/d/$google/edit"], 'Confirmed row or duplicate');
        $post['link'] .= 'next/';
        $post['title'] = '=test';
        $job = record_remote_post($job, $site, $post);
        foreach (['campaign'=>['campaign'=>true], 'off'=>['publication_log'=>false], 'draft'=>['remote_status'=>'draft'],
            'pending'=>['remote_status'=>'pending'], 'future'=>['remote_status'=>'future','scheduled_at'=>time()+7200]] as $account => $overrides) {
            update_post_meta($manual, '_grit_job_' . $account, $overrides + $job);
            $check(!metadata_exists('post', $manual, '_grit_log_row_' . $account), 'Excluded ' . $account);
        }
        $check(wp_next_scheduled(LOG_CHECK, [$manual, 'future']) > time()+7000, 'Scheduled check missing');
        update_post_meta($manual, '_grit_sheet_defaults', ['status'=>'publish']);
        update_post_meta($manual, '_grit_job_review', $job);
        delete_post_meta($manual, '_grit_sheet_defaults');
        $check(count(publication_log_rows()) === $before + 1, 'Campaign review leaked');
        // A real cron callback, with the remote connector response isolated from the network.
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $site['secret'] = base64_encode($nonce . sodium_crypto_secretbox('test', $nonce, hash('sha256', wp_salt('auth'), true)));
        $accounts = static fn() => ['future' => $site];
        $http = static fn() => ['response'=>['code'=>200], 'body'=>wp_json_encode($post), 'headers'=>[]];
        add_filter('pre_option_grit_sites', $accounts);
        add_filter('pre_http_request', $http);
        try {
            update_post_meta($manual, '_grit_deliveries', ['future']);
            update_post_meta($manual, '_grit_job_future', ['remote_status'=>'future', 'scheduled_at'=>time()-5] + $job);
            do_action(LOG_CHECK, $manual, 'future');
        } finally {
            remove_filter('pre_http_request', $http);
            remove_filter('pre_option_grit_sites', $accounts);
        }
        $rows = publication_log_rows();
        $check(count($rows) === $before+2 && end($rows)[5] === 'manual' && end($rows)[0] === "'=test", 'Manual or formula guard');
        add_filter('pre_option_grit_log_sheet', $auth);
        $request = new \WP_REST_Request('POST', '/grit-publications/v1/rows');
        $check(rest_do_request($request)->get_status() >= 400, 'Unauthenticated access');
        $request->set_header('X-Grit-Log-Key', $token);
        $check(rest_do_request($request)->get_data()['rows'] === $rows, 'Feed mismatch');
        add_filter('pre_option_grit_log_submissions', $disabled);
        $check(!log_submissions() && rest_do_request($request)->get_data() === ['rows'=>null], 'Pause failed');
        echo "PASS publication log, source links, bylines, status, exclusions, feed access and pause\n";
    } finally {
        remove_filter('pre_option_grit_log_sheet', $auth);
        remove_filter('pre_option_grit_log_submissions', $disabled);
        wp_clear_scheduled_hook(LOG_CHECK, [$manual, 'future']);
        if ($last === false) delete_option('grit_log_last_read');
        else update_option('grit_log_last_read', $last, false);
        foreach ([$manual,$remote,$id] as $record) wp_delete_post($record,true);
    }
})();
