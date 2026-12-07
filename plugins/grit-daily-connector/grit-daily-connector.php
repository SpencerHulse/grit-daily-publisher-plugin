<?php
/**
 * Plugin Name: Grit Daily Connector
 * Version: 0.1.0
 * Requires PHP: 8.1
 * Requires at least: 6.6
 */
namespace GritDailyConnector;

defined('ABSPATH') || exit;

add_action('rest_api_init', static function () {
    register_rest_route('grit-daily/v1', '/connection', [
        'methods' => 'GET',
        'permission_callback' => static fn() => current_user_can('edit_posts'),
        'callback' => static fn() => [
            'upload' => current_user_can('upload_files'),
            'publish' => current_user_can('publish_posts'),
            'seo' => defined('WPSEO_VERSION') ? 'yoast' : (defined('RANK_MATH_VERSION') ? 'rank-math' : null),
        ],
    ]);
    register_rest_route('grit-daily/v1', '/deliver/(?P<key>[a-f0-9-]{36})', [
        'methods' => 'POST',
        'permission_callback' => static fn() => current_user_can('edit_posts'),
        'callback' => __NAMESPACE__ . '\deliver',
    ]);
});

function deliver(\WP_REST_Request $request) {
    $data = $request->get_json_params();
    $post = $data['post'] ?? null;
    if (!is_array($post) || !in_array($post['status'] ?? '', ['draft', 'pending', 'future', 'publish'], true)) {
        return new \WP_Error('grit_invalid', 'Invalid post payload.', ['status' => 400]);
    }
    $key = 'grit_delivery_' . hash('sha256', $request['key']);
    $fingerprint = hash('sha256', $request->get_body());
    global $wpdb;
    // Claim with a single insert against the unique option_name index.
    $claim = $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
        $key,
        wp_json_encode(['hash' => $fingerprint, 'user' => get_current_user_id()])
    ));
    $receipt = json_decode((string) $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key
    )), true);
    if ($claim !== 1) {
        if (($receipt['hash'] ?? '') === $fingerprint && ($receipt['user'] ?? 0) === get_current_user_id() && isset($receipt['result'])) {
            return $receipt['result'];
        }
        return new \WP_Error('grit_conflict', 'Delivery already claimed. Check the destination before resubmitting.', ['status' => 409]);
    }

    $media = $data['image'] ?? null;
    if (is_array($media)) {
        $binary = base64_decode($media['bytes'] ?? '', true);
        $name = sanitize_file_name($media['name'] ?? '');
        if (!$binary || strlen($binary) > 5 * MB_IN_BYTES || !$name) {
            return new \WP_Error('grit_image', 'Invalid image or image exceeds 5 MB.', ['status' => 400]);
        }
        $upload = new \WP_REST_Request('POST', '/wp/v2/media');
        $upload->set_header('Content-Disposition', 'attachment; filename="' . $name . '"');
        $upload->set_header('Content-Type', sanitize_mime_type($media['mime'] ?? ''));
        $upload->set_body($binary);
        $uploaded = rest_do_request($upload);
        if ($uploaded->is_error()) {
            return $uploaded;
        }
        $post['featured_media'] = $uploaded->get_data()['id'];
    }

    $create = new \WP_REST_Request('POST', '/wp/v2/posts');
    $create->set_body_params(array_intersect_key($post, array_flip([
        'title', 'content', 'excerpt', 'slug', 'status', 'date_gmt', 'categories', 'tags', 'author', 'featured_media',
    ])));
    $response = rest_do_request($create);
    if ($response->is_error()) {
        return $response;
    }
    $created = $response->get_data();
    $result = array_intersect_key($created, array_flip(['id', 'link', 'status', 'featured_media']));
    $receipt['result'] = $result;
    $wpdb->update($wpdb->options, ['option_value' => wp_json_encode($receipt)], ['option_name' => $key]);
    return $result;
}
