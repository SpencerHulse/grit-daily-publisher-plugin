<?php
namespace GritDailyDashboard;
defined('ABSPATH') || exit;
require_once __DIR__.'/link-history.php';

// Match across outlets and pages, independently of the current search.
// The review token binds the action to exactly these article IDs and accounts.
function repair_review(string $href,string $kind='broken'): array {
    global $wpdb;
    $accounts=library_accounts();
    if (!$accounts || !verification_available() || !$href) return [];
    $base=library_table();
    $edges=link_table();
    $sources="'".implode("','",array_keys($accounts))."'";
    $sql="SELECT DISTINCT s.outlet,s.pid,s.title FROM $edges e
        JOIN $base s ON s.outlet=e.src AND s.pid=e.article
        JOIN {$base}_verify q ON q.digest=e.digest
        WHERE ".verification_condition($kind)."
        AND e.src IN ($sources) AND s.status='publish' AND e.digest=%s AND e.href=%s
        AND ".verify_missing_sql($accounts)." ORDER BY s.outlet,s.pid";
    $sites=sites();
    $targets=[];
    foreach ($wpdb->get_results($wpdb->prepare($sql,hash('sha256',$href),$href)) as $row) {
        $account=$accounts[$row->outlet];
        $targets[]=['account'=>$account,'key'=>$row->outlet.':'.$row->pid,
            'label'=>$sites[$account]['label'].' · '.$row->title.' (#'.$row->pid.')'];
    }
    return $targets;
}

function repair_one(array $target,array $run): string {
    $row=library_key($target['key']);
    $site=sites()[$target['account']] ?? null;
    if (!$row || !$site || site_group($site['url'])!==$row['outlet'] || $row['status']!=='publish' ||
        !in_array($run['url'],array_column(link_missing([$row],library_accounts(),$run['kind'] ?? 'broken')[$target['key']] ?? [],'href'),true))
        return 'No longer confirmed or connected. Skipped.';
    $route='link-change/'.$row['pid'];
    $preview=request($site,$route,['operation'=>'preview','url'=>$run['url']],timeout:10);
    if (is_wp_error($preview) || empty($preview['version']) || empty($preview['count']))
        return 'Could not find the live link. Check the article and Connector.';
    $saved=request($site,$route,['operation'=>$run['operation'],'url'=>$run['url'],
        'replacement'=>$run['replacement'],'version'=>$preview['version']],timeout:15);
    if (is_wp_error($saved)) return $saved->get_error_code()==='grit_remote_changed'
        ? 'Article changed during repair. Skipped.' : 'Save unconfirmed. Check the live article.';
    if ((int)($saved['id'] ?? 0)!==(int)$row['pid'] || !is_array($saved['links'] ?? null))
        return 'Save unconfirmed. Check the live article.';
    if (!record_change($target,$run,$saved)) return 'Saved. History update failed.';
    if (!link_store($row['outlet'],0,['rows'=>[$saved]],true,[0,(int)$row['pid']]))
        return 'Saved. Refresh the outlet index.';
    return '';
}

function repair_queue(string $mode): array {
    global $wpdb;
    $option='grit_repair_run';
    $hook='grit_repair_tick';
    $lock='grit-repair-'.md5(library_table());
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))) {
        if ($mode==='tick' && !wp_next_scheduled($hook)) wp_schedule_single_event(time()+60,$hook);
        return ['error'=>'An article is being updated. Try again shortly.'];
    }
    try {
        $run=get_option($option,[]);
        if ($mode==='review' || $mode==='start') {
            if (!empty($run['running'])) return ['error'=>'Another bulk repair is already running.'];
            if (!history_ready()) return ['error'=>'Link history unavailable.'];
            $op=input('operation');
            $kind=input('kind')==='redirect'?'redirect':'broken';
            if ($kind==='redirect' && $op==='remove') return ['error'=>'Choose a replacement URL.'];
            if ($mode==='review' && in_array($op,['insert','undo'],true)) return ['error'=>'Review the article list.'];
            if ($op==='insert') {
                $destination=library_key(input('destination'));
                if (!linking_allowed($destination) || $destination['url']!==input('url'))
                    return ['error'=>'Target changed, excluded or sponsored. Refresh the Library.'];
                $href=$new=$destination['url'];
                $targets=insertion_targets($destination);
                if (!$targets) return ['error'=>'Check the selected articles and exact anchor text, then try again.'];
            } elseif ($op==='undo') {
                $targets=undo_targets();
                if (!$targets) return ['error'=>'No reversible changes remain.'];
                $href='Undo link changes';
                $new='';
            } else {
                $href=input('url');
                $targets=repair_review($href,$kind);
                if (!$targets) return ['error'=>'No matching verified links remain. Refresh the results.'];
                $token=wp_hash(wp_json_encode([get_current_user_id(),$kind,$href,$targets]));
                if ($mode==='review') return ['token'=>$token,'articles'=>array_column($targets,'label')];
                if (!hash_equals($token,input('token'))) return ['error'=>'The matches changed. Review the list again.'];
                $new=$op==='remove'?'':trim(input('replacement'));
                if ($op!=='remove' && ($op!=='replace' || strlen($new)>2048 || !filter_var($new,FILTER_VALIDATE_URL) ||
                    !preg_match('~^https?://~i',$new) || wp_parse_url($new,PHP_URL_USER)!==null ||
                    str_contains($new,'\\') || link_address($new,$href)===$href))
                    return ['error'=>'Enter a different, valid HTTP or HTTPS address.'];
            }
            update_option('grit_repair_targets',$targets,false);
            if (get_option('grit_repair_targets')!==$targets) return ['error'=>'Unable to store the article list.'];
            $run=['kind'=>$kind,'id'=>wp_generate_uuid4(),'actor'=>get_current_user_id(),'running'=>true,'operation'=>$op,
                'replacement'=>$new,'url'=>$href,'total'=>count($targets),
                'next'=>max(time()+1,$run['next'] ?? 0),'done'=>0,'issues'=>[]];
            if ($op==='insert') $run+=['destination'=>input('destination'),'limit'=>max(1,min(10,absint(input('limit'))))];
        } elseif ($mode==='stop') {
            if (($run['id'] ?? '')!==input('id') || !$run) return ['error'=>'Refresh the current repair.'];
            $run['running']=false;
        } elseif ($mode==='tick' && !empty($run['running']) && time()>=$run['next']) {
            $target=get_option('grit_repair_targets',[])[$run['done']] ?? null;
            if (!$target || !user_can($run['actor'],CAPABILITY)) {
                $run['running']=false;
                $run['error']='Stopped. Check the original administrator and article list.';
            } else {
                // Schedule recovery before doing network work. A retry always
                // reads the live post again and requires the old link to exist.
                wp_schedule_single_event(time()+120,$hook);
                $issue=match($run['operation']) {
                    'undo'=>undo_one($target),
                    'insert'=>insert_one($target,$run),
                    default=>repair_one($target,$run),
                };
                if ($issue) $run['issues'][]=$target['label'].' — '.$issue;
                ++$run['done'];
                $run['running']=$run['done']<$run['total'];
                $run['next']=time()+60;
                wp_clear_scheduled_hook($hook);
            }
        }
        if (!empty($run['running'])) {
            if (!wp_next_scheduled($hook) && !wp_schedule_single_event(max(time()+1,$run['next']),$hook)) {
                $run['running']=false;
                $run['error']='Unable to schedule the next repair.';
            }
        }
        if ($run) {
            update_option($option,$run,false);
            if (!$run['running']) {
                wp_clear_scheduled_hook($hook);
                delete_option('grit_repair_targets');
            }
        }
        return $run;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}
