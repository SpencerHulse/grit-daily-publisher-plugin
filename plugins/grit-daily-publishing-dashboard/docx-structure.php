<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

function docx_children(\DOMNode $scope, \DOMXPath $xpath, array $kinds): iterable {
    foreach ($scope->childNodes as $node) {
        if (!$node instanceof \DOMElement || !docx_is_visible($node, $node->ownerDocument, $xpath)) {
            continue;
        }
        $kind = $node->localName;
        if (in_array($kind, $kinds, true) && $node->namespaceURI === $node->ownerDocument->documentElement->namespaceURI) {
            yield $node;
        } elseif (in_array($kind, ['sdt', 'sdtContent', 'customXml', 'ins', 'moveTo', 'AlternateContent', 'Choice', 'Fallback'], true)) {
            yield from docx_children($node, $xpath, $kinds);
        }
    }
}

function docx_part_xpath(\ZipArchive $zip, string $part): ?\DOMXPath {
    $doc = docx_xml(docx_part($zip, 'word/' . $part . '.xml', 2 * MB_IN_BYTES));
    if (!$doc || !$doc->documentElement) {
        return null;
    }
    $xpath = new \DOMXPath($doc);
    $xpath->registerNamespace('w', $doc->documentElement->namespaceURI);
    return $xpath;
}

function docx_list_definitions(\ZipArchive $zip): array {
    $numbers = $styles = [];
    $xpath = docx_part_xpath($zip, 'numbering');
    if ($xpath) {
        $abstracts = [];
        foreach ($xpath->query('/w:numbering/w:abstractNum') as $abstract) {
            $id = $xpath->evaluate('string(@w:abstractNumId)', $abstract);
            foreach ($xpath->query('w:lvl', $abstract) as $level) {
                $index = (int) $xpath->evaluate('string(@w:ilvl)', $level);
                $start = $xpath->evaluate('string(w:start/@w:val)', $level);
                $abstracts[$id][$index] = [
                    'format' => $xpath->evaluate('string(w:numFmt/@w:val)', $level),
                    'start' => $start === '' ? 1 : (int) $start,
                ];
            }
        }
        foreach ($xpath->query('/w:numbering/w:num') as $num) {
            $id = $xpath->evaluate('string(@w:numId)', $num);
            $abstract = $xpath->evaluate('string(w:abstractNumId/@w:val)', $num);
            $numbers[$id] = $abstracts[$abstract] ?? [];
            foreach ($xpath->query('w:lvlOverride', $num) as $override) {
                $index = (int) $xpath->evaluate('string(@w:ilvl)', $override);
                $format = $xpath->evaluate('string(w:lvl/w:numFmt/@w:val)', $override);
                $start = $xpath->evaluate('string(w:startOverride/@w:val)', $override);
                if ($start === '') {
                    $start = $xpath->evaluate('string(w:lvl/w:start/@w:val)', $override);
                }
                if ($format !== '') {
                    $numbers[$id][$index]['format'] = $format;
                }
                if ($start !== '') {
                    $numbers[$id][$index]['start'] = (int) $start;
                }
            }
        }
    }
    $xpath = docx_part_xpath($zip, 'styles');
    if ($xpath) {
        foreach ($xpath->query('/w:styles/w:style[@w:type="paragraph"]') as $style) {
            $id = $xpath->evaluate('string(@w:styleId)', $style);
            $styles[$id] = [
                $xpath->evaluate('string(w:pPr/w:numPr/w:numId/@w:val)', $style),
                $xpath->evaluate('string(w:pPr/w:numPr/w:ilvl/@w:val)', $style),
                $xpath->evaluate('string(w:basedOn/@w:val)', $style),
            ];
        }
    }
    return [$numbers, $styles];
}

function docx_paragraph_list(\DOMNode $paragraph, \DOMXPath $xpath, array $definitions): ?array {
    [$numbers, $styles] = $definitions;
    $id = $xpath->evaluate('string(w:pPr/w:numPr/w:numId/@w:val)', $paragraph);
    $level = $xpath->evaluate('string(w:pPr/w:numPr/w:ilvl/@w:val)', $paragraph);
    $style = $xpath->evaluate('string(w:pPr/w:pStyle/@w:val)', $paragraph);
    $seen = [];
    while (($id === '' || $level === '') && isset($styles[$style]) && !isset($seen[$style])) {
        $seen[$style] = true;
        [$style_id, $style_level, $style] = $styles[$style];
        $id = $id !== '' ? $id : $style_id;
        $level = $level !== '' ? $level : $style_level;
    }
    if ($id === '' || $id === '0' || !isset($numbers[$id])) {
        return null;
    }
    $level = max(0, min(8, (int) $level));
    $definition = $numbers[$id][$level] ?? $numbers[$id][0] ?? [];
    $format = $definition['format'] ?? '';
    if ($format === '' || $format === 'none') {
        return null;
    }
    $type = ['lowerLetter' => 'a', 'upperLetter' => 'A', 'lowerRoman' => 'i', 'upperRoman' => 'I'][$format] ?? '';
    return [
        'id' => $id, 'level' => $level, 'tag' => $format === 'bullet' ? 'ul' : 'ol',
        'type' => $type, 'start' => $definition['start'] ?? 1,
    ];
}

function docx_render_blocks(\DOMNode $scope, \DOMXPath $xpath, array $paragraphs, array &$counters): string {
    $blocks = [];
    $lists = [];
    foreach (docx_children($scope, $xpath, ['p', 'tbl']) as $node) {
        $paragraph = $paragraphs[$node->getNodePath()] ?? null;
        $list = $paragraph['list'] ?? null;
        if (!$list) {
            while ($lists) {
                $blocks[] = '</li></' . array_pop($lists)['tag'] . '>';
            }
            $blocks[] = $node->localName === 'tbl' ? docx_render_table($node, $xpath, $paragraphs, $counters) : ($paragraph['html'] ?? '');
            continue;
        }

        while ($lists && end($lists)['level'] > $list['level']) {
            $blocks[] = '</li></' . array_pop($lists)['tag'] . '>';
        }
        $previous = end($lists);
        $continue = $previous && $previous['level'] === $list['level'] &&
            $previous['id'] === $list['id'] && $previous['tag'] === $list['tag'];
        if ($previous && $previous['level'] === $list['level'] && !$continue) {
            $blocks[] = '</li></' . array_pop($lists)['tag'] . '>';
        }

        $id = $list['id'];
        $level = $list['level'];
        $start = $counters[$id][$level] ?? $list['start'];
        $counters[$id] = array_intersect_key($counters[$id] ?? [], array_fill(0, $level + 1, true));
        $counters[$id][$level] = $start + 1;
        if ($continue) {
            $blocks[] = '</li>';
        } else {
            $attributes = $list['tag'] === 'ol' && $start !== 1 ? ' start="' . $start . '"' : '';
            if ($list['type'] !== '') {
                $attributes .= ' type="' . $list['type'] . '"';
            }
            $blocks[] = '<' . $list['tag'] . $attributes . '>';
            $lists[] = $list;
        }
        $blocks[] = '<li>' . $paragraph['html'];
    }
    while ($lists) {
        $blocks[] = '</li></' . array_pop($lists)['tag'] . '>';
    }
    return implode('', $blocks);
}

function docx_render_table(\DOMNode $table, \DOMXPath $xpath, array $paragraphs, array &$counters): string {
    $header_rows = $body_rows = $active = [];
    $header = true;
    foreach (docx_children($table, $xpath, ['tr']) as $row) {
        $flag = $xpath->evaluate('string(w:trPr/w:tblHeader/@w:val)', $row);
        $header = $header && $xpath->query('w:trPr/w:tblHeader', $row)->length &&
            !in_array($flag, ['0', 'false', 'off'], true);
        $next = $cells = [];
        $column = max(0, min(1000, (int) $xpath->evaluate('string(w:trPr/w:gridBefore/@w:val)', $row)));
        if ($column) {
            $cells[] = (object) ['html' => '', 'width' => $column, 'height' => 1];
        }
        foreach (docx_children($row, $xpath, ['tc']) as $cell) {
            $width = max(1, min(1000, (int) $xpath->evaluate('string(w:tcPr/w:gridSpan/@w:val)', $cell)));
            $merge = $xpath->query('w:tcPr/w:vMerge', $cell)->length > 0;
            $restart = $xpath->evaluate('string(w:tcPr/w:vMerge/@w:val)', $cell) === 'restart';
            $html = docx_render_blocks($cell, $xpath, $paragraphs, $counters);
            if ($merge && !$restart && isset($active[$column]) && $active[$column]->width === $width) {
                $entry = $active[$column];
                ++$entry->height;
                $entry->html .= $html;
            } else {
                $entry = (object) ['html' => $html, 'width' => $width, 'height' => 1];
                $cells[] = $entry;
            }
            if ($merge) {
                $next[$column] = $entry;
            }
            $column += $width;
        }
        $active = $next;
        if ($header) {
            $header_rows[] = $cells;
        } else {
            $body_rows[] = $cells;
        }
    }
    if (!$header_rows && !$body_rows) {
        return '';
    }

    $render_rows = static function (array $rows, string $tag): string {
        $html = '';
        foreach ($rows as $cells) {
            $html .= '<tr>';
            foreach ($cells as $cell) {
                $attributes = $cell->width > 1 ? ' colspan="' . $cell->width . '"' : '';
                $attributes .= $cell->height > 1 ? ' rowspan="' . $cell->height . '"' : '';
                $html .= '<' . $tag . $attributes . '>' . $cell->html . '</' . $tag . '>';
            }
            $html .= '</tr>';
        }
        return $html;
    };
    // A cell that spans the header/body boundary needs a single HTML row group.
    $split = true;
    foreach ($header_rows as $index => $row) {
        foreach ($row as $cell) {
            if ($index + $cell->height > count($header_rows)) {
                $split = false;
            }
        }
    }
    $head = $render_rows($header_rows, 'th');
    $body = $render_rows($body_rows, 'td');
    return '<table>' . ($split && $head ? '<thead>' . $head . '</thead>' : '') .
        ($body || !$split ? '<tbody>' . ($split ? '' : $head) . $body . '</tbody>' : '') . '</table>';
}
