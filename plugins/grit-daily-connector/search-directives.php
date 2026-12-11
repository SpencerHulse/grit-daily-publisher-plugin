<?php
namespace GritDailyConnector;

defined('ABSPATH') || exit;

const INDEXING_META = '_grit_indexing';
const CANONICAL_META = '_grit_canonical_url';

function search_directives(int $id): array {
    $fields = [];
    if (get_post_meta($id, INDEXING_META, true) === 'noindex') {
        $fields['indexing'] = 'noindex';
    }
    $url = esc_url_raw((string) get_post_meta($id, CANONICAL_META, true), ['http', 'https']);
    if ($url !== '') {
        $fields['canonical_url'] = $url;
    }
    return $fields;
}

function queried_article_search(): array {
    return is_singular('post') ? search_directives(get_queried_object_id()) : [];
}

add_filter('wp_robots', static function (array $robots): array {
    if (isset(queried_article_search()['indexing'])) {
        unset($robots['index']);
        $robots['noindex'] = true;
    }
    return $robots;
});

add_filter('get_canonical_url', static function ($url, \WP_Post $post) {
    return $post->post_type === 'post' ? (search_directives($post->ID)['canonical_url'] ?? $url) : $url;
}, 10, 2);

foreach (['wpseo_canonical', 'rank_math/frontend/canonical'] as $hook) {
    add_filter($hook, static fn($url) => queried_article_search()['canonical_url'] ?? $url);
}

foreach (['wpseo_robots_array', 'rank_math/frontend/robots'] as $hook) {
    add_filter($hook, static function (array $robots): array {
        if (!isset(queried_article_search()['indexing'])) {
            return $robots;
        }
        foreach ($robots as $key => $value) {
            if ($key === 'index' || $value === 'index' || $value === 'noindex') {
                unset($robots[$key]);
            }
        }
        $robots['index'] = 'noindex';
        return $robots;
    });
}
