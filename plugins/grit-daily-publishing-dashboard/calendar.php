<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

function calendar_url(string $month): string {
    return add_query_arg(['page' => PAGE, 'tab' => 'calendar', 'month' => $month], admin_url('admin.php'));
}

function calendar_articles(\DateTimeImmutable $month): array {
    $records = get_posts([
        'post_type' => 'grit_submission', 'post_status' => 'private', 'numberposts' => -1,
        'no_found_rows' => true, 'update_post_term_cache' => false,
        'meta_query' => [[
            'key' => '_grit_job_', 'compare_key' => 'LIKE',
            'value' => serialize('remote_status') . serialize('future'), 'compare' => 'LIKE',
        ]],
    ]);
    $articles = [];
    $checks = 0;
    $sites = sites();
    foreach ($records as $record) {
        foreach ((array) get_post_meta($record->ID, '_grit_deliveries', true) as $destination) {
            $job = get_post_meta($record->ID, '_grit_job_' . $destination, true);
            if (($job['state'] ?? '') !== 'Delivered' || ($job['remote_status'] ?? '') !== 'future' ||
                get_post_meta($record->ID, '_grit_publication_hidden_' . $destination, true) === '1') {
                continue;
            }
            // Older deliveries only stored the requested UTC date.
            $stored_date = $job['scheduled_at_gmt'] ?? $job['post']['date_gmt'] ?? '';
            $date = $stored_date !== '' ? strtotime($stored_date . ' UTC') : false;
            if (!$date || gmdate('Y-m', $date) !== $month->format('Y-m')) {
                continue;
            }
            if ($date <= time() && $checks < 20 && isset($sites[$destination]) &&
                time() - (int) ($job['publication_checked_at'] ?? 0) >= 5 * MINUTE_IN_SECONDS &&
                !wp_next_scheduled(PUBLICATION_CHECK, [$record->ID, $destination]) &&
                wp_schedule_single_event(time(), PUBLICATION_CHECK, [$record->ID, $destination])) {
                $checks++;
            }
            $articles[(int) gmdate('j', $date)][] = [
                'time' => $date, 'title' => $job['post']['title'] ?? $record->post_title,
                'outlet' => $sites[$destination]['label'] ?? $job['label'] ?? '',
                'url' => isset($sites[$destination]) ? revision_url($record->ID, $destination) : '',
            ];
        }
    }
    foreach ($articles as &$day) {
        usort($day, static fn(array $a, array $b): int => [$a['time'], $a['title'], $a['outlet']] <=> [$b['time'], $b['title'], $b['outlet']]);
    }
    return $articles;
}

function calendar_screen(): void {
    $timezone = new \DateTimeZone('UTC');
    $today = new \DateTimeImmutable('today', $timezone);
    $selected = $_GET['month'] ?? '';
    $month = is_string($selected) && preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $selected)
        ? new \DateTimeImmutable($selected . '-01', $timezone) : $today->modify('first day of this month');
    $articles = calendar_articles($month);
    printf('<section class="grit-panel grit-calendar" aria-labelledby="grit-calendar-title">
        <header class="grit-calendar-header"><div><h2 id="grit-calendar-title">%s</h2><p>Scheduled dashboard deliveries · UTC</p></div>
        <nav class="grit-publication-actions" aria-label="Calendar months"><a class="button" href="%s">Previous month</a>
        <a class="button" href="%s">This month</a><a class="button" href="%s">Next month</a></nav></header>',
        esc_html(wp_date('F Y', $month->getTimestamp(), $timezone)),
        esc_url(calendar_url($month->modify('-1 month')->format('Y-m'))),
        esc_url(calendar_url($today->format('Y-m'))),
        esc_url(calendar_url($month->modify('+1 month')->format('Y-m'))));
    if (!$articles) {
        echo '<p class="grit-calendar-empty">No scheduled deliveries this month.</p>';
    }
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
        $events = $articles[$day] ?? [];
        printf('<section class="grit-calendar-day%s"%s><h3><time datetime="%s"%s><span class="grit-calendar-date-full">%s</span><span aria-hidden="true" class="grit-calendar-number">%d</span></time></h3>',
            $events ? '' : ' grit-calendar-day-empty', $day === 1 ? ' style="--grit-calendar-start:' . ($offset + 1) . '"' : '',
            esc_attr($date->format('Y-m-d')), $date == $today ? ' aria-current="date"' : '',
            esc_html(wp_date('D, M j', $date->getTimestamp(), $timezone)), $day);
        foreach ($events as $event) {
            $title = esc_html($event['title']);
            printf('<div class="grit-calendar-event"><small>%s UTC · %s</small>%s</div>',
                esc_html(gmdate('H:i', $event['time'])), esc_html($event['outlet']),
                $event['url'] ? '<a href="' . esc_url($event['url']) . '">' . $title . '</a>' : $title);
        }
        echo '</section>';
    }
    echo '</div></section>';
}
