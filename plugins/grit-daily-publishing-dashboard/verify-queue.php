<?php
namespace GritDailyDashboard;
defined('ABSPATH') || exit;

// Only store the latest run. Resolve the current address from the link index
// before each check so disconnected outlets and removed links can be skipped.
function verify_run(string $action,array $where=[]): array {
    global $wpdb;
    $base=library_table();
    $edges=link_table();
    $queue=$base.'_verify';
    $lock='grit-verify-'.md5($base);
    $hook='grit_verify_tick';
    $option='grit_verify_run';
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)',$lock,$action==='tick'?2:0))) {
        if ($action==='tick' && !wp_next_scheduled($hook)) wp_schedule_single_event(time()+60,$hook);
        return ['error'=>'A check is underway. Try again in a few seconds.'];
    }
    try {
        $run=get_option($option,[]);
        $active=!empty($run['running']);
        if ($action==='stop' && !$run) return [];
        if ($action==='stop') {
            $run['running']=false;
            wp_clear_scheduled_hook($hook);
        } elseif ($action==='start' && !$active) {
            if (!$where) return ['error'=>'Choose Possible broken links first.'];
            // Keep completed checks outside the new filter. Drop stale and unfinished entries.
            if (!verify_install() || false===$wpdb->query("DELETE q FROM $queue q WHERE q.result='' OR NOT EXISTS
                (SELECT 1 FROM $edges e WHERE e.dest=q.dest AND e.digest=q.digest AND e.kind>0)")) {
                return ['error'=>'Cannot prepare the verification queue.'];
            }
            $eligible="SELECT outlet,pid FROM $base WHERE ".implode(' AND ',$where);
            $total=$wpdb->query("INSERT INTO $queue (digest,dest)
                SELECT DISTINCT e.digest,e.dest FROM $edges e
                JOIN ($eligible) f ON f.outlet=e.src AND f.pid=e.article
                WHERE ".verify_missing_sql(library_accounts())." ON DUPLICATE KEY UPDATE result='',location=NULL");
            if ($total===false) return ['error'=>'Unable to collect links. Try again.'];
            $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $queue WHERE result=''");
            $run=['total'=>$total,'done'=>0,'broken'=>0,'running'=>$total>0,
                'next'=>max(time()+1,$run['next'] ?? 0),'started'=>time()];
        } elseif ($action==='tick' && $active && time()>=$run['next']) {
            $item=$wpdb->get_row("SELECT digest,dest FROM $queue WHERE result='' ORDER BY digest LIMIT 1");
            if (!$item) {
                $run['running']=false;
                $run['error']='Queue unavailable. Start verification again.';
            } else {
                $accounts=library_accounts();
                $url='';
                if (isset($accounts[$item->dest])) {
                    $sources="'".implode("','",array_keys($accounts))."'";
                    $url=$wpdb->get_var($wpdb->prepare("SELECT e.href FROM $edges e JOIN $base s
                        ON s.outlet=e.src AND s.pid=e.article AND s.status='publish'
                        WHERE e.dest=%s AND e.digest=%s AND e.src IN ($sources) AND ".
                        verify_missing_sql($accounts).' LIMIT 1',$item->dest,$item->digest));
                }
                $location='';
                $result=$url ? link_verify($url,$item->dest,$location) : 'Skipped';
                $run['next']=time()+60;
                if (!verify_install() || 1!==$wpdb->update($queue,['result'=>$result,'location'=>$location],['digest'=>$item->digest])) {
                    $run['running']=false;
                    $run['error']='Cannot save results. Start verification again.';
                } else {
                    ++$run['done'];
                    if (str_starts_with($result,'Broken')) ++$run['broken'];
                    $run['running']=$run['done']<$run['total'];
                }
            }
        }
        if (!empty($run['running']) && !wp_next_scheduled($hook)) {
            if (!wp_schedule_single_event(max(time()+1,$run['next']),$hook)) {
                $run['running']=false;
                $run['error']='WordPress could not schedule verification.';
            }
        }
        if ($run) update_option($option,$run,false);
        return $run;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}
