<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

function campaign_history(): array {
    return array_filter((array) get_user_meta(get_current_user_id(), '_grit_campaign_history', true), 'is_array');
}

// Keep report data out of the user metadata cache. Load one snapshot only on download.
function campaign_snapshot_key(string $id): string {
    return 'grit_report_' . get_current_user_id() . '_' . $id;
}

function archive_campaign(array $sheet, ?array $known = null, ?array $deliveries = null): bool {
    $known ??= sheet_known_documents();
    $report = campaign_report($sheet, $known, $deliveries ?? campaign_deliveries($sheet, $known));
    if ($report['partial'] || !$report['placements']) return true;
    $id = $sheet['id'];
    $history = campaign_history();
    $entry = $history[$id] ?? ['name' => $report['name'], 'date' => $report['generated']];
    $entry['articles'] = $report['articles'];
    unset($report['name'], $report['generated']);
    $key = campaign_snapshot_key($id);
    if (get_option($key) !== $report && !update_option($key, $report, false) && get_option($key) !== $report) return false;
    if (($history[$id] ?? null) === $entry) return true;
    $history[$id] = $entry;
    return update_user_meta(get_current_user_id(), '_grit_campaign_history', wp_slash($history)) || campaign_history() === $history;
}

function campaign_history_panel(): void {
    $history = campaign_history();
    if (!$history) return;
    echo '<details class="grit-panel"><summary><strong>Completed campaigns (' . count($history) . ')</strong></summary>
        <div style="overflow:auto"><table class="widefat striped"><thead><tr><th>Campaign title</th><th>Completed (ET)</th><th>Articles</th><th>Report</th></tr></thead><tbody>';
    foreach (array_reverse($history, true) as $id => $entry) {
        echo '<tr><td>';
        form('grit_campaign_rename');
        printf('<input type="hidden" name="sheet" value="%s"><input aria-label="Campaign title" name="title" value="%s" required> <button class="button">Save title</button></form></td>
            <td>%s</td><td>%d</td><td><button type="button" class="button-link" data-archive="%s">Download PDF</button></td></tr>',
            esc_attr($id), esc_attr($entry['name']), esc_html($entry['date']), $entry['articles'], esc_attr($id));
    }
    echo '</tbody></table></div></details>';
}

add_action('admin_post_grit_campaign_rename', static function () {
    authorize('grit_campaign_rename');
    $history = campaign_history();
    $id = input('sheet');
    $title = sanitize_text_field(input('title'));
    if (!isset($history[$id]) || $title === '') finish('campaigns', 'Enter a campaign title.');
    $history[$id]['name'] = $title;
    update_user_meta(get_current_user_id(), '_grit_campaign_history', wp_slash($history));
    finish('campaigns', campaign_history() === $history ? 'Campaign title saved.' : 'Could not save title.');
});

add_action('wp_ajax_grit_campaign_history', static function () {
    if (!current_user_can(CAPABILITY)) wp_send_json_error('Administrator access required.', 403);
    check_ajax_referer('grit_sheet_row', 'nonce');
    $id = input('archive');
    if ($id !== '') {
        $entry = campaign_history()[$id] ?? null;
        if (!$entry || !($snapshot = get_option(campaign_snapshot_key($id)))) wp_send_json_error('Report unavailable.', 404);
        wp_send_json_success(['name' => $entry['name'], 'generated' => $entry['date']] + $snapshot);
    }
    $sheet = get_user_meta(get_current_user_id(), '_grit_sheet', true);
    if (!$sheet || $sheet['id'] !== input('sheet')) wp_send_json_error('Campaign changed. Reload to check history.', 409);
    if (!archive_campaign($sheet)) wp_send_json_error('Could not save report. Reload before replacing the spreadsheet.');
    ob_start();
    campaign_history_panel();
    wp_send_json_success(ob_get_clean());
});
