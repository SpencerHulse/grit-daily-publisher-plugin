<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const SHEET_COLUMNS = ['Draft', 'Outlet', 'Title', 'Publication Date', 'Slug', 'Meta Description', 'Tags', 'Category', 'Photo Credit'];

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
                if ($sheet->query('s:f', $cell)->length || $cell->getAttribute('t') === 'e') {
                    throw new \InvalidArgumentException("Row $number contains a formula or cell error. Paste values only.");
                }
                $type = $cell->getAttribute('t');
                $value = $sheet->evaluate('string(' . ($type === 'inlineStr' ? 's:is' : 's:v') . ')', $cell);
                if ($type === 's') {
                    $value = $strings[(int) $value] ?? '';
                }
                if (trim($value) === '') {
                    continue;
                }
                if (!preg_match('/^([A-Z])[0-9]+$/D', $cell->getAttribute('r'), $match)) {
                    throw new \InvalidArgumentException('Keep all columns within A–Z.');
                }
                $col = ord($match[1]) - 65;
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

function sheet_rows(string $path, string $extension): array {
    if ($extension === 'xlsx') {
        $rows = sheet_xlsx($path);
    } elseif ($extension === 'csv') {
        $handle = fopen($path, 'rb');
        $rows = [];
        $number = 0;
        while (($values = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            ++$number;
            $cells = array_filter(array_map('trim', array_map('strval', $values)), 'strlen');
            if ($cells) {
                $rows[$number] = $cells;
            }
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
    if (!in_array('Draft', $headers, true) || array_diff($headers, SHEET_COLUMNS) || count(array_unique($headers)) !== count($headers)) {
        throw new \InvalidArgumentException('Row 1 must include Draft. Use only the listed labels, once each. Unexpected labels: ' . implode(', ', array_diff($headers, SHEET_COLUMNS)));
    }
    if (!$rows || count($rows) > 500) {
        throw new \InvalidArgumentException('Include 1–500 articles.');
    }
    $seen = [];
    foreach ($rows as $number => $cells) {
        if (array_diff_key($cells, $headers)) {
            throw new \InvalidArgumentException("Row $number has data without a column label.");
        }
        $row = array_fill_keys(SHEET_COLUMNS, '');
        foreach ($cells as $col => $value) {
            if (!preg_match('//u', $value) || strlen($value) > 4096) {
                throw new \InvalidArgumentException("Check encoding and field length on row $number.");
            }
            $row[$headers[$col]] = $value;
        }
        $share = google_doc_share($row['Draft']);
        if (!$share || strtolower(wp_parse_url($row['Draft'], PHP_URL_HOST)) !== 'docs.google.com') {
            throw new \InvalidArgumentException("Row $number needs a Google Docs URL in Draft.");
        }
        if (isset($seen[$share['id']])) {
            throw new \InvalidArgumentException("Duplicate Google Doc on row $number. Combine outlets with commas.");
        }
        $seen[$share['id']] = true;
        try {
            sheet_timing($row['Publication Date'], $number);
        } catch (\InvalidArgumentException $error) {
            $row['blocked'] = $error->getMessage();
        }
        $rows[$number] = $row;
    }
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

function sheet_mapping(array $row, array $sites, array $choices): array {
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
        if ($category !== '') {
            $saved = $choices[$group] ?? [];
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
    $fields['sheet_category'] = $category;
    $fields['sheet_warnings'] = implode(' · ', $warnings);
    $fields['selected'] = $warnings ? '0' : '1';
    return $fields;
}

add_action('admin_post_grit_sheet_upload', static function () {
    authorize('grit_sheet_upload');
    $file = batch_upload('sheet', 0, 2 * MB_IN_BYTES);
    if (!is_array($file)) finish('campaigns', 'Choose an XLSX or CSV file up to 2 MB.');
    try {
        $rows = sheet_rows($file['path'], strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)));
    } catch (\InvalidArgumentException $error) {
        finish('campaigns', $error->getMessage());
    }
    $sheet = ['id' => wp_generate_uuid4(), 'name' => $file['name'], 'rows' => $rows];
    if (!update_user_meta(get_current_user_id(), '_grit_sheet', wp_slash($sheet))) {
        finish('campaigns', 'Could not save the spreadsheet.');
    }
    finish('campaigns', count($rows) . ' rows loaded. Nothing has been submitted.');
});

function sheet_known_documents(): array {
    global $wpdb;
    return $wpdb->get_results("SELECT m.meta_value, p.post_status FROM {$wpdb->postmeta} m
        INNER JOIN {$wpdb->posts} p ON p.ID=m.post_id WHERE m.meta_key='_grit_google_document'
        AND p.post_type='grit_submission' AND p.post_status IN ('draft','private')", OBJECT_K);
}

function sheet_signature(array $fields): string {
    return hash('sha256', wp_json_encode($fields));
}

function campaign_screen(): void {
    $sites = sites();
    $choices = saved_choices();
    $sheet = get_user_meta(get_current_user_id(), '_grit_sheet', true);
    echo '<section class="grit-panel"><h2>Import a spreadsheet</h2>';
    echo '<p>Use one XLSX worksheet or a UTF-8 CSV. Only <strong>Draft</strong> is required. Use the Google Docs share URL as the cell value and allow downloads.</p>';
    printf('<p><a href="%s" download>Download CSV template</a></p>', esc_url(plugins_url('campaign-template.csv', __FILE__)));
    echo '<p><code>' . esc_html(implode(' · ', SHEET_COLUMNS)) . '</code></p>';
    echo '<p>Separate outlet labels and tags with commas. Match one category by name. Use YYYY-MM-DD for 8 a.m. Eastern on past or future days. Today and blank dates publish immediately when queued.</p>';
    echo '<details><summary>Connected outlet labels</summary><ul>';
    foreach ($sites as $site) {
        echo '<li><strong>' . esc_html($site['label']) . '</strong> · ' . esc_html($site['url'] . ' · ' . $site['user']) . '</li>';
    }
    echo '</ul></details>';
    form('grit_sheet_upload');
    echo '<p><input type="file" required name="sheet[0]" accept=".xlsx,.csv"> <button class="button">Load spreadsheet</button></p>
        <small>Up to 500 articles · 2 MB. Loading a file replaces your current list. Imported drafts and deliveries stay in place.</small></form></section>';
    if (!$sheet) return;
    $known = sheet_known_documents();
    $slots = BATCH_LIMIT - count(batch_drafts());
    printf('<section class="grit-panel" data-grit-sheet="%s" data-nonce="%s" data-slots="%d"><h2>%s · %d articles</h2>',
        esc_attr($sheet['id']), esc_attr(wp_create_nonce('grit_sheet_row')), $slots, esc_html($sheet['name']), count($sheet['rows']));
    $blocked = count(array_column($sheet['rows'], 'blocked'));
    $blank = count(array_filter($sheet['rows'], static fn($item) => $item['Publication Date'] === ''));
    printf('<p><strong>%d blank dates</strong> will publish immediately if queued. <strong>%d invalid dates</strong> are blocked until corrected in the file.</p>', $blank, $blocked);
    echo '<p>Review opens selected documents in Submit Article(s). Queue sends matching rows directly to the delivery queue using the connected account. Keep this page open during import. Return here to resume.</p>';
    echo '<div class="grit-sheet-actions"><button class="button" data-review>Import for review (' . $slots . ' spaces)</button>
        <button class="button button-primary" data-queue>Queue selected</button> <button class="button" data-stop hidden>Stop after this row</button>
        <a href="' . esc_url(admin_url('admin.php?page=' . PAGE)) . '">Open review</a><span role="status"></span></div>';
    echo '<div style="overflow:auto;max-height:62vh"><table class="widefat striped"><thead><tr>
        <th><input type="checkbox" data-all aria-label="Select all ready rows"></th><th>Row</th><th>Article</th><th>Outlet</th><th>Publication (ET)</th><th>Category</th><th>Import status</th></tr></thead><tbody>';
    foreach ($sheet['rows'] as $number => $row) {
        if (isset($row['blocked'])) {
            printf('<tr><td>—</td><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                $number, esc_html($row['Title']), esc_html($row['Outlet']), esc_html($row['Publication Date']),
                esc_html($row['Category']), esc_html($row['blocked']));
            continue;
        }
        $fields = sheet_mapping($row, $sites, $choices);
        $hash = hash('sha256', google_doc_share($row['Draft'])['id']);
        $state = $known[$hash]->post_status ?? '';
        $timing = $fields['sheet_timing']['status'];
        $date = $timing === 'publish' ? 'Publish now' : ($timing === 'future' ? 'Schedule' : 'Backdate') . ' · ' . $row['Publication Date'] . ' 08:00';
        $notice = $state ? ($state === 'draft' ? 'Already in review' : 'Already submitted') : ($fields['sheet_warnings'] ?: 'Ready to import');
        printf('<tr><td><input type="checkbox" aria-label="Select row %d" value="%d" data-signature="%s" data-ready="%d"%s></td><td>%d</td>
            <td><a target="_blank" rel="noopener noreferrer" href="%s">%s</a></td><td>%s</td><td>%s</td><td>%s</td><td data-result>%s</td></tr>',
            $number, $number, esc_attr(sheet_signature($fields)), !$fields['sheet_warnings'], disabled((bool) $state, true, false),
            $number, esc_url($row['Draft']), esc_html($row['Title'] ?: 'Open Google Doc'), esc_html($row['Outlet'] ?: 'None'),
            esc_html($date), esc_html($row['Category'] ?: 'None'), esc_html($notice));
    }
    echo '</tbody></table></div></section>';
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
    $fields = sheet_mapping($row, $sites, saved_choices());
    if (sheet_signature($fields) !== input('signature')) wp_send_json_error('Settings changed. Reload before importing.');
    if ($queue && $fields['sheet_warnings']) wp_send_json_error('Import this row for review first.');
    $share = google_doc_share($row['Draft']);
    if (!$queue && count(batch_drafts()) >= BATCH_LIMIT) wp_send_json_error('Finish the current review batch first.');
    $bytes = download_google_doc($share);
    if (is_wp_error($bytes)) wp_send_json_error($bytes->get_error_message());
    $id = store_google_document($share, $bytes, false, $fields, $queue);
    if (is_wp_error($id) || !$id) wp_send_json_error(is_wp_error($id) ? $id->get_error_message() : 'Could not import.');
    if (!$queue) wp_send_json_success('In review');
    $record = get_post($id);
    $fields = get_post_meta($id, '_grit_batch_review', true);
    if (!$record || !is_array($fields)) wp_send_json_error('Could not verify this article. Reload and check review.');
    $fields['body'] = $record->post_content;
    unset($_FILES['images']);
    $result = batch_queue_article($record, $fields, $sites);
    if (is_wp_error($result)) wp_send_json_error('Saved in review · ' . $result->get_error_message());
    wp_send_json_success($result['failed'] ? 'Submitted · check Recent Publications for failures' : 'Queued · ' . $result['queued']);
});
