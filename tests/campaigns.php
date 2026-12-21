<?php
// Run with wp eval-file tests/campaigns.php on a local site with the Dashboard active.
namespace GritDailyDashboard;

if (!defined('ABSPATH') || PHP_SAPI !== 'cli') exit;

$check = static function ($condition, $message) {
    if (!$condition) throw new \RuntimeException($message);
};
$path = wp_tempnam('campaign.csv');
try {
    $doc = 'https://docs.google.com/document/d/abcdefghijklmno/edit';
    $header = "Draft,Outlet,Category,Publication Date,Tags\n";
    file_put_contents($path, $header . $doc . ',"A,B",News,2020-07-01,"One,Two"');
    $row = sheet_rows($path, 'csv')[2];
    $sites = ['one' => ['label' => 'A', 'url' => 'https://a.example.test'],
        'two' => ['label' => 'B', 'url' => 'https://b.example.test']];
    $a = site_group($sites['one']['url']);
    $b = site_group($sites['two']['url']);
    $fields = sheet_mapping($row, $sites, [$a => ['library' => ['categories' => [12 => 'News']]]]);
    $check($fields['destinations'][$a]['categories'] === ['12'], 'Missing category');
    $check(!isset($fields['destinations'][$b]['categories']) && $fields['selected'] === '0', 'Unknown category');
    $check($fields['tags'] === 'One,Two', 'CSV quoting');
    $check($fields['sheet_timing'] === ['status' => 'backdate', 'date' => '2020-07-01T12:00'], 'Summer backdate');
    $check(sheet_timing('2099-01-12', 2) === ['status' => 'future', 'date' => '2099-01-12T13:00'], 'Winter scheduling');
    $check(sheet_timing('', 2)['status'] === 'publish', 'Blank date');
    $row['Outlet'] = '';
    $check(!sheet_mapping($row, $sites, [])['destinations'], 'Unexpected default outlet');
    file_put_contents($path, $header . "$doc,A,News,2026-02-30,");
    $check(isset(sheet_rows($path, 'csv')[2]['blocked']), 'Invalid date allowed');
    foreach (["Draft,Unexpected\n$doc,foo", "Draft\nhttps://example.org/doc", "Draft\n$doc\n$doc"] as $invalid) {
        file_put_contents($path, $invalid);
        try {
            sheet_rows($path, 'csv');
            throw new \RuntimeException('Invalid sheet accepted');
        } catch (\InvalidArgumentException $expected) {
        }
    }
    echo "Campaign checks passed\n";
} finally {
    unlink($path);
}
