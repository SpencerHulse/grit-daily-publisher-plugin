<?php
/**
 * Plugin Name: Grit Daily Connector
 * Description: Connect this site to Grit Daily Publishing Dashboard to receive articles, upload featured images, and look up authors and categories.
 * Version: 0.4.0
 * Author: Spencer Hulse
 * Requires PHP: 8.1
 * Requires at least: 6.6
 * Update URI: https://github.com/SpencerHulse/grit-daily-publisher-plugin
 */
namespace GritDailyConnector;

defined('ABSPATH') || exit;

require __DIR__ . '/delivery.php';

if (!function_exists('GritDailyReleaseUpdates\register')) {
    $release_updates = __DIR__ . '/release-updates.php';
    require is_readable($release_updates) ? $release_updates : dirname(__DIR__) . '/shared/release-updates.php';
}
\GritDailyReleaseUpdates\register(__FILE__, 'connector_version');

add_action('rest_api_init', static function () {
    register_rest_route('grit-daily/v1', '/connection', [
        'methods' => 'GET',
        'permission_callback' => static fn() => current_user_can('edit_posts'),
        'callback' => static fn() => [
            'named_terms' => true,
            'edit_delivery' => true,
            'seo_description' => (bool) seo_description_key(),
            'upload' => current_user_can('upload_files'),
            'publish' => current_user_can('publish_posts'),
            'seo' => defined('WPSEO_VERSION') ? 'yoast' : (defined('RANK_MATH_VERSION') ? 'rank-math' : null),
        ],
    ]);
    register_rest_route('grit-daily/v1', '/choices/(?P<kind>categories|authors)/(?P<page>[1-9][0-9]*)', [
        'methods' => 'GET',
        'permission_callback' => static fn() => current_user_can('edit_posts'),
        'callback' => __NAMESPACE__ . '\choices',
    ]);
    register_rest_route('grit-daily/v1', '/post/(?P<id>[1-9][0-9]*)', [
        'methods' => 'GET',
        'permission_callback' => __NAMESPACE__ . '\can_edit_delivery',
        'callback' => static fn(\WP_REST_Request $request) => delivery_snapshot((int) $request['id']),
    ]);
    register_rest_route('grit-daily/v1', '/post/(?P<id>[1-9][0-9]*)/(?P<key>[a-f0-9-]{36})', [
        'methods' => 'POST',
        'permission_callback' => __NAMESPACE__ . '\can_edit_delivery',
        'callback' => __NAMESPACE__ . '\deliver',
    ]);
    register_rest_route('grit-daily/v1', '/deliver/(?P<key>[a-f0-9-]{36})', [
        'methods' => 'POST',
        'permission_callback' => static fn() => current_user_can('edit_posts'),
        'callback' => __NAMESPACE__ . '\deliver',
    ]);
});

function choices(\WP_REST_Request $request) {
    $page = (int) $request['page'];
    if ($page > 10) {
        return new \WP_Error('grit_page', 'This page exceeds the lookup limit.', ['status' => 400]);
    }
    if ($request['kind'] === 'categories') {
        $terms = get_terms([
            'taxonomy' => 'category', 'hide_empty' => false, 'number' => 100, 'offset' => ($page - 1) * 100,
            'orderby' => 'name',
        ]);
        if (is_wp_error($terms)) {
            return $terms;
        }
        return ['items' => array_map(static fn($term) => ['id' => $term->term_id, 'name' => $term->name], $terms)];
    }
    if (!current_user_can('edit_others_posts')) {
        $user = wp_get_current_user();
        return ['items' => [['id' => $user->ID, 'name' => $user->display_name]]];
    }
    $authors = get_users([
        'capability' => 'edit_posts', 'number' => 100, 'paged' => $page, 'orderby' => 'display_name',
        'fields' => ['ID', 'display_name'],
    ]);
    return ['items' => array_map(static fn($author) => ['id' => $author->ID, 'name' => $author->display_name], $authors)];
}

function apply_named_terms(array $post) {
    foreach (['category' => ['category_names', 'categories'], 'post_tag' => ['tag_names', 'tags']] as $taxonomy => [$names, $field]) {
        if (!isset($post[$names])) {
            continue;
        }
        if (!is_array($post[$names]) || count($post[$names]) > 100) {
            return new \WP_Error('grit_terms', 'Supply at most 100 names per taxonomy.', ['status' => 400]);
        }
        $type = get_taxonomy($taxonomy);
        if (!current_user_can($type->cap->assign_terms)) {
            return new \WP_Error('grit_assign_terms', 'This account cannot assign these terms.', ['status' => 403]);
        }
        $ids = (array) ($post[$field] ?? []);
        foreach ($post[$names] as $raw) {
            $name = sanitize_text_field($raw);
            if ($name === '') {
                return new \WP_Error('grit_term_name', 'A term name was empty.', ['status' => 400]);
            }
            $matches = get_terms(['taxonomy' => $taxonomy, 'name' => $name, 'hide_empty' => false, 'number' => 2, 'fields' => 'ids']);
            if (is_wp_error($matches)) {
                return $matches;
            }
            if (count($matches) > 1) {
                return new \WP_Error('grit_ambiguous_term', 'The term name matches multiple terms. Fetch choices and select by ID.', ['status' => 400]);
            }
            if ($matches) {
                $ids[] = (int) $matches[0];
                continue;
            }
            if ($taxonomy === 'category') {
                return new \WP_Error('grit_unknown_category', 'An entered category does not exist on the destination.', ['status' => 400]);
            }
            if (!current_user_can($type->cap->edit_terms)) {
                return new \WP_Error('grit_create_tag', 'This account cannot create new tags.', ['status' => 403]);
            }
            $created = wp_insert_term($name, $taxonomy);
            if (is_wp_error($created)) {
                $existing = (int) $created->get_error_data('term_exists');
                if (!$existing) {
                    return $created;
                }
                $ids[] = $existing;
                continue;
            }
            $ids[] = (int) $created['term_id'];
        }
        $post[$field] = array_values(array_unique($ids));
    }
    return $post;
}

function seo_description_key(): string {
    if (defined('WPSEO_VERSION')) {
        return '_yoast_wpseo_metadesc';
    }
    return defined('RANK_MATH_VERSION') ? 'rank_math_description' : '';
}
