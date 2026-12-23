<?php
namespace GritDailyLink;
defined('ABSPATH') || exit;

function link_address(string $href,string $base): string {
    $href=trim($href);
    if (!$href || $href[0]==='#' || strlen($href)>2048 || preg_match('~^(?!https?:)[a-z][a-z0-9+.-]*:~i',$href)) return '';
    $url=wp_parse_url(\WP_Http::make_absolute_url($href,$base));
    if (empty($url['host']) || isset($url['user']) || isset($url['pass'])) return '';
    $path=rtrim($url['path'] ?? '','/');
    if (preg_match('~/(wp-admin|wp-json|wp-content|wp-login\.php)(/|$)~i',$path)) return '';
    // Keep plain WordPress permalinks, discard fragments and tracking parameters.
    if (preg_match('/(?:^|&)p=(\d+)(?:&|$)/',$url['query'] ?? '',$m)) $path.='/?p='.$m[1];
    if (!$path) return '';
    return 'https://'.strtolower($url['host']).(isset($url['port'])?':'.$url['port']:'').$path;
}
