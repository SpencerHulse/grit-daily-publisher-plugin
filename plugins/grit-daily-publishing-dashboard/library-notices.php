<?php
namespace GritDailyDashboard;
defined('ABSPATH') || exit;

// Keep the submission screen off the archive. Seed the small status list once during sync.
function notice_index_ready(): bool {
    global $wpdb;
    if (get_option('grit_notice_schema')) return true;
    if (!get_option('grit_library_schema')) return false;
    $base=library_table();
    if (false===$wpdb->query("CREATE TABLE IF NOT EXISTS {$base}_notices (
        seq bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        outlet char(64) NOT NULL, pid bigint unsigned NOT NULL, kind varchar(12) NOT NULL,
        UNIQUE KEY article (outlet,pid), KEY recent (kind,seq)
    ) ENGINE=InnoDB ".$wpdb->get_charset_collate())) return false;
    if (false===$wpdb->query("INSERT IGNORE INTO {$base}_notices (outlet,pid,kind)
        SELECT outlet,pid,status FROM $base WHERE status IN ('future','pending')")) return false;
    update_option('grit_notice_schema',1,false);
    return true;
}

function sync_notices(string $group,array $page,int $before,bool $delta): void {
    global $wpdb;
    if (!notice_index_ready()) return;
    $table=library_table().'_notices';
    $rows=array_column($page['rows'],null,'id');
    if ($delta) {
        $ids=array_map('absint',array_merge(array_keys($rows),$page['removed'] ?? []));
        if (!$ids) return;
        $range='pid IN ('.implode(',',$ids).')';
    } else {
        $range=$wpdb->prepare('pid >= %d AND pid < %d',$page['next'],$before ?: PHP_INT_MAX);
    }
    $prior=$wpdb->get_results($wpdb->prepare("SELECT pid,kind FROM $table WHERE outlet=%s AND $range",$group),OBJECT_K);
    if ($wpdb->last_error) return;
    $remove=$write=[];
    foreach (array_unique(array_merge(array_keys($prior),array_keys($rows))) as $id) {
        $old=$prior[$id]->kind ?? '';
        $status=$rows[$id]['status'] ?? '';
        $kind=in_array($status,['future','pending'],true)?$status:'';
        if ($status==='publish' && ($old==='future' || $old==='live' || !empty($rows[$id]['scheduled_live']))) $kind='live';
        if ($kind===$old) continue;
        if (!$kind) $remove[]=absint($id);
        else $write[]=$wpdb->prepare('(%s,%d,%s)',$group,$id,$kind);
    }
    if ($remove) $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE outlet=%s AND pid IN (".implode(',',$remove).')',$group));
    if ($write) $wpdb->query("REPLACE INTO $table (outlet,pid,kind) VALUES ".implode(',',$write));
}

function notice_key(): string {
    global $wpdb;
    return $wpdb->prefix.'grit_checked_articles';
}

// Keep the existing batch watermark. Store only exceptions above it, so checking
// one later notification cannot hide an earlier one. Each new transition has a new seq.
function checked_exceptions(int $user,int $seen): array {
    $ids=(array)get_user_meta($user,notice_key().'_single',true);
    return array_values(array_filter(array_map('absint',$ids),static fn($id)=>$id>$seen));
}

function check_article_notice(int $seq,bool $single): bool {
    $user=get_current_user_id();
    $key=notice_key();
    $seen=(int)get_user_meta($user,$key,true);
    if ($seq<=$seen) return true;
    $ids=checked_exceptions($user,$seen);
    if ($single) {
        if (in_array($seq,$ids,true)) return true;
        $ids[]=$seq;
        // Individual-only users may never press the bulk button. Periodically fold
        // fully checked prefixes into the same watermark without skipping unread rows.
        if (count($ids)>=20) {
            global $wpdb;
            $max=max($ids);
            $first=$wpdb->get_var($wpdb->prepare('SELECT MIN(seq) FROM '.library_table().'_notices
                WHERE seq>%d AND seq<=%d AND kind IN (\'live\',\'pending\') AND seq NOT IN ('.implode(',',$ids).')',$seen,$max));
            $limit=$first===null?$max:(int)$first-1;
            if (!$wpdb->last_error && $limit>$seen && update_user_meta($user,$key,$limit)) {
                $ids=array_values(array_filter($ids,static fn($id)=>$id>$limit));
            }
        }
        return (bool)update_user_meta($user,$key.'_single',$ids) ||
            (int)get_user_meta($user,$key,true)>=$seq;
    }
    if (!update_user_meta($user,$key,$seq)) return false;
    if ($ids) update_user_meta($user,$key.'_single',checked_exceptions($user,$seq));
    return true;
}

function article_notices(string $tab,bool $refresh=false): void {
    global $wpdb;
    if (!get_option('grit_library_enabled') || !get_option('grit_notice_schema')) return;
    $accounts=library_accounts();
    if (!$accounts) return;
    $sites=sites();
    $base=library_table();
    $in=implode(',',array_fill(0,count($accounts),'%s'));
    $seen=(int)get_user_meta(get_current_user_id(),notice_key(),true);
    $checked=checked_exceptions(get_current_user_id(),$seen);
    $exclude=$checked?' AND n.seq NOT IN ('.implode(',',$checked).')':'';
    $items=$wpdb->get_results($wpdb->prepare("SELECT n.seq,n.pid,n.kind,n.outlet,p.title,p.url,p.stamp
        FROM {$base}_notices n JOIN $base p ON p.outlet=n.outlet AND p.pid=n.pid
        WHERE n.seq>%d $exclude AND n.outlet IN ($in) AND
        ((n.kind='live' AND p.status='publish') OR (n.kind='pending' AND p.status='pending'))
        ORDER BY n.seq LIMIT 21",array_merge([$seen],array_keys($accounts))));
    if (!$items) return;
    $more=count($items)>20;
    if ($more) array_pop($items);
    $through=(int)end($items)->seq;
    $pending=count(array_filter($items,static fn($item)=>$item->kind==='pending'));
    if (!$refresh) wp_enqueue_script('grit-notices',plugins_url('notices.js',PLUGIN_FILE),[],'1.0.36',true);
    $published=count($items)-$pending;
    echo '<details class="grit-notices"'.($refresh?' open':'').'><summary>Since your last check · '.$published.($published===1?' scheduled post':' scheduled posts').' went live · '.$pending.' pending'.($more?' · more waiting':'').'</summary>';
    echo '<p>From the last library sync. Checking a notice only clears it for you.</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><ul>';
    foreach ($items as $item) {
        $live=$item->kind==='live';
        $title=esc_html($item->title ?: 'Untitled');
        echo '<li><span><strong>'.($live?'Live':'Pending').'</strong> · '.esc_html($sites[$accounts[$item->outlet]]['label']).' · ';
        if ($live && $item->url) echo '<a target="_blank" rel="noopener" href="'.esc_url($item->url).'">'.$title.' ↗</a>';
        elseif (!$live) {
            $account=$accounts[$item->outlet];
            $url=add_query_arg(['action'=>'grit_open_pending','destination'=>$account,
                'post_id'=>$item->pid,'list_status'=>'pending'],admin_url('admin-post.php'));
            $url=wp_nonce_url($url,'grit_open_pending_'.$account.'_'.$item->pid);
            echo '<a target="_blank" rel="noopener" href="'.esc_url($url).'">'.$title.' ↗</a>';
        } else echo $title;
        if ($live && $item->stamp) echo ' · '.esc_html(wp_date('M j, Y g:i a T',$item->stamp,eastern_zone()));
        printf('</span><button type="submit" class="button button-small" name="single" value="%d" aria-label="%s">Mark checked</button></li>',
            $item->seq,esc_attr('Mark checked · '.$item->title.' · '.$sites[$accounts[$item->outlet]]['label']));
    }
    echo '</ul><div>';
    wp_nonce_field('grit_checked_'.$through);
    echo '<input type="hidden" name="action" value="grit_checked"><input type="hidden" name="through" value="'.$through.'">
        <input type="hidden" name="tab" value="'.esc_attr($tab).'">
        <button name="all" value="1" class="button">Mark shown as checked</button> <a href="'.esc_url(ops_url('pending')).'">Review all pending →</a></div><small role="status"></small></form></details>';
}
