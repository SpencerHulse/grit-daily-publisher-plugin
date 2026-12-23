<?php
namespace GritDailyDashboard;
defined('ABSPATH') || exit;

function history_ready(): bool {
    global $wpdb;
    if (get_option('grit_link_history_schema')) return true;
    $table=library_table().'_history';
    if (false===$wpdb->query("CREATE TABLE IF NOT EXISTS $table (
        id bigint unsigned AUTO_INCREMENT PRIMARY KEY, batch char(36) NOT NULL,
        source varchar(90) NOT NULL, label text NOT NULL, operation varchar(10) NOT NULL,
        old_url text NOT NULL, new_url text NOT NULL, anchor text NOT NULL,
        actor bigint unsigned NOT NULL, changed bigint unsigned NOT NULL, undone bigint unsigned DEFAULT 0,
        receipt mediumtext NOT NULL, KEY by_batch(batch,undone), KEY by_article(source,operation,undone)
    ) ENGINE=InnoDB ".$wpdb->get_charset_collate())) return false;
    update_option('grit_link_history_schema',1,false);
    return true;
}

function record_change(array $target,array $run,array $saved): bool {
    global $wpdb;
    if (empty($saved['receipt'])) return false;
    return false!==$wpdb->insert(library_table().'_history',[
        'batch'=>$run['id'],'source'=>$target['key'],'label'=>$target['label'],
        'operation'=>$run['operation'],'old_url'=>$run['operation']==='insert'?'':$run['url'],
        'new_url'=>$run['replacement'],'anchor'=>$target['anchor'] ?? '',
        'actor'=>$run['actor'],'changed'=>time(),'receipt'=>$saved['receipt'],
    ]);
}

function link_history(int $offset): array {
    global $wpdb;
    if (!get_option('grit_link_history_schema')) return [];
    $table=library_table().'_history';
    return $wpdb->get_results($wpdb->prepare("SELECT id,batch,source,label,operation,old_url,new_url,anchor,changed,undone,
        (SELECT COUNT(*) FROM $table b WHERE b.batch=h.batch AND b.undone=0) AS remaining
        FROM $table h ORDER BY id DESC LIMIT 21 OFFSET %d",$offset),ARRAY_A);
}

function undo_targets(): array {
    global $wpdb;
    if (!get_option('grit_link_history_schema')) return [];
    $table=library_table().'_history';
    $where=input('batch') ? $wpdb->prepare('batch=%s',input('batch')) : $wpdb->prepare('id=%d',absint(input('change')));
    $targets=[];
    foreach ($wpdb->get_results("SELECT id,label,source FROM $table WHERE undone=0 AND $where ORDER BY id DESC") as $item)
        $targets[]=['key'=>$item->source,'label'=>$item->label,'change'=>$item->id];
    return $targets;
}

function undo_one(array $target): string {
    global $wpdb;
    $table=library_table().'_history';
    $change=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d AND undone=0",$target['change']));
    $row=library_key($target['key']);
    if (!$change || !$row || $change->source!==$target['key']) return 'Article or change unavailable.';
    $site=sites()[library_accounts()[$row['outlet']]];
    $saved=request($site,'link-change/'.$row['pid'],['operation'=>'undo','url'=>$change->new_url ?: $change->old_url,
        'receipt'=>$change->receipt],timeout:15);
    if (is_wp_error($saved) || (int)($saved['id'] ?? 0)!==(int)$row['pid'] || !is_array($saved['links'] ?? null))
        return is_wp_error($saved) && $saved->get_error_code()==='grit_remote_changed'
            ? 'Article changed since this edit or the undo signature expired. Skipped.' : 'Undo unconfirmed. Check the live article.';
    if (!$wpdb->update($table,['undone'=>time(),'receipt'=>''],['id'=>$change->id])) return 'Restored. History update failed.';
    return link_store($row['outlet'],0,['rows'=>[$saved]],true,[0,(int)$row['pid']])?'':'Restored. Refresh the outlet index.';
}

function linking_allowed(?array $post): bool {
    return $post && $post['status']==='publish' && !$post['blocked'] && $post['url'] &&
        !preg_match('/(^|,)\s*(sponsored|sponsored content|advertorial|paid content)\s*(,|$)/i',$post['cats'].','.$post['tags']);
}

function insertion_targets(array $destination): array {
    $selected=json_decode(input('selected'),true,4);
    if (!is_array($selected) || !$selected || count($selected)>100) return [];
    $accounts=library_accounts();
    $sites=sites();
    $targets=[];
    foreach ($selected as $key=>$anchor) {
        if (!is_string($key) || !is_string($anchor)) return [];
        $row=library_key($key);
        $anchor=trim($anchor);
        if (!linking_allowed($row) || $key!==$row['outlet'].':'.$row['pid'] ||
            $row['stamp']>=$destination['stamp'] || $row['url']===$destination['url'] ||
            ($row['outlet']!==$destination['outlet'] && input('cross')!=='1') ||
            strlen($anchor)<2 || strlen($anchor)>160 || !str_contains($row['sample'],$anchor)) return [];
        $account=$accounts[$row['outlet']];
        $targets[]=compact('key','account','anchor')+['label'=>$sites[$account]['label'].' · '.$row['title']];
    }
    return $targets;
}

function insert_one(array $item,array $run): string {
    global $wpdb;
    $row=library_key($item['key']);
    $destination=library_key($run['destination']);
    $site=sites()[$item['account']] ?? null;
    if (!$site || !linking_allowed($row) || !linking_allowed($destination) ||
        $destination['url']!==$run['url'] || site_group($site['url'])!==$row['outlet'])
        return 'Article or target no longer eligible.';
    $table=library_table().'_history';
    if ((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE source=%s AND operation='insert' AND undone=0",$item['key'])) >= $run['limit'])
        return 'Bulk link limit reached.';
    $saved=request($site,'link-change/'.$row['pid'],['operation'=>'insert','url'=>$run['url'],'anchor'=>$item['anchor']],timeout:15);
    if (is_wp_error($saved)) return match($saved->get_error_code()) {
        'grit_link_ineligible'=>'Already linked, sponsored, or no eligible anchor.',
        'rest_no_route'=>'Update the source Connector to 0.8.87.',
        default=>'Insertion unconfirmed. Check the live article.',
    };
    if ((int)($saved['id'] ?? 0)!==(int)$row['pid'] || !is_array($saved['links'] ?? null))
        return 'Insertion unconfirmed. Check the live article.';
    if (!record_change($item,$run,$saved)) return 'Saved. History update failed.';
    return link_store($row['outlet'],0,['rows'=>[$saved]],true,[0,(int)$row['pid']])?'':'Saved. Refresh the outlet index.';
}
