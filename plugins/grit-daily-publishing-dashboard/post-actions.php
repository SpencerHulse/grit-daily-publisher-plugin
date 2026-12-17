<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('admin_post_grit_manage_post', __NAMESPACE__ . '\manage_destination_post');

function post_actions_url(string $destination, int $id): string {
    return add_query_arg(['page' => PAGE, 'tab' => 'manage-post', 'destination' => $destination, 'post_id' => $id], admin_url('admin.php'));
}

function post_actions_link(string $destination, int $id): void {
    printf('<a class="button" href="%s">Change status or trash</a>', esc_url(post_actions_url($destination, $id)));
}

function post_actions_screen(): void {
    $destination = is_string($_GET['destination'] ?? null) ? sanitize_key($_GET['destination']) : '';
    $id = is_scalar($_GET['post_id'] ?? null) ? absint($_GET['post_id']) : 0;
    $site = sites()[$destination] ?? null;
    echo '<section class="grit-panel"><h2>Manage destination post</h2>';
    $post = $site && $id ? request($site, 'post/' . $id) : null;
    if (is_wp_error($post) || (int) ($post['id'] ?? 0) !== $id || empty($post['version'])) {
        echo '<p>' . esc_html(is_wp_error($post) ? $post->get_error_message() : 'This post is unavailable.') . '</p></section>';
        return;
    }
    $labels = ['publish' => 'Published', 'future' => 'Scheduled', 'draft' => 'Draft', 'pending' => 'Pending review',
        'private' => 'Private', 'trash' => 'Trashed'];
    printf('<h3>%s</h3><p>%s · %s</p>', esc_html($post['title'] ?? 'Post #' . $id), esc_html($site['label']),
        esc_html($labels[$post['status'] ?? ''] ?? 'Unknown status'));
    if (($post['status'] ?? '') !== 'trash') {
        form('grit_manage_post');
        printf('<input type="hidden" name="destination" value="%s"><input type="hidden" name="post_id" value="%d"><input type="hidden" name="version" value="%s">',
            esc_attr($destination), $id, esc_attr($post['version']));
        wp_nonce_field('grit_manage_post_' . $destination . '_' . $id . '_' . $post['version'], 'grit_post_token', false);
        revision_status_fields(true);
        echo '<button class="button button-primary" name="operation" value="status">Save status</button>
            <details><summary>Move to Trash</summary><p>Move this post to the outlet’s WordPress Trash. You can restore it there.</p>
            <button class="button" name="operation" value="trash">Confirm move to Trash</button></details></form>';
    }
    echo '</section>';
}

function manage_destination_post(): void {
    authorize('grit_manage_post');
    $destination = sanitize_key(input('destination'));
    $id = absint(input('post_id'));
    $version = input('version');
    check_admin_referer('grit_manage_post_' . $destination . '_' . $id . '_' . $version, 'grit_post_token');
    $return = 'manage-post&' . http_build_query(['destination' => $destination, 'post_id' => $id]);
    $site = sites()[$destination] ?? null;
    if (!$site || !$id || !preg_match('/^[a-f0-9]{64}$/D', $version)) {
        finish($return, 'The outlet or post could not be verified.');
    }
    $operation = input('operation');
    if ($operation === 'trash') {
        $fields = ['status' => 'trash'];
        $result = request($site, 'trash-post/' . $id, ['version' => $version]);
    } elseif ($operation === 'status') {
        $fields = status_fields(input('status'), input('date'));
        if (is_wp_error($fields)) {
            finish($return, $fields->get_error_message());
        }
        $result = request($site, 'post/' . $id . '/' . wp_generate_uuid4(), ['version' => $version, 'post' => $fields]);
    } else {
        finish($return, 'Choose a post action.');
    }
    if (is_wp_error($result)) {
        finish($return, $operation === 'trash' && $result->get_error_code() === 'rest_no_route'
            ? 'Update the outlet Connector to enable Trash.' : $result->get_error_message());
    }
    if ((int) ($result['id'] ?? 0) !== $id || empty($result['status'])) {
        finish($return, 'The outlet did not confirm the post update.');
    }
    $accounts = destination_groups(sites())[site_group($site['url'])] ?? [];
    foreach ($accounts as $account => $connected) {
        $record = find_tracked_article($account, $id);
        if (!$record) {
            continue;
        }
        $job = delivery_job_for($record, $account);
        if (!$job) {
            continue;
        }
        $updated = $job;
        $updated['post'] = array_replace($job['post'], $fields);
        $updated = record_remote_post($updated, $connected, $result);
        update_post_meta($record, '_grit_job_' . $account, wp_slash($updated), $job);
    }
    finish($return, $result['status'] !== $fields['status'] ? 'The outlet kept a different status. Review the current status below.' :
        ($operation === 'trash' ? 'Post moved to the outlet’s Trash.' : 'Post status updated.'));
}
