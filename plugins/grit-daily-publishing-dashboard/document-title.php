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

function split_word_article(string $html): array {
    $document = new \DOMDocument();
    if (!$document->loadHTML('<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' .
        $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        return ['', $html];
    }
    $body = $document->getElementsByTagName('body')->item(0);
    $xpath = new \DOMXPath($document);
    foreach ($xpath->query('./p | ./h1 | ./h2 | ./h3 | ./h4 | ./h5 | ./h6', $body) as $block) {
        $text = '';
        $removed = [];
        $title = '';
        foreach ($xpath->query('.//text() | .//br', $block) as $node) {
            $removed[] = $node;
            if ($node->nodeName === 'br') {
                $title = sanitize_text_field($text);
                if ($title !== '') {
                    break;
                }
                $text = '';
            } else {
                $text .= $node->textContent;
            }
        }
        $title = $title ?: sanitize_text_field($text);
        if ($title === '') {
            continue;
        }
        foreach ($removed as $node) {
            $node->parentNode->removeChild($node);
        }
        if (trim($block->textContent) === '' && !$xpath->query('.//img | .//*[@id]', $block)->length) {
            $body->removeChild($block);
        }
        $remaining = '';
        foreach ($body->childNodes as $child) {
            $remaining .= $document->saveHTML($child);
        }
        return [$title, $remaining];
    }
    return ['', $html];
}

function clean_batch_document_markup(string $html): string {
    // Imported drafts from older dashboard versions may still contain Word bookmarks.
    $html = preg_replace('~<a\s+id="grit-bookmark-[a-f0-9]{20}"\s*>\s*</a>~i', '', $html);
    $html = preg_replace('~<a\s+href="#grit-bookmark-[a-f0-9]{20}"\s*>(.*?)</a>~is', '$1', $html);
    return preg_replace_callback('~<h([1-6])\b[^>]*>(.*?)</h\1\s*>~is', static function (array $heading): string {
        $text = html_entity_decode(strip_tags($heading[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('~<(?:img|video|audio|iframe|svg)\b~i', $heading[2])) {
            return $heading[0];
        }
        return preg_match('/[^\s\p{Z}\p{Cf}]/u', $text) === 0 ? '' : $heading[0];
    }, $html);
}
