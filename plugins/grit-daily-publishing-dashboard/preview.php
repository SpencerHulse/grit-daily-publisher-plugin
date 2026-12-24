<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('wp_ajax_grit_article_preview', __NAMESPACE__ . '\article_preview_ajax');

function article_preview_dialog(): void {
    printf('<dialog class="grit-preview" aria-labelledby="grit-preview-title" data-grit-preview-dialog data-nonce="%s">
        <div class="grit-preview-header"><div><h2 id="grit-preview-title">Article preview</h2>
        <p>Destination themes may display the article differently.</p></div><button class="button" type="button" data-grit-preview-close autofocus>Close</button></div>
        <p role="status" data-grit-preview-status></p><iframe title="Article content preview" sandbox="allow-same-origin" hidden></iframe></dialog>',
        esc_attr(wp_create_nonce('grit_article_preview')));
}

function preview_image_url(array $asset): string {
    $type = $asset['mime'] ?? '';
    if (!in_array($type, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true) || empty($asset['bytes'])) {
        return '';
    }
    return 'data:' . $type . ';base64,' . $asset['bytes'];
}

function article_preview_ajax(): void {
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access is required.', 403);
    }
    check_ajax_referer('grit_article_preview', 'nonce');

    $id = absint(input('record'));
    $title = sanitize_text_field(input('title'));
    $body = input('body');
    $caption = sanitize_text_field(input('caption'));
    $doc = ['assets' => [], 'featured' => ''];
    if (strlen($body) > ($id ? BATCH_BODY_LIMIT : MB_IN_BYTES)) {
        wp_send_json_error('The article body exceeds the preview size limit.', 400);
    }

    if ($id) {
        $record = get_post($id);
        if (!$record || $record->post_type !== 'grit_submission' || $record->post_status !== 'draft' ||
            (int) $record->post_author !== get_current_user_id()) {
            wp_send_json_error('This imported draft is unavailable.', 404);
        }
        $source = get_post_meta($id, '_grit_batch_source', true);
        if (!is_array($source)) {
            wp_send_json_error('This imported draft is unavailable.', 404);
        }
        if (!empty($source['images'])) {
            $doc = read_stored_docx($source);
        }
        $body = clean_batch_document_markup($body);
    } else {
        $file = batch_upload('preview_document', 0, SOURCE_DOCUMENT_LIMIT);
        if (is_wp_error($file)) {
            wp_send_json_error($file->get_error_message(), 400);
        }
        if ($file) {
            if (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) === 'docx') {
                $doc = read_docx($file['path'], capture_captions: true);
                if (!is_wp_error($doc)) {
                    [$heading, $body] = split_word_article($doc['body']);
                    $title = $title ?: $heading;
                }
            } elseif ($body === '') {
                $article = batch_document($file);
                if (is_wp_error($article)) {
                    wp_send_json_error($article->get_error_message(), 400);
                }
                $title = $title ?: $article['title'];
                $body = $article['body'];
            }
        }
    }
    if (is_wp_error($doc)) {
        wp_send_json_error($doc->get_error_message(), 400);
    }

    $upload = batch_upload('preview_image', 0, SOURCE_IMAGE_LIMIT);
    $replacement = is_wp_error($upload) ? $upload : image_asset($upload);
    if (is_wp_error($replacement)) {
        wp_send_json_error($replacement->get_error_message(), 400);
    }
    $featured = $replacement ?: ($doc['assets'][$doc['featured']] ?? []);
    if (input('featured_only') === '1') {
        wp_send_json_success(['image' => preview_image_url($featured)]);
    }
    $captions = batch_image_captions(wp_unslash($_POST['image_captions'] ?? []));
    $featured_caption = $replacement ? sanitize_text_field(input('replacement_caption')) : ($captions[$doc['featured']] ?? '');
    $featured_caption = $featured_caption ?: ($featured['caption'] ?? $caption);
    $image = preview_image_url($featured);
    $credits = [];
    foreach ($doc['assets'] as $key => $asset) {
        $value = $captions[$key] ?? $asset['caption'] ?? $caption;
        $credits[$key] = ['text' => $value, 'html' => edited_caption_html($asset, $value)];
    }
    if ($replacement) {
        $credits['replacement'] = ['text' => $featured_caption, 'html' => esc_html($featured_caption)];
    }
    $body = strip_repeated_title(normalize_article(mark_inline_images($body)), $title) . article_closing(input('closing'));
    $outlet = input('outlet');
    if (preg_match('/^[a-f0-9]{64}$/D',$outlet)) $body = library_scope_links($body,$outlet);
    $tags = new \WP_HTML_Tag_Processor(article_embeds($body));
    while ($tags->next_tag()) {
        if ($tags->get_tag() === 'A') {
            $target = $tags->get_attribute('href');
            if (is_string($target) && $target !== '') {
                $tags->set_attribute('title', $target);
            }
            $tags->remove_attribute('href');
        }
        if ($tags->get_tag() !== 'IMG') {
            continue;
        }
        $key = $tags->get_attribute('data-grit-doc-image');
        if (is_string($key) && isset($doc['assets'][$key])) {
            $tags->set_attribute('src', preview_image_url($doc['assets'][$key]));
        }
    }
    wp_send_json_success([
        'title' => $title, 'html' => $tags->get_updated_html(), 'image' => $image,
        'credits' => $credits, 'featuredKey' => $replacement ? 'replacement' : $doc['featured'],
    ]);
}

function featured_preview(int $record = 0, string $destination = '', int $media = 0, string $saved = ''): void {
    $nonce = $media ? "grit_featured_media_$destination:$media" : 'grit_article_preview';
    printf('<figure class="grit-featured-preview" data-record="%d" data-destination="%s" data-media="%d" data-saved="%s" data-nonce="%s">
        <figcaption><strong>Featured image</strong><span role="status"></span></figcaption></figure>',
        $record, esc_attr($destination), $media, esc_attr($saved), esc_attr(wp_create_nonce($nonce)));
}

add_action('wp_ajax_grit_featured_media', static function () {
    $destination = sanitize_key(input('destination'));
    $media = absint(input('media'));
    check_ajax_referer("grit_featured_media_$destination:$media", 'nonce');
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access required.', 403);
    }
    $site = sites()[$destination] ?? null;
    if (!$site || !$media) {
        wp_send_json_error('Destination unavailable.', 404);
    }
    $result = request($site, 'media/' . $media, query: ['_fields' => 'source_url'], namespace: 'wp/v2', timeout: 12);
    $url = is_wp_error($result) ? '' : esc_url_raw($result['source_url'] ?? '', ['https']);
    if (!$url || wp_parse_url($url, PHP_URL_SCHEME) !== 'https') {
        wp_send_json_error('Preview unavailable.', 404);
    }
    wp_send_json_success(['image' => $url]);
});
