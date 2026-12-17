<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('admin_post_grit_create_author', __NAMESPACE__ . '\create_destination_author');
add_action('wp_ajax_grit_create_author', __NAMESPACE__ . '\create_destination_author_ajax');

function authors_screen(): void {
    $outlets = default_outlet_accounts(sites());
    echo '<section class="grit-panel grit-author-form"><h2>Create an author</h2>';
    if (!$outlets) {
        echo '<p>Connect a WordPress destination in Settings to add an author.</p></section>';
        return;
    }
    echo '<p>Create a WordPress account with the Author role on one or more connected sites.</p>';
    form('grit_create_author');
    echo '<fieldset><legend><strong>Destinations</strong></legend><div class="grit-outlet-grid">';
    foreach ($outlets as $group => $site) {
        printf('<p><label><input type="checkbox" name="outlets[]" value="%s" data-grit-author-outlet="%s"><span>%s</span></label>
            <small data-grit-author-result></small></p>', esc_attr($group), esc_attr($site['label']), esc_html($site['label']));
    }
    echo '</div></fieldset><div class="grit-batch-fields">';
    field('Display name', 'name', 'text', true);
    field('WordPress username', 'login', 'text', true);
    field('Email', 'email', 'email', true);
    echo '</div><p class="grit-field"><label><span>Bio</span><textarea name="bio" rows="5"></textarea></label></p>';
    echo '<p class="grit-field"><label><span>Headshot (optional)</span><input type="file" name="headshot[0]" accept="image/jpeg,image/png,image/gif,image/webp"></label></p>';
    submit_button('Create author');
    echo '<p role="status" data-grit-author-progress></p>';
    echo '</form></section>';
}

function create_destination_author(): void {
    authorize('grit_create_author');
    $outlets = default_outlet_accounts(sites());
    $selection = is_array($_POST['outlets'] ?? null) ? wp_unslash($_POST['outlets']) : [];
    $targets = array_intersect_key($outlets, array_flip(array_filter($selection, 'is_string')));
    if (!$targets) {
        finish('authors', 'Choose at least one outlet.');
    }
    $payload = destination_author_payload();
    if (is_wp_error($payload)) {
        finish('authors', $payload->get_error_message());
    }
    $messages = [];
    foreach ($targets as $site) {
        $result = save_destination_author($site, $payload);
        $messages[] = $site['label'] . ' · ' . (is_wp_error($result) ? $result->get_error_message() : $result);
    }
    finish('authors', implode(' ', $messages));
}

function create_destination_author_ajax(): void {
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access is required.', 403);
    }
    check_ajax_referer('grit_create_author', '_wpnonce');
    $site = default_outlet_accounts(sites())[sanitize_key(input('outlet'))] ?? null;
    if (!$site) {
        wp_send_json_error('This outlet is unavailable.', 404);
    }
    $payload = destination_author_payload();
    $result = is_wp_error($payload) ? $payload : save_destination_author($site, $payload);
    if (is_wp_error($result)) {
        wp_send_json_error($result->get_error_message());
    }
    wp_send_json_success($result);
}

function destination_author_payload() {
    $name = sanitize_text_field(input('name'));
    $email = sanitize_email(input('email'));
    $login = sanitize_user(input('login'), true);
    if ($name === '' || !is_email($email) || !validate_username($login)) {
        return new \WP_Error('grit_author_invalid', 'Enter a display name, valid username, and email address.');
    }
    $file = batch_upload('headshot', 0, 5 * MB_IN_BYTES);
    $image = is_wp_error($file) ? $file : image_asset($file);
    if (is_wp_error($image)) {
        return $image;
    }
    $payload = ['name' => $name, 'email' => $email, 'login' => $login, 'bio' => sanitize_textarea_field(input('bio'))];
    if ($image) {
        $payload['headshot'] = $image;
    }
    return $payload;
}

function save_destination_author(array $site, array $payload) {
    $result = request($site, 'authors/create', $payload, timeout: 60);
    if (is_wp_error($result)) {
        return $result->get_error_code() === 'rest_no_route' ?
            new \WP_Error('rest_no_route', 'Update the destination Connector to 0.8.24 or later to create authors.') : $result;
    }
    $id = absint($result['id'] ?? 0);
    if (!$id) {
        return new \WP_Error('grit_author_unconfirmed', 'The destination did not confirm author creation. Check its Users page.');
    }
    $group = site_group($site['url']);
    invalidate_destination_lookups($group);
    $choices = saved_choices();
    $choices[$group]['library']['authors'][$id] = sanitize_text_field($result['name'] ?? $payload['name']);
    update_option('grit_destination_choices', $choices, false);
    return sprintf('%s created (author #%d).', $payload['name'], $id);
}
