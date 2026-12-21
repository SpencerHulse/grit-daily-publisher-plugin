<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('wp_ajax_grit_import_google_doc', __NAMESPACE__ . '\import_google_doc_ajax');

function google_docs_import_form(int $remaining): void {
    printf('<form data-grit-google-docs data-grit-nonce="%s" data-grit-limit="%d" hidden><h3>Import Google Docs links</h3>',
        esc_attr(wp_create_nonce('grit_import_google_doc')), $remaining);
    echo '<p>Paste one Google Docs share link per line. Set each document to Anyone with the link can view and allow downloads.</p>';
    echo '<p class="grit-field"><label><span>Google Docs share links</span><textarea rows="4" name="links" required></textarea></label></p>';
    caption_next_line_field();
    echo '<button type="submit" class="button button-primary">Import Google Docs for review</button> <a href="" data-grit-google-review hidden>Open imported drafts</a>';
    echo '<p aria-live="polite" data-grit-google-status></p><ul data-grit-google-errors></ul></form>';
}

function google_doc_share(string $link): ?array {
    $parts = strlen($link) <= 2048 ? wp_parse_url($link) : false;
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' ||
        isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) {
        return null;
    }
    $host = strtolower($parts['host'] ?? '');
    if (!in_array($host, ['docs.google.com', 'drive.google.com'], true)) {
        return null;
    }
    parse_str($parts['query'] ?? '', $query);
    $path = $parts['path'] ?? '';
    $id = '';
    if ($host === 'docs.google.com' &&
        preg_match('~^/document/(?:u/[0-9]+/)?d/([a-zA-Z0-9_-]{10,200})(?:/|$)~D', $path, $match)) {
        $id = $match[1];
    } elseif ($host === 'drive.google.com' && $path === '/open') {
        $id = $query['id'] ?? '';
    }
    if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{10,200}$/D', $id)) {
        return null;
    }
    $key = $query['resourcekey'] ?? '';
    return [
        'id' => $id,
        'resourcekey' => is_string($key) && preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $key) ? $key : '',
    ];
}

function google_export_url_allowed(string $url): bool {
    $parts = wp_parse_url($url);
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' ||
        isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) {
        return false;
    }
    $host = strtolower($parts['host'] ?? '');
    return $host === 'docs.google.com' || str_ends_with($host, '.googleusercontent.com');
}

function download_google_doc(array $share) {
    $url = 'https://docs.google.com/document/d/' . $share['id'] . '/export?format=docx';
    if ($share['resourcekey'] !== '') {
        $url = add_query_arg('resourcekey', $share['resourcekey'], $url);
    }
    $limit = SOURCE_DOCUMENT_LIMIT;
    for ($step = 0; $step < 4; $step++) {
        if (!google_export_url_allowed($url)) {
            return new \WP_Error('grit_google_access', 'Google redirected to a sign-in or unsupported page. Check the sharing settings.');
        }
        $response = wp_safe_remote_get($url, [
            'timeout' => 30, 'redirection' => 0, 'limit_response_size' => $limit + 1,
        ]);
        if (is_wp_error($response)) {
            return new \WP_Error('grit_google_network', 'WordPress could not reach Google Docs. Try again or upload the downloaded Word file.');
        }
        $status = wp_remote_retrieve_response_code($response);
        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            $location = wp_remote_retrieve_header($response, 'location');
            if (!is_string($location) || $location === '') {
                break;
            }
            $url = \WP_Http::make_absolute_url($location, $url);
            continue;
        }
        if ($status !== 200) {
            return new \WP_Error('grit_google_access', 'Google did not allow this export. Check sharing and download permissions.');
        }
        $bytes = wp_remote_retrieve_body($response);
        if (strlen($bytes) > $limit) {
            return new \WP_Error('grit_google_size', 'The exported Word document exceeds the 40 MB source limit.');
        }
        if (!str_starts_with($bytes, "PK\x03\x04")) {
            return new \WP_Error('grit_google_format', 'Google did not return a Word export. Check that this is a shareable Google Doc.');
        }
        return $bytes;
    }
    return new \WP_Error('grit_google_redirect', 'Google did not finish the Word export. Try downloading the file and uploading it instead.');
}

function import_google_doc_ajax(): void {
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access is required.', 403);
    }
    check_ajax_referer('grit_import_google_doc', 'nonce');
    $share = google_doc_share(trim(input('link')));
    if (!$share) {
        wp_send_json_error('Paste a Google Docs share link.', 400);
    }
    if (count(batch_drafts()) >= BATCH_LIMIT) {
        wp_send_json_error('There are already 10 articles awaiting review.', 400);
    }
    $bytes = download_google_doc($share);
    if (is_wp_error($bytes)) {
        wp_send_json_error($bytes->get_error_message(), 400);
    }
    $record = store_google_document($share, $bytes, input('caption_next_line') === '1');
    if (is_wp_error($record) || !$record) {
        wp_send_json_error(is_wp_error($record) ? $record->get_error_message() : 'WordPress could not save this draft.', 400);
    }
    wp_send_json_success(['title' => get_the_title($record)]);
}

function store_google_document(array $share, string $bytes, bool $captions, array $fields = [], bool $queue = false) {
    $path = tempnam(get_temp_dir(), temp_prefix('google'));
    if (!$path) {
        return new \WP_Error('grit_temp', 'Could not open an import file.');
    }
    try {
        $record = file_put_contents($path, $bytes) === strlen($bytes) ?
            save_batch_document(['name' => 'google-doc.docx', 'path' => $path, 'bytes' => $bytes], $share['id'], $captions, $fields, $queue) :
            new \WP_Error('grit_google_file', 'WordPress could not save the temporary export.');
    } finally {
        unlink($path);
    }
    return $record;
}
