<?php
// Run with wp eval-file tests/campaign-directory.php with the Dashboard active on a local site.
namespace GritDailyDashboard;
if (!defined('ABSPATH') || PHP_SAPI !== 'cli') exit;

$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
$secret = base64_encode($nonce . sodium_crypto_secretbox('fixture', $nonce, hash('sha256', wp_salt('auth'), true)));
$fixture = static function ($pre, $args, $url) {
    if (wp_parse_url($url, PHP_URL_HOST) !== 'fixture.example.test') throw new \RuntimeException('Unexpected request');
    parse_str(wp_parse_url($url, PHP_URL_QUERY), $query);
    $page = (int) basename($query['rest_route']);
    if ($page > 11) throw new \RuntimeException('Unexpected page');
    $items = [];
    foreach (range($page * 100 - 99, $page * 100) as $id) {
        $items[] = ['id' => $id, 'name' => "Author $id", 'aliases' => in_array($id, [2, 1099]) ? ['Shared'] : []];
    }
    return ['response' => ['code' => 200], 'body' => wp_json_encode([
        'items' => $items, 'profile_names' => true, 'next_page' => $page < 11 ? $page + 1 : null,
    ])];
};
add_filter('pre_http_request', $fixture, 10, 3);
try {
    $saved = ['library' => fetch_outlet_library(['url' => 'https://fixture.example.test', 'user' => 'fixture', 'secret' => $secret], ['authors'])];
    if ((sheet_author('Author 1', $saved)['author'] ?? '') !== '1' ||
        (sheet_author('Author 1100', $saved)['author'] ?? '') !== '1100' ||
        !isset(sheet_author('Shared', $saved)['warning'])) {
        throw new \RuntimeException('Directory pagination or ambiguity failed');
    }
} finally {
    remove_filter('pre_http_request', $fixture, 10);
}
echo "Campaign directory checks passed\n";
