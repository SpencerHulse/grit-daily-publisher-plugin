<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

function saved_add_ins(): array {
    $items = (array) get_option('grit_article_add_ins', []);
    uasort($items, static fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $items;
}

function clean_add_in(string $text): string {
    return trim(wp_kses($text, [
        'a' => ['href' => true, 'rel' => true, 'title' => true],
        'strong' => [], 'em' => [], 'b' => [], 'i' => [], 'p' => [], 'br' => [],
    ], ['https', 'http', 'mailto']));
}

function article_closing($text): string {
    $clean = is_string($text) ? clean_add_in($text) : '';
    return trim(wp_strip_all_tags($clean)) === '' ? '' : "\n" . wpautop($clean);
}

add_action('admin_post_grit_add_in', static function () {
    authorize('grit_add_in');
    $items = saved_add_ins();
    $id = input('item');
    if ($id !== '' && !isset($items[$id])) finish('settings&section=add-ins', 'This add-in no longer exists.');
    if (input('remove') === '1' && $id !== '') {
        unset($items[$id]);
        $message = 'Add-in deleted.';
    } else {
        $name = sanitize_text_field(input('label'));
        $text = clean_add_in(input('closing'));
        if ($name === '' || !article_closing($text)) finish('settings&section=add-ins', 'Enter a name and closing text.');
        foreach ($items as $key => $item) {
            if ($key !== $id && strcasecmp($item['name'], $name) === 0) finish('settings&section=add-ins', 'Choose a unique add-in name.');
        }
        $items[$id ?: wp_generate_uuid4()] = ['name' => $name, 'text' => $text];
        $message = 'Add-in saved.';
    }
    if ($items !== saved_add_ins() && !update_option('grit_article_add_ins', $items, false)) {
        finish('settings&section=add-ins', 'Could not save changes. Please retry.');
    }
    finish('settings&section=add-ins', $message);
});

function add_in_settings(): void {
    echo '<section id="grit-add-ins" class="grit-panel" style="margin-bottom:16px"><h2>Saved add-ins</h2>
        <p>Share reusable closings with dashboard administrators. Paste linked text from a document or select words and choose Link.</p>';
    foreach (['' => ['name' => '', 'text' => '']] + saved_add_ins() as $id => $item) {
        echo '<details class="grit-destination-options"><summary>' . esc_html($item['name'] ?: '+ New add-in') . '</summary>';
        form('grit_add_in');
        printf('<input type="hidden" name="item" value="%s">', esc_attr($id));
        field('Name', 'label', required: true, value: $item['name']);
        printf('<p class="grit-field"><label><span>Closing text</span><textarea data-closing name="closing" rows="5" placeholder="Listen to the full episode…">%s</textarea></label></p>', esc_textarea($item['text']));
        echo '<div class="grit-publication-actions"><button class="button button-primary">Save add-in</button>';
        if ($id) echo '<button class="button" name="remove" value="1" formnovalidate onclick="return confirm(&quot;Delete this saved add-in? Existing articles will keep their copies.&quot;)">Delete</button>';
        echo '</div></form></details>';
    }
    echo '</section>';
}

function closing_choices(): array {
    return array_map(static fn($item) => [
        'name' => $item['name'],
        'html' => trim(article_closing($item['text'])),
    ], saved_add_ins());
}

function add_in_picker(string $name, string $saved = ''): void {
    $items = saved_add_ins();
    echo '<div data-add-ins><div class="grit-publication-actions"><label>Saved add-ins (optional)
        <select><option value="">Choose a closing…</option>';
    foreach ($items as $id => $item) {
        printf('<option value="%s">%s</option>', esc_attr($id), esc_html($item['name']));
    }
    echo '</select></label><button type="button" class="button" data-add-closing disabled>Add to end</button><small role="status" data-closing-status></small>';
    printf('<a target="_blank" rel="noopener" href="%s">Manage add-ins ↗</a></div>',
        esc_url(admin_url('admin.php?page=' . PAGE . '&tab=settings&section=add-ins')));
    printf('<p class="grit-field"%s><label><span>Closing for this article · Clear to remove</span><textarea data-closing name="%s" rows="4">%s</textarea></label></p></div>',
        $saved === '' ? ' hidden' : '', esc_attr($name), esc_textarea($saved));
}

add_action('wp_ajax_grit_saved_add_ins', static function () {
    if (!current_user_can(CAPABILITY)) wp_send_json_error('Administrator access required.', 403);
    check_ajax_referer('grit_article_preview', 'nonce');
    wp_send_json_success(closing_choices());
});
