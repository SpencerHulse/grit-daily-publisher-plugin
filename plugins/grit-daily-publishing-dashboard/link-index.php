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

$addressFile=__DIR__.'/link-address.php';
if (!function_exists('GritDailyLink\link_address')) require_once is_readable($addressFile)?$addressFile:dirname(__DIR__).'/shared/link-address.php';

function link_address(string $href,string $base): string {
    return \GritDailyLink\link_address($href,$base);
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

function verification_condition(string $mode): string {
    return $mode==='redirect' ? "q.result LIKE 'Redirect · HTTP 3__'" :
        "q.result IN ('Broken · HTTP 404','Broken · HTTP 410')";
}

function link_eligible_sql(): string {
    return "blocked=0 AND url<>'' AND CONCAT(cats,',',tags) NOT REGEXP '(^|,)[[:space:]]*(sponsored|sponsored content|advertorial|paid content)[[:space:]]*(,|$)'";
}

// Run only on the dashboard. Group by source article before counting URL
// findings, so several broken links in a post still yield one search result.
function link_health(array $accounts,bool $refresh=false) {
    global $wpdb;
    $key='grit_health_'.md5(implode(',',array_keys($accounts)));
    if (!$refresh && ($cached=get_transient($key))) return $cached;
    $base=library_table();
    $edges=link_table();
    $active="'".implode("','",array_keys($accounts))."'";
    $eligible=link_eligible_sql();
    $sql="SELECT outlet,COUNT(*) AS scanned,SUM(incoming=0) AS orphan,
        SUM(incoming=1 AND eligible) AS opportunity FROM (
            SELECT p.outlet,p.pid,COUNT(i.article) AS incoming,MAX($eligible) AS eligible
            FROM $base p JOIN $edges e ON e.src=p.outlet AND e.article=p.pid AND e.kind=0
            LEFT JOIN $edges i ON i.dest=e.dest AND i.digest=e.digest AND i.kind=1
            WHERE p.status='publish' AND p.outlet IN ($active)
            GROUP BY p.outlet,p.pid
        ) a GROUP BY outlet";
    $rows=$wpdb->get_results($sql,OBJECT_K);
    if ($wpdb->last_error) return false;
    $verified=[];
    if (verification_available()) {
        $broken=verification_condition('broken');
        $redirect=verification_condition('redirect');
        $verified=$wpdb->get_results("SELECT e.src,
            COUNT(DISTINCT CASE WHEN $broken THEN e.article END) AS broken,
            COUNT(DISTINCT CASE WHEN $redirect THEN e.article END) AS redirect
            FROM {$base}_verify q JOIN $edges e ON e.dest=q.dest AND e.digest=q.digest
            JOIN $base s ON s.outlet=e.src AND s.pid=e.article
            WHERE s.status='publish' AND e.src IN ($active) AND ($broken OR $redirect) AND ".
            verify_missing_sql($accounts).' GROUP BY e.src',OBJECT_K);
        if ($wpdb->last_error) return false;
    }
    $counts=[];
    foreach ($accounts as $group=>$account) {
        $counts[$group]=[
            'scanned'=>(int)($rows[$group]->scanned ?? 0),
            'orphan'=>(int)($rows[$group]->orphan ?? 0),
            'opportunity'=>(int)($rows[$group]->opportunity ?? 0),
            'broken'=>(int)($verified[$group]->broken ?? 0),
            'redirect'=>(int)($verified[$group]->redirect ?? 0),
        ];
    }
    $data=['counts'=>$counts,'time'=>time()];
    set_transient($key,$data,5*MINUTE_IN_SECONDS);
    return $data;
}

function link_filter(string $mode,array $accounts): string {
    $table=link_table();
    $base=library_table();
    $source="e.src=$base.outlet AND e.article=$base.pid";
    if ($mode==='opportunity') {
        return link_eligible_sql()." AND EXISTS (SELECT 1 FROM $table e WHERE $source AND e.kind=0 AND
            (SELECT COUNT(*) FROM $table i WHERE i.dest=e.dest AND i.digest=e.digest AND i.kind=1)=1)";
    }
    if ($mode==='broken' || $mode==='redirect') {
        if (!verification_available()) return '0=1';
        return "EXISTS (SELECT 1 FROM $table e JOIN {$base}_verify q ON q.digest=e.digest
            WHERE $source AND ".verification_condition($mode)." AND ".verify_missing_sql($accounts).')';
    }
    if ($mode==='missing') {
        return "EXISTS (SELECT 1 FROM $table e WHERE $source AND ".verify_missing_sql($accounts).')';
    }
    return "EXISTS (SELECT 1 FROM $table e WHERE $source AND e.kind=0 AND NOT EXISTS
        (SELECT 1 FROM $table i WHERE i.dest=e.dest AND i.digest=e.digest AND i.kind=1))";
}

function link_missing(array $rows,array $accounts,string $filter='missing'): array {
    global $wpdb;
    if (!$rows) return [];
    $table=link_table();
    $keys=[];
    foreach ($rows as $r) $keys[]=$wpdb->prepare('(%s,%d)',$r['outlet'],$r['pid']);
    $missing=[];
    $hasRun=verification_available();
    $join=$hasRun?' LEFT JOIN '.library_table().'_verify q ON q.digest=e.digest ':'';
    $result=$hasRun?'q.result':"''";
    $location=$hasRun && get_option('grit_verify_schema')==='2'?'q.location':"''";
    $sql="SELECT e.src,e.article,e.href,e.dest,$location AS location,$result AS result FROM $table e $join
        WHERE (e.src,e.article) IN (".implode(',',$keys).") AND ".verify_missing_sql($accounts);
    if ($filter!=='missing') {
        if (!$hasRun) return [];
        $sql.=' AND '.verification_condition($filter);
    }
    foreach ($wpdb->get_results($sql) as $row) {
        $missing[$row->src.':'.$row->article][]=['href'=>$row->href,'dest'=>$row->dest,'result'=>$row->result,'location'=>$row->location];
    }
    return $missing;
}

function verification_available(): bool {
    return get_option('grit_verify_schema') || get_option('grit_verify_run');
}

function verify_install(): bool {
    global $wpdb;
    if (get_option('grit_verify_schema')==='2') return true;
    $queue=library_table().'_verify';
    $schema="CREATE TABLE IF NOT EXISTS $queue (
        digest char(64) PRIMARY KEY, dest char(64) NOT NULL,
        location text NULL, result varchar(80) NOT NULL DEFAULT '', KEY pending(result,digest)
    ) ENGINE=InnoDB ".$wpdb->get_charset_collate();
    if (false===$wpdb->query($schema)) return false;
    if (!$wpdb->get_var("SHOW COLUMNS FROM $queue LIKE 'location'") &&
        false===$wpdb->query("ALTER TABLE $queue ADD location text NULL")) return false;
    update_option('grit_verify_schema','2',false);
    return true;
}

function verify_single(string $url,string $dest): string {
    global $wpdb;
    $lock='grit-verify-'.md5(library_table());
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))) return 'Check in progress';
    try {
        if (!empty(get_option('grit_verify_run',[])['running'])) return 'Verify all is running';
        $location='';
        $result=link_verify($url,$dest,$location);
        if ($result==='Unavailable') return $result;
        $queue=library_table().'_verify';
        if (!verify_install() || false===$wpdb->replace($queue,['digest'=>hash('sha256',$url),'dest'=>$dest,'result'=>$result,'location'=>$location]))
            return 'Could not save the verification result';
        return $result;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}

// Only a deliberate admin click can make a request. Never forward credentials.
function redirect_location(string $url,$header): string {
    if (!is_string($header) || !trim($header) || strlen($header)>2048 ||
        preg_match('/[\x00-\x1f\x7f]/',$header) || str_contains($header,'\\')) return '';
    $target=\WP_Http::make_absolute_url(trim($header),$url);
    if (!is_string($target) || !preg_match('~^https?://~i',$target) ||
        !filter_var($target,FILTER_VALIDATE_URL) || wp_parse_url($target,PHP_URL_USER)!==null) return '';
    return $target;
}

function link_verify(string $url,?string $dest=null,?string &$location=null): string {
    $location='';
    global $wpdb;
    $allowed=false;
    foreach (sites() as $site) {
        if (str_starts_with($url,'https://') && \GritDailyArticleUrls\matches_site($url,$site['url'])) $allowed=true;
    }
    if (!$allowed || !get_option('grit_link_schema') || !$wpdb->get_var($wpdb->prepare(
        'SELECT 1 FROM '.link_table().' WHERE dest=%s AND digest=%s AND href=%s AND kind>0 LIMIT 1',
        $dest ?? input('dest'),hash('sha256',$url),$url))) return 'Unavailable';
    $key='grit_head_'.md5($url);
    $cached=get_transient($key);
    if (is_array($cached)) {
        $location=$cached['location'];
        return $cached['label'];
    }
    if (is_string($cached) && !str_starts_with($cached,'Redirect')) return $cached;
    $response=wp_safe_remote_head($url,['timeout'=>4,'redirection'=>0,'cookies'=>[]]);
    $code=(int)wp_remote_retrieve_response_code($response);
    $label=match(true) {
        in_array($code,[404,410],true)=>'Broken',
        $code>=200 && $code<300=>'Reachable',
        $code>=300 && $code<400=>'Redirect',
        default=>'Unconfirmed',
    };
    $label.=$code?' · HTTP '.$code:'';
    if (str_starts_with($label,'Redirect')) $location=redirect_location($url,wp_remote_retrieve_header($response,'location'));
    set_transient($key,compact('label','location'),HOUR_IN_SECONDS);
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

function repair_indexed_link(): void {
    $key=input('key');
    $row=library_key($key);
    $accounts=library_accounts();
    $href=input('url');
    $kind=input('kind')==='redirect'?'redirect':'broken';
    if ($kind==='redirect' && input('operation')==='remove') wp_send_json_error('Choose a replacement URL.');
    if (!$row || $row['status']!=='publish' || !in_array($href,array_column(link_missing([$row],$accounts,$kind)[$key] ?? [],'href'),true))
        wp_send_json_error('The verification result changed. Refresh results.');
    $site=sites()[$accounts[$row['outlet']]];
    require_once __DIR__.'/link-history.php';
    if (!history_ready()) wp_send_json_error('Link history unavailable.');
    $result=request($site,'link-change/'.$row['pid'],[
        'operation'=>input('operation'),'version'=>input('version'),'url'=>$href,'replacement'=>trim(input('replacement')),
    ]);
    if (is_wp_error($result)) {
        wp_send_json_error(match($result->get_error_code()) {
            'grit_link_invalid'=>'Enter a different, valid HTTP or HTTPS URL.',
            'grit_link_markup'=>'The link is missing or has incomplete markup. Check the live article.',
            'grit_link_save'=>'The saved content could not be verified. Check the live article.',
            'grit_remote_changed'=>'The article changed. Preview the link again.',
            'rest_no_route'=>'Update the article outlet to Connector 0.8.87 to repair links here.',
            default=>$result->get_error_message(),
        });
    }
    if (input('operation')==='preview') wp_send_json_success($result);
    if ((int)($result['id'] ?? 0)!==(int)$row['pid'] || !is_array($result['links'] ?? null))
        wp_send_json_error('Could not confirm the edit. Check the live article.');
    if (!record_change(['key'=>$key,'label'=>$site['label'].' · '.$row['title']],[
        'id'=>wp_generate_uuid4(),'actor'=>get_current_user_id(),'operation'=>input('operation'),'url'=>$href,
        'replacement'=>input('operation')==='replace'?trim(input('replacement')):''],$result))
        wp_send_json_error('Saved but history could not be recorded. Refresh the outlet.');
    $indexed=link_store($row['outlet'],0,['rows'=>[$result]],true,[0,(int)$row['pid']]);
    wp_send_json_success(['count'=>$result['count'],'indexed'=>$indexed]);
}
