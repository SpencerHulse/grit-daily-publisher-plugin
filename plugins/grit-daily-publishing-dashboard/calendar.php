<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

add_action('wp_ajax_grit_calendar_outlet', __NAMESPACE__ . '\calendar_outlet_ajax');

function calendar_url(string $month, array $filters): string {
    return add_query_arg(['page' => PAGE, 'tab' => 'calendar', 'month' => $month] + $filters, admin_url('admin.php'));
}

function calendar_month($selected): \DateTimeImmutable {
    $timezone = eastern_zone();
    return is_string($selected) && preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $selected)
        ? new \DateTimeImmutable($selected . '-01', $timezone) : new \DateTimeImmutable('first day of this month midnight', $timezone);
}

function calendar_outlet_ajax(): void {
    if (!current_user_can(CAPABILITY)) {
        wp_send_json_error('Administrator access is required.', 403);
    }
    check_ajax_referer('grit_calendar_outlet', 'nonce');
    $sites = sites();
    $site = default_outlet_accounts($sites)[sanitize_key(input('outlet'))] ?? null;
    if (!$site) {
        wp_send_json_error('This outlet is unavailable.', 404);
    }
    $destination = (string) array_search($site, $sites, true);
    $month = calendar_month(input('month'));
    $page = max(1, absint(input('posts_page')));
    $total = 0;
    // Core's before/after parameters use the outlet's local post date.
    // Fetch a wider range, then select the exact Eastern month.
    $posts = request($site, 'posts', query: [
        'status' => 'future', 'context' => 'edit', 'per_page' => 100, 'page' => $page,
        'after' => $month->modify('-2 days')->format('Y-m-d\TH:i:s'),
        'before' => $month->modify('+1 month +2 days')->format('Y-m-d\TH:i:s'),
        'orderby' => 'id', 'order' => 'asc', '_fields' => 'id,title,date_gmt',
    ], namespace: 'wp/v2', timeout: 12, total_pages: $total);
    if (is_wp_error($posts) || !array_is_list($posts)) {
        wp_send_json_error(is_wp_error($posts) ? $posts->get_error_message() : 'The outlet did not return a list of scheduled posts.');
    }
    $events = [];
    foreach ($posts as $post) {
        $id = absint($post['id'] ?? 0);
        $date = !empty($post['date_gmt']) ? strtotime($post['date_gmt'] . ' UTC') : false;
        if (!$id || !$date || wp_date('Y-m', $date, eastern_zone()) !== $month->format('Y-m')) {
            continue;
        }
        $events[] = [
            'manage' => post_actions_url($destination, $id),
            'id' => $id, 'day' => (int) wp_date('j', $date, eastern_zone()), 'time' => wp_date('g:i a T', $date, eastern_zone()), 'stamp' => $date,
            'title' => sanitize_text_field($post['title']['raw'] ?? '') ?: 'Post #' . $id,
            'url' => esc_url_raw(add_query_arg(['post' => $id, 'action' => 'edit'], trailingslashit($site['url']) . 'wp-admin/post.php'), ['https', 'http']),
        ];
    }
    wp_send_json_success(['events' => $events, 'next' => $page < $total ? $page + 1 : 0]);
}

function calendar_screen(): void {
    $timezone = eastern_zone();
    $today = new \DateTimeImmutable('today', $timezone);
    $month = calendar_month($_GET['month'] ?? '');
    $outlets = default_outlet_accounts(sites());
    $filtered = ($_GET['filter_outlets'] ?? '') === '1';
    $requested = is_array($_GET['outlets'] ?? null) ? wp_unslash($_GET['outlets']) : [];
    $selected = $filtered ? array_intersect(array_keys($outlets), array_filter($requested, 'is_string')) : array_keys($outlets);
    $filters = $filtered ? ['filter_outlets' => '1', 'outlets' => array_values($selected)] : [];
    printf('<section class="grit-panel grit-calendar" aria-labelledby="grit-calendar-title">
        <header class="grit-calendar-header"><div><h2 id="grit-calendar-title">%s</h2><p>Scheduled WordPress posts · Eastern time</p></div>
        <nav class="grit-publication-actions" aria-label="Calendar months"><a class="button" href="%s">Previous month</a>
        <a class="button" href="%s">This month</a><a class="button" href="%s">Next month</a></nav></header>',
        esc_html(wp_date('F Y', $month->getTimestamp(), $timezone)),
        esc_url(calendar_url($month->modify('-1 month')->format('Y-m'), $filters)),
        esc_url(calendar_url($today->format('Y-m'), $filters)),
        esc_url(calendar_url($month->modify('+1 month')->format('Y-m'), $filters)));
    printf('<form method="get" action="%s"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="calendar">
        <input type="hidden" name="month" value="%s"><input type="hidden" name="filter_outlets" value="1"><details>
        <summary>Filter outlets (%d of %d selected)</summary><fieldset><legend class="screen-reader-text">Outlets</legend><div class="grit-outlet-grid">',
        esc_url(admin_url('admin.php')), esc_attr(PAGE), esc_attr($month->format('Y-m')), count($selected), count($outlets));
    foreach ($outlets as $group => $site) {
        printf('<label><input type="checkbox" name="outlets[]" value="%s" data-grit-calendar-outlet%s><span>%s</span></label>',
            esc_attr($group), checked(in_array($group, $selected, true), true, false), esc_html($site['label']));
    }
    printf('</div></fieldset><div class="grit-publication-actions"><button type="submit" class="button button-primary">Apply outlet filter</button>
        <a class="button" href="%s">Show all outlets</a></div></details></form>', esc_url(calendar_url($month->format('Y-m'), [])));
    if (!$outlets || !$selected) {
        echo $outlets ? '<p>Select at least one outlet to see scheduled posts.</p></section>' :
            '<p>Connect a WordPress outlet in Settings to see scheduled posts.</p></section>';
        return;
    }
    printf('<div data-grit-calendar data-month="%s" data-nonce="%s"><p class="grit-signal" role="status" data-grit-calendar-status>Loading scheduled posts…</p>
        <ul data-grit-calendar-errors></ul>', esc_attr($month->format('Y-m')), esc_attr(wp_create_nonce('grit_calendar_outlet')));
    echo '<noscript><p>Enable JavaScript to load outlet schedules.</p></noscript>';
    echo '<div class="grit-calendar-grid">';
    $week_start = (int) get_option('start_of_week', 0);
    $sunday = new \DateTimeImmutable('2024-01-07', $timezone);
    for ($index = 0; $index < 7; $index++) {
        printf('<div class="grit-calendar-weekday" aria-hidden="true">%s</div>',
            esc_html(wp_date('D', $sunday->modify('+' . (($week_start + $index) % 7) . ' days')->getTimestamp(), $timezone)));
    }
    $offset = ((int) $month->format('w') - $week_start + 7) % 7;
    for ($day = 1; $day <= (int) $month->format('t'); $day++) {
        $date = $month->setDate((int) $month->format('Y'), (int) $month->format('n'), $day);
        printf('<section class="grit-calendar-day grit-calendar-day-empty" data-day="%d"%s><h3><time datetime="%s"%s><span class="grit-calendar-date-full">%s</span><span aria-hidden="true" class="grit-calendar-number">%d</span></time></h3>',
            $day, $day === 1 ? ' style="--grit-calendar-start:' . ($offset + 1) . '"' : '',
            esc_attr($date->format('Y-m-d')), $date == $today ? ' aria-current="date"' : '',
            esc_html(wp_date('D, M j', $date->getTimestamp(), $timezone)), $day);
        echo '</section>';
    }
    echo '</div></div></section>';
}
