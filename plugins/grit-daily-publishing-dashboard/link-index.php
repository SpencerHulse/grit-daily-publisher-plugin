<?php
namespace GritDailyDashboard;
defined('ABSPATH') || exit;

// A self record (kind 0) maps a permalink and slug to a post. Edges are
// internal (1) or cross-outlet (2). Only public posts supply edges.
function link_table(): string {
    return library_table().'_links';
}

function link_install(): bool {
    global $wpdb;
    if (get_option('grit_link_schema')==='1') return true;
    $table=link_table();
    if (false===$wpdb->query("CREATE TABLE IF NOT EXISTS $table (
        src char(64) NOT NULL, article bigint unsigned NOT NULL, kind tinyint NOT NULL,
        dest char(64) NOT NULL, digest char(64) NOT NULL, href text NOT NULL, slug char(64) NOT NULL,
        PRIMARY KEY(src,article,kind,digest), KEY incoming(dest,digest,kind), KEY byslug(src,slug)
    ) ENGINE=InnoDB ".$wpdb->get_charset_collate())) return false;
    update_option('grit_link_schema','1',false);
    return true;
}

function link_address(string $href,string $base): string {
    $href=trim($href);
    if (!$href || $href[0]==='#' || strlen($href)>2048 || preg_match('~^(?!https?:)[a-z][a-z0-9+.-]*:~i',$href)) return '';
    $url=wp_parse_url(\WP_Http::make_absolute_url($href,$base));
    if (empty($url['host']) || isset($url['user']) || isset($url['pass'])) return '';
    $path=rtrim($url['path'] ?? '','/');
    if (preg_match('~/(wp-admin|wp-json|wp-content|wp-login\.php)(/|$)~i',$path)) return '';
    // Keep plain WordPress permalinks, discard fragments and tracking parameters.
    if (preg_match('/(?:^|&)p=(\d+)(?:&|$)/',$url['query'] ?? '',$m)) $path.='/?p='.$m[1];
    if (!$path) return '';
    return 'https://'.strtolower($url['host']).(isset($url['port'])?':'.$url['port']:'').$path;
}

function link_store(string $group,int $before,array $page,bool $delta,array $ids): bool {
    global $wpdb;
    $ids=array_merge($ids,array_map('absint',(array)($page['removed'] ?? [])));
    if ($delta && count($ids)===1) return true;
    if (!get_option('grit_link_schema') && !array_column($page['rows'],'links')) return true;
    if (!link_install()) return false;
    $table=link_table();
    $range=$delta ? 'article IN ('.implode(',',$ids).')' :
        $wpdb->prepare('article >= %d AND article < %d',$page['next'],$before ?: PHP_INT_MAX);
    $values=[];
    $bases=[];
    foreach (sites() as $site) {
        $base=untrailingslashit($site['url']).'/';
        $bases[$base]=site_group($site['url']);
    }
    uksort($bases,static fn($a,$b)=>strlen($b)<=>strlen($a));
    foreach ($page['rows'] as $row) {
        if (!isset($row['links']) || !in_array($row['status'],['publish','future','draft','pending'],true)) continue;
        $url=link_address($row['url'],$row['url']);
        $self=hash('sha256',$url);
        $values[]=$wpdb->prepare('(%s,%d,0,%s,%s,%s,%s)',$group,$row['id'],$group,$self,$url,hash('sha256',$row['slug'] ?? ''));
        if ($row['status']!=='publish') continue;
        $seen=[$self=>true];
        foreach (array_slice((array)$row['links'],0,80) as $raw) {
            $href=link_address((string)$raw,$row['url']);
            if (!$href) continue;
            $hash=hash('sha256',$href);
            if (isset($seen[$hash])) continue;
            $seen[$hash]=true;
            foreach ($bases as $base=>$dest) {
                if (!str_starts_with($href,$base)) continue;
                $values[]=$wpdb->prepare("(%s,%d,%d,%s,%s,%s,'')",$group,$row['id'],$dest===$group?1:2,$dest,$hash,$href);
                break;
            }
        }
    }
    if (false===$wpdb->query($wpdb->prepare("DELETE FROM $table WHERE src=%s AND $range",$group))) return false;
    foreach (array_chunk($values,300) as $chunk) {
        if (false===$wpdb->query("INSERT INTO $table (src,article,kind,dest,digest,href,slug) VALUES ".implode(',',$chunk))) return false;
    }
    return true;
}

function verify_missing_sql(array $accounts): string {
    $table=link_table();
    $base=library_table();
    $active="'".implode("','",array_keys($accounts))."'";
    return "e.kind>0 AND e.dest IN ($active) AND NOT EXISTS (SELECT 1 FROM $table n JOIN $base p
        ON p.outlet=n.src AND p.pid=n.article WHERE n.dest=e.dest AND n.digest=e.digest AND n.kind=0 AND p.status='publish')";
}

function link_filter(string $mode,array $accounts): string {
    $table=link_table();
    $base=library_table();
    $source="e.src=$base.outlet AND e.article=$base.pid";
    if ($mode==='missing') {
        return "EXISTS (SELECT 1 FROM $table e WHERE $source AND ".verify_missing_sql($accounts).')';
    }
    return "EXISTS (SELECT 1 FROM $table e WHERE $source AND e.kind=0 AND NOT EXISTS
        (SELECT 1 FROM $table i WHERE i.dest=e.dest AND i.digest=e.digest AND i.kind=1))";
}

function link_missing(array $rows,array $accounts): array {
    global $wpdb;
    if (!$rows) return [];
    $table=link_table();
    $keys=[];
    foreach ($rows as $r) $keys[]=$wpdb->prepare('(%s,%d)',$r['outlet'],$r['pid']);
    $missing=[];
    $hasRun=get_option('grit_verify_run',[]);
    $join=$hasRun?' LEFT JOIN '.library_table().'_verify q ON q.digest=e.digest ':'';
    $result=$hasRun?'q.result':"''";
    $sql="SELECT e.src,e.article,e.href,e.dest,$result AS result FROM $table e $join
        WHERE (e.src,e.article) IN (".implode(',',$keys).") AND ".verify_missing_sql($accounts);
    foreach ($wpdb->get_results($sql) as $row) {
        $missing[$row->src.':'.$row->article][]=['href'=>$row->href,'dest'=>$row->dest,'result'=>$row->result];
    }
    return $missing;
}

// Only a deliberate admin click can make a request. Never forward credentials.
function link_verify(string $url,?string $dest=null): string {
    global $wpdb;
    $allowed=false;
    foreach (sites() as $site) {
        if (str_starts_with($url,'https://') && \GritDailyArticleUrls\matches_site($url,$site['url'])) $allowed=true;
    }
    if (!$allowed || !get_option('grit_link_schema') || !$wpdb->get_var($wpdb->prepare(
        'SELECT 1 FROM '.link_table().' WHERE dest=%s AND digest=%s AND href=%s AND kind>0 LIMIT 1',
        $dest ?? input('dest'),hash('sha256',$url),$url))) return 'Unavailable';
    $key='grit_head_'.md5($url);
    if ($cached=get_transient($key)) return $cached;
    $response=wp_safe_remote_head($url,['timeout'=>4,'redirection'=>0,'cookies'=>[]]);
    $code=(int)wp_remote_retrieve_response_code($response);
    $label=match(true) {
        in_array($code,[404,410],true)=>'Broken',
        $code>=200 && $code<300=>'Reachable',
        $code>=300 && $code<400=>'Redirect',
        default=>'Unconfirmed',
    };
    $label.=$code?' · HTTP '.$code:'';
    set_transient($key,$label,HOUR_IN_SECONDS);
    return $label;
}

// One indexed lookup per batch of keys, without fetching any destination.
function link_preflight(array $rows): array {
    global $wpdb;
    if (!get_option('grit_link_schema')) return [];
    $sites=sites();
    $slugs=$urls=$warnings=[];
    foreach ($rows as $row) {
        $title=sanitize_text_field($row['title'] ?? '') ?: 'Untitled';
        $options=(array)($row['outlets'] ?? []);
        if (!empty($row['lazy']) && !empty($row['id'])) {
            $options=batch_destination_values((array)single_value(absint($row['id']),'_grit_batch_review'),$sites);
        }
        foreach ($options as $group=>$settings) {
            if (!is_array($settings)) continue;
            $site=$sites[$settings['account'] ?? ''] ?? null;
            if (!$site || site_group($site['url'])!==$group) continue;
            $slug=sanitize_title(($settings['slug'] ?? '') ?: (($row['slug'] ?? '') ?: $title));
            if ($slug) $slugs[$group.':'.hash('sha256',$slug)]="$title · {$site['label']} — slug already indexed: $slug";
            foreach (array_slice((array)($row['hrefs'] ?? []),0,40) as $item) {
                if (!is_array($item) || (!empty($item['scope']) && $item['scope']!==$group)) continue;
                $url=link_address((string)($item['url'] ?? ''),trailingslashit($site['url']).$slug.'/');
                if (!$url) continue;
                foreach ($sites as $target) {
                    if (str_starts_with($url,trailingslashit($target['url']))) {
                        $urls[hash('sha256',$url)]="$title — check unindexed link: $url";
                        break;
                    }
                }
            }
        }
    }
    $table=link_table();
    $base=library_table();
    foreach (array_chunk(array_keys($slugs),200) as $chunk) {
        $tuples=[];
        foreach ($chunk as $key) $tuples[]=$wpdb->prepare('(%s,%s)',explode(':',$key));
        foreach ($wpdb->get_results("SELECT src,slug FROM $table WHERE kind=0 AND (src,slug) IN (".implode(',',$tuples).')') as $hit)
            $warnings[]=$slugs[$hit->src.':'.$hit->slug];
    }
    // Missing matches are advisory because coverage can be partial.
    if ($urls) {
        $groups="'".implode("','",array_keys(library_accounts()))."'";
        foreach (array_chunk(array_keys($urls),200) as $chunk) {
            $hashes="'".implode("','",$chunk)."'";
            $sql="SELECT n.digest FROM $table n JOIN $base p ON p.outlet=n.src AND p.pid=n.article
                WHERE n.dest IN ($groups) AND n.digest IN ($hashes) AND n.kind=0 AND p.status='publish'";
            foreach ($wpdb->get_col($sql) as $hit) unset($urls[$hit]);
        }
    }
    return array_unique(array_merge($warnings,array_values($urls)));
}
