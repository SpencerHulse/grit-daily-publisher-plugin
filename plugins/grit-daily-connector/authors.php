<?php
namespace GritDailyConnector;

defined('ABSPATH') || exit;

function can_create_author() {
    $admin = require_admin();
    if (is_wp_error($admin)) {
        return $admin;
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    return current_user_can('create_users') && current_user_can('promote_users') &&
        isset(get_editable_roles()['author'])
        ? true : delivery_error('grit_author_permission', 'The destination account cannot create authors.', 403);
}

function create_author(\WP_REST_Request $request) {
    $data = $request->get_json_params();
    $name = sanitize_text_field($data['name'] ?? '');
    $login = sanitize_user(is_string($data['login'] ?? null) ? $data['login'] : '', true);
    $email = sanitize_email(is_string($data['email'] ?? null) ? $data['email'] : '');
    if ($name === '' || !validate_username($login) || strlen($login) > 60 || !is_email($email) || !get_role('author')) {
        return delivery_error('grit_author_invalid', 'Enter a display name, valid username, and email address.', 400);
    }
    $lock = 'grit-author-' . substr(hash('sha256', DB_NAME . ':' . get_current_blog_id()), 0, 48);
    if (!lock_delivery($lock)) {
        return delivery_error('grit_author_busy', 'Another author is already being created on this site.', 409);
    }
    try {
        if (username_exists($login) || email_exists($email)) {
            return delivery_error('grit_author_exists', 'That username or email already belongs to a destination user.', 409);
        }
        $attachment = 0;
        if (isset($data['headshot'])) {
            $attachment = create_author_headshot($data['headshot'], $name);
            if (is_wp_error($attachment)) {
                return $attachment;
            }
        }
        $id = wp_insert_user([
            'user_login' => wp_slash($login), 'user_email' => $email, 'display_name' => wp_slash($name),
            'description' => wp_slash(sanitize_textarea_field($data['bio'] ?? '')),
            'user_pass' => wp_generate_password(32, true, true), 'role' => 'author',
        ]);
        if (is_wp_error($id)) {
            if ($attachment) {
                wp_delete_attachment($attachment, true);
            }
            return $id;
        }
        if ($attachment) {
            update_user_meta($id, '_grit_author_headshot', $attachment);
        }
        return ['id' => $id, 'name' => $name];
    } finally {
        unlock_delivery($lock);
    }
}

function create_author_headshot($image, string $name) {
    if (!current_user_can('upload_files')) {
        return delivery_error('grit_upload_permission', 'The destination account cannot upload headshots.', 403);
    }
    $encoded = is_array($image) ? ($image['bytes'] ?? '') : '';
    $bytes = is_string($encoded) && strlen($encoded) <= 4 * (int) ceil(5 * MB_IN_BYTES / 3) ? base64_decode($encoded, true) : false;
    $filename = is_array($image) && is_string($image['name'] ?? null) ? sanitize_file_name($image['name']) : '';
    if (!$bytes || strlen($bytes) > 5 * MB_IN_BYTES || !$filename) {
        return delivery_error('grit_author_headshot', 'Choose a valid headshot of up to 5 MB.', 400);
    }
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $path = wp_tempnam($filename);
    if (!$path) {
        return delivery_error('grit_author_headshot', 'The destination could not prepare the headshot upload.', 500);
    }
    try {
        if (file_put_contents($path, $bytes) !== strlen($bytes) || !in_array(wp_get_image_mime($path), inline_image_mimes(), true)) {
            return delivery_error('grit_author_headshot', 'Choose a JPEG, PNG, GIF, or WebP headshot.', 400);
        }
        return media_handle_sideload(['name' => $filename, 'tmp_name' => $path], 0, $name);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
}

add_filter('get_avatar_data', static function (array $args, $identity): array {
    if (!empty($args['force_default'])) {
        return $args;
    }
    if ($identity instanceof \WP_Comment) {
        $identity = $identity->user_id ?: $identity->comment_author_email;
    }
    $user = match (true) {
        $identity instanceof \WP_User => $identity,
        $identity instanceof \WP_Post => get_user_by('id', $identity->post_author),
        is_numeric($identity) => get_user_by('id', (int) $identity),
        is_string($identity) && is_email($identity) => get_user_by('email', $identity),
        default => false,
    };
    $attachment = $user ? (int) get_user_meta($user->ID, '_grit_author_headshot', true) : 0;
    $url = $attachment ? wp_get_attachment_image_url($attachment, [(int) $args['width'], (int) $args['height']]) : false;
    if ($url) {
        $args['url'] = $url;
        $args['found_avatar'] = true;
    }
    return $args;
}, 10, 2);

add_action('rest_api_init', static function () {
    register_rest_route('grit-daily/v1', '/authors/directory', [
        'methods' => 'GET',
        'permission_callback' => __NAMESPACE__ . '\can_manage_authors',
        'callback' => __NAMESPACE__ . '\author_directory',
    ]);
    register_rest_route('grit-daily/v1', '/authors/(?P<id>[1-9][0-9]*)', [
        'methods' => 'GET,POST',
        'permission_callback' => __NAMESPACE__ . '\can_manage_authors',
        'callback' => __NAMESPACE__ . '\author_profile',
    ]);
});

function can_manage_authors() {
    return current_user_can('manage_options') && current_user_can('list_users') && current_user_can('edit_users')
        ? true : delivery_error('grit_author_permission', 'Administrator access is required to manage authors.', 403);
}

function author_directory(\WP_REST_Request $request): array {
    $term = str_replace('*', '', sanitize_text_field($request->get_param('term') ?? ''));
    $page = max(1, (int) $request->get_param('pg'));
    $args = [
        'number' => 20, 'paged' => $page,
        'orderby' => ['display_name' => 'ASC', 'ID' => 'ASC'],
    ];
    if ($term !== '') {
        $args['search'] = '*' . $term . '*';
        $args['search_columns'] = ['display_name', 'user_login'];
    }
    $query = new \WP_User_Query($args);
    $items = [];
    foreach ($query->get_results() as $user) {
        if (editable_author($user)) {
            $items[] = ['id' => $user->ID, 'name' => $user->display_name, 'login' => $user->user_login];
        }
    }
    return ['profile_edit' => true, 'items' => $items, 'more' => $page * 20 < $query->get_total()];
}

function editable_author($user): bool {
    return $user && current_user_can('edit_user', $user->ID)
        && (!is_multisite() || is_user_member_of_blog($user->ID));
}

function author_profile(\WP_REST_Request $request) {
    $id = (int) $request->get_url_params()['id'];
    $user = get_userdata($id);
    if (!editable_author($user)) {
        return delivery_error('grit_author_permission', 'Select an editable account.', 403);
    }
    if ($request->get_method() !== 'POST') {
        return ['id' => $id, 'name' => $user->display_name, 'login' => $user->user_login,
            'profile_edit' => true, 'bio' => $user->description,
            'headshot' => wp_get_attachment_image_url((int) get_user_meta($id, '_grit_author_headshot', true), 'thumbnail')];
    }
    $data = $request->get_json_params();
    if (!is_array($data) || array_diff(array_keys($data), ['bio', 'headshot']) || !is_string($data['bio'] ?? null)) {
        return delivery_error('grit_profile_invalid', 'Only the bio and headshot can be edited. Update the Dashboard to 0.8.51 or later.', 400);
    }
    return save_profile_fields($user, $data);
}

function save_profile_fields(\WP_User $user, array $data) {
    $id = $user->ID;
    $attachment = isset($data['headshot']) ? create_author_headshot($data['headshot'], $user->display_name) : 0;
    if (is_wp_error($attachment)) {
        return $attachment;
    }
    if (isset($data['bio']) && $data['bio'] !== $user->description) {
        $bio = wp_kses_post($data['bio']);
        if ($bio !== $user->description && !update_user_meta($id, 'description', wp_slash($bio))) {
            if ($attachment) {
                wp_delete_attachment($attachment, true);
            }
            return delivery_error('grit_profile_save', 'The bio could not be saved.', 500);
        }
    }
    if ($attachment && !update_user_meta($id, '_grit_author_headshot', $attachment)) {
        wp_delete_attachment($attachment, true);
        return delivery_error('grit_profile_photo', 'Check the bio. The headshot could not be saved.', 500);
    }
    return ['id' => $id, 'name' => $user->display_name];
}

add_action('rest_api_init', static function () {
    foreach (['match', 'sync'] as $operation) {
        register_rest_route('grit-daily/v1', '/authors/' . $operation, [
            'methods' => 'POST',
            'permission_callback' => __NAMESPACE__ . '\can_manage_authors',
            'callback' => static fn($request) => profile_by_email($request, $operation === 'sync'),
        ]);
    }
});

function profile_by_email(\WP_REST_Request $request, bool $save) {
    $data = $request->get_json_params();
    $email = $data['email'] ?? '';
    if (!is_string($email) || !is_email($email)) {
        return delivery_error('grit_profile_email', 'Enter a valid email address.', 400);
    }
    $user = get_user_by('email', $email);
    if (!editable_author($user) || strcasecmp($email, $user->user_email) !== 0) {
        return ['matched' => false];
    }
    if (!$save) {
        return ['matched' => true, 'id' => $user->ID, 'name' => $user->display_name, 'login' => $user->user_login];
    }
    if (($data['id'] ?? null) !== $user->ID) {
        return ['matched' => false];
    }
    if (array_diff(array_keys($data), ['email', 'id', 'bio', 'headshot']) ||
        (!isset($data['headshot']) && !isset($data['bio'])) ||
        (isset($data['bio']) && (!is_string($data['bio']) || trim(wp_kses_post($data['bio'])) === ''))) {
        return delivery_error('grit_profile_invalid', 'Provide a bio or headshot.', 400);
    }
    return save_profile_fields($user, $data);
}
