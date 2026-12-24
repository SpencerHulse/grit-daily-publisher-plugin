<?php
namespace GritDailyConnector;

defined('ABSPATH') || exit;

foreach (['drafts'=>'draft', 'pending'=>'pending'] as $path=>$status) {
    connector_route('/' . $path, [
        'methods' => 'GET',
        'permission_callback' => __NAMESPACE__ . '\require_admin',
        'callback' => static fn($request) => editorial_list($request, $status),
    ]);
}
connector_route('/authors/directory', [
    'methods' => 'GET',
    'permission_callback' => __NAMESPACE__ . '\can_manage_authors',
    'callback' => __NAMESPACE__ . '\author_directory',
]);
connector_route('/authors/(?P<id>[1-9][0-9]*)', [
    'methods' => 'GET,POST',
    'permission_callback' => __NAMESPACE__ . '\can_manage_authors',
    'callback' => __NAMESPACE__ . '\author_profile',
]);
foreach (['match', 'sync'] as $operation) {
    connector_route('/authors/' . $operation, [
        'methods' => 'POST',
        'permission_callback' => __NAMESPACE__ . '\can_manage_authors',
        'callback' => static fn($request) => profile_by_email($request, $operation === 'sync'),
    ]);
}
connector_route('/inline-ticket', [
    'methods' => 'POST',
    'permission_callback' => __NAMESPACE__ . '\require_admin',
    'callback' => __NAMESPACE__ . '\issue_inline_ticket',
]);
connector_route('/inline-upload', [
    'methods' => 'POST',
    'permission_callback' => __NAMESPACE__ . '\validate_inline_ticket',
    'callback' => __NAMESPACE__ . '\receive_inline_image',
    'show_in_index' => false,
]);
connector_route('/update-connector', [
    'methods' => 'POST',
    'permission_callback' => __NAMESPACE__ . '\can_update_connector',
    'callback' => __NAMESPACE__ . '\update_connector',
]);
connector_route('/connection', [
    'methods' => 'GET',
    'permission_callback' => __NAMESPACE__ . '\require_admin',
    'callback' => static fn() => [
        'connector_version' => get_file_data(PLUGIN_FILE, ['version' => 'Version'])['version'],
        'named_terms' => true,
        'document_media' => true,
        'image_captions' => true,
        'inline_credits' => true,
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
connector_route('/choices/(?P<kind>categories|authors)/(?P<page>[1-9][0-9]*)', [
    'methods' => 'GET',
    'permission_callback' => __NAMESPACE__ . '\require_admin',
    'callback' => __NAMESPACE__ . '\choices',
]);
connector_route('/resolve-post', [
    'methods' => 'POST',
    'permission_callback' => __NAMESPACE__ . '\require_admin',
    'callback' => __NAMESPACE__ . '\resolve_post_url',
]);
foreach (['/authors/create','/authors/create-placeholder'] as $authorPath) connector_route($authorPath, [
    'methods' => 'POST',
    'permission_callback' => __NAMESPACE__ . '\can_create_author',
    'callback' => __NAMESPACE__ . '\create_author',
]);
connector_route('/authors', [
    'methods' => 'GET',
    'permission_callback' => __NAMESPACE__ . '\require_admin',
    'callback' => __NAMESPACE__ . '\search_authors',
]);
connector_route('/publication/(?P<id>[1-9][0-9]*)', [
    'methods' => 'GET',
    'permission_callback' => __NAMESPACE__ . '\require_admin',
    'callback' => __NAMESPACE__ . '\publication_status',
]);
connector_route('/trash-post/(?P<id>[1-9][0-9]*)', [
    'methods' => 'POST',
    'permission_callback' => __NAMESPACE__ . '\can_edit_delivery',
    'callback' => __NAMESPACE__ . '\trash_destination_post',
]);
connector_route('/post/(?P<id>[1-9][0-9]*)', [
    'methods' => 'GET',
    'permission_callback' => __NAMESPACE__ . '\can_edit_delivery',
    'callback' => static function (\WP_REST_Request $request) {
        $id = (int) $request['id'];
        $snapshot = delivery_snapshot($id);
        $snapshot['supports_metadata_edits'] = true;
        $snapshot['supports_backdate_edits'] = true;
        $snapshot['supports_live_backdate'] = true;
        if ($request->get_param('editor_choices')) $snapshot += apple_news_publication($id);
        $media = $snapshot['featured_media'];
        if ($media && current_user_can('edit_post', $media) && wp_attachment_is_image($media)) {
            $snapshot['featured_credit'] = (string) get_post_field('post_excerpt', $media, 'raw');
        }
        if ($request->get_param('editor_choices')) {
            $categories = get_terms(['taxonomy'=>'category', 'hide_empty'=>false, 'fields'=>'id=>name']);
            $tags = wp_get_post_tags($id, ['fields'=>'names']);
            if (is_wp_error($categories)) return $categories;
            if (is_wp_error($tags)) return $tags;
            $snapshot['category_choices'] = $categories;
            $snapshot['tag_names'] = $tags;
        }
        return $snapshot;
    },
]);
connector_route('/post/(?P<id>[1-9][0-9]*)/(?P<key>[a-f0-9-]{36})', [
    'methods' => 'POST',
    'permission_callback' => __NAMESPACE__ . '\can_edit_delivery',
    'callback' => __NAMESPACE__ . '\deliver',
]);
connector_route('/replace-delivery/(?P<key>[a-f0-9-]{36})', [
    'methods' => 'POST',
    'permission_callback' => __NAMESPACE__ . '\require_admin',
    'callback' => __NAMESPACE__ . '\retire_delivery',
]);
connector_route('/deliver/(?P<key>[a-f0-9-]{36})', [
    'methods' => 'POST',
    'permission_callback' => __NAMESPACE__ . '\require_admin',
    'callback' => __NAMESPACE__ . '\deliver',
]);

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

// Library reads do not need delivery, media, profile or plugin upgrade handlers.
foreach (['/library','/library/changes'] as $path) {
    register_rest_route('grit-daily/v1',$path,[
        'methods'=>'GET',
        'permission_callback'=>static fn()=>current_user_can('manage_options') ? true :
            new \WP_Error('grit_admin_required','Administrator access required.',['status'=>rest_authorization_required_code()]),
        'callback'=>static function ($request) use ($path) {
            require_once __DIR__.'/library.php';
            $since = $path === '/library/changes' ? max(1,absint($request['since'])) : 0;
            return library_page(absint($request['before']),$since,absint($request['after']),sanitize_key($request['generation'] ?? ''),sanitize_key($request['journal'] ?? ''));
        },
    ]);
}

connector_route('/(?:repair-link|link-change)/(?P<id>[1-9][0-9]*)', [
    'methods'=>'POST',
    'permission_callback'=>__NAMESPACE__ . '\can_edit_delivery',
    'callback'=>static function ($request) {
        require_once __DIR__.'/repair-link.php';
        return repair_link($request);
    },
]);
