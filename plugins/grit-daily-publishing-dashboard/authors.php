<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('admin_post_grit_create_author', __NAMESPACE__ . '\create_destination_author');

function authors_screen(): void {
    $groups = destination_groups(sites());
    echo '<section class="grit-panel grit-author-form"><h2>Create an author</h2>';
    if (!$groups) {
        echo '<p>Connect a WordPress destination in Settings to add an author.</p></section>';
        return;
    }
    echo '<p>Create a WordPress account with the Author role on a connected site.</p>';
    form('grit_create_author');
    echo '<p class="grit-field"><label><span>Destination account</span><select name="account" required><option value="">Choose an outlet</option>';
    foreach ($groups as $accounts) {
        $site = reset($accounts);
        printf('<optgroup label="%s">', esc_attr($site['label']));
        foreach ($accounts as $id => $account) {
            printf('<option value="%s">%s · %s</option>', esc_attr($id), esc_html($account['label']), esc_html($account['user']));
        }
        echo '</optgroup>';
    }
    echo '</select></label></p><div class="grit-batch-fields">';
    field('Display name', 'name', 'text', true);
    field('WordPress username', 'login', 'text', true);
    field('Email', 'email', 'email', true);
    echo '</div><p class="grit-field"><label><span>Bio</span><textarea name="bio" rows="5"></textarea></label></p>';
    echo '<p class="grit-field"><label><span>Headshot (optional)</span><input type="file" name="headshot[0]" accept="image/jpeg,image/png,image/gif,image/webp"></label></p>';
    submit_button('Create author');
    echo '</form></section>';
}

function create_destination_author(): void {
    authorize('grit_create_author');
    $site = sites()[input('account')] ?? null;
    $name = sanitize_text_field(input('name'));
    $email = sanitize_email(input('email'));
    $login = sanitize_user(input('login'), true);
    if (!$site || $name === '' || !is_email($email) || !validate_username($login)) {
        finish('authors', 'Choose an outlet and enter a display name, valid username, and email address.');
    }
    $file = batch_upload('headshot', 0, 5 * MB_IN_BYTES);
    $image = is_wp_error($file) ? $file : image_asset($file);
    if (is_wp_error($image)) {
        finish('authors', $image->get_error_message());
    }
    $payload = ['name' => $name, 'email' => $email, 'login' => $login, 'bio' => sanitize_textarea_field(input('bio'))];
    if ($image) {
        $payload['headshot'] = $image;
    }
    $result = request($site, 'authors/create', $payload, timeout: 60);
    if (is_wp_error($result)) {
        finish('authors', $result->get_error_code() === 'rest_no_route' ?
            'Update the destination Connector to 0.8.24 or later to create authors.' : $result->get_error_message());
    }
    $id = absint($result['id'] ?? 0);
    if (!$id) {
        finish('authors', 'The destination did not confirm author creation. Check its Users page.');
    }
    $group = site_group($site['url']);
    $choices = saved_choices();
    $choices[$group]['library']['authors'][$id] = sanitize_text_field($result['name'] ?? $name);
    update_option('grit_destination_choices', $choices, false);
    finish('authors', sprintf('%s created on %s (author #%d).', $name, $site['label'], $id));
}
