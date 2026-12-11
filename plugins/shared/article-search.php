<?php
namespace GritDailyArticleSearch;

defined('ABSPATH') || exit;

function fields(array $input, bool $editing = false) {
    $indexing = $input['indexing'] ?? 'index';
    $canonical = $input['canonical_url'] ?? '';
    if (!in_array($indexing, ['index', 'noindex'], true) || !is_string($canonical)) {
        return new \WP_Error('grit_search_settings', 'Choose a valid indexing setting and canonical URL.');
    }
    $canonical = trim($canonical);
    if ($canonical !== '') {
        $parts = wp_parse_url($canonical);
        if (strlen($canonical) > 2048 || !filter_var($canonical, FILTER_VALIDATE_URL) ||
            !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host']) ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return new \WP_Error('grit_search_settings', 'Enter a full HTTP or HTTPS canonical URL without credentials or a fragment.');
        }
        $canonical = esc_url_raw($canonical, ['http', 'https']);
    }
    $fields = [];
    if (($editing && array_key_exists('indexing', $input)) || $indexing === 'noindex') {
        $fields['indexing'] = $indexing;
    }
    if (($editing && array_key_exists('canonical_url', $input)) || $canonical !== '') {
        $fields['canonical_url'] = $canonical;
    }
    return $fields;
}
