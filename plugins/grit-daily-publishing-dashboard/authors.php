<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('admin_post_grit_create_author', __NAMESPACE__ . '\create_destination_author');
add_action('wp_ajax_grit_create_author', __NAMESPACE__ . '\create_destination_author_ajax');

function authors_screen(): void {
    $outlets = default_outlet_accounts(sites());
    $mode = in_array($_GET['mode'] ?? '', ['edit', 'sync'], true) ? $_GET['mode'] : '';
    $url = admin_url('admin.php?page=' . PAGE . '&tab=authors');
    echo '<section class="grit-panel ' . ($mode ? 'grit-author-editor' : 'grit-author-form') . '">';
    echo '<nav class="grit-author-modes" aria-label="Author tools">';
    foreach (['Create author' => $url, 'Edit profile' => $url . '&mode=edit', 'Update across sites' => $url . '&mode=sync'] as $label => $href) {
        printf('<a href="%s"%s>%s</a>', esc_url($href), $href === ($mode ? $url . '&mode=' . $mode : $url) ? ' aria-current="page"' : '', esc_html($label));
    }
    echo '</nav>';
    if (!$outlets) {
        echo '<p>Connect a WordPress destination in Settings to manage authors.</p></section>';
        return;
    }
    if ($mode === 'sync') {
        profile_sync_screen($outlets);
        echo '</section>';
        return;
    }
    if ($mode === 'edit') {
        author_editor($outlets, $url . '&mode=edit');
        echo '</section>';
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
    echo '</div><p class="description">Username and email are editable. Use a verified address for account access or mail. Placeholder addresses cannot receive password resets with Connector 0.8.89 or later.</p><p class="grit-field"><label><span>Bio</span><textarea name="bio" rows="5"></textarea></label></p>';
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

function destination_author_payload(bool $editing = false) {
    if ($editing) {
        if (!is_string($_POST['bio'] ?? null)) {
            return new \WP_Error('grit_missing_bio', 'The bio field is missing. Please reload the profile.');
        }
        $payload = ['bio' => input('bio')];
    } else {
        $name = sanitize_text_field(input('name'));
        $email = trim(input('email'));
        $login = sanitize_user(input('login'), true);
        if ($name === '' || !is_email($email) || !validate_username($login)) {
            return new \WP_Error('grit_author_invalid', 'Enter a display name, valid username, and email address.');
        }
        $payload = ['name' => $name, 'email' => $email, 'login' => $login, 'bio' => sanitize_textarea_field(input('bio'))];
    }
    $file = batch_upload('headshot', 0, 5 * MB_IN_BYTES);
    $image = is_wp_error($file) ? $file : image_asset($file);
    if (is_wp_error($image)) {
        return $image;
    }
    if ($image) {
        $payload['headshot'] = $image;
    }
    return $payload;
}

function save_destination_author(array $site, array $payload, int $target = 0) {
    $placeholder = !$target && str_ends_with(strtolower($payload['email'] ?? ''),'@placeholder.com');
    $route = $target ? 'authors/'.$target : ($placeholder ? 'authors/create-placeholder' : 'authors/create');
    $result = request($site, $route, $payload, timeout: 60);
    if ($placeholder && is_wp_error($result) && $result->get_error_code()==='rest_no_route') {
        return new \WP_Error('grit_placeholder','Update the Connector to 0.8.89 for placeholder protection or enter a verified address.');
    }
    if (is_wp_error($result)) {
        return $result->get_error_code() === 'rest_no_route' ?
            new \WP_Error('rest_no_route', $target ? 'Update the Connector to 0.8.51 or later to edit authors.' : 'Update the destination Connector to 0.8.24 or later to create authors.') : $result;
    }
    $id = absint($result['id'] ?? 0);
    if ($target && $id !== $target) {
        return new \WP_Error('grit_author_unconfirmed', 'The destination did not confirm the author update.');
    }
    if ($target) {
        return sprintf('Profile updated on %s (#%d).', $site['label'], $id);
    }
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

function author_editor(array $outlets, string $url): void {
    $group = sanitize_key($_GET['outlet'] ?? '');
    $term = sanitize_text_field(wp_unslash($_GET['term'] ?? ''));
    $page = max(1, (int) ($_GET['pg'] ?? 1));
    $id = absint($_GET['profile'] ?? 0);
    echo '<form method="get" class="grit-author-picker">';
    printf('<input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="authors"><input type="hidden" name="mode" value="edit">', esc_attr(PAGE));
    echo '<label>Outlet<select required name="outlet"><option value="">Choose an outlet</option>';
    foreach ($outlets as $key => $site) {
        printf('<option value="%s"%s>%s</option>', esc_attr($key), selected($group, $key, false), esc_html($site['label']));
    }
    echo '</select></label>';
    printf('<label>Name or username<input type="search" name="term" value="%s" placeholder="All accounts"></label>', esc_attr($term));
    echo '<button class="button button-primary">Find accounts</button></form>';
    if (!isset($outlets[$group])) {
        return;
    }
    $site = $outlets[$group];
    $url = add_query_arg(['outlet' => $group, 'term' => rawurlencode($term), 'pg' => $page], $url);
    $result = $id ? request($site, 'authors/' . $id)
        : request($site, 'authors/directory', null, ['term' => rawurlencode($term), 'pg' => $page]);
    if (is_wp_error($result)) {
        echo '<p role="alert">' . esc_html($result->get_error_code() === 'rest_no_route'
            ? 'Update this outlet’s Connector to 0.8.51 or later in Settings to edit authors.' : $result->get_error_message()) . '</p>';
        return;
    }
    if (empty($result['profile_edit'])) {
        echo '<p role="alert">Update this outlet’s Connector to 0.8.51 or later in Settings to edit profiles.</p>';
        return;
    }
    echo '<h2>' . esc_html($site['label']) . '</h2>';
    if (!$id) {
        if (empty($result['items'])) {
            echo '<p>No matching accounts.</p>';
        }
        foreach ($result['items'] as $item) {
            printf('<a class="grit-author-row" href="%s"><strong>%s</strong> @%s <span>Edit →</span></a>',
                esc_url(add_query_arg('profile', absint($item['id']), $url)), esc_html($item['name']), esc_html($item['login']));
        }
        foreach ([-1 => 'Previous', 1 => 'Next'] as $delta => $label) {
            if ($delta < 0 ? $page > 1 : !empty($result['more'])) {
                printf('<a class="button" href="%s">%s</a> ', esc_url(add_query_arg('pg', $page + $delta, $url)), esc_html($label));
            }
        }
        return;
    }
    if ((int) ($result['id'] ?? 0) !== $id) {
        echo '<p>Could not verify this author.</p>';
        return;
    }
    printf('<p><a href="%s">← Accounts</a> · @%s</p>', esc_url($url), esc_html($result['login']));
    form('grit_update_author');
    printf('<input type="hidden" name="outlet" value="%s"><input type="hidden" name="profile" value="%d">', esc_attr($group), $id);
    wp_nonce_field("profile-$group-$id", 'profile_nonce', false);
    echo '<h3>' . esc_html($result['name']) . '</h3>';
    printf('<p class="grit-field"><label><span>Bio</span><textarea name="bio" rows="6">%s</textarea></label></p>', esc_textarea($result['bio']));
    if (!empty($result['headshot'])) {
        printf('<img width="72" alt="Current headshot" src="%s">', esc_url($result['headshot']));
    }
    echo '<p class="grit-field"><label><span>Replace headshot (optional)</span><input type="file" name="headshot[0]" accept="image/jpeg,image/png,image/gif,image/webp"></label></p>';
    submit_button('Save changes on ' . esc_html($site['label']));
    echo '</form>';
}

add_action('admin_post_grit_update_author', static function () {
    authorize('grit_update_author');
    $group = sanitize_key(input('outlet'));
    $id = absint(input('profile'));
    check_admin_referer("profile-$group-$id", 'profile_nonce');
    $site = default_outlet_accounts(sites())[$group] ?? null;
    if (!$site || !$id) {
        finish('authors&mode=edit', 'Choose an available outlet and author.');
    }
    $payload = destination_author_payload(true);
    $result = is_wp_error($payload) ? $payload : save_destination_author($site, $payload, $id);
    finish("authors&mode=edit&outlet=$group&profile=$id", is_wp_error($result) ? $result->get_error_message() : $result);
});

function profile_sync_screen(array $outlets): void {
    echo '<h2>Update across sites</h2><p>Find accounts by exact email on all connected outlets. Review the matches before saving.</p>';
    echo '<form id="grit-profile-find" class="grit-author-picker" method="post">';
    wp_nonce_field('grit_profile_sync', '_wpnonce', false);
    echo '<label>Account email<input type="email" name="email" required></label><button class="button">Find accounts</button></form>';
    echo '<form id="grit-profile-sync" method="post" hidden><fieldset disabled>';
    echo '<label><input type="checkbox" data-all> Select all matches</label>';
    foreach ($outlets as $group => $site) {
        printf('<label class="grit-author-row"><input type="checkbox" disabled value="%s"><strong>%s</strong><span>Waiting</span></label>', esc_attr($group), esc_html($site['label']));
    }
    echo '<p>Leave either field blank to keep its current value on each site.</p>
        <p class="grit-field"><label><span>New bio</span><textarea name="bio" rows="5"></textarea></label></p>
        <p class="grit-field"><label><span>New headshot (up to 5 MB)</span><input type="file" name="headshot[0]" accept="image/jpeg,image/png,image/gif,image/webp"></label></p>
        <button class="button button-primary">Update selected accounts</button></fieldset></form>
        <p id="grit-sync-status" role="status"></p>';
}

add_action('wp_ajax_grit_profile_sync', static function () {
    check_ajax_referer('grit_profile_sync', '_wpnonce');
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access required.', 403);
    }
    $site = default_outlet_accounts(sites())[sanitize_key(input('outlet'))] ?? null;
    $email = trim(input('email'));
    if (!$site || !is_email($email)) {
        wp_send_json_error('Check the outlet and email address.');
    }
    $payload = ['email' => $email];
    $save = input('operation') === 'save';
    if ($save) {
        $fields = destination_author_payload(true);
        if (is_wp_error($fields)) {
            wp_send_json_error($fields->get_error_message());
        }
        if (trim($fields['bio']) === '') {
            unset($fields['bio']);
        }
        if (!$fields || !absint(input('profile'))) {
            wp_send_json_error('Choose an account and enter a bio or select a headshot.');
        }
        $payload += ['id' => absint(input('profile'))] + $fields;
    }
    $result = request($site, $save ? 'authors/sync' : 'authors/match', $payload, timeout: $save ? 60 : 15);
    if (is_wp_error($result)) {
        wp_send_json_error($result->get_error_code() === 'rest_no_route' ?
            'Update Connector to 0.8.52 or later.' : $result->get_error_message());
    }
    if ($save && ($result['id'] ?? null) !== $payload['id']) {
        wp_send_json_error('Update unconfirmed. Check the account and search again.');
    }
    wp_send_json_success($result);
});
