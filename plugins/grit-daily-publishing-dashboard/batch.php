<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const BATCH_LIMIT = 10;
const BATCH_BODY_LIMIT = 256 * 1024;

add_action('admin_post_grit_import_batch', __NAMESPACE__ . '\import_batch');
add_action('admin_post_grit_queue_batch', __NAMESPACE__ . '\queue_batch');

function batch_drafts(): array {
    return get_posts([
        'post_type' => 'grit_submission', 'post_status' => 'draft', 'author' => get_current_user_id(),
        'update_post_meta_cache'=>false, 'update_post_term_cache'=>false,
        'meta_key' => '_grit_batch_source', 'numberposts' => BATCH_LIMIT, 'order' => 'ASC',
    ]);
}

function batch_upload(string $field, int $index, int $limit) {
    $file = $_FILES[$field] ?? [];
    $error = $file['error'][$index] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $path = $file['tmp_name'][$index] ?? '';
    if ($error !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path) || filesize($path) > $limit) {
        return new \WP_Error('grit_upload', 'The file exceeded the upload limit or did not finish uploading.');
    }
    $bytes = file_get_contents($path);
    if ($bytes === false || $bytes === '') {
        return new \WP_Error('grit_upload', 'The uploaded file is empty or unreadable.');
    }
    return ['name' => sanitize_file_name($file['name'][$index] ?? ''), 'path' => $path, 'bytes' => $bytes];
}

function caption_next_line_field(): void {
    echo '<p><label class="grit-check"><input type="checkbox" name="caption_next_line" value="1">
        Use the first text paragraph below each image as its caption</label></p>';
}

function batch_document(array $file, bool $caption_next_line = false) {
    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($extension === 'docx') {
        $doc = read_docx($file['path'], capture_captions: true, caption_mode: $caption_next_line ? 2 : 1);
        if (is_wp_error($doc)) {
            return $doc;
        }
        [$title, $source] = split_word_article($doc['body']);
    } elseif ($extension === 'txt' && !str_contains($file['bytes'], chr(0)) && preg_match('//u', $file['bytes'])) {
        [$title, $source] = split_text_article($file['bytes']);
    } else {
        $source = new \WP_Error('grit_document', 'Choose a Word .docx file or a UTF-8 .txt file.');
    }
    if (is_wp_error($source)) {
        return $source;
    }
    if ($title === '') {
        return new \WP_Error('grit_document', 'Put the article title on the first text line of the document.');
    }
    $body = normalize_article(clean_batch_document_markup($source));
    if (trim(wp_strip_all_tags($body)) === '' || strlen($body) > BATCH_BODY_LIMIT) {
        return new \WP_Error('grit_document', 'The article body is empty or exceeds 256 KB of imported text.');
    }
    return ['title' => $title, 'body' => $body, 'images' => count($doc['assets'] ?? []),
        'image_labels' => batch_image_labels($doc ?? [])];
}

function batch_image_labels(array $doc): array {
    $labels = [];
    foreach ($doc['assets'] ?? [] as $key => $asset) {
        $labels[$key] = [
            'featured' => $key === $doc['featured'],
            'label' => $asset['alt'] ?: $asset['name'],
            'caption' => $asset['caption'] ?? '',
        ];
    }
    return $labels;
}

function batch_image_captions($input): array {
    $captions = [];
    foreach (is_array($input) ? $input : [] as $key => $caption) {
        if (preg_match('/^doc-(?:[1-9]|1[0-9]|2[0-5])$/D', (string) $key) && is_string($caption) &&
            ($caption = sanitize_text_field($caption)) !== '') {
            $captions[$key] = $caption;
        }
    }
    return $captions;
}

function save_batch_document(array $file, string $google_id = '', bool $caption_next_line = false, array $fields = [], bool $queue = false) {
    $document = batch_document($file, $caption_next_line);
    if (is_wp_error($document)) {
        return $document;
    }
    $user = get_current_user_id();
    $lock = $fields ? 'grit_sheet_doc_' . hash('sha256', $google_id) : 'grit_batch_import_' . $user;
    if (!add_option($lock, '1', '', false)) {
        return new \WP_Error('grit_import_busy', 'Another import is saving. Try again shortly.');
    }
    try {
        $source = [
            'name' => $file['name'], 'bytes' => base64_encode($file['bytes']), 'images' => $document['images'], 'image_labels' => $document['image_labels'],
            'docx_layout' => 5, 'docx_captions' => true, 'caption_next_line' => $caption_next_line,
        ];
        $meta = ['_grit_origin'=>hash('sha256', $google_id ?: $file['bytes'])];
        if ($fields) {
            if ($queue && !$document['images']) {
                return new \WP_Error('grit_image', 'No embedded image. Import for review to add one.');
            }
            $fields['title'] = $fields['title'] ?: $document['title'];
            $fields['slug'] = $fields['slug'] ?: sanitize_title($fields['title']);
            $meta['_grit_batch_review'] = wp_slash($fields);
            $meta['_grit_sheet_defaults'] = wp_slash($fields['sheet_timing'] + ['category' => $fields['sheet_category'], 'sheet_author' => $fields['sheet_author']]);
        }
        if ($google_id !== '') {
            $hash = hash('sha256', $google_id);
            if ($fields && isset(sheet_known_documents()[$hash])) {
                return new \WP_Error('grit_google_duplicate', 'Google Doc already imported or submitted.');
            }
            $existing = get_posts([
                'post_type' => 'grit_submission', 'post_status' => 'draft', 'author' => $user,
                'meta_key' => '_grit_google_document', 'meta_value' => $hash,
                'numberposts' => 1, 'fields' => 'ids',
            ]);
            if ($existing) {
                return new \WP_Error('grit_google_duplicate', 'This Google Doc is already awaiting review.');
            }
            $source['name'] = (sanitize_title($document['title']) ?: 'google-doc') . '.docx';
            $meta['_grit_google_document'] = $hash;
            if (!$fields) $source['google_url'] = 'https://docs.google.com/document/d/' . $google_id . '/edit';
        }
        if (!$queue && count(batch_drafts()) >= BATCH_LIMIT) {
            return new \WP_Error('grit_import_limit', 'There are already 10 articles awaiting review.');
        }
        $meta['_grit_review_info'] = wp_slash(array_intersect_key($source, array_flip(['name','images','image_labels'])));
        $meta['_grit_batch_source'] = $source;
        $record = wp_insert_post([
            'post_type' => 'grit_submission', 'post_status' => 'draft', 'post_author' => $user,
            'post_title' => wp_slash($document['title']), 'post_content' => wp_slash($document['body']),
            'meta_input' => $meta,
        ], true);
        if ($fields && is_int($record) && $record && (get_post_meta($record, '_grit_batch_review', true) !== $fields ||
            get_post_meta($record, '_grit_google_document', true) !== $hash || !get_post_meta($record, '_grit_batch_source', true))) {
            wp_delete_post($record, true);
            return new \WP_Error('grit_sheet_storage', 'Could not verify the saved spreadsheet draft.');
        }
        return $record;
    } finally {
        delete_option($lock);
    }
}

function import_batch(): void {
    authorize('grit_import_batch');
    $names = $_FILES['documents']['name'] ?? [];
    if (!is_array($names) || !$names || count($names) > BATCH_LIMIT - count(batch_drafts())) {
        finish('batch', 'Choose documents within the limit of 10 articles awaiting review.');
    }
    $imported = 0;
    $errors = [];
    foreach (array_keys($names) as $index) {
        $file = batch_upload('documents', (int) $index, SOURCE_DOCUMENT_LIMIT);
        $record = is_array($file) ? save_batch_document($file, caption_next_line: input('caption_next_line') === '1') : $file;
        if (!is_int($record)) {
            $errors[] = sanitize_file_name($names[$index]) . ': ' .
                (is_wp_error($record) ? $record->get_error_message() : 'No file received.');
            continue;
        }
        $imported++;
    }
    finish('batch', sprintf('%d document(s) ready for review. ', $imported) . implode(' ', $errors));
}

function batch_destination_values(array $fields, array $sites): array {
    if (isset($fields['destinations']) && is_array($fields['destinations'])) {
        return $fields['destinations'];
    }
    $account = $fields['account'] ?? '';
    if (!is_string($account) || !isset($sites[$account])) {
        return [];
    }
    // Older review drafts used one account and stored its options at article level.
    $group = site_group($sites[$account]['url']);
    return [$group => array_intersect_key($fields, array_flip(['account', 'meta', 'tags', 'author', 'categories', 'status', 'date']))];
}

function article_destination_defaults(array $outlet, array $article): array {
    foreach (['meta', 'tags'] as $field) {
        if (!is_string($outlet[$field] ?? null) || trim($outlet[$field]) === '') {
            $outlet[$field] = is_string($article[$field] ?? null) ? $article[$field] : '';
        }
    }
    return $outlet;
}

function batch_queue_article(\WP_Post $record, array $fields, array $sites, bool $controlled = false, string $token = '') {
    $id = $record->ID;
    $title = sanitize_text_field($fields['title'] ?? '');
    $body = $fields['body'] ?? '';
    if (!$title || !is_string($fields['slug'] ?? '') || !is_string($body) || strlen($body) > BATCH_BODY_LIMIT || trim(wp_strip_all_tags($body)) === '') {
        return new \WP_Error('grit_batch', 'Enter a title and an article body under 256 KB.');
    }
    $content = normalize_article(mark_inline_images(clean_batch_document_markup($body)));
    if (trim(wp_strip_all_tags($content)) === '') {
        return new \WP_Error('grit_batch', 'The article body is empty after formatting cleanup.');
    }
    $jobs = [];
    $closing = article_closing($fields['closing'] ?? '');
    $selection = batch_destination_values($fields, $sites);
    foreach (destination_groups($sites) as $group => $accounts) {
        $options = $selection[$group] ?? [];
        $account = is_array($options) ? ($options['account'] ?? '') : '';
        if ($account === '' && empty($options['include'])) {
            continue;
        }
        if (!is_string($account) || !isset($accounts[$account])) {
            return new \WP_Error('grit_batch', 'Choose a publishing account for each selected outlet.');
        }
        $job = delivery_job($accounts[$account], article_destination_defaults($options, $fields), $title, $content, initial_slug: $fields['slug'] ?? '', closing: $closing, stored_utc: empty($options['eastern']));
        if (is_wp_error($job)) {
            return $job;
        }
        if ($controlled) {
            $job['state'] = 'Waiting';
            $job['campaign'] = true;
            $job['detail'] = 'Waiting for release in Campaigns.';
        } elseif ($token !== '') {
            $job = paced_job($job, $token);
        }
        $job['origin'] = get_post_meta($id, '_grit_origin', true) ?: get_post_meta($id, '_grit_google_document', true);
        $job['publication_log'] = !$controlled && ($fields['publication_log'] ?? '') === '1' &&
            log_submissions() && !metadata_exists('post', $id, '_grit_sheet_defaults');
        $refs = destination_inline_refs($job['post']['content'], $account, (string)($fields['inline_refs'] ?? ''));
        if (is_wp_error($refs)) return $refs;
        if ($refs) {
            $job['inline_refs'] = $refs;
            $credits = array_intersect_key((array)($fields['inline_credits'] ?? []), $refs);
            $job['inline_credits'] = array_filter(array_map('sanitize_text_field', $credits), 'strlen');
        }
        $jobs[$account] = $job;
    }
    if (!$jobs) {
        return new \WP_Error('grit_batch', 'Choose at least one connected destination.');
    }
    $image = batch_upload('images', $id, SOURCE_IMAGE_LIMIT);
    $asset = is_wp_error($image) ? $image : image_asset($image);
    if (is_wp_error($asset)) {
        return $asset;
    }
    $caption = sanitize_text_field($fields['image_caption'] ?? '');
    $captions = batch_image_captions($fields['image_captions'] ?? []);
    $replacement_caption = sanitize_text_field($fields['replacement_caption'] ?? '') ?: $caption;
    if ($asset && $replacement_caption !== '') {
        $asset['caption'] = $replacement_caption;
    }
    $lock = 'grit_batch_queue_' . $id;
    if (!add_option($lock, '1', '', false)) {
        return new \WP_Error('grit_batch', 'This article is already being queued.');
    }
    try {
        if (get_post_status($id) !== 'draft') {
            return new \WP_Error('grit_batch', 'This article is no longer awaiting review.');
        }
        $source = get_post_meta($id, '_grit_batch_source', true);
        if (!$asset && empty($source['images'])) {
            return new \WP_Error('grit_image_required', 'Add an embedded document image or upload a featured image before submitting.');
        }
        $accounts = array_keys($jobs);
        update_post_meta($id, '_grit_source', wp_slash(['paste' => '', 'document' => $source]));
        if ($asset) {
            update_post_meta($id, '_grit_image', $asset);
        }
        update_post_meta($id, '_grit_deliveries', $accounts);
        if (get_post_meta($id, '_grit_deliveries', true) !== $accounts ||
            (get_post_meta($id, '_grit_source', true)['document'] ?? null) !== $source ||
            ($asset && get_post_meta($id, '_grit_image', true) !== $asset)) {
            return new \WP_Error('grit_batch', 'Could not save the article.');
        }
        foreach ($jobs as $account => &$job) {
            if (!empty($source['images'])) {
                $job['document_media'] = true;
                $job['image_title'] = $title;
                if ($captions) {
                    $job['image_captions'] = $captions;
                }
                if ($caption !== '') {
                    $job['image_caption'] = $caption;
                }
            }
            if (!empty($job['inline_refs']) && $caption !== '') $job['image_caption'] = $caption;
            $key = '_grit_job_' . $account;
            $existing = get_post_meta($id, $key, true);
            if (!empty($existing['key'])) {
                $job['key'] = $existing['key'];
            }
            update_post_meta($id, $key, wp_slash($job));
            if (get_post_meta($id, $key, true) !== $job) {
                return new \WP_Error('grit_batch', 'Could not save a destination delivery.');
            }
        }
        unset($job);
        $saved = wp_update_post(['ID' => $id, 'post_title' => wp_slash($title), 'post_status' => 'private'], true);
        if (is_wp_error($saved)) {
            return $saved;
        }
        $failed = 0;
        $sending = [];
        foreach ($jobs as $account => $job) {
            $sending[] = ['record' => $id, 'destination' => $account];
            if (!$controlled && !$token && wp_schedule_single_event(time(), 'grit_dispatch', [$id, $account], true) !== true &&
                !wp_next_scheduled('grit_dispatch', [$id, $account])) {
                $job['state'] = 'Failed';
                $job['detail'] = 'WordPress could not schedule this delivery.';
                update_post_meta($id, '_grit_job_' . $account, wp_slash($job));
                $failed++;
            } else {
                $group = site_group($sites[$account]['url']);
                remember_outlet_author($group, $selection[$group]);
            }
        }
        delete_post_meta($id, '_grit_batch_review');
        delete_post_meta($id, '_grit_batch_source');
        delete_post_meta($id, '_grit_review_info');
        return ['queued' => count($jobs) - $failed, 'failed' => $failed, 'sending' => $sending];
    } finally {
        delete_option($lock);
    }
}

function queue_batch(): void {
    authorize('grit_queue_batch');
    $records = batch_drafts();
    $discard = absint(input('discard'));
    if ($discard) {
        foreach ($records as $record) {
            if ($record->ID === $discard) {
                wp_trash_post($discard);
                finish('batch', 'Imported article removed from review.');
            }
        }
        finish('batch', 'That article is no longer awaiting review.');
    }
    $email = submitted_sheet_email('submit');
    $fields = isset($_POST['articles']) && is_array($_POST['articles']) ? wp_unslash($_POST['articles']) : [];
    $sites = sites();
    $queued = 0;
    $deliveries = 0;
    $errors = [];
    $sending = [];
    $token = wp_generate_uuid4();
    foreach ($records as $record) {
        try {
            $article = $fields[$record->ID] ?? [];
            if (!is_array($article)) {
                continue;
            }
            $json = $article['destination_json'] ?? '';
            if (is_string($json) && $json !== '') {
                $destinations = json_decode($json, true);
                if (!is_array($destinations)) {
                    $errors[] = $record->post_title . ': Could not read the selected outlets.';
                    continue;
                }
                $article['destinations'] = $destinations;
            }
            unset($article['destination_json']);
            if (!array_key_exists('destinations', $article) && empty($article['outlets_loaded'])) {
                $saved = (array) get_post_meta($record->ID, '_grit_batch_review', true);
                $article['destinations'] = batch_destination_values($saved, $sites);
            }
            $article['selected'] = $article['selected'] ?? '0';
            if (is_string($article['body'] ?? null) && strlen($article['body']) <= BATCH_BODY_LIMIT) {
                update_post_meta($record->ID, '_grit_batch_review', wp_slash($article));
            }
            if (($article['selected'] ?? '') !== '1') {
                continue;
            }
            $result = batch_queue_article($record, $article, $sites, token: $token);
            if (is_wp_error($result)) {
                $errors[] = $record->post_title . ': ' . $result->get_error_message();
            } else {
                $queued += $result['queued'] > 0 ? 1 : 0;
                $deliveries += $result['queued'];
                $sending = array_merge($sending, $result['sending']);
                if ($result['failed']) {
                    $errors[] = sprintf('%s: %d outlet(s) could not be scheduled. Retry in Submission progress.', $record->post_title, $result['failed']);
                }
            }
        } finally {
            // Release the attachment cache before moving to the next document.
            wp_cache_delete($record->ID, 'post_meta');
        }
    }
    $notification = queue_sheet_email($email, $token, $sending);
    finish(start_submission($sending, $token), sprintf('%d article(s) submitted for %d destination delivery(s). ', $queued, $deliveries) . implode(' ', $errors) . $notification);
}

// Keep asset selection and markup on the same request snapshot. Import and queue
// handlers must always call batch_drafts() directly for a fresh capacity check.
function review_screen_drafts(): array {
    static $drafts = [];
    $key = get_current_blog_id().':'.get_current_user_id();
    return $drafts[$key] ??= batch_drafts();
}

function batch_review_metadata(array $ids): array {
    global $wpdb;
    if (!$ids) return [];
    $in = implode(',',array_fill(0,count($ids),'%d'));
    // A normal WP metadata cache fill would also fetch every base64 source file.
    $rows = $wpdb->get_results($wpdb->prepare("SELECT post_id,meta_key,meta_value FROM {$wpdb->postmeta}
        WHERE post_id IN ($in) AND meta_key IN ('_grit_review_info','_grit_batch_review','_grit_sheet_defaults')
        ORDER BY meta_id",array_values($ids)));
    if ($wpdb->last_error) wp_die('Unable to load article settings. Please reload before submitting.');
    $metadata = [];
    foreach ($rows as $row) {
        $metadata[$row->post_id][$row->meta_key] ??= maybe_unserialize($row->meta_value);
    }
    return $metadata;
}

function batch_screen(): void {
    $drafts = review_screen_drafts();
    auto_send_panel();
    submission_run_links();
    sheet_email_status();
    if (count($drafts) < BATCH_LIMIT) {
        if ($drafts) echo '<details class="grit-more"><summary>Add articles</summary>';
        echo '<section class="grit-panel grit-batch grit-import"><h2>Submit articles</h2>
            <nav class="grit-methods" aria-label="Article source">
            <button type="button" aria-pressed="true">Upload files</button>
            <button type="button" aria-pressed="false" hidden>Google Docs</button>
            <a href="'.esc_url(ops_url('paste')).'">Paste or write</a></nav>';
        form('grit_import_batch');
        echo '<label class="grit-drop"><span class="dashicons dashicons-media-document" aria-hidden="true"></span>
            <strong>Choose documents or drop them here</strong><span>Word or plain text · Up to '.(BATCH_LIMIT-count($drafts)).' files</span>
            <input type="file" name="documents[]" accept=".docx,.txt" multiple required></label>
            <details class="grit-limits"><summary>File and image limits</summary><p>40 MB per DOCX or UTF-8 TXT file. Up to 25 images, 20 MB each before resizing, 5 MB each and 15 MB combined afterward. WordPress upload limits apply.</p></details>';
        caption_next_line_field();
        submit_button('Import for review');
        echo '</form>';
        google_docs_import_form(BATCH_LIMIT - count($drafts));
        echo '<p class="grit-sheet-link">Working from a spreadsheet? <a href="'.esc_url(ops_url('campaigns')).'">Open Campaigns →</a></p></section>';
        if ($drafts) echo '</details>';
    }
    if (!$drafts) {
        return;
    }
    $sites = sites();
    $metadata = batch_review_metadata(array_column($drafts,'ID'));
    echo '<section class="grit-panel grit-batch grit-review"><h2>Review articles</h2>';
    if (!$sites) {
        echo '<p>Connect a destination in Settings before queuing these articles.</p>';
    }

    form('grit_queue_batch');
    if ($sites) {
        echo '<details class="grit-optional"><summary>Email notification</summary>';
        sheet_email_fields();
        echo '</details>';
    }
    echo '<div class="grit-review-toolbar"><div data-grit-review-active hidden><strong data-grit-review-title></strong>
        <small data-grit-review-count></small></div>
        <div class="grit-jump" hidden><select aria-label="Current article"></select><button type="button" class="button">Next</button></div>
        <span data-batch-total></span><button type="button" class="button" data-review-preview hidden>Preview</button>';
    if ($sites) {
        submit_button('Submit selected articles', 'primary', 'submit', false);
    }
    echo '</div>';
    echo '<div class="grit-review-workspace"><nav class="grit-review-list" aria-label="Imported articles" hidden data-grit-review-list data-nonce="' . esc_attr(wp_create_nonce('grit_batch_outlets')) . '">';
    foreach ($drafts as $record) {
        printf('<button type="button" aria-controls="grit-review-%d" data-grit-review-target><span data-grit-review-name>%s</span><small data-grit-review-state></small></button>',
            $record->ID, esc_html($record->post_title));
    }
    echo '</nav><div class="grit-review-content">';
    foreach ($drafts as $index => $record) {
        batch_review_card($record, $sites, $index === 0, $metadata[$record->ID] ?? []);
    }
    echo '</div></div>';
    echo '</form></section>';
}

function batch_review_card(\WP_Post $record, array $sites, bool $open, array $meta): void {
    $id = $record->ID;
    $prefix = 'articles[' . $id . ']';
    $source = ($meta['_grit_review_info'] ?? null) ?: single_value($id, '_grit_batch_source');
    $saved = (array) ($meta['_grit_batch_review'] ?? []);
    $title = $saved['title'] ?? $record->post_title;
    $defaults = (array) ($meta['_grit_sheet_defaults'] ?? []);
    $saved_outlets = 0;
    $selection = batch_destination_values($saved, $sites);
    foreach (destination_groups($sites) as $group => $accounts) {
        $account = $selection[$group]['account'] ?? '';
        if (is_string($account) && isset($accounts[$account])) {
            $saved_outlets++;
        }
    }
    printf('<details class="grit-site grit-batch-article" id="grit-review-%d" data-grit-embedded-image="%d" data-grit-saved-outlets="%d"%s><summary><strong>%s</strong><small>%s</small></summary><div class="grit-site-body"><div class="grit-story">',
        $id, (int) !empty($source['images']), $saved_outlets, $open ? ' open' : '', esc_html($record->post_title), esc_html($source['name'] ?? ''));
    printf('<label class="grit-check"><input type="checkbox" name="%s[selected]" value="1" %s> Include in this submission</label>',
        esc_attr($prefix), checked(($saved['selected'] ?? '1') === '1', true, false));
    if (!$defaults) {
        publication_log_checkbox($prefix . '[publication_log]', ($saved['publication_log'] ?? '1') === '1');
    }
    if (!empty($saved['sheet_warnings'])) {
        echo '<p role="status">' . esc_html($saved['sheet_warnings']) . ' · Review settings and check Include in this submission.</p>';
    }
    workspace_bar($id);
    echo '<div class="grit-batch-fields">';
    field('Title', $prefix . '[title]', value: $title);
    field('Slug', $prefix . '[slug]', value: $saved['slug'] ?? sanitize_title($title));
    printf('<p class="grit-field"><label><span>%s</span><input type="file" name="images[%d]" accept="image/jpeg,image/png,image/gif,image/webp"></label></p></div>', empty($source['images']) ? 'Featured image (required)' : 'Replacement featured image', $id);
    featured_preview(record: empty($source['images']) ? 0 : $id);

    field('Default image caption (optional)', $prefix . '[image_caption]', value: sanitize_text_field($saved['image_caption'] ?? ''));
    echo '<p class="description">The default is used when an image has no individual or imported caption.</p>';
    echo '<details class="grit-optional"><summary>Individual credits &amp; replacement caption</summary>';
    field('Uploaded featured image caption (optional)', $prefix . '[replacement_caption]',
        value: sanitize_text_field($saved['replacement_caption'] ?? ''));
    $labels = $source['image_labels'] ?? [];
    if (!isset($source['image_labels']) && !empty($source['images'])) {
        $doc = read_stored_docx($source);
        $labels = is_wp_error($doc) ? [] : batch_image_labels($doc);
    }
    if ($labels) {
        $captions = batch_image_captions($saved['image_captions'] ?? []);
        printf('<details class="grit-destination-options"><summary>Image captions (%d embedded)</summary>', count($labels));
        foreach ($labels as $key => $image) {
            $label = ($image['featured'] ? 'Embedded featured image' : 'Body image ' . ((int) substr($key, 4) - 1)) . ' — ' . $image['label'];
            printf('<p class="grit-field"><label><span>%s</span><input name="%s" value="%s" placeholder="%s" data-grit-image-caption="%s"></label></p>',
                esc_html($label), esc_attr($prefix . '[image_captions][' . $key . ']'),
                esc_attr($captions[$key] ?? ''), esc_attr($image['caption'] ?: 'Use default caption'), esc_attr($key));
        }
        echo '</details>';
    }
    if (!empty($source['images'])) {
        echo '<p class="description">The first embedded image will be featured unless you choose a replacement. The remaining document images appear at their markers in the article body.</p>';
    }
    echo '<p class="description">Featured images can be up to 20 MB before resizing and 5 MB afterward. SEO meta descriptions require Yoast SEO or Rank Math on the destination and an updated Connector.</p>';
    echo '</details>';
    wp_enqueue_editor();
    echo '<details class="grit-destination-options grit-body-editor"><summary>Review article body</summary><p class="description">To embed media, paste a YouTube, Vimeo, Spotify or SoundCloud URL in its own paragraph.</p>';
    library_panel();
    inline_image_button('grit_visual_' . $id, $prefix . '[inline_refs]', (string)($saved['inline_refs'] ?? ''));
    foreach ((array)($saved['inline_credits'] ?? []) as $key => $credit) {
        if (wp_is_uuid((string)$key, 4) && is_string($credit)) {
            printf('<label>Uploaded image credit<input type="text" data-inline-credit="%s" name="%s" value="%s"></label>',
                esc_attr($key), esc_attr($prefix . '[inline_credits][' . $key . ']'), esc_attr($credit));
        }
    }
    printf('<div class="grit-body-modes" role="group" aria-label="Article body view" hidden>
            <button type="button" class="button" aria-pressed="true">Visual</button>
            <button type="button" class="button" aria-pressed="false">HTML</button>
        </div>
        <textarea aria-label="Article body HTML" rows="16" name="%s[body]" spellcheck="false">%s</textarea>
        <div hidden><textarea id="grit_visual_%d" aria-label="Visual article body"></textarea></div></details>',
        esc_attr($prefix), esc_textarea(clean_batch_document_markup($saved['body'] ?? $record->post_content)), $id);
    field('SEO meta description', $prefix . '[meta]', value: $saved['meta'] ?? '');
    field('Tags, separated by commas', $prefix . '[tags]', value: $saved['tags'] ?? '');
    add_in_picker($prefix . '[closing]', $saved['closing'] ?? '');
    echo '</div><aside class="grit-outlet-rail"><h3>Publishing</h3>';
    if ($sites) {
        printf('<input type="hidden" name="%s[destination_json]" data-grit-destination-json>', esc_attr($prefix));
        if ($open) {
            printf('<input type="hidden" name="%s[outlets_loaded]" value="1">', esc_attr($prefix));
            destination_picker($sites, $prefix . '[destinations]', batch_destination_values($saved, $sites), true, $defaults);
        } else {
            printf('<div data-grit-load-outlets="%d"><button type="button" class="button">Load outlet settings</button><p role="status"></p></div>', $id);
        }
    }
    echo '</aside><div class="grit-review-actions">';
    printf('<button type="button" class="button" data-grit-preview="%d">Preview article</button> ', $id);
    printf('<button type="submit" class="button" name="discard" value="%d" formnovalidate>Remove from batch</button></div></div></details>', $id);
}

add_action('wp_ajax_grit_batch_outlets', __NAMESPACE__ . '\batch_outlets_ajax');

function batch_outlets_ajax(): void {
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access is required.', 403);
    }
    check_ajax_referer('grit_batch_outlets', 'nonce');
    $id = absint(input('record'));
    $record = get_post($id);
    if (!$id || !$record || $record->post_type !== 'grit_submission' || $record->post_status !== 'draft' ||
        (int) $record->post_author !== get_current_user_id() || !(single_value($id, '_grit_review_info') ?: single_value($id, '_grit_batch_source'))) {
        wp_send_json_error('This imported article is unavailable.', 404);
    }
    $sites = sites();
    $saved = (array) single_value($id, '_grit_batch_review');
    ob_start();
    destination_picker($sites, 'articles[' . $id . '][destinations]', batch_destination_values($saved, $sites), true, (array) single_value($id, '_grit_sheet_defaults'));
    wp_send_json_success(['html' => ob_get_clean()]);
}
