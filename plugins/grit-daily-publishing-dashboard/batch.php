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

function batch_document(array $file) {
    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($extension === 'docx') {
        $source = batch_docx($file['path']);
    } elseif ($extension === 'txt' && !str_contains($file['bytes'], chr(0)) && preg_match('//u', $file['bytes'])) {
        $source = esc_html(preg_replace('/^\xEF\xBB\xBF/', '', $file['bytes']));
    } else {
        $source = new \WP_Error('grit_document', 'Choose a Word .docx file or a UTF-8 .txt file.');
    }
    if (is_wp_error($source)) {
        return $source;
    }
    $body = normalize_article($source);
    if (trim(wp_strip_all_tags($body)) === '' || strlen($body) > BATCH_BODY_LIMIT) {
        return new \WP_Error('grit_document', 'The article body is empty or exceeds 256 KB of imported text.');
    }
    return $body;
}

function batch_docx(string $path) {
    if (!class_exists('ZipArchive') || !class_exists('DOMDocument')) {
        return new \WP_Error('grit_docx', 'DOCX import requires the PHP ZIP and DOM extensions.');
    }
    $zip = new \ZipArchive();
    if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
        return new \WP_Error('grit_docx', 'The Word document could not be opened.');
    }
    try {
        $entry = $zip->statName('word/document.xml');
        $xml = $entry && $entry['size'] <= 2 * MB_IN_BYTES ? $zip->getFromName('word/document.xml') : false;
    } finally {
        $zip->close();
    }
    if (!$xml || stripos($xml, '<!DOCTYPE') !== false) {
        return new \WP_Error('grit_docx', 'The Word document has unsupported or oversized contents.');
    }
    $doc = new \DOMDocument();
    if (!$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype) {
        return new \WP_Error('grit_docx', 'The Word document could not be read.');
    }
    $xpath = new \DOMXPath($doc);
    $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
    $body = [];
    foreach ($xpath->query('/w:document/w:body//w:p[not(ancestor::w:txbxContent)]') as $paragraph) {
        $style = $xpath->evaluate('string(w:pPr/w:pStyle/@w:val)', $paragraph);
        $element = preg_match('/^Heading([1-6])$/iD', $style, $heading) ? 'h' . $heading[1] : 'p';
        $text = '';
        foreach ($xpath->query('w:r | w:hyperlink/w:r', $paragraph) as $run) {
            $part = '';
            foreach ($xpath->query('w:t | w:br | w:tab', $run) as $node) {
                $part .= match ($node->localName) {
                    'br' => '<br>',
                    'tab' => ' ',
                    default => esc_html($node->textContent),
                };
            }
            if ($xpath->query('w:rPr/w:b[not(@w:val="false" or @w:val="0" or @w:val="off")]', $run)->length) {
                $part = '<strong>' . $part . '</strong>';
            }
            if ($xpath->query('w:rPr/w:i[not(@w:val="false" or @w:val="0" or @w:val="off")]', $run)->length) {
                $part = '<em>' . $part . '</em>';
            }
            $text .= $part;
        }
        if ($text !== '') {
            $body[] = '<' . $element . '>' . $text . '</' . $element . '>';
        }
    }
    return implode("\n", $body);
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
        $file = batch_upload('documents', (int) $index, 2 * MB_IN_BYTES);
        $body = is_array($file) ? batch_document($file) : $file;
        if (!is_string($body)) {
            $errors[] = sanitize_file_name($names[$index]) . ': ' .
                (is_wp_error($body) ? $body->get_error_message() : 'No file received.');
            continue;
        }
        $title = sanitize_text_field(str_replace(['_', '-'], ' ', pathinfo($file['name'], PATHINFO_FILENAME)));
        $record = wp_insert_post([
            'post_type' => 'grit_submission', 'post_status' => 'draft', 'post_author' => get_current_user_id(),
            'post_title' => wp_slash($title ?: 'Untitled article'), 'post_content' => wp_slash($body),
            'meta_input' => ['_grit_batch_source' => ['name' => $file['name'], 'bytes' => base64_encode($file['bytes'])]],
        ], true);
        if (is_wp_error($record)) {
            $errors[] = $file['name'] . ': Could not save the imported document.';
            continue;
        }
        $imported++;
    }
    finish('batch', sprintf('%d document(s) ready for review. ', $imported) . implode(' ', $errors));
}

function batch_queue_article(\WP_Post $record, array $fields, array $sites) {
    $id = $record->ID;
    $account = $fields['account'] ?? '';
    $title = sanitize_text_field($fields['title'] ?? '');
    $body = $fields['body'] ?? '';
    if (!is_string($account) || !isset($sites[$account])) {
        return new \WP_Error('grit_batch', 'Choose a connected destination.');
    }
    if (!$title || !is_string($fields['slug'] ?? '') || !is_string($body) || strlen($body) > BATCH_BODY_LIMIT || trim(wp_strip_all_tags($body)) === '') {
        return new \WP_Error('grit_batch', 'Enter a title and an article body under 256 KB.');
    }
    $content = normalize_article($body);
    if (trim(wp_strip_all_tags($content)) === '') {
        return new \WP_Error('grit_batch', 'The article body is empty after formatting cleanup.');
    }
    $job = delivery_job($sites[$account], $fields, $title, $content);
    if (is_wp_error($job)) {
        return $job;
    }
    $image = batch_upload('images', $id, 5 * MB_IN_BYTES);
    $asset = is_wp_error($image) ? $image : image_asset($image);
    if (is_wp_error($asset)) {
        return $asset;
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
        $key = '_grit_job_' . $account;
        $existing = get_post_meta($id, $key, true);
        if (!empty($existing['key'])) {
            $job['key'] = $existing['key'];
        }
        update_post_meta($id, '_grit_source', ['paste' => '', 'document' => $source]);
        if ($asset) {
            update_post_meta($id, '_grit_image', $asset);
        }
        update_post_meta($id, '_grit_deliveries', [$account]);
        update_post_meta($id, $key, wp_slash($job));
        if (get_post_meta($id, $key, true) !== $job || get_post_meta($id, '_grit_deliveries', true) !== [$account] ||
            (get_post_meta($id, '_grit_source', true)['document'] ?? null) !== $source ||
            ($asset && get_post_meta($id, '_grit_image', true) !== $asset)) {
            return new \WP_Error('grit_batch', 'Could not save the delivery.');
        }
        $saved = wp_update_post(['ID' => $id, 'post_title' => wp_slash($title), 'post_status' => 'private'], true);
        if (is_wp_error($saved)) {
            return $saved;
        }
        if (wp_schedule_single_event(time(), 'grit_dispatch', [$id, $account], true) !== true &&
            !wp_next_scheduled('grit_dispatch', [$id, $account])) {
            wp_update_post(['ID' => $id, 'post_status' => 'draft']);
            return new \WP_Error('grit_batch', 'WordPress could not schedule this delivery.');
        }
        delete_post_meta($id, '_grit_batch_review');
        delete_post_meta($id, '_grit_batch_source');
        return true;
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
    if (input('confirm') !== '1') {
        finish('batch', 'Confirm that you reviewed the selected articles.');
    }
    $fields = isset($_POST['articles']) && is_array($_POST['articles']) ? wp_unslash($_POST['articles']) : [];
    $sites = sites();
    $queued = 0;
    $errors = [];
    foreach ($records as $record) {
        $article = $fields[$record->ID] ?? [];
        if (!is_array($article)) {
            continue;
        }
        if (is_string($article['body'] ?? null) && strlen($article['body']) <= BATCH_BODY_LIMIT) {
            update_post_meta($record->ID, '_grit_batch_review', wp_slash($article));
        }
        if (($article['selected'] ?? '') !== '1') {
            continue;
        }
        $result = batch_queue_article($record, $article, $sites);
        if (is_wp_error($result)) {
            $errors[] = $record->post_title . ': ' . $result->get_error_message();
        } else {
            $queued++;
        }
    }
    finish('batch', sprintf('%d article(s) queued. ', $queued) . implode(' ', $errors));
}

function batch_choices(array $groups): array {
    $choices = [];
    $saved = saved_choices();
    foreach ($groups as $group => $accounts) {
        $site = $saved[$group] ?? [];
        $categories = $site['library']['categories'] ?? [];
        foreach ($site['categories'] ?? [] as $name) {
            if (!in_array($name, $categories, true)) {
                $categories['name:' . $name] = $name;
            }
        }
        $authors = array_replace($site['library']['authors'] ?? [], $site['authors'] ?? []);
        asort($categories, SORT_NATURAL | SORT_FLAG_CASE);
        asort($authors, SORT_NATURAL | SORT_FLAG_CASE);
        $choices[$group] = [
            'categories' => array_map(static fn($id) => [(string) $id, $categories[$id]], array_keys($categories)),
            'authors' => array_map(static fn($id) => [(string) $id, $authors[$id]], array_keys($authors)),
        ];
    }
    return $choices;
}

function batch_screen(): void {
    $drafts = batch_drafts();
    $groups = destination_groups(sites());
    echo '<section class="grit-panel grit-batch"><h2>Batch Upload</h2>';
    if (count($drafts) < BATCH_LIMIT) {
        form('grit_import_batch');
        echo '<p class="grit-field"><label><span>Word or text documents</span><input type="file" name="documents[]" accept=".docx,.txt" multiple required></label></p>';
        echo '<p>Import up to 10 articles at a time. Each .docx or UTF-8 .txt file can be up to 2 MB, subject to your WordPress upload limit.</p>';
        submit_button('Import for review');
        echo '</form>';
    }
    echo '</section>';
    if (!$drafts) {
        return;
    }
    echo '<section class="grit-panel grit-batch"><h2>Review imported articles</h2>';
    if (!$groups) {
        echo '<p>Connect a destination in Settings before queuing these articles.</p>';
    }
    echo '<p>Open each article to set its destination and publishing details. Add category and author choices under Settings.</p>';
    echo '<noscript><p>Enable JavaScript to load the saved categories and authors when you select a destination.</p></noscript>';
    echo '<script type="application/json" id="grit-batch-choices">' . wp_json_encode(batch_choices($groups), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
    form('grit_queue_batch');
    foreach ($drafts as $index => $record) {
        batch_review_card($record, $groups, $index === 0);
    }
    if ($groups) {
        echo '<div class="grit-submit"><label class="grit-check"><input type="checkbox" name="confirm" value="1" required> I reviewed the selected articles and their destination settings.</label>';
        submit_button('Queue selected articles');
        echo '</div>';
    }
    echo '</form></section>';
}

function batch_review_card(\WP_Post $record, array $groups, bool $open): void {
    $id = $record->ID;
    $prefix = 'articles[' . $id . ']';
    $source = get_post_meta($id, '_grit_batch_source', true);
    $saved = (array) get_post_meta($id, '_grit_batch_review', true);
    $title = $saved['title'] ?? $record->post_title;
    printf('<details class="grit-site grit-batch-article"%s><summary><strong>%s</strong><small>%s</small></summary><div class="grit-site-body">',
        $open ? ' open' : '', esc_html($record->post_title), esc_html($source['name'] ?? ''));
    printf('<label class="grit-check"><input type="checkbox" name="%s[selected]" value="1" %s> Include in this submission</label>',
        esc_attr($prefix), checked(($saved['selected'] ?? '1') === '1', true, false));
    printf('<p class="grit-field"><label><span>Destination and publishing account</span><select name="%s[account]" data-grit-account><option value="">Choose a destination</option>', esc_attr($prefix));
    foreach ($groups as $group => $accounts) {
        foreach ($accounts as $account => $site) {
            printf('<option value="%s" data-group="%s" %s>%s</option>', esc_attr($account), esc_attr($group),
                selected($saved['account'] ?? '', $account, false), esc_html($site['label'] . ' — ' . $site['user']));
        }
    }
    echo '</select></label></p><div class="grit-batch-fields">';
    foreach (['title' => ['Title', $title], 'slug' => ['Slug', $saved['slug'] ?? sanitize_title($title)],
        'meta' => ['SEO meta description', $saved['meta'] ?? '']] as $key => [$label, $value]) {
        printf('<p class="grit-field"><label><span>%s</span><input name="%s[%s]" value="%s"%s></label></p>',
            esc_html($label), esc_attr($prefix), esc_attr($key), esc_attr($value), $key === 'meta' ? ' maxlength="500"' : '');
    }
    printf('<p class="grit-field"><label><span>Author</span><select name="%s[author]" data-grit-author data-value="%s"><option value="">Use connected account</option></select></label></p>',
        esc_attr($prefix), esc_attr($saved['author'] ?? ''));
    printf('<p class="grit-field"><label><span>Categories</span><select name="%s[categories][]" multiple size="3" data-grit-category data-values="%s"></select></label></p>',
        esc_attr($prefix), esc_attr(wp_json_encode((array) ($saved['categories'] ?? []))));
    printf('<p class="grit-field"><label><span>Status</span><select name="%s[status]" data-grit-status>', esc_attr($prefix));
    foreach (['draft' => 'Draft', 'pending' => 'Pending review', 'future' => 'Scheduled', 'publish' => 'Published'] as $value => $label) {
        printf('<option value="%s" %s>%s</option>', esc_attr($value), selected($saved['status'] ?? 'draft', $value, false), esc_html($label));
    }
    printf('</select></label></p><p class="grit-field" data-grit-date><label><span>Scheduled time (UTC)</span><input type="datetime-local" name="%s[date]" value="%s"></label></p>',
        esc_attr($prefix), esc_attr($saved['date'] ?? ''));
    printf('<p class="grit-field"><label><span>Featured image</span><input type="file" name="images[%d]" accept="image/jpeg,image/png,image/gif,image/webp"></label></p></div>', $id);
    echo '<p class="description">Featured images can be up to 5 MB. SEO meta descriptions require Yoast SEO or Rank Math on the destination and an updated Connector.</p>';
    printf('<details class="grit-destination-options"><summary>Review article body</summary><p class="grit-field"><label><span>Article body (HTML)</span><textarea rows="8" name="%s[body]">%s</textarea></label></p></details>',
        esc_attr($prefix), esc_textarea($saved['body'] ?? $record->post_content));
    printf('<button type="submit" class="button" name="discard" value="%d" formnovalidate>Remove from batch</button></div></details>', $id);
}
