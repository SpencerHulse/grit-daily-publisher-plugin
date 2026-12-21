<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

function campaign_url(int $row = 0): string {
    return admin_url('admin.php?page=' . PAGE . '&tab=campaigns' . ($row ? '&fix=' . $row : ''));
}

function campaign_record(array $row, array $known): ?object {
    $share = google_doc_share($row['Draft']);
    return $share ? ($known[hash('sha256', $share['id'])] ?? null) : null;
}

function campaign_text_columns(): array {
    return ['headline' => 'Title', 'slug' => 'Slug', 'meta' => 'Meta Description', 'tags' => 'Tags', 'credit' => 'Photo Credit'];
}

function campaign_choices(array $saved, bool $sort = true): array {
    $authors = ($saved['library']['authors'] ?? []) + ($saved['authors'] ?? []);
    $categories = $saved['library']['categories'] ?? [];
    foreach ($saved['categories'] ?? [] as $name) {
        if (!in_array($name, $categories, true)) $categories['name:' . $name] = $name;
    }
    if ($sort) {
        asort($authors, SORT_NATURAL | SORT_FLAG_CASE);
        asort($categories, SORT_NATURAL | SORT_FLAG_CASE);
    }
    return [$authors, $categories];
}

// A manual choice is scoped to an account. Never reuse another outlet's numeric IDs.
function campaign_override(array $pick, array $saved): array {
    [$authors, $categories] = campaign_choices($saved, false);
    $author = $pick['author'] ?? '';
    $category = $pick['category'] ?? '';
    if (($author !== '' && (!is_string($author) || !isset($authors[$author]) || (int) $author < 1)) ||
        ($category !== '' && (!is_string($category) || !isset($categories[$category])))) {
        return ['warning' => 'Saved author or category is unavailable. Edit this row.'];
    }
    $values = [];
    if ($author !== '') $values += ['author' => $author, 'author_label' => $authors[$author]];
    if ($category !== '') $values['categories'] = [$category];
    return $values;
}

add_action('wp_ajax_grit_campaign_editor', static function () {
    if (!current_user_can(CAPABILITY)) wp_send_json_error('Administrator access required.', 403);
    check_ajax_referer('grit_sheet_row', 'nonce');
    $sheet = get_user_meta(get_current_user_id(), '_grit_sheet', true);
    $number = absint(input('row'));
    if (!isset($sheet['rows'][$number]) || input('sheet') !== $sheet['id']) {
        wp_send_json_error('The campaign changed. Reload before editing.');
    }
    ob_start();
    campaign_editor($sheet, $number, sites(), saved_choices());
    wp_send_json_success(ob_get_clean());
});

// Only propagate an unresolved spreadsheet value to the same publishing account.
// Recompute the match set on save so a stale editor cannot include unseen rows.
function campaign_matches(array $sheet, int $number, string $account, string $key, array $sites, array $choices, array $known): array {
    if (!isset($sites[$account]) || !in_array($key, ['category', 'author'], true)) return [];
    $column = ucfirst($key);
    $source = $sheet['rows'][$number][$column] ?? '';
    $label = $sites[$account]['label'];
    if ($source === '' || count(array_keys(array_column($sites, 'label'), $label, true)) !== 1) return [];
    $saved = $choices[site_group($sites[$account]['url'])] ?? [];
    if ($key === 'category') {
        [, $terms] = campaign_choices($saved, false);
        if (count(array_keys($terms, $source, true)) === 1) return [];
    } elseif (!isset(sheet_author($source, $saved)['warning'])) {
        return [];
    }
    $matches = [];
    foreach ($sheet['rows'] as $index => $candidate) {
        if (($candidate[$column] ?? '') !== $source || isset($candidate['manual']) ||
            isset($candidate['replacements'][$account][$key]) ||
            !in_array($label, array_map('trim', explode(',', $candidate['Outlet'])), true) ||
            campaign_record($candidate, $known)) continue;
        $matches[] = $index;
    }
    return in_array($number, $matches, true) && count($matches) > 1 ? $matches : [];
}

function campaign_match_token(array $sheet, int $number, string $account, string $key, array $matches): string {
    return 'campaign_replace_' . sheet_signature([$sheet['id'], $number, $account, $key, $matches]);
}

function campaign_apply_replacements(array &$sheet, int $number, array $manual, array $requests, array $sites, array $choices, array $known): void {
    foreach ($requests as $account => $fields) {
        foreach ((array) $fields as $key => $token) {
            $value = $manual[$account][$key] ?? '';
            $matches = campaign_matches($sheet, $number, $account, $key, $sites, $choices, $known);
            if (!$matches || !is_string($token) || !wp_verify_nonce($token, campaign_match_token($sheet, $number, $account, $key, $matches))) {
                throw new \InvalidArgumentException('Matching rows changed. Reopen this row to review the new count.');
            }
            if ($value === '') throw new \InvalidArgumentException('Select a replacement before applying it to other rows.');
            foreach ($matches as $index) {
                if ($index !== $number) $sheet['rows'][$index]['replacements'][$account][$key] = $value;
            }
        }
    }
}

function campaign_editor(array $sheet, int $number, array $sites, array $choices): void {
    $row = $sheet['rows'][$number] ?? null;
    echo '<section class="grit-panel" data-campaign-editor><a href="' . esc_url(campaign_url()) . '">← Campaign</a>';
    if (!$row) {
        echo '<p>Row unavailable.</p></section>';
        return;
    }
    $known = sheet_known_documents();
    $record = campaign_record($row, $known);
    if ($record && ($record->post_status !== 'draft' || (int) $record->post_author !== get_current_user_id())) {
        echo '<p>This document has already been imported. Use the delivery controls on the campaign.</p></section>';
        return;
    }
    $day = $row['Publication Date'];
    $invalid = false;
    try {
        sheet_timing($day, $number);
    } catch (\InvalidArgumentException $e) {
        $invalid = true;
    }
    $row['Publication Date'] = $invalid ? '' : $day;
    $values = sheet_mapping($row, $sites, $choices, $sheet['checks'] ?? []);
    echo '<h2>Edit campaign row ' . $number . '</h2><p>' . esc_html($row['Title'] ?: $row['Draft']) . '</p>';
    echo '<p>' . esc_html(($row['blocked'] ?? $row['import_error'] ?? '') . ' ' . $values['sheet_warnings']) . '</p>';
    form('grit_campaign_save');
    printf('<input type="hidden" name="row" value="%d"><input type="hidden" name="sheet" value="%s">', $number, esc_attr($sheet['id']));
    wp_nonce_field('campaign_row_' . $sheet['id'] . '_' . $number . '_' . sheet_signature($sheet['rows'][$number]), 'row_token', false);
    if (!$record) {
        field('Google Docs URL', 'draft', 'url', true, $row['Draft']);
        echo '<details><summary>Title, slug, SEO and credit</summary>';
        foreach (campaign_text_columns() as $name => $label) field($label, $name, 'text', false, $row[$label]);
        echo '</details>';
    }
    field('Publication date (Eastern)', 'day', 'date', $invalid, $row['Publication Date']);
    if ($invalid) echo '<p>Original value · ' . esc_html($day) . '. Choose one date.</p>';
    echo '<p>Today or blank publishes now when queued. Other dates use 8 a.m. Eastern.</p>';
    echo '<h3>Outlets and bylines</h3><p>Original selection · ' . esc_html($row['Outlet'] ?: 'None') . ' · ' .
        esc_html($row['Author'] ?: 'Connected account') . ' · ' . esc_html($row['Category'] ?: 'No category') . '</p>';
    echo '<p>Choose each outlet, then confirm the account, author and category. Saving replaces the row’s outlet selections. It does not send anything.</p>';
    echo '<input type="search" data-outlet-filter aria-label="Search outlets" placeholder="Search outlets or accounts">';
    $active = array_column($values['destinations'] ?? [], 'account');
    uksort($sites, static fn($a, $b) => in_array($b, $active) <=> in_array($a, $active));
    foreach ($sites as $id => $site) {
        $group = site_group($site['url']);
        $saved = $choices[$group] ?? [];
        $options = $values['destinations'][$group] ?? [];
        $checked = ($options['account'] ?? '') === (string) $id;
        if (!$checked) {
            $options = isset($row['manual']) ? [] : sheet_author($row['Author'] ?? '', $saved);
            [, $categories] = campaign_choices($saved, false);
            $matches = array_keys($categories, $row['Category'], true);
            if (!isset($row['manual']) && count($matches) === 1) $options['categories'] = [(string) $matches[0]];
        }
        printf('<div class="grit-campaign-outlet"><label><input type="checkbox" name="outlets[]" value="%s" %s> <strong>%s</strong> · %s</label>',
            esc_attr($id), checked($checked, true, false), esc_html($site['label']), esc_html($site['user']));
        echo '<div class="grit-batch-fields">';
        foreach (campaign_choices($saved) as $index => $items) {
            $key = $index ? 'category' : 'author';
            $current = $index ? ($options['categories'][0] ?? '') : ($options['author'] ?? '');
            printf('<p class="grit-field"><label><span>%s</span><select name="pick[%s][%s]"><option value="">%s</option>',
                $index ? 'Category' : 'Author', esc_attr($id), $key, $index ? 'No category selected' : 'Use connected account');
            $original = $row[$index ? 'Category' : 'Author'] ?? '';
            if ($current === '' && $original !== '' && !isset($row['manual'][$id])) {
                printf('<option selected disabled value="unresolved">Choose %s</option>', $key);
            }
            foreach ($items as $value => $label) {
                $aliases = $index ? [] : ($saved['library']['aliases'][$value] ?? []);
                printf('<option data-aliases="%s" value="%s"%s>%s</option>', esc_attr(implode(' ', $aliases)), esc_attr($value), selected($current, $value, false),
                    esc_html($label . (is_numeric($value) ? ' (#' . $value . ')' : '')));
            }
            echo '</select></label>';
            if ($checked && $current === '' && $original !== '') {
                $matches = campaign_matches($sheet, $number, $id, $key, $sites, $choices, $known);
                if ($matches) {
                    $token = wp_create_nonce(campaign_match_token($sheet, $number, $id, $key, $matches));
                    printf('<label class="grit-replace" hidden><input type="checkbox" name="replace[%s][%s]" value="%s"><span>Replace “%s” with <strong></strong> on all %d matching rows for %s (including this row)</span></label>',
                        esc_attr($id), $key, esc_attr($token), esc_html($original), count($matches), esc_html($site['label']));
                }
            }
            echo '</p>';
        }
        echo '</div></div>';
    }
    submit_button('Save and recheck row');
    echo '</form></section>';
}

function campaign_change(array $row, array $accounts, array $picks, array $sites, array $choices): array {
    $labels = $authors = $categories = $manual = $groups = [];
    foreach ($accounts as $id) {
        if (!is_string($id) || !isset($sites[$id]) || !isset($picks[$id]['author'], $picks[$id]['category'])) {
            throw new \InvalidArgumentException('Reload and select an available account.');
        }
        $site = $sites[$id];
        $group = site_group($site['url']);
        if (isset($groups[$group]) || in_array($site['label'], $labels, true)) {
            throw new \InvalidArgumentException('Choose only one account per outlet and use unique outlet labels.');
        }
        $groups[$group] = true;
        $saved = $choices[$group] ?? [];
        $options = campaign_override($picks[$id], $saved);
        if (isset($options['warning'])) throw new \InvalidArgumentException($options['warning']);
        [, $terms] = campaign_choices($saved, false);
        $labels[] = $site['label'];
        $authors[] = $options['author_label'] ?? 'Connected account';
        $categories[] = $terms[$picks[$id]['category']] ?? 'None';
        $manual[$id] = ['author' => $picks[$id]['author'], 'category' => $picks[$id]['category']];
    }
    $row['Outlet'] = implode(', ', $labels);
    $row['Author'] = implode(' / ', array_unique($authors));
    $row['Category'] = implode(' / ', array_unique($categories));
    unset($row['replacements']);
    $row['manual'] = $manual;
    return $row;
}

add_action('admin_post_grit_campaign_save', __NAMESPACE__ . '\save_campaign_row');
add_action('wp_ajax_grit_campaign_save', __NAMESPACE__ . '\save_campaign_row');

function save_campaign_row(): void {
    authorize('grit_campaign_save');
    $guided = wp_doing_ajax();
    $reject = static function (string $message, int $fix = 0) use ($guided) {
        if ($guided) wp_send_json_error($message);
        finish($fix ? 'campaigns&fix=' . $fix : 'campaigns', $message);
    };
    $user = get_current_user_id();
    $sheet = get_user_meta($user, '_grit_sheet', true);
    $number = absint(input('row'));
    $row = $sheet['rows'][$number] ?? null;
    if (!$row || input('sheet') !== $sheet['id']) $reject('The campaign changed.');
    check_admin_referer('campaign_row_' . $sheet['id'] . '_' . $number . '_' . sheet_signature($row), 'row_token');
    $known = sheet_known_documents();
    $record = campaign_record($row, $known);
    if ($record && ($record->post_status !== 'draft' || (int) $record->post_author !== $user)) {
        $reject('Already submitted. Check the delivery status.');
    }
    $updated = $sheet;
    $sites = sites();
    $choices = saved_choices();
    try {
        $row['Publication Date'] = trim(input('day'));
        sheet_timing($row['Publication Date'], $number);
        if (!$record) {
            foreach (campaign_text_columns() as $name => $label) {
                $row[$label] = sanitize_text_field(input($name));
                if (strlen($row[$label]) > 4096) throw new \InvalidArgumentException("Shorten $label to 4096 bytes or fewer.");
            }
            $row['Draft'] = trim(input('draft'));
            $share = google_doc_share($row['Draft']);
            if (!$share || strtolower(wp_parse_url($row['Draft'], PHP_URL_HOST)) !== 'docs.google.com' || campaign_record($row, $known)) {
                throw new \InvalidArgumentException('Enter a valid Google Docs link that has not already been imported.');
            }
            foreach ($sheet['rows'] as $other => $candidate) {
                if ($other !== $number && (google_doc_share($candidate['Draft'])['id'] ?? '') === $share['id']) {
                    throw new \InvalidArgumentException("This document is also on row $other.");
                }
            }
        }
        if ($guided && empty($_POST['outlets'])) throw new \InvalidArgumentException('Choose at least one outlet before continuing.');
        $row = campaign_change($row, (array) wp_unslash($_POST['outlets'] ?? []), (array) wp_unslash($_POST['pick'] ?? []), $sites, $choices);
        campaign_apply_replacements($updated, $number, $row['manual'], (array) wp_unslash($_POST['replace'] ?? []), $sites, $choices, $known);
    } catch (\InvalidArgumentException $e) {
        $reject($e->getMessage(), $number);
    }
    unset($row['blocked'], $row['cell_errors'], $row['import_error']);
    $updated['rows'][$number] = $row;
    $updated['rows'] = validate_campaign_rows($updated['rows']);
    if ($sheet !== $updated && !update_user_meta($user, '_grit_sheet', wp_slash($updated), $sheet)) {
        $reject('The campaign changed. Reload before editing.');
    }
    if ($record && get_post_status($record->ID) === 'draft') {
        $fields = sheet_mapping($row, $sites, $choices);
        $saved = (array) get_post_meta($record->ID, '_grit_batch_review', true);
        foreach (['destinations','sheet_warnings','sheet_timing','selected'] as $key) $saved[$key] = $fields[$key];
        update_post_meta($record->ID, '_grit_batch_review', wp_slash($saved));
        update_post_meta($record->ID, '_grit_sheet_defaults', $fields['sheet_timing']);
    }
    if ($guided) {
        // Correcting one duplicate URL can also unblock a different row.
        $changed = $updated;
        foreach ($updated['rows'] as $index => $value) {
            if ($index !== $number && $value === $sheet['rows'][$index]) unset($changed['rows'][$index]);
        }
        [$html] = campaign_table_rows($changed, $sites, $choices, $known, campaign_deliveries($changed, $known));
        wp_send_json_success(['rows' => $html]);
    }
    finish('campaigns#campaign-row-' . $number, "Row $number saved. Nothing was sent.");
}

// Loading WordPress post meta for hundreds of records would also load all original DOCX files.
function campaign_deliveries(array $sheet, array $known): array {
    global $wpdb;
    $ids = [];
    foreach ($sheet['rows'] as $row) {
        $record = campaign_record($row, $known);
        if ($record && $record->post_status === 'private' && (int) $record->post_author === get_current_user_id()) {
            $ids[(int) $record->ID] = true;
        }
    }
    $results = [];
    foreach (array_chunk(array_keys($ids), 10) as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $meta = [];
        $records = $wpdb->get_results($wpdb->prepare("SELECT post_id,meta_key,meta_value FROM {$wpdb->postmeta}
            WHERE post_id IN ($in) AND (meta_key='_grit_deliveries' OR meta_key LIKE %s OR meta_key LIKE %s)",
            $wpdb->esc_like('_grit_job_') . '%', $wpdb->esc_like('_grit_revision_') . '%'));
        foreach ($records as $entry) $meta[$entry->post_id][$entry->meta_key] = maybe_unserialize($entry->meta_value);
        foreach ($meta as $id => $values) {
            foreach ($values['_grit_deliveries'] ?? [] as $account) {
                if (empty($values['_grit_job_' . $account])) continue;
                $results[$id][$account] = campaign_result($values['_grit_job_' . $account], $values['_grit_revision_' . $account] ?? []);
            }
        }
    }
    return $results;
}

function campaign_result(array $job, array $revision = []): array {
    $job = publication_job($job);
    $delivered = $job['state'] === 'Delivered';
    $remote = $job['remote_status'] ?? '';
    $active = $delivered && isset($revision['state']) && $revision['state'] !== 'Delivered' ? $revision : $job;
    $failed = failed_delivery($active);
    $queued = $active['state'] === 'Queued';
    $status = $delivered && !$failed && !$queued ? ([
        'publish' => 'Published', 'draft' => 'Draft', 'pending' => 'Pending', 'future' => 'Scheduled', 'trash' => 'Trashed',
    ][$remote] ?? 'Check status') : $active['state'];
    $detail = $failed ? ($active['detail'] ?? '') : ($job['publication_error'] ?? $job['status_error'] ?? '');
    $link = $delivered && empty($job['publication_error']) && is_live_publication($job) ? $job['link'] : '';
    $retry = !$delivered && empty($job['remote_id']) && !empty($job['key']) && $failed && !in_array($active['error'] ?? '', ['grit_uncertain', 'grit_uncertain_post', 'grit_uncertain_media', 'grit_conflict', 'grit_remote_changed'], true);
    return [
        'title' => $job['post']['title'] ?? '', 'label' => $job['label'] ?? '', 'status' => $status,
        'scheduled_at' => $job['scheduled_at'] ?? (!empty($job['post']['date_gmt']) ? strtotime($job['post']['date_gmt'] . ' UTC') : 0),
        'published_at' => (int) ($job['published_at'] ?? 0),
        'detail' => $detail, 'link' => $link, 'issue' => $failed || $detail !== '' || ($delivered && !$link && $remote !== 'future'),
        'release' => $job['state'] === 'Waiting' && !empty($job['campaign']) && empty($job['remote_id']) && !empty($job['key']),
        'confirmed' => $delivered && !$failed && !$queued && !empty($job['remote_id']) && !$detail &&
            (($remote === 'publish' && (($job['post']['status'] ?? '') !== 'future' || schedule_due($job))) || ($remote === 'future' && ($job['post']['status'] ?? '') === 'future')),
        'retry' => $retry, 'send' => $queued, 'refresh' => $delivered && !$queued && !empty($job['remote_id']),
        'repair' => $delivered && !$failed && !$queued && $remote === 'draft' && (!empty($job['campaign']) || !empty($job['progress_token'])) &&
            !empty($job['remote_id']) && !empty($job['remote_version']) && in_array($job['post']['status'] ?? '', ['publish', 'future'], true),
        'publish' => $delivered && !$failed && !$queued && $remote === 'draft',
    ];
}

function campaign_result_html(int $id, string $account, array $result): string {
    $html = sprintf('<div class="grit-campaign-delivery" data-record="%d" data-account="%s" data-live="%d" data-issue="%d"><strong>%s · %s</strong>',
        $id, esc_attr($account), (bool) $result['link'], $result['issue'], esc_html($result['label']), esc_html($result['status']));
    if ($result['detail']) $html .= '<small>' . esc_html($result['detail']) . '</small>';
    if ($result['link']) $html .= sprintf('<a target="_blank" rel="noopener noreferrer" href="%s">Live article ↗</a>', esc_url($result['link']));
    foreach (['release' => 'Resume', 'repair' => 'Retry status', 'retry' => 'Retry', 'send' => 'Send now', 'publish' => 'Publish now', 'refresh' => 'Refresh'] as $action => $text) {
        if ($result[$action]) $html .= sprintf('<button type="button" class="button button-small" data-operation="%s">%s</button>', $action, $text);
    }
    if ($result['issue']) $html .= sprintf('<a href="%s" target="_blank" rel="noopener">Edit delivery ↗</a>', esc_url(revision_url($id, $account)));
    return $html . '</div>';
}

// A manual retry on a confirmed draft must only update that post, at its saved version.
function campaign_retry_status(int $id, string $account, array $job): string {
    $site = sites()[$account];
    $post = array_intersect_key($job['post'], array_flip(['status', 'date_gmt']));
    if ($post['status'] === 'publish' && isset($post['date_gmt'])) {
        $caps = destination_capabilities($site);
        if (is_wp_error($caps) || version_compare($caps['connector_version'] ?? '0', '0.8.60', '<')) {
            return 'Update the Connector to preserve the backdate when retrying this draft.';
        }
    }
    $payload = ['version' => $job['remote_version'], 'post' => $post];
    $response = request($site, 'post/' . $job['remote_id'] . '/' . wp_generate_uuid4(), $payload, query: ['campaign' => 1]);
    if (is_wp_error($response) || (int) ($response['id'] ?? 0) !== (int) $job['remote_id']) {
        refresh_publication($id, $account, true);
        return is_wp_error($response) ? $response->get_error_message() : 'Unable to verify this post.';
    }
    $updated = record_remote_post($job, $site, $response);
    unset($updated['publication_error']);
    update_post_meta($id, '_grit_job_' . $account, wp_slash($updated), $job);
    return '';
}

add_action('wp_ajax_grit_campaign_delivery', static function () {
    if (!current_user_can(CAPABILITY)) wp_send_json_error('Administrator access required.', 403);
    check_ajax_referer('grit_sheet_row', 'nonce');
    $sheet = get_user_meta(get_current_user_id(), '_grit_sheet', true);
    $row = $sheet['rows'][absint(input('row'))] ?? null;
    $id = absint(input('record'));
    $account = sanitize_key(input('account'));
    $operation = input('operation');
    $record = $row ? campaign_record($row, sheet_known_documents()) : null;
    if (!$record || $sheet['id'] !== input('sheet') || (int) $record->ID !== $id ||
        (int) $record->post_author !== get_current_user_id() || !isset(sites()[$account]) ||
        !($job = delivery_job_for($id, $account))) wp_send_json_error('Delivery unavailable. Reload the campaign.', 409);
    $state = campaign_result($job, (array) get_post_meta($id, '_grit_revision_' . $account, true));
    $message = '';
    if (in_array($operation, ['release', 'retry', 'repair'], true)) {
        // A stale browser or a lost AJAX response can replay an action. Return
        // the latest card without writing if it is no longer eligible.
        $sent = run_locked_delivery($id, $account, static function ($id, $account) use ($operation, $job, &$message) {
            $fresh = delivery_job_for($id, $account);
            if (!$fresh || empty($fresh['key']) || $fresh['key'] !== $job['key']) return;
            $revision = (array) get_post_meta($id, '_grit_revision_' . $account, true);
            if (!campaign_result($fresh, $revision)[$operation]) return;
            if ($operation === 'repair') {
                $message = campaign_retry_status($id, $account, $fresh);
            } else {
                dispatch_queued_post($id, $account, true);
            }
        });
        if (!$sent) wp_send_json_error('The outlet is busy. Wait for the current request to finish.');
    } elseif (!in_array($operation, ['send','refresh','publish'], true) || !$state[$operation]) {
        wp_send_json_error('The delivery changed. Reload the campaign.');
    } elseif ($operation === 'refresh') {
        refresh_publication($id, $account, true);
    } elseif ($operation === 'publish') {
        $result = publish_destination_draft($id, $account);
    } else {
        $result = send_queued_delivery($id, $account);
    }
    $job = delivery_job_for($id, $account);
    if (!$job) wp_send_json_error('Delivery no longer available.');
    $state = campaign_result($job, (array) get_post_meta($id, '_grit_revision_' . $account, true));
    wp_send_json_success(['html' => campaign_result_html($id, $account, $state), 'issue' => $state['issue'],
        'confirmed' => $state['confirmed'], 'retry' => $state['retry'],
        'message' => $message ?: $state['detail'] ?: ($result['message'] ?? $state['status'])]);
});

function campaign_csv($stream, array $sheet, array $known, array $deliveries): void {
    fwrite($stream, "\xEF\xBB\xBF");
    fputcsv($stream, ['Row','Title','Outlet','Status','Live URL','Google Doc'], ',', '"', '');
    foreach ($sheet['rows'] as $number => $row) {
        $record = campaign_record($row, $known);
        $items = $deliveries[$record->ID ?? 0] ?? [];
        if (!$items) $items[] = ['title' => $row['Title'], 'label' => $row['Outlet'], 'link' => '',
            'status' => $record ? 'Imported' : (isset($row['blocked']) ? 'Blocked' : 'Not submitted')];
        foreach ($items as $result) {
            $fields = [$number, $result['title'] ?: $row['Title'], $result['label'], $result['status'], $result['link'], $row['Draft']];
            fputcsv($stream, array_map(static fn($value) => preg_match('/^\s*[=+@-]/u', $value) ? "'" . $value : $value, $fields), ',', '"', '');
        }
    }
}

add_action('admin_post_grit_campaign_csv', static function () {
    authorize('grit_campaign_csv');
    $sheet = get_user_meta(get_current_user_id(), '_grit_sheet', true);
    if (!$sheet || $sheet['id'] !== input('sheet')) finish('campaigns', 'Campaign changed. Reload before exporting.');
    $known = sheet_known_documents();
    $deliveries = campaign_deliveries($sheet, $known);
    nocache_headers();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="campaign-links-' . gmdate('Y-m-d') . '.csv"');
    campaign_csv(fopen('php://output', 'w'), $sheet, $known, $deliveries);
    exit;
});

function campaign_report(array $sheet, array $known, array $deliveries): array {
    $articles = $published = $outlets = $links = [];
    $sites = sites();
    $scheduled = 0;
    $partial = false;
    $zone = new \DateTimeZone('America/New_York');
    foreach ($sheet['rows'] as $row) {
        $record = campaign_record($row, $known);
        $items = $deliveries[$record->ID ?? 0] ?? [];
        if (!$items) $partial = true;
        foreach ($items as $account => $item) {
            $future = $item['status'] === 'Scheduled';
            $url = $future ? '' : $item['link'];
            $host = wp_parse_url($url, PHP_URL_HOST);
            if (!$item['confirmed'] || (!$future && (!$host || !preg_match('~^https?://~i', $url)))) {
                $partial = true;
                continue;
            }
            if ($future) $host = wp_parse_url($sites[$account]['url'] ?? '', PHP_URL_HOST) ?: $item['label'];
            $key = $future ? "future:$record->ID:$account" : untrailingslashit($url);
            if (isset($links[$key])) continue;
            $articles[$record->ID] = true;
            if ($future) $scheduled++;
            else $published[$record->ID] = true;
            $timestamp = $future ? $item['scheduled_at'] : $item['published_at'];
            $outlets[strtolower($host)] = true;
            $links[$key] = [
                'title' => html_entity_decode(wp_strip_all_tags($item['title'] ?: $row['Title']), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?: $host,
                'outlet' => $item['label'] ?: $host,
                'url' => $url,
                'scheduled' => $future,
                'date' => $timestamp ? wp_date($future ? 'M j, Y · g:i a' : 'M j, Y', $timestamp, $zone) : '',
            ];
        }
    }
    return [
        'name' => pathinfo($sheet['name'], PATHINFO_FILENAME),
        'generated' => wp_date('M j, Y', time(), $zone),
        'published' => count($published), 'scheduled' => $scheduled,
        'articles' => count($articles), 'outlets' => count($outlets),
        'partial' => $partial, 'placements' => array_values($links),
    ];
}

add_action('wp_ajax_grit_campaign_report', static function () {
    if (!current_user_can(CAPABILITY)) wp_send_json_error('Administrator access required.', 403);
    check_ajax_referer('grit_sheet_row', 'nonce');
    $sheet = get_user_meta(get_current_user_id(), '_grit_sheet', true);
    if (!$sheet || $sheet['id'] !== input('sheet')) wp_send_json_error('Campaign changed. Reload before exporting.', 409);
    $known = sheet_known_documents();
    $report = campaign_report($sheet, $known, campaign_deliveries($sheet, $known));
    if (!$report['placements']) wp_send_json_error('No confirmed published or scheduled articles yet. Refresh outlet statuses before exporting.');
    $report['name'] = campaign_history()[$sheet['id']]['name'] ?? $report['name'];
    wp_send_json_success($report);
});
