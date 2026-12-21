<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

function docx_part(\ZipArchive $zip, string $name, int $limit): ?string {
    $entry = $zip->statName($name);
    if (!$entry || $entry['size'] < 1 || $entry['size'] > $limit) {
        return null;
    }
    $bytes = $zip->getFromName($name, $limit + 1);
    return is_string($bytes) && strlen($bytes) === $entry['size'] ? $bytes : null;
}

function docx_xml(?string $xml): ?\DOMDocument {
    if (!$xml || stripos($xml, '<!DOCTYPE') !== false) {
        return null;
    }
    $doc = new \DOMDocument();
    return $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) && !$doc->doctype ? $doc : null;
}

function docx_relationships(\ZipArchive $zip): array {
    $xml = docx_xml(docx_part($zip, 'word/_rels/document.xml.rels', 256 * 1024));
    $paths = [];
    $links = [];
    if ($xml) {
        foreach ($xml->getElementsByTagNameNS('http://schemas.openxmlformats.org/package/2006/relationships', 'Relationship') as $relation) {
            $target = $relation->getAttribute('Target');
            if (str_ends_with($relation->getAttribute('Type'), '/hyperlink')) {
                $links[$relation->getAttribute('Id')] = $target;
                continue;
            }
            if (!str_ends_with($relation->getAttribute('Type'), '/image') ||
                strcasecmp($relation->getAttribute('TargetMode'), 'External') === 0 ||
                !preg_match('~^(?:/word/)?media/([^/\\\\]+)$~D', $target, $match) ||
                in_array($match[1], ['.', '..'], true)) {
                continue;
            }
            $path = 'word/media/' . $match[1];
            $decoded = rawurldecode($match[1]);
            if (!$zip->statName($path) && $decoded !== $match[1] && !str_contains($decoded, '/') && !str_contains($decoded, chr(92)) && !str_contains($decoded, chr(0)) &&
                !in_array($decoded, ['.', '..'], true)) {
                $path = 'word/media/' . $decoded;
            }
            $paths[$relation->getAttribute('Id')] = $path;
        }
    }
    return [$paths, $links];
}

function read_docx(string $path, bool $legacy_order = false, bool $capture_captions = false, bool $legacy_inline_captions = false, int $caption_mode = 1, bool $resize_images = true) {
    if (!class_exists('ZipArchive') || !class_exists('DOMDocument')) {
        return new \WP_Error('grit_docx', 'DOCX import requires PHP ZIP and DOM.');
    }
    $zip = new \ZipArchive();
    if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
        return new \WP_Error('grit_docx', 'The Word document could not be opened.');
    }
    try {
        $xml = docx_xml(docx_part($zip, 'word/document.xml', 2 * MB_IN_BYTES));
        if (!$xml) {
            return new \WP_Error('grit_docx', 'The Word document has unreadable or oversized content.');
        }
        return docx_article($zip, $xml, $legacy_order, $capture_captions, $legacy_inline_captions, $caption_mode, $resize_images);
    } finally {
        $zip->close();
    }
}

function docx_is_visible(\DOMNode $node, \DOMNode $scope, \DOMXPath $xpath): bool {
    for ($parent = $node->parentNode; $parent && $parent !== $scope; $parent = $parent->parentNode) {
        if (in_array($parent->localName, ['del', 'moveFrom', 'txbxContent'], true)) {
            return false;
        }
        if (in_array($parent->localName, ['Choice', 'Fallback'], true) &&
            $parent->parentNode?->localName === 'AlternateContent') {
            $alternate = $parent->parentNode;
            $choice = $xpath->query('mc:Choice[.//a:blip/@r:embed or .//v:imagedata/@r:id][1]', $alternate)->item(0) ??
                $xpath->query('mc:Fallback[1] | mc:Choice[1][not(../mc:Fallback)]', $alternate)->item(0);
            if ($choice !== $parent) {
                return false;
            }
        }
    }
    return true;
}

function docx_article(\ZipArchive $zip, \DOMDocument $doc, bool $legacy_order, bool $capture_captions, bool $legacy_inline_captions, int $caption_mode = 1, bool $resize_images = true) {
    $xpath = new \DOMXPath($doc);
    $strict = $doc->documentElement?->namespaceURI === 'http://purl.oclc.org/ooxml/wordprocessingml/main';
    $namespaces = [
        'mc' => 'http://schemas.openxmlformats.org/markup-compatibility/2006',
        'w' => 'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
        'a' => 'http://schemas.openxmlformats.org/drawingml/2006/main',
        'wp' => 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing',
        'v' => 'urn:schemas-microsoft-com:vml',
        'r' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
    ];
    if ($strict) {
        $namespaces = array_replace($namespaces, [
            'w' => 'http://purl.oclc.org/ooxml/wordprocessingml/main',
            'a' => 'http://purl.oclc.org/ooxml/drawingml/main',
            'wp' => 'http://purl.oclc.org/ooxml/drawingml/wordprocessingDrawing',
            'r' => 'http://purl.oclc.org/ooxml/officeDocument/relationships',
        ]);
    }
    foreach ($namespaces as $prefix => $namespace) {
        $xpath->registerNamespace($prefix, $namespace);
    }
    [$paths, $links] = docx_relationships($zip);
    $assets = [];
    $seen = [];
    $keys = [];
    $total = 0;
    $featured = '';
    $body = [];
    $paragraphs = [];
    $definitions = $legacy_order ? [] : docx_list_definitions($zip);
    $previous_image = null;
    $before_title = $capture_captions && $caption_mode === 2 && !$legacy_order;
    $plain_text = static function (string $html) use (&$before_title): string {
        $value = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!$before_title) return sanitize_text_field($value);
        return sanitize_text_field(preg_replace('/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u', '', $value) ?? $value);
    };
    $run_query = $legacy_order ? 'w:r | w:hyperlink/w:r' : './/w:r';
    $node_query = $legacy_order ? 'w:t | w:br | w:tab | w:drawing | w:pict' :
        './/w:t[not(ancestor::w:drawing or ancestor::w:pict)] |
        .//w:br[not(ancestor::w:drawing or ancestor::w:pict)] |
        .//w:tab[not(ancestor::w:drawing or ancestor::w:pict)] |
        .//w:drawing | .//w:pict';
    foreach ($xpath->query('/w:document/w:body//w:p[not(ancestor::w:txbxContent)]') as $paragraph) {
        if (!$legacy_order && !docx_is_visible($paragraph, $doc, $xpath)) {
            continue;
        }
        $style = $xpath->evaluate('string(w:pPr/w:pStyle/@w:val)', $paragraph);
        $element = preg_match('/^Heading([1-6])$/iD', $style, $heading) ? 'h' . $heading[1] : 'p';
        $text = '';
        $paragraph_image = null;
        $starts_with_feature = false;
        $open_link = '';
        $fields = [];
        foreach ($xpath->query($run_query, $paragraph) as $run) {
            if (!$legacy_order && !docx_is_visible($run, $paragraph, $xpath)) {
                continue;
            }
            $link = $legacy_order ? '' : docx_run_link($run, $paragraph, $xpath, $links, $fields);
            $part = '';
            foreach ($xpath->query($node_query, $run) as $node) {
                if (!$legacy_order && !docx_is_visible($node, $run, $xpath)) {
                    continue;
                }
                if (!in_array($node->localName, ['drawing', 'pict'], true)) {
                    $part .= match ($node->localName) {
                        'br' => '<br>',
                        'tab' => ' ',
                        default => esc_html($node->textContent),
                    };
                    continue;
                }
                $alt = $xpath->evaluate('string(.//wp:docPr/@descr)', $node);
                foreach ($xpath->query('.//a:blip/@r:embed | .//v:imagedata/@r:id', $node) as $relation) {
                    if (!$legacy_order && !docx_is_visible($relation->ownerElement, $doc, $xpath)) {
                        continue;
                    }
                    $seen[$relation->getNodePath()] = true;
                    $path = $paths[$relation->nodeValue] ?? '';
                    if (!$path) {
                        return new \WP_Error('grit_docx_image', 'An embedded Word image could not be found.');
                    }
                    if (!isset($keys[$path])) {
                        $bytes = docx_part($zip, $path, SOURCE_IMAGE_LIMIT);
                        $type = $bytes ? (@getimagesizefromstring($bytes)['mime'] ?? '') : '';
                        if (count($assets) >= 25 || !in_array($type, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
                            return new \WP_Error('grit_docx_image', 'Use up to 25 embedded JPEG, PNG, GIF, or WebP images up to 20 MB each before resizing.');
                        }
                        $bytes = $resize_images ? prepare_article_image($bytes, $type) : $bytes;
                        if (is_wp_error($bytes)) {
                            return $bytes;
                        }
                        $total += strlen($bytes);
                        if ($total > OUTPUT_IMAGES_LIMIT) {
                            return new \WP_Error('grit_docx_image', 'Embedded images still exceed 15 MB combined after resizing.');
                        }
                        $key = 'doc-' . (count($assets) + 1);
                        $keys[$path] = $key;
                        $assets[$key] = [
                            'name' => $legacy_order ? sanitize_file_name(basename($path)) : docx_image_filename($path, $type),
                            'mime' => $type,
                            'bytes' => base64_encode($bytes), 'alt' => $alt,
                        ];
                    }
                    $key = $keys[$path];
                    $paragraph_image = ['key' => $key, 'inline' => $featured !== ''];
                    if (!$featured) {
                        $starts_with_feature = $before_title && $plain_text($text . $part) === '';
                        $featured = $key;
                    } else {
                        $part .= '<img data-grit-doc-image="' . esc_attr($key) . '" alt="' . esc_attr($alt) . '">';
                    }
                }
            }
            if ($part !== '' && $xpath->query('w:rPr/w:b[not(@w:val="false" or @w:val="0" or @w:val="off")]', $run)->length) {
                $part = '<strong>' . $part . '</strong>';
            }
            if ($part !== '' && $xpath->query('w:rPr/w:i[not(@w:val="false" or @w:val="0" or @w:val="off")]', $run)->length) {
                $part = '<em>' . $part . '</em>';
            }
            if ($part === '') {
                continue;
            }
            if ($link !== $open_link) {
                if ($open_link !== '') {
                    $text .= '</a>';
                }
                if ($link !== '') {
                    $text .= '<a href="' . esc_url($link, ['http', 'https', 'mailto', 'tel']) . '">';
                }
                $open_link = $link;
            }
            $text .= $part;
        }
        if ($open_link !== '') {
            $text .= '</a>';
        }
        $plain = $plain_text($text);
        // Word can store a leading picture, credit and headline in one paragraph.
        // Consume the credit before the first remaining text line becomes the title.
        if ($starts_with_feature && $plain !== '' && !$paragraph_image['inline']) {
            $previous_image = $paragraph_image + ['parent' => $paragraph->parentNode];
            $paragraph_image = null;
        }
        if ($capture_captions && $previous_image && !$paragraph_image && $plain !== '' && !media_link($plain) &&
            (!$caption_mode || $previous_image['parent']->isSameNode($paragraph->parentNode))) {
            $explicit = strcasecmp($style, 'Caption') === 0;
            $credit = preg_match('/^(?:(?:image|photo|picture) (?:credit(?:s)?|courtesy|source)|credit(?:s)?|source)\s*:|^courtesy of\b/iu', $plain);
            $ordinary = $caption_mode && !$legacy_order && $element === 'p' && !docx_paragraph_list($paragraph, $xpath, $definitions);
            if ($explicit || ($caption_mode && $ordinary && ($credit || $caption_mode === 2))) {
                $remainder = '';
                if ($before_title && !$previous_image['inline'] && str_contains($text, '<br>')) {
                    $lines = explode('<br>', $text);
                    foreach ($lines as $index => $line) {
                        if ($plain_text($line) === '') continue;
                        $text = force_balance_tags(implode('<br>', array_slice($lines, 0, $index + 1)));
                        $plain = $plain_text($text);
                        $remainder = force_balance_tags(implode('<br>', array_slice($lines, $index + 1)));
                        break;
                    }
                }
                $key = $previous_image['key'];
                if (!isset($assets[$key]['caption'])) {
                    $assets[$key]['caption'] = $plain;
                    if ($caption_mode && str_contains($text, '<a ')) {
                        $assets[$key]['caption_html'] = wp_kses($text, ['a' => ['href' => true], 'em' => [], 'strong' => []]);
                    }
                }
                if ($previous_image['inline'] && $legacy_inline_captions) {
                    $assets[$key]['body_caption'] = true;
                } else {
                    $text = $remainder;
                }
            }
        }
        if ($before_title && $plain !== '') $before_title = false;
        if ($text !== '') {
            $html = '<' . $element . '>' . $text . '</' . $element . '>';
            if ($legacy_order) {
                $body[] = $html;
            } else {
                $paragraphs[$paragraph->getNodePath()] = [
                    'html' => $html, 'list' => docx_paragraph_list($paragraph, $xpath, $definitions),
                ];
            }
        }
        if ($paragraph_image) {
            $previous_image = $paragraph_image + ['parent' => $paragraph->parentNode];
        } elseif (!$caption_mode || $plain !== '') {
            $previous_image = null;
        }
    }
    if (!$legacy_order) {
        foreach ($xpath->query('/w:document/w:body//a:blip/@r:embed | /w:document/w:body//v:imagedata/@r:id |
            /w:document/w:body//a:blip[not(@r:embed)]/@r:link') as $relation) {
            if (docx_is_visible($relation->ownerElement, $doc, $xpath) && !isset($seen[$relation->getNodePath()])) {
                return new \WP_Error('grit_docx_image', 'A Word image could not be placed. Embed linked pictures in the file or move unsupported pictures into a regular body paragraph.');
            }
        }
    }
    $counters = [];
    $root = $xpath->query('/w:document/w:body')->item(0);
    $html = !$legacy_order && $root ? docx_render_blocks($root, $xpath, $paragraphs, $counters) : implode("\n", $body);
    return ['body' => $html, 'featured' => $featured, 'assets' => $assets];
}

function docx_image_filename(string $path, string $mime): string {
    $filename = sanitize_file_name(basename($path));
    if (wp_check_filetype($filename)['type'] === $mime) {
        return $filename;
    }
    $stem = pathinfo($filename, PATHINFO_FILENAME) ?: 'word-image';
    return $stem . '.' . ($mime === 'image/jpeg' ? 'jpg' : substr($mime, 6));
}

function read_stored_docx(array $source) {
    $encoded = $source['bytes'] ?? '';
    $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;
    $temporary = $bytes ? tempnam(get_temp_dir(), temp_prefix('docx')) : false;
    if (!$temporary) {
        return new \WP_Error('grit_docx_image', 'Could not reopen the original Word document.');
    }
    try {
        $doc = file_put_contents($temporary, $bytes) === strlen($bytes) ?
            read_docx($temporary, empty($source['docx_layout']), !empty($source['docx_captions']), (int) ($source['docx_layout'] ?? 0) < 3,
                (int) ($source['docx_layout'] ?? 0) >= 4 ? (!empty($source['caption_next_line']) ? 2 : 1) : 0,
                (int) ($source['docx_layout'] ?? 0) >= 5) : new \WP_Error('grit_docx_image', 'Could not read the original Word document.');
    } finally {
        unlink($temporary);
    }
    return $doc;
}

function edited_caption_html(array $asset, string $caption): string {
    if (empty($asset['caption_html']) || $caption === '') {
        return esc_html($caption);
    }
    if ($caption === ($asset['caption'] ?? '')) {
        return $asset['caption_html'];
    }
    $links = new \WP_HTML_Tag_Processor($asset['caption_html']);
    $credits = [];
    preg_match_all('~<a\b[^>]*>(.*?)</a>~is', $asset['caption_html'], $matches);
    foreach ($matches[1] as $label) {
        if (!$links->next_tag('A')) {
            break;
        }
        $url = esc_url((string) $links->get_attribute('href'), ['https', 'http', 'mailto', 'tel']);
        $label = trim(html_entity_decode(wp_strip_all_tags($label), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url && $label !== '') {
            $credits[] = [$label, $url];
        }
    }
    $html = '';
    $remaining = $caption;
    foreach ($credits as [$label, $url]) {
        $position = strpos($remaining, $label);
        if ($position === false) {
            // A renamed credit still points to the original source.
            if (count($credits) === 1) {
                return '<a href="' . $url . '">' . esc_html($caption) . '</a>';
            }
            $html .= '<a href="' . $url . '">' . esc_html($label) . '</a> ';
            continue;
        }
        $html .= esc_html(substr($remaining, 0, $position)) . '<a href="' . $url . '">' . esc_html($label) . '</a>';
        $remaining = substr($remaining, $position + strlen($label));
    }
    return $html . esc_html($remaining);
}

function document_media_for_delivery(int $record, string $content, bool $has_replacement, string $title = '', string $caption = '', array $captions = []) {
    $source = get_post_meta($record, '_grit_source', true);
    $doc = read_stored_docx($source['document'] ?? []);
    if (is_wp_error($doc)) {
        return $doc;
    }

    $featured = $has_replacement ? '' : $doc['featured'];
    $required = $featured ? [$featured => true] : [];
    $images = new \WP_HTML_Tag_Processor($content);
    while ($images->next_tag('IMG')) {
        $key = $images->get_attribute('data-grit-doc-image');
        if ($key === null) {
            continue;
        }
        if (!is_string($key) || !isset($doc['assets'][$key])) {
            return new \WP_Error('grit_docx_image', 'An image reference in the article no longer matches the original Word file.');
        }
        $required[$key] = true;
    }
    $assets = array_intersect_key($doc['assets'], $required);
    $stem = substr(sanitize_file_name(sanitize_title($title)), 0, 80) ?: 'article';
    foreach ($assets as $key => &$asset) {
        if ($title !== '') {
            $role = $key === $featured ? 'featured' : 'image-' . substr($key, 4);
            $asset['name'] = $stem . '-' . $role . '.' . pathinfo($asset['name'], PATHINFO_EXTENSION);
        }
        if (isset($captions[$key])) {
            $asset['caption'] = $captions[$key];
            if (!empty($asset['caption_html'])) {
                $asset['caption_html'] = edited_caption_html($doc['assets'][$key], $captions[$key]);
            }
        } elseif ($caption !== '' && empty($asset['caption'])) {
            $asset['caption'] = $caption;
        }
    }
    unset($asset);
    return ['featured' => $featured, 'assets' => $assets];
}
