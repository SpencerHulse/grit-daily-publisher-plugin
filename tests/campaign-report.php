<?php
namespace GritDailyDashboard;

defined('ABSPATH') && PHP_SAPI === 'cli' || exit;
$sheet = ['name' => 'Spring Campaign.xlsx', 'rows' => []];
$known = $deliveries = [];
for ($i = 1; $i <= 263; $i++) {
    $id = 'source-document-private-' . $i;
    $known[hash('sha256', $id)] = (object)['ID' => $i];
    $sheet['rows'][] = ['Draft' => 'https://docs.google.com/document/d/' . $id . '/edit', 'Title' => 'Fallback'];
    $job = ['state' => 'Delivered', 'remote_id' => $i, 'remote_status' => 'publish',
        'post' => ['title' => 'Café &amp; Culture — A New Chapter for Independent Publishers ' . $i],
        'published_at' => strtotime('2026-03-02 01:00 UTC'), 'label' => 'Daily News', 'link' => 'https://example.org/story-' . $i];
    $deliveries[$i][] = campaign_result($job);
}
$sheet['rows'][] = $sheet['rows'][0];
$job['link'] = 'https://example.com/second-placement/';
$job['label'] = 'Weekly Review';
$deliveries[$i-1][] = campaign_result($job);
$report = campaign_report($sheet, $known, $deliveries);
if ($report['articles'] !== 263 || $report['outlets'] !== 2 || count($report['placements']) !== 264 ||
    $report['partial'] || $report['placements'][0]['date'] !== 'Mar 1, 2026' ||
    !str_starts_with($report['placements'][0]['title'], 'Café & Culture')) throw new \Exception('Incorrect publication summary');
$job['link'] = 'https://example.com/private/';
foreach (['draft','pending','future','trash'] as $status) {
    $deliveries[1][] = campaign_result(['remote_status' => $status] + $job);
}
$deliveries[1][] = campaign_result(['publication_error' => 'Needs refresh'] + $job);
$partial = campaign_report($sheet, $known, $deliveries);
if (!$partial['partial'] || $report['placements'] !== $partial['placements'] || str_contains(json_encode($partial), 'private')) {
    throw new \Exception('Unconfirmed or private data leaked');
}
$sheet['id'] = wp_generate_uuid4();
$original = campaign_history();
$key = campaign_snapshot_key($sheet['id']);
try {
    archive_campaign($sheet, $known, $deliveries);
    if (get_option($key)) throw new \Exception('Incomplete campaign saved');
    $job['post']['status'] = $job['remote_status'] = 'future';
    $job['post']['date_gmt'] = '2027-07-01T12:00:00';
    $deliveries[1] = [campaign_result($job)];
    $report = campaign_report($sheet, $known, $deliveries);
    if ($report['partial'] || $report['published'] !== 262 || $report['scheduled'] !== 1 ||
        $report['placements'][0]['date'] !== 'Jul 1, 2027 · 8:00 am' || $report['placements'][0]['url'] !== '') {
        throw new \Exception('Incorrect schedule');
    }
    if (!archive_campaign($sheet, $known, $deliveries)) throw new \Exception('Archive failed');
    $redirect = static function () { throw new \RuntimeException('redirect'); };
    add_filter('wp_redirect', $redirect);
    $_POST = $_REQUEST = ['sheet' => $sheet['id'], 'title' => 'New title', '_wpnonce' => wp_create_nonce('grit_campaign_rename')];
    try {
        do_action('admin_post_grit_campaign_rename');
    } catch (\RuntimeException $error) {
        if ($error->getMessage() !== 'redirect') throw $error;
    } finally {
        remove_filter('wp_redirect', $redirect);
    }
    $history = campaign_history();
    if ($history[$sheet['id']]['name'] !== 'New title') throw new \Exception('Rename failed');
    archive_campaign($sheet, $known, $deliveries);
    if (campaign_history() !== $history || count($history) !== count($original) + 1 ||
        $history[$sheet['id']]['articles'] !== 263 || get_option($key)['placements'] !== $report['placements'] ||
        str_contains(json_encode(get_option($key)), 'private')) throw new \Exception('Snapshot mismatch');
    ob_start();
    campaign_history_panel();
    file_put_contents(__DIR__ . '/history.html', ob_get_clean());
    echo wp_json_encode($report);
} finally {
    delete_option($key);
    if ($original) update_user_meta(get_current_user_id(), '_grit_campaign_history', wp_slash($original));
    else delete_user_meta(get_current_user_id(), '_grit_campaign_history');
}
