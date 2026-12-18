<?php
namespace GritDailyConnector;

defined('ABSPATH') || exit;

const INLINE_IMAGE_LIMIT = 5 * MB_IN_BYTES;

add_action('rest_api_init', static function () {
    register_rest_route('grit-daily/v1', '/inline-ticket', [
        'methods' => 'POST',
        'permission_callback' => __NAMESPACE__ . '\require_admin',
        'callback' => __NAMESPACE__ . '\issue_inline_ticket',
    ]);
    register_rest_route('grit-daily/v1', '/inline-upload', [
        'methods' => 'POST',
        'permission_callback' => __NAMESPACE__ . '\validate_inline_ticket',
        'callback' => __NAMESPACE__ . '\receive_inline_image',
        'show_in_index' => false,
    ]);
});

function inline_image_mimes(): array {
    return ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
}

function issue_inline_ticket(\WP_REST_Request $request) {
    if (!current_user_can('upload_files')) {
        return delivery_error('grit_upload_permission', 'The administrator account cannot upload images.', 403);
    }
    $data = $request->get_json_params();
    $image = $data['image'] ?? [];
    $origin = $data['origin'] ?? '';
    if (!is_array($image) || !is_string($origin) ||
        !preg_match('~^https?://[a-z0-9.-]+(?::[0-9]{1,5})?$~iD', $origin) ||
        !is_string($image['id'] ?? null) || !wp_is_uuid($image['id'], 4) ||
        !is_string($image['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $image['sha256']) ||
        !is_int($image['size'] ?? null) || $image['size'] < 1 || $image['size'] > INLINE_IMAGE_LIMIT) {
        return delivery_error('grit_inline_image', 'Invalid inline image or origin.', 400);
    }
    $secret = wp_salt('auth');
    $user = get_current_user_id();
    $ref = hash_hmac('sha256', $user . ':' . $origin . ':' . $image['id'] . ':' . $image['sha256'], $secret);
    $claims = [
        'ref' => $ref, 'user' => $user, 'origin' => $origin, 'sha256' => $image['sha256'],
        'size' => $image['size'], 'expires' => time() + 10 * MINUTE_IN_SECONDS,
    ];
    $payload = base64_encode(wp_json_encode($claims));
    return ['reference' => $ref, 'ticket' => $payload . '.' . hash_hmac('sha256', $payload, $secret)];
}

function inline_ticket_claims(\WP_REST_Request $request) {
    $ticket = $request->get_param('ticket');
    if (!is_string($ticket) || strlen($ticket) > 1200 || !str_contains($ticket, '.')) {
        return delivery_error('grit_inline_ticket', 'The inline image upload needs a valid ticket.', 403);
    }
    [$payload, $signature] = explode('.', $ticket, 2);
    if (!hash_equals(hash_hmac('sha256', $payload, wp_salt('auth')), $signature)) {
        return delivery_error('grit_inline_ticket', 'The inline image upload ticket is invalid.', 403);
    }
    $claims = json_decode((string) base64_decode($payload, true), true);
    if (!is_array($claims) || ($claims['expires'] ?? 0) <= time() ||
        ($claims['origin'] ?? '') !== $request->get_header('origin') ||
        !user_can((int) ($claims['user'] ?? 0), 'manage_options') ||
        !user_can((int) $claims['user'], 'upload_files')) {
        return delivery_error('grit_inline_ticket', 'The upload ticket expired or is unavailable for this site.', 403);
    }
    return $claims;
}

function validate_inline_ticket(\WP_REST_Request $request) {
    $claims = inline_ticket_claims($request);
    return is_wp_error($claims) ? $claims : true;
}

function receive_inline_image(\WP_REST_Request $request) {
    $claims = inline_ticket_claims($request);
    if (is_wp_error($claims)) {
        return $claims;
    }
    $file = $request->get_file_params()['file'] ?? [];
    $path = $file['tmp_name'] ?? '';
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path) ||
        filesize($path) !== $claims['size'] || hash_file('sha256', $path) !== $claims['sha256']) {
        return delivery_error('grit_inline_image', 'The uploaded image does not match the ticket.', 400);
    }
    $format = wp_check_filetype_and_ext($path, $file['name'], inline_image_mimes());
    if (!$format['type'] || wp_get_image_mime($path) !== $format['type']) {
        return delivery_error('grit_inline_image', 'Choose a valid JPEG, PNG, GIF, or WebP image.', 400);
    }
    $lock = 'grit-inline-' . substr($claims['ref'], 0, 48);
    if (!lock_delivery($lock)) {
        return delivery_error('grit_media_busy', 'This image is already uploading. Retry shortly.', 409);
    }
    $original_user = get_current_user_id();
    try {
        wp_set_current_user((int) $claims['user']);
        $attachment = find_operation_post($claims['ref'], 'attachment');
        if ($attachment) {
            return ['reference' => $claims['ref']];
        }
        // Persist a claim before writing media so that an interrupted upload cannot be duplicated.
        $key = 'grit_inline_' . $claims['ref'];
        if (!add_option($key, 'uploading', '', false)) {
            return delivery_error('grit_uncertain', 'Check the destination Media Library before retrying this image.', 409);
        }
        $upload = new \WP_REST_Request('POST', '/wp/v2/media');
        $file['type'] = $format['type'];
        if (!empty($format['proper_filename'])) {
            $file['name'] = $format['proper_filename'];
        }
        $upload->set_file_params(['file' => $file]);
        $upload->set_body_params(['alt_text' => sanitize_text_field($request->get_param('alt'))]);
        $result = rest_write_with_meta($upload, 'attachment', [
            '_grit_operation' => $claims['ref'], '_grit_inline_media' => '1',
        ]);
        if ($result->is_error()) {
            return $result->as_error();
        }
        return ['reference' => $claims['ref']];
    } finally {
        wp_set_current_user($original_user);
        unlock_delivery($lock);
    }
}

function apply_attachment_captions(string $html, array $captions, bool $formatted = false): string {
    if (!$captions) {
        return $html;
    }
    $image = <<<'REGEX'
<img\b(?:[^>"']|"[^"]*"|'[^']*')*>
REGEX;
    $pattern = '~\[caption\b[^\]]*\].*?\[/caption\]|<figure\b[^>]*>.*?</figure>|<a\b[^>]*>\s*(' .
        $image . ')\s*</a>|(' . $image . ')~is';
    $html = preg_replace_callback($pattern, static function (array $match) use ($captions, $formatted): string {
        $image = ($match[1] ?? '') ?: ($match[2] ?? '');
        if ($image === '') {
            return $match[0];
        }
        $tag = new \WP_HTML_Tag_Processor($image);
        $tag->next_tag('IMG');
        $classes = (string) $tag->get_attribute('class');
        if (!preg_match('/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $classes, $id) || empty($captions[(int) $id[1]])) {
            return $match[0];
        }
        $attachment = (int) $id[1];
        $width = (int) (wp_get_attachment_metadata($attachment)['width'] ?? 0);
        if ($width < 1) {
            return $match[0];
        }
        $caption = str_replace(['[', ']'], ['&#91;', '&#93;'], $formatted ? $captions[$attachment] : esc_html($captions[$attachment]));
        return sprintf('[caption id="attachment_%d" width="%d"]%s %s[/caption]', $attachment, $width, $match[0], $caption);
    }, $html) ?? $html;
    return preg_replace('~<p>\s*(\[caption\b[^\]]*\](?:(?!\[/caption\]).)*\[/caption\])\s*</p>~is', '$1', $html) ?? $html;
}

function render_inline_media(string $html, array $references, string $caption = '') {
    $images = new \WP_HTML_Tag_Processor($html);
    $urls = [];
    $captions = [];
    while ($images->next_tag('IMG')) {
        $marker = $images->get_attribute('data-grit-inline');
        if ($marker === null) {
            continue;
        }
        $reference = is_string($marker) ? ($references[$marker] ?? '') : '';
        if (!is_string($reference) || !preg_match('/^[a-f0-9]{64}$/D', $reference)) {
            return delivery_error('grit_inline_missing', 'An inline image is missing from this destination.', 400);
        }
        if (!isset($urls[$reference])) {
            $id = find_operation_post($reference, 'attachment');
            $attachment = $id ? get_post($id) : null;
            $url = $id ? wp_get_attachment_url($id) : false;
            if (!$attachment || !$url || (int) $attachment->post_author !== get_current_user_id() ||
                get_post_meta($id, '_grit_inline_media', true) !== '1' || get_post_status($id) === 'trash') {
                return delivery_error('grit_inline_missing', 'An inline image is missing from this destination.', 400);
            }
            if ($caption !== '' && trim($attachment->post_excerpt) === '') {
                $updated = wp_update_post(['ID' => $id, 'post_excerpt' => wp_slash($caption)], true);
                if (is_wp_error($updated)) {
                    return $updated;
                }
            }
            $credit = trim($attachment->post_excerpt) ?: $caption;
            if ($credit !== '') {
                $captions[$id] = sanitize_text_field($credit);
            }
            $urls[$reference] = [$url, $id];
        }
        [$url, $id] = $urls[$reference];
        $images->set_attribute('src', $url);
        $images->add_class('wp-image-' . $id);
        $images->remove_attribute('data-grit-inline');
        $images->remove_attribute('srcset');
        $images->remove_attribute('sizes');
    }
    return apply_attachment_captions($images->get_updated_html(), $captions);
}
