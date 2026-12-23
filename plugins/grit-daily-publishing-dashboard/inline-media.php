<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('wp_ajax_grit_inline_ticket', __NAMESPACE__ . '\inline_ticket');

function inline_image_button(string $editor, string $refs = 'inline_refs', string $saved = ''): void {
    printf('<div class="grit-inline-tools" data-grit-editor="%s" data-grit-nonce="%s"><button type="button" class="button" data-grit-insert-image>Insert image from computer</button><input type="file" data-grit-image-file accept="image/jpeg,image/png,image/gif,image/webp" hidden><input type="hidden" name="%s" value="%s"><p class="description">Inline images upload directly to the selected destination when you queue the article.</p><p role="status" data-grit-inline-status></p></div>',
        esc_attr($editor), esc_attr(wp_create_nonce('grit_inline_ticket')), esc_attr($refs), esc_attr($saved));
}

function inline_ticket(): void {
    if (!current_user_can(CAPABILITY) || !current_user_can('upload_files')) {
        wp_send_json_error('Administrator and upload permissions are required.', 403);
    }
    check_ajax_referer('grit_inline_ticket', 'nonce');
    $site = sites()[input('destination')] ?? null;
    if (!$site) {
        wp_send_json_error('Choose a connected destination.', 400);
    }
    $admin = wp_parse_url(admin_url());
    if (empty($admin['host']) || empty($admin['scheme'])) {
        wp_send_json_error('The dashboard URL is unavailable.', 400);
    }
    $origin = $admin['scheme'] . '://' . $admin['host'] . (isset($admin['port']) ? ':' . $admin['port'] : '');
    if (input('origin') !== $origin) {
        wp_send_json_error('Open the dashboard at its configured WordPress address to upload inline images.', 400);
    }
    $ticket = request($site, 'inline-ticket', [
        'origin' => $origin,
        'image' => ['id' => input('id'), 'sha256' => input('sha256'), 'size' => (int) input('size')],
    ]);
    if (is_wp_error($ticket)) {
        wp_send_json_error($ticket->get_error_message(), 400);
    }
    if (empty($ticket['ticket']) || empty($ticket['reference'])) {
        wp_send_json_error('The connector did not issue an upload ticket. Update the destination connector.', 400);
    }
    $ticket['upload_url'] = add_query_arg('rest_route', '/grit-daily/v1/inline-upload', trailingslashit($site['url']));
    wp_send_json_success($ticket);
}

function mark_inline_images(string $html): string {
    $images = new \WP_HTML_Tag_Processor($html);
    while ($images->next_tag('IMG')) {
        $classes = $images->get_attribute('class');
        if (is_string($classes) && preg_match('/(?:^|\s)grit-local-([a-f0-9-]{36})(?:\s|$)/D', $classes, $match) && wp_is_uuid($match[1], 4)) {
            $images->set_attribute('data-grit-inline', $match[1]);
            $images->remove_attribute('src');
            $images->remove_attribute('srcset');
            $images->remove_attribute('sizes');
            $images->remove_class('grit-local-' . $match[1]);
        }
    }
    return $images->get_updated_html();
}

function destination_inline_refs(string $html, string $destination, ?string $json = null) {
    $input = json_decode($json ?? input('inline_refs'), true);
    $refs = [];
    $images = new \WP_HTML_Tag_Processor($html);
    while ($images->next_tag('IMG')) {
        $id = $images->get_attribute('data-grit-inline');
        if ($id === null) {
            continue;
        }
        $reference = is_string($id) ? ($input[$destination][$id] ?? '') : '';
        if (!is_string($id) || !wp_is_uuid($id, 4) || !is_string($reference) || !preg_match('/^[a-f0-9]{64}$/D', $reference)) {
            return new \WP_Error('grit_inline_missing', 'An inline image was not uploaded to a selected destination.');
        }
        $refs[$id] = $reference;
    }
    return $refs;
}
