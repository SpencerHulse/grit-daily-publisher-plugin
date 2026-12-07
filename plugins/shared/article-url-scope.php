<?php
namespace GritDailyArticleUrls;

defined('ABSPATH') || exit;

/**
 * Compare an article permalink to a configured site without fetching the permalink.
 */
function matches_site(string $url, string $site): bool {
    $article = wp_parse_url($url);
    $base = wp_parse_url($site);
    if (!is_array($article) || !is_array($base) || empty($article['host']) || empty($base['host']) ||
        isset($article['user']) || isset($article['pass'])) {
        return false;
    }
    $scheme = strtolower($article['scheme'] ?? '');
    if (!in_array($scheme, ['http', 'https'], true) || $scheme !== strtolower($base['scheme'] ?? '') ||
        strcasecmp($article['host'], $base['host']) !== 0) {
        return false;
    }
    $port = $scheme === 'https' ? 443 : 80;
    if (($article['port'] ?? $port) !== ($base['port'] ?? $port)) {
        return false;
    }
    $path = untrailingslashit($base['path'] ?? '');
    $article_path = $article['path'] ?? '/';
    return $path === '' || $article_path === $path || str_starts_with($article_path, $path . '/');
}
