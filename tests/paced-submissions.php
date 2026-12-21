<?php
// Run on a local WordPress fixture with the dashboard active and an administrator selected.
namespace GritDailyDashboard;
if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !current_user_can('manage_options')) exit;
(static function () {
    $check = static function ($ok, $message) {
        if (!$ok) throw new \RuntimeException($message);
    };
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $secret = base64_encode($nonce . sodium_crypto_secretbox('test', $nonce, hash('sha256', wp_salt('auth'), true)));
    $sites = $items = $requests = [];
    $token = wp_generate_uuid4();
    $record = wp_insert_post(['post_type' => 'grit_submission', 'post_status' => 'private', 'post_title' => 'Pacing test']);
    foreach (['first'=>'publish', 'fail'=>'publish', 'draft'=>'draft', 'pending'=>'pending', 'scheduled'=>'future'] as $destination => $status) {
        $sites[$destination] = ['url'=>"https://$destination.example.test", 'label'=>$destination, 'user'=>'test', 'secret'=>$secret];
        $items[] = compact('record', 'destination');
        $post = ['title'=>'Test', 'content'=>'Test body', 'status'=>$status];
        if ($status === 'future') $post['date_gmt'] = '2099-08-01T12:00:00';
        $job = paced_job(['key'=>wp_generate_uuid4(), 'label'=>$destination, 'post'=>$post], $token);
        update_post_meta($record, '_grit_job_' . $destination, $job);
    }
    update_post_meta($record, '_grit_deliveries', array_keys($sites));
    $accounts = static fn() => $sites;
    $transport = static function ($pre, $args, $url) use (&$requests, $check) {
        $host = explode('.', wp_parse_url($url, PHP_URL_HOST))[0];
        parse_str(wp_parse_url($url, PHP_URL_QUERY), $query);
        $check(!empty($query['campaign']), 'Connector recovery disabled');
        $route = $query['rest_route'];
        $requests[$host][] = $route;
        if ($host === 'fail') return new \WP_Error('test', 'Timeout');
        $post = json_decode($args['body'], true)['post'];
        $status = $post['status'];
        if ($host === 'first' && count($requests[$host]) === 1) $status = 'draft';
        $data = ['id'=>41, 'version'=>str_repeat('a', 64), 'status'=>$status, 'link'=>'https://example.test/test'];
        return ['response'=>['code'=>200], 'body'=>wp_json_encode($data)];
    };
    add_filter('pre_option_grit_sites', $accounts);
    add_filter('pre_http_request', $transport, 10, 3);
    $due = static function () use ($token) {
        $run = paced_run($token);
        $run['due'] = 0;
        update_option('grit_paced_' . $token, $run, false);
    };
    try {
        start_submission($items, $token);
        $check(wp_next_scheduled(PACED_HOOK, [$token]), 'Missing cron fallback');
        paced_step($token);
        $check(paced_run($token)['due'] > microtime(true) + 2.5, 'Missing retry delay');
        paced_step($token);
        $check(count($requests['first']) === 1, 'Ignored retry delay');
        $due();
        do_action(PACED_HOOK, $token);
        $check(str_contains($requests['first'][1], '/post/41/'), 'Draft correction created another post');
        $check(paced_run($token)['due'] > microtime(true) + 1, 'Missing pause before next outlet');
        $due();
        paced_step($token, 'step', $items[0]);
        $check(!isset($requests['fail']), 'Stale request advanced another outlet');
        paced_step($token);
        $due();
        paced_step($token);
        paced_step($token);
        $check(paced_run($token)['paused'] && count(array_unique($requests['fail'])) === 1 &&
            count($requests['fail']) === 2 && !isset($requests['draft']), 'Retry, pause or key reuse failed');
        paced_step($token, 'skip', $items[1]);
        foreach (['draft','pending','scheduled'] as $name) {
            $due();
            paced_step($token);
            $check(count($requests[$name]) === 1, 'Changed an intentional status');
        }
        $check(!paced_run($token) && submission_items($token) === $items, 'Completion or results lost');
        $check(failed_delivery(delivery_job_for($record, 'fail')), 'Skipped failure lost');
        echo "PASS regular pacing, same-post repair, retry, pause, move on, cron, draft, pending and schedule\n";
    } finally {
        remove_filter('pre_option_grit_sites', $accounts);
        remove_filter('pre_http_request', $transport, 10);
        wp_clear_scheduled_hook(PACED_HOOK, [$token]);
        delete_option('grit_paced_' . $token);
        delete_user_meta(get_current_user_id(), '_grit_submission_run', $token);
        delete_transient('grit_auto_send_' . get_current_user_id() . '_' . $token);
        wp_delete_post($record, true);
    }
})();
