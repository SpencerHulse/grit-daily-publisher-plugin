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
    file_put_contents($path, "Notes,Draft,Outlet,Author,Other\nignored,$doc,\"A,B\",Alex Jones,skip\nnotes only,,,,");
    $rows = sheet_rows($path, 'csv', $ignored);
    $check($ignored === ['Notes', 'Other'] && count($rows) === 1, 'Ignored columns');
    $choices[$a]['library']['authors'] = [8 => 'Alex Jones'];
    $choices[$b]['authors'] = [37 => 'Alex Jones'];
    $fields = sheet_mapping($rows[2], $sites, $choices);
    $check($fields['destinations'][$a]['author'] === '8' && $fields['destinations'][$b]['author'] === '37', 'Per-outlet authors');
    $choices[$a]['library']['aliases'][8] = ['Alex Jones', 'AJ'];
    $choices[$a]['authors'] = [52 => 'Someone Else'];
    $check(sheet_author(' aj ', $choices[$a])['author'] === '8', 'Nickname');
    $check(sheet_author('Alex Jones', $choices[$a])['author'] === '8', 'Same user with multiple matching fields');
    $choices[$a]['library']['aliases'][52] = ['ALEX  JONES'];
    $fields = sheet_mapping($rows[2], $sites, $choices);
    $check($fields['selected'] === '0' && !isset($fields['destinations'][$a]['author']), 'Ambiguous name');
    $check(sheet_mapping($rows[2], $sites, [])['selected'] === '0', 'Missing name');
    $rows[2]['Author'] = '';
    $fields = sheet_mapping($rows[2], $sites, []);
    $check(!isset($fields['destinations'][$b]['author']) && $fields['selected'] === '1', 'Connected account');
    file_put_contents($path, "Draft\nhttps://example.org/doc\n$doc\n$doc");
    $check(count(array_column(sheet_rows($path, 'csv'), 'blocked')) === 3, 'Blocked duplicates and invalid links');
    foreach (["Notes\nfoo", "Draft,Draft\n$doc,$doc"] as $invalid) {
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
