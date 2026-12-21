<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

// Export an explicit allowlist. Never serialize a connection, directory cache or sync option wholesale.
function portable_settings(): array {
    $accounts = $choices = [];
    foreach (sites() as $site) $accounts[] = ['label'=>$site['label'],'url'=>$site['url'],'user'=>$site['user']];
    foreach (saved_choices() as $group=>$saved) {
        $choices[$group] = ['authors'=>$saved['authors'] ?? [], 'categories'=>$saved['categories'] ?? []];
    }
    return ['format'=>'grit-settings-1','accounts'=>$accounts,'shortcuts'=>$choices,
        'presets'=>saved_presets(),'closings'=>saved_add_ins()];
}

function backup_panel(): void {
    echo '<section class="grit-panel"><h2>Settings backup and restore</h2>
        <p>Export outlet labels, URLs, usernames, manual shortcuts, shared add-ins and your presets. Keep the file private. Passwords, access keys, articles and email recipients are excluded.</p>';
    form('grit_export_config');
    echo '<button class="button">Download settings JSON</button></form>';
    form('grit_restore_config');
    echo '<p><input required type="file" accept=".json,application/json" name="backup"></p>
        <label class="grit-check"><input type="checkbox" required name="merge" value="1"> I trust this file. Add missing settings and keep existing values.</label>
        <button class="button">Restore settings</button></form></section>';
    foreach ((get_user_meta(get_current_user_id(), '_grit_reconnect', true) ?: []) as $id=>$site) {
        if (isset(sites()[$id])) continue;
        printf('<p>Reconnect %s · %s · %s <a class="button" href="%s">Review connection</a></p>',
            esc_html($site['label']),esc_html($site['url']),esc_html($site['user']),
            esc_url(add_query_arg('reconnect',$id,ops_url('settings')).'#grit-connect'));
    }
}

add_action('admin_post_grit_export_config', static function () {
    authorize('grit_export_config');
    nocache_headers();
    header('Content-Type: application/json');
    header('Content-Disposition: attachment; filename="grit-settings-' . gmdate('Y-m-d') . '.json"');
    echo wp_json_encode(portable_settings(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
});

function parse_backup(string $json): array {
    $data = json_decode($json,true,14);
    if (($data['format'] ?? '') !== 'grit-settings-1') throw new \InvalidArgumentException();
    foreach (['accounts','shortcuts','presets','closings'] as $list) {
        if (!is_array($data[$list] ?? null)) throw new \InvalidArgumentException();
        foreach ($data[$list] as $row) if (!is_array($row)) throw new \InvalidArgumentException();
    }
    $accounts = $shortcuts = $presets = $closings = [];
    foreach ($data['accounts'] as $site) {
        $url = untrailingslashit(esc_url_raw($site['url'] ?? '', ['https']));
        $parts = wp_parse_url($url);
        $user = sanitize_text_field($site['user'] ?? '');
        $label = sanitize_text_field($site['label'] ?? '');
        if (!$label || !$user || empty($parts['host']) || ($parts['scheme'] ?? '') !== 'https' ||
            array_intersect(['pass','user','query','fragment'],array_keys($parts))) throw new \InvalidArgumentException();
        $accounts[hash('sha256',site_group($url).':'.strtolower($user))] = compact('url','user','label');
    }
    foreach ($data['shortcuts'] as $group=>$saved) {
        if (!preg_match('/^[a-f0-9]{64}$/D',$group)) throw new \InvalidArgumentException();
        $authors = [];
        foreach ((array)($saved['authors'] ?? []) as $id=>$name) {
            if ((int)$id > 0) $authors[(int)$id] = sanitize_text_field($name);
        }
        $categories = array_map('sanitize_text_field',(array)($saved['categories'] ?? []));
        $shortcuts[$group] = compact('authors','categories');
    }
    foreach ($data['presets'] as $name=>$entry) {
        if (!sanitize_text_field($name) || strlen($name)>120) throw new \InvalidArgumentException();
        $presets[sanitize_text_field($name)] = normalize_preset($entry);
    }
    foreach ($data['closings'] as $entry) {
        $name = sanitize_text_field($entry['name'] ?? '');
        $text = clean_add_in($entry['text'] ?? '');
        if (!$name || !$text) throw new \InvalidArgumentException();
        $closings[wp_generate_uuid4()] = compact('name','text');
    }
    return compact('accounts','shortcuts','presets','closings');
}

function merge_backup(array $data): void {
    $uid = get_current_user_id();
    $choices = saved_choices();
    foreach ($data['shortcuts'] as $group=>$entry) {
        $choices[$group]['authors'] = ($choices[$group]['authors'] ?? []) + $entry['authors'];
        $choices[$group]['categories'] = array_values(array_unique(array_merge($choices[$group]['categories'] ?? [],$entry['categories'])));
    }
    $list = saved_add_ins();
    $names = array_map('strtolower', array_column($list,'name'));
    foreach ($data['closings'] as $id=>$entry) {
        if (!in_array(strtolower($entry['name']),$names,true)) {
            $list[$id] = $entry;
            $names[] = strtolower($entry['name']);
        }
    }
    update_option('grit_destination_choices',$choices,false);
    update_option('grit_article_add_ins',$list,false);
    $presets = saved_presets() + $data['presets'];
    $accounts = (get_user_meta($uid,'_grit_reconnect',true) ?: []) + $data['accounts'];
    update_user_meta($uid,'_grit_presets',wp_slash($presets));
    update_user_meta($uid,'_grit_reconnect',wp_slash($accounts));
    if (saved_choices() != $choices || saved_add_ins() != $list || saved_presets() != $presets ||
        get_user_meta($uid,'_grit_reconnect',true) != $accounts) throw new \RuntimeException();
}

add_action('admin_post_grit_restore_config', static function () {
    authorize('grit_restore_config');
    $file = $_FILES['backup'] ?? [];
    if (input('merge') !== '1' || ($file['error'] ?? 1) || !is_uploaded_file($file['tmp_name']) || $file['size'] > 2*MB_IN_BYTES) {
        finish('settings&section=backup','Confirm a trusted JSON backup up to 2 MB.');
    }
    try {
        $data = parse_backup(file_get_contents($file['tmp_name']));
    } catch (\Throwable $e) {
        finish('settings&section=backup','Invalid settings file. Nothing was changed.');
    }
    try {
        merge_backup($data);
    } catch (\RuntimeException $e) {
        finish('settings&section=backup','Some settings could not be saved. Verify the restored settings before continuing.');
    }
    finish('settings&section=backup','Missing settings restored. Verify each outlet URL before reconnecting.');
});
