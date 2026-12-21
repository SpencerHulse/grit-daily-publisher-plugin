<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('admin_post_grit_retry_delivery', __NAMESPACE__ . '\retry_delivery');
add_action('admin_post_grit_save_revision', __NAMESPACE__ . '\queue_revision');
add_action('grit_dispatch_revision', __NAMESPACE__ . '\dispatch_revision', 10, 2);

function delivery_failure(int $code, string $remote, string $route = ''): string {
    return match (true) {
        $remote === 'grit_update_permission' => 'The destination account or host does not allow plugin updates.',
        $remote === 'grit_update_filesystem' => 'This host requires filesystem credentials. Update the Connector in the destination’s WordPress admin.',
        $remote === 'grit_update_release' => 'The destination could not read the current GitHub release. Try again later.',
        $remote === 'grit_update_compatibility' => 'The destination must update WordPress or PHP to install this Connector.',
        $remote === 'grit_update_failed' => 'The destination could not confirm the update. Check its Plugins page before trying again.',
        $remote === 'rest_invalid_author' => 'The selected author is unavailable on the destination.',
        $remote === 'grit_search_settings' => 'Check the indexing setting and enter a full HTTP or HTTPS canonical URL without a fragment.',
        $remote === 'grit_author_permission' => 'The destination account needs permission to create authors.',
        $remote === 'grit_author_exists' => 'A destination user already has that username or email.',
        $remote === 'grit_author_invalid' => 'Enter a valid display name, username, and email address.',
        $remote === 'grit_author_headshot' => 'The destination could not save the headshot. Use a valid image under 5 MB.',
        $remote === 'grit_admin_required' => 'Reconnect this destination using an administrator’s WordPress Application Password.',
        $remote === 'grit_invalid_article_url' => 'That URL does not belong to the destination site. Paste its current article permalink.',
        $remote === 'grit_article_not_found' => 'No standard WordPress post matched that permalink.',
        $remote === 'rest_no_route' => 'The destination connector does not support this operation. Check that it is active and up to date.',
        $remote === 'grit_remote_changed' => 'The destination changed after review. Open Edit and resend to review its current content.',
        $remote === 'grit_uncertain_post' => 'The destination could not verify the post write. Check its Posts list for the title and slug before sending again.',
        $remote === 'grit_uncertain_media' => 'The destination could not verify an image upload. Check its Media Library, then use Edit and resend to review the images.',
        in_array($remote, ['rest_upload_limited_space', 'rest_upload_user_quota_exceeded'], true) => 'The destination has reached its Media Library storage quota.',
        $remote === 'rest_upload_file_too_big' => 'An image exceeds the destination’s upload limit. Use a smaller image in Edit and resend.',
        in_array($remote, ['rest_upload_file_error', 'rest_upload_sideload_error'], true) => 'The destination rejected the image upload. Check the destination’s upload settings, the image format, and available storage.',
        $remote === 'grit_uncertain' => 'The destination could not verify a previous write. Check its Posts and Media Library before resubmitting.',
        $remote === 'grit_update_busy' || ($remote === 'grit_busy' && $route === 'update-connector') =>
            'This connector could not acquire WordPress’s automatic update lock. The destination Plugins page can still offer a manual update.',
        $remote === 'grit_connector_update_busy' =>
            'The connector could not acquire its update lock. Another dashboard update may be running. Refresh versions before retrying.',
        $remote === 'grit_delivery_busy' => 'The connector has locked this delivery while another attempt runs. Check the delivery status before retrying.',
        $remote === 'grit_post_busy' => 'Another connector request is updating this same WordPress post. Wait for it to finish and retry the edit.',
        $remote === 'grit_author_busy' || ($remote === 'grit_busy' && $route === 'authors/create') =>
            'Another author creation request has the destination lock. Check the destination Users page before retrying.',
        $remote === 'grit_media_busy' => 'The connector has locked this image while another upload runs. Retry after it finishes.',
        $remote === 'grit_busy' => 'The destination could not acquire the delivery lock. An earlier attempt may still be running. Check the delivery status before retrying.',
        $remote === 'grit_conflict' => 'This delivery already has a claim or uses a different account or payload. Check the destination before resubmitting.',
        $remote === 'grit_unknown_category' => 'A selected category no longer exists on the destination.',
        $remote === 'grit_create_tag' => 'The publishing account cannot create one or more new tags.',
        $remote === 'grit_inline_missing' => 'An inline image could not be found on the destination. Check its Media Library.',
        $remote === 'grit_inline_ticket' => 'The inline image upload ticket expired or was refused.',
        $remote === 'grit_seo' => 'The destination needs Yoast SEO or Rank Math to save a meta description.',
        $code === 401 => 'The destination rejected the Application Password. Reconnect the same account in Settings.',
        $code === 403 => 'The publishing account lacks permission for this operation. Check its role and publishing permissions.',
        $code === 404 => 'The destination post or connector endpoint was unavailable. Check the connector version and whether the post still exists.',
        $code === 429 => 'The destination is rate-limiting requests. Retry after it has had time to recover.',
        $code >= 500 => 'The destination server could not complete the request. Retry when it is available.',
        default => 'The destination rejected the request (HTTP ' . $code . ($remote ? ', ' . $remote : '') . ').',
    };
}

function delivery_step_label(array $job): string {
    if (!empty($job['status_error']) && empty($job['failure_step'])) {
        return 'Step: Confirm publishing status';
    }
    $labels = [
        'connection' => 'Connect to the destination',
        'prepare_images' => 'Prepare document images',
        'images' => 'Upload or attach images',
        'terms' => 'Set categories and tags',
        'post' => 'Save the destination post',
        'confirm' => 'Confirm the destination response',
    ];
    $label = $labels[$job['failure_step'] ?? ''] ?? '';
    return $label === '' ? '' : 'Step: ' . $label;
}

function delivery_failure_step($error, string $fallback): string {
    if (!is_wp_error($error)) {
        return $fallback;
    }
    $step = $error->get_error_data()['delivery_stage'] ?? '';
    if (in_array($step, ['images', 'terms', 'post'], true)) {
        return $step;
    }
    $code = $error->get_error_code();
    return match (true) {
        str_starts_with($code, 'rest_upload_'), in_array($code, ['grit_inline_missing', 'grit_uncertain_media', 'grit_docx_image'], true) => 'images',
        in_array($code, ['grit_unknown_category', 'grit_create_tag'], true) => 'terms',
        in_array($code, ['rest_cannot_publish', 'rest_cannot_create', 'rest_invalid_author', 'grit_uncertain_post'], true) => 'post',
        in_array($code, ['grit_missing', 'grit_credential', 'grit_admin_required'], true) => 'connection',
        default => $fallback,
    };
}

function delivery_job_for(int $record, string $destination): ?array {
    if (get_post_type($record) !== 'grit_submission' || get_post_status($record) !== 'private' ||
        !in_array($destination, (array) get_post_meta($record, '_grit_deliveries', true), true)) {
        return null;
    }
    $job = get_post_meta($record, '_grit_job_' . $destination, true);
    return is_array($job) ? publication_job($job) : null;
}

function revision_url(int $record, string $destination): string {
    return add_query_arg([
        'page' => PAGE, 'tab' => 'edit', 'record' => $record, 'destination' => $destination,
    ], admin_url('admin.php'));
}

function delivery_actions(int $record, string $destination, array $job, string $return_to = 'submit', array $filters = [], $revision = null): void {
    if (!isset(sites()[$destination])) {
        return;
    }
    $revision ??= get_post_meta($record, '_grit_revision_' . $destination, true);
    if (is_array($revision)) {
        printf('<small>Edit: %s</small>', esc_html($revision['detail'] ?: $revision['state']));
    }
    if ($job['state'] === 'Queued' || (is_array($revision) && $revision['state'] === 'Queued')) {
        send_now_button($record, $destination, $return_to, $filters);
        return;
    }
    if (failed_delivery($job) ||
        (is_array($revision) && $revision['state'] === 'Needs review' && ($revision['error'] ?? '') !== 'grit_remote_changed')) {
        if (!in_array($revision['error'] ?? $job['error'] ?? '', ['grit_uncertain', 'grit_uncertain_post', 'grit_uncertain_media', 'grit_conflict'], true)) {
            $url = add_query_arg([
                'action' => 'grit_retry_delivery', 'record' => $record, 'destination' => $destination,
            ], admin_url('admin-post.php'));
            echo '<a class="button" href="' . esc_url(wp_nonce_url($url, 'grit_retry_' . $record . '_' . $destination)) . '">Retry delivery</a>';
        }
    }
    if (failed_delivery($job) || ($job['state'] === 'Delivered' && !empty(publication_job($job)['remote_id']))) {
        echo '<a class="button" href="' . esc_url(revision_url($record, $destination)) . '">Edit and resend</a>';
    }
}

function retry_delivery(): void {
    $record = absint($_GET['record'] ?? 0);
    $destination = sanitize_key($_GET['destination'] ?? '');
    authorize('grit_retry_' . $record . '_' . $destination);
    $result = queue_delivery_retry($record, $destination);
    finish('publications', is_wp_error($result) ? $result->get_error_message() : 'Retry queued for this destination.');
}

function queue_delivery_retry(int $record, string $destination) {
    $job = delivery_job_for($record, $destination);
    if (!$job || !isset(sites()[$destination])) {
        return new \WP_Error('grit_retry', 'That delivery is no longer available.');
    }
    $revision = get_post_meta($record, '_grit_revision_' . $destination, true);
    $editing = $job['state'] === 'Delivered' && is_array($revision) && $revision['state'] === 'Needs review';
    $state = $editing ? $revision : $job;
    if (!in_array($state['state'], ['Failed', 'Needs review'], true) ||
        in_array($state['error'] ?? '', ['grit_uncertain', 'grit_uncertain_post', 'grit_uncertain_media', 'grit_conflict', 'grit_remote_changed'], true)) {
        return new \WP_Error('grit_retry', 'This delivery cannot be retried from its current state.');
    }
    $hook = $editing ? 'grit_dispatch_revision' : 'grit_dispatch';
    $key = ($editing ? '_grit_revision_' : '_grit_job_') . $destination;
    $updated = $state;
    $updated['state'] = 'Queued';
    $updated['detail'] = '';
    unset($updated['error'], $updated['failure_step'], $updated['timing_ms']);
    if (!update_post_meta($record, $key, wp_slash($updated), $state)) {
        return new \WP_Error('grit_retry', 'The delivery changed. Refresh Recent Submissions and check its status.');
    }
    if (wp_schedule_single_event(time(), $hook, [$record, $destination], true) !== true &&
        !wp_next_scheduled($hook, [$record, $destination])) {
        update_post_meta($record, $key, wp_slash($state), $updated);
        return new \WP_Error('grit_retry', 'WordPress could not queue the retry.');
    }
    return true;
}

function revision_status_fields(bool $keep_current): void {
    echo '<p class="grit-field"><label><span>Post status</span><select name="status"' . ($keep_current ? '' : ' required') . '>';
    if ($keep_current) {
        echo '<option value="">Keep current status</option>';
    } else {
        echo '<option value="" selected disabled>Choose a status</option>';
    }
    echo '<option value="publish">Published</option><option value="draft">Draft</option>
        <option value="pending">Pending review</option><option value="future">Scheduled</option></select></label></p>';
    echo '<p class="grit-field"><label><span>Scheduled date and time (Eastern)</span><input type="datetime-local" name="date"></label></p>';
}

function revision_screen(): void {
    $record = absint($_GET['record'] ?? 0);
    $destination = sanitize_key($_GET['destination'] ?? '');
    $job = delivery_job_for($record, $destination);
    $site = sites()[$destination] ?? null;
    echo '<section class="grit-panel"><h2>Edit and resend</h2>';
    if ($site && $job && failed_delivery($job)) {
        failed_delivery_editor($record, $destination, $job);
        echo '</section>';
        return;
    }
    if (!$site || !$job || $job['state'] !== 'Delivered' || empty($job['remote_id'])) {
        echo '<p>This delivery is unavailable for editing.</p></section>';
        return;
    }
    $revision = get_post_meta($record, '_grit_revision_' . $destination, true);
    if (is_array($revision) && $revision['state'] === 'Queued') {
        echo '<p>Resolve or retry the previous edit in Recent Publications before starting another.</p></section>';
        return;
    }
    $remote = request($site, 'post/' . $job['remote_id']);
    if (is_wp_error($remote) || empty($remote['version'])) {
        echo '<p>' . esc_html(is_wp_error($remote) ? $remote->get_error_message() : 'Update the destination connector before editing.') . '</p></section>';
        return;
    }
    if (($remote['status'] ?? '') === 'trash') {
        echo '<p>This post is in the outlet’s Trash.</p></section>';
        return;
    }
    post_actions_link($destination, (int) $job['remote_id']);
    echo '<p>' . esc_html($site['label']) . ' · ' . esc_html($remote['status'] ?? '') . '</p>';
    if (!empty($remote['link'])) {
        echo '<p><a href="' . esc_url($remote['link']) . '">Open current destination post</a></p>';
    }
    $changed = empty($job['remote_version']) || $job['remote_version'] !== $remote['version'];
    if ($changed) {
        echo '<p><strong>Review the current destination version below.</strong> It may include edits made on the destination since the last delivery.</p>';
    }
    if (is_array($revision) && failed_delivery($revision)) {
        echo '<details class="grit-site"><summary>Show the previous edit that needs review</summary><div class="grit-site-body"><p>' .
            esc_html($revision['detail'] ?? '') . '</p><p>' . esc_html($revision['post']['title'] ?? '') .
            '</p><pre>' . esc_html($revision['post']['content'] ?? '') . '</pre></div></details>';
    }
    form('grit_save_revision');
    wp_nonce_field('grit_revision_' . $record . '_' . $destination . '_' . $remote['version'], 'grit_revision_token', false);
    printf('<input type="hidden" name="record" value="%d"><input type="hidden" name="destination" value="%s"><input type="hidden" name="version" value="%s">',
        $record, esc_attr($destination), esc_attr($remote['version']));
    printf('<p class="grit-field"><label><span>Title</span><input required name="title" value="%s"></label></p>', esc_attr($remote['title'] ?? ''));
    revision_author_picker($destination, $site, $remote);
    echo '<p class="grit-editor-label"><label for="grit_revision_content">Destination article body</label></p>';
    inline_image_button('grit_revision_content');
    wp_editor($remote['content'] ?? '', 'grit_revision_content', ['textarea_name' => 'content', 'media_buttons' => false, 'textarea_rows' => 14]);
    echo '<label class="grit-check"><input type="checkbox" name="replace_body" value="1"> Apply changes to the article body</label>';
    if (!empty($remote['supports_seo'])) {
        printf('<p class="grit-field"><label><span>SEO meta description</span><textarea name="seo" rows="2">%s</textarea></label></p>',
            esc_textarea($remote['seo_description'] ?? ''));
    }
    if (!empty($remote['supports_search_directives'])) {
        article_search_controls('indexing', 'canonical_url', $remote);
    }
    echo '<p class="grit-field"><label><span>Replacement featured image</span><input type="file" name="image" accept="image/jpeg,image/png,image/gif,image/webp"></label></p>';
    featured_preview(destination: $destination, media: absint($remote['featured_media'] ?? 0));
    if (!empty($remote['supports_status_edits'])) {
        revision_status_fields(true);
    } else {
        echo '<p>Update the destination Connector to change the post status here.</p>';
    }
    echo '<p class="description">The existing post keeps its slug and taxonomy. Its featured image stays in place unless you upload a replacement.</p>';
    echo '<label class="grit-check"><input type="checkbox" name="confirm" value="1" required> I reviewed the current destination version and approve this update.</label>';
    submit_button('Save and send edit');
    echo '</form></section>';
}

function queue_revision(): void {
    $record = absint(input('record'));
    $destination = sanitize_key(input('destination'));
    $version = input('version');
    authorize('grit_save_revision');
    $status_only = input('status_only') === '1';
    $publish_now = $status_only && input('publish_now') === '1';
    $return = $status_only ? (input('return_to') === 'submit' ? 'publications' : publication_return()) : 'edit&' . http_build_query(['record' => $record, 'destination' => $destination]);
    $token = $status_only ? 'grit_status_' . $record . '_' . $destination :
        'grit_revision_' . $record . '_' . $destination . '_' . $version;
    check_admin_referer($token, 'grit_revision_token');
    if ($publish_now) {
        $result = publish_destination_draft($record, $destination);
        finish($return, $result['message']);
    }
    $queued = store_revision($record, $destination, $version, $status_only, false);
    if (is_wp_error($queued)) {
        finish($return, $queued->get_error_message());
    }
    if (!$status_only) {
        $result = send_queued_delivery($record, $destination);
        if ($result['state'] === 'review') {
            finish($return, $result['message']);
        }
        $job = delivery_job_for($record, $destination);
        $view = match ($job['remote_status'] ?? '') {
            'publish' => 'published',
            'draft' => 'drafts',
            default => 'other',
        };
        finish('publications&publication_view=' . $view, $result['message']);
    }
    finish($return, 'Update queued for the existing destination post.');
}

function publish_destination_draft(int $record, string $destination): array {
    $queued = store_revision($record, $destination, '', true, true);
    if (is_wp_error($queued)) {
        return ['state' => 'review', 'message' => $queued->get_error_message()];
    }
    $result = send_queued_delivery($record, $destination);
    $current = delivery_job_for($record, $destination);
    if (($current['remote_status'] ?? '') === 'publish') {
        return ['state' => 'sent', 'message' => 'Draft published on the destination.'];
    }
    return $result;
}

function store_revision(int $record, string $destination, string $version, bool $status_only, bool $publish_now) {
    $job = delivery_job_for($record, $destination);
    $key = '_grit_revision_' . $destination;
    $previous = get_post_meta($record, $key, true);
    if (!$job || $job['state'] !== 'Delivered' || empty($job['remote_id']) || !isset(sites()[$destination]) ||
        (is_array($previous) && ($previous['state'] === 'Queued' ||
            ($status_only && $previous['state'] !== 'Delivered' && ($previous['error'] ?? '') !== 'grit_remote_changed')))) {
        return new \WP_Error('grit_revision', 'An edit is already queued or this delivery is unavailable.');
    }
    if ($publish_now && ($job['remote_status'] ?? '') !== 'draft') {
        return new \WP_Error('grit_revision', 'This delivery is no longer a draft.');
    }
    $post = [];
    $asset = null;
    $refs = [];
    if ($status_only || input('status') !== '') {
        $post = status_fields($publish_now ? 'publish' : input('status'), input('date'));
        if (is_wp_error($post)) {
            return new \WP_Error('grit_revision', $post->get_error_message());
        }
        $remote = request(sites()[$destination], 'post/' . $job['remote_id']);
        if (is_wp_error($remote) || empty($remote['supports_status_edits'])) {
            return new \WP_Error('grit_revision', is_wp_error($remote) ? $remote->get_error_message() : 'Update the destination Connector to change the post status.');
        }
        if ($status_only) {
            $expected_status = $publish_now ? 'draft' : input('current_status');
            if ($expected_status !== ($remote['status'] ?? '')) {
                return new \WP_Error('grit_revision', 'The post status changed on the destination. Refresh Recent Publications and try again.');
            }
            $version = $remote['version'] ?? '';
        }
    }
    if (!preg_match('/^[a-f0-9]{64}$/D', $version)) {
        return new \WP_Error('grit_revision', 'The destination version could not be verified.');
    }
    if (!$status_only) {
        $title = sanitize_text_field(input('title'));
        $replace_body = input('replace_body') === '1';
        $content = $replace_body ? wp_kses_post(mark_inline_images(input('content'))) : '';
        if (input('confirm') !== '1' || !$title || ($replace_body && (strlen($content) > MB_IN_BYTES || trim(wp_strip_all_tags($content)) === ''))) {
            return new \WP_Error('grit_revision', 'Review the current post and supply a title and an article body under 1 MB.');
        }
        $asset = image_asset(uploaded('image', SOURCE_IMAGE_LIMIT));
        if (is_wp_error($asset)) {
            return new \WP_Error('grit_revision', $asset->get_error_message());
        }
        $post['title'] = $title;
        $author = input('author');
        if ($author !== '') {
            if (!preg_match('/^[1-9][0-9]*$/D', $author) || !filter_var($author, FILTER_VALIDATE_INT)) {
                return new \WP_Error('grit_revision', 'Choose a valid destination author.');
            }
            $post['author'] = (int) $author;
        }
        if ($replace_body) {
            $post['content'] = $content;
        }
        if (isset($_POST['seo']) && is_string($_POST['seo'])) {
            $post['seo_description'] = sanitize_text_field(input('seo'));
        }
        if (isset($_POST['indexing'], $_POST['canonical_url'])) {
            $search = \GritDailyArticleSearch\fields(['indexing' => input('indexing'), 'canonical_url' => input('canonical_url')], true);
            if (is_wp_error($search)) {
                return $search;
            }
            $post += $search;
        }
        $refs = destination_inline_refs($content, $destination);
        if (is_wp_error($refs)) {
            return new \WP_Error('grit_revision', $refs->get_error_message());
        }
    }
    return persist_revision($record, $destination, $job, $version, $previous, $post, $asset, $refs);
}

function persist_revision(int $record, string $destination, array $job, string $version, $previous, array $post, $asset = null, array $refs = []) {
    $key = '_grit_revision_' . $destination;
    $stored = ['actor' => get_current_user_id(), 'key' => wp_generate_uuid4(), 'version' => $version, 'remote_id' => $job['remote_id'],
        'state' => 'Queued', 'detail' => '', 'post' => $post, 'image' => $asset];
    if ($refs) {
        $stored['inline_refs'] = $refs;
    }
    $lock = 'grit_revision_' . hash('sha256', $record . ':' . $destination);
    if (!add_option($lock, '1', '', false)) {
        return new \WP_Error('grit_revision', 'Another edit is being queued.');
    }
    try {
        wp_cache_delete($record, 'post_meta');
        $saved = get_post_meta($record, $key, true) === $previous && ($previous ?
            update_post_meta($record, $key, wp_slash($stored), $previous) :
            add_post_meta($record, $key, wp_slash($stored), true));
    } finally {
        delete_option($lock);
    }
    if (!$saved) {
        return new \WP_Error('grit_revision', 'The edit could not be saved or another edit was already queued.');
    }
    if (wp_schedule_single_event(time(), 'grit_dispatch_revision', [$record, $destination], true) !== true &&
        !wp_next_scheduled('grit_dispatch_revision', [$record, $destination])) {
        $changed = $stored;
        $changed['state'] = 'Needs review';
        $changed['detail'] = 'WordPress could not queue the edit.';
        update_post_meta($record, $key, wp_slash($changed), $stored);
        return new \WP_Error('grit_revision', $changed['detail']);
    }
    return true;
}

function dispatch_revision(int $record, string $destination): bool {
    $finished = run_locked_delivery($record, $destination, __NAMESPACE__ . '\dispatch_queued_revision');
    if (!$finished && doing_action('grit_dispatch_revision') && queued_delivery_type($record, $destination) === 'revision') {
        wp_schedule_single_event(time() + 30, 'grit_dispatch_revision', [$record, $destination]);
    }
    return $finished;
}

function dispatch_queued_revision(int $record, string $destination): void {
    $site = sites()[$destination] ?? null;
    $job = delivery_job_for($record, $destination);
    $key = '_grit_revision_' . $destination;
    $pending = get_post_meta($record, $key, true);
    if (!$job || !is_array($pending) || $pending['state'] !== 'Queued') {
        return;
    }
    $started = hrtime(true);
    $timings = [];
    $payload = ['version' => $pending['version'], 'post' => $pending['post'], 'image' => $pending['image']];
    if (!empty($pending['inline_refs'])) {
        $payload['inline_refs'] = $pending['inline_refs'];
    }
    $timings['prepare'] = delivery_elapsed_ms($started);
    $needs_search = isset($pending['post']['indexing']) || isset($pending['post']['canonical_url']);
    $needs_author = isset($pending['post']['author']);
    $checking = hrtime(true);
    $capabilities = $site && ($needs_search || $needs_author) ? destination_capabilities($site) : [];
    if ($site && ($needs_search || $needs_author)) {
        $timings['connection'] = delivery_elapsed_ms($checking);
    }
    if (!$site) {
        $result = new \WP_Error('grit_missing', 'The destination account was removed.');
    } elseif (is_wp_error($capabilities)) {
        $result = $capabilities;
    } elseif ($needs_author && empty($capabilities['author_edits'])) {
        $result = new \WP_Error('grit_author_edits', 'Update the destination Connector to 0.8.32 to change the post author.');
    } elseif ($needs_search && empty($capabilities['search_directives'])) {
        $result = new \WP_Error('grit_search_settings', 'Update the destination Connector to 0.8.21 to set indexing or canonical URLs.');
    } else {
        $sending = hrtime(true);
        $result = request($site, 'post/' . $pending['remote_id'] . '/' . $pending['key'], $payload);
        $timings['request'] = delivery_elapsed_ms($sending);
    }
    $confirming = hrtime(true);
    $revision = $pending;
    if (is_wp_error($result) || (int) ($result['id'] ?? 0) !== (int) $pending['remote_id']) {
        $revision['state'] = 'Needs review';
        $revision['failure_step'] = delivery_failure_step($result, is_wp_error($capabilities) || ($needs_search && empty($capabilities['search_directives'])) ||
            ($needs_author && empty($capabilities['author_edits'])) ? 'connection' : 'confirm');
        $revision['error'] = is_wp_error($result) ? $result->get_error_code() : 'grit_uncertain';
        $revision['detail'] = is_wp_error($result) ? $result->get_error_message() : 'The destination did not confirm the expected post.';
    } else {
        $job['post'] = array_replace($job['post'], $pending['post']);
        $job = record_remote_post($job, $site, $result);
        update_post_meta($record, '_grit_job_' . $destination, wp_slash($job));
        $revision['state'] = 'Delivered';
        $revision['detail'] = $job['status_error'] ?? ('Update delivered to post #' . $result['id'] . '.');
        unset($revision['image'], $revision['error']);
    }
    $timings['confirm'] = delivery_elapsed_ms($confirming);
    $revision['timing_ms'] = $timings + ['total' => delivery_elapsed_ms($started)];
    update_post_meta($record, $key, wp_slash($revision), $pending);
}

function revision_author_picker(string $destination, array $site, array $remote): void {
    if (!empty($remote['supports_author_edits'])) {
        $group = site_group($site['url']);
        $name = $remote['author_name'] ?: 'Author #' . (int) $remote['author'];
        printf('<div data-grit-revision-author><input type="hidden" data-grit-publishing-account value="%s">',
            esc_attr($destination));
        outlet_author_picker($group, saved_choices()[$group] ?? [], '', [], true, 'Keep ' . $name);
        echo '</div>';
    } else {
        echo '<p class="description">Update the destination Connector to change the post author.</p>';
    }
}
