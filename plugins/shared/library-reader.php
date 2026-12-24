<?php
namespace GritDailyLibrary;
defined('ABSPATH') || exit;

// Inspect stored HTML only. Never expand blocks, shortcodes or embeds.
function article_links(string $html): array {
    if (stripos($html,'<a') === false) return [];
    $tags = new \WP_HTML_Tag_Processor(substr($html,0,262144));
    $links = [];
    $bytes = 0;
    while ($tags->next_tag('A')) {
        $href = $tags->get_attribute('href');
        if (!is_string($href) || !($href=trim($href)) || $href[0]==='#' ||
            strlen($href)>1500 || preg_match('~^(?!https?:)[a-z][a-z0-9+.-]*:~i',$href)) continue;
        if (isset($links[$href])) continue;
        $links[$href] = true;
        $bytes += strlen($href);
        if (count($links)>=80 || $bytes>=12000) break;
    }
    return array_keys($links);
}

// Bound even sparse scans (large media/revision histories). Never render the_content.
function read_page(int $before, int $since, $user, int $after=0, string $generation='',string $journal='') {
    global $wpdb;
    $feed = null;
    if (!$before && $journal && function_exists('GritDailyConnector\journal_page')) {
        $feed = \GritDailyConnector\journal_page($journal);
        if ($since && isset($feed['changes'])) {
            $ids = array_keys($feed['changes']);
            $page = ['delta'=>true,'next'=>0,'checkpoint'=>$feed['checkpoint'],'more'=>$feed['more'],
                'tracked'=>true,'rows'=>[],'removed'=>[]];
            if (!$ids) return $page;
            $window = $wpdb->get_col("SELECT ID FROM $wpdb->posts WHERE ID IN (".implode(',',$ids).")
                AND post_type='post' AND post_status IN ('publish','pending','draft','future') AND post_password=''");
            if ($wpdb->last_error) return new \WP_Error('journal_posts','Cannot read changed articles.');
            $rows = library_rows(array_map('intval',$window),$user);
            if (is_wp_error($rows)) return $rows;
            foreach ($rows as $i=>$row) {
                if ($row['status']==='publish' && $feed['changes'][$row['id']]) $rows[$i]['scheduled_live']=true;
            }
            $page['rows']=$rows;
            $page['removed']=array_values(array_diff($ids,array_column($rows,'id')));
            return $page;
        }
        $generation = '';
    }
    $current = '';
    if ($since && !$before && function_exists('GritDailyConnector\library_changed')) {
        $current = get_option('grit_library_generation','');
        if (!$current) {
            add_option('grit_library_generation',wp_generate_uuid4(),'',false);
            $current = get_option('grit_library_generation','');
        }
        if ($current && $generation === $current) {
            return ['delta'=>true,'unchanged'=>true,'next'=>0,'rows'=>[],'removed'=>[]];
        }
    }
    $conditions = ['1=1'];
    $high = $since ? (int)$wpdb->get_var("SELECT MAX(ID) FROM $wpdb->posts") : 0;
    if ($before) $conditions[] = $wpdb->prepare('ID < %d',$before);
    if ($since) {
        // Scheduled publication can leave the old modification timestamp intact.
        $from = gmdate('Y-m-d H:i:s',$since);
        $conditions[] = $wpdb->prepare("post_type='post' AND (ID > %d OR post_modified_gmt >= %s OR
            (post_status='publish' AND post_date_gmt >= %s))",$after ?: $high,$from,$from);
    }
    $where = implode(' AND ',$conditions);
    $size = $since ? 25 : 300;
    $window = $wpdb->get_results("SELECT ID,post_type,post_status,post_password FROM $wpdb->posts WHERE $where ORDER BY ID DESC LIMIT $size");
    if ($wpdb->last_error) return new \WP_Error('library_read','Could not read article IDs.');
    $ids = [];
    $next = 0;
    foreach ($window as $row) {
        if ($row->post_type === 'post' && $row->post_password === '' &&
            in_array($row->post_status,['publish','future','pending','draft'],true)) $ids[] = (int)$row->ID;
        if (count($ids) === 25) {
            $next = (int)$row->ID;
            break;
        }
    }
    if (!$next && count($window) === $size) $next = (int)end($window)->ID;
    $rows = library_rows($ids,$user);
    if (is_wp_error($rows)) return $rows;
    // Piggyback a cached archive count on the page already being requested.
    $total = get_transient('grit_library_total');
    if (!$since && $total === false) {
        $total = $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->posts WHERE post_type='post'
            AND post_status IN ('publish','draft','pending','future') AND post_password=''");
        if ($total !== null) set_transient('grit_library_total', (int)$total, HOUR_IN_SECONDS);
    }
    $page = compact('next','rows');
    if ($feed) $page['checkpoint']=$feed['checkpoint'];
    if ($since) {
        // Only explicit IDs can be removed during a partial scan.
        $page['removed'] = array_values(array_diff(array_map('intval',array_column($window,'ID')),array_column($rows,'id')));
        $page['delta'] = true;
        if ($current && !$next) $page['generation'] = $current;
        $page['high'] = $high;
    }
    if (is_numeric($total)) $page['total'] = (int)$total;
    return $page;
}

function library_rows(array $ids,$user) {
    $rows = [];
    if ($ids) {
        $names = editorial_term_names($ids);
        if (is_wp_error($names)) return $names;
        _prime_post_caches($ids, false, false);
        cache_users(array_unique(array_map(static fn($id)=>get_post($id)->post_author, $ids)));
        foreach ($ids as $id) {
            $p = get_post($id);
            if (!$p || $p->post_password !== '' || !user_can($user,'edit_post',$id)) continue;
            $rows[] = ['id'=>$id,'title'=>$p->post_title,'url'=>get_permalink($p),'status'=>$p->post_status,
                'author'=>get_the_author_meta('display_name',$p->post_author),'stamp'=>$p->post_date_gmt,'modified'=>$p->post_modified_gmt,
                'slug'=>$p->post_name,'links'=>$p->post_status==='publish'?article_links($p->post_content):[],
                'sample'=>wp_html_excerpt(wp_strip_all_tags(substr($p->post_content,0,32000),true),6000),
                'cats'=>implode(', ', $names[$id]['category_names']), 'tags'=>implode(', ', $names[$id]['tag_names'])];
        }
    }
    return $rows;
}

function editorial_term_names(array $ids) {
    $terms = wp_get_object_terms($ids, ['category','post_tag'],
        ['fields'=>'all_with_object_id', 'update_term_meta_cache'=>false]);
    if (is_wp_error($terms)) return $terms;
    $names = array_fill_keys($ids, ['category_names'=>[], 'tag_names'=>[]]);
    foreach ($terms as $term) {
        $field = $term->taxonomy === 'category' ? 'category_names' : 'tag_names';
        $names[$term->object_id][$field][] = $term->name;
    }
    return $names;
}
