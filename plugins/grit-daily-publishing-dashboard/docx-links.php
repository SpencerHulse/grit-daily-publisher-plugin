<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

function docx_bookmark(string $name): string {
    return 'grit-bookmark-' . substr(hash('sha256', $name), 0, 20);
}

function docx_link_url(string $target, string $bookmark = ''): string {
    $target = trim($target);
    if (str_starts_with($target, '#') && $bookmark === '') {
        $bookmark = rawurldecode(substr($target, 1));
        $target = '';
    }
    if ($target === '') {
        return $bookmark !== '' ? '#' . docx_bookmark($bookmark) : '';
    }
    if (!preg_match('/^(?:https?:\/\/|mailto:|tel:)/i', $target)) {
        return '';
    }
    if ($bookmark !== '') {
        $target = explode('#', $target, 2)[0] . '#' . rawurlencode($bookmark);
    }
    return esc_url_raw($target, ['http', 'https', 'mailto', 'tel']);
}

function docx_field_link(string $instruction): string {
    $instruction = trim($instruction);
    if (!preg_match('/^HYPERLINK\b/i', $instruction)) {
        return '';
    }
    $options = substr($instruction, strlen('HYPERLINK'));
    preg_match('~^\s*(?:"([^"]*)"|([^\s"\\\\][^\s]*))~', $options, $target, PREG_UNMATCHED_AS_NULL);
    preg_match('~(?:^|\s)\\\\l\s+(?:"([^"]*)"|([^\s]+))~i', $options, $anchor, PREG_UNMATCHED_AS_NULL);
    return docx_link_url($target[1] ?? $target[2] ?? '', $anchor[1] ?? $anchor[2] ?? '');
}

function docx_run_link(\DOMNode $run, \DOMNode $paragraph, \DOMXPath $xpath, array $links, array &$fields): string {
    foreach ($xpath->query('w:fldChar | w:instrText', $run) as $node) {
        if ($node->localName === 'instrText') {
            if ($fields) {
                $fields[array_key_last($fields)]['instruction'] .= $node->textContent;
            }
            continue;
        }
        $type = $xpath->evaluate('string(@w:fldCharType)', $node);
        if ($type === 'begin') {
            $fields[] = ['instruction' => '', 'url' => ''];
        } elseif ($type === 'separate' && $fields) {
            $index = array_key_last($fields);
            $fields[$index]['url'] = docx_field_link($fields[$index]['instruction']);
        } elseif ($type === 'end') {
            array_pop($fields);
        }
    }
    for ($node = $run->parentNode; $node && $node !== $paragraph; $node = $node->parentNode) {
        if ($node->localName === 'hyperlink') {
            $id = $xpath->evaluate('string(@r:id)', $node);
            $bookmark = $xpath->evaluate('string(@w:anchor)', $node);
            return docx_link_url($links[$id] ?? '', $bookmark);
        }
        if ($node->localName === 'fldSimple') {
            return docx_field_link($xpath->evaluate('string(@w:instr)', $node));
        }
    }
    return $fields ? end($fields)['url'] : '';
}
