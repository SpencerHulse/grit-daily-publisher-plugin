<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

require_once __DIR__.'/connection.php';
require __DIR__ . '/suite.php';

function enqueue_doc_import(): void {
    wp_enqueue_script('grit-google-docs', plugins_url('google-docs.js', PLUGIN_FILE), [], '1.0.34', true);
}

add_action('admin_menu', static function () {
    global $admin_page_hooks;
    $parent = SUITE_PAGE;
    $overview = get_plugin_page_hookname($parent, '');
    if (!isset($admin_page_hooks[$parent])) {
        $overview = add_menu_page('Grit Daily Plugins', 'Grit Daily Plugins', CAPABILITY, $parent, __NAMESPACE__ . '\suite_screen', 'dashicons-admin-plugins');
        add_submenu_page($parent, 'Grit Daily Plugins', 'Overview', CAPABILITY, $parent, __NAMESPACE__ . '\suite_screen');
    }
    $screen = add_submenu_page($parent, 'Grit Daily Publishing Dashboard', 'Publishing Dashboard', CAPABILITY, PAGE, __NAMESPACE__ . '\screen');
    add_action('admin_enqueue_scripts', static function (string $hook) use ($screen, $overview) {
        if ($hook === $screen || $hook === $overview) {
            wp_enqueue_style('grit-dashboard', plugins_url('dashboard.css', PLUGIN_FILE), [], '1.0.36');
        }
        if ($hook === $overview) {
            wp_enqueue_script('grit-suite-updates', plugins_url('suite-updates.js', PLUGIN_FILE), [], '1.0.13', true);
        }
        if ($hook === $screen) {
            $tab = $_GET['tab'] ?? 'submit';
            if (in_array($tab,['submit','batch'],true) && current_user_can(CAPABILITY) &&
                !isset($_GET['send_submission']) && !review_screen_drafts()) {
                // Import reloads the page. Only the Google Docs form needs JavaScript until then.
                enqueue_doc_import();
                return;
            }
            if (in_array($tab,['submit','batch','paste','edit','library','seo','freshness'],true) && current_user_can(CAPABILITY)) {
                wp_enqueue_script('grit-library', plugins_url('library.js',PLUGIN_FILE), [], '1.0.35',true);
                wp_localize_script('grit-library','gritLibrary',['nonce'=>wp_create_nonce('grit_library')]);
            }
            if (in_array($tab, ['overview','publications','submit','batch','paste'], true) && current_user_can(CAPABILITY)) {
                wp_enqueue_script('grit-workspace', plugins_url('workspace.js', PLUGIN_FILE), [], '1.0.34',true);
                $sent = isset($_GET['send_submission']) && is_string($_GET['send_submission']) ? submission_items($_GET['send_submission']) : [];
                $config = [
                    'nonce'=>wp_create_nonce('grit_ops'), 'scope'=>get_current_blog_id() . '-' . get_current_user_id(),
                    'presets'=>saved_presets(), 'sent'=>array_column((array) $sent, 'record'),
                    'copy'=>$tab === 'paste' && isset($_GET['copy']) ? copy_routing(absint($_GET['copy'])) : null,
                ];
                wp_add_inline_script('grit-workspace', 'window.gritWorkspace = ' . wp_json_encode($config, JSON_HEX_TAG) . ';', 'before');
            }
            if (in_array($tab, ['submit','paste','batch'], true) || ($tab === 'settings' && ($_GET['section'] ?? '') === 'add-ins')) {
                wp_enqueue_script('grit-closings', plugins_url('closings.js', PLUGIN_FILE), [], '1.0.2', true);
            }
            if ($tab === 'campaigns') {
                wp_enqueue_script('grit-campaign-editor', plugins_url('campaign-editor.js', PLUGIN_FILE), [], '0.8.62', true);
                wp_enqueue_script('grit-campaigns', plugins_url('campaigns.js', PLUGIN_FILE), [], '0.8.69', true);
            }
            if (in_array($_GET['tab'] ?? 'submit', ['submit', 'batch', 'paste', 'edit', 'pending', 'drafts'], true)) {
                if ($tab !== 'edit') {
                    wp_enqueue_script('grit-body-editor', plugins_url('body-editor.js', PLUGIN_FILE), [], '1.0.11', true);
                }
                wp_enqueue_script('grit-featured-preview', plugins_url('featured-preview.js', PLUGIN_FILE), [], '1.0.11', true);
            }
            if (in_array($_GET['tab'] ?? 'submit', ['submit', 'batch', 'paste', 'edit'], true)) {
                wp_enqueue_script('grit-inline-media', plugins_url('inline-media.js', PLUGIN_FILE), [], '1.0.19', true);
            }
            if (in_array($_GET['tab'] ?? 'submit', ['submit', 'batch', 'paste'], true)) {
                wp_enqueue_script('grit-destinations', plugins_url('destinations.js', PLUGIN_FILE), [], '1.0.34', true);
            }
            if (($_GET['tab'] ?? '') === 'authors') {
                wp_enqueue_script('grit-author-create', plugins_url('author-create.js', PLUGIN_FILE), [], '1.0.35', true);
                wp_enqueue_script('grit-profile-sync', plugins_url('profile-sync.js', PLUGIN_FILE), [], '0.8.52', true);
            }
            if ($tab === 'settings' && settings_section() === 'sites') {
                wp_enqueue_script('grit-connector-settings', plugins_url('connector-settings.js', PLUGIN_FILE), [], '1.0.13', true);
            }
            if (($_GET['tab'] ?? '') === 'calendar') {
                wp_enqueue_script('grit-calendar', plugins_url('calendar.js', PLUGIN_FILE), [], '1.0.5', true);
            }
            wp_register_script('grit-embeds', plugins_url('embeds.js', PLUGIN_FILE), [], '1.0.16', true);
            if (in_array($tab, ['pending', 'drafts', 'edit'], true)) {
                wp_enqueue_script('grit-revision-tools', plugins_url('revision-tools.js', PLUGIN_FILE), ['grit-embeds'], '1.0.16', true);
            }
            if (in_array($_GET['tab'] ?? '', ['pending', 'drafts'], true)) {
                wp_enqueue_script('grit-pending', plugins_url('pending.js', PLUGIN_FILE), ['grit-revision-tools'], '1.0.34', true);
            }
            if (($_GET['tab'] ?? '') === 'publications') {
                wp_enqueue_script('grit-publications', plugins_url('publications.js', PLUGIN_FILE), [], '0.8.34', true);
            }
            if (in_array($_GET['tab'] ?? 'submit', ['submit', 'batch', 'paste', 'edit', 'pending', 'drafts'], true)) {
                wp_enqueue_script('grit-author-search', plugins_url('author-search.js', PLUGIN_FILE), [], '0.8.32', true);
            }
            if (in_array($_GET['tab'] ?? 'submit', ['submit', 'batch', 'paste'], true)) {
                enqueue_doc_import();
                wp_enqueue_script('grit-preview', plugins_url('preview.js', PLUGIN_FILE), ['grit-embeds'], '1.0.34', true);
                wp_add_inline_script('grit-preview', 'window.gritAddIns = ' . wp_json_encode(closing_choices(), JSON_HEX_TAG) . ';', 'before');
                wp_enqueue_script('grit-batch', plugins_url('batch.js', PLUGIN_FILE), ['grit-destinations', 'grit-author-search'], '1.0.34', true);
            }
        }
    });
}, 5);

add_action('admin_post_grit_checked',static function(){
    $through=absint(input('through'));
    authorize('grit_checked_'.$through);
    require_once __DIR__.'/library-notices.php';
    $single=absint(input('single'));
    if (!$through || $single>$through || (isset($_POST['single']) && !$single)) wp_die('Invalid notification.');
    $saved=check_article_notice($single ?: $through,(bool)$single);
    $tab=input('tab');
    if (!in_array($tab,['publications','calendar','pending'],true)) $tab='submit';
    if (input('refresh')==='1') {
        if (!$saved) wp_send_json_error();
        ob_start();
        article_notices($tab,true);
        wp_send_json_success(ob_get_clean());
    }
    if (!$saved) finish($tab,'Could not save your notification check.');
    wp_safe_redirect(ops_url($tab));
    exit;
});

add_action('admin_post_grit_settings', __NAMESPACE__ . '\settings');
add_action('admin_post_grit_submit', __NAMESPACE__ . '\submit');
add_action('grit_dispatch', __NAMESPACE__ . '\dispatch', 10, 2);
if (!function_exists('GritDailyArticleSearch\fields')) {
    $search_fields = __DIR__ . '/article-search.php';
    require is_readable($search_fields) ? $search_fields : dirname(__DIR__) . '/shared/article-search.php';
}
if (!function_exists('GritDailyReleaseUpdates\register')) {
    $release_updates = __DIR__ . '/release-updates.php';
    require is_readable($release_updates) ? $release_updates : dirname(__DIR__) . '/shared/release-updates.php';
}
if (!function_exists('GritDailyArticleUrls\matches_site')) {
    $url_scope = __DIR__ . '/article-url-scope.php';
    require is_readable($url_scope) ? $url_scope : dirname(__DIR__) . '/shared/article-url-scope.php';
}
\GritDailyReleaseUpdates\register(PLUGIN_FILE, 'version');

add_filter('auto_update_plugin', static function ($decision, $item) {
    return ($item->plugin ?? '') === plugin_basename(PLUGIN_FILE)
        ? (bool) get_option('grit_github_updates') : $decision;
}, 10, 2);

function authorize(string $action): void {
    if (!current_user_can(CAPABILITY)) {
        wp_die('Access denied.', '', ['response' => 403]);
    }
    check_admin_referer($action);
}

function finish(string $tab, string $message): void {
    set_transient('grit_notice_' . get_current_user_id(), $message, MINUTE_IN_SECONDS);
    wp_safe_redirect(admin_url('admin.php?page=' . PAGE . '&tab=' . $tab));
    exit;
}

require __DIR__ . '/destinations.php';
require_once __DIR__ . '/library.php';
require __DIR__ . '/destination-lookups.php';
require __DIR__ . '/authors.php';
require __DIR__ . '/connector-settings.php';
require __DIR__ . '/publications.php';
require __DIR__ . '/operations.php';
require __DIR__ . '/workspace.php';
require __DIR__ . '/settings-backup.php';
require __DIR__ . '/publication-log.php';
require __DIR__ . '/publication-email.php';
require __DIR__ . '/image-resize.php';
require __DIR__ . '/embeds.php';
require __DIR__ . '/docx.php';
require __DIR__ . '/docx-structure.php';
require __DIR__ . '/document-title.php';
require __DIR__ . '/docx-links.php';
require __DIR__ . '/batch.php';
require __DIR__ . '/preview.php';
require __DIR__ . '/spreadsheet.php';
require __DIR__ . '/campaign-tools.php';
require __DIR__ . '/campaign-history.php';
require __DIR__ . '/google-docs.php';
require __DIR__ . '/revisions.php';
require __DIR__ . '/failed-deliveries.php';
require __DIR__ . '/send-now.php';
require __DIR__ . '/paced.php';
require __DIR__ . '/edit-by-url.php';
require __DIR__ . '/pending.php';
require __DIR__ . '/post-actions.php';
require __DIR__ . '/calendar.php';
require __DIR__ . '/inline-media.php';

function settings(): void {
    authorize('grit_settings');
    $sites = sites();
    $remove = input('remove');
    if (isset($sites[$remove])) {
        invalidate_destination_lookups(site_group($sites[$remove]['url']));
        unset($sites[$remove]);
        update_option('grit_sites', $sites, false);
        finish('settings', 'Destination removed.');
    }
    $update = sanitize_key(input('update_connector'));
    if ($update !== '') {
        $site = $sites[$update] ?? null;
        if (!$site) {
            finish('settings', 'This destination account is unavailable.');
        }
        $result = update_connector_site($site);
        if (is_wp_error($result)) {
            remember_manual_connector_update(site_group($site['url']), $result);
            finish('settings', $site['label'] . ' · ' . $result->get_error_message());
        }
        $version = $result['version'] ?? '';
        finish('settings', sprintf('%s · Connector %s %s.', $site['label'], $version,
            !empty($result['updated']) ? 'installed' : 'is current'));
    }
    if (input('save_updates')) {
        update_option('grit_github_updates', input('github_updates') === '1', false);
        delete_site_transient('update_plugins');
        finish('settings', 'GitHub update preference saved.');
    }
    if (input('save_choices') || input('refresh_choices')) {
        save_choices($sites);
    }
    $url = untrailingslashit(esc_url_raw(input('url'), ['https']));
    $parts = wp_parse_url($url);
    $user = trim(input('user'));
    $label = sanitize_text_field(input('label'));
    $password = preg_replace('/\s+/', '', input('password'));
    if (!$parts || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user'], $parts['pass']) ||
        isset($parts['user']) || isset($parts['query']) || isset($parts['fragment']) || !wp_http_validate_url($url) ||
        !$label || !$user || str_contains($user, ':') || !preg_match('/^[a-zA-Z0-9]{24}$/D', $password) ||
        !function_exists('sodium_crypto_secretbox')) {
        finish('settings', 'Provide a label, public HTTPS WordPress URL, username, and WordPress Application Password. PHP Sodium is required.');
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $site = ['url' => $url, 'label' => $label, 'user' => $user, 'secret' => base64_encode(
        $nonce . sodium_crypto_secretbox($password, $nonce, hash('sha256', wp_salt('auth'), true))
    )];
    $check = request($site, 'connection');
    if (is_wp_error($check) || !isset($check['upload'], $check['publish'])) {
        finish('settings', is_wp_error($check) ? $check->get_error_message() : 'The destination connector response was invalid.');
    }
    $site['capabilities'] = $check;
    $id = hash('sha256', site_group($url) . ':' . strtolower($user));
    foreach ($sites as $existing_id => $existing) {
        if (site_group($existing['url']) === site_group($url) && strcasecmp($existing['user'], $user) === 0) {
            $id = $existing_id;
            break;
        }
    }
    invalidate_destination_lookups(site_group($url));
    $sites[$id] = $site;
    update_option('grit_sites', $sites, false);
    finish('settings', 'Destination connected.');
}

function field(string $label, string $name, string $type = 'text', bool $required = false, string $value = ''): void {
    printf('<p class="grit-field"><label><span>%s</span><input name="%s" type="%s" value="%s" %s></label></p>',
        esc_html($label), esc_attr($name), esc_attr($type), esc_attr($value), $required ? 'required' : '');
}

function screen(): void {
    if (!current_user_can(CAPABILITY)) {
        return;
    }
    $tabs = ['overview' => 'Publishing health','freshness'=>'Content freshness','seo'=>'Link health', 'submit' => 'Submit Article(s)', 'campaigns' => 'Campaigns', 'library'=>'Article Library', 'open' => 'Edit by URL', 'pending' => 'Pending', 'drafts' => 'Drafts', 'calendar' => 'Calendar', 'publications' => 'Recent Publications', 'authors' => 'Authors', 'settings' => 'Settings'];
    $requested_tab = $_GET['tab'] ?? 'submit';
    $requested_tab = $requested_tab === 'batch' ? 'submit' : $requested_tab;
    $tab = is_string($requested_tab) && (isset($tabs[$requested_tab]) || in_array($requested_tab, ['edit', 'paste', 'manage-post'], true)) ? $requested_tab : 'submit';
    $notice = get_transient('grit_notice_' . get_current_user_id());
    delete_transient('grit_notice_' . get_current_user_id());
    $active = ['paste' => 'submit', 'edit' => 'open'][$tab] ?? $tab;
    echo '<div class="wrap grit-dashboard"><header class="grit-masthead"><h1><span>Grit Daily</span> Publishing Dashboard</h1></header>';
    $groups = [
        'Submit Articles'=>['submit'],
        'Articles'=>['publications','drafts','pending','calendar','library','open'],
        'Campaigns'=>['campaigns'],
        'Maintenance'=>['overview','seo','freshness'],
        'Settings'=>['settings','authors'],
    ];
    if ($active==='manage-post') $active='publications';
    $current=[];
    $links=[];
    foreach ($groups as $name=>$items) {
        $selected=in_array($active,$items,true);
        if ($selected) {
            $current=$items;
            $section=$name;
        }
        $links[]=sprintf('<a href="%s"%s>%s</a>',esc_url(ops_url($items[0])),
            $selected?' aria-current="page"':'',esc_html($name));
    }
    echo '<nav class="grit-nav" aria-label="Publishing dashboard">'.array_shift($links).
        '<div class="grit-wide-nav">'.implode('',$links).'</div><details class="grit-pocket"><summary>Menu · '.
        esc_html($section).'</summary>'.implode('',$links).'</details></nav>';
    if ($active==='authors' || $active==='settings') {
        settings_navigation($active==='authors'?'authors':settings_section());
    } elseif (count($current)>1) {
        echo '<nav class="grit-settings-nav" aria-label="Section pages">';
        foreach ($current as $item) printf('<a href="%s"%s>%s</a>',esc_url(ops_url($item)),
            $active===$item?' aria-current="page"':'',esc_html($tabs[$item]));
        if ($section==='Maintenance') echo '<a href="'.esc_url(ops_url('library').'#index-progress').'">Indexing &amp; sync ↗</a>';
        echo '</nav>';
    }
    if ($notice) {
        echo '<div class="notice notice-info"><p>' . esc_html($notice) . '</p></div>';
    }
    if (in_array($tab,['submit','publications','calendar','pending'],true) && empty($_GET['send_submission'])) {
        require_once __DIR__.'/library-notices.php';
        article_notices($tab);
    }
    if ($tab === 'overview') {
        overview_screen();
    } elseif ($tab === 'settings') {
        settings_screen();
    } elseif ($tab === 'campaigns') {
        campaign_screen();
    } elseif ($tab === 'authors') {
        authors_screen();
    } elseif ($tab === 'pending') {
        pending_articles_screen();
    } elseif (in_array($tab,['library','freshness','seo'],true)) {
        library_screen($tab);
    } elseif ($tab === 'drafts') {
        pending_articles_screen('draft');
    } elseif ($tab === 'manage-post') {
        post_actions_screen();
    } elseif ($tab === 'calendar') {
        calendar_screen();
    } elseif ($tab === 'open') {
        edit_by_url_screen();
    } elseif ($tab === 'edit') {
        revision_screen();
    } elseif ($tab === 'paste') {
        submission_screen();
    } elseif ($tab === 'publications') {
        publications_screen();
    } else {
        batch_screen();
    }
    if (in_array($tab, ['submit', 'paste'], true)) {
        article_preview_dialog();
    }
    echo '</div>';
}

function form(string $action): void {
    echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
    wp_nonce_field($action);
}

require __DIR__ . '/dashboard-updates.php';
require __DIR__ . '/add-ins.php';

function settings_section(): string {
    $key = $_GET['section'] ?? '';
    return in_array($key, ['add-ins','spreadsheet','backup'], true) ? $key : 'sites';
}

function settings_navigation(string $section): void {
    echo '<nav class="grit-settings-nav" aria-label="Settings sections">';
    foreach (['sites'=>'Sites & updates','authors'=>'Authors','add-ins'=>'Saved add-ins','spreadsheet'=>'Spreadsheet','backup'=>'Backup & restore'] as $key=>$name) {
        printf('<a href="%s"%s>%s</a>', esc_url($key==='authors'?ops_url('authors'):add_query_arg('section', $key, ops_url('settings'))),
            $section === $key ? ' aria-current="page"' : '', esc_html($name));
    }
    echo '</nav>';
}

function settings_screen(): void {
    $section = settings_section();
    if ($section === 'add-ins') { add_in_settings(); return; }
    if ($section === 'spreadsheet') { publication_log_settings(); return; }
    if ($section === 'backup') { backup_panel(); return; }

    $installed = get_file_data(PLUGIN_FILE, ['version' => 'Version'])['version'];
    echo '<section class="grit-panel grit-updates"><h2>Dashboard <small data-dashboard-version>' . esc_html($installed) . '</small></h2>';
    if (current_user_can('update_plugins') && wp_is_file_mod_allowed('plugin_update')) {
        printf('<div class="grit-publication-actions" data-dashboard-release="%s">
            <button type="button" class="button button-primary" data-dashboard-install disabled>Update dashboard</button>
            <button type="button" class="button" data-dashboard-check>Check for updates</button>
            <span class="grit-signal" role="status"></span></div>', esc_attr(wp_create_nonce('grit_dashboard_release')));
    }
    form('grit_settings');
    echo '<label class="grit-check"><input type="checkbox" name="github_updates" value="1" ' .
        checked((bool) get_option('grit_github_updates'), true, false) . '> Enable automatic dashboard updates</label>';
    echo '<div class="grit-publication-actions">';
    echo '<button type="submit" class="button" name="save_updates" value="1">Save update preference</button></div></form></section>';
    $count = count(destination_groups(sites()));
    echo '<section class="grit-panel grit-outlets"><div class="grit-site-head"><h2>WordPress destinations <small>' . (int) $count . '</small></h2>';
    if ($count) echo '<input type="search" data-site-search aria-label="Search destinations" placeholder="Search site, URL or username…" hidden>';
    echo '</div><details id="grit-connect"' . (!$count || isset($_GET['reconnect']) ? ' open' : '') . '><summary>Connect a site</summary>';
    echo '<p>Activate Grit Daily Connector on the destination, then create an Application Password for its publishing account.</p>';
    form('grit_settings');
    $reconnect = sanitize_key($_GET['reconnect'] ?? '');
    $saved = get_user_meta(get_current_user_id(), '_grit_reconnect', true)[$reconnect] ?? [];
    if ($saved) echo '<p><strong>Check this imported URL carefully before entering a new password.</strong></p>';
    field('Site label', 'label', 'text', true, $saved['label'] ?? '');
    field('WordPress HTTPS URL', 'url', 'url', true, $saved['url'] ?? '');
    field('WordPress username', 'user', 'text', true, $saved['user'] ?? '');
    field('Application Password', 'password', 'password', true);
    submit_button('Connect site');
    echo '</form></details>';
    if ($count) destination_settings();
    echo '</section>';
}

function submission_screen(): void {
    $sites = sites();
    auto_send_panel();
    echo '<nav class="grit-methods"><a href="'.esc_url(ops_url('submit')).'">Upload files</a><a href="'.esc_url(ops_url('submit').'#google-docs').'">Google Docs</a><strong>Paste or write</strong></nav>';
    form('grit_submit');
    workspace_bar();
    echo '<div class="grit-layout"><section class="grit-panel grit-article"><h2>Article</h2>';
    field('Title (optional with a source document)', 'title');
    field('Slug', 'slug');
    echo '<div class="grit-attachments"><label><strong>Source document</strong><small>Optional · Word (.docx) or plain text (.txt). The first line becomes the title when the document supplies the article body.</small><input name="document" type="file" accept=".docx,.txt,text/plain"></label>';
    echo '<label><strong>Featured image</strong><small>JPEG, PNG, GIF or WebP · 20 MB before resizing · 5 MB afterward</small><input name="image" type="file" accept="image/jpeg,image/png,image/gif,image/webp"></label></div>';
    featured_preview();
    field('Default image caption (optional)', 'image_caption');
    echo '<p class="grit-editor-label"><label for="grit_content">Article body</label></p><p class="description">To embed media, paste a YouTube, Vimeo, Spotify or SoundCloud URL in its own paragraph.</p>';
    library_panel();
    inline_image_button('grit_content');
    wp_editor('', 'grit_content', ['default_editor' => 'tinymce', 'textarea_name' => 'content', 'media_buttons' => false, 'textarea_rows' => 14]);
    field('SEO meta description', 'meta');
    field('Tags, separated by commas', 'tags');
    add_in_picker('closing');
    echo '<p class="grit-field"><label><span>Excerpt</span><textarea name="excerpt" rows="3"></textarea></label></p>';
    echo '<button type="button" class="button" data-grit-preview>Preview article</button></section>';
    echo '<section class="grit-panel grit-routing"><h2>Destinations</h2>';
    if ($sites) {
        echo '<p>Select the outlets receiving this article, then review their publishing settings.</p>';
        destination_picker($sites, seo: true);
        echo '<div class="grit-submit">';
        publication_log_checkbox('publication_log');
        sheet_email_fields();
        submit_button('Submit article');
        echo '</div>';
    } else {
        echo '<p>Connect a WordPress destination to submit an article.</p><a class="button" href="' .
            esc_url(admin_url('admin.php?page=' . PAGE . '&tab=settings')) . '">Connect a site</a>';
    }
    echo '</section></div></form>';
}

function uploaded(string $field, int $limit): ?array {
    $file = $_FILES[$field] ?? [];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > $limit || !is_uploaded_file($file['tmp_name'])) {
        finish('submit', 'The ' . $field . ' could not be uploaded or exceeded its size limit.');
    }
    $bytes = file_get_contents($file['tmp_name']);
    if ($bytes === false || $bytes === '') {
        finish('submit', 'The ' . $field . ' is empty or unreadable.');
    }
    return ['bytes' => $bytes, 'name' => sanitize_file_name($file['name']), 'path' => $file['tmp_name']];
}

function normalize_article(string $source): string {
    $allowed = wp_kses_allowed_html('post');
    foreach ($allowed as &$attributes) {
        unset($attributes['style'], $attributes['class'], $attributes['id']);
    }
    unset($attributes);
    $allowed['a']['data-grit-outlet'] = true;
    $allowed['a']['id'] = true;
    $allowed['img']['data-grit-inline'] = true;
    $allowed['img']['data-grit-doc-image'] = true;
    return wp_kses(wpautop($source), $allowed);
}

function image_asset(?array $image) {
    $asset = null;
    if ($image) {
        $mimes = ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
        $format = wp_check_filetype_and_ext($image['path'], $image['name'], $mimes);
        if (!in_array($format['type'], $mimes, true) || wp_get_image_mime($image['path']) !== $format['type']) {
            return new \WP_Error('grit_image', 'Use a valid JPEG, PNG, GIF, or WebP image.');
        }
        $bytes = prepare_article_image($image['bytes'], $format['type']);
        if (is_wp_error($bytes)) {
            return $bytes;
        }
        $asset = ['name' => $format['proper_filename'] ?: $image['name'], 'mime' => $format['type'], 'bytes' => base64_encode($bytes)];
    }
    return $asset;
}

function title_text_key(string $text): string {
    $text = preg_replace('~<br\s*/?>~i', ' ', $text);
    $text = remove_accents(html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $text = str_replace(["'", '’', '‘', 'ʼ'], '', $text);
    $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '');
}

function strip_repeated_title(string $content, string ...$titles): string {
    if (!preg_match('~\A(?:\s|<p\b[^>]*>(?:\s|&nbsp;|<br\s*/?>)*</p>)*' .
        '(?:<!--\s*wp:(?<block>heading|paragraph)\b[^>]*-->\s*)?' .
        '<(?<tag>h[1-6]|p)\b[^>]*>(?<text>.*?)</\k<tag>\s*>~is', $content, $first) ||
        preg_match('~<(?!/?(?:a|abbr|b|br|cite|code|em|i|mark|small|span|strong|sub|sup|u)\b)~i', $first['text'])) {
        return $content;
    }
    $lead = title_text_key($first['text']);
    if ($lead === '' || !in_array($lead, array_map(__NAMESPACE__ . '\title_text_key', $titles), true)) {
        return $content;
    }
    $remaining = substr($content, strlen($first[0]));
    if (!empty($first['block'])) {
        $remaining = preg_replace('~\A\s*<!--\s*/wp:' . $first['block'] . '\s*-->~i', '', $remaining);
    }
    return ltrim($remaining);
}

function eastern_zone(): \DateTimeZone {
    static $zone;
    return $zone ??= new \DateTimeZone('America/New_York');
}

function eastern_field(string $utc): string {
    $stamp = $utc !== '' ? strtotime($utc . ' UTC') : false;
    return $stamp === false ? '' : wp_date('Y-m-d\TH:i', $stamp, eastern_zone());
}

function publication_time($date, bool $stored_utc) {
    $format = 'Y-m-d\TH:i';
    $utc = new \DateTimeZone('UTC');
    $time = is_string($date) ? \DateTimeImmutable::createFromFormat('!' . $format, $date, $stored_utc ? $utc : eastern_zone()) : false;
    if (!$time || $time->format($format) !== $date) {
        return new \WP_Error('grit_date', 'Enter a valid Eastern time. The spring daylight saving gap is unavailable.');
    }
    if (!$stored_utc) {
        // The datetime-local control cannot distinguish the two fall-back hours.
        foreach ([-HOUR_IN_SECONDS, HOUR_IN_SECONDS] as $delta) {
            if ($time->setTimestamp($time->getTimestamp() + $delta)->format($format) === $date) {
                return new \WP_Error('grit_date', 'That Eastern time occurs twice. Choose a time outside the repeated hour.');
            }
        }
    }
    return $time->setTimezone($utc);
}

function backdate_fields($date, bool $stored_utc = false) {
    $time = publication_time(is_string($date) ? $date : '', $stored_utc);
    if (is_wp_error($time)) return $time;
    if ($time->getTimestamp() >= time()) return new \WP_Error('grit_date', 'Choose a valid past time for backdating.');
    return ['status'=>'publish', 'date_gmt'=>$time->format('Y-m-d\TH:i:s')];
}

function status_fields(string $status, $date, bool $stored_utc = false) {
    if (!in_array($status, ['draft', 'pending', 'future', 'publish'], true)) {
        return new \WP_Error('grit_job', 'Choose a valid destination status.');
    }
    $post = ['status' => $status];
    if ($status === 'future') {
        $date = is_string($date) ? $date : '';
        $time = publication_time($date, $stored_utc);
        if (is_wp_error($time)) return $time;
        if ($time->getTimestamp() <= time() + MINUTE_IN_SECONDS) {
            return new \WP_Error('grit_job', 'Scheduled posts need a valid Eastern time more than one minute in the future.');
        }
        $post['date_gmt'] = $time->format('Y-m-d\TH:i:s');
    }
    return $post;
}

function delivery_job(array $site, array $fields, string $title, string $content, string $excerpt = '', string $initial_slug = '', string $closing = '', bool $stored_utc = false) {
    $status = is_string($fields['status'] ?? null) ? $fields['status'] : '';
    if ($status === 'backdate') {
        $timing = backdate_fields($fields['date'] ?? '', $stored_utc);
    } else {
        $timing = status_fields($status, $fields['date'] ?? '', $stored_utc);
    }
    if (is_wp_error($timing)) {
        return $timing;
    }
    $override = sanitize_text_field($fields['title'] ?? '');
    $content = strip_repeated_title($content, $title, $override);
    if (str_contains($content,'data-grit-outlet')) $content = library_scope_links($content,site_group($site['url']));
    if (trim(wp_strip_all_tags($content)) === '' && !preg_match('~<(?:img|video|audio|iframe)\b~i', $content)) {
        return new \WP_Error('grit_job', 'Add article content after the title.');
    }
    $post = [
        'title' => $override ?: $title,
        'content' => $content . $closing,
        'excerpt' => sanitize_textarea_field($excerpt),
    ] + $timing;
    $slug = sanitize_title($fields['slug'] ?? '') ?: sanitize_title($initial_slug);
    if ($slug) {
        $post['slug'] = $slug;
    }
    $author = $fields['author'] ?? '';
    if ($author !== '') {
        if (!is_string($author) || !preg_match('/^[1-9]\d*$/D', $author)) {
            return new \WP_Error('grit_job', 'Choose a valid destination author.');
        }
        $post['author'] = (int) $author;
    }
    foreach ((array) ($fields['categories'] ?? []) as $category) {
        if (!is_string($category) || $category === '') {
            continue;
        }
        if (preg_match('/^[1-9]\d*$/D', $category)) {
            $post['categories'][] = (int) $category;
        } elseif (str_starts_with($category, 'name:')) {
            $post['category_names'][] = sanitize_text_field(substr($category, 5));
        }
    }
    $tags = $fields['tags'] ?? '';
    if (is_string($tags) && $tags !== '') {
        $post['tag_names'] = comma_names($tags);
    }
    $meta = sanitize_text_field($fields['meta'] ?? '');
    if ($meta !== '') {
        $post['seo_description'] = $meta;
    }
    $search = \GritDailyArticleSearch\fields($fields);
    if (is_wp_error($search)) {
        return $search;
    }
    return ['label' => $site['label'], 'key' => wp_generate_uuid4(), 'post' => $post + $search, 'state' => 'Queued', 'detail' => ''];
}

function submit(): void {
    authorize('grit_submit');
    $email = submitted_sheet_email('paste');
    $title = sanitize_text_field(input('title'));
    $raw = input('content');
    if (strlen($raw) > MB_IN_BYTES) {
        finish('paste', 'Keep the article body under 1 MB.');
    }
    $document = uploaded('document', SOURCE_DOCUMENT_LIMIT);
    $source = $raw;
    $document_title = '';
    $image_count = 0;
    if ($document) {
        $extension = strtolower(pathinfo($document['name'], PATHINFO_EXTENSION));
        if ($extension === 'docx') {
            $doc = read_docx($document['path'], capture_captions: true);
            if (is_wp_error($doc)) {
                finish('paste', $doc->get_error_message());
            }
            [$document_title, $source] = split_word_article($doc['body']);
            $image_count = count($doc['assets']);
        } elseif ($extension !== 'txt' || strlen($document['bytes']) > MB_IN_BYTES ||
            str_contains($document['bytes'], chr(0)) || !preg_match('//u', $document['bytes'])) {
            finish('paste', 'Upload a Word (.docx) or UTF-8 text (.txt) document. Text files can be up to 1 MB.');
        } elseif (trim($raw) === '') {
            [$document_title, $source] = split_text_article($document['bytes']);
        }
    }
    $title = $title ?: $document_title;
    if ($title === '') {
        finish('paste', 'Enter a title or upload a document with a headline on its first line.');
    }
    $content = normalize_article(mark_inline_images($source));
    if (trim(wp_strip_all_tags($content)) === '') {
        finish('paste', 'Enter an article body or upload a text document.');
    }
    $asset = image_asset(uploaded('image', SOURCE_IMAGE_LIMIT));
    if (is_wp_error($asset)) {
        finish('paste', $asset->get_error_message());
    }

    if (!$asset && !$image_count) {
        finish('paste', 'Add an embedded document image or upload a featured image before submitting.');
    }
    $caption = sanitize_text_field(input('image_caption'));
    $replacement_caption = sanitize_text_field(input('replacement_caption')) ?: $caption;
    if ($asset && $replacement_caption !== '') {
        $asset['caption'] = $replacement_caption;
    }

    $jobs = [];
    $selection = isset($_POST['destination']) && is_array($_POST['destination']) ? wp_unslash($_POST['destination']) : [];
    $sites = sites();
    foreach (destination_groups($sites) as $group => $accounts) {
        $fields = $selection[$group] ?? [];
        $id = is_array($fields) && is_string($fields['account'] ?? null) ? $fields['account'] : '';
        if ($id === '') {
            continue;
        }
        if (!isset($accounts[$id])) {
            finish('paste', 'Choose a connected account for each destination.');
        }
        $fields = article_destination_defaults($fields, ['meta' => input('meta'), 'tags' => input('tags')]);
        $job = delivery_job($accounts[$id], $fields, $title, $content, input('excerpt'), input('slug'), article_closing(input('closing')));
        if (is_wp_error($job)) {
            finish('paste', $job->get_error_message());
        }
        $refs = destination_inline_refs($content, $id);
        if (is_wp_error($refs)) {
            finish('paste', $refs->get_error_message());
        }
        if ($refs) {
            $job['inline_refs'] = $refs;
        }
        if ($image_count) {
            $job['document_media'] = true;
            $job['image_captions'] = batch_image_captions(wp_unslash($_POST['image_captions'] ?? []));
            $job['image_title'] = $title;
        }
        if ($caption !== '' && ($image_count || $refs)) {
            $job['image_caption'] = $caption;
        }
        $job['publication_log'] = log_submissions() && input('publication_log') === '1';
        if ($document) $job['origin'] = hash('sha256', $document['bytes']);
        $jobs[$id] = $job;
    }
    if (!$jobs) {
        finish('paste', 'Select at least one destination.');
    }
    $record = wp_insert_post([
        'post_type' => 'grit_submission',
        'post_status' => 'private',
        'post_title' => wp_slash($title),
        'post_author' => get_current_user_id(),
    ], true);
    if (is_wp_error($record)) {
        finish('paste', 'The submission could not be saved.');
    }
    $source = ['paste' => base64_encode($raw), 'document' => $document ? [
        'name' => $document['name'], 'bytes' => base64_encode($document['bytes']), 'images' => $image_count, 'docx_layout' => 5, 'docx_captions' => true,
    ] : null];
    if (!add_post_meta($record, '_grit_source', $source, true) ||
        ($asset && !add_post_meta($record, '_grit_image', $asset, true)) ||
        !add_post_meta($record, '_grit_deliveries', array_keys($jobs), true)) {
        finish('paste', 'The submission could not be stored. No destinations were queued.');
    }
    $token = wp_generate_uuid4();
    foreach ($jobs as $id => $job) {
        $job = paced_job($job, $token);
        if (!add_post_meta($record, '_grit_job_' . $id, wp_slash($job), true)) {
            finish('paste', 'A delivery record could not be saved. No destinations were queued.');
        }
    }
    $sending = [];
    foreach ($jobs as $id => $job) {
        $sending[] = ['record' => $record, 'destination' => $id];
        $group = site_group($sites[$id]['url']);
        remember_outlet_author($group, $selection[$group]);
    }
    $notice = sprintf('Submission saved. Sending %d deliveries one at a time. Follow the results in Submission progress.', count($jobs));
    if ($image_count) {
        $notice .= sprintf(' Found %d embedded Word image(s).', $image_count);
    }
    $notice .= queue_sheet_email($email, $token, $sending);
    finish(start_submission($sending, $token), $notice);
}

function dispatch(int $record, string $id): bool {
    $finished = run_locked_delivery($record, $id, __NAMESPACE__ . '\dispatch_queued_post');
    if (!$finished && doing_action('grit_dispatch') && queued_delivery_type($record, $id) === 'job') {
        wp_schedule_single_event(time() + 30, 'grit_dispatch', [$record, $id]);
    }
    return $finished;
}

function dispatch_queued_post(int $record, string $id, bool $controlled = false): void {
    $meta = '_grit_job_' . $id;
    $job = get_post_meta($record, $meta, true);
    if (!is_array($job)) return;
    if ($controlled) {
        // The site lock is held. Never expose a campaign retry to cron or Send all.
        $state = campaign_result($job);
        $waiting = !empty($job['progress_token']) && $job['state'] === 'Waiting' && empty($job['remote_id']) && !empty($job['key']);
        if (!$waiting && !$state['release'] && !$state['retry']) return;
        unset($job['error'], $job['failure_step'], $job['timing_ms']);
        // Paced submissions share the connector recovery protocol, not campaign membership.
        if (empty($job['progress_token'])) $job['campaign'] = true;
        else unset($job['campaign']);
    } elseif ($job['state'] !== 'Queued') {
        return;
    }
    $started = hrtime(true);
    $timings = [];
    $site = sites()[$id] ?? null;
    $image = $job['replacement_image'] ?? get_post_meta($record, '_grit_image', true);
    $needs_caption_support = !empty($job['inline_credits']) || !empty($job['image_caption']) || !empty($image['caption']);
    $needs_search = isset($job['post']['indexing']) || isset($job['post']['canonical_url']);
    $checking = hrtime(true);
    $backdate = ($job['post']['status'] ?? '') === 'publish' && !empty($job['post']['date_gmt']);
    $capabilities = $site && ($backdate || $needs_search || !empty($job['post']['tag_names']) || !empty($job['post']['category_names']) || !empty($job['post']['seo_description']) || !empty($job['document_media']) || $needs_caption_support) ?
        destination_capabilities($site) : null;
    if ($capabilities !== null) {
        $timings['connection'] = delivery_elapsed_ms($checking);
    }
    if ($capabilities !== null && (is_wp_error($capabilities) ||
        ((!empty($job['post']['tag_names']) || !empty($job['post']['category_names'])) && empty($capabilities['named_terms'])))) {
        $job['state'] = 'Needs review';
        $job['failure_step'] = 'connection';
        $job['detail'] = is_wp_error($capabilities) ? $capabilities->get_error_message() : 'Update the destination connector to use named categories or tags.';
        save_delivery_attempt($record, $meta, $job, $timings, $started);
        return;
    }
    if ($backdate && empty($capabilities['backdate'])) {
        $job['state'] = 'Needs review';
        $job['failure_step'] = 'connection';
        $job['detail'] = 'Update the Connector to 0.8.56 or later to preserve the backdate.';
        save_delivery_attempt($record, $meta, $job, $timings, $started);
        return;
    }
    if ($needs_search && empty($capabilities['search_directives'])) {
        $job['state'] = 'Needs review';
        $job['failure_step'] = 'connection';
        $job['detail'] = 'Update the destination Connector to 0.8.21 to set indexing or canonical URLs.';
        save_delivery_attempt($record, $meta, $job, $timings, $started);
        return;
    }
    if (!empty($job['post']['seo_description']) && empty($capabilities['seo_description'])) {
        $job['state'] = 'Needs review';
        $job['failure_step'] = 'connection';
        $job['detail'] = 'A meta description requires an updated connector with Yoast SEO or Rank Math on the destination.';
        save_delivery_attempt($record, $meta, $job, $timings, $started);
        return;
    }
    if (($needs_caption_support && empty($capabilities['image_captions'])) ||
        (!empty($job['inline_credits']) && empty($capabilities['inline_credits']))) {
        $job['state'] = 'Needs review';
        $job['failure_step'] = 'connection';
        $job['detail'] = 'Update the destination Connector to send image captions.';
        save_delivery_attempt($record, $meta, $job, $timings, $started);
        return;
    }
    $preparing = hrtime(true);
    $payload = ['post' => $job['post'], 'image' => $image ?: null];
    if (!empty($job['inline_refs'])) {
        $payload['inline_refs'] = $job['inline_refs'];
        if (!empty($job['inline_credits'])) $payload['inline_credits'] = $job['inline_credits'];
        if (!empty($job['image_caption'])) {
            $payload['inline_caption'] = $job['image_caption'];
        }
    }
    if (!empty($job['document_media']) && $site) {
        $media = !empty($capabilities['document_media']) ?
            document_media_for_delivery($record, $job['post']['content'], (bool) $image,
                $job['image_title'] ?? '', $job['image_caption'] ?? '', $job['image_captions'] ?? []) :
            new \WP_Error('grit_docx_image', 'Update the destination Connector to 0.7.0 to send embedded Word images.');
        if (!is_wp_error($media) && empty($capabilities['image_captions']) && array_filter(array_column($media['assets'], 'caption'))) {
            $media = new \WP_Error('grit_image_caption', 'Update the destination Connector to send Word image captions.');
        }
        if (is_wp_error($media)) {
            $job['state'] = 'Needs review';
            $job['failure_step'] = 'prepare_images';
            $job['detail'] = $media->get_error_message();
            $timings['prepare'] = delivery_elapsed_ms($preparing);
            save_delivery_attempt($record, $meta, $job, $timings, $started);
            return;
        }
        if ($media['assets']) {
            $payload['document_media'] = $media;
        }
    }
    $timings['prepare'] = delivery_elapsed_ms($preparing);
    $sending = hrtime(true);
    $result = $site ? request($site, 'deliver/' . $job['key'], $payload, query: $controlled ? ['campaign' => 1] : [], timeout: isset($payload['document_media']) ? 120 : 25) :
        new \WP_Error('grit_missing', 'Destination was removed.');
    if ($site) {
        $timings['request'] = delivery_elapsed_ms($sending);
    }
    $confirming = hrtime(true);
    if (is_wp_error($result) || empty($result['id'])) {
        $job['state'] = 'Needs review';
        $job['error'] = is_wp_error($result) ? $result->get_error_code() : 'grit_uncertain';
        $job['failure_step'] = delivery_failure_step($result, 'confirm');
        $job['detail'] = is_wp_error($result) ? $result->get_error_message() : 'Destination did not confirm a post ID.';
    } else {
        $job['state'] = 'Delivered';
        unset($job['replacement_image'], $job['failure_step']);
        $job = record_remote_post($job, $site, $result);
        library_published($site,$job,$result);
    }
    $timings['confirm'] = delivery_elapsed_ms($confirming);
    save_delivery_attempt($record, $meta, $job, $timings, $started);
}

register_deactivation_hook(PLUGIN_FILE, static function () {
    wp_clear_scheduled_hook('grit_library_tick');
    wp_clear_scheduled_hook('grit_verify_tick');
    wp_clear_scheduled_hook('grit_repair_tick');
    delete_option('grit_repair_run');
    delete_option('grit_repair_targets');
    delete_option('grit_verify_run');
    delete_option('grit_library_enabled');
    wp_clear_scheduled_hook('grit_housekeeping');
    wp_clear_scheduled_hook('grit_backfill');
});
