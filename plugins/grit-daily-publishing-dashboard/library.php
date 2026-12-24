<?php
namespace GritDailyDashboard;
defined('ABSPATH') || exit;

function library_counts(array $groups): array {
    global $wpdb;
    if (!$groups) return [];
    $in = implode(',',array_fill(0,count($groups),'%s'));
    $rows = $wpdb->get_results($wpdb->prepare('SELECT outlet,COUNT(*) AS n FROM '.library_table().
        " WHERE outlet IN ($in) GROUP BY outlet",array_values($groups)));
    return array_map('intval',array_column($rows,'n','outlet')) + array_fill_keys($groups,0);
}

function library_table(): string {
    global $wpdb;
    return $wpdb->prefix . 'grit_library';
}

function library_install(): bool {
    global $wpdb;
    $table=library_table();
    $schema=get_option('grit_library_schema');
    if ($schema==='2') return true;
    if ($schema==='1') {
        if (!$wpdb->get_var("SHOW COLUMNS FROM $table LIKE 'modified'") &&
            false===$wpdb->query("ALTER TABLE $table ADD modified bigint NOT NULL DEFAULT 0")) return false;
        update_option('grit_library_schema','2',false);
        return true;
    }
    $sql = "CREATE TABLE IF NOT EXISTS $table (
        outlet char(64) NOT NULL, pid bigint unsigned NOT NULL, title text NOT NULL,
        url text NOT NULL, author text NOT NULL, cats text NOT NULL, tags text NOT NULL,
        sample text NOT NULL, status varchar(15) NOT NULL, stamp bigint NOT NULL,
        modified bigint NOT NULL DEFAULT 0, blocked tinyint DEFAULT 0, PRIMARY KEY (outlet,pid), KEY recent (stamp),
        FULLTEXT KEY topics (title,cats,tags), FULLTEXT KEY story (sample)
    ) ENGINE=InnoDB " . $wpdb->get_charset_collate();
    if ($wpdb->query($sql) === false) return false;
    update_option('grit_library_schema','2',false);
    return true;
}

function library_accounts(): array {
    $out = [];
    foreach (sites() as $id=>$site) $out[site_group($site['url'])] ??= $id;
    return $out;
}

function library_store(string $group, int $before, array $page, bool $delta=false): bool {
    global $wpdb;
    $table = library_table();
    $next = $page['next'] ?? null;
    if (!is_int($next) || $next < 0 || ($before && $next >= $before) || !is_array($page['rows'] ?? null)) return false;
    if ($delta !== ($page['delta'] ?? false)) return false;
    if ($page['rows'] && !library_install()) return false;
    $ids = [0];
    $values = [];
    foreach ($page['rows'] as $r) {
        $pid = absint($r['id'] ?? 0);
        if (!$pid || $pid < $next || ($before && $pid >= $before)) return false;
        if (!in_array($r['status'],['publish','draft','pending','future'],true)) continue;
        $ids[] = $pid;
        $fields = array_map('sanitize_text_field',[$r['title'],$r['author'],$r['cats'],$r['tags'],$r['sample']]);
        $args = array_merge([$group,$pid,esc_url_raw($r['url'],['http','https']),$r['status'],strtotime($r['stamp'].' UTC') ?: 0],$fields);
        $args[]=max(0,strtotime(($r['modified'] ?? '0000-00-00 00:00:00').' UTC') ?: 0);
        $values[] = $wpdb->prepare('(%s,%d,%s,%s,%d,%s,%s,%s,%s,%s,%d)', $args);
    }
    require_once __DIR__.'/link-index.php';
    if (!link_store($group,$before,$page,$delta,$ids)) return false;
    if ($values && false === $wpdb->query("INSERT INTO $table (outlet,pid,url,status,stamp,title,author,cats,tags,sample,modified)
        VALUES ".implode(',',$values)." ON DUPLICATE KEY UPDATE url=VALUES(url),status=VALUES(status),
        modified=IF(VALUES(modified)>0,VALUES(modified),modified),stamp=VALUES(stamp),title=VALUES(title),author=VALUES(author),cats=VALUES(cats),tags=VALUES(tags),sample=VALUES(sample)")) return false;
    if ($delta) {
        $removed = array_diff(array_map('absint',(array)($page['removed'] ?? [])),$ids);
        return !$removed || false !== $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE outlet=%s AND pid IN (".implode(',',$removed).')',$group));
    }
    // Only reconcile the ID range actually covered by this successful request.
    return false !== $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE outlet=%s AND pid >= %d AND pid < %d AND pid NOT IN (".implode(',',$ids).')',
        $group,$next,$before ?: PHP_INT_MAX));
}

// The delivery response already contains the URL. Never call the outlet again here.
function library_published(array $site,array $job,array $result): void {
    global $wpdb;
    if (!get_option('grit_library_enabled') || empty($job['link']) || empty($job['remote_id']) ||
        ($job['remote_status'] ?? '') !== 'publish') return;
    $table = library_table();
    $wpdb->query($wpdb->prepare("INSERT INTO $table (outlet,pid,url,status,stamp,title,author,cats,tags,sample)
        VALUES (%s,%d,%s,'publish',%d,%s,%s,'','',%s) ON DUPLICATE KEY UPDATE url=VALUES(url),status='publish',
        stamp=VALUES(stamp),title=VALUES(title),author=VALUES(author),sample=VALUES(sample)",
        site_group($site['url']),$job['remote_id'],$job['link'],$job['published_at'] ?? time(),
        sanitize_text_field($result['title'] ?? $job['post']['title']),sanitize_text_field($result['author_name'] ?? ''),
        wp_html_excerpt(wp_strip_all_tags($job['post']['content'] ?? '',true),6000)));
}

function library_local(string $group): bool {
    return in_array($group,[site_group(home_url()),site_group(site_url())],true);
}

function library_fetch(array $site, bool $local, int $before, int $since, int $after=0,string $generation='',string $journal='') {
    if (!$local) {
        return request($site,$since?'library/changes':'library',query:compact('before','since','after','generation','journal'),timeout:12);
    }
    $user = get_user_by('login',$site['user']) ?: get_user_by('email',$site['user']);
    if (!$user || !user_can($user,'manage_options')) {
        return new \WP_Error('local_admin','Check the local administrator account.');
    }
    $file = __DIR__.'/library-reader.php';
    if (!function_exists('GritDailyLibrary\\read_page')) require_once is_readable($file) ? $file : dirname(__DIR__).'/shared/library-reader.php';
    return \GritDailyLibrary\read_page($before,$since,$user,$after,$generation,$journal);
}

function library_plan(array $groups,array $state,int $now): ?array {
    $start = $state['step'] ?? 0;
    $winner = null;
    $priority = 0;
    for ($n=0; $n<count($groups); $n++) {
        $i = ($start+$n)%count($groups);
        $group = $groups[$i];
        $p = $state['sites'][$group] ?? [];
        if (($p['retry'] ?? 0)>$now) continue;
        $done = !empty($p['complete']);
        $archiveDue = ($p['complete'] ?? 0)+30*DAY_IN_SECONDS <= $now;
        $delta = $done && (!empty($p['manual']) || !empty($p['changes_before']) || ($p['due'] ?? 0)<=$now);
        if ($done && !$delta && !$archiveDue && empty($p['cursor'])) continue;
        $rank = !empty($p['manual']) ? 3 : ($delta && empty($p['changes_before']) ? 2 : 1);
        if ($rank > $priority) {
            $winner = [$group,$i,$delta];
            $priority = $rank;
        }
    }
    return $winner;
}

// Measure elapsed wall time between this outlet's pages, including other outlets' turns.
function library_pace(array $progress, int $now, int $articles): array {
    $elapsed = $now - ($progress['checked'] ?? 0);
    if ($elapsed <= 0 || $elapsed > HOUR_IN_SECONDS || !empty($progress['error'])) return [];
    $samples = $progress['pace'] ?? [];
    $samples[] = [$elapsed,$articles];
    return array_slice($samples,-6);
}

// Never take a delivery lock. A new publication can start even during a slow HTTP request.
function publishing_busy(): bool {
    global $wpdb;
    foreach (_get_cron_array() as $when=>$hooks) {
        if ($when > time()+30) break;
        if (isset($hooks['grit_dispatch']) || isset($hooks['grit_dispatch_revision']) ||
            isset($hooks['grit_paced_delivery']) || isset($hooks['publish_future_post'])) return true;
    }
    $checks = [];
    foreach (library_accounts() as $group=>$id) {
        $checks[] = $wpdb->prepare('IS_USED_LOCK(%s) IS NOT NULL',delivery_lock_name($group));
    }
    return $checks && '0' !== (string)$wpdb->get_var('SELECT '.implode(' OR ',$checks));
}

function maintenance_step(string $hook, callable $work): bool {
    global $wpdb;
    $lock='grit-maint-'.md5(DB_NAME.':'.library_table());
    $held=false;
    try {
        if ((int)get_option('grit_maintenance_after',0)<=time()) {
            $held=(bool)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock));
            if ($held && !publishing_busy()) {
                $start=microtime(true);
                try {
                    $work();
                } finally {
                    if (microtime(true)-$start>=8) update_option('grit_maintenance_after',time()+600,false);
                }
                return true;
            }
        }
        if (!wp_next_scheduled($hook)) wp_schedule_single_event(time()+60,$hook);
        return false;
    } finally {
        if ($held) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}

function library_tick(string $manual=''): bool {
    global $wpdb;
    if (!get_option('grit_library_enabled')) return false;
    if (!wp_next_scheduled('grit_library_tick')) wp_schedule_single_event(time()+60,'grit_library_tick');
    $accounts = library_accounts();
    $lock = 'grit-lib-' . md5(library_table());
    if (!$accounts || !$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))) return false;
    try {
        $state = get_option('grit_library_progress',[]);
        $now = time();
        if ($manual) {
            foreach ($accounts as $group=>$account) {
                if ($manual !== 'all' && $manual !== $group) continue;
                $state['sites'][$group]['manual'] = true;
                $state['sites'][$group]['retry'] = 0;
            }
            update_option('grit_library_progress',$state,false);
        }
        if (($state['last'] ?? 0)>$now-5) return true;
        $plan = library_plan(array_keys($accounts),$state,$now);
        if (!$plan) return true;
        maintenance_step('grit_library_tick',static function () use ($plan,$state,$accounts,$now) {
            library_sync_page($plan,$state,$accounts,$now);
        });
        return true;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}

function library_sync_page(array $plan,array $state,array $accounts,int $now): void {
    global $wpdb;
    [$group,$i,$delta] = $plan;
    $p = $state['sites'][$group] ?? [];
    $local = library_local($group);
    $interval = $local ? 15*MINUTE_IN_SECONDS : 2*HOUR_IN_SECONDS;
    // Older versions have no change watermark. Overlap the last pass on upgrade.
    $p['since'] ??= max(1,($p['complete'] ?? $now) - (isset($p['checked']) ? WEEK_IN_SECONDS : 60));
    $before = $delta ? ($p['changes_before'] ?? 0) : ($p['cursor'] ?? 0);
    if ($delta) {
        $p['started'] ??= $now;
        $p['high'] ??= (int)$wpdb->get_var($wpdb->prepare('SELECT MAX(pid) FROM '.library_table().' WHERE outlet=%s',$group));
    }
    $started = microtime(true);
    // Manual checks and a periodic safety sweep always inspect the database.
    $reuse = $delta && !$before && empty($p['manual']) && ($p['scanned'] ?? 0)>$now-6*HOUR_IN_SECONDS;
    // Finish any legacy pagination before switching protocols. Start tracking during
    // the first archive page so writes during a long initial pass can be replayed.
    $journal = !$before && ($delta || empty($p['complete'])) ? ($p['checkpoint'] ?? 'start') : '';
    $page = library_fetch(sites()[$accounts[$group]],$local,$before,$delta?$p['since']:0,$p['high'] ?? 0,
        $reuse ? ($p['generation'] ?? '') : '',$journal);
    $slow = microtime(true)-$started >= 8;
    unset($p['manual']);
    require_once __DIR__.'/library-notices.php';
    if (is_array($page) && get_option('grit_library_schema')) notice_index_ready();
    if (is_array($page) && library_store($group,$before,$page,$delta)) {
        sync_notices($group,$page,$before,$delta);
        if ($journal) {
            if (!empty($page['checkpoint'])) $p['checkpoint']=sanitize_key($page['checkpoint']);
            else unset($p['checkpoint']);
        }
        if (isset($page['total']) && is_int($page['total'])) $p['total']=$page['total'];
        $checked = time();
        if (empty($p['complete']) && $page['next']) {
            $p['pace'] = library_pace($p,$checked,count($page['rows']));
        } else {
            unset($p['pace']);
        }
        if ($page['rows'] || !empty($page['removed']) || !$delta) $p['count_changed'] = $checked;
        $p['checked'] = $checked;
        $p['error'] = '';
        $p['failures'] = 0;
        $p['retry'] = $slow ? time()+600 : 0;
        if ($delta && !empty($page['tracked'])) {
            // Save each acknowledged page. A failed request can replay the same changes.
            $p['due'] = !empty($page['more']) ? 0 : time()+$interval;
            if (empty($page['more'])) {
                $p['since']=$p['started']-60;
                unset($p['started']);
            }
            unset($p['generation'],$p['scanned']);
        } elseif ($delta && !empty($page['unchanged'])) {
            // Preserve the last real scan watermark for delayed writes.
            unset($p['started']);
            $p['due'] = time()+$interval;
        } elseif ($delta) {
            $p['generation'] = sanitize_key($page['generation'] ?? '');
            $p['scanned'] = $checked;
            // Freeze the upper ID at the first page so concurrent inserts remain visible next time.
            $p['through'] ??= (int)($page['high'] ?? $p['high']);
            $p['changes_before'] = $page['next'];
            if (!$page['next']) {
                $p['since'] = $p['started']-60;
                $p['high'] = $p['through'];
                unset($p['started'],$p['through']);
                $p['due'] = time()+$interval;
            }
        } else {
            $p['cursor'] = $page['next'];
            if (!$page['next']) {
                // Catch changes made during the initial scan on the next turn.
                $p['complete'] = time();
                unset($p['weekly']);
            }
        }
    } else {
        $p['failures'] = min(5,1+($p['failures'] ?? 0));
        $p['retry'] = time()+min(7200,600*(2**($p['failures']-1)));
        $p['error'] = is_wp_error($page) ? $page->get_error_message() : 'Could not index this page.';
    }
    $state['sites'][$group]=$p;
    $state['step']=$i+1;
    $state['last']=time();
    update_option('grit_library_progress',$state,false);
}
add_action('grit_library_tick',__NAMESPACE__ . '\library_tick');

function library_key(string $key): ?array {
    global $wpdb;
    [$group,$pid] = array_pad(explode(':',$key,2),2,0);
    if (!$group || !isset(library_accounts()[$group]) || !get_option('grit_library_schema')) return null;
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.library_table().' WHERE outlet=%s AND pid=%d',$group,$pid),ARRAY_A);
}

add_action('admin_post_grit_library',static function () {
    global $wpdb;
    authorize('grit_library');
    if (!library_install()) finish('library','The database needs InnoDB full-text indexes.');
    $op = input('op');
    if ($op === 'start') {
        update_option('grit_library_enabled',1,false);
        library_tick();
    } elseif ($op === 'pause') {
        delete_option('grit_library_enabled');
        wp_clear_scheduled_hook('grit_library_tick');
    } elseif ($op === 'block' && ($row = library_key(input('key')))) {
        $wpdb->update(library_table(),['blocked'=>1-$row['blocked']],['outlet'=>$row['outlet'],'pid'=>$row['pid']]);
    }
    wp_safe_redirect(library_url());
    exit;
});

function library_button(string $op,string $label,string $key=''): void {
    echo '<form style="display:inline" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    wp_nonce_field('grit_library');
    echo '<input type="hidden" name="action" value="grit_library"><input type="hidden" name="key" value="'.esc_attr($key).'">
        <button class="button" name="op" value="'.esc_attr($op).'">'.esc_html($label).'</button></form>';
}

function library_url(array $args=[]): string {
    return add_query_arg(['page'=>PAGE,'tab'=>'library']+$args,admin_url('admin.php'));
}

function library_terms(string $text): string {
    preg_match_all('/[\pL\pN]{4,}/u',strtolower($text),$m);
    $words = array_count_values(array_diff($m[0],explode(' ','this that with from have will about their more into than what they been which your when were these also there over after would could should some through other')));
    arsort($words);
    return implode(' ',array_slice(array_keys($words),0,24));
}

function library_edit_url(string $account,int $id,string $target=''): string {
    return wp_nonce_url(add_query_arg(['action'=>'grit_open_pending','destination'=>$account,'post_id'=>$id,
        'list_status'=>'library','target'=>$target],admin_url('admin-post.php')),'grit_open_pending_'.$account.'_'.$id);
}

function freshness_cutoff(int $months): int {
    $now=new \DateTimeImmutable('now',eastern_zone());
    $month=$now->modify('first day of this month')->modify("-$months months");
    return $month->setDate((int)$month->format('Y'),(int)$month->format('m'),min((int)$now->format('d'),(int)$month->format('t')))->getTimestamp();
}

function freshness_summary(array $groups): void {
    global $wpdb;
    if (get_option('grit_library_schema')!=='2') return;
    $key='grit_freshness_'.md5(implode(',',array_keys($groups)));
    $counts=get_transient($key);
    $months=[6,12,24,36];
    if (!$counts) {
        $columns=['SUM(modified=0) AS unknown_dates'];
        foreach ($months as $age) $columns[]='SUM(modified>0 AND modified<='.freshness_cutoff($age).') AS age'.$age;
        $active="'".implode("','",array_keys($groups))."'";
        $counts=$wpdb->get_row('SELECT '.implode(',',$columns).' FROM '.library_table()." WHERE status='publish' AND outlet IN ($active)",ARRAY_A);
        if (!$counts) return;
        set_transient($key,$counts,5*MINUTE_IN_SECONDS);
    }
    echo '<p>All outlets · Published articles · Cumulative totals, cached for five minutes</p><div class="grit-fresh-counts">';
    foreach ($months as $age) printf('<button type="button" data-age="%d"><strong>%s</strong>%d+ months</button>',
        $age,esc_html(number_format_i18n((int)$counts['age'.$age])),$age);
    printf('<button type="button" data-age="unknown"><strong>%s</strong>Date unavailable</button></div>',
        esc_html(number_format_i18n((int)$counts['unknown_dates'])));
}

function library_screen(string $tab='library'): void {
    global $wpdb;
    $sites = sites();
    $groups = library_accounts();
    $heading=['seo'=>'SEO · Link health','freshness'=>'Content freshness'][$tab] ?? 'Article library';
    echo '<section class="grit-panel"><h2>'.esc_html($heading).'</h2>';
    $on=get_option('grit_library_enabled');
    if ($tab==='library') {
        echo '<p>Initial indexing continues with WP-Cron. After each outlet finishes, changes sync every 15 minutes locally and every 2 hours elsewhere, with an archive check every 30 days.</p>';
        library_button($on?'pause':'start',$on?'Pause sync':'Start sync');
        if ($on) echo ' <button type="button" class="button" data-sync-all>Sync all</button>';
    } else {
        echo '<p>Local index · '.($on?'Sync enabled':'Sync paused').' · <a href="'.esc_url(library_url()).'">Manage library sync</a></p>';
    }
    if (!$groups || !get_option('grit_library_schema')) { echo '<p>Connect an outlet and start library sync to populate reports.</p></section>'; return; }
    $options = '';
    foreach ($groups as $group=>$account) {
        $options .= '<option value="'.$group.'">'.esc_html($sites[$account]['label']).'</option>';
    }
    if ($tab==='library') {
        echo '<details id="index-progress" class="grit-index"><summary>Outlet progress · <span data-index-summary></span></summary>
            <p>Totals include published, scheduled, pending and draft posts. Password-protected posts are excluded. Totals are cached for one hour and may lag behind changes.</p>
            <ul data-index-rows></ul></details>';
        $counts = library_counts(array_keys($groups));
        $initial = [];
        foreach ($groups as $group=>$account) {
            $initial[$group] = ['local'=>library_local($group),'label'=>$sites[$account]['label'],'count'=>(int)($counts[$group] ?? 0)];
        }
        $state = get_option('grit_library_progress',[]);
        echo '<div data-index-start="'.esc_attr(wp_json_encode(['outlets'=>$initial,'state'=>$state])).'"></div>';
        if ($on) echo '<small data-sync role="status"></small>';
    }
    $reverse = library_key(sanitize_text_field($_GET['reverse'] ?? ''));
    echo '<div data-library>';
    if ($tab!=='freshness') echo '<details class="grit-destination-options" data-link-history><summary>Link history and undo</summary><div></div></details>';
    if (!$reverse && $tab!=='freshness') echo '<details class="grit-link-health" data-link-health'.($tab==='seo'?' open':'').'>
        <summary>Link health by outlet</summary>
        <div class="grit-publication-actions"><span role="status"></span>
        <button class="button" type="button" data-health-refresh>Refresh counts</button></div>
        <div class="grit-health-grid" data-health-grid></div>
        <p class="description">Counts are published articles. Orphans have no incoming internal links. Opportunities are eligible articles with one. Broken links and redirects use saved checks from Possible broken links. Counts can be incomplete during sync.</p>
        </details>';
    if (!empty($_GET['reverse']) && (!$reverse || $reverse['blocked'] || $reverse['status']!=='publish')) {
        echo '<p>This article is not indexed yet or is excluded from linking.</p>';
    }
    if ($reverse && $reverse['status']==='publish' && !$reverse['blocked']) {
        echo '<h3>Find older articles to link to '.esc_html($reverse['title']).'</h3><p>Select articles and review the exact words to link. The first eligible match in each live article will be linked. <a href="'.esc_url(library_url()).'">All articles</a></p>
        <div data-insertion class="grit-publication-actions"><label><input type="checkbox" data-include-cross> Include other outlets</label>
        <label>Max active bulk links per article <input data-cap type="number" min="1" max="10" value="3" style="width:65px"></label>
        <button type="button" class="button button-primary" data-approve>Queue selected links</button><span role="status"></span></div>
        <input type="hidden" name="reverse" data-url="'.esc_attr($reverse['url']).'" value="'.esc_attr($reverse['outlet'].':'.$reverse['pid']).'">';
    }
    $initialGroup=sanitize_key($_GET['outlet'] ?? '');
    $initialAudit=sanitize_key($_GET['audit'] ?? '');
    if ($tab==='seo') {
        echo '<div class="grit-publication-actions">';
        foreach (['missing'=>'Verify links','broken'=>'Broken links','redirect'=>'Redirects','orphan'=>'Orphans','opportunity'=>'Linking opportunities'] as $filter=>$label)
            printf('<button type="button" class="button" data-seo-filter="%s">%s</button> ',esc_attr($filter),esc_html($label));
        echo '</div>';
    }
    if ($tab==='freshness') freshness_summary($groups);
    if ($tab==='freshness') echo '<p>Published articles by last WordPress modification, oldest first. Dates arrive during regular sync with Connector 0.8.88. Unknown dates are excluded from age ranges. From and To filter publication dates.</p>';
    echo '<form class="grit-publication-actions" data-initial-group="'.esc_attr($initialGroup).'" data-initial-audit="'.esc_attr($initialAudit).'"><input type="search" name="keyword"  placeholder="Search titles and text" aria-label="Keyword">
    <select name="outlet" aria-label="Outlet"><option value="">All outlets</option>'.$options.'</select>
    <select name="state" aria-label="Status"><option value="publish">Published</option><option value="">All statuses</option><option value="future">Scheduled</option><option value="pending">Pending</option><option value="draft">Draft</option></select>';
    if ($tab==='freshness') {
        echo '<label>Last updated <select name="age"><option value="6">6+ months ago</option><option value="12">12+ months ago</option><option value="24">24+ months ago</option><option value="36">36+ months ago</option><option value="unknown">Date unavailable</option></select></label>';
    } elseif (!$reverse) echo '<select name="audit"  aria-label="Link health"><option value="">All articles</option>
        <option value="orphan">Orphans · no incoming internal links</option><option value="missing">Possible broken links</option><option value="broken">Confirmed broken links</option><option value="redirect">Redirects</option><option value="opportunity">Linking opportunities</option><option value="overdue">Past due · check status</option></select>';
    foreach (['author','category','tag','from','to'] as $key) {
        echo '<label>'.ucfirst($key).' <input size="12" type="'.(in_array($key,['from','to'])?'date':'text').'" name="'.$key.'"></label>';
    }
    echo '<button class="button button-primary">Search</button></form>';
    if ($tab!=='freshness') echo '<p class="description">Link health covers published articles scanned with Connector 0.8.85 or later. Results are provisional until the next full pass. Pages and redirects can be missing from the index. Verify sends one HEAD request and caches the result for an hour.</p>';
    echo '<div data-results></div></div></section>';
}

function library_panel(string $group='',int $pid=0): void {
    $target = $group ? library_key(sanitize_text_field($_GET['target'] ?? '')) : null;
    echo '<details class="grit-destination-options" data-links data-group="'.esc_attr($group).'" data-pid="'.$pid.'" '.($target?'open':'').'><summary>Link suggestions</summary>
        <div class="grit-publication-actions"><select data-scope aria-label="Link placement"></select>
        <label><input type="checkbox" data-internal checked> Internal</label><label><input type="checkbox" data-cross> Cross-site</label>
        <label>Limit <input type="number" data-limit value="3" min="1" max="10" style="width:60px"></label>
        <input type="search" placeholder="Search the library" data-keyword><button type="button" class="button" data-find>Find links</button></div>';
    if (!$group) echo '<p class="description">Inserted links apply only to the chosen outlet. The shared editor shows links for all outlets.</p>';
    if ($target) echo '<input type="hidden" data-target value="'.esc_attr($target['outlet'].':'.$target['pid']).'">';
    echo '<div data-results></div></details>';
}

add_action('grit_repair_tick',static function () {
    require_once __DIR__.'/link-index.php';
    require_once __DIR__.'/repair-queue.php';
    maintenance_step('grit_repair_tick',static fn()=>repair_queue('tick'));
});

add_action('grit_verify_tick',static function () {
    require_once __DIR__.'/link-index.php';
    require_once __DIR__.'/verify-queue.php';
    maintenance_step('grit_verify_tick',static fn()=>verify_run('tick'));
});

add_action('wp_ajax_grit_library',static function () {
    global $wpdb;
    check_ajax_referer('grit_library','nonce');
    if (!current_user_can(CAPABILITY)) wp_send_json_error('Administrator access required.',403);
    if (input('mode')==='sync') {
        $manual = sanitize_key(input('manual'));
        if ($manual && !get_option('grit_library_enabled')) wp_send_json_error('Resume sync first.');
        if (!library_tick($manual) && $manual) wp_send_json_error('An outlet is syncing. Try again when it finishes.');
        $state = get_option('grit_library_progress',[]);
        $counts = [];
        // Count only outlets touched since this tab last updated.
        foreach (library_accounts() as $group=>$account) {
            if (($state['sites'][$group]['count_changed'] ?? 0) > absint(input('since'))) {
                $counts[] = $group;
            }
        }
        wp_send_json_success(['state'=>$state,'counts'=>library_counts($counts),'enabled'=>(bool)get_option('grit_library_enabled')]);
    }
    require_once __DIR__.'/link-index.php';
    if (input('mode')==='history') {
        require_once __DIR__.'/link-history.php';
        wp_send_json_success(link_history(absint(input('offset'))));
    }
    if (input('mode')==='bulk_repair' && in_array(input('step'),['review','start','status','stop'],true)) {
        require_once __DIR__.'/repair-queue.php';
        $run=repair_queue(input('step'));
        if (!empty($run['error']) && empty($run['id'])) wp_send_json_error($run['error']);
        wp_send_json_success($run);
    }
    if (input('mode')==='repair') repair_indexed_link();
    if (input('mode')==='verify') {
        if (!empty(get_option('grit_verify_run',[])['running'])) wp_send_json_error('Verify all is running.');
        wp_send_json_success(verify_single(input('url'),input('dest')));
    }
    if (in_array(input('mode'),['verify_status','verify_stop'],true)) {
        require_once __DIR__.'/verify-queue.php';
        wp_send_json_success(verify_run(input('mode')==='verify_stop'?'stop':'status'));
    }
    $accounts = library_accounts();
    $sites = sites();
    if (!$accounts || !get_option('grit_library_schema')) wp_send_json_error('Start sync in Article Library first.');
    if (input('mode')==='health') {
        if (!get_option('grit_link_schema')) wp_send_json_error('Waiting for link data from the next sync.');
        $health=link_health($accounts,input('refresh')==='1');
        if (!$health) wp_send_json_error('Could not load the local link counts.');
        wp_send_json_success($health);
    }
    $where = ["outlet IN ('".implode("','",array_keys($accounts))."')"];
    $rank = '0';
    $order = 'stamp DESC,pid DESC,outlet';
    $links = input('mode')==='links';
    $group = input('outlet');
    $reverse = library_key(input('reverse'));
    if (input('reverse') && !$reverse) wp_send_json_error('This target is no longer indexed.');
    $audit=(!$links && !$reverse) ? input('audit') : '';
    $age=input('age');
    if (!$links && !$reverse && in_array($age,['6','12','24','36','unknown'],true)) {
        if (get_option('grit_library_schema')!=='2') wp_send_json_error('Waiting for updated article dates from the next sync.');
        $where[]="status='publish'";
        $where[]=$age==='unknown'?'modified=0':'modified>0 AND modified<='.freshness_cutoff((int)$age);
        $order='modified ASC,stamp ASC,outlet,pid';
    }
    if ($audit==='overdue') $where[]="status='future' AND stamp>0 AND stamp<".(time()-900);
    if (in_array($audit,['orphan','missing','broken','redirect','opportunity'],true)) {
        if (!get_option('grit_link_schema')) wp_send_json_error('Waiting for link data from the next sync.');
        $where[]="status='publish'";
        if ($audit!=='missing' || input('mode')!=='verify_start') $where[]=link_filter($audit,$accounts);
    }
    $query = sanitize_text_field(input('keyword'));
    if ($links || $reverse) {
        $where[] = "status='publish' AND ".link_eligible_sql();
        $home = $reverse['outlet'] ?? $group;
        if (!isset($accounts[$home])) wp_send_json_error('Select a publishing outlet first.');
        $order = $wpdb->prepare('(outlet=%s) DESC, score DESC, ',$home).$order;
        if ($reverse) {
            require_once __DIR__.'/link-history.php';
            if (input('cross')!=='1') $where[]=$wpdb->prepare('outlet=%s',$home);
            if (!linking_allowed($reverse)) wp_send_json_error('Unavailable target.');
            $where[] = $wpdb->prepare('stamp < %d',$reverse['stamp']);
            $terms=library_terms($reverse['title'].' '.$reverse['tags'].' '.$reverse['cats']);
            $rank = $wpdb->prepare('(MATCH(sample) AGAINST (%s) + 2*MATCH(title,cats,tags) AGAINST (%s))',$terms,$terms);
            if (get_option('grit_link_schema')) {
                $base=library_table();
                $where[]=$wpdb->prepare('NOT EXISTS (SELECT 1 FROM '.link_table()." e WHERE e.src=$base.outlet AND e.article=$base.pid AND e.kind>0 AND e.dest=%s AND e.digest=%s)",
                    $home,hash('sha256',link_address($reverse['url'],$reverse['url'])));
            }
            $where[] = "$rank > 0";
        } else {
            $where[] = $wpdb->prepare('NOT (outlet=%s AND pid=%d)',$home,absint(input('pid')));
            if (!input('internal')) $where[] = $wpdb->prepare('outlet<>%s',$home);
            if (!input('cross')) $where[] = $wpdb->prepare('outlet=%s',$home);
            $target = library_key(input('target'));
            if (input('target') && !$target) wp_send_json_error('The target is no longer available.');
            if ($target) $where[] = $wpdb->prepare('outlet=%s AND pid=%d',$target['outlet'],$target['pid']);
            elseif (!$query) {
                $terms=library_terms(substr(input('text'),0,12000));
                $rank = $wpdb->prepare('(3*MATCH(title,cats,tags) AGAINST (%s) + MATCH(sample) AGAINST (%s))',$terms,$terms);
                $where[] = "$rank > 0";
            }
        }
    }
    if (!$links) {
        if ($group) $where[] = $wpdb->prepare('outlet=%s',$group);
        if (!$reverse && !$audit && input('state')) $where[] = $wpdb->prepare('status=%s',input('state'));
        foreach (['from'=>'>=','to'=>'<'] as $key=>$op) {
            if (preg_match('/^\d{4}-\d\d-\d\d$/',input($key))) {
                $day = new \DateTimeImmutable(input($key),eastern_zone());
                $where[] = 'stamp '.$op.' '.($key==='to'?$day->modify('+1 day'):$day)->getTimestamp();
            }
        }
    }
    foreach (['author'=>'author','category'=>'cats','tag'=>'tags','keyword'=>'CONCAT_WS(" ",title,sample,tags,cats)'] as $key=>$col) {
        if (input($key)!=='') $where[] = $wpdb->prepare("$col LIKE %s",'%'.$wpdb->esc_like(input($key)).'%');
    }
    if (input('mode')==='verify_start' && $audit==='missing') {
        require_once __DIR__.'/verify-queue.php';
        wp_send_json_success(verify_run('start',$where));
    }
    $offset = min(10000000,absint(input('offset')));
    $columns = $links ? 'outlet,pid,title,url,author,cats,tags,status,stamp' : '*';
    $rows = $wpdb->get_results("SELECT $columns, $rank AS score FROM ".library_table().' WHERE '.implode(' AND ',$where)." ORDER BY $order LIMIT 21 OFFSET $offset",ARRAY_A);
    if ($wpdb->last_error) wp_send_json_error('The local search failed.');
    $output = [];
    $missing=in_array($audit,['missing','broken','redirect'],true)?link_missing($rows,$accounts,$audit):[];
    foreach (array_slice($rows,0,20) as $row) {
        $account = $accounts[$row['outlet']];
        $id = (int)$row['pid'];
        $key = $row['outlet'].':'.$id;
        $row['label'] = $sites[$account]['label'];
        $row['date'] = wp_date('M j, Y',$row['stamp'],eastern_zone());
        if ($age) $row['updated']=!empty($row['modified'])?wp_date('M j, Y',$row['modified'],eastern_zone()):'Unknown';
        $row['key'] = $key;
        if (isset($missing[$key])) $row['missing']=$missing[$key];
        if ($reverse) $row['topic']=$reverse['title'].' '.$reverse['tags'];
        if (!$links) {
            $row['edit'] = html_entity_decode(library_edit_url($account,$id,$reverse?input('reverse'):''));
            $row['manage'] = post_actions_url($account,$id);
            $row['reverse'] = library_url(['reverse'=>$key]);
            ob_start();
            library_button('block',$row['blocked']?'Allow links':'Exclude from links',$key);
            $row['button'] = ob_get_clean();
        }
        if ($links) $row['base']=trailingslashit($sites[$accounts[$home]]['url']);
        $output[] = $row;
    }
    wp_send_json_success(['rows'=>$output,'repair'=>!$links?get_option('grit_repair_run',[]):[],'more'=>count($rows)>20,'verification'=>$audit==='missing'?get_option('grit_verify_run',[]):[]]);
});

function library_scope_links(string $html,string $group): string {
    return preg_replace_callback('~<a\b[^>]*\bdata-grit-outlet="([a-f0-9]{64})"[^>]*>(.*?)</a>~is',
        static function($m) use ($group) {
            if ($group !== $m[1]) return $m[2];
            return str_replace(' data-grit-outlet="'.$group.'"','',$m[0]);
        },$html) ?? $html;
}
