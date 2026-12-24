<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const SHEET_COLUMNS = ['Draft', 'Outlet', 'Author', 'Title', 'Publication Date', 'Slug', 'Meta Description', 'Tags', 'Category', 'Photo Credit'];

// Read cell values only. Never evaluate formulas, load external references or unpack files to disk.
function sheet_xml(\ZipArchive $zip, string $path): \DOMXPath {
    $limit = 6 * MB_IN_BYTES;
    $bytes = $zip->getFromName($path, $limit + 1);
    $xml = new \DOMDocument();
    if (!$bytes || strlen($bytes) > $limit || str_contains($bytes, "\0") || stripos($bytes, '<!DOCTYPE') !== false ||
        !@$xml->loadXML($bytes, LIBXML_NONET) || $xml->doctype) {
        throw new \InvalidArgumentException('Cannot read this workbook. Export a plain XLSX or CSV.');
    }
    $xpath = new \DOMXPath($xml);
    $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    return $xpath;
}

function sheet_xlsx(string $path): array {
    if (!class_exists('ZipArchive') || !class_exists('DOMDocument')) {
        throw new \InvalidArgumentException('XLSX requires PHP Zip and DOM. Use CSV instead.');
    }
    $zip = new \ZipArchive();
    if ($zip->open($path) !== true) {
        throw new \InvalidArgumentException('Invalid XLSX workbook.');
    }
    try {
        $book = sheet_xml($zip, 'xl/workbook.xml');
        if ($book->query('//s:sheet')->length !== 1 || in_array($book->evaluate('string(//s:workbookPr/@date1904)'), ['1','true'], true)) {
            throw new \InvalidArgumentException('Use one worksheet and standard Excel dates, or export the desired sheet as CSV.');
        }
        $strings = [];
        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            foreach (sheet_xml($zip, 'xl/sharedStrings.xml')->query('//s:si') as $item) {
                $strings[] = $item->textContent;
            }
        }
        $dateStyles = [];
        if ($zip->locateName('xl/styles.xml') !== false) {
            $styles = sheet_xml($zip, 'xl/styles.xml');
            $dateFormats = array_fill_keys([14, 15, 16, 17, 22], true);
            foreach ($styles->query('//s:numFmts/s:numFmt') as $format) {
                if (preg_match('/[yd]/i', $format->getAttribute('formatCode'))) {
                    $dateFormats[(int) $format->getAttribute('numFmtId')] = true;
                }
            }
            foreach ($styles->query('//s:cellXfs/s:xf') as $index => $style) {
                if (isset($dateFormats[(int) $style->getAttribute('numFmtId')])) $dateStyles[$index] = true;
            }
        }
        $sheet = sheet_xml($zip, 'xl/worksheets/sheet1.xml');
        $rows = [];
        foreach ($sheet->query('//s:sheetData/s:row') as $row) {
            $number = (int) $row->getAttribute('r');
            $cells = [];
            foreach ($sheet->query('s:c', $row) as $cell) {
                if (!preg_match('/^([A-Z]{1,3})[0-9]+$/D', $cell->getAttribute('r'), $match)) {
                    throw new \InvalidArgumentException('Invalid Excel cell reference.');
                }
                $col = -1;
                foreach (str_split($match[1]) as $letter) {
                    $col = ($col + 1) * 26 + ord($letter) - 65;
                }
                if ($number !== 1 && !in_array($rows[1][$col] ?? '', SHEET_COLUMNS, true)) continue;
                if ($sheet->query('s:f', $cell)->length || $cell->getAttribute('t') === 'e') {
                    if ($number === 1) throw new \InvalidArgumentException('Use plain column labels.');
                    $cells[$col] = null;
                    continue;
                }
                $type = $cell->getAttribute('t');
                $value = $sheet->evaluate('string(' . ($type === 'inlineStr' ? 's:is' : 's:v') . ')', $cell);
                if ($type === 's') {
                    $value = $strings[(int) $value] ?? '';
                }
                if (trim($value) === '') {
                    continue;
                }
                if (($rows[1][$col] ?? '') === 'Publication Date' && in_array($type, ['', 'n'], true)
                    && isset($dateStyles[(int) $cell->getAttribute('s')]) && ctype_digit($value) && (int) $value > 60 && (int) $value <= 2958465) {
                    $value = gmdate('Y-m-d', ((int) $value - 25569) * DAY_IN_SECONDS);
                }
                $cells[$col] = trim($value);
            }
            if ($cells) {
                $rows[$number] = $cells;
            }
        }
        return $rows;
    } finally {
        $zip->close();
    }
}

function sheet_rows(string $path, string $extension, ?array &$ignored = null): array {
    if ($extension === 'xlsx') {
        $rows = sheet_xlsx($path);
    } elseif ($extension === 'csv') {
        $handle = fopen($path, 'rb');
        $rows = [];
        if (fread($handle, 3) !== "\xEF\xBB\xBF") rewind($handle);
        $number = 0;
        while (($values = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            ++$number;
            $cells = array_filter(array_map('trim', array_map('strval', $values)), 'strlen');
            if ($number > 1) {
                $cells = array_intersect_key($cells, array_intersect($rows[1] ?? [], SHEET_COLUMNS));
            }
            if ($cells) $rows[$number] = $cells;
            if (count($rows) > 501) break;
        }
        fclose($handle);
    } else {
        throw new \InvalidArgumentException('Upload an XLSX or UTF-8 CSV file.');
    }
    $headers = $rows[1] ?? [];
    unset($rows[1]);
    if (isset($headers[0])) {
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
    }
    $ignored = array_values(array_diff($headers, SHEET_COLUMNS));
    $headers = array_intersect($headers, SHEET_COLUMNS);
    if (!in_array('Draft', $headers, true) || count(array_unique($headers)) !== count($headers)) {
        throw new \InvalidArgumentException('Include Draft in row 1 and use each recognized label only once.');
    }
    if (!$rows || count($rows) > 500) {
        throw new \InvalidArgumentException('Include 1–500 articles.');
    }
    foreach ($rows as $number => $cells) {
        $row = array_fill_keys(SHEET_COLUMNS, '');
        $issues = [];
        foreach (array_intersect_key($cells, $headers) as $col => $value) {
            if ($value === null || !preg_match('//u', $value) || strlen($value) > 4096) {
                $issues[] = $headers[$col] . ' needs plain UTF-8 text up to 4096 bytes';
                continue;
            }
            $row[$headers[$col]] = $value;
        }
        if ($issues) $row['cell_errors'] = $issues;
        $rows[$number] = $row;
    }
    return validate_campaign_rows($rows);
}

function validate_campaign_rows(array $rows): array {
    $seen = [];
    foreach ($rows as $number => &$row) {
        $issues = $row['cell_errors'] ?? [];
        unset($row['blocked']);
        $share = google_doc_share($row['Draft']);
        if (!$share || strtolower(wp_parse_url($row['Draft'], PHP_URL_HOST)) !== 'docs.google.com') {
            $issues[] = 'Missing or invalid Google Docs URL';
        } elseif (isset($seen[$share['id']])) {
            $first = $seen[$share['id']];
            $issues[] = "Duplicate of row $first. Combine outlets on one row";
            $rows[$first]['blocked'] ??= "Duplicate Google Doc on row $number. Combine outlets on one row";
        } else {
            $seen[$share['id']] = $number;
        }
        try {
            sheet_timing($row['Publication Date'], $number);
        } catch (\InvalidArgumentException $error) {
            $issues[] = $error->getMessage();
        }
        if ($issues) $row['blocked'] = implode(' · ', $issues);
    }
    unset($row);
    return $rows;
}

function sheet_timing(string $date, int $number): array {
    $zone = new \DateTimeZone('America/New_York');
    $today = (new \DateTimeImmutable('today', $zone))->format('Y-m-d');
    if ($date === '' || $date === $today) {
        return ['status' => 'publish', 'date' => ''];
    }
    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
    if (!$day || $day->format('Y-m-d') !== $date || $date < '1900-01-01') {
        throw new \InvalidArgumentException("Row $number needs one Publication Date in YYYY-MM-DD format, or a blank for publish now.");
    }
    return ['status' => $date < $today ? 'backdate' : 'future',
        'date' => $day->setTime(8, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i')];
}

function sheet_author(string $name, array $saved): array {
    if ($name === '') return [];
    $library = $saved['library'] ?? [];
    if (!empty($library['truncated'])) return ['warning' => 'Refresh the outlet directory or select the author manually.'];
    $authors = ($library['authors'] ?? []) + ($saved['authors'] ?? []);
    $normalize = static function (string $text): string {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    };
    $key = $normalize($name);
    $matches = [];
    foreach ($authors as $id => $author) {
        if ((int) $id < 1) continue;
        $aliases = $library['aliases'][$id] ?? [];
        $aliases[] = $author;
        if (isset($saved['authors'][$id])) $aliases[] = $saved['authors'][$id];
        foreach ($aliases as $alias) {
            if ($key !== '' && $normalize($alias) === $key) {
                $matches[$id] = $author;
                break;
            }
        }
    }
    if (count($matches) !== 1) {
        return ['warning' => $matches ? 'Multiple authors named ' . $name : 'Author not found: ' . $name];
    }
    return ['author' => (string) array_key_first($matches), 'author_label' => reset($matches)];
}

function sheet_mapping(array $row, array $sites, array $choices, array $checks = []): array {
    $timing = sheet_timing($row['Publication Date'], 0);
    $fields = ['title' => sanitize_text_field($row['Title']), 'slug' => sanitize_title($row['Slug']),
        'meta' => sanitize_text_field($row['Meta Description']), 'tags' => sanitize_text_field($row['Tags']),
        'image_caption' => sanitize_text_field($row['Photo Credit']), 'destinations' => []];
    $warnings = [];
    $labels = [];
    foreach ($sites as $id => $site) {
        $labels[$site['label']][] = $id;
    }
    $category = $row['Category'];
    foreach (array_unique(array_map('trim', explode(',', $row['Outlet']))) as $label) {
        if ($label === '' || count($labels[$label] ?? []) !== 1) {
            $warnings[] = $label === '' ? 'Choose an outlet' : "Unknown or ambiguous outlet ($label)";
            continue;
        }
        $account = $labels[$label][0];
        $group = site_group($sites[$account]['url']);
        if (isset($fields['destinations'][$group])) {
            $warnings[] = 'Multiple accounts for one outlet';
            continue;
        }
        $options = $timing + ['account' => (string) $account, 'include' => '1'];
        $saved = $choices[$group] ?? [];
        if (isset($row['manual'][$account])) {
            $override = campaign_override($row['manual'][$account], $saved);
            if (isset($override['warning'])) $warnings[] = $label . ' · ' . $override['warning'];
            else $options += $override;
            $fields['destinations'][$group] = $options;
            continue;
        }
        $replacement = $row['replacements'][$account] ?? [];
        if ($replacement) {
            $override = campaign_override($replacement, $saved);
            if (isset($override['warning'])) $warnings[] = $label . ' · ' . $override['warning'];
            else $options += $override;
        }
        $author = isset($replacement['author']) ? [] : (($row['Author'] ?? '') !== '' && isset($checks[$group])
            ? ['warning' => 'Author lookup pending for ' . $row['Author']]
            : sheet_author($row['Author'] ?? '', $saved));
        if (isset($author['warning'])) {
            $warnings[] = $label . ' · ' . $author['warning'];
        } else {
            $options += $author;
        }
        if ($category !== '' && !isset($replacement['category'])) {
            $categories = $saved['library']['categories'] ?? [];
            foreach ($saved['categories'] ?? [] as $name) {
                if (!in_array($name, $categories, true)) $categories['name:' . $name] = $name;
            }
            $matches = array_keys($categories, $category, true);
            if (count($matches) === 1) {
                $options['categories'] = [(string) $matches[0]];
            } else {
                $warnings[] = "$label · category left unselected";
            }
        }
        $fields['destinations'][$group] = $options;
    }
    $fields['sheet_timing'] = $timing;
    $fields['sheet_doc'] = hash('sha256', $row['Draft']);
    $fields['sheet_author'] = isset($row['manual']) ? '' : ($row['Author'] ?? '');
    $fields['sheet_category'] = isset($row['manual']) ? '' : $category;
    $fields['sheet_warnings'] = implode(' · ', $warnings);
    $fields['selected'] = $warnings ? '0' : '1';
    return $fields;
}

add_action('admin_post_grit_sheet_upload', static function () {
    authorize('grit_sheet_upload');
    $file = batch_upload('sheet', 0, 2 * MB_IN_BYTES);
    if (!is_array($file)) finish('campaigns', 'Choose an XLSX or CSV file up to 2 MB.');
    try {
        $rows = sheet_rows($file['path'], strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)), $ignored);
    } catch (\InvalidArgumentException $error) {
        finish('campaigns', $error->getMessage());
    }
    $sheet = ['id' => wp_generate_uuid4(), 'name' => $file['name'], 'rows' => $rows, 'ignored' => $ignored];
    $sites = sites();
    foreach ($rows as $row) {
        if (empty($row['blocked']) && ($row['Author'] !== '' || $row['Category'] !== '')) {
            $labels = array_map('trim', explode(',', $row['Outlet']));
            foreach ($sites as $id => $site) {
                if (in_array($site['label'], $labels, true)) {
                    $sheet['checks'][site_group($site['url'])] = (string) $id;
                }
            }
        }
    }
    $previous = get_user_meta(get_current_user_id(), '_grit_sheet', true);
    if ($previous && !archive_campaign($previous)) finish('campaigns', 'Could not save the previous report. Your current spreadsheet is unchanged.');
    if (!update_user_meta(get_current_user_id(), '_grit_sheet', wp_slash($sheet), $previous)) {
        finish('campaigns', 'Could not save the spreadsheet.');
    }
    finish('campaigns', count($rows) . ' rows loaded. Nothing has been submitted.');
});

add_action('wp_ajax_grit_sheet_names', static function () {
    if (!current_user_can(CAPABILITY)) wp_send_json_error('Administrator access required.', 403);
    check_ajax_referer('grit_sheet_row', 'nonce');
    $user = get_current_user_id();
    $sheet = get_user_meta($user, '_grit_sheet', true);
    $group = input('group');
    $site = sites()[$sheet['checks'][$group] ?? ''] ?? null;
    if (!$site || $sheet['id'] !== input('sheet') || site_group($site['url']) !== $group) {
        wp_send_json_error('Spreadsheet or outlet changed. Reload the page.');
    }
    $library = fetch_outlet_library($site, ['authors', 'categories']);
    if (is_wp_error($library)) wp_send_json_error($site['label'] . ' · ' . $library->get_error_message());
    if (empty($library['profile_names'])) {
        wp_send_json_error($site['label'] . ' · Check the connection and update Connector to 0.8.59 or later.');
    }
    $all = saved_choices();
    $all[$group]['library'] = $library;
    update_option('grit_destination_choices', $all, false);
    if ((saved_choices()[$group]['library'] ?? null) !== $library) wp_send_json_error('Could not save author names.');
    $updated = $sheet;
    unset($updated['checks'][$group]);
    if (!update_user_meta($user, '_grit_sheet', wp_slash($updated), $sheet)) wp_send_json_error('List changed. Reload the page.');
    wp_send_json_success();
});

function sheet_known_documents(): array {
    global $wpdb;
    return $wpdb->get_results("SELECT m.meta_value, p.ID, p.post_author, p.post_status FROM {$wpdb->postmeta} m
        INNER JOIN {$wpdb->posts} p ON p.ID=m.post_id WHERE m.meta_key='_grit_google_document'
        AND p.post_type='grit_submission' AND p.post_status IN ('draft','private')", OBJECT_K);
}

function sheet_signature(array $fields): string {
    return hash('sha256', wp_json_encode($fields));
}

function campaign_guide(array $sites): void {
    $help = [
        'Draft' => 'Required. Paste the Google Docs URL as the cell value. Allow viewing and downloads.',
        'Outlet' => 'Copy exact labels below. Separate multiple outlets with commas. Leave blank to choose during review.',
        'Author' => 'Use a nickname, full first and last name, or display name. Matching ignores case and extra spaces. Blank uses the connected account. Ambiguous names require review.',
        'Title' => 'Overrides the document headline.',
        'Publication Date' => 'YYYY-MM-DD or an Excel date. Past and future dates use 8 a.m. Eastern. Today and blank dates publish now.',
        'Slug' => 'Optional URL slug. Defaults to the article title.',
        'Meta Description' => 'SEO description for supported outlets.',
        'Tags' => 'Separate names with commas.',
        'Category' => 'One exact category name. Unmatched categories stay unselected for review.',
        'Photo Credit' => 'Default caption for images without a credit.',
    ];
    echo '<dialog id="grit-sheet-guide" aria-labelledby="grit-guide-title"><form method="dialog"><button class="button" autofocus>Close</button></form>
        <h2 id="grit-guide-title">Campaign import guide</h2><p>Use these labels in row 1, in any order. Extra columns are ignored. Use plain values in recognized columns.</p>
        <h3>Connected outlets</h3>';
    if (!$sites) echo '<p>Connect an outlet in Settings first.</p>';
    echo '<div class="grit-guide-outlets">';
    foreach ($sites as $site) {
        printf('<div><strong>%s</strong><br>%s · %s</div>', esc_html($site['label']), esc_html($site['url']), esc_html($site['user']));
    }
    echo '</div><h3>Accepted column labels</h3><dl>';
    foreach (SHEET_COLUMNS as $label) {
        printf('<dt>%s</dt><dd>%s</dd>', esc_html($label), esc_html($help[$label]));
    }
    echo '</dl></dialog>';
}

function campaign_table_rows(array $sheet, array $sites, array $choices, array $known, array $deliveries): array {
    $counts = ['ready' => 0, 'review' => 0, 'blocked' => 0, 'existing' => 0, 'failed' => 0, 'live' => 0];
    $blank = 0;
    $table = '';
    $accounts = [];
    foreach ($sites as $id => $site) $accounts[$site['label']] = $id;
    foreach ($sheet['rows'] as $number => $row) {
        $author = $row['Author'] ?? '';
        $category = $row['Category'];
        if (!empty($row['replacements'])) {
            $byline = $terms = [];
            foreach (array_unique(array_map('trim', explode(',', $row['Outlet']))) as $label) {
                $account = $accounts[$label] ?? null;
                $pick = $row['replacements'][$account] ?? [];
                [$names, $categories] = $pick ? campaign_choices($choices[site_group($sites[$account]['url'])] ?? [], false) : [[], []];
                $byline[] = $names[$pick['author'] ?? ''] ?? $author;
                $terms[] = $categories[$pick['category'] ?? ''] ?? $category;
            }
            $author = implode(' / ', array_unique($byline));
            $category = implode(' / ', array_unique($terms));
        }
        $date = $row['Publication Date'];
        $title = esc_html($row['Title'] ?: 'Google Doc');
        $box = '—';
        $fields = [];
        $record = campaign_record($row, $known);
        $actions = '';
        if (!$record || ($record->post_status === 'draft' && (int) $record->post_author === get_current_user_id())) {
            $actions = sprintf('<a class="button button-small" data-fix aria-haspopup="dialog" href="%s">Edit row</a>', esc_url(campaign_url($number)));
        }
        if (isset($row['blocked'])) {
            $kind = 'blocked';
            $notice = $row['blocked'];
        } else {
            $fields = sheet_mapping($row, $sites, $choices, $sheet['checks'] ?? []);
            $state = $record->post_status ?? '';
            $kind = $state ? 'existing' : ($fields['sheet_warnings'] ? 'review' : 'ready');
            if (!$state && $date === '') ++$blank;
            $timing = $fields['sheet_timing']['status'];
            $date = $timing === 'publish' ? 'Publish now' : ($timing === 'future' ? 'Schedule' : 'Backdate') . ' · ' . $date . ' 08:00';
            $notice = $state ? ($state === 'draft' ? 'Already in review' : 'Already submitted') : ($fields['sheet_warnings'] ?: 'Ready to import');
            $title = sprintf('<a target="_blank" rel="noopener noreferrer" href="%s">%s</a>', esc_url($row['Draft']), $title);
            $box = sprintf('<input type="checkbox" aria-label="Select row %d" value="%d" data-blank="%d" data-signature="%s" data-ready="%d"%s>',
                $number, $number, !$state && $row['Publication Date'] === '', esc_attr(sheet_signature($fields)), $kind === 'ready', disabled((bool) $state, true, false));
        }
        if (!empty($deliveries[$record->ID ?? 0])) {
            $items = $deliveries[$record->ID];
            $notice = '';
            $actions = '';
            $kind = 'live';
            foreach ($items as $account => $result) {
                $actions .= campaign_result_html($record->ID, $account, $result);
                if ($result['issue']) $kind = 'failed';
                elseif (!$result['link'] && $kind !== 'failed') $kind = 'existing';
            }
            $title = esc_html(reset($items)['title'] ?: $row['Title']);
        } elseif ($record && $record->post_status === 'draft' && (!empty($row['import_error']) || !empty($fields['sheet_warnings']))) {
            $kind = 'review';
            $notice = $row['import_error'] ?? $fields['sheet_warnings'];
        } elseif (!$record && !empty($row['import_error'])) {
            $kind = 'failed';
            $notice = $row['import_error'] . ' · Select to retry import.';
        }
        if (in_array($kind, ['blocked', 'review', 'failed'], true) && str_contains($actions, 'data-fix')) {
            $actions = str_replace('>Edit row<', '>Resolve<', $actions);
            $notice = sprintf('<button type="button" class="button-link grit-fix-message" data-fix aria-haspopup="dialog">%s</button>', esc_html($notice));
        } else {
            $notice = esc_html($notice);
        }
        ++$counts[$kind];
        $table .= sprintf('<tr id="campaign-row-%d" data-row="%d" data-kind="%s"><td>%s</td><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td data-result>%s %s</td></tr>',
            $number, $number, $kind, $box, $number, $title, esc_html($row['Outlet'] ?: 'None'), esc_html($author ?: 'Connected account'),
            esc_html($date), esc_html($category ?: 'None'), $notice, $actions);
    }
    return [$table, $counts, $blank];
}

function campaign_screen(): void {
    $sites = sites();
    $choices = saved_choices();
    $sheet = get_user_meta(get_current_user_id(), '_grit_sheet', true);
    if ($sheet && !empty($_GET['fix'])) {
        campaign_editor($sheet, absint($_GET['fix']), $sites, $choices);
        return;
    }
    if ($sheet) echo '<details class="grit-optional"><summary>Start a new campaign</summary>';
    echo '<section class="grit-panel"><div class="grit-sheet-actions"><h2>Import a spreadsheet</h2>';
    if (!$sheet) echo '<button type="button" class="button" data-sheet-guide aria-haspopup="dialog">Column guide &amp; connected outlets</button>';
    printf('<a href="%s" download>Download CSV template</a></div>', esc_url(plugins_url('campaign-template.csv', __FILE__)));
    echo '<p>Use one XLSX worksheet or a UTF-8 CSV. Only <strong>Draft</strong> is required. Use the Google Docs share URL as the cell value and allow downloads.</p>';
    form('grit_sheet_upload');
    echo '<p><input type="file" required name="sheet[0]" accept=".xlsx,.csv"> <button class="button">Load and check spreadsheet</button></p>
        <small>Up to 500 articles · 2 MB. Loading a file replaces your current list. Imported drafts and deliveries stay in place.</small></form></section>';
    if ($sheet) {
        echo '</details><div class="grit-sheet-actions"><h2>Current campaign</h2>
            <button class="button" type="button" data-sheet-guide aria-haspopup="dialog">Column guide &amp; connected outlets</button></div>';
    }
    campaign_guide($sites);
    $known = sheet_known_documents();
    $deliveries = $sheet ? campaign_deliveries($sheet, $known) : [];
    if ($sheet && !archive_campaign($sheet, $known, $deliveries)) echo '<p role="alert">Could not save campaign report. Reload to retry.</p>';
    printf('<div data-history="%s" data-nonce="%s">', esc_url(plugins_url('campaign-report.js?ver=0.8.69', __FILE__)), esc_attr(wp_create_nonce('grit_sheet_row')));
    campaign_history_panel();
    echo '</div>';
    if (!$sheet) return;
    // Recheck directories left incomplete by earlier versions, without a new upload.
    $pending = $sheet;
    foreach ($sites as $id => $site) {
        $group = site_group($site['url']);
        if (empty($choices[$group]['library']['truncated'])) continue;
        foreach ($sheet['rows'] as $row) {
            if (!empty($row['Author']) && !isset($row['manual']) && in_array($site['label'], array_map('trim', explode(',', $row['Outlet'])), true)) {
                $pending['checks'][$group] = (string) $id;
                break;
            }
        }
    }
    if ($pending !== $sheet && update_user_meta(get_current_user_id(), '_grit_sheet', wp_slash($pending), $sheet)) $sheet = $pending;
    if (!empty($sheet['checks'])) {
        printf('<section class="grit-panel" data-check-names="%s" data-sheet="%s" data-nonce="%s"><p role="status">Checking authors and categories…</p><ul></ul></section>',
            esc_attr(wp_json_encode(array_keys($sheet['checks']))), esc_attr($sheet['id']), esc_attr(wp_create_nonce('grit_sheet_row')));
    }
    echo '<dialog class="grit-fix-dialog" aria-label="Resolve campaign row"><button type="button" class="button" data-close-fix>Close</button><strong data-fix-progress role="status"></strong><p data-fix-error role="alert" hidden></p><div data-fix-body></div></dialog>';
    $slots = BATCH_LIMIT - count(batch_drafts());
    printf('<section class="grit-panel" data-grit-sheet="%s" data-nonce="%s" data-slots="%d"><h2>%s · %d articles</h2>',
        esc_attr($sheet['id']), esc_attr(wp_create_nonce('grit_sheet_row')), $slots, esc_html($sheet['name']), count($sheet['rows']));
    [$table, $counts, $blank] = campaign_table_rows($sheet, $sites, $choices, $known, $deliveries);
    echo '<div class="grit-sheet-summary">';
    foreach (['ready' => 'Ready to import', 'review' => 'Needs review', 'blocked' => 'Blocked', 'existing' => 'In progress / imported', 'failed' => 'Needs attention', 'live' => 'Live on all outlets'] as $key => $label) {
        printf('<div><strong data-total="%s">%d</strong>%s</div>', $key, $counts[$key], $label);
    }
    echo '</div>';
    printf('<p><strong><span data-problems>%d</span> rows with issues</strong> · <span data-blank-count>%d</span> blank dates will publish immediately if queued. Checks use saved outlet data. Google Docs access and images are checked during import.</p>', $counts['review'] + $counts['blocked'] + $counts['failed'], $blank);
    if (!empty($sheet['ignored'])) {
        echo '<p><strong>Ignored columns</strong> · ' . esc_html(implode(', ', $sheet['ignored'])) . '</p>';
    }
    echo '<p>Use Edit row to correct settings without reuploading. Reload after queueing, then refresh outlet statuses before exporting. The CSV lists each destination separately and leaves unconfirmed links blank. The PDF includes confirmed published and scheduled placements. Completed campaigns are saved automatically.</p>';
    echo '<p>Import for review opens drafts in Submit Article(s). Submit selected waits for each outlet to confirm publication or scheduling. Keep this tab open. Resume waiting sends prepared outlets only. Retry failed deliveries skips submitted posts.</p>';
    echo '<div class="grit-sheet-actions">';
    form('grit_campaign_csv');
    printf('<input type="hidden" name="sheet" value="%s"><button class="button">Download results CSV</button></form>', esc_attr($sheet['id']));
    printf('<button type="button" class="button" data-report="%s">Download PDF report</button>', esc_url(plugins_url("campaign-report.js?ver=0.8.69", __FILE__)));
    echo '<button type="button" class="button button-primary" data-guide-fixes hidden>Resolve issues</button>
        <button class="button" data-reload>Reload campaign</button>
        <button class="button" data-run="refresh">Refresh outlet statuses</button>
        <button class="button" data-run="release">Resume waiting</button>
        <button class="button" data-run="retry">Retry failed deliveries</button></div>';
    echo '<div class="grit-sheet-actions"><button class="button" data-review>Import for review (' . $slots . ' spaces)</button>
        <button class="button button-primary" data-queue>Submit selected</button> <button class="button" data-stop hidden>Stop after current step</button>
        <a href="' . esc_url(admin_url('admin.php?page=' . PAGE)) . '">Open review</a><span role="status"></span>
        <label><input type="checkbox" data-issues> Only rows with issues</label></div>';
    echo '<dialog data-decision aria-label="Campaign paused" class="grit-fix-dialog"><h2>Campaign paused</h2>
        <p data-reason></p><form method="dialog"><button value="stop" class="button">Stop</button>
        <button value="skip" class="button">Move on</button> <button value="retry" class="button button-primary">Retry</button></form></dialog>';
    echo '<div style="overflow:auto;max-height:62vh"><table class="widefat striped"><thead><tr>
        <th><input type="checkbox" data-all aria-label="Select all ready rows"></th><th>Row</th><th>Article</th><th>Outlet</th><th>Author</th><th>Publication (ET)</th><th>Category</th><th>Import status</th></tr></thead><tbody>' . $table . '</tbody></table></div></section>';
}

add_action('wp_ajax_grit_sheet_row', static function () {
    if (!current_user_can(CAPABILITY)) wp_send_json_error('Administrator access required.', 403);
    check_ajax_referer('grit_sheet_row', 'nonce');
    $sheet = get_user_meta(get_current_user_id(), '_grit_sheet', true);
    $row = $sheet['rows'][absint(input('row'))] ?? null;
    if (!$row || $sheet['id'] !== input('sheet')) wp_send_json_error('Spreadsheet changed. Reload this page.');
    if (isset($row['blocked'])) wp_send_json_error($row['blocked']);
    $queue = input('mode') === 'queue';
    $sites = sites();
    $fields = sheet_mapping($row, $sites, saved_choices(), $sheet['checks'] ?? []);
    if (sheet_signature($fields) !== input('signature')) wp_send_json_error('Settings changed. Reload before importing.');
    if ($queue && $fields['sheet_warnings']) wp_send_json_error('Import this row for review first.');
    $share = google_doc_share($row['Draft']);
    if (!$queue && count(batch_drafts()) >= BATCH_LIMIT) wp_send_json_error('Finish the current review batch first.');
    if (campaign_record($row, sheet_known_documents())) wp_send_json_error('Already imported. Reload to see existing deliveries.');
    $bytes = download_google_doc($share);
    $fail = static function (string $message, bool $transient = false) use ($sheet) {
        $updated = $sheet;
        $updated['rows'][absint(input('row'))]['import_error'] = sanitize_text_field($message);
        update_user_meta(get_current_user_id(), '_grit_sheet', wp_slash($updated), $sheet);
        wp_send_json_error($transient ? ['retry' => true, 'message' => $message] : $message);
    };
    if (is_wp_error($bytes)) $fail($bytes->get_error_message(), $bytes->get_error_code() === 'grit_google_network');
    $id = store_google_document($share, $bytes, false, $fields, $queue);
    if (is_wp_error($id) || !$id) $fail(is_wp_error($id) ? $id->get_error_message() : 'Could not import.');
    if (!$queue) wp_send_json_success('In review');
    $record = get_post($id);
    $fields = get_post_meta($id, '_grit_batch_review', true);
    if (!$record || !is_array($fields)) wp_send_json_error('Could not verify this article. Reload and check review.');
    $fields['body'] = $record->post_content;
    unset($_FILES['images']);
    $result = batch_queue_article($record, $fields, $sites, true);
    if (is_wp_error($result)) $fail('Saved in review · ' . $result->get_error_message());
    $html = '';
    foreach ($result['sending'] as $target) {
        $account = $target['destination'];
        $job = delivery_job_for($id, $account);
        if (!$job) wp_send_json_error('Reload to verify saved deliveries.');
        $html .= campaign_result_html($id, $account, campaign_result($job));
    }
    wp_send_json_success(['html' => $html]);
});
