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

function article_notices(string $tab): void {
    global $wpdb;
    if (!get_option('grit_library_enabled') || !get_option('grit_notice_schema')) return;
    $accounts=library_accounts();
    if (!$accounts) return;
    $sites=sites();
    $base=library_table();
    $in=implode(',',array_fill(0,count($accounts),'%s'));
    $seen=(int)get_user_meta(get_current_user_id(),notice_key(),true);
    $items=$wpdb->get_results($wpdb->prepare("SELECT n.seq,n.kind,n.outlet,p.title,p.url,p.stamp
        FROM {$base}_notices n JOIN $base p ON p.outlet=n.outlet AND p.pid=n.pid
        WHERE n.seq>%d AND n.outlet IN ($in) AND
        ((n.kind='live' AND p.status='publish') OR (n.kind='pending' AND p.status='pending'))
        ORDER BY n.seq LIMIT 21",array_merge([$seen],array_keys($accounts))));
    if (!$items) return;
    $more=count($items)>20;
    if ($more) array_pop($items);
    $through=(int)end($items)->seq;
    $pending=count(array_filter($items,static fn($item)=>$item->kind==='pending'));
    echo '<details class="grit-notices"><summary>Since your last check · '.(count($items)-$pending).' scheduled posts went live · '.$pending.' pending'.($more?' · more waiting':'').'</summary>';
    echo '<p>From the last library sync. Checking these notices only clears your view.</p><ul>';
    foreach ($items as $item) {
        $live=$item->kind==='live';
        $title=esc_html($item->title ?: 'Untitled');
        echo '<li><strong>'.($live?'Live':'Pending').'</strong> · '.esc_html($sites[$accounts[$item->outlet]]['label']).' · ';
        if ($live && $item->url) echo '<a target="_blank" rel="noopener" href="'.esc_url($item->url).'">'.$title.' ↗</a>';
        else echo $title;
        if ($live && $item->stamp) echo ' · '.esc_html(wp_date('M j, Y g:i a T',$item->stamp,eastern_zone()));
        echo '</li>';
    }
    echo '</ul><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    wp_nonce_field('grit_checked_'.$through);
    echo '<input type="hidden" name="action" value="grit_checked"><input type="hidden" name="through" value="'.$through.'">
        <input type="hidden" name="tab" value="'.esc_attr($tab).'">
        <button class="button">Mark shown as checked</button> <a href="'.esc_url(ops_url('pending')).'">Review all pending →</a></form></details>';
}
