<?php
// Local WordPress only. Run as administrator with the dashboard active.
namespace GritDailyDashboard;

if (!defined('ABSPATH') || PHP_SAPI !== 'cli' || !current_user_can(CAPABILITY)) exit;
(static function () {
    $original = get_option('grit_article_add_ins', null);
    $redirect = static function () { throw new \RuntimeException('redirect'); };
    add_filter('wp_redirect', $redirect);
    $save = static function (array $values) {
        $_POST = $_REQUEST = wp_slash($values + ['_wpnonce' => wp_create_nonce('grit_add_in')]);
        try {
            do_action('admin_post_grit_add_in');
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== 'redirect') throw $e;
        }
    };
    try {
        update_option('grit_article_add_ins', [], false);
        $save(['label' => 'Podcast', 'closing' => '<a href="https://example.org/" onclick="bad()">Listen</a><img src="x">']);
        $items = saved_add_ins();
        $id = array_key_first($items);
        if (!$id || $items[$id]['text'] !== '<a href="https://example.org/">Listen</a>') throw new \Exception('Unsafe closing');
        $copy = article_closing($items[$id]['text']);
        $choice = closing_choices()[$id]['html'];
        if ($choice !== '<p><a href="https://example.org/">Listen</a></p>') throw new \Exception('Picker lost the link');
        $save(['item' => $id, 'label' => 'Updated', 'closing' => 'New copy']);
        if (saved_add_ins()[$id]['text'] !== 'New copy') throw new \Exception('Edit failed');
        $save(['item' => $id, 'remove' => '1']);
        if (saved_add_ins()) throw new \Exception('Delete failed');
        foreach (['', $copy] as $closing) {
            $job = delivery_job(['label' => 'Outlet'], ['status' => 'publish'], 'Headline', '<p>Body</p>', closing: $closing);
            if ($job['post']['content'] !== '<p>Body</p>' . $closing) throw new \Exception('Unexpected closing');
        }
        echo "PASS saved add-ins and independent article copies\n";
    } finally {
        remove_filter('wp_redirect', $redirect);
        if ($original === null) delete_option('grit_article_add_ins');
        else update_option('grit_article_add_ins', $original, false);
    }
})();
