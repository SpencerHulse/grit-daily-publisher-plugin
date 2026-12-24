<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

// Read only the requested metadata. WP's normal post cache also loads the original DOCX and images.
function single_value(int $record, string $key) {
    global $wpdb;
    return maybe_unserialize($wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta}
        WHERE post_id=%d AND meta_key=%s ORDER BY meta_id LIMIT 1", $record, $key)));
}

function compact_job(array $job): array {
    unset($job['post']['content'], $job['post']['excerpt'], $job['replacement_image'], $job['image'], $job['inline_refs'], $job['image_captions']);
    return $job;
}

function delivery_event(int $record, string $account, string $action, array $job, int $actor): void {
    add_post_meta($record, '_grit_event', wp_slash([
        'at' => time(), 'actor' => $actor, 'action' => $action, 'outlet' => $job['label'] ?? sites()[$account]['label'] ?? '',
        'title' => $job['post']['title'] ?? get_the_title($record),
    ]));
}

function index_delivery(int $record, string $account, array $job, bool $history = true): void {
    $key = '_grit_card_' . $account;
    $old = single_value($record, $key);
    $card = compact_job(publication_job($job));
    if (!$history && empty($card['origin'])) $card['origin'] = single_value($record,'_grit_google_document') ?: '';
    $card['scheduled_at'] = $card['scheduled_at'] ?? (!empty($job['post']['date_gmt']) ? strtotime($job['post']['date_gmt'] . ' UTC') : 0);
    if (in_array($card['state'] ?? '',['Queued','Waiting'],true)) {
        $card['queue_since']=($old['state'] ?? '')===$card['state'] ? ($old['queue_since'] ?? time()) : time();
    }
    if ($old === $card) return;
    update_post_meta($record, $key, wp_slash($card));
    if (!$history) return;
    $state = static fn($value) => ($value['state'] ?? '') === 'Delivered' ? ($value['remote_status'] ?? 'Delivered') : ($value['state'] ?? '');
    $status = $state($card);
    if ($state($old) === $status) return;
    if (!$old && $status && empty($card['key'])) return; // Opening an existing post is not a new publication.
    $action = ['Waiting'=>'Submitted','Queued'=>'Queued','publish'=>'Published','future'=>'Scheduled','trash'=>'Trashed',
        'draft'=>'Draft','pending'=>'Pending review'][$status] ?? $status;
    delivery_event($record, $account, $action, $job, get_current_user_id());
}

function observe_delivery($meta, int $record, string $key, $value): void {
    if (!is_array($value) || !preg_match('/^_grit_(job|revision)_([a-zA-Z0-9_-]+)$/D', $key, $match) ||
        get_post_type($record) !== 'grit_submission' || empty($value['state'])) return;
    if ($match[1] === 'job') index_delivery($record, $match[2], $value);
    elseif ($value['state'] === 'Delivered' && isset($value['post'])) {
        delivery_event($record, $match[2], 'Edited', $value, (int) ($value['actor'] ?? get_current_user_id()));
    }
}
add_action('updated_post_meta', __NAMESPACE__ . '\observe_delivery', 20, 4);
add_action('added_post_meta', __NAMESPACE__ . '\observe_delivery', 20, 4);

function delivery_cards(): \Generator {
    global $wpdb;
    $after = 0;
    do {
        $rows = $wpdb->get_results($wpdb->prepare("SELECT m.meta_id,m.post_id,m.meta_key,m.meta_value FROM {$wpdb->postmeta} m
            INNER JOIN {$wpdb->posts} p ON p.ID=m.post_id WHERE p.post_type='grit_submission' AND p.post_status='private'
            AND m.meta_key LIKE %s AND m.meta_id>%d ORDER BY m.meta_id LIMIT 250", $wpdb->esc_like('_grit_card_').'%', $after));
        foreach ($rows as $row) {
            $after = (int) $row->meta_id;
            $job = maybe_unserialize($row->meta_value);
            if (is_array($job)) yield [(int) $row->post_id, substr($row->meta_key, 11), $job];
        }
    } while (count($rows) === 250);
}

function recent_delivery_fields(array $records): array {
    global $wpdb;
    if (!$records) return [];
    $ids = implode(',', array_map('intval', wp_list_pluck($records, 'ID')));
    $values = [];
    $rows = $wpdb->get_results($wpdb->prepare("SELECT post_id,meta_key,meta_value FROM {$wpdb->postmeta}
        WHERE post_id IN ($ids) AND (meta_key='_grit_deliveries' OR meta_key LIKE %s OR meta_key LIKE %s)",
        $wpdb->esc_like('_grit_card_').'%', $wpdb->esc_like('_grit_publication_hidden_').'%'));
    foreach ($rows as $row) $values[$row->post_id][$row->meta_key] = maybe_unserialize($row->meta_value);
    return $values;
}

function temp_prefix(string $kind): string {
    return 'grit-' . substr(hash('sha256', ABSPATH . get_current_blog_id()), 0, 12) . '-' . $kind . '-';
}

function housekeeping(): void {
    global $wpdb;
    update_option('grit_heartbeat', time(), false);
    $prefix = temp_prefix('');
    foreach (new \DirectoryIterator(get_temp_dir()) as $file) {
        if (!str_starts_with($file->getFilename(), rtrim($prefix, '-') . '-') || $file->isLink() || !$file->isFile()) continue;
        if (preg_match('/-(docx|google|image)-[a-zA-Z0-9]{6}(-resized\.(jpeg|jpg|webp|png|gif))?$/D', $file->getFilename()) &&
            $file->getMTime() < time() - DAY_IN_SECONDS) wp_delete_file($file->getPathname());
    }
    $cursor = (int) get_option('grit_compact_cursor', 0);
    $items = $wpdb->get_results($wpdb->prepare("SELECT m.meta_id,m.post_id,m.meta_key FROM {$wpdb->postmeta} m
        JOIN {$wpdb->posts} p ON p.ID=m.post_id WHERE p.post_type='grit_submission' AND p.post_status='private'
        AND m.meta_id>%d AND (m.meta_key LIKE %s OR m.meta_key LIKE %s)
        ORDER BY m.meta_id LIMIT 100", $cursor, $wpdb->esc_like('_grit_job_').'%', $wpdb->esc_like('_grit_revision_').'%'));
    foreach ($items as $item) {
        $id = (int) $item->post_id;
        $key = $item->meta_key;
        if (str_starts_with($key, '_grit_job_')) {
            $account = substr($key, 10);
            if (!single_value($id, '_grit_card_' . $account)) {
                $job = single_value($id, $key);
                if (is_array($job)) index_delivery($id, $account, $job, false);
            }
        } else {
            $revision = single_value($id, $key);
            if (($revision['state'] ?? '') === 'Delivered' && isset($revision['post'])) {
                $small = $revision;
                unset($small['image'], $small['post'], $small['inline_refs']);
                update_post_meta($id, $key, wp_slash($small), $revision);
            }
        }
        wp_cache_delete($id, 'post_meta');
    }
    update_option('grit_compact_cursor', count($items) === 100 ? end($items)->meta_id : 0, false);
    if (count($items) < 100) update_option('grit_index_ready', true, false);
    elseif (!get_option('grit_index_ready') && !wp_next_scheduled('grit_backfill')) wp_schedule_single_event(time()+15, 'grit_backfill');
}
add_action('grit_backfill', __NAMESPACE__ . '\housekeeping');
add_action('grit_housekeeping', __NAMESPACE__ . '\housekeeping');
add_action('admin_init', static function () {
    if (current_user_can(CAPABILITY) && !wp_next_scheduled('grit_housekeeping')) {
        wp_schedule_event(time(), 'hourly', 'grit_housekeeping');
    }
});

function ops_url(string $tab): string {
    return admin_url('admin.php?page=' . PAGE . '&tab=' . $tab);
}

// Overview never probes an outlet. Reuse the compact delivery pass and
// the existing sync, account and Connector caches.
function publishing_health(array $deliveries,array $sites): void {
    global $wpdb;
    $accounts=library_accounts();
    $progress=get_option('grit_library_progress',[])['sites'] ?? [];
    $enabled=get_option('grit_library_enabled');
    $indexed=[];
    if ($accounts && get_option('grit_library_schema')) {
        $indexed=get_transient('grit_schedule_health');
        if (!is_array($indexed)) {
            $indexed=$wpdb->get_results($wpdb->prepare("SELECT outlet,COUNT(*) AS scheduled,
            SUM(stamp>0 AND stamp<%d) AS late FROM ".library_table()."
            WHERE status='future' GROUP BY outlet",time()-900),OBJECT_K);
            if (!$wpdb->last_error) set_transient('grit_schedule_health',$indexed,5*MINUTE_IN_SECONDS);
        }
    }
    $keys=['grit_latest_connector_version'];
    foreach ($accounts as $group=>$id) $keys[]='grit_connector_version_'.$group;
    foreach ($sites as $id=>$site) $keys[]='grit_health_'.$id;
    if (!wp_using_ext_object_cache()) {
        $names=[];
        foreach ($keys as $key) {
            $names[]='_transient_'.$key;
            $names[]='_transient_timeout_'.$key;
        }
        wp_prime_option_caches($names);
    }
    $latest=connector_version(get_transient('grit_latest_connector_version'));
    if (!$latest || version_compare($latest,'0.8.89','<')) $latest='0.8.89';
    $checks=[];
    foreach ($sites as $id=>$site) {
        $checks[site_group($site['url'])][$id]=get_transient('grit_health_'.$id) ?: 'Unchecked';
    }
    echo '<section class="grit-panel"><h2>Publishing health</h2>
        <p>Account checks are manual. Schedules use the last sync, cached for five minutes. Confirm posts still listed as scheduled 15 minutes past their date. Long waits can include paused batches.</p>
        <div class="grit-publication-actions"><button class="button" type="button" data-check-sites>Check all accounts</button>
        <a class="button" href="'.esc_url(ops_url('settings')).'">Manage connectors</a>
        <a class="button" href="'.esc_url(ops_url('publications')).'">Review deliveries</a></div>';
    foreach (['verify'=>'Link verification','repair'=>'Link changes'] as $type=>$label) {
        $run=get_option('grit_'.$type.'_run',[]);
        if (empty($run['running'])) continue;
        $stalled=!wp_next_scheduled('grit_'.$type.'_tick') || ($run['next'] ?? time())<time()-900;
        echo '<p>'.esc_html($label.' · '.$run['done'].' / '.$run['total'].($stalled?' · Check WP-Cron':' · Running')).'</p>';
    }
    echo '<div class="grit-health-grid grit-outlet-table"><table><thead><tr>
        <th>Outlet / account</th><th>Connector</th><th>Last library sync · ET</th><th>Scheduled</th><th>Past due</th><th>Queued</th><th>Waiting 30m+</th><th>Issues</th>
        </tr></thead><tbody>';
    uasort($accounts,static fn($a,$b)=>strnatcasecmp($sites[$a]['label'],$sites[$b]['label']));
    foreach ($accounts as $group=>$account) {
        $p=$progress[$group] ?? [];
        $checked=$p['checked'] ?? 0;
        $version=connector_version_cache($group);
        $outdated=$version && version_compare($version,$latest,'<');
        $sync=!$enabled?'Paused':(!empty($p['error'])?$p['error']:
            (empty($p['complete'])?'Indexing':(($p['due'] ?? time())<time()-1800?'Sync overdue':'Synced')));
        $row=$deliveries[$group] ?? [];
        $late=(int)($indexed[$group]->late ?? 0);
        $alert=$outdated || $late || !empty($row['slow']) || !empty($row['issues']) || !empty($p['error']) || $sync==='Sync overdue';
        foreach ($checks[$group] as $text)
            if ($text!=='Unchecked' && !str_starts_with($text,'Connected')) $alert=true;
        echo '<tr class="'.($alert?'grit-attention':'').'"><th scope="row">'.esc_html($sites[$account]['label']);
        foreach ($checks[$group] as $id=>$text) {
            printf('<small>%s · <span role="status" data-health="%s">%s</span></small>',
                esc_html($sites[$id]['user']),esc_attr($id),esc_html($text));
        }
        echo '</th><td>'.esc_html($version ?: 'Unknown').($outdated?'<small>Update available</small>':'').'</td>';
        echo '<td><a href="'.esc_url(library_url()).'">'.esc_html($checked?wp_date('M j, g:i a',$checked,eastern_zone()):'No sync yet').'</a><small>'.esc_html($sync).'</small></td>';
        $known=$checked || isset($indexed[$group]);
        echo '<td>'.($known?(int)($indexed[$group]->scheduled ?? 0):'—').'</td><td>';
        if ($late) echo '<a href="'.esc_url(library_url(['outlet'=>$group,'audit'=>'overdue'])).'">'.$late.'</a>';
        else echo $known?'0':'—';
        printf('</td><td>%d</td><td>%d</td><td>%d</td></tr>',$row['queue'] ?? 0,$row['slow'] ?? 0,$row['issues'] ?? 0);
    }
    echo '</tbody></table></div></section>';
}

function overview_screen(): void {
    global $wpdb;
    $zone = new \DateTimeZone('America/New_York');
    $today = wp_date('Y-m-d', null, $zone);
    $counts = ['Published today'=>0, 'Scheduled'=>0, 'In queue'=>0, 'Need attention'=>0];
    $upcoming = $issues = $live = $deliveries = [];
    $sites=sites();
    $accountGroups=array_map(static fn($site)=>site_group($site['url']),$sites);
    foreach (delivery_cards() as [$record, $account, $job]) {
        $state = $job['state'] ?? '';
        $remote = $job['remote_status'] ?? '';
        $title = ($job['post']['title'] ?? '') . ' · ' . ($job['label'] ?? '');
        $group=$accountGroups[$account] ?? '';
        $queued=in_array($state,['Queued','Waiting'],true);
        $slow=$queued && ($job['queue_since'] ?? time())<time()-1800;
        $late=$remote==='future' && !empty($job['scheduled_at']) && $job['scheduled_at']<time()-900;
        if ($queued) {
            ++$counts['In queue'];
            $deliveries[$group]['queue']=1+($deliveries[$group]['queue'] ?? 0);
            if ($slow) $deliveries[$group]['slow']=1+($deliveries[$group]['slow'] ?? 0);
        }
        if ($slow || $late || failed_delivery($job) || !empty($job['status_error']) || !empty($job['publication_error'])) {
            $deliveries[$group]['issues']=1+($deliveries[$group]['issues'] ?? 0);
            $title.= $slow?' · Waiting over 30 minutes':($late?' · Past due, confirm status':' · Check delivery');
            ++$counts['Need attention'];
            $issues[] = [$title, revision_url($record, $account)];
        } elseif ($remote === 'future') {
            ++$counts['Scheduled'];
            $upcoming[] = [$job['scheduled_at'], $title, revision_url($record, $account)];
        } elseif ($remote === 'publish' && !empty($job['published_at']) && wp_date('Y-m-d', $job['published_at'], $zone) === $today) {
            ++$counts['Published today'];
            $live[] = [$job['published_at'], $title, $job['link'] ?? ''];
        }
    }
    sort($upcoming);
    rsort($live);
    echo '<p>Dashboard deliveries · Eastern time · Last confirmed statuses</p>';
    if (!get_option('grit_index_ready')) echo '<p>Indexing earlier deliveries in the background. Counts may be incomplete.</p>';
    echo '<div class="grit-metrics">';
    foreach ($counts as $label => $count) printf('<div><strong>%d</strong>%s</div>', $count, esc_html($label));
    echo '</div>';
    publishing_health($deliveries,$sites);
    echo '<div class="grit-ops-grid">';
    foreach (['Today on the web'=>$live,'Coming up'=>$upcoming] as $heading=>$list) {
        echo '<section class="grit-panel"><h2>' . esc_html($heading) . '</h2>';
        if (!$list) echo '<p>No placements here yet.</p>';
        foreach (array_slice($list, 0, 6) as [$at,$title,$url]) printf('<p><small>%s</small><br><a target="_blank" rel="noopener" href="%s">%s</a></p>',
            esc_html($at ? wp_date('M j · g:i a', $at, $zone) : 'Check time'), esc_url($url), esc_html($title));
        echo '</section>';
    }
    echo '</div>';
    if ($issues) {
        echo '<details class="grit-panel"><summary>Review deliveries needing attention</summary>';
        foreach ($issues as [$title,$url]) printf('<p><a href="%s">%s</a></p>', esc_url($url), esc_html($title));
        echo '</details>';
    }
    $beat = (int) get_option('grit_heartbeat');
    $last = (int) get_option('grit_log_last_read');
    $health = [
        'WP-Cron' => !$beat ? 'Awaiting first maintenance run' : ((time()-$beat > 7200 ? 'Overdue · ' : 'Last run · ') . human_time_diff($beat) . ' ago'),
        'Spreadsheet' => !log_submissions() ? 'Paused' : (!get_option('grit_log_sheet') ? 'CSV only' :
            (!$last ? 'Waiting for sync' : (time()-$last > 1200 ? 'Check sync · ' : 'Last request · ') . human_time_diff($last) . ' ago')),
        'Last confirmed write' => get_option('grit_log_ack_at') ? wp_date('M j g:i a T',get_option('grit_log_ack_at')) : 'No confirmation yet',
        'Email notices' => count(pending_sheet_emails()) . ' outstanding',
    ];
    echo '<section class="grit-panel"><h2>System health</h2>';
    foreach ($health as $name=>$text) printf('<p><strong>%s</strong> · %s</p>', esc_html($name), esc_html($text));
    echo '</section><section class="grit-panel"><h2>Publishing activity</h2>';
    $page = max(1, absint($_GET['activity'] ?? 1));
    $events = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key='_grit_event' ORDER BY meta_id DESC LIMIT 21 OFFSET %d", 20*($page-1)));
    foreach (array_slice($events,0,20) as $value) {
        $event = maybe_unserialize($value);
        $actor = $event['actor'] ? (get_userdata($event['actor'])->display_name ?? 'Former administrator') : 'WP-Cron';
        printf('<p><small>%s · %s</small><br><strong>%s</strong> · %s · %s</p>', esc_html(wp_date('M j, Y g:i a',$event['at'],$zone)),
            esc_html($actor), esc_html($event['action']), esc_html($event['title']), esc_html($event['outlet']));
    }
    if (!$events) echo '<p>Activity appears as submissions change status.</p>';
    foreach (['Newer'=>-1,'Older'=>1] as $label=>$delta) {
        if (($delta < 0 && $page > 1) || ($delta > 0 && count($events)>20)) printf('<a class="button" href="%s">%s</a> ',
            esc_url(add_query_arg('activity',$page+$delta,ops_url('overview'))), esc_html($label));
    }
    echo '</section>';
}

function ops_auth(): void {
    if (!current_user_can(CAPABILITY)) wp_send_json_error('Administrator access required.',403);
    check_ajax_referer('grit_ops','nonce');
}

add_action('wp_ajax_grit_health', static function () {
    ops_auth();
    $id = sanitize_key(input('account'));
    $site = sites()[$id] ?? null;
    if (!$site) wp_send_json_error('Account removed.');
    $result = request($site, 'connection', timeout: 8);
    if (is_wp_error($result)) {
        $code = $result->get_error_data()['status'] ?? 0;
        $text = in_array($code, [401,403], true) ? 'Access denied · check the Application Password and role' : $result->get_error_message();
    } else {
        $text = !empty($result['publish']) && !empty($result['upload']) ? 'Connected' : 'Check publishing and upload permissions';
        $version = connector_version($result['connector_version'] ?? '');
        if ($version) {
            connector_version_cache(site_group($site['url']), $version);
            $text .= ' · v' . $version;
        }
    }
    $successKey='grit_contact_'.$id;
    if (!is_wp_error($result)) set_transient($successKey,time(),MONTH_IN_SECONDS);
    elseif ($success=get_transient($successKey)) $text.=' · Last successful check '.wp_date('M j g:i a T',$success,eastern_zone());
    $text .= ' · Checked ' . wp_date('M j g:i a T',time(),eastern_zone());
    set_transient('grit_health_' . $id, $text, DAY_IN_SECONDS);
    wp_send_json_success($text);
});

function inspect_live_html(string $html, string $title): string {
    $dom = new \DOMDocument();
    if (!$html || !@$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET)) return 'Could not read page HTML.';
    $xpath = new \DOMXPath($dom);
    $match = false;
    foreach ($xpath->query('//h1 | //meta[@property="og:title"]/@content') as $heading) {
        if (title_text_key($heading->textContent) === title_text_key($title)) $match = true;
    }
    $image = $xpath->query('//img[contains(@class,"wp-post-image") and (@src or @data-src)] | //meta[@property="og:image" and string-length(@content)>0]')->length;
    return 'Page loaded · ' . ($match ? 'headline matched' : 'check headline') . ' · ' . ($image ? 'image markup found' : 'check featured image');
}

add_action('wp_ajax_grit_verify_live', static function () {
    ops_auth();
    $account = sanitize_key(input('account'));
    $site = sites()[$account] ?? null;
    $job = delivery_job_for(absint(input('record')), $account);
    if (!$job || !$site || !is_live_publication($job) || !\GritDailyArticleUrls\matches_site($job['link'], $site['url'])) {
        wp_send_json_error('The live URL must belong to the connected outlet.');
    }
    $response = wp_safe_remote_get($job['link'], ['redirection'=>0,'timeout'=>10,'limit_response_size'=>2 * MB_IN_BYTES]);
    if (is_wp_error($response)) wp_send_json_error('Could not reach the live page.');
    $status = wp_remote_retrieve_response_code($response);
    if ($status !== 200) wp_send_json_error('Page returned HTTP ' . $status . '. Check the permalink.');
    wp_send_json_success(inspect_live_html(wp_remote_retrieve_body($response), $job['log_title'] ?? $job['post']['title']));
});
