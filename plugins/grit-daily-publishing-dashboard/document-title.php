<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

function split_text_article(string $text): array {
    $lines = preg_split('/\R/u', preg_replace('/^\xEF\xBB\xBF/', '', $text));
    foreach ($lines ?: [] as $index => $line) {
        $title = sanitize_text_field($line);
        if ($title !== '') {
            return [$title, esc_html(implode("\n", array_slice($lines, $index + 1)))];
        }
    }
    return ['', ''];
}

function imported_heading_title_case(array $parts): array {
    $text = implode('', $parts);
    $all_caps = preg_match('/\p{Lu}/u', $text) && !preg_match('/\p{Ll}/u', $text);
    $acronyms = ['AI', 'API', 'CEO', 'CFO', 'CTO', 'DNA', 'EU', 'FAQ', 'FDA', 'GDP', 'HR', 'IT', 'NASA', 'PR', 'SEO', 'UK', 'UN', 'US', 'USA', 'VIP'];
    $minor = ['a', 'an', 'and', 'as', 'at', 'but', 'by', 'for', 'from', 'in', 'into', 'nor', 'of', 'on', 'or', 'per',
        'the', 'to', 'via', 'vs', 'with', 'yet'];
    $pattern = "/[\p{L}\p{N}]+(?:[’'][\p{L}\p{N}]+)*/u";
    $remaining = preg_match_all($pattern, implode(' ', $parts));
    $first = true;
    $trailing = '';
    foreach ($parts as &$part) {
        $offset = 0;
        $original = $part;
        $part = preg_replace_callback($pattern, static function (array $match) use (
            &$remaining, &$first, &$offset, &$trailing, $original, $all_caps, $acronyms, $minor
        ): string {
            [$word, $start] = $match[0];
            $separator = $trailing . substr($original, $offset, $start - $offset);
            $trailing = '';
            $offset = $start + strlen($word);
            --$remaining;
            $important = $first || $remaining === 0 || preg_match('/[:.!?—]/u', $separator);
            $first = false;
            $lower = function_exists('mb_strtolower') ? mb_strtolower($word, 'UTF-8') : strtolower($word);
            if (in_array($lower, $minor, true)) {
                if (!$important) {
                    return $lower;
                }
            } elseif (in_array($word, $acronyms, true) || (!$all_caps && $word !== $lower && preg_match('/^.(?:.*\p{Lu})/us', $word))) {
                return $word;
            }
            return function_exists('mb_convert_case') ? mb_convert_case($lower, MB_CASE_TITLE, 'UTF-8') : ucfirst($lower);
        }, $original, -1, $matches, PREG_OFFSET_CAPTURE) ?? $original;
        $trailing .= substr($original, $offset);
    }
    unset($part);
    return $parts;
}

function split_word_article(string $html): array {
    $document = new \DOMDocument();
    if (!$document->loadHTML('<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' .
        $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        return ['', $html];
    }
    $body = $document->getElementsByTagName('body')->item(0);
    $xpath = new \DOMXPath($document);
    $line_title = static fn(string $text): string =>
        sanitize_text_field(preg_replace('/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u', '', $text) ?? $text);
    foreach ($xpath->query('./p | ./h1 | ./h2 | ./h3 | ./h4 | ./h5 | ./h6', $body) as $block) {
        $text = '';
        $removed = [];
        $title = '';
        foreach ($xpath->query('.//text() | .//br', $block) as $node) {
            $removed[] = $node;
            if ($node->nodeName === 'br') {
                $title = $line_title($text);
                if ($title !== '') {
                    break;
                }
                $text = '';
            } else {
                $text .= $node->textContent;
            }
        }
        $title = $title ?: $line_title($text);
        if ($title === '') {
            continue;
        }
        foreach ($removed as $node) {
            $node->parentNode->removeChild($node);
        }
        if (trim($block->textContent) === '' && !$xpath->query('.//img | .//*[@id]', $block)->length) {
            $body->removeChild($block);
        }
        foreach ($xpath->query('.//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6', $body) as $heading) {
            $nodes = iterator_to_array($xpath->query('.//text()', $heading));
            $parts = imported_heading_title_case(array_map(static fn(\DOMNode $node): string => $node->textContent, $nodes));
            foreach ($nodes as $index => $node) {
                $node->nodeValue = $parts[$index];
            }
        }
        $remaining = '';
        foreach ($body->childNodes as $child) {
            $remaining .= $document->saveHTML($child);
        }
        return [imported_heading_title_case([$title])[0], clean_batch_document_markup($remaining)];
    }
    return ['', $html];
}

function clean_batch_document_markup(string $html): string {
    // Imported drafts from older dashboard versions may still contain Word bookmarks.
    $html = preg_replace('~<a\s+id="grit-bookmark-[a-f0-9]{20}"\s*>\s*</a>~i', '', $html);
    $html = preg_replace('~<a\s+href="#grit-bookmark-[a-f0-9]{20}"\s*>(.*?)</a>~is', '$1', $html);
    return preg_replace_callback('~<(p|h[1-6])\b[^>]*>(.*?)</\1\s*>~is', static function (array $heading): string {
        $text = html_entity_decode(strip_tags($heading[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('~<(?:img|video|audio|iframe|svg|object|embed|input|hr)\b|<[^>]+\bid\s*=~i', $heading[2])) {
            return $heading[0];
        }
        return preg_match('/[^\s\p{Z}\p{Cf}]/u', $text) === 0 ? '' : $heading[0];
    }, $html);
}
