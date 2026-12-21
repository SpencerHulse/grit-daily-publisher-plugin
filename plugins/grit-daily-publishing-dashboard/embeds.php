<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

// Only recognize public media URLs. Never fetch a URL or accept player HTML here.
function media_link(string $text, bool $google_target = false): string {
    $url = trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if (!preg_match('~^https?://[a-z0-9.-]+/[^\s<>"\'\[\]\\\\]+$~iD', $url)) return '';
    $parts = wp_parse_url($url);
    $host = strtolower($parts['host'] ?? '');
    $path = $parts['path'] ?? '';
    if ($google_target && in_array($host, ['www.google.com','google.com'], true) && $path === '/url') {
        parse_str($parts['query'] ?? '', $query);
        $target = $query['q'] ?? $query['url'] ?? '';
        return is_string($target) ? media_link($target) : '';
    }
    if (in_array($host, ['youtube.com','www.youtube.com','m.youtube.com','music.youtube.com','youtu.be'], true)) {
        if ($host !== 'youtu.be' && $path === '/watch') {
            parse_str($parts['query'] ?? '', $query);
            $id = $query['v'] ?? '';
        } else {
            $pattern = $host === 'youtu.be' ? '~^/([^/]+)/?$~' : '~^/(?:shorts|live|embed)/([^/]+)/?$~';
            if (!preg_match($pattern, $path, $match)) return '';
            $id = $match[1];
        }
        if (!is_string($id) || !preg_match('/^[\w-]{11}$/D', $id)) return '';
        return 'https://www.youtube.com/watch?v=' . $id;
    }
    if (in_array($host, ['vimeo.com','www.vimeo.com','player.vimeo.com'], true)
        && preg_match('~^/(?:video/)?([0-9]+)/?$~', $path, $m)) return 'https://vimeo.com/' . $m[1];
    if ($host === 'open.spotify.com' && preg_match('~^/(?:intl-[a-z]+/)?((?:track|album|artist|playlist|episode|show)/[a-zA-Z0-9]{22})/?$~', $path, $m)) {
        return 'https://open.spotify.com/' . $m[1];
    }
    if (in_array($host, ['soundcloud.com','www.soundcloud.com'], true)
        && preg_match('~^/[\w-]+/(?:sets/)?[\w-]+/?$~D', $path)) return 'https://soundcloud.com' . rtrim($path, '/');
    return '';
}

// Preserve article markup byte-for-byte outside standalone media paragraphs.
function article_embeds(string $html): string {
    if (!preg_match('~youtu|vimeo|spotify|soundcloud~i', $html)) return $html;
    return preg_replace_callback(
        '~<(pre|code|figure|table|blockquote)\b[^>]*>.*?</\1>(*SKIP)(*F)|<p\b[^>]*>(.*?)</p>|^[ \t]*(https?://[^\s<>]+)[ \t]*\r?$~ims',
        static function ($match) {
            $line = $match[3] ?? $match[2];
            if (preg_match('~<(?!/?(?:a|strong|em|b|i|span|u|s)\b)~i', $line)) return $match[0];
            $url = media_link(strip_tags($line));
            if (!$url) return $match[0];
            $tags = new \WP_HTML_Tag_Processor($line);
            if ($tags->next_tag('a') && (media_link((string)$tags->get_attribute('href'), true) !== $url || $tags->next_tag('a'))) return $match[0];
            return "\n[embed]" . $url . "[/embed]\n";
        }, $html
    ) ?? $html;
}
