<?php
namespace GritDailyConnector;
defined('ABSPATH') || exit;

// Created only after an administrator requests tracked sync. Each reader owns its cursor.
function journal_open(): string {
    global $wpdb;
    $epoch = get_option('grit_journal_epoch');
    if ($epoch) return $epoch;
    $table = $wpdb->prefix.'grit_changes';
    if (false === $wpdb->query("CREATE TABLE IF NOT EXISTS $table (
        seq bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        pid bigint unsigned NOT NULL, live tinyint NOT NULL
    ) ENGINE=InnoDB")) return '';
    add_option('grit_journal_epoch',wp_generate_uuid4(),'',false);
    return (string)get_option('grit_journal_epoch','');
}

function journal_append(int $id,bool $live): void {
    global $wpdb;
    $table = $wpdb->prefix.'grit_changes';
    if (false === $wpdb->insert($table,['pid'=>$id,'live'=>(int)$live])) {
        // A missed write invalidates every consumer's checkpoint.
        delete_option('grit_journal_epoch');
        return;
    }
    $seq = (int)$wpdb->insert_id;
    if ($seq>8192 && $seq%256===0) {
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE seq<=%d",$seq-8192));
    }
}

function journal_read(string $token): ?array {
    global $wpdb;
    $epoch = journal_open();
    if (!$epoch) return null;
    $table = $wpdb->prefix.'grit_changes';
    $bounds = $wpdb->get_row("SELECT MIN(seq) AS first_id, MAX(seq) AS last_id FROM $table");
    if (!$bounds) return null;
    $end = (int)$bounds->last_id;
    $parts = explode('_',$token,2);
    $after = (int)($parts[1] ?? -1);
    if ($parts[0]!==$epoch || $after<max(0,(int)$bounds->first_id-1) || $after>$end) {
        // Bootstrap with the existing date/ID catch-up. Freeze the cursor BEFORE that scan.
        return ['checkpoint'=>$epoch.'_'.$end];
    }
    if ($after===$end) return ['checkpoint'=>$token,'changes'=>[],'more'=>false];
    $events = $wpdb->get_results($wpdb->prepare(
        "SELECT seq,pid,live FROM $table WHERE seq>%d AND seq<=%d ORDER BY seq LIMIT 26",$after,$end));
    if ($wpdb->last_error) return null;
    $more = count($events)>25;
    if ($more) array_pop($events);
    $changes = [];
    foreach ($events as $event) {
        $after = (int)$event->seq;
        $changes[(int)$event->pid] = $event->live || !empty($changes[$event->pid]);
    }
    return ['checkpoint'=>$epoch.'_'.$after,'changes'=>$changes,'more'=>$more];
}
