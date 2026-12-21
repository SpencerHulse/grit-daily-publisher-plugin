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
    $url = article_canonical($id);
    if ($url !== null) {
        $fields['canonical_url'] = $url;
    }
    return $fields;
}

function article_canonical(int $id): ?string {
    $raw = (string) get_post_meta($id, CANONICAL_META, true);
    if ($raw === '') return null;
    $url = esc_url_raw($raw, ['http', 'https']);
    return $url === '' ? null : $url;
}

function article_noindex(): bool {
    return is_singular('post') && get_post_meta(get_queried_object_id(), INDEXING_META, true) === 'noindex';
}

add_filter('wp_robots', static function (array $robots): array {
    if (article_noindex()) {
        unset($robots['index']);
        $robots['noindex'] = true;
    }
    return $robots;
});

add_filter('get_canonical_url', static function ($url, \WP_Post $post) {
    return $post->post_type === 'post' ? (article_canonical($post->ID) ?? $url) : $url;
}, 10, 2);

foreach (['wpseo_canonical', 'rank_math/frontend/canonical'] as $hook) {
    add_filter($hook, static fn($url) => is_singular('post') ? (article_canonical(get_queried_object_id()) ?? $url) : $url);
}

foreach (['wpseo_robots_array', 'rank_math/frontend/robots'] as $hook) {
    add_filter($hook, static function (array $robots): array {
        if (!article_noindex()) {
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
