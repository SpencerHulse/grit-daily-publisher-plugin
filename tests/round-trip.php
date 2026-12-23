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
    $mock = static fn($result, $url) => $url === 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'
            ? '<iframe title="fixture video"></iframe>' : $result;
    add_filter('pre_oembed_result', $mock, 10, 2);
    $token = wp_generate_uuid4();
    $id = $remote = $author = 0;
    try {
        $author = wp_insert_user(['user_login'=>'fixture-'.substr($token,0,8),'user_pass'=>wp_generate_password(36),'role'=>'author']);
        $check(is_int($author),'Author fixture failed');
        // Simulate a Google Docs export with a linked URL in a document.
        $tmp = wp_tempnam('embed.docx');
        copy(GRIT_TEST_DOCX, $tmp);
        $zip = new \ZipArchive();
        $zip->open($tmp);
        $xml = $zip->getFromName('word/document.xml');
        $link = 'https://youtu.be/dQw4w9WgXcQ?si=share';
        $paragraph = '<w:p><w:hyperlink r:id="gritVideo"><w:r><w:t>'.$link.'</w:t></w:r></w:hyperlink></w:p>';
        $zip->addFromString('word/document.xml', str_replace('</w:body>', $paragraph.'</w:body>', $xml));
        $rels = 'word/_rels/document.xml.rels';
        $rel = '<Relationship Id="gritVideo" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="https://www.google.com/url?q='.rawurlencode($link).'" TargetMode="External"/>';
        $zip->addFromString($rels, str_replace('</Relationships>', $rel.'</Relationships>', $zip->getFromName($rels)));
        $zip->close();
        $id = store_google_document(['id'=>$token], file_get_contents($tmp), false);
        unlink($tmp);
        $check(is_int($id),'Import failed');
        $body = get_post($id)->post_content . "\n\n" . trim(article_closing('Subscribe <a href="https://example.org/show">now</a>'));
        // Exercise the same AJAX handler the preview dialog calls, without exiting CLI.
        $stop = static fn() => static function () { throw new \RuntimeException('preview done'); };
        add_filter('wp_doing_ajax', '__return_true');
        add_filter('wp_die_ajax_handler', $stop);
        $original = [$_POST, $_REQUEST];
        try {
            foreach ([$body, get_post($id)->post_content] as $source) {
                $_POST = $_REQUEST = wp_slash(['nonce'=>wp_create_nonce('grit_article_preview'),
                    'record'=>$id, 'title'=>'Round trip', 'body'=>$source,
                    'closing'=>$source === $body ? '' : 'Subscribe <a href="https://example.org/show">now</a>']);
                ob_start();
                try {
                    article_preview_ajax();
                } catch (\RuntimeException $error) {
                    if ($error->getMessage() !== 'preview done') throw $error;
                } finally {
                    $preview = json_decode(ob_get_clean(), true)['data']['html'] ?? '';
                }
                $check(substr_count($preview,'Subscribe') === 1 &&
                    str_contains($preview,'title="https://example.org/show"') &&
                    str_ends_with(trim(wp_strip_all_tags($preview)), 'Subscribe now'),
                    'Preview closing missing or misplaced ');
            }
        } finally {
            [$_POST, $_REQUEST] = $original;
            remove_filter('wp_die_ajax_handler', $stop);
            remove_filter('wp_doing_ajax', '__return_true');
        }
        $fields = ['title'=>'Round trip', 'body'=>$body,'closing'=>'','publication_log'=>'1',
            'destinations'=>[$group=>['account'=>'fixture','include'=>'1','status'=>'pending']]];
        $marker = wp_generate_uuid4();
        $local = '<img class="grit-local-' . $marker . '" src="blob:https://example.test/local">';
        $normalized = normalize_article(mark_inline_images(clean_batch_document_markup($local)));
        $ref = str_repeat('a',64);
        $refs = wp_json_encode(['fixture'=>[$marker=>$ref]]);
        $check(!str_contains($normalized,'blob:') && destination_inline_refs($normalized,'fixture',$refs) === [$marker=>$ref]
            && is_wp_error(destination_inline_refs($normalized,'other',$refs)), 'Inline image reference isolation failed');
        $fields['body'] = '<p>'.$local.'</p>'.$fields['body'];
        $fields['image_caption'] = 'Default credit';
        $fields['inline_refs'] = $refs;
        $fields['inline_credits'] = [$marker=>'Photographer A'];
        $attachment = wp_insert_attachment(['post_title'=>'Inline fixture', 'post_mime_type'=>'image/png',
            'guid'=>'https://example.org/fixture.png','post_status'=>'inherit']);
        update_post_meta($attachment, '_grit_operation', $ref);
        update_post_meta($attachment, '_grit_inline_media', '1');
        update_post_meta($attachment, '_wp_attachment_metadata', ['width'=>400,'height'=>300]);
        $result = batch_queue_article(get_post($id),$fields,['fixture'=>$site],token:$token);
        $check(!is_wp_error($result),'Queue failed');
        start_submission($result['sending'],$token);
        paced_step($token);
        $job = delivery_job_for($id,'fixture');
        $remote = $job['remote_id'] ?? 0;
        $check($remote && get_post_status($remote)==='pending', $job['detail']);
        $delivered = trim(get_post($remote)->post_content);
        $check(get_post($attachment)->post_excerpt === 'Photographer A' &&
            str_contains($delivered, 'Photographer A[/caption]'), 'Individual inline credit missing');
        $check(get_post_thumbnail_id($remote) && substr_count($delivered,'Subscribe') === 1 &&
            str_ends_with($delivered, '<p>Subscribe <a href="https://example.org/show">now</a></p>'), 'Image or linked closing missing');
        $embed = '[embed]https://www.youtube.com/watch?v=dQw4w9WgXcQ[/embed]';
        $check(str_contains(get_post($remote)->post_content, $embed), 'Google Docs batch embed missing');
        $GLOBALS['wp_embed']->post_ID = $remote;
        $rendered = $GLOBALS['wp_embed']->run_shortcode(get_post($remote)->post_content);
        $GLOBALS['wp_embed']->post_ID = 0;
        $check(str_contains($rendered, 'fixture video'), 'WordPress did not render the player');
        $keep = '<p>Watch '.$link.'</p><p><a href="'.$link.'">Watch now</a></p><pre><p>'.$link.'</p></pre><p>https://youtube.com.invalid/watch?v=dQw4w9WgXcQ</p>';
        $check(article_embeds($keep)===$keep && article_embeds($embed)===$embed,'Unexpected conversion');
        foreach (['https://vimeo.com/123456','https://soundcloud.com/artist/song','https://open.spotify.com/episode/0123456789012345678901'] as $media) {
            $check(trim(article_embeds(normalize_article($media)))==='[embed]'.$media.'[/embed]', 'Missing embed '.$media);
        }
        $check(!single_value($id,'_grit_log_row_fixture'),'Pending article leaked');
        $_POST = ['confirm'=>'1','title'=>'Edited headline','replace_body'=>'1','content'=>'<p>Updated text</p><p>https://vimeo.com/123456</p>','author'=>(string)$author,'status'=>'publish'];
        $saved = store_revision($id,'fixture',$job['remote_version'],false,false);
        $check(!is_wp_error($saved),is_wp_error($saved)?$saved->get_error_message():'Save failed');
        dispatch_revision($id,'fixture');
        $post = get_post($remote);
        $check(str_contains($post->post_content,'[embed]https://vimeo.com/123456[/embed]'),'Edit embed missing');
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
        echo "PASS local WP REST round trip · document, embeds, featured image, pending, edit author and body, publish, log\n";
    } finally {
        wp_clear_scheduled_hook('grit_dispatch_revision',[$id,'fixture']);
        wp_clear_scheduled_hook(PACED_HOOK,[$token]);
        delete_option('grit_paced_'.$token);
        delete_user_meta(get_current_user_id(),'_grit_submission_run',$token);
        foreach ($images as $image) wp_delete_attachment($image,true);
        if ($remote) wp_delete_post($remote,true);
        if (is_int($id) && $id) wp_delete_post($id,true);
        if (is_int($author) && $author) wp_delete_user($author);
        remove_filter('pre_oembed_result', $mock, 10);
        remove_filter('pre_http_request',$loop,10);
        remove_filter('pre_option_grit_sites',$accounts);
        remove_action('add_attachment',$capture);
    }
})();
