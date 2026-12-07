<?php
/**
 * Plugin Name: Grit Daily Publishing Dashboard
 * Version: 0.1.0
 * Requires PHP: 8.1
 * Requires at least: 6.6
 * Update URI: https://github.com/SpencerHulse/grit-daily-publisher-plugin
 */
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const PAGE = 'grit-daily-publishing-dashboard';
const CAPABILITY = 'manage_options';
const RELEASE = 'https://github.com/SpencerHulse/grit-daily-publisher-plugin/releases/latest/download/';

add_action('init', static function () {
    register_post_type('grit_submission', ['public' => false, 'show_ui' => false, 'supports' => ['title']]);
});
add_action('admin_menu', static function () {
    add_menu_page('Grit Daily Publishing Dashboard', 'Grit Daily Publishing Dashboard', CAPABILITY, PAGE, __NAMESPACE__ . '\screen', 'dashicons-edit-page');
});
add_action('admin_post_grit_settings', __NAMESPACE__ . '\settings');
add_action('admin_post_grit_submit', __NAMESPACE__ . '\submit');
add_action('grit_dispatch', __NAMESPACE__ . '\dispatch', 10, 2);
require __DIR__ . '/updates.php';

function input(string $key): string {
    return isset($_POST[$key]) && is_string($_POST[$key]) ? wp_unslash($_POST[$key]) : '';
}

function authorize(string $action): void {
    if (!current_user_can(CAPABILITY)) {
        wp_die('Access denied.', '', ['response' => 403]);
    }
    check_admin_referer($action);
}

function finish(string $tab, string $message): void {
    set_transient('grit_notice_' . get_current_user_id(), $message, MINUTE_IN_SECONDS);
    wp_safe_redirect(admin_url('admin.php?page=' . PAGE . '&tab=' . $tab));
    exit;
}

function sites(): array {
    return (array) get_option('grit_sites', []);
}

function request(array $site, string $route, ?array $body = null) {
    $secret = base64_decode($site['secret'], true);
    if (!function_exists('sodium_crypto_secretbox_open') || !$secret || strlen($secret) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        return new \WP_Error('grit_credential', 'Save a new destination credential.');
    }
    $nonce = substr($secret, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $password = sodium_crypto_secretbox_open(substr($secret, strlen($nonce)), $nonce, hash('sha256', wp_salt('auth'), true));
    if ($password === false) {
        return new \WP_Error('grit_credential', 'Save a new credential after rotating the WordPress salts.');
    }
    $response = wp_safe_remote_request(add_query_arg('rest_route', '/grit-daily/v1/' . $route, $site['url'] . '/'), [
        'method' => $body === null ? 'GET' : 'POST',
        'redirection' => 0,
        'timeout' => 25,
        'headers' => [
            'Authorization' => 'Basic ' . base64_encode($site['user'] . ':' . $password),
            'Content-Type' => 'application/json',
        ],
        'body' => $body === null ? null : wp_json_encode($body),
    ]);
    if (is_wp_error($response)) {
        return new \WP_Error('grit_network', 'Destination request failed. Check the site URL and HTTPS connection.');
    }
    $code = wp_remote_retrieve_response_code($response);
    $data = json_decode(wp_remote_retrieve_body($response), true);
    if ($code < 200 || $code >= 300 || !is_array($data)) {
        $detail = is_array($data) && is_string($data['code'] ?? null) ? ' (' . sanitize_key($data['code']) . ')' : '';
        return new \WP_Error('grit_remote', 'Destination returned HTTP ' . $code . $detail . '.');
    }
    return $data;
}

function settings(): void {
    authorize('grit_settings');
    $sites = sites();
    $remove = input('remove');
    if (isset($sites[$remove])) {
        unset($sites[$remove]);
        update_option('grit_sites', $sites, false);
        finish('settings', 'Destination removed.');
    }
    if (input('save_updates')) {
        update_option('grit_github_updates', input('github_updates') === '1', false);
        delete_site_transient('update_plugins');
        finish('settings', 'GitHub update preference saved.');
    }
    $url = untrailingslashit(esc_url_raw(input('url'), ['https']));
    $parts = wp_parse_url($url);
    $user = trim(input('user'));
    $label = sanitize_text_field(input('label'));
    $password = preg_replace('/\s+/', '', input('password'));
    if (!$parts || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user'], $parts['pass']) ||
        isset($parts['user']) || isset($parts['query']) || isset($parts['fragment']) || !wp_http_validate_url($url) ||
        !$label || !$user || str_contains($user, ':') || !preg_match('/^[a-zA-Z0-9]{24}$/D', $password) ||
        !function_exists('sodium_crypto_secretbox')) {
        finish('settings', 'Provide a label, public HTTPS WordPress URL, username, and WordPress Application Password. PHP Sodium is required.');
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $site = ['url' => $url, 'label' => $label, 'user' => $user, 'secret' => base64_encode(
        $nonce . sodium_crypto_secretbox($password, $nonce, hash('sha256', wp_salt('auth'), true))
    )];
    $check = request($site, 'connection');
    if (is_wp_error($check) || !isset($check['upload'], $check['publish'])) {
        finish('settings', is_wp_error($check) ? $check->get_error_message() : 'The destination connector response was invalid.');
    }
    $site['capabilities'] = $check;
    $sites[hash('sha256', strtolower($url))] = $site;
    update_option('grit_sites', $sites, false);
    finish('settings', 'Destination connected.');
}

function field(string $label, string $name, string $type = 'text', bool $required = false): void {
    printf('<p><label>%s<br><input class="regular-text" name="%s" type="%s" %s></label></p>',
        esc_html($label), esc_attr($name), esc_attr($type), $required ? 'required' : '');
}

function screen(): void {
    if (!current_user_can(CAPABILITY)) {
        return;
    }
    $tab = isset($_GET['tab']) && $_GET['tab'] === 'settings' ? 'settings' : 'submit';
    $notice = get_transient('grit_notice_' . get_current_user_id());
    delete_transient('grit_notice_' . get_current_user_id());
    echo '<div class="wrap"><h1>Grit Daily Publishing Dashboard</h1><nav class="nav-tab-wrapper" aria-label="Publishing dashboard">';
    foreach (['submit' => 'Submit Article', 'settings' => 'Settings'] as $id => $title) {
        printf('<a class="nav-tab%s" href="%s">%s</a>', $tab === $id ? ' nav-tab-active' : '',
            esc_url(admin_url('admin.php?page=' . PAGE . '&tab=' . $id)), esc_html($title));
    }
    echo '</nav>';
    if ($notice) {
        echo '<div class="notice notice-info"><p>' . esc_html($notice) . '</p></div>';
    }
    if ($tab === 'settings') {
        settings_screen();
    } else {
        submission_screen();
    }
    echo '</div>';
}

function form(string $action): void {
    echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
    wp_nonce_field($action);
}

function settings_screen(): void {
    echo '<h2>GitHub release updates</h2><p>Updates come from the dashboard’s official GitHub Releases. The WordPress update scheduler installs them when enabled.</p>';
    form('grit_settings');
    echo '<label><input type="checkbox" name="github_updates" value="1" ' . checked((bool) get_option('grit_github_updates'), true, false) . '> Enable automatic dashboard updates</label>';
    submit_button('Save update preference', 'secondary', 'save_updates');
    echo '</form><h2>WordPress destinations</h2><p>Install and activate Grit Daily Connector on the destination, then create an Application Password for the publishing account.</p>';
    foreach (sites() as $id => $site) {
        form('grit_settings');
        printf('<p>%s (%s) <button type="submit" class="button" name="remove" value="%s">Remove</button></p>',
            esc_html($site['label']), esc_html($site['url']), esc_attr($id));
        echo '</form>';
    }
    form('grit_settings');
    field('Site label', 'label', 'text', true);
    field('WordPress HTTPS URL', 'url', 'url', true);
    field('WordPress username', 'user', 'text', true);
    field('Application Password', 'password', 'password', true);
    submit_button('Connect site');
    echo '</form>';
}

function submission_screen(): void {
    $sites = sites();
    echo '<h2>Article</h2>';
    form('grit_submit');
    field('Title', 'title', 'text', true);
    field('Slug', 'slug');
    echo '<p><label for="grit_content">Article body</label></p>';
    wp_editor('', 'grit_content', ['textarea_name' => 'content', 'media_buttons' => false, 'textarea_rows' => 14]);
    echo '<p><label>Excerpt<br><textarea name="excerpt" rows="3" cols="60"></textarea></label></p>';
    echo '<p><label>Optional plain-text document (.txt)<br><input name="document" type="file" accept=".txt,text/plain"></label></p>';
    echo '<p><label>Featured image (JPEG, PNG, GIF, WebP, up to 5 MB)<br><input name="image" type="file" accept="image/jpeg,image/png,image/gif,image/webp"></label></p>';
    echo '<h2>Destinations</h2>';
    foreach ($sites as $id => $site) {
        $prefix = 'destination[' . $id . ']';
        echo '<fieldset style="padding:12px;border:1px solid #c3c4c7;margin-bottom:12px"><legend>' . esc_html($site['label']) . '</legend>';
        echo '<label><input type="checkbox" name="' . esc_attr($prefix . '[selected]') . '" value="1"> Include this site</label>';
        foreach (['title' => 'Title override', 'slug' => 'Slug override', 'author' => 'Author ID', 'categories' => 'Category IDs (comma-separated)', 'tags' => 'Tag IDs (comma-separated)'] as $key => $label) {
            field($label, $prefix . '[' . $key . ']');
        }
        echo '<label>Status <select name="' . esc_attr($prefix . '[status]') . '"><option value="draft">Draft</option><option value="pending">Pending review</option><option value="future">Scheduled</option><option value="publish">Published</option></select></label>';
        field('Scheduled date and time (UTC)', $prefix . '[date]', 'datetime-local');
        echo '</fieldset>';
    }
    if ($sites) {
        echo '<p><label><input type="checkbox" name="confirm" value="1" required> I reviewed this article and its destination settings.</label></p>';
        submit_button('Queue selected destinations');
    } else {
        echo '<p>Connect a destination in Settings to queue an article.</p>';
    }
    echo '</form><h2>Recent submissions</h2>';
    foreach (get_posts(['post_type' => 'grit_submission', 'post_status' => 'private', 'numberposts' => 10]) as $record) {
        echo '<h3>' . esc_html($record->post_title) . '</h3><ul>';
        foreach ((array) get_post_meta($record->ID, '_grit_deliveries', true) as $id) {
            $job = get_post_meta($record->ID, '_grit_job_' . $id, true);
            if (!is_array($job)) {
                continue;
            }
            echo '<li>' . esc_html($job['label'] . ': ' . $job['state'] . ($job['detail'] ? ' — ' . $job['detail'] : ''));
            if (!empty($job['link'])) {
                echo ' <a href="' . esc_url($job['link']) . '">View post</a>';
            }
            echo '</li>';
        }
        echo '</ul>';
    }
}

function uploaded(string $field, int $limit): ?array {
    $file = $_FILES[$field] ?? [];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > $limit || !is_uploaded_file($file['tmp_name'])) {
        finish('submit', 'The ' . $field . ' could not be uploaded or exceeded its size limit.');
    }
    $bytes = file_get_contents($file['tmp_name']);
    if ($bytes === false || $bytes === '') {
        finish('submit', 'The ' . $field . ' is empty or unreadable.');
    }
    return ['bytes' => $bytes, 'name' => sanitize_file_name($file['name']), 'path' => $file['tmp_name']];
}

function submit(): void {
    authorize('grit_submit');
    $title = sanitize_text_field(input('title'));
    $raw = input('content');
    if (!$title || input('confirm') !== '1' || strlen($raw) > MB_IN_BYTES) {
        finish('submit', 'Supply a title, review the submission, and keep the article body under 1 MB.');
    }
    $document = uploaded('document', MB_IN_BYTES);
    if ($document && (strtolower(pathinfo($document['name'], PATHINFO_EXTENSION)) !== 'txt' ||
        str_contains($document['bytes'], chr(0)) || wp_check_invalid_utf8($document['bytes']) === '')) {
        finish('submit', 'Upload a UTF-8 plain-text (.txt) document.');
    }
    $allowed = wp_kses_allowed_html('post');
    foreach ($allowed as &$attributes) {
        unset($attributes['style'], $attributes['class'], $attributes['id']);
    }
    unset($attributes);
    $source = trim($raw) !== '' ? $raw : ($document ? esc_html($document['bytes']) : '');
    $content = wp_kses(wpautop($source), $allowed);
    if (trim(wp_strip_all_tags($content)) === '') {
        finish('submit', 'Enter an article body or upload a text document.');
    }
    $image = uploaded('image', 5 * MB_IN_BYTES);
    $asset = null;
    if ($image) {
        $mimes = ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
        $format = wp_check_filetype_and_ext($image['path'], $image['name'], $mimes);
        if (!in_array($format['type'], $mimes, true) || wp_get_image_mime($image['path']) !== $format['type']) {
            finish('submit', 'Use a valid JPEG, PNG, GIF, or WebP image.');
        }
        $asset = ['name' => $format['proper_filename'] ?: $image['name'], 'mime' => $format['type'], 'bytes' => base64_encode($image['bytes'])];
    }

    $jobs = [];
    $selection = isset($_POST['destination']) && is_array($_POST['destination']) ? wp_unslash($_POST['destination']) : [];
    foreach (sites() as $id => $site) {
        $fields = $selection[$id] ?? [];
        if (!is_array($fields) || ($fields['selected'] ?? '') !== '1') {
            continue;
        }
        $status = $fields['status'] ?? '';
        if (!in_array($status, ['draft', 'pending', 'future', 'publish'], true)) {
            finish('submit', 'Choose a valid destination status.');
        }
        $override = sanitize_text_field($fields['title'] ?? '');
        $post = [
            'title' => $override ?: $title,
            'content' => $content,
            'excerpt' => sanitize_textarea_field(input('excerpt')),
            'status' => $status,
        ];
        $slug = sanitize_title($fields['slug'] ?? '') ?: sanitize_title(input('slug'));
        if ($slug) {
            $post['slug'] = $slug;
        }
        if ($status === 'future') {
            $date = is_string($fields['date'] ?? null) ? $fields['date'] : '';
            $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $date, new \DateTimeZone('UTC'));
            if (!$time || $time->format('Y-m-d\TH:i') !== $date || $time->getTimestamp() <= time() + MINUTE_IN_SECONDS) {
                finish('submit', 'Scheduled posts need a valid UTC time more than one minute in the future.');
            }
            $post['date_gmt'] = $time->format('Y-m-d\TH:i:s');
        }
        foreach (['categories', 'tags', 'author'] as $field) {
            $value = $fields[$field] ?? '';
            if ($value === '') {
                continue;
            }
            $pattern = $field === 'author' ? '/^[1-9]\d*$/D' : '/^[1-9]\d*(?:\s*,\s*[1-9]\d*)*$/D';
            if (!is_string($value) || !preg_match($pattern, $value)) {
                finish('submit', 'Provide valid positive destination IDs for authors, categories, and tags.');
            }
            $post[$field] = $field === 'author' ? (int) $value : array_map('intval', explode(',', $value));
        }
        $jobs[$id] = ['label' => $site['label'], 'key' => wp_generate_uuid4(), 'post' => $post, 'state' => 'Queued', 'detail' => ''];
    }
    if (!$jobs) {
        finish('submit', 'Select at least one destination.');
    }
    $record = wp_insert_post([
        'post_type' => 'grit_submission',
        'post_status' => 'private',
        'post_title' => wp_slash($title),
        'post_author' => get_current_user_id(),
    ], true);
    if (is_wp_error($record)) {
        finish('submit', 'The submission could not be saved.');
    }
    $source = ['paste' => base64_encode($raw), 'document' => $document ? [
        'name' => $document['name'], 'bytes' => base64_encode($document['bytes']),
    ] : null];
    if (!add_post_meta($record, '_grit_source', $source, true) ||
        ($asset && !add_post_meta($record, '_grit_image', $asset, true)) ||
        !add_post_meta($record, '_grit_deliveries', array_keys($jobs), true)) {
        finish('submit', 'The submission could not be stored. No destinations were queued.');
    }
    foreach ($jobs as $id => $job) {
        if (!add_post_meta($record, '_grit_job_' . $id, wp_slash($job), true)) {
            finish('submit', 'A delivery record could not be saved. No destinations were queued.');
        }
    }
    $failed = 0;
    foreach ($jobs as $id => $job) {
        if (wp_schedule_single_event(time(), 'grit_dispatch', [$record, $id], true) !== true) {
            $job['state'] = 'Failed';
            $job['detail'] = 'WordPress could not schedule this delivery.';
            update_post_meta($record, '_grit_job_' . $id, wp_slash($job));
            $failed++;
        }
    }
    finish('submit', sprintf('Submission saved. %d queued, %d scheduling failures.', count($jobs) - $failed, $failed));
}

function dispatch(int $record, string $id): void {
    $meta = '_grit_job_' . $id;
    $job = get_post_meta($record, $meta, true);
    if (!is_array($job) || $job['state'] !== 'Queued') {
        return;
    }
    $site = sites()[$id] ?? null;
    $image = get_post_meta($record, '_grit_image', true);
    $result = $site ? request($site, 'deliver/' . $job['key'], ['post' => $job['post'], 'image' => $image ?: null]) :
        new \WP_Error('grit_missing', 'Destination was removed.');
    if (is_wp_error($result) || empty($result['id'])) {
        $job['state'] = 'Needs review';
        $job['detail'] = is_wp_error($result) ? $result->get_error_message() : 'Destination did not confirm a post ID.';
    } else {
        $job['state'] = 'Delivered';
        $job['detail'] = 'Post #' . absint($result['id']) . ' (' . sanitize_key($result['status'] ?? '') . ')';
        $job['link'] = esc_url_raw($result['link'] ?? '');
    }
    update_post_meta($record, $meta, wp_slash($job));
}
