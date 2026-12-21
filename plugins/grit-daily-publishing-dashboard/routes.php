<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

register_rest_route('grit-publications/v1', '/rows', [
    'methods' => 'POST',
    'permission_callback' => static function (\WP_REST_Request $request) {
        $sheet = get_option('grit_log_sheet', []);
        return !empty($sheet['hash']) && hash_equals($sheet['hash'], hash('sha256', (string) $request->get_header('X-Grit-Log-Key')));
    },
    'callback' => static function (\WP_REST_Request $request) {
        require_once __DIR__ . '/runtime.php';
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
