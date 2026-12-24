<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

function destination_groups(array $sites): array {
    uasort($sites, static fn(array $a, array $b) => strnatcasecmp($a['label'], $b['label']) ?: strnatcasecmp($a['user'], $b['user']));
    $groups = [];
    foreach ($sites as $id => $site) {
        $groups[site_group($site['url'])][$id] = $site;
    }
    return $groups;
}

function default_outlet_accounts(array $sites): array {
    $outlets = [];
    foreach ($sites as $site) {
        $outlets[site_group($site['url'])] ??= $site;
    }
    uasort($outlets, static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
    return $outlets;
}

function comma_names(string $value): array {
    return array_values(array_unique(array_filter(array_map('sanitize_text_field', explode(',', $value)), 'strlen')));
}

function saved_choices(): array {
    return (array) get_option('grit_destination_choices', []);
}

add_action('wp_ajax_grit_search_authors', __NAMESPACE__ . '\search_destination_authors');

function search_destination_authors(): void {
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access is required.', 403);
    }
    check_ajax_referer('grit_search_authors', 'nonce');
    $site = sites()[input('account')] ?? null;
    $search = sanitize_text_field(input('search'));
    if (!$site || strlen($search) < 2 || strlen($search) > 120) {
        wp_send_json_error('Choose an account and enter an author name.', 400);
    }
    $response = destination_author_search($site, $search);
    if (is_wp_error($response) || !is_array($response['items'] ?? null)) {
        wp_send_json_error('Live search is unavailable. Check the destination Connector or use the saved author list.', 400);
    }
    wp_send_json_success($response);
}

function fetch_outlet_library(array $account, array $kinds) {
    $library = [];
    foreach ($kinds as $kind) {
        for ($page = 1; ; $page++) {
            $result = request($account, 'choices/' . $kind . '/' . $page, query: ['per_page' => 500]);
            if (is_wp_error($result) && $result->get_error_code() === 'grit_page') {
                return new \WP_Error('grit_library', 'Update this outlet’s Connector to 0.8.59 to load the complete directory.');
            }
            $before = count($library[$kind] ?? []);
            if (is_wp_error($result) || !isset($result['items'])) {
                return new \WP_Error('grit_library', 'Could not refresh choices. Check the connection and try again.');
            }
            if ($kind === 'authors' && !empty($result['profile_names'])) $library['profile_names'] = true;
            foreach ((array) $result['items'] as $item) {
                if (isset($item['id'], $item['name'])) {
                    $id = absint($item['id']);
                    $library[$kind][$id] = sanitize_text_field($item['name']);
                    if ($kind === 'authors' && !empty($item['aliases'])) {
                        $library['aliases'][$id] = array_map('sanitize_text_field', (array) $item['aliases']);
                    }
                }
            }
            $more = array_key_exists('next_page', $result) ?
                (int) $result['next_page'] === $page + 1 : count($result['items']) === 100;
            if (!$more) {
                break;
            }
            if (count($library[$kind] ?? []) === $before) {
                return new \WP_Error('grit_library', 'The outlet repeated a directory page. Refresh its Connector and retry.');
            }
        }
    }
    $library['truncated'] = false;
    return $library;
}

function save_choices(array $sites): void {
    $group = input('group');
    $accounts = destination_groups($sites)[$group] ?? [];
    if (!$accounts) {
        finish('settings', 'This destination is no longer connected.');
    }
    $all = saved_choices();
    $choices = $all[$group] ?? [];
    if (input('refresh_choices')) {
        invalidate_destination_lookups($group);
        $account = $accounts[input('refresh_choices')] ?? null;
        if (!$account) {
            finish('settings', 'Choose a connected account.');
        }
        $library = fetch_outlet_library($account, ['categories', 'authors']);
        if (is_wp_error($library)) finish('settings', $library->get_error_message());
        $choices['library'] = $library;
        $message = 'WordPress categories and authors refreshed.';
    } else {
        $authors = [];
        foreach (preg_split('/\R/', trim(input('authors'))) as $line) {
            if ($line === '') {
                continue;
            }
            if (!preg_match('/^\s*([1-9]\d*)\s*:\s*(.+)$/D', $line, $match) || !sanitize_text_field($match[2])) {
                finish('settings', 'Enter one author per line as ID: Name.');
            }
            $authors[(int) $match[1]] = sanitize_text_field($match[2]);
        }
        $choices['authors'] = $authors;
        $choices['categories'] = comma_names(input('categories'));
        $message = 'Category and author shortcuts saved.';
    }
    if (!input('refresh_choices')) {
        invalidate_destination_lookups($group);
    }
    $all[$group] = $choices;
    update_option('grit_destination_choices', $all, false);
    finish('settings', $message);
}

function destination_settings(): void {
    $choices = saved_choices();
    printf('<div class="grit-publication-actions" data-grit-connector-controls data-nonce="%s" hidden>
        <button type="button" class="button" data-grit-check-connectors>Refresh versions</button>
        <button type="button" class="button button-primary" data-grit-update-connectors>Update all outdated connectors</button>
        <span role="status" data-grit-connector-progress></span></div>', esc_attr(wp_create_nonce('grit_connector_settings')));
    echo '<div data-grit-connector-sites>';
    $groups = destination_groups(sites());
    $latest = connector_version(get_transient('grit_latest_connector_version'));
    $positions = array_flip(array_keys($groups));
    $versions = $manual_updates = [];
    foreach ($groups as $group => $accounts) {
        $versions[$group] = connector_version_cache($group);
        $manual_updates[$group] = (bool) get_transient('grit_connector_manual_' . $group);
    }
    $outdated = static fn(string $version): bool => $version !== '' &&
        (version_compare($version, '0.8.16', '<') || ($latest !== '' && version_compare($version, $latest, '<')));
    uksort($groups, static fn(string $a, string $b): int =>
        ($manual_updates[$b] || $outdated($versions[$b])) <=> ($manual_updates[$a] || $outdated($versions[$a])));
    foreach ($groups as $group => $accounts) {
        $first = reset($accounts);
        $saved = $choices[$group] ?? [];
        $version = $versions[$group];
        $manual = $manual_updates[$group] || ($version !== '' && version_compare($version, '0.8.16', '<'));
        printf('<details class="grit-site" data-grit-connector-site="%s" data-outdated="%d" data-position="%d"><summary><strong>%s</strong><small>%s</small>
            <small data-grit-connector-version>%s</small><small class="grit-signal" data-grit-connector-result data-state="%s">%s</small>
            <a data-grit-connector-plugins href="%s" target="_blank" rel="noopener noreferrer"%s>Open WordPress Plugins</a></summary>',
            esc_attr($group), (int) ($manual || $outdated($version)), $positions[$group], esc_html($first['label']), esc_html($first['url']),
            esc_html($version !== '' ? 'Connector ' . $version : 'Version unknown'),
            $manual || $outdated($version) ? 'attention' : ($version && $latest ? 'current' : 'unknown'),
            $manual ? 'Manual update required' : ($outdated($version) ? 'Update available' : ($version && $latest ? 'Up to date' : 'Status unknown')),
            esc_url(trailingslashit($first['url']) . 'wp-admin/plugins.php', ['https']), $manual ? '' : ' hidden');
        echo '<div class="grit-site-body"><div class="grit-table-scroll"><table class="widefat"><thead><tr><th>Label</th><th>WordPress URL</th><th>WordPress username</th><th>Actions</th></tr></thead><tbody>';
        foreach ($accounts as $id => $site) {
            printf('<tr><td>%s</td><td>%s</td><td>%s</td><td>', esc_html($site['label']), esc_html($site['url']), esc_html($site['user']));
            form('grit_settings');
            printf('<input type="hidden" name="group" value="%s"><button class="button" name="refresh_choices" value="%s">Refresh categories and authors</button> <button class="button" name="update_connector" value="%s">Update connector</button> <button class="button" name="remove" value="%s">Remove account</button></form></td></tr>',
                esc_attr($group), esc_attr($id), esc_attr($id), esc_attr($id));
        }
        echo '</tbody></table></div><h3>Manual choices</h3>';
        form('grit_settings');
        printf('<input type="hidden" name="group" value="%s"><p class="grit-field"><label><span>Existing category names, separated by commas</span><input class="large-text" name="categories" value="%s"></label></p>',
            esc_attr($group), esc_attr(implode(', ', $saved['categories'] ?? [])));
        $authors = [];
        foreach ($saved['authors'] ?? [] as $id => $name) {
            $authors[] = $id . ': ' . $name;
        }
        echo '<p class="grit-field"><label><span>Authors, one per line as ID: Name</span><textarea name="authors" rows="4" cols="45">' .
            esc_textarea(implode("\n", $authors)) . '</textarea></label></p>';
        submit_button('Save shortcuts', 'secondary', 'save_choices');
        echo '</form></div></details>';
    }
    echo '</div>';
}

function remember_outlet_author(string $group, array $fields): void {
    $id = $fields['author'] ?? '';
    if (!is_string($id) || !ctype_digit($id) || (int) $id < 1) {
        return;
    }
    $user = get_current_user_id();
    $key = '_grit_author_usage_' . $group;
    $usage = array_filter((array) get_user_meta($user, $key, true), 'is_array');
    $name = sanitize_text_field($fields['author_label'] ?? '');
    $usage[$id] = ['count' => ($usage[$id]['count'] ?? 0) + 1, 'name' => $name ?: ($usage[$id]['name'] ?? '')];
    uasort($usage, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);
    update_user_meta($user, $key, array_slice($usage, 0, 30, true));
}

function article_search_controls(string $indexing, string $canonical, array $values = []): void {
    printf('<p class="grit-field"><label><span>Search indexing</span><select name="%s">
        <option value="index"%s>Index (site default)</option><option value="noindex"%s>Noindex</option></select></label></p>',
        esc_attr($indexing), selected(($values['indexing'] ?? 'index'), 'index', false),
        selected(($values['indexing'] ?? 'index'), 'noindex', false));
    field('Canonical URL (optional)', $canonical, 'url', value: is_string($values['canonical_url'] ?? null) ? $values['canonical_url'] : '');
}

function outlet_author_picker(string $group, array $saved, string $prefix, array $value, bool $seo, string $default_label = 'Use the connected account'): void {
    $current = static fn(string $key): string => is_string($value[$key] ?? null) ? $value[$key] : '';
    $field_name = static fn(string $key): string => $prefix === '' ? $key : $prefix . '[' . $key . ']';
    $authors = array_replace($saved['library']['authors'] ?? [], $saved['authors'] ?? []);
    asort($authors, SORT_NATURAL | SORT_FLAG_CASE);
    $usage = array_filter((array) get_user_meta(get_current_user_id(), '_grit_author_usage_' . $group, true), 'is_array');
    $favorites = [];
    foreach (array_slice($usage, 0, 5, true) as $id => $used) {
        $favorites[$id] = $authors[$id] ?? ($used['name'] ?: 'Author');
    }
    $authors = $favorites + $authors;
    if ($seo) {
        printf('<div class="grit-field grit-author-picker" data-grit-author-search data-nonce="%s" hidden>
            <label><span>Post author</span><input type="search" autocomplete="off" maxlength="120" placeholder="%s" data-grit-author-query aria-expanded="false"></label>
            <input type="hidden" name="%s" data-grit-author-label>
            <div class="grit-author-results" data-grit-author-results hidden>
            <small role="status" data-grit-author-status></small><div data-grit-author-options></div></div></div>',
            esc_attr(wp_create_nonce('grit_search_authors')), esc_attr($default_label), esc_attr($field_name('author_label')));
    }
    printf('<p class="grit-field" data-grit-author-fallback><label><span>Post author</span><select name="%s" data-grit-author-select><option value="">%s</option>', esc_attr($field_name('author')), esc_html($default_label));
    foreach ($authors as $id => $name) {
        printf('<option value="%s"%s data-name="%s"%s>%s</option>', esc_attr($id), selected($current('author'), $id, false),
            esc_attr($name), isset($favorites[$id]) ? ' data-frequent' : '', esc_html($name . ' (#' . $id . ')'));
    }
    $current_author = $current('author');
    if ($current_author !== '' && !isset($authors[$current_author]) && ctype_digit($current_author)) {
        $current_name = sanitize_text_field($current('author_label')) ?: 'Author';
        printf('<option value="%s" data-name="%s" selected>%s</option>', esc_attr($current_author), esc_attr($current_name),
            esc_html($current_name . ' (#' . $current_author . ')'));
    }
    echo '</select></label></p>';
}

function destination_picker(array $sites, string $field_root = 'destination', array $values = [], bool $seo = false, array $defaults = []): void {
    $all = saved_choices();
    $groups = destination_groups($sites);
    $scope = str_replace(['[', ']'], ['-', ''], $field_root);
    echo '<div data-grit-destinations><fieldset class="grit-outlet-list" data-grit-outlets hidden><legend>Choose outlets</legend><input type="search" placeholder="Search outlets" aria-label="Search outlets" data-find-outlets hidden><div class="grit-outlet-grid">';
    foreach ($groups as $group => $accounts) {
        $site = reset($accounts);
        printf('<label class="grit-check"><input type="checkbox" data-grit-outlet aria-controls="grit-destination-%s-%s"%s><span>%s</span></label>',
            esc_attr($scope), esc_attr($group), checked(!empty($values[$group]['include']), true, false), esc_html($site['label']));
    }
    echo '</div><p class="description" data-grit-outlet-count aria-live="polite"></p></fieldset>';
    echo '<div class="grit-tools"><a target="_blank" rel="noopener" href="'.esc_url(ops_url('authors')).'">Manage authors ↗</a>
        <label hidden>Preview for <select data-preview-outlet></select></label></div>';
    foreach ($groups as $group => $accounts) {
        $site = reset($accounts);
        $prefix = $field_root . '[' . $group . ']';
        $value = is_array($values[$group] ?? null) ? $values[$group] : $defaults;
        $current = static fn(string $key, string $default = ''): string =>
            is_string($value[$key] ?? null) ? $value[$key] : $default;
        $saved = $all[$group] ?? [];
        printf('<fieldset class="grit-destination" id="grit-destination-%s-%s" data-grit-group="%s"><legend>%s</legend>', esc_attr($scope), esc_attr($group), esc_attr($group), esc_html($site['label']));
        printf('<p class="grit-field"><label><span>Publishing account <small>%s</small></span><select name="%s" data-grit-publishing-account><option value="">Skip this site</option>',
            esc_html($site['url']), esc_attr($prefix . '[account]'));
        foreach ($accounts as $id => $account) {
            printf('<option value="%s"%s>%s</option>', esc_attr($id), selected($current('account'), $id, false),
                esc_html($account['label'] . ' — ' . $account['user']));
        }
        echo '</select></label></p><details class="grit-destination-options"><summary>Publishing options</summary>';
        if (!empty($value['sheet_author'])) {
            $match = sheet_author($value['sheet_author'], $saved);
            if (isset($match['warning'])) {
                echo '<p class="description">' . esc_html($match['warning']) . ' · Choose the byline below.</p>';
            } else {
                $value += $match;
            }
        }
        outlet_author_picker($group, $saved, $prefix, $value, $seo);
        $categories = $saved['library']['categories'] ?? [];
        foreach ($saved['categories'] ?? [] as $name) {
            if (!in_array($name, $categories, true)) {
                $categories['name:' . $name] = $name;
            }
        }
        if (!empty($value['category'])) {
            $matches = array_keys($categories, $value['category'], true);
            if (count($matches) === 1) $value['categories'] = [(string) $matches[0]];
        }
        category_checklist($categories, $prefix, (array) ($value['categories'] ?? []));
        printf('<p class="grit-field"><label><span>Status</span><select name="%s">', esc_attr($prefix . '[status]'));
        foreach (['publish' => 'Published', 'draft' => 'Draft', 'pending' => 'Pending review', 'future' => 'Scheduled', 'backdate' => 'Backdated'] as $status => $label) {
            printf('<option value="%s"%s>%s</option>', esc_attr($status), selected($current('status', 'publish'), $status, false), esc_html($label));
        }
        echo '</select></label></p>';
        printf('<input type="hidden" name="%s" value="1">', esc_attr($prefix . '[eastern]'));
        field('Scheduled or backdated time (Eastern)', $prefix . '[date]', 'datetime-local',
            value: !empty($value['eastern']) ? $current('date') : eastern_field($current('date')));
        echo '<details class="grit-overrides"><summary>Outlet overrides &amp; SEO</summary>
            <p class="description">Blank fields use the article defaults.</p>';
        field('Tags override, separated by commas', $prefix . '[tags]', value: $current('tags'));
        field('Title override', $prefix . '[title]', value: $current('title'));
        field('Slug override', $prefix . '[slug]', value: $current('slug'));
        if ($seo) {
            field('SEO meta description override', $prefix . '[meta]', value: $current('meta'));
            article_search_controls($prefix . '[indexing]', $prefix . '[canonical_url]', $value);
        }
        echo '<button type="button" class="button" data-reset-overrides>Reset to article defaults</button>
            </details></details></fieldset>';
    }
    echo '</div>';
}

function category_checklist(array $categories, string $prefix, array $selected): void {
    asort($categories, SORT_NATURAL | SORT_FLAG_CASE);
    if ($categories) {
        echo '<details class="grit-categories"><summary>Choose categories</summary>
            <p class="grit-field" data-grit-category-search hidden><label><span>Search categories</span><input type="search" placeholder="Filter categories"></label></p>
            <div class="grit-category-grid">';
        foreach ($categories as $id => $name) {
            printf('<label class="grit-check"><input type="checkbox" name="%s" value="%s"%s> %s</label>',
                esc_attr($prefix . '[categories][]'), esc_attr($id),
                checked(in_array((string) $id, $selected, true), true, false), esc_html($name . (is_int($id) ? ' (#' . $id . ')' : '')));
        }
        echo '</div></details>';
    }
}
