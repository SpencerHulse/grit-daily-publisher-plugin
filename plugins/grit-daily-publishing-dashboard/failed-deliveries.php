<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('admin_post_grit_resend_failed', __NAMESPACE__ . '\resend_failed_delivery');

function failed_delivery(array $job): bool {
    return in_array($job['state'] ?? '', ['Needs review', 'Failed'], true);
}

function failed_delivery_editor(int $record, string $destination, array $job): void {
    $post = $job['post'] ?? [];
    echo '<p>' . esc_html($job['label'] . ' · ' . ($job['detail'] ?: $job['state'])) . '</p>';
    form('grit_resend_failed');
    wp_nonce_field('grit_resend_failed_' . $record . '_' . $destination . '_' . $job['key'], 'grit_failed_token', false);
    printf('<input type="hidden" name="record" value="%d"><input type="hidden" name="destination" value="%s"><input type="hidden" name="delivery_key" value="%s">',
        $record, esc_attr($destination), esc_attr($job['key']));
    field('Title', 'title', 'text', true, $post['title'] ?? '');
    field('Slug', 'slug', 'text', false, $post['slug'] ?? '');
    printf('<p class="grit-field"><label><span>Article body (HTML)</span><textarea name="content" rows="14" required>%s</textarea></label></p>',
        esc_textarea($post['content'] ?? ''));
    field('Excerpt', 'excerpt', 'text', false, $post['excerpt'] ?? '');
    article_search_controls('indexing', 'canonical_url', $post);
    field('SEO meta description', 'meta', 'text', false, $post['seo_description'] ?? '');
    field('Author ID', 'author', 'text', false, (string) ($post['author'] ?? ''));
    field('Category names or IDs, separated by commas', 'categories', 'text', false,
        implode(', ', array_merge($post['categories'] ?? [], $post['category_names'] ?? [])));
    field('Tags, separated by commas', 'tags', 'text', false, implode(', ', $post['tag_names'] ?? []));
    echo '<p class="grit-field"><label><span>Post status</span><select name="status">';
    $status = ($post['status'] ?? '') === 'publish' && !empty($post['date_gmt']) ? 'backdate' : ($post['status'] ?? 'draft');
    foreach (['backdate' => 'Backdated', 'draft' => 'Draft', 'pending' => 'Pending review', 'future' => 'Scheduled', 'publish' => 'Published'] as $value => $label) {
        printf('<option value="%s"%s>%s</option>', esc_attr($value), selected($status, $value, false), esc_html($label));
    }
    echo '</select></label></p>';
    field('Scheduled or backdated time (Eastern)', 'date', 'datetime-local', false, eastern_field($post['date_gmt'] ?? ''));
    echo '<p class="grit-field"><label><span>Replacement featured image</span><input type="file" name="image" accept="image/jpeg,image/png,image/gif,image/webp"></label></p>';
    $asset = $job['replacement_image'] ?? get_post_meta($record, '_grit_image', true);
    if (!$asset && !empty($job['document_media'])) {
        $doc = read_stored_docx(get_post_meta($record, '_grit_source', true)['document'] ?? []);
        $asset = is_wp_error($doc) ? $doc : ($doc['assets'][$doc['featured']] ?? []);
    }
    featured_preview(saved: is_wp_error($asset) ? 'error' : preview_image_url($asset ?: []));
    submit_button('Save and resend');
    echo '</form>';
}

function resend_failed_delivery(): void {
    authorize('grit_resend_failed');
    $record = absint(input('record'));
    $destination = sanitize_key(input('destination'));
    $key = input('delivery_key');
    check_admin_referer('grit_resend_failed_' . $record . '_' . $destination . '_' . $key, 'grit_failed_token');
    $return = 'publications&publication_view=failed';
    $message = 'The delivery is already being processed. Refresh and check its status.';
    run_locked_delivery($record, $destination, static function (int $record, string $destination) use ($key, &$message): void {
        $job = delivery_job_for($record, $destination);
        $site = sites()[$destination] ?? null;
        if (!$job || !$site || !failed_delivery($job) || !wp_is_uuid($key, 4) || ($job['key'] ?? '') !== $key) {
            $message = 'The failed delivery changed or its destination is unavailable.';
            return;
        }
        $title = sanitize_text_field(input('title'));
        $content = wp_kses_post(input('content'));
        if ($title === '' || strlen($content) > MB_IN_BYTES) {
            $message = 'Enter a title and an article body under 1 MB.';
            return;
        }
        $categories = array_map(static fn(string $name): string => ctype_digit($name) ? $name : 'name:' . $name,
            comma_names(input('categories')));
        $updated = delivery_job($site, [
            'status' => input('status'), 'date' => input('date'), 'author' => input('author'),
            'categories' => $categories, 'tags' => input('tags'), 'meta' => input('meta'),
            'indexing' => input('indexing') ?: 'index', 'canonical_url' => input('canonical_url'),
        ], $title, $content, input('excerpt'), input('slug'));
        if (is_wp_error($updated)) {
            $message = $updated->get_error_message();
            return;
        }

        if (!empty($_FILES['image']['name'])) {
            $asset = image_asset(uploaded('image', SOURCE_IMAGE_LIMIT));
            if (!$asset || is_wp_error($asset)) {
                $message = is_wp_error($asset) ? $asset->get_error_message() : 'Choose an image under 5 MB.';
                return;
            }
            if (!empty($job['image_caption'])) {
                $asset['caption'] = $job['image_caption'];
            }
            $updated['replacement_image'] = $asset;
        }
        $retired = request($site, 'replace-delivery/' . $key, []);
        if (is_wp_error($retired)) {
            $message = $retired->get_error_message();
            return;
        }
        $meta = '_grit_job_' . $destination;
        if (!empty($retired['post']['id'])) {
            $recovered = $job;
            $recovered['state'] = 'Delivered';
            unset($recovered['error']);
            $recovered = record_remote_post($recovered, $site, $retired['post']);
            $message = update_post_meta($record, $meta, wp_slash($recovered), $job)
                ? 'The destination already has this post. Open Edit and resend on its current status tab.'
                : 'The destination already has this post, but WordPress could not update the delivery record.';
            return;
        }
        if (($retired['retired'] ?? false) !== true) {
            $message = 'The destination did not confirm that the original delivery can be replaced.';
            return;
        }
        $next = array_replace($job, $updated);
        unset($next['error']);
        if (!update_post_meta($record, $meta, wp_slash($next), $job)) {
            $message = 'WordPress could not save the edited delivery. Open the failed delivery and try again.';
            return;
        }
        wp_schedule_single_event(time(), 'grit_dispatch', [$record, $destination]);
        dispatch_queued_post($record, $destination);
        $result = delivery_job_for($record, $destination);
        $message = $result['status_error'] ?? $result['detail'] ?? 'Check Recent Publications for the delivery result.';
    });
    finish($return, $message);
}
