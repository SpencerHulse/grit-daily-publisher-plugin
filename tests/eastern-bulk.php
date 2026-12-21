<?php
// Disposable local WP fixture only. Both packaged plugins loaded, administrator selected.
namespace GritDailyDashboard;

if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !current_user_can(CAPABILITY)) exit;
(static function () {
    $check = static function ($ok, $msg) { if (!$ok) throw new \RuntimeException($msg); };
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $secret = base64_encode($nonce . sodium_crypto_secretbox('fixture', $nonce, hash('sha256', wp_salt('auth'), true)));
    $url = 'https://roundtrip.example.test';
    $group = site_group($url);
    $site = ['label'=>'Test Outlet','user'=>'fixture','url'=>$url,'secret'=>$secret];
    $accounts = static fn() => ['fixture'=>$site];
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
    $ids = [];
    try {
        foreach (['2099-01-12T08:00'=>'2099-01-12T13:00:00','2099-07-12T08:00'=>'2099-07-12T12:00:00'] as $local=>$utc) {
            $check(status_fields('future',$local)['date_gmt']===$utc && eastern_field($utc)===$local, 'Eastern round trip');
        }
        foreach (['2030-03-10T02:30','2030-11-03T01:30'] as $invalid) {
            $check(is_wp_error(status_fields('future',$invalid)), 'DST gap or fold');
        }
        $job = delivery_job($site,['status'=>'backdate','date'=>'2020-07-01T08:00'],'Test','Body');
        $check($job['post']['date_gmt']==='2020-07-01T12:00:00','Eastern backdate');
        $job = delivery_job($site,sheet_timing('2020-07-01',2),'Test','Body',stored_utc:true);
        $check($job['post']['date_gmt']==='2020-07-01T12:00:00','Campaign shifted');
        $author = wp_insert_user(['user_login'=>uniqid('editorial'), 'user_pass'=>wp_generate_password(), 'role'=>'author']);
        $check(is_int($author), 'Cannot create test author');
        if (!defined('WPSEO_VERSION')) define('WPSEO_VERSION', 'fixture');
        $category = wp_insert_term(uniqid('Review'), 'category')['term_id'];
        $tag = uniqid('ReviewTag');
        foreach (['drafts'=>'draft','pending'=>'pending'] as $route=>$status) {
            $listIds = [];
            for ($n=0; $n<21; $n++) {
                $ids[] = $listIds[] = wp_insert_post(['post_title'=>$status.' row '.$n,'post_status'=>$status,
                    'post_author'=>$author,'post_content'=>'Private body']);
            }
            wp_set_post_categories($listIds[20], [$category, (int) get_option('default_category')]);
            wp_set_post_tags($listIds[20],[$tag]);
            $requests = 0;
            $counter = static function ($value) use (&$requests) { $requests++; return $value; };
            add_filter('pre_http_request',$counter,9);
            ob_start();
            $count = pending_outlet_posts('fixture',$site,1,true,$status);
            $list = ob_get_clean();
            remove_filter('pre_http_request',$counter,9);
            $check($requests===1 && $count===20 && str_contains($list,'More from this outlet'), 'Draft page request or pagination');
            $firstRow = explode('</li>', $list)[0];
            $check(str_contains($firstRow,'Categories: ') && str_contains($firstRow,get_cat_name($category)) &&
                str_contains($firstRow,get_cat_name(get_option('default_category'))) && str_contains($firstRow,'Tags: '.$tag), 'Draft taxonomy names');
            $check(str_contains($list,$status.' row 20') && str_contains($list,get_userdata($author)->display_name) &&
                str_contains($list,' ET') && str_contains($list,'Tags: '.$tag) && str_contains($list,'No tags') &&
                !str_contains($list,'Private body'), 'Draft details');
            $check(str_contains(editorial_details(['modified_gmt'=>'2026-07-01T01:00:00']), 'Jun 30, 2026 · 9:00 pm ET'),'Draft Eastern date');
            $viewer=get_current_user_id();
            wp_set_current_user($author);
            $check(is_wp_error(request($site,$route)), 'Non-admin draft listing');
            wp_set_current_user($viewer);
            echo "PASS 20 $status rows with author, categories, tags and Eastern dates in one outlet request, pagination and role check\n";
        }
        if (!class_exists('Apple_News', false)) class_alias(\WP_Post::class, 'Apple_News');
        $media = wp_insert_attachment(['post_title'=>'Credit test','post_mime_type'=>'image/jpeg','post_excerpt'=>'Old credit']);
        update_post_meta($media, '_wp_attached_file','fixture-'.wp_generate_uuid4().'.jpg');
        foreach (['pending','draft'] as $status) {
            $ids[] = $item = wp_insert_post(['post_title'=>'Test credit','post_status'=>$status]);
            update_post_meta($item,'_thumbnail_id',$media);
            $before = editorial_item('fixture',$item,$status,'load');
            $check(str_contains($before['controls'],'data-existing-credit') && $before['backdate'], 'Missing credit controls');
            $_POST=['version'=>$before['version'],'featured_credit'=>'New credit','previous_credit'=>'stale'];
            $check(is_wp_error(editorial_item('fixture',$item,$status,'save')),'Accepted stale caption');
            $_POST['previous_credit']=hash('sha256',get_post($media)->post_excerpt);
            $_POST['featured_credit']=$status==='draft'?'':'New credit';
            $_POST['canonical_url']='https://example.org/original';
            $_POST['indexing']='noindex';
            $saved=editorial_item('fixture',$item,$status,'save');
            $check(!is_wp_error($saved),is_wp_error($saved)?$saved->get_error_message():'');
            $check(get_post($media)->post_excerpt===$_POST['featured_credit'] && get_post_thumbnail_id($item)===$media,'Caption update');
            $check(get_post_meta($item,'_grit_indexing',true)==='noindex' && get_post_meta($item,'_grit_canonical_url',true)===$_POST['canonical_url'],'Search settings');
            $check(empty($saved['apple']), 'Apple News on an unpublished article');
            update_post_meta($item, 'apple_news_api_share_url', 'https://apple.news/test-'.$item);
            $after=editorial_item('fixture',$item,$status,'load');
            $_POST=['version'=>$after['version'],'status'=>'backdate','date'=>'2020-07-01T08:00','indexing'=>'index','canonical_url'=>''];
            $saved=editorial_item('fixture',$item,$status,'save');
            $check(!is_wp_error($saved) && get_post($item)->post_date_gmt==='2020-07-01 12:00:00','Backdate edit');
            $check($saved['apple']['url']==='https://apple.news/test-'.$item, 'Missing Apple News share URL');
            $check(!get_post_meta($item,'_grit_indexing',true) && !get_post_meta($item,'_grit_canonical_url',true),'Clear search settings');
            foreach (['publish','future',''] as $target) {
                $ids[] = $id = wp_insert_post(['post_type'=>'post','post_status'=>$status,'post_title'=>'Original','post_content'=>'Original body']);
                $read = editorial_item('fixture',$id,$status,'load');
                $check(is_array($read), 'Load failed');
                $_POST=['version'=>$read['version'],'status'=>$target,'date'=>'2099-07-12T23:30','title'=>'Changed','content'=>'<p>Changed body</p>'];
                $check(str_contains($read['controls'], 'data-grit-author-select') &&
                    str_contains($read['controls'], 'grit-featured-preview'), 'Missing review controls');
                if ($target !== 'publish') {
                    $_POST['author'] = '-1';
                    $check(is_wp_error(editorial_item('fixture',$id,$status,'save')), 'Invalid author accepted');
                    $_POST['author'] = (string) $author;
                    $_POST += ['slug'=>'custom-'.$id, 'tags'=>$tag, 'seo'=>'SEO copy', 'categories'=>json_encode([$category])];
                }
                $result = editorial_item('fixture',$id,$status,$target==='publish'?'publish':'save');
                $check(!is_wp_error($result),is_wp_error($result)?$result->get_error_message():'');
                $check(get_post_status($id)===($target?:$status), 'Incorrect delivery status');
                $check(get_post($id)->post_title===($target==='publish'?'Original':'Changed'),'Title');
                $check(get_post($id)->post_content===($target==='publish'?'Original body':'<p>Changed body</p>'),'Body');
                if ($target!=='publish') $check((int) get_post($id)->post_author===$author,'Incorrect author');
                if ($target !== 'publish') {
                    $check(get_post($id)->post_name==='custom-'.$id,'Slug');
                    $check(wp_get_post_categories($id)===[$category], 'Categories');
                    $check(wp_get_post_tags($id,['fields'=>'names'])===[$tag], 'Tags');
                    $check(get_post_meta($id,'_yoast_wpseo_metadesc',true)==='SEO copy','Meta description');
                }
                if ($target==='') {
                    $updated = editorial_item('fixture',$id,$status,'load');
                    foreach (['custom-'.$id, $tag, 'SEO copy', 'checked=', 'data-grit-category-search'] as $value) {
                        $check(str_contains($updated['controls'],$value),'Missing saved field '.$value);
                    }
                    $_POST=['version'=>$updated['version'],'tags'=>'','seo'=>''];
                    $clear=editorial_item('fixture',$id,$status,'save');
                    $check(!is_wp_error($clear) && !wp_get_post_tags($id) &&
                        get_post_meta($id,'_yoast_wpseo_metadesc',true)==='' &&
                        wp_get_post_categories($id)===[$category] && get_post($id)->post_name==='custom-'.$id,'Clear tags and description only');
                }
                if ($target==='future') $check(get_post($id)->post_date_gmt==='2099-07-13 03:30:00','Schedule');
                $check(is_wp_error(editorial_item('fixture',$id,$status,'save')), 'Stale item accepted');
            }
        }
        // Edit by URL and Edit and resend converge on the same tracked post and form.
        $ids[] = $live = wp_insert_post(['post_title'=>'Live fixture', 'post_status'=>'publish',
            'post_content'=>'<figure><img src="data:,"><figcaption>Original</figcaption></figure>',
            'post_date'=>'2021-01-01 12:00:00','post_date_gmt'=>'2021-01-01 12:00:00']);
        update_post_meta($live, '_thumbnail_id', $media);
        update_post_meta($live, 'apple_news_api_share_url','https://apple.news/fixture');
        $resolved = request($site, 'resolve-post', ['url'=>get_permalink($live)]);
        $check(!is_wp_error($resolved) && $resolved['id']===$live, 'Resolve live URL');
        $record = track_article_for_edit('fixture', $site, $resolved);
        $check(is_int($record) && track_article_for_edit('fixture',$site,$resolved)===$record,'Edit by URL tracking');
        $_GET=['record'=>$record,'destination'=>'fixture','tab'=>'edit'];
        ob_start();
        revision_screen();
        $html=ob_get_clean();
        foreach (['data-meta="slug"', 'data-meta="tags"', 'data-grit-category-search', 'data-existing-credit',
            'data-credits-button', 'data-preview', 'data-closing-choice', 'data-apple-result', 'value="backdate"', 'data-grit-insert-image'] as $key) {
            $check(str_contains($html,$key),'Missing single edit control '.$key);
        }
        if (defined('GRIT_EDIT_FIXTURE')) file_put_contents(GRIT_EDIT_FIXTURE,$html);
        $before = get_post($live);
        $_POST=['title'=>'Live fixture','confirm'=>'1','slug'=>'revised-'.$live,'tags'=>$tag,'categories'=>json_encode([$category]),
            'seo'=>'Live SEO','indexing'=>'noindex','canonical_url'=>'https://example.org/source',
            'previous_credit'=>hash('sha256',get_post($media)->post_excerpt),'featured_credit'=>'Live credit'];
        $result = store_revision($record,'fixture',$resolved['version'],false,false);
        $check(!is_wp_error($result),is_wp_error($result)?$result->get_error_message():'Live edit');
        dispatch_revision($record,'fixture');
        $edited = get_post($live);
        $check($edited->post_date_gmt===$before->post_date_gmt && $edited->post_status==='publish' &&
            $edited->post_content===$before->post_content && $edited->post_name==='revised-'.$live &&
            wp_get_post_categories($live)===[$category] && wp_get_post_tags($live,['fields'=>'names'])===[$tag] &&
            get_post($media)->post_excerpt==='Live credit' && get_post_meta($live,'_grit_indexing',true)==='noindex' &&
            get_post_meta($live,'_yoast_wpseo_metadesc',true)==='Live SEO','Live metadata-only edit');
        $check(is_wp_error(store_revision($record,'fixture',$resolved['version'],false,false)),'Accepted stale live version');
        $_POST=['title'=>'Live fixture','confirm'=>'1','status'=>'backdate','date'=>'2020-01-02T08:00'];
        $result=store_revision($record,'fixture',delivery_job_for($record,'fixture')['remote_version'],false,false);
        $check(!is_wp_error($result),'Live backdate rejected');
        dispatch_revision($record,'fixture');
        $check(get_post($live)->post_date_gmt==='2020-01-02 13:00:00','Live backdate ignored');
        echo "PASS Edit by URL, shared controls, live metadata, stale protection and explicit backdating\n";
        echo "PASS Eastern time, DST, campaigns, bulk draft and pending edits, publish, schedule and stale protection\n";
    } finally {
        foreach ($ids as $id) {
            $record = find_tracked_article('fixture',$id);
            if ($record) {
                wp_clear_scheduled_hook('grit_dispatch_revision',[$record,'fixture']);
                wp_delete_post($record,true);
            }
            wp_delete_post($id,true);
        }
        if (!empty($media)) wp_delete_attachment($media,true);
        if (isset($category)) wp_delete_term($category,'category');
        if (isset($tag) && ($term=get_term_by('name',$tag,'post_tag'))) wp_delete_term($term->term_id,'post_tag');
        if (is_int($author ?? null)) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user($author);
        }
        remove_filter('pre_http_request',$loop,10);
        remove_filter('pre_option_grit_sites',$accounts);
    }
})();
