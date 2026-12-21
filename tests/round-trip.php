<?php
// Disposable local WP fixture only. Both packaged plugins loaded, administrator selected.
namespace GritDailyDashboard;

if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !current_user_can(CAPABILITY) || !defined('GRIT_TEST_DOCX')) exit;
(static function () {
    $check = static function ($ok, $msg) { if (!$ok) throw new \RuntimeException($msg); };
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $secret = base64_encode($nonce . sodium_crypto_secretbox('fixture', $nonce, hash('sha256', wp_salt('auth'), true)));
    $url = 'https://roundtrip.example.test';
    $group = site_group($url);
    $site = ['label'=>'Test Outlet','user'=>'fixture','url'=>$url,'secret'=>$secret];
    $accounts = static fn() => ['fixture'=>$site];
    $images = [];
    $capture = static function ($id) use (&$images) { $images[] = $id; };
    $loop = static function ($pre,$args,$url) {
        if (wp_parse_url($url,PHP_URL_HOST) !== 'roundtrip.example.test') return new \WP_Error('offline','Offline fixture');
        parse_str(wp_parse_url($url,PHP_URL_QUERY),$query);
        $request = new \WP_REST_Request($args['method'],$query['rest_route']);
        unset($query['rest_route']);
        $request->set_query_params($query);
        $request->set_header('Content-Type','application/json');
        if ($args['body']) $request->set_body($args['body']);
        $response = rest_do_request($request);
        return ['response'=>['code'=>$response->get_status()],'headers'=>[], 'body'=>wp_json_encode($response->get_data())];
    };
    add_filter('pre_http_request',$loop,10,3);
    add_filter('pre_option_grit_sites',$accounts);
    add_action('add_attachment',$capture);
    $token = wp_generate_uuid4();
    $id = $remote = $author = 0;
    try {
        $author = wp_insert_user(['user_login'=>'fixture-'.substr($token,0,8),'user_pass'=>wp_generate_password(36),'role'=>'author']);
        $check(is_int($author),'Author fixture failed');
        $id = store_google_document(['id'=>$token], file_get_contents(GRIT_TEST_DOCX), false);
        $check(is_int($id),'Import failed');
        $fields = ['title'=>'Round trip', 'body'=>get_post($id)->post_content,'closing'=>'Subscribe now','publication_log'=>'1',
            'destinations'=>[$group=>['account'=>'fixture','include'=>'1','status'=>'pending']]];
        $result = batch_queue_article(get_post($id),$fields,['fixture'=>$site],token:$token);
        $check(!is_wp_error($result),'Queue failed');
        start_submission($result['sending'],$token);
        paced_step($token);
        $job = delivery_job_for($id,'fixture');
        $remote = $job['remote_id'] ?? 0;
        $check($remote && get_post_status($remote)==='pending', $job['detail']);
        $check(get_post_thumbnail_id($remote) && str_contains(get_post($remote)->post_content,'Subscribe now'), 'Image or closing missing');
        $check(!single_value($id,'_grit_log_row_fixture'),'Pending article leaked');
        $_POST = ['confirm'=>'1','title'=>'Edited headline','replace_body'=>'1','content'=>'<p>Updated text</p>','author'=>(string)$author,'status'=>'publish'];
        $saved = store_revision($id,'fixture',$job['remote_version'],false,false);
        $check(!is_wp_error($saved),is_wp_error($saved)?$saved->get_error_message():'Save failed');
        dispatch_revision($id,'fixture');
        $post = get_post($remote);
        $check($post->post_status==='publish' && (int)$post->post_author===$author && str_contains($post->post_content,'Updated text'),'Edit or publish failed');
        $check(single_value($id,'_grit_log_row_fixture')[0]==='Edited headline','Wrong log headline');
        $check(count(get_post_meta($id,'_grit_event')) >= 4, 'Missing activity');
        $legacy = delivery_job_for($id,'fixture');
        $check(empty($legacy['campaign']) && !empty($legacy['progress_token']), 'Regular job classification');
        $legacy['campaign'] = true;
        delete_post_meta($id,'_grit_log_row_fixture');
        update_post_meta($id,'_grit_job_fixture',wp_slash($legacy));
        $cards = [[$id,'fixture',$legacy]];
        $check(!single_value($id,'_grit_log_row_fixture'),'Campaign leaked');
        $check(recover_log_rows($cards) === 1 && recover_log_rows($cards) === 0, 'Recovery count');
        $check(single_value($id,'_grit_log_row_fixture')[0] === 'Edited headline','Recovery missing');
        echo "PASS local WP REST round trip · document, featured image, pending, edit author and body, publish, log\n";
    } finally {
        wp_clear_scheduled_hook('grit_dispatch_revision',[$id,'fixture']);
        wp_clear_scheduled_hook(PACED_HOOK,[$token]);
        delete_option('grit_paced_'.$token);
        delete_user_meta(get_current_user_id(),'_grit_submission_run',$token);
        foreach ($images as $image) wp_delete_attachment($image,true);
        if ($remote) wp_delete_post($remote,true);
        if (is_int($id) && $id) wp_delete_post($id,true);
        if (is_int($author) && $author) wp_delete_user($author);
        remove_filter('pre_http_request',$loop,10);
        remove_filter('pre_option_grit_sites',$accounts);
        remove_action('add_attachment',$capture);
    }
})();
