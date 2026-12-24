<?php
namespace GritDailyConnector;
defined('ABSPATH') || exit;

$file = __DIR__.'/library-reader.php';
if (!function_exists('GritDailyLibrary\\read_page')) require_once is_readable($file) ? $file : dirname(__DIR__).'/shared/library-reader.php';

function library_page(int $before, int $since = 0, int $after = 0,string $generation='',string $journal='') {
    return \GritDailyLibrary\read_page($before,$since,wp_get_current_user(),$after,$generation,$journal);
}

function editorial_term_names(array $ids) {
    return \GritDailyLibrary\editorial_term_names($ids);
}
