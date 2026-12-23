<?php
namespace GritDailyConnector;

defined('ABSPATH') || exit;

function can_edit_delivery(\WP_REST_Request $request) {
    $admin = require_admin();
    if (is_wp_error($admin)) {
        return $admin;
    }
    $id = (int) $request['id'];
    return get_post_type($id) === 'post' && current_user_can('edit_post', $id);
}

function trash_destination_post(\WP_REST_Request $request) {
    global $wpdb;
    $id = (int) $request['id'];
    if (!current_user_can('delete_post', $id)) {
        return delivery_error('rest_cannot_delete', 'This account cannot move the post to Trash.', 403);
    }
    if (!EMPTY_TRASH_DAYS) {
        return delivery_error('grit_trash_disabled', 'WordPress Trash is disabled on this outlet.', 409);
    }
    $lock = 'grit-post-' . substr(hash('sha256', $wpdb->posts . ':' . $id), 0, 48);
    if (!lock_delivery($lock)) {
        return delivery_error('grit_post_busy', 'Another update is in progress. Try again shortly.', 409);
    }
    try {
        clean_post_cache($id);
        if (get_post_status($id) === 'trash') {
            return delivery_result($id);
        }
        if (!delivery_version_matches($id, $request['version'] ?? '')) {
            return delivery_error('grit_remote_changed', 'The post changed on the outlet. Review it before moving it to Trash.', 409);
        }
        if (!wp_trash_post($id) || get_post_status($id) !== 'trash') {
            return delivery_error('grit_trash_failed', 'The outlet did not move the post to Trash.', 409);
        }
        return delivery_result($id);
    } finally {
        unlock_delivery($lock);
    }
}

function delivery_snapshot(int $id): array {
    $post = get_post($id);
    $seo_key = seo_description_key();
    $snapshot = [
        'id' => $id, 'title' => $post->post_title, 'content' => $post->post_content,
        'excerpt' => $post->post_excerpt, 'slug' => $post->post_name, 'status' => $post->post_status,
        'date_gmt' => $post->post_date_gmt, 'author' => (int) $post->post_author,
        'categories' => wp_get_post_categories($id), 'tags' => wp_get_post_tags($id, ['fields' => 'ids']),
        'featured_media' => (int) get_post_thumbnail_id($id),
        'seo_description' => $seo_key ? (string) get_post_meta($id, $seo_key, true) : '',
        'supports_seo' => $seo_key !== '',
    ];
    sort($snapshot['categories']);
    sort($snapshot['tags']);
    $snapshot += search_directives($id);
    $snapshot['version'] = hash('sha256', wp_json_encode($snapshot));
    $snapshot['supports_search_directives'] = true;
    $snapshot['supports_status_edits'] = true;
    $snapshot['supports_author_edits'] = true;
    $snapshot['author_name'] = get_userdata($snapshot['author'])->display_name ?? '';
    $snapshot['link'] = get_permalink($id);
    return $snapshot;
}

function editorial_modified_gmt(\WP_Post $post): string {
    // WordPress can leave GMT unset on a draft's first save.
    if ($post->post_modified_gmt && $post->post_modified_gmt !== '0000-00-00 00:00:00') return $post->post_modified_gmt;
    return get_gmt_from_date($post->post_modified);
}

// One bounded page plus a lookahead row. Skip totals, rendered content and post meta.
function editorial_list(\WP_REST_Request $request, string $status) {
    $query = new \WP_Query([
        'post_type'=>'post', 'post_status'=>$status, 'posts_per_page'=>21,
        'offset'=>min(200000, absint($request['offset'] ?? 0)),
        'orderby'=>['modified'=>'DESC', 'ID'=>'DESC'], 'ignore_sticky_posts'=>true,
        'no_found_rows'=>true, 'update_post_meta_cache'=>false, 'update_post_term_cache'=>false,
    ]);
    $posts = array_filter($query->posts, static fn($post) =>
        $post->post_type === 'post' && $post->post_status === $status && current_user_can('edit_post', $post->ID));
    if (!$posts) return [];
    update_post_author_caches($posts);
    $names = editorial_term_names(wp_list_pluck($posts, 'ID'));
    if (is_wp_error($names)) return $names;
    $rows = [];
    foreach ($posts as $post) {
        $rows[] = ['id'=>$post->ID, 'title'=>['raw'=>$post->post_title],
            'modified_gmt'=>editorial_modified_gmt($post), 'author_name'=>get_the_author_meta('display_name', $post->post_author),
        ] + $names[$post->ID];
    }
    return $rows;
}

function editorial_term_names(array $ids) {
    $terms = wp_get_object_terms($ids, ['category','post_tag'],
        ['fields'=>'all_with_object_id', 'update_term_meta_cache'=>false]);
    if (is_wp_error($terms)) return $terms;
    $names = array_fill_keys($ids, ['category_names'=>[], 'tag_names'=>[]]);
    foreach ($terms as $term) {
        $field = $term->taxonomy === 'category' ? 'category_names' : 'tag_names';
        $names[$term->object_id][$field][] = $term->name;
    }
    return $names;
}

function delivery_result(int $id): array {
    $result = array_intersect_key(delivery_snapshot($id), array_flip(['id', 'link', 'slug', 'status', 'date_gmt', 'featured_media', 'version', 'title', 'author_name'])) +
        apple_news_publication($id);
    if (in_array($result['status'], ['draft','pending'], true)) {
        $result['modified_gmt'] = editorial_modified_gmt(get_post($id));
        $names = editorial_term_names([$id]);
        if (!is_wp_error($names)) $result += $names[$id];
    }
    return $result;
}

function publication_status(\WP_REST_Request $request) {
    $id = (int) $request['id'];
    $post = get_post($id);
    if (!$post || $post->post_type !== 'post') {
        return delivery_error('rest_post_invalid_id', 'The post was not found.', 404);
    }
    if (!current_user_can('edit_post', $id)) {
        return delivery_error('rest_forbidden', 'The account cannot access this post.', 403);
    }
    return [
        'id' => $id, 'status' => $post->post_status, 'link' => get_permalink($id),
        'slug' => $post->post_name, 'date_gmt' => $post->post_date_gmt,
        'title' => $post->post_title, 'author_name' => get_userdata($post->post_author)->display_name ?? '',
    ] + apple_news_publication($id);
}

function apple_news_publication(int $id): array {
    $enabled = class_exists('Apple_News', false);
    $url = '';
    if ($enabled && get_post_status($id) === 'publish' && !get_post_meta($id, 'apple_news_api_deleted', true) &&
        get_transient('apple_news_post_state_' . $id) !== 'TAKEN_DOWN') {
        $stored = get_post_meta($id, 'apple_news_api_share_url', true);
        if (is_string($stored) && in_array(strtolower((string) wp_parse_url($stored, PHP_URL_HOST)), ['apple.news', 'news.apple.com'], true)) {
            $url = esc_url_raw($stored, ['https']);
        }
    }
    return ['apple_news_enabled' => $enabled, 'apple_news_url' => $url];
}

function delivery_stage_error(\WP_Error $error, string $stage): \WP_Error {
    $error->add_data(array_merge((array) $error->get_error_data(), ['grit_stage' => $stage]));
    return $error;
}

function delivery_error(string $code, string $message, int $status): \WP_Error {
    return new \WP_Error($code, $message, ['status' => $status]);
}

function find_operation_post(string $operation, string $type): int {
    $ids = get_posts([
        'post_type' => $type, 'post_status' => array_values(get_post_stati()), 'fields' => 'ids',
        'meta_key' => '_grit_operation', 'meta_value' => $operation, 'numberposts' => 2,
        'suppress_filters' => true,
    ]);
    return count($ids) === 1 ? (int) $ids[0] : 0;
}

function lock_delivery(string $name): bool {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name)) === 1;
}

function unlock_delivery(string $name): void {
    global $wpdb;
    $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
}

function deliver(\WP_REST_Request $request) {
    global $wpdb;
    $remote_id = absint($request['id'] ?? 0);
    $key = 'grit_delivery_' . hash('sha256', $request['key']);
    $operation = hash('sha256', $wpdb->options . ':' . $key);
    $operation_lock = 'grit-op-' . substr($operation, 0, 48);
    if (!lock_delivery($operation_lock)) {
        return delivery_error('grit_delivery_busy', 'Delivery is already being processed. Try again shortly.', 409);
    }
    $post_lock = $remote_id ? 'grit-post-' . substr(hash('sha256', $wpdb->posts . ':' . $remote_id), 0, 48) : '';
    try {
        if ($post_lock && !lock_delivery($post_lock)) {
            return delivery_error('grit_post_busy', 'Another update is in progress. Try again shortly.', 409);
        }
        try {
            return process_delivery($request, $key, $operation, $remote_id);
        } finally {
            if ($post_lock) {
                unlock_delivery($post_lock);
            }
        }
    } finally {
        unlock_delivery($operation_lock);
    }
}

function retire_delivery(\WP_REST_Request $request) {
    global $wpdb;
    $key = 'grit_delivery_' . hash('sha256', $request['key']);
    $operation = hash('sha256', $wpdb->options . ':' . $key);
    $lock = 'grit-op-' . substr($operation, 0, 48);
    if (!lock_delivery($lock)) {
        return delivery_error('grit_delivery_busy', 'The original delivery is still running.', 409);
    }
    try {
        $stored = get_option($key, '');
        $receipt = $stored ? json_decode($stored, true) : ['user' => get_current_user_id(), 'stage' => 'ready'];
        if (!is_array($receipt) || ($receipt['user'] ?? 0) !== get_current_user_id()) {
            return delivery_error('grit_conflict', 'The operation belongs to another account or could not be read.', 409);
        }
        $stage = $receipt['stage'] ?? 'legacy';
        if (isset($receipt['result']) || in_array($stage, ['post', 'legacy'], true)) {
            $id = absint($receipt['result']['id'] ?? find_operation_post($operation, 'post'));
            if (!$id || get_post_type($id) !== 'post') {
                return delivery_error('grit_uncertain_post', 'The original post could not be verified.', 409);
            }
            return ['post' => delivery_result($id)];
        }
        if (!in_array($stage, ['ready', 'media', 'retired'], true)) {
            return delivery_error('grit_uncertain', 'The original delivery state could not be verified.', 409);
        }
        if (!save_delivery_stage($key, $receipt, 'retired')) {
            return delivery_error('grit_storage', 'Could not retire the original delivery.', 503);
        }
        return ['retired' => true];
    } finally {
        unlock_delivery($lock);
    }
}

function process_delivery(\WP_REST_Request $request, string $key, string $operation, int $remote_id) {
    $data = $request->get_json_params();
    $post = $data['post'] ?? null;
    if (!is_array($post) || (!$remote_id && !in_array($post['status'] ?? '', ['draft', 'pending', 'future', 'publish'], true))) {
        return delivery_error('grit_invalid', 'Invalid post payload.', 400);
    }
    $digest = hash('sha256', $request->get_body());
    $receipt = get_option($key, '');
    $receipt = $receipt ? json_decode($receipt, true) : ['hash' => $digest, 'user' => get_current_user_id(), 'stage' => 'ready'];
    if (($receipt['stage'] ?? '') === 'retired') {
        return delivery_error('grit_conflict', 'This delivery was replaced.', 409);
    }
    if (!is_array($receipt) || ($receipt['hash'] ?? '') !== $digest || ($receipt['user'] ?? 0) !== get_current_user_id()) {
        return delivery_error('grit_conflict', 'The operation belongs to another account or payload.', 409);
    }
    if (isset($receipt['result'])) {
        return $receipt['result'];
    }
    $credit = $post['featured_credit'] ?? null;
    if ($credit !== null) {
        $media = $remote_id ? (int) get_post_thumbnail_id($remote_id) : 0;
        if (!$media || isset($data['image']) || !wp_attachment_is_image($media) || !current_user_can('edit_post', $media) ||
            !is_array($credit) || ($credit['id'] ?? null) !== $media || !is_string($credit['text'] ?? null)) {
            return delivery_error('grit_credit', 'Cannot edit this featured image caption.', 403);
        }
        $credit['text'] = wp_kses($credit['text'], ['a'=>['href'=>true], 'em'=>[], 'strong'=>[]], ['http','https']);
        if (!credit_matches($credit)) return delivery_error('grit_remote_changed', 'The image credit changed. Reload the article.', 409);
    }
    $stage = $receipt['stage'] ?? 'legacy';
    if ($stage === 'post' || $stage === 'legacy') {
        $created = $remote_id && get_post_meta($remote_id, '_grit_operation', true) === $operation ?
            $remote_id : ($remote_id ? 0 : find_operation_post($operation, 'post'));
        if (!$created) {
            return delivery_error('grit_uncertain_post', 'The prior write could not be verified. Check the destination before sending a new operation.', 409);
        }
        return save_delivery_result($key, $receipt, $created, $credit);
    }
    if (!delivery_version_matches($remote_id, $data['version'] ?? '')) {
        return delivery_error('grit_remote_changed', 'The destination post changed. Review its current content before sending an edit.', 409);
    }

    $search = \GritDailyArticleSearch\fields($post, $remote_id > 0);
    if (is_wp_error($search)) {
        return delivery_error('grit_search_settings', $search->get_error_message(), 400);
    }
    $description = sanitize_text_field($post['seo_description'] ?? '');
    $seo_key = seo_description_key();
    if (array_key_exists('seo_description', $post) && !$seo_key) {
        return delivery_error('grit_seo', 'Yoast SEO or Rank Math is required for a meta description.', 400);
    }
    $allowed = $remote_id ? ['title', 'content', 'status', 'date_gmt', 'author', 'slug', 'categories', 'tag_names'] : ['title', 'content', 'excerpt', 'slug', 'status',
        'date_gmt', 'categories', 'tags', 'author', 'featured_media', 'category_names', 'tag_names'];
    $fields = array_intersect_key($post, array_flip($allowed));
    if ($remote_id && isset($fields['categories'])) {
        if (!is_array($fields['categories']) || !current_user_can(get_taxonomy('category')->cap->assign_terms)) {
            return delivery_error('grit_assign_terms', 'Cannot assign categories.', 403);
        }
        foreach ($fields['categories'] as $category) {
            if (!is_int($category) || $category < 1 || !term_exists($category, 'category')) {
                return delivery_error('grit_unknown_category', 'Refresh the article and select an existing category.', 400);
            }
        }
    }
    if ($remote_id && array_key_exists('author', $fields)) {
        $author = $fields['author'];
        if (!is_int($author) || $author < 1 || !get_userdata($author) ||
            (is_multisite() && !is_user_member_of_blog($author))) {
            return delivery_stage_error(delivery_error('rest_invalid_author', 'Choose a valid destination author.', 400), 'post');
        }
    }
    if (array_key_exists('status', $fields)) {
        if (!in_array($fields['status'], ['draft', 'pending', 'future', 'publish'], true)) {
            return delivery_error('grit_invalid', 'Choose a valid post status.', 400);
        }
        if ($fields['status'] === 'future') {
            $date = $fields['date_gmt'] ?? '';
            $time = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $date, new \DateTimeZone('UTC')) : false;
            if (!$time || $time->format('Y-m-d\TH:i:s') !== $date || $time->getTimestamp() < time() + MINUTE_IN_SECONDS) {
                return delivery_error('grit_invalid_date', 'The scheduled UTC time must still be at least one minute in the future.', 400);
            }
        } elseif ($fields['status'] === 'publish' && isset($fields['date_gmt']) &&
            (!$remote_id || in_array(get_post_status($remote_id), ['pending','draft','publish','future'], true))) {
            $date = $fields['date_gmt'];
            $time = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $date, new \DateTimeZone('UTC')) : false;
            if (!$time || $time->format('Y-m-d\TH:i:s') !== $date || $time->getTimestamp() >= time()) {
                return delivery_error('grit_invalid_date', 'Backdating requires a valid past UTC time.', 400);
            }
        } else {
            unset($fields['date_gmt']);
            if ($remote_id && $fields['status'] === 'publish' && strtotime(get_post_field('post_date_gmt', $remote_id) . ' UTC') > time()) {
                $fields['date_gmt'] = gmdate('Y-m-d\TH:i:s');
            }
        }
    } else {
        unset($fields['date_gmt']);
    }
    if (isset($fields['content']) && is_string($fields['content'])) {
        $content = render_inline_media($fields['content'], (array) ($data['inline_refs'] ?? []),
            sanitize_text_field($data['inline_caption'] ?? ''), (array) ($data['inline_credits'] ?? []));
        if (is_wp_error($content)) {
            return delivery_stage_error($content, 'images');
        }
        $fields['content'] = $content;
    }
    $write = new \WP_REST_Request('POST', '/wp/v2/posts' . ($remote_id ? '/' . $remote_id : ''));
    if ($remote_id) {
        $write->set_url_params(['id' => $remote_id]);
    }
    $write->set_body_params($fields);
    if (!$remote_id) {
        $permission = (new \WP_REST_Posts_Controller('post'))->create_item_permissions_check($write);
        if (is_wp_error($permission)) {
            return delivery_stage_error($permission, 'post');
        }
    }
    $fields = apply_named_terms($fields);
    if (is_wp_error($fields)) {
        return delivery_stage_error($fields, 'terms');
    }

    if (isset($data['image']) && is_array($data['image'])) {
        $attachment = operation_attachment($data['image'], $key, $receipt, $operation);
        if (is_wp_error($attachment)) {
            return delivery_stage_error($attachment, 'images');
        }
        $fields['featured_media'] = $attachment;
    }
    if (isset($data['document_media'])) {
        $document = $data['document_media'];
        if (!is_array($document) || !isset($fields['content'])) {
            return delivery_error('grit_docx_image', 'Invalid embedded Word images.', 400);
        }
        $fields = apply_document_media($fields, $document, $key, $receipt, $operation);
        if (is_wp_error($fields)) {
            return delivery_stage_error($fields, 'images');
        }
    }
    if (!delivery_version_matches($remote_id, $data['version'] ?? '')) {
        return delivery_error('grit_remote_changed', 'The destination post changed. Review it before sending an edit.', 409);
    }

    // Media uploads can consume the lead time after initial validation.
    if (($fields['status'] ?? '') === 'future' && strtotime($fields['date_gmt'] . ' UTC') <= time() + MINUTE_IN_SECONDS) {
        return delivery_error('grit_invalid_date', 'The scheduled time is too close after processing media. Choose a later UTC time.', 400);
    }
    if (!save_delivery_stage($key, $receipt, 'post')) {
        return delivery_error('grit_storage', 'Could not save the delivery state.', 503);
    }
    unset($fields['category_names'], $fields['tag_names']);
    $write->set_body_params($fields);
    $meta = ['_grit_operation' => $operation];
    if (isset($search['indexing'])) {
        $meta[INDEXING_META] = $search['indexing'] === 'noindex' ? 'noindex' : '';
    }
    if (isset($search['canonical_url'])) {
        $meta[CANONICAL_META] = $search['canonical_url'];
    }
    if (array_key_exists('seo_description', $post)) {
        $meta[$seo_key] = $description;
    }
    $response = rest_write_with_meta($write, 'post', $meta);
    if ($response->is_error()) {
        $error = $response->as_error();
        // Core rejected these requests before writing the post.
        if (in_array($error->get_error_code(), ['rest_invalid_param', 'rest_cannot_edit', 'rest_cannot_publish',
            'rest_cannot_create', 'rest_invalid_author', 'rest_invalid_date', 'rest_post_invalid_id',
            'rest_cannot_assign_term'], true)) {
            save_delivery_stage($key, $receipt, 'ready');
        }
        return delivery_stage_error($error, 'post');
    }
    $id = (int) $response->get_data()['id'];
    if (!$remote_id && in_array($fields['status'], ['publish', 'future'], true)) {
        retry_initial_draft_status($id, $fields, $operation);
        // Retry only this operation's new draft, preserving its original UTC date.
        if ($request->get_param('campaign') && get_post_status($id) === 'draft') {
            retry_initial_draft_status($id, $fields, $operation);
        }
    }
    return save_delivery_result($key, $receipt, $id, $credit);
}

function retry_initial_draft_status(int $id, array $fields, string $operation): void {
    global $wpdb;
    $lock = 'grit-post-' . substr(hash('sha256', $wpdb->posts . ':' . $id), 0, 48);
    if (!lock_delivery($lock)) {
        return;
    }
    try {
        clean_post_cache($id);
        if (get_post_status($id) !== 'draft' || get_post_meta($id, '_grit_operation', true) !== $operation) {
            return;
        }
        $status = ['status' => $fields['status']];
        if ($status['status'] === 'future') {
            if (strtotime($fields['date_gmt'] . ' UTC') <= time() + MINUTE_IN_SECONDS) {
                return;
            }
            $status['date_gmt'] = $fields['date_gmt'];
        }

        if ($status['status'] === 'publish' && isset($fields['date_gmt'])) {
            $status['date_gmt'] = $fields['date_gmt'];
        }
        // Some sites save new REST posts as drafts. Use the normal REST update path
        // once so WordPress still enforces permissions and editorial workflow rules.
        $update = new \WP_REST_Request('POST', '/wp/v2/posts/' . $id);
        $update->set_url_params(['id' => $id]);
        $update->set_body_params($status);
        rest_write_with_meta($update, 'post', ['_grit_operation' => $operation]);
    } finally {
        unlock_delivery($lock);
    }
}

function delivery_version_matches(int $id, $version): bool {
    return !$id || (get_post_type($id) === 'post' && is_string($version) &&
        hash_equals(delivery_snapshot($id)['version'], $version));
}

function store_delivery_receipt(string $key, array $receipt): bool {
    $encoded = wp_json_encode($receipt);
    return update_option($key, $encoded, false) || get_option($key) === $encoded;
}

function save_delivery_stage(string $key, array &$receipt, string $stage): bool {
    $receipt['stage'] = $stage;
    return store_delivery_receipt($key, $receipt);
}

function credit_matches(array $credit): bool {
    $current = (string) get_post_field('post_excerpt', $credit['id'], 'raw');
    return $current === $credit['text'] || hash('sha256', $current) === ($credit['previous'] ?? '');
}

function save_delivery_result(string $key, array $receipt, int $id, ?array $credit = null) {
    // A resumed operation may already have written the post or the attachment.
    if ($credit !== null) {
        $media = $credit['id'];
        if ($media !== (int) get_post_thumbnail_id($id) || !credit_matches($credit)) {
            return delivery_error('grit_remote_changed', 'Post saved but the featured image changed. Review its caption.', 409);
        }
        if (get_post_field('post_excerpt', $media, 'raw') !== $credit['text']) {
            $saved = wp_update_post(wp_slash(['ID'=>$media, 'post_excerpt'=>$credit['text']]), true);
            if (is_wp_error($saved) || !$saved) return delivery_error('grit_credit', 'Post saved but the caption failed.', 500);
        }
    }
    $receipt['result'] = delivery_result($id);
    store_delivery_receipt($key, $receipt);
    return $receipt['result'];
}

function operation_attachment(array $image, string $key, array &$receipt, string $operation, string $slot = 'attachment') {
    if (!empty($receipt[$slot])) {
        $attachment = (int) $receipt[$slot];
        return get_post_type($attachment) === 'attachment' ? $attachment :
            delivery_error('grit_uncertain_media', 'The attachment previously uploaded for this operation was removed.', 409);
    }
    if ($receipt['stage'] === 'media') {
        if (($receipt['media_slot'] ?? 'attachment') !== $slot) {
            return delivery_error('grit_uncertain_media', 'Could not verify an earlier image upload.', 409);
        }
        $attachment = find_operation_post($operation, 'attachment');
        if (!$attachment) {
            return delivery_error('grit_uncertain_media', 'Could not verify the previous image upload.', 409);
        }
    } else {
        if (!current_user_can('upload_files')) {
            return delivery_error('grit_upload_permission', 'The publishing account cannot upload images.', 403);
        }
        $binary = is_string($image['bytes'] ?? null) ? base64_decode($image['bytes'], true) : false;
        $name = sanitize_file_name($image['name'] ?? '');
        if (!$binary || strlen($binary) > 5 * MB_IN_BYTES || !$name) {
            return delivery_error('grit_image', 'Invalid image or image exceeds 5 MB.', 400);
        }
        $receipt['media_slot'] = $slot;
        if (!save_delivery_stage($key, $receipt, 'media')) {
            return delivery_error('grit_storage', 'Could not save the image upload state.', 503);
        }
        $upload = new \WP_REST_Request('POST', '/wp/v2/media');
        $upload->set_header('Content-Disposition', 'attachment; filename="' . $name . '"');
        $upload->set_header('Content-Type', sanitize_mime_type($image['mime'] ?? ''));
        $upload->set_body($binary);
        $params = [];
        if (isset($image['alt'])) {
            $params['alt_text'] = sanitize_text_field($image['alt']);
        }
        if (isset($image['caption'])) {
            $params['caption'] = !empty($image['caption_html']) ? document_caption_markup($image) : sanitize_text_field($image['caption']);
        }
        $upload->set_body_params($params);
        $result = rest_write_with_meta($upload, 'attachment', ['_grit_operation' => $operation]);
        if ($result->is_error()) {
            $error = $result->as_error();
            // These core upload checks fail before an attachment is inserted.
            if (in_array($error->get_error_code(), [
                'rest_upload_no_data', 'rest_upload_no_content_type', 'rest_upload_no_content_disposition',
                'rest_upload_invalid_disposition', 'rest_upload_hash_mismatch', 'rest_upload_file_error',
                'rest_upload_sideload_error', 'rest_upload_limited_space', 'rest_upload_file_too_big',
                'rest_upload_user_quota_exceeded',
            ], true)) {
                unset($receipt['media_slot']);
                save_delivery_stage($key, $receipt, 'ready');
            }
            return $error;
        }
        $attachment = (int) $result->get_data()['id'];
    }
    $receipt[$slot] = $attachment;
    unset($receipt['media_slot']);
    if (!save_delivery_stage($key, $receipt, 'ready')) {
        return delivery_error('grit_storage', 'Could not save the uploaded attachment ID.', 503);
    }
    return $attachment;
}

function document_caption_markup(array $image): string {
    $html = $image['caption_html'] ?? '';
    return is_string($html) && $html !== ''
        ? wp_kses($html, ['a' => ['href' => true], 'em' => [], 'strong' => []])
        : esc_html(sanitize_text_field($image['caption'] ?? ''));
}

function apply_document_media(array $post, array $document, string $key, array &$receipt, string $operation) {
    $assets = $document['assets'] ?? [];
    $featured = $document['featured'] ?? '';
    if (!is_array($assets) || count($assets) > 25 || !is_string($featured) ||
        ($featured !== '' && !isset($assets[$featured]))) {
        return delivery_error('grit_docx_image', 'Invalid embedded Word image references.', 400);
    }
    $total = 0;
    foreach ($assets as $slot => $image) {
        if (!is_string($slot) || !preg_match('/^doc-(?:[1-9]|1[0-9]|2[0-5])$/D', $slot) || !is_array($image) ||
            !is_string($image['bytes'] ?? null) || !in_array($image['mime'] ?? '', inline_image_mimes(), true)) {
            return delivery_error('grit_docx_image', 'Invalid embedded Word image.', 400);
        }
        $total += strlen($image['bytes']);
    }
    if ($total > 4 * (int) ceil(15 * MB_IN_BYTES / 3) + 4 * count($assets)) {
        return delivery_error('grit_docx_image', 'Embedded Word images exceed the 15 MB limit.', 400);
    }

    $tags = new \WP_HTML_Tag_Processor($post['content']);
    $used = $featured ? [$featured => true] : [];
    while ($tags->next_tag('IMG')) {
        $slot = $tags->get_attribute('data-grit-doc-image');
        if ($slot !== null) {
            if (!is_string($slot) || !isset($assets[$slot])) {
                return delivery_error('grit_docx_image', 'An embedded Word image is missing.', 400);
            }
            $used[$slot] = true;
        }
    }

    $attachments = [];
    foreach (array_intersect_key($assets, $used) as $slot => $image) {
        $id = operation_attachment($image, $key, $receipt, hash('sha256', $operation . ':' . $slot), $slot);
        if (is_wp_error($id)) {
            return $id;
        }
        $attachments[$slot] = $id;
    }
    if ($featured) {
        $post['featured_media'] = $attachments[$featured];
    }
    $credits = [];
    foreach (array_intersect_key($assets, $used) as $slot => $image) {
        if (empty($image['body_caption']) && !empty($image['caption'])) {
            $credits[$attachments[$slot]] = document_caption_markup($image);
        }
    }
    $tags = new \WP_HTML_Tag_Processor($post['content']);
    while ($tags->next_tag('IMG')) {
        $slot = $tags->get_attribute('data-grit-doc-image');
        if (!is_string($slot) || !isset($attachments[$slot])) {
            continue;
        }
        $id = $attachments[$slot];
        $url = wp_get_attachment_url($id);
        if (!$url) {
            return delivery_error('grit_docx_image', 'A Word image is unavailable in the destination Media Library.', 400);
        }
        $tags->set_attribute('src', $url);
        $tags->add_class('wp-image-' . $id);
        $tags->remove_attribute('data-grit-doc-image');
        $tags->remove_attribute('srcset');
        $tags->remove_attribute('sizes');
    }
    $post['content'] = apply_attachment_captions($tags->get_updated_html(), $credits, formatted: true);
    return $post;
}

function resize_article_upload(array $upload): array {
    $path = $upload['file'] ?? '';
    if (!$path || !in_array($upload['type'] ?? '', inline_image_mimes(), true)) {
        return $upload;
    }
    $size = wp_getimagesize($path);
    if (!$size || max($size[0], $size[1]) <= 1500) {
        return $upload;
    }

    // Work on the new upload before WordPress generates attachment metadata and thumbnails.
    $editor = wp_get_image_editor($path);
    if (!is_wp_error($editor) && !is_wp_error($editor->maybe_exif_rotate()) &&
        !is_wp_error($editor->resize(1500, 1500, false))) {
        $saved = $editor->save($path, $upload['type']);
        if (!is_wp_error($saved) && $saved['path'] === $path && max($saved['width'], $saved['height']) <= 1500) {
            clearstatcache(true, $path);
            return $upload;
        }
    }
    wp_delete_file($path);
    return ['error' => 'The outlet could not resize this article image to 1500 pixels.'];
}

function rest_write_with_meta(\WP_REST_Request $write, string $type, array $meta): \WP_REST_Response {
    $hook = 'rest_pre_insert_' . $type;
    $schedule = $type === 'post' && $write->get_param('status') === 'future';
    if ($schedule) {
        // Core converts future to publish inside the final minute. Fail closed even
        // when a filter changes the date or status after the REST permission check.
        $utc = str_replace('T', ' ', $write->get_param('date_gmt'));
        $guard = static function ($data, $postarr) use ($meta, $utc) {
            if ($data['post_type'] !== 'post' || empty($meta['_grit_operation']) ||
                ($postarr['meta_input']['_grit_operation'] ?? '') !== $meta['_grit_operation']) return $data;
            if ($data['post_status'] === 'publish' || ($data['post_status'] === 'future' &&
                ($data['post_date_gmt'] !== $utc || strtotime($utc . ' UTC') <= time() + MINUTE_IN_SECONDS))) {
                $data['post_status'] = 'draft';
            }
            return $data;
        };
        add_filter('wp_insert_post_data', $guard, PHP_INT_MAX, 2);
    }
    $prepare = static function ($prepared, $request) use ($write, $meta) {
        if ($request === $write && !is_wp_error($prepared)) {
            $prepared->meta_input = $meta + (array) ($prepared->meta_input ?? []);
        }
        return $prepared;
    };
    add_filter($hook, $prepare, 10, 2);
    $resize = __NAMESPACE__ . '\resize_article_upload';
    if ($type === 'attachment') {
        add_filter('wp_handle_upload', $resize);
    }
    try {
        return rest_do_request($write);
    } finally {
        if ($type === 'attachment') {
            remove_filter('wp_handle_upload', $resize);
        }
        if ($schedule) remove_filter('wp_insert_post_data', $guard, PHP_INT_MAX);
        remove_filter($hook, $prepare, 10);
    }
}
