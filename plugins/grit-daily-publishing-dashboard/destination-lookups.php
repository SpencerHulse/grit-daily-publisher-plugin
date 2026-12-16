<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

function destination_lookup_key(array $site, string $kind): string {
    $group = site_group($site['url']);
    $generation = get_transient('grit_lookup_generation_' . $group) ?: '';
    return 'grit_lookup_' . $kind . '_' . hash('sha256', implode(':', [
        $site['url'], $site['user'], $site['secret'], $generation,
    ]));
}

function invalidate_destination_lookups(string $group): void {
    set_transient('grit_lookup_generation_' . $group, wp_generate_uuid4(), HOUR_IN_SECONDS);
}

function destination_capabilities(array $site, bool $refresh = false, int $timeout = 25) {
    $key = destination_lookup_key($site, 'capabilities');
    $cached = $refresh ? false : get_transient($key);
    if (is_array($cached)) {
        return $cached;
    }
    $result = request($site, 'connection', timeout: $timeout);
    if (is_array($result) && isset($result['upload'], $result['publish'])) {
        set_transient($key, $result, MINUTE_IN_SECONDS);
    } elseif ($refresh) {
        delete_transient($key);
    }
    return $result;
}

function destination_author_search(array $site, string $search) {
    $key = destination_lookup_key($site, 'authors');
    $entries = get_transient($key);
    $entries = is_array($entries) ? $entries : [];
    $search_key = hash('sha256', $search);
    if (($entries[$search_key]['expires'] ?? 0) > time()) {
        return $entries[$search_key]['response'];
    }
    $response = request($site, 'authors', query: ['search' => $search]);
    if (!is_wp_error($response) && is_array($response['items'] ?? null)) {
        unset($entries[$search_key]);
        $entries[$search_key] = ['expires' => time() + 2 * MINUTE_IN_SECONDS, 'response' => $response];
        set_transient($key, array_slice($entries, -12, null, true), 2 * MINUTE_IN_SECONDS);
    }
    return $response;
}
