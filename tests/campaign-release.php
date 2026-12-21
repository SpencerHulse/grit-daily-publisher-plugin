<?php
// Local WordPress only. Run as an administrator with both plugins active.
namespace GritDailyDashboard;

if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !current_user_can('manage_options')) exit;
(static function () {
    $assert = static function ($ok, $message) {
        if (!$ok) throw new \RuntimeException($message);
    };
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $secret = base64_encode($nonce . sodium_crypto_secretbox('fixture', $nonce, hash('sha256', wp_salt('auth'), true)));
    $sites = ['fixture' => ['url' => 'https://test-outlet.example.test', 'label' => 'Test', 'user' => 'fixture', 'secret' => $secret]];
    $accounts = static fn() => $sites;
    $writes = 0;
    $requests = 0;
    $post = 0;
    $force_draft = static function ($prepared) use (&$writes) {
        if (++$writes <= 2) $prepared->post_status = 'draft';
        return $prepared;
    };
    $transport = static function ($pre, $args, $url) use (&$requests, &$post, $assert) {
        $assert(wp_parse_url($url, PHP_URL_HOST) === 'test-outlet.example.test', 'Unexpected outbound request');
        parse_str(wp_parse_url($url, PHP_URL_QUERY), $params);
        $request = new \WP_REST_Request($args['method'], $params['rest_route']);
        $request->set_query_params($params);
        if ($args['method'] === 'POST') {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body($args['body']);
        }
        $response = rest_do_request($request);
        $data = $response->get_data();
        if ($args['method'] === 'POST') {
            $assert(!empty($data['id']), wp_json_encode($data));
            if (++$requests === 1) {
                $post = $data['id'];
                return new \WP_Error('timeout', 'Simulate lost confirmation after WordPress saved the post');
            }
            $assert($post === $data['id'], 'Duplicate remote post');
        }
        return ['response' => ['code' => $response->get_status()], 'body' => wp_json_encode($data)];
    };
    add_filter('pre_option_grit_sites', $accounts);
    add_filter('pre_http_request', $transport, 10, 3);
    add_filter('rest_pre_insert_post', $force_draft);
    $key = wp_generate_uuid4();
    $id = wp_insert_post(['post_type' => 'grit_submission', 'post_status' => 'private', 'post_title' => 'Campaign test']);
    try {
        $job = ['state' => 'Waiting', 'key' => $key, 'campaign' => true, 'label' => 'Test',
            'post' => ['title' => "Test $key", 'content' => 'Campaign fixture', 'status' => 'publish', 'date_gmt' => '2020-07-01T12:00:00']];
        update_post_meta($id, '_grit_deliveries', ['fixture']);
        update_post_meta($id, '_grit_job_fixture', $job);
        dispatch($id, 'fixture');
        $assert(!$requests && !queued_delivery_type($id, 'fixture'), 'Waiting job released outside Campaigns');
        $attempt = static fn() => run_locked_delivery($id, 'fixture', static fn() => dispatch_queued_post($id, 'fixture', true));
        $attempt();
        $assert(campaign_result(delivery_job_for($id, 'fixture'))['retry'], 'Failure missing retry');
        $assert(in_array($id, array_column(older_campaign_problems([], $sites, false), 'record')), 'Missing from Failed');
        $attempt();
        $attempt();
        $assert($requests === 2 && $writes === 3, 'Unexpected writes or duplicate submission');
        $assert(get_post_status($post) === 'publish' && get_post($post)->post_date_gmt === '2020-07-01 12:00:00', 'Draft correction lost backdate');
        $assert(campaign_result(delivery_job_for($id, 'fixture'))['confirmed'], 'No confirmation');
        $assert(!get_post_meta($id, '_grit_campaign_problem'), 'Resolved item still indexed');
        // A persistent draft gets a status-only correction on that same ID.
        wp_update_post(['ID' => $post, 'post_status' => 'draft']);
        $draft = record_remote_post(delivery_job_for($id, 'fixture'), $sites['fixture'], \GritDailyConnector\delivery_result($post));
        update_post_meta($id, '_grit_job_fixture', wp_slash($draft));
        $assert(!campaign_result($draft)['retry'] && campaign_result($draft)['repair'], 'Draft eligible for recreation');
        $message = campaign_retry_status($id, 'fixture', $draft);
        $assert(!$message && get_post_status($post) === 'publish', 'Status repair failed ' . $message);
        $assert(get_post($post)->post_date_gmt === '2020-07-01 12:00:00', 'Status retry lost date');
        echo "PASS campaign holds, lost confirmation, draft recovery, Failed index, idempotent retry\n";
    } finally {
        remove_filter('rest_pre_insert_post', $force_draft);
        remove_filter('pre_http_request', $transport, 10);
        remove_filter('pre_option_grit_sites', $accounts);
        if ($post) wp_delete_post($post, true);
        wp_delete_post($id, true);
        delete_option('grit_delivery_' . hash('sha256', $key));
    }
})();
