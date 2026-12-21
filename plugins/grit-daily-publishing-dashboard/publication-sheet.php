<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

function publication_log_settings(): void {
    $sheet = get_option('grit_log_sheet', []);
    echo '<section id="grit-log-settings" class="grit-panel" style="margin-bottom:16px"><h2>Publication spreadsheet</h2>
        <p>One row per live article and outlet. Includes title, outlet, author, publication date (ET), live link and source. Campaigns are excluded.</p>';
    form('grit_log_settings');
    printf('<label class="grit-check"><input type="checkbox" name="enabled" value="1" %s> Log regular submissions and allow spreadsheet sync</label>', checked(log_submissions(), true, false));
    echo '<button class="button">Save preference</button></form>';
    form('grit_log_csv');
    echo '<p><button class="button">Download publication CSV</button></p></form>';
    if (log_submissions()) {
        form('grit_recover_rows');
        echo '<details><summary>Missing regular submissions from 0.8.70 or 0.8.71?</summary>
            <p>After Overview finishes indexing, restore missing opted-in rows in groups of 25. This can release waiting email notifications after the next sync. Review pending emails first.</p>
            <button class="button">Recover missing spreadsheet rows</button></details></form>';
    }
    if ($sheet) {
        $last = (int) get_option('grit_log_last_read');
        printf('<p><a href="https://docs.google.com/spreadsheets/d/%s/edit" target="_blank" rel="noopener">Open Google Sheet ↗</a> · %s</p>',
            esc_attr($sheet['id']), esc_html(!log_submissions() ? 'Sync paused' : ($last ? 'Last data request ' . wp_date('M j, Y g:i a T', $last) : 'Waiting for the first request from Google')));
        echo get_option('grit_log_confirmed') ? '<p>Google Sheets confirmed a sync. Submission emails are available.</p>' :
            '<p>For email notifications, install the latest setup script in your private project and run <strong>install</strong> again.</p>';
        form('grit_log_settings');
        echo '<button class="button" name="disconnect" value="1">Revoke spreadsheet access</button></form>';
    }
    echo '<details class="grit-destination-options"><summary>Connect Google Sheets</summary>
        <p>Use a private spreadsheet. People with access to it can see the entire log, including Google Doc links. Use a separate tab for your own edits.</p>
        <ol><li>Paste your Google Sheets URL below and download the setup script. Keep it private. It contains a read-only key for this log. Downloading a new script revokes the old key.</li>
        <li>Open <a target="_blank" rel="noopener" href="https://script.google.com/home/projects/create">a new private Google Apps Script project ↗</a>. Replace the sample code with the contents of the downloaded text file and save.</li>
        <li>Select <strong>install</strong>, click Run and authorize it. It creates a dedicated tab and refreshes it every five minutes. Keep the script project private. No web app deployment is needed.</li></ol>';
    form('grit_log_connect');
    field('Google Sheets URL', 'spreadsheet', 'url', true, $sheet ? 'https://docs.google.com/spreadsheets/d/' . $sheet['id'] . '/edit' : '');
    echo '<button class="button">Download private setup script</button></form></details></section>';
}

add_action('admin_post_grit_log_settings', static function () {
    authorize('grit_log_settings');
    if (input('disconnect') === '1') {
        delete_option('grit_log_sheet');
        delete_option('grit_log_confirmed');
        delete_option('grit_log_ack_at');
        delete_option('grit_log_last_read');
        finish('settings', 'Access revoked. Remove the trigger in Apps Script. Existing spreadsheet rows were left in place.');
    }
    update_option('grit_log_submissions', input('enabled') === '1' ? '1' : '0', false);
    finish('settings', log_submissions() ? 'Publication logging enabled.' : 'Logging and sync paused. Existing rows are preserved.');
});

add_action('admin_post_grit_log_connect', static function () {
    authorize('grit_log_connect');
    if (!log_submissions()) finish('settings', 'Enable publication logging before connecting Google Sheets.');
    if (!preg_match('~^https://docs\.google\.com/spreadsheets/(?:u/\d+/)?d/([a-zA-Z0-9_-]{10,200})(?:[/?#]|$)~D', trim(input('spreadsheet')), $matches)) {
        finish('settings', 'Enter a Google Sheets URL.');
    }
    $endpoint = rest_url('grit-publications/v1/rows');
    if (wp_parse_url($endpoint, PHP_URL_SCHEME) !== 'https') finish('settings', 'Google Sheets requires an HTTPS dashboard URL.');
    $token = bin2hex(random_bytes(32));
    $config = ['url' => $endpoint, 'key' => $token, 'sheet' => $matches[1]];
    $script = file_get_contents(__DIR__ . '/publication-sync.js');
    if (!$script || !update_option('grit_log_sheet', ['id' => $matches[1], 'hash' => hash('sha256', $token)], false)) {
        finish('settings', 'Could not prepare the private setup script.');
    }
    delete_option('grit_log_last_read');
    delete_option('grit_log_confirmed');
    delete_option('grit_log_ack_at');
    nocache_headers();
    header('Content-Type: text/plain; charset=UTF-8');
    header('Content-Disposition: attachment; filename="grit-private-setup.txt"');
    echo 'const GRIT = ' . wp_json_encode($config) . ";\n" . $script;
    exit;
});

add_action('rest_api_init', static function () {
    register_rest_route('grit-publications/v1', '/rows', [
        'methods' => 'POST',
        'permission_callback' => static function (\WP_REST_Request $request) {
            $sheet = get_option('grit_log_sheet', []);
            return !empty($sheet['hash']) && hash_equals($sheet['hash'], hash('sha256', (string) $request->get_header('X-Grit-Log-Key')));
        },
        'callback' => static function (\WP_REST_Request $request) {
            $data = ['rows' => null];
            if (log_submissions()) {
                $rows = publication_log_rows();
                $receipt = sheet_receipt($rows, get_option('grit_log_sheet'));
                $ack = $request->get_header('X-Grit-Receipt');
                if ($ack !== null) {
                    if (!hash_equals($receipt, $ack)) return new \WP_Error('grit_changed', 'Rows changed. Sync again.', ['status' => 409]);
                    update_option('grit_log_confirmed', $receipt, false);
                    update_option('grit_log_ack_at', time(), false);
                    schedule_sheet_emails();
                } else {
                    $data['rows'] = $rows;
                    if (get_option('grit_log_confirmed') !== $receipt) $data['receipt'] = $receipt;
                }
            }
            $response = new \WP_REST_Response($data);
            $response->header('Cache-Control', 'private, no-store');
            update_option('grit_log_last_read', time(), false);
            return $response;
        },
    ]);
});
