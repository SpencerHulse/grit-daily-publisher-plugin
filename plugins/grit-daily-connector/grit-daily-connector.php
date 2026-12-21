<?php
/**
 * Plugin Name: Grit Daily Connector
 * Description: Connect this site to Grit Daily Publishing Dashboard to receive articles, upload featured images, and look up authors and categories.
 * Version: 0.8.59
 * Author: Spencer Hulse
 * Requires PHP: 8.1
 * Requires at least: 6.6
 * Update URI: https://github.com/SpencerHulse/grit-daily-publisher-plugin
 */
namespace GritDailyConnector;

defined('ABSPATH') || exit;

require __DIR__ . '/delivery.php';
require __DIR__ . '/authors.php';
require __DIR__ . '/search-directives.php';
require __DIR__ . '/inline-media.php';
require __DIR__ . '/remote-updates.php';

if (!function_exists('GritDailyArticleSearch\fields')) {
    $search_fields = __DIR__ . '/article-search.php';
    require is_readable($search_fields) ? $search_fields : dirname(__DIR__) . '/shared/article-search.php';
}
if (!function_exists('GritDailyReleaseUpdates\register')) {
    $release_updates = __DIR__ . '/release-updates.php';
    require is_readable($release_updates) ? $release_updates : dirname(__DIR__) . '/shared/release-updates.php';
}
if (!function_exists('GritDailyArticleUrls\matches_site')) {
    $url_scope = __DIR__ . '/article-url-scope.php';
    require is_readable($url_scope) ? $url_scope : dirname(__DIR__) . '/shared/article-url-scope.php';
}
\GritDailyReleaseUpdates\register(__FILE__, 'connector_version');

add_action('rest_api_init', static function () {
    register_rest_route('grit-daily/v1', '/update-connector', [
        'methods' => 'POST',
        'permission_callback' => __NAMESPACE__ . '\can_update_connector',
        'callback' => __NAMESPACE__ . '\update_connector',
    ]);
    register_rest_route('grit-daily/v1', '/connection', [
        'methods' => 'GET',
        'permission_callback' => __NAMESPACE__ . '\require_admin',
        'callback' => static fn() => [
            'connector_version' => get_file_data(__FILE__, ['version' => 'Version'])['version'],
            'named_terms' => true,
            'document_media' => true,
            'image_captions' => true,
            'backdate' => true,
            'edit_delivery' => true,
            'author_edits' => true,
            'search_directives' => true,
            'seo_description' => (bool) seo_description_key(),
            'upload' => current_user_can('upload_files'),
            'publish' => current_user_can('publish_posts'),
            'seo' => defined('WPSEO_VERSION') ? 'yoast' : (defined('RANK_MATH_VERSION') ? 'rank-math' : null),
        ],
    ]);
    register_rest_route('grit-daily/v1', '/choices/(?P<kind>categories|authors)/(?P<page>[1-9][0-9]*)', [
        'methods' => 'GET',
        'permission_callback' => __NAMESPACE__ . '\require_admin',
        'callback' => __NAMESPACE__ . '\choices',
    ]);
    register_rest_route('grit-daily/v1', '/resolve-post', [
        'methods' => 'POST',
        'permission_callback' => __NAMESPACE__ . '\require_admin',
        'callback' => __NAMESPACE__ . '\resolve_post_url',
    ]);
    register_rest_route('grit-daily/v1', '/authors/create', [
        'methods' => 'POST',
        'permission_callback' => __NAMESPACE__ . '\can_create_author',
        'callback' => __NAMESPACE__ . '\create_author',
    ]);
    register_rest_route('grit-daily/v1', '/authors', [
        'methods' => 'GET',
        'permission_callback' => __NAMESPACE__ . '\require_admin',
        'callback' => __NAMESPACE__ . '\search_authors',
    ]);
    register_rest_route('grit-daily/v1', '/publication/(?P<id>[1-9][0-9]*)', [
        'methods' => 'GET',
        'permission_callback' => __NAMESPACE__ . '\require_admin',
        'callback' => __NAMESPACE__ . '\publication_status',
    ]);
    register_rest_route('grit-daily/v1', '/trash-post/(?P<id>[1-9][0-9]*)', [
        'methods' => 'POST',
        'permission_callback' => __NAMESPACE__ . '\can_edit_delivery',
        'callback' => __NAMESPACE__ . '\trash_destination_post',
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
    register_rest_route('grit-daily/v1', '/replace-delivery/(?P<key>[a-f0-9-]{36})', [
        'methods' => 'POST',
        'permission_callback' => __NAMESPACE__ . '\require_admin',
        'callback' => __NAMESPACE__ . '\retire_delivery',
    ]);
    register_rest_route('grit-daily/v1', '/deliver/(?P<key>[a-f0-9-]{36})', [
        'methods' => 'POST',
        'permission_callback' => __NAMESPACE__ . '\require_admin',
        'callback' => __NAMESPACE__ . '\deliver',
    ]);
});

add_filter('rest_index', static function (\WP_REST_Response $response): \WP_REST_Response {
    if (!current_user_can('manage_options')) {
        $data = $response->get_data();
        $data['namespaces'] = array_values(array_diff($data['namespaces'] ?? [], ['grit-daily/v1']));
        foreach (array_keys($data['routes'] ?? []) as $route) {
            if ($route === '/grit-daily/v1' || str_starts_with($route, '/grit-daily/v1/')) {
                unset($data['routes'][$route]);
            }
        }
        $response->set_data($data);
    }
    return $response;
});

add_filter('rest_namespace_index', static function (\WP_REST_Response $response, \WP_REST_Request $request): \WP_REST_Response {
    if (strtolower(untrailingslashit($request->get_route())) === '/grit-daily/v1' && !current_user_can('manage_options')) {
        return new \WP_REST_Response(['code' => 'rest_no_route', 'message' => 'No route found.'], 404);
    }
    return $response;
}, 10, 2);

function require_admin() {
    if (current_user_can('manage_options')) {
        return true;
    }
    return delivery_error('grit_admin_required', 'This connector requires an administrator account.', rest_authorization_required_code());
}

function resolve_post_url(\WP_REST_Request $request) {
    $url = $request->get_param('url');
    if (!is_string($url) || strlen($url) > 2048 ||
        (!\GritDailyArticleUrls\matches_site($url, home_url('/')) && !\GritDailyArticleUrls\matches_site($url, site_url('/')))) {
        return delivery_error('grit_invalid_article_url', 'Use the current article URL for this WordPress site.', 400);
    }
    $id = url_to_postid($url);
    if (!$id || get_post_type($id) !== 'post' || in_array(get_post_status($id), ['trash', 'auto-draft'], true)) {
        return delivery_error('grit_article_not_found', 'No standard WordPress post matched that permalink.', 404);
    }
    if (!current_user_can('edit_post', $id)) {
        return delivery_error('grit_article_no_access', 'The account cannot edit this post.', 403);
    }
    return delivery_result($id) + ['title' => get_post_field('post_title', $id, 'raw')];
}

function choices(\WP_REST_Request $request) {
    $page = (int) $request['page'];
    $size = (int) $request->get_param('per_page') === 500 ? 500 : 100;
    if ($page < 1 || $page > intdiv(PHP_INT_MAX, $size)) {
        return new \WP_Error('grit_page', 'Invalid lookup page.', ['status' => 400]);
    }
    if ($request['kind'] === 'categories') {
        $terms = get_terms([
            'taxonomy' => 'category', 'hide_empty' => false, 'number' => $size + 1, 'offset' => ($page - 1) * $size,
            'orderby' => 'name',
        ]);
        if (is_wp_error($terms)) {
            return $terms;
        }
        return ['items' => array_map(static fn($term) => ['id' => $term->term_id, 'name' => $term->name], array_slice($terms, 0, $size)),
            'next_page' => count($terms) > $size ? $page + 1 : null];
    }
    $result = author_choices($page, count: $size);
    $result['profile_names'] = true;
    update_meta_cache('user', array_column($result['items'], 'id'));
    foreach ($result['items'] as &$item) {
        $nickname = trim((string) get_user_meta($item['id'], 'nickname', true));
        $first = trim((string) get_user_meta($item['id'], 'first_name', true));
        $last = trim((string) get_user_meta($item['id'], 'last_name', true));
        $item['aliases'] = array_values(array_filter([$nickname, $first !== '' && $last !== '' ? "$first $last" : ''], 'strlen'));
    }
    unset($item);
    return $result;
}

function search_authors(\WP_REST_Request $request): array {
    $term = sanitize_text_field($request->get_param('search'));
    $term = str_replace('*', '', $term);
    if (strlen($term) < 2) {
        return ['items' => [], 'next_page' => null];
    }
    return author_choices(1, $term, 30);
}

function author_choices(int $page, string $term = '', int $count = 100): array {
    if (!current_user_can('edit_others_posts')) {
        $user = wp_get_current_user();
        $matches = $term === '' || stripos($user->display_name, $term) !== false;
        return ['items' => $matches ? [['id' => $user->ID, 'name' => $user->display_name]] : [], 'next_page' => null];
    }
    $args = [
        'capability__in' => ['edit_posts'], 'number' => $count, 'paged' => $page,
        'orderby' => ['display_name' => 'ASC', 'ID' => 'ASC'], 'count_total' => true,
        'fields' => ['ID', 'display_name'],
    ];
    if ($term !== '') {
        $args['search'] = '*' . $term . '*';
        $args['search_columns'] = ['display_name'];
    }
    $query = new \WP_User_Query($args);
    $items = array_map(static fn($author) => ['id' => (int) $author->ID, 'name' => $author->display_name], $query->get_results());
    $per_page = max(1, (int) $query->get('number'));
    return ['items' => $items, 'next_page' => $items && $page * $per_page < $query->get_total() ? $page + 1 : null];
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
