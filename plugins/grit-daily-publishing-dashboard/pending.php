<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('admin_post_grit_open_pending', __NAMESPACE__ . '\open_pending_article');

add_action('wp_ajax_grit_pending_outlet', __NAMESPACE__ . '\load_pending_outlet');

function pending_articles_url(string $destination, int $page = 1, string $status = 'pending'): string {
    return add_query_arg(['page' => PAGE, 'tab' => $status === 'draft' ? 'drafts' : 'pending', 'destination' => $destination, 'pending_page' => $page], admin_url('admin.php'));
}

function pending_articles_screen(string $status = 'pending'): void {
    $drafts = $status === 'draft';
    $sites = sites();
    $destination = is_string($_GET['destination'] ?? null) ? sanitize_key($_GET['destination']) : 'all-outlets';
    $page = is_scalar($_GET['pending_page'] ?? null) ? max(1, min(10000, absint($_GET['pending_page']))) : 1;
    echo '<section class="grit-panel"><h2>' . ($drafts ? 'Drafts' : 'Pending articles') . '</h2>';
    if (!$sites) {
        echo '<p>Connect a WordPress destination in Settings to review its posts.</p></section>';
        return;
    }
    wp_enqueue_editor();
    echo '<div class="grit-draft-toolbar">';
    printf('<form method="get" action="%s"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="%s">',
        esc_url(admin_url('admin.php')), esc_attr(PAGE), $drafts ? 'drafts' : 'pending');
    echo '<p class="grit-field"><label><span>Destination account</span><select name="destination" required><option value="">Choose an outlet</option>';
    printf('<option value="all-outlets"%s>All outlets</option>', selected($destination, 'all-outlets', false));
    $groups = destination_groups($sites);
    foreach ($groups as $accounts) {
        foreach ($accounts as $id => $site) {
            printf('<option value="%s"%s>%s</option>', esc_attr($id), selected($destination, $id, false),
                esc_html($site['label'] . ' — ' . $site['user']));
        }
    }
    echo '</select></label></p><button type="submit" class="button button-primary">' . ($drafts ? 'Show drafts' : 'Show pending articles') . '</button></form>';
    echo '<label hidden data-draft-filter>Search loaded ' . ($drafts ? 'drafts' : 'pending articles') . '
        <input type="search" placeholder="Title, author, category, tag or outlet" autocomplete="off"></label>
        <small role="status" data-filter-count></small></div>';
    printf('<div class="grit-bulk" data-list-status="%s" data-nonce="%s" hidden>
        <label><input type="checkbox" data-all> Select all shown</label>
        <strong data-count>0 selected</strong>
        <button type="button" class="button" data-edit disabled>Edit selected</button>
        <button type="button" class="button button-primary" data-publish disabled>Publish selected</button>
        <span role="status" data-progress></span>
        <div data-review hidden>
            <p>Review each article’s featured image, author and body. Choose a status and Eastern time for each article.</p>
            <div class="grit-review-workspace">
                <nav class="grit-review-list" aria-label="Selected articles" data-articles></nav>
                <div data-items></div>
            </div>
            <div class="grit-publication-actions">
                <button type="button" class="button" data-prev>Previous</button>
                <button type="button" class="button" data-next>Next</button>
                <button type="button" class="button button-primary" data-save>Apply changes</button>
                <button type="button" class="button" data-close>Close</button>
            </div>
        </div></div>', esc_attr($status), esc_attr(wp_create_nonce('grit_bulk_editorial')));
    if ($destination === 'all-outlets') {
        printf('<div data-grit-pending-outlets data-status="%s" data-url="%s" data-nonce="%s">',
            esc_attr($status), esc_url(admin_url('admin-ajax.php')), esc_attr(wp_create_nonce('grit_pending_outlet')));
        echo '<p class="grit-signal" role="status" data-grit-outlet-progress></p>
            <details hidden data-grit-outlet-report><summary>Outlet check details</summary><ul></ul></details>';
        foreach (default_outlet_accounts($sites) as $site) {
            $account = (string) array_search($site, $sites, true);
            printf('<section class="grit-panel" hidden><h3>%s</h3><div data-account="%s" data-label="%s"></div></section>',
                esc_html($site['label']), esc_attr($account), esc_attr($site['label']));
        }
        echo '</div><noscript><p>Enable JavaScript to check all outlets, or choose an individual account above.</p></noscript>';
    } elseif (isset($sites[$destination])) {
        pending_outlet_posts($destination, $sites[$destination], $page, false, $status);
    }
    echo '</section>';
}

function load_pending_outlet(): void {
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access is required.', 403);
    }
    check_ajax_referer('grit_pending_outlet', 'nonce');
    $destination = sanitize_key(input('account'));
    $site = sites()[$destination] ?? null;
    if (!$site) {
        wp_send_json_error('This outlet is no longer connected.', 404);
    }
    ob_start();
    $count = pending_outlet_posts($destination, $site, 1, true, input('status') === 'draft' ? 'draft' : 'pending');
    wp_send_json_success(['html' => ob_get_clean(), 'count' => $count]);
}

function editorial_details(array $post): string {
    $author = sanitize_text_field($post['author_name'] ?? '') ?: 'Unknown author';
    $modified = !empty($post['modified_gmt']) ? strtotime($post['modified_gmt'] . ' UTC') : false;
    $date = $modified && $modified > 0 ? 'Edited ' . wp_date('M j, Y · g:i a', $modified, eastern_zone()) . ' ET' : 'Date unavailable';
    $tags = array_map('sanitize_text_field', (array) ($post['tag_names'] ?? []));
    $categories = array_map('sanitize_text_field', (array) ($post['category_names'] ?? []));
    $label = $categories ? 'Categories: ' . implode(', ', $categories) : 'No categories';
    return $author . ' · ' . $date . (isset($post['category_names']) ? ' · ' . $label : '') . ' · ' . ($tags ? 'Tags: ' . implode(', ', $tags) : 'No tags');
}

function pending_outlet_posts(string $destination, array $site, int $page, bool $all = false, string $status = 'pending'): ?int {
    $size = 20;
    $offset = ($page - 1) * $size;
    $timeout = $all ? 8 : 25;
    $posts = request($site, $status === 'draft' ? 'drafts' : 'pending', query: ['offset'=>$offset], timeout: $timeout);
    if (is_wp_error($posts) && $posts->get_error_code() === 'rest_no_route') {
        $posts = request($site, 'posts', query: [
            'status' => $status, 'context' => 'edit', 'per_page' => $size + 1, 'offset' => $offset,
            'orderby' => 'modified', 'order' => 'desc', '_fields' => 'id,title.raw,modified_gmt',
        ], namespace: 'wp/v2', timeout: $timeout);
        if (is_array($posts) && $posts) {
            echo '<p class="description">Update Connector to 0.8.79 for author, category and tag names.</p>';
        }
    }
    if (is_wp_error($posts) || !is_array($posts) || !array_is_list($posts)) {
        echo '<p>' . esc_html(is_wp_error($posts) ? $posts->get_error_message() : 'The destination did not return a list of posts.') . '</p>';
        return null;
    }

    if (!$posts) {
        echo '<p>' . ($status === 'draft' ? 'No drafts' : 'No pending articles') . ' on this page.</p>';
    } else {
        echo '<ul class="grit-result-list grit-draft-list">';
        foreach (array_slice($posts, 0, $size) as $post) {
            $id = absint($post['id'] ?? 0);
            if (!$id) {
                continue;
            }
            $title = sanitize_text_field($post['title']['raw'] ?? '') ?: 'Post #' . $id;
            $modified = !empty($post['modified_gmt']) ? strtotime($post['modified_gmt'] . ' UTC') : false;
            $details = isset($post['tag_names']) ? editorial_details($post) :
                ($modified ? 'Edited ' . wp_date(get_option('date_format'), $modified) : $site['label']);
            $url = add_query_arg(['action' => 'grit_open_pending', 'destination' => $destination, 'post_id' => $id,
                'list_status' => $status, 'pending_page' => $page, 'pending_scope' => $all ? 'all-outlets' : ''], admin_url('admin-post.php'));
            printf('<li class="grit-result-row"><div class="grit-result-main"><h3><label><input type="checkbox" hidden data-edit-post="%d" data-destination="%s" data-outlet="%s"> %s</label></h3><small>%s</small></div>
                <div class="grit-result-side"><span class="grit-status" data-state="%s">%s</span>
                <div class="grit-result-actions"><a class="button" href="%s">%s</a>',
                $id, esc_attr($destination), esc_attr($site['label']), esc_html($title), esc_html($details),
                $status === 'draft' ? 'draft' : 'pending-review', $status === 'draft' ? 'Draft' : 'Pending review',
                esc_url(wp_nonce_url($url, 'grit_open_pending_' . $destination . '_' . $id)),
                'Edit');
            post_actions_link($destination, $id, $status === 'draft');
            echo '</div></div></li>';
        }
        echo '</ul>';
    }
    if ($page === 1 && count($posts) <= $size) return count($posts);
    echo '<nav class="grit-publication-actions" aria-label="Article pages">';
    if ($page > 1) {
        printf('<a class="button" href="%s">Previous page</a>', esc_url(pending_articles_url($destination, $page - 1, $status)));
    }
    if (count($posts) > $size && $page < 10000) {
        printf('<a class="button" href="%s">%s</a>', esc_url(pending_articles_url($destination, $page + 1, $status)),
            $all ? 'More from this outlet' : 'Next page');
    }
    echo '</nav>';
    return min(count($posts), $size);
}

function open_pending_article(): void {
    $destination = is_string($_GET['destination'] ?? null) ? sanitize_key($_GET['destination']) : '';
    $id = is_scalar($_GET['post_id'] ?? null) ? absint($_GET['post_id']) : 0;
    authorize('grit_open_pending_' . $destination . '_' . $id);
    $page = is_scalar($_GET['pending_page'] ?? null) ? max(1, min(10000, absint($_GET['pending_page']))) : 1;
    $scope = ($_GET['pending_scope'] ?? '') === 'all-outlets' ? 'all-outlets' : $destination;
    $status = ($_GET['list_status'] ?? '') === 'draft' ? 'draft' : 'pending';
    $return = ($status === 'draft' ? 'drafts&' : 'pending&') . http_build_query(['destination' => $scope, 'pending_page' => $page]);
    $library = ($_GET['list_status'] ?? '') === 'library';
    if ($library) $return = 'library';
    $site = sites()[$destination] ?? null;
    if (!$site || !$id) {
        finish($return, 'Choose a post on a connected site.');
    }
    $post = request($site, 'post/' . $id);
    if (is_wp_error($post)) {
        finish($return, $post->get_error_message());
    }
    if ((int) ($post['id'] ?? 0) !== $id || (!$library && ($post['status'] ?? '') !== $status) ||
        !is_string($post['version'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $post['version'])) {
        finish($return, 'This article is no longer in this list. Refresh the list.');
    }
    $record = track_article_for_edit($destination, $site, $post);
    if (is_wp_error($record)) {
        finish($return, $record->get_error_message());
    }
    $url = revision_url($record,$destination);
    if ($library && !empty($_GET['target'])) $url = add_query_arg('target',sanitize_text_field($_GET['target']),$url);
    wp_safe_redirect($url);
    exit;
}

add_action('wp_ajax_grit_bulk_editorial', static function () {
    if (!current_user_can(CAPABILITY)) wp_send_json_error('Administrator access required.', 403);
    check_ajax_referer('grit_bulk_editorial', 'nonce');
    if (input('operation') === 'validate') {
        $dates = json_decode(input('dates'), true);
        if (!is_array($dates)) wp_send_json_error('Invalid schedule.');
        $backdates = json_decode(input('backdates'), true);
        foreach ($dates as $index=>$date) {
            $check = !empty($backdates[$index]) ? backdate_fields($date) : status_fields('future', $date);
            if (is_wp_error($check)) wp_send_json_error(['index'=>$index, 'message'=>$check->get_error_message()]);
        }
        wp_send_json_success();
    }
    $result = editorial_item(sanitize_key(input('account')), absint(input('id')), input('expected'), input('operation'));
    if (is_wp_error($result)) wp_send_json_error($result->get_error_message());
    wp_send_json_success($result);
});

// One existing post per request. The connector rechecks the version under its write lock.
function editorial_item(string $account, int $id, string $expected, string $operation) {
    $site = sites()[$account] ?? null;
    if (!$site || !$id || !in_array($expected, ['draft','pending'], true) ||
        !in_array($operation, ['load','publish','save'], true)) {
        return new \WP_Error('grit_selection', 'Invalid article selection.');
    }
    $remote = request($site, 'post/' . $id, null, $operation === 'load' ? ['editor_choices'=>1] : []);
    if (is_wp_error($remote)) return $remote;
    $version = $remote['version'] ?? '';
    if ((int) ($remote['id'] ?? 0) !== $id || ($remote['status'] ?? '') !== $expected ||
        !is_string($version) || !preg_match('/^[a-f0-9]{64}$/D', $version) ||
        ($operation === 'save' && !hash_equals($version, input('version')))) {
        return new \WP_Error('grit_changed', 'Post changed. Refresh and review it before continuing.');
    }
    if ($operation === 'load') {
        ob_start();
        revision_controls($account, $site, $remote);
        return ['controls' => ob_get_clean(), 'backdate' => !empty($remote['supports_backdate_edits'])] + array_intersect_key($remote, array_flip(['title','content','version']));
    }
    $status = $operation === 'publish' ? 'publish' : input('status');
    if (!in_array($status, ['', 'draft', 'pending', 'publish', 'future', 'backdate'], true) || ($status && empty($remote['supports_status_edits']))) {
        return new \WP_Error('grit_status', 'Check the selected status and update the outlet connector.');
    }
    if ($status === 'backdate') {
        if (empty($remote['supports_backdate_edits'])) return new \WP_Error('grit_date', 'Update this connector to backdate.');
        $post = backdate_fields(input('date'));
        $status = 'publish';
    } else {
        $post = $status ? status_fields($status, input('date')) : [];
    }
    if (is_wp_error($post)) return $post;
    $asset = null;
    if ($operation === 'save') {
        $changes = revision_changes($remote, $asset);
        if (is_wp_error($changes)) return $changes;
        $post += $changes;
        if (isset($_POST['title'])) {
            $post['title'] = sanitize_text_field(input('title'));
            if ($post['title'] === '') return new \WP_Error('grit_empty', 'Enter a title.');
        }
        if (isset($_POST['content'])) {
            $post['content'] = wp_kses_post(input('content'));
            if (strlen($post['content']) > MB_IN_BYTES || trim($post['content']) === '') {
                return new \WP_Error('grit_empty', 'Enter an article body of up to 1 MB.');
            }
        }
    }
    if (!$post && !$asset) return ['message'=>'No changes', 'status'=>$expected];
    $record = track_article_for_edit($account, $site, $remote);
    if (is_wp_error($record)) return $record;
    $job = delivery_job_for($record, $account);
    $previous = get_post_meta($record, '_grit_revision_' . $account, true);
    if (($job['state'] ?? '') !== 'Delivered' || (int) ($job['remote_id'] ?? 0) !== $id ||
        (is_array($previous) && ($previous['state'] ?? '') !== 'Delivered')) {
        return new \WP_Error('grit_busy', 'Check the previous delivery in Recent Publications before editing.');
    }
    $queued = persist_revision($record, $account, $job, $version, $previous, $post, $asset);
    if (is_wp_error($queued)) return $queued;
    $result = send_queued_delivery($record, $account);
    $updated = delivery_job_for($record, $account);
    if ($result['state'] !== 'sent' || $updated['remote_status'] !== ($status ?: $expected)) {
        return new \WP_Error('grit_review', $updated['status_error'] ?? $result['message']);
    }
    $apple = is_live_publication($updated) && !empty($updated['apple_news_enabled']) ? [
        'url'=>esc_url_raw($updated['apple_news_url'] ?? '', ['https']),
        'record'=>$record, 'destination'=>$account, 'nonce'=>wp_create_nonce('grit_refresh_publication'),
    ] : null;
    return ['editorial_details'=>$updated['editorial_details'] ?? '', 'apple'=>$apple, 'message'=>['publish'=>'Published','future'=>'Scheduled','draft'=>'Saved as draft','pending'=>'Pending review',''=>'Saved'][$status],
        'status'=>$updated['remote_status'], 'link'=>$status === 'publish' ? $updated['link'] : ''];
}
