<?php
namespace GritDailyDashboard;
defined('ABSPATH') || exit;

function input(string $key): string {
    return isset($_POST[$key]) && is_string($_POST[$key]) ? wp_unslash($_POST[$key]) : '';
}

function sites(): array {
    return (array) get_option('grit_sites', []);
}

function delivery_lock_name(string $scope): string {
    global $wpdb;
    return 'grit-send-' . substr(hash('sha256', DB_NAME . ':' . $wpdb->posts . ':' . $scope), 0, 48);
}

function site_group(string $url): string {
    return hash('sha256', strtolower((string) wp_parse_url($url, PHP_URL_HOST)) . ':' .
        (wp_parse_url($url, PHP_URL_PORT) ?? 443) . untrailingslashit((string) wp_parse_url($url, PHP_URL_PATH)));
}

function request(array $site, string $route, ?array $body = null, array $query = [], string $namespace = 'grit-daily/v1', int $timeout = 25, ?int &$total_pages = null) {
    if (isset($body['post']['content']) && is_string($body['post']['content'])) {
        $body['post']['content'] = article_embeds($body['post']['content']);
    }
    $secret = base64_decode($site['secret'], true);
    if (!function_exists('sodium_crypto_secretbox_open') || !$secret || strlen($secret) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        return new \WP_Error('grit_credential', 'Save a new destination credential.');
    }
    $nonce = substr($secret, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $password = sodium_crypto_secretbox_open(substr($secret, strlen($nonce)), $nonce, hash('sha256', wp_salt('auth'), true));
    if ($password === false) {
        return new \WP_Error('grit_credential', 'Save a new credential after rotating the WordPress salts.');
    }
    $url = add_query_arg(['rest_route' => '/' . $namespace . '/' . $route] + $query, $site['url'] . '/');
    $response = wp_safe_remote_request($url, [
        'method' => $body === null ? 'GET' : 'POST',
        'redirection' => 0,
        'timeout' => $timeout,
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
        $remote = is_array($data) && is_string($data['code'] ?? null) ? sanitize_key($data['code']) : '';
        return new \WP_Error($remote ?: 'grit_remote', delivery_failure((int) $code, $remote, $route), ['status' => $code,
            'delivery_stage' => is_array($data['data'] ?? null) && is_string($data['data']['grit_stage'] ?? null) ? $data['data']['grit_stage'] : '',
        ]);
    }
    $total_pages = absint(wp_remote_retrieve_header($response, 'x-wp-totalpages'));
    return $data;
}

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
