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
echo wp_json_encode($report);
