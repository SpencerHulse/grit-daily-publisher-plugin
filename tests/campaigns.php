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
    $duplicate = validate_campaign_rows([2 => $row, 3 => $row]);
    $check(isset($duplicate[2]['blocked'], $duplicate[3]['blocked']), 'Both duplicates must be blocked');
    $duplicate[3]['Draft'] = 'https://docs.google.com/document/d/differentDoc123/edit';
    $check(!array_column(validate_campaign_rows($duplicate), 'blocked'), 'Stale duplicate warning');
    $choices[$a]['library']['categories'] = [17 => 'News'];
    $edited = campaign_change($row, ['one', 'two'], [
        'one' => ['author' => '8', 'category' => '17'],
        'two' => ['author' => '', 'category' => ''],
    ], $sites, $choices);
    $fields = sheet_mapping($edited, $sites, $choices);
    $check($fields['destinations'][$a]['author'] === '8' && $fields['destinations'][$a]['categories'] === ['17']
        && !isset($fields['destinations'][$b]['author']), 'Row overrides must stay on their own outlet');
    $missing = $edited;
    $missing['Outlet'] = '';
    [$html, $counts] = campaign_table_rows(['rows' => [2 => $missing, 3 => $edited]], $sites, $choices, [], []);
    $check($counts['ready'] === 1 && $counts['review'] === 1 && substr_count($html, '>Resolve<') === 1,
        'Guided corrections must distinguish ready and editable rows');
    $check(str_contains($html, 'data-signature="' . sheet_signature($fields) . '"'), 'Stale submission signature after correction');
    $choices[$a]['library']['categories'][45] = 'Tech';
    $choices[$b]['library']['categories'][97] = 'Technology';
    $source = array_replace($row, ['Outlet' => 'A', 'Category' => 'Technology', 'Author' => '']);
    $multi = array_replace($source, ['Outlet' => 'A,B', 'Author' => 'Alex Jones']);
    $imported = array_replace($source, ['Draft' => 'https://docs.google.com/document/d/importedABC123/edit']);
    $known = [hash('sha256', google_doc_share($imported['Draft'])['id']) => (object) ['ID' => 99]];
    $sheet = ['id' => 'bulk', 'rows' => [2 => $source, 3 => $multi, 4 => $imported, 5 => $edited,
        6 => array_replace($source, ['Outlet' => 'B']), 7 => array_replace($source, ['Category' => 'Technology News'])]];
    $matches = campaign_matches($sheet, 2, 'one', 'category', $sites, $choices, $known);
    $check($matches === [2, 3], 'Only exact, unimported matches on this account');
    $token = wp_create_nonce(campaign_match_token($sheet, 2, 'one', 'category', $matches));
    $apply = static function (&$sheet) use ($token, $sites, $choices, $known) {
        campaign_apply_replacements($sheet, 2, ['one' => ['category' => '45']], ['one' => ['category' => $token]], $sites, $choices, $known);
    };
    $stale = $sheet;
    $stale['rows'][8] = $source;
    try {
        $apply($stale);
        throw new \RuntimeException('Stale replacement count accepted');
    } catch (\InvalidArgumentException $expected) {}
    $apply($sheet);
    $changed = sheet_mapping($sheet['rows'][3], $sites, $choices);
    $check($changed['destinations'][$a]['categories'] === ['45'] && $changed['destinations'][$b]['categories'] === ['97']
        && $changed['destinations'][$b]['author'] === '37', 'Replacement leaked to another outlet or field');
    $job = ['state' => 'Delivered', 'remote_status' => 'publish', 'link' => 'https://example.test/live/', 'post' => ['title' => '=Test']];
    $live = campaign_result($job);
    $job['remote_status'] = 'future';
    $scheduled = campaign_result($job);
    $check(!$live['retry'] && !$scheduled['link'], 'Only a live destination gets a URL');
    $failure = ['state' => 'Failed', 'key' => wp_generate_uuid4()];
    $check(campaign_result($failure)['retry'], 'Retryable failure');
    $check(!campaign_result(['state' => 'Failed'])['retry'], 'Missing delivery key');
    $check(!campaign_result($failure + ['remote_id' => 42])['retry'], 'Do not retry an existing destination post');
    $check(!campaign_result($job, $failure)['retry'], 'Do not bulk retry edits to a submitted post');
    $job['remote_id'] = 42;
    $job['post']['status'] = 'future';
    $check(campaign_result($job)['confirmed'], 'A schedule is a valid confirmation');
    $job['remote_status'] = 'draft';
    $check(!campaign_result($job)['confirmed'], 'An unexpected draft cannot advance the campaign');
    $check(!campaign_result($failure + ['error' => 'grit_uncertain'])['retry'], 'Uncertain writes require verification');
    $stream = fopen('php://temp', 'w+');
    campaign_csv($stream, ['rows' => [2 => $row]], [hash('sha256', google_doc_share($row['Draft'])['id']) => (object) ['ID' => 1]],
        [1 => [$live, $scheduled]]);
    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);
    $check(substr_count($csv, 'https://example.test/live/') === 1 && str_contains($csv, "'=Test"), 'CSV links and formula escaping');
    echo "Campaign checks passed\n";
} finally {
    unlink($path);
}
