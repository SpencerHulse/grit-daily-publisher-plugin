<?php
// Disposable WordPress, both packaged plugins loaded as an administrator.
if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !current_user_can('manage_options')) exit;
add_filter('pre_option_timezone_string', static fn() => 'America/New_York');
function verify($test, $message) { if (!$test) throw new RuntimeException($message); }
foreach ([['future','near','draft',2], ['future','early','draft',2], ['publish','create','publish',2], ['future','create','future',2], ['future','always','draft',2],
    ['draft','create','draft',1], ['publish','never','publish',1], ['future','never','future',1], ['pending','create','draft',1]] as [$status,$policy,$expected,$expected_writes]) {
    $writes = 0;
    $id = 0;
    $key = wp_generate_uuid4();
    $title = 'Status E2E ' . $key;
    $hook = static function($prepared, $request) use ($policy, &$writes) {
        ++$writes;
        if ($policy === 'near') $prepared->post_date_gmt = gmdate('Y-m-d H:i:s', time()+15);

        if ($policy === 'always' || ($policy === 'create' && empty($request['id']))) {
            $prepared->post_status = 'draft';
        }
        return $prepared;
    };
    $force = static function ($data) use ($policy, $title) {
        if ($policy === 'early' && $data['post_type'] === 'post' && $data['post_title'] === $title) $data['post_status'] = 'publish';
        return $data;
    };
    add_filter('wp_insert_post_data', $force, 99);
    $went_live = false;
    $watch = static function ($new, $old, $post) use (&$went_live, $title) {
        if ($post->post_type === 'post' && $post->post_title === $title && $new === 'publish') $went_live = true;
    };
    add_action('transition_post_status', $watch, 10, 3);
    add_filter('rest_pre_insert_post', $hook, 20, 2);
    $request = new WP_REST_Request('POST', '/grit-daily/v1/deliver/' . $key);
    $request->set_header('Content-Type','application/json');
    $date = gmdate('Y-m-d\TH:i:s', time() + 3600);
    $payload_post = ['title'=>$title,'content'=>'Status regression body', 'status'=>$status];
    if ($status === 'publish') $payload_post['date_gmt']='2020-07-01T12:00:00';
    if ($status === 'future') $payload_post['date_gmt'] = $date;
    $request->set_body(wp_json_encode(['post'=>$payload_post]));
    try {
        $response = rest_do_request($request);
        $result = $response->get_data();
        $id = (int) ($result['id'] ?? 0);
        verify($id && $result['status'] === $expected && get_post_status($id) === $expected, wp_json_encode($result));
        if ($status === 'publish') verify(get_post($id)->post_date_gmt==='2020-07-01 12:00:00','Lost backdate');
        if ($status === 'future') verify(!$went_live, 'Post went live during scheduling');
        verify($writes === $expected_writes, 'Unexpected number of REST writes');
        if ($expected === 'future') {
            verify(str_replace(' ', 'T', $result['date_gmt']) === $date, 'Scheduled UTC date changed');
            verify(wp_next_scheduled('publish_future_post', [$id]) === strtotime($date . ' UTC'), 'No matching core publish event');
        }
        $again = rest_do_request($request)->get_data();
        verify($again === $result && $writes === $expected_writes, 'Retry wrote the post again');
        $job = GritDailyDashboard\record_remote_post(['post'=>$payload_post], ['url'=>'https://example.test'], $result);
        verify(isset($job['status_error']) === ($status !== $expected), 'Dashboard status mismatch');
        if ($status === 'future' && $expected === 'draft') verify(str_contains($job['status_error'], 'Scheduled'), 'Missing friendly status');
        verify(get_post($id)->post_content === 'Status regression body', 'Status retry changed the article body');
        if ($status === 'draft') {
            $edit_key = wp_generate_uuid4();
            $edit = new WP_REST_Request('POST', '/grit-daily/v1/post/'.$id.'/'.$edit_key);
            $edit->set_header('Content-Type', 'application/json');
            $edit->set_body(wp_json_encode(['version'=>$result['version'], 'post'=>['status'=>'future','date_gmt'=>$date]]));
            $edited = rest_do_request($edit)->get_data();
            delete_option('grit_delivery_' . hash('sha256', $edit_key));
            verify(($edited['status'] ?? '') === 'future' && !$went_live, 'Draft edit went live or failed');
            verify(wp_next_scheduled('publish_future_post', [$id]) === strtotime($date . ' UTC'), 'Draft schedule event missing');
        }
        echo "$status / $policy -> $expected ($writes writes)\n";
    } finally {
        remove_filter('wp_insert_post_data', $force, 99);
        remove_action('transition_post_status', $watch, 10);
        remove_filter('rest_pre_insert_post',$hook,20);
        if ($id) wp_delete_post($id,true);
        delete_option('grit_delivery_' . hash('sha256', $key));
    }
}

foreach ([3600, -3600] as $offset) {
    $job = ['state'=>'Delivered','post'=>['status'=>'future','date_gmt'=>gmdate('Y-m-d\TH:i:s', time()+$offset)]];
    $job = GritDailyDashboard\record_remote_post($job, [], ['id'=>123,'status'=>'publish','link'=>'https://example.test/article']);
    verify(isset($job['status_error']) === ($offset > 0), 'Incorrect early warning');
    verify(GritDailyDashboard\submission_confirmed($job) === ($offset < 0), 'Regular submission confirmation');
    verify(GritDailyDashboard\campaign_result($job)['confirmed'] === ($offset < 0), 'Campaign confirmation');
}
echo "PASS early vs due publication\n";
