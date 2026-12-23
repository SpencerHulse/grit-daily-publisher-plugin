<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

function normalize_preset(array $data): array {
    $out = ['tags'=>sanitize_text_field($data['tags'] ?? ''), 'closing'=>clean_add_in((string)($data['closing'] ?? '')), 'outlets'=>[]];
    foreach ((array) ($data['outlets'] ?? []) as $group=>$values) {
        if (!is_array($values) || !preg_match('/^[a-f0-9]{64}$/D', $group)) continue;
        $settings = [];
        foreach (['account','author','author_label','tags'] as $field) $settings[$field] = sanitize_text_field($values[$field] ?? '');
        $settings['categories'] = array_map('sanitize_text_field', (array) ($values['categories'] ?? []));
        $out['outlets'][$group] = $settings;
    }
    return $out;
}

function saved_presets(): array {
    return get_user_meta(get_current_user_id(), '_grit_presets', true) ?: [];
}

add_action('wp_ajax_grit_preset', static function () {
    ops_auth();
    $list = saved_presets();
    $name = sanitize_text_field(input('name'));
    if (!$name || strlen($name)>120) wp_send_json_error('Use a short preset name.');
    if (input('remove') === '1') unset($list[$name]);
    else {
        $data = json_decode(input('data'), true, 12);
        if (!is_array($data) || strlen(input('data'))>64000) wp_send_json_error('Invalid or oversized preset.');
        $list[$name] = normalize_preset($data);
    }
    uksort($list, 'strnatcasecmp');
    update_user_meta(get_current_user_id(), '_grit_presets', wp_slash($list));
    if ($list !== saved_presets()) wp_send_json_error('Could not save your presets.');
    wp_send_json_success($list);
});

function copy_routing(int $id): array {
    if (get_post_type($id) !== 'grit_submission' || get_post_status($id) !== 'private') return [];
    $outlets = [];
    $sites = sites();
    foreach ((array) single_value($id,'_grit_deliveries') as $account) {
        if (!isset($sites[$account])) continue;
        $job = single_value($id, '_grit_card_' . $account) ?: single_value($id,'_grit_job_' . $account);
        $post = $job['post'] ?? [];
        if (!$post) continue;
        $outlets[site_group($sites[$account]['url'])] = [
            'account'=>$account,'author'=>(string) ($post['author'] ?? ''), 'author_label'=>$job['log_author'] ?? '',
            'tags'=>implode(', ', $post['tag_names'] ?? []),
            'categories'=>array_merge(array_map('strval',$post['categories'] ?? []),
                array_map(static fn($name) => 'name:' . $name, $post['category_names'] ?? [])),
        ];
    }
    return normalize_preset(compact('outlets'));
}

function workspace_bar(int $id = 0): void {
    printf('<div class="grit-work" data-work="%d"><div class="grit-publication-actions">
        <select aria-label="Publishing preset"><option value="">Publishing presets</option></select>
        <button class="button" type="button" data-apply>Apply</button>
        <button class="button" type="button" data-save>Save preset</button>
        <button class="button-link" type="button" data-remove>Delete preset</button>
        <button class="button" type="button" data-restore hidden>Restore autosave</button>
        <button class="button-link" type="button" data-clear hidden>Clear autosave</button>
        </div><small role="status">Autosaves text and outlet choices in this tab. Reselect local files after recovery.</small></div>', $id);
}

function duplicate_matches(array $requests): array {
    $sites = sites();
    $warnings = $targets = $seen = [];
    foreach ($requests as $row) {
        if (!is_array($row)) continue;
        $record = absint($row['id'] ?? 0);
        $source = $record ? single_value($record, '_grit_origin') ?: single_value($record,'_grit_google_document') : ($row['source'] ?? '');
        $options = $row['outlets'] ?? [];
        if ($record && !empty($row['lazy'])) {
            $saved = (array) single_value($record, '_grit_batch_review');
            $options = batch_destination_values($saved, $sites);
        }
        foreach ((array) $options as $group=>$fields) {
            if (!is_array($fields) || empty($fields['account'])) continue;
            $title = title_text_key(sanitize_text_field(($fields['title'] ?? '') ?: ($row['title'] ?? '')));
            $slug = sanitize_title(($fields['slug'] ?? '') ?: (($row['slug'] ?? '') ?: $title));
            $repeat = '';
            foreach (compact('title','slug','source') as $kind=>$value) {
                if (!is_string($value) || $value === '') continue;
                if (isset($seen[$group][$kind][$value])) $repeat = $kind;
                $seen[$group][$kind][$value] = true;
            }
            if ($repeat) {
                $label = $sites[$fields['account']]['label'] ?? 'Outlet';
                $warnings[] = $label . ' · same ' . $repeat . ' in this batch · ' . $title;
                if (count($warnings) >= 12) return $warnings;
            }
            $targets[$group][] = compact('title','slug','source');
        }
    }
    if (!$targets) return [];
    foreach (delivery_cards() as [$record,$account,$job]) {
        if (!isset($sites[$account]) || !in_array($job['remote_status'] ?? '', ['publish','future'],true)) continue;
        $group = site_group($sites[$account]['url']);
        if (!isset($targets[$group])) continue;
        $headline = $job['remote_title'] ?? $job['post']['title'] ?? '';
        $title = title_text_key($headline);
        $slug = $job['remote_slug'] ?? $job['post']['slug'] ?? sanitize_title($headline);
        foreach ($targets[$group] as $candidate) {
            $reason = '';
            if ($candidate['source'] && $candidate['source'] === ($job['origin'] ?? '')) $reason = 'same document';
            elseif ($slug && $slug === $candidate['slug']) $reason = 'same slug';
            elseif ($title && $title === $candidate['title']) $reason = 'same title';
            elseif (strlen($title) >= 20 && strlen($title) <= 240 && abs(strlen($candidate['title'])-strlen($title)) <= 10 &&
                levenshtein($title, $candidate['title']) <= min(10, (int) (strlen($title)*0.1))) $reason = 'similar title';
            if ($reason) {
                $warnings[] = $job['label'] . ' · ' . $reason . ' · ' . $headline;
                break;
            }
        }
        if (count($warnings) >= 12) break;
    }
    return $warnings;
}

add_action('wp_ajax_grit_duplicates', static function () {
    ops_auth();
    $rows = json_decode(input('data'), true, 10);
    if (!is_array($rows) || count($rows)>BATCH_LIMIT || strlen(input('data'))>512000) wp_send_json_error('Could not check the submitted outlets.');
    require_once __DIR__.'/link-index.php';
    wp_send_json_success(array_merge(duplicate_matches($rows),link_preflight($rows)));
});
