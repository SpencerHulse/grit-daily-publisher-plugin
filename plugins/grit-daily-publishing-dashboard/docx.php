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
    if ($xml) {
        foreach ($xml->getElementsByTagNameNS('http://schemas.openxmlformats.org/package/2006/relationships', 'Relationship') as $relation) {
            $target = $relation->getAttribute('Target');
            if (!str_ends_with($relation->getAttribute('Type'), '/image') ||
                strcasecmp($relation->getAttribute('TargetMode'), 'External') === 0 ||
                !preg_match('~^(?:/word/)?media/([^/\\\\]+)$~D', $target, $match) ||
                in_array($match[1], ['.', '..'], true)) {
                continue;
            }
            $paths[$relation->getAttribute('Id')] = 'word/media/' . $match[1];
        }
    }
    return $paths;
}

function read_docx(string $path) {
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
        return docx_article($zip, $xml);
    } finally {
        $zip->close();
    }
}

function docx_article(\ZipArchive $zip, \DOMDocument $doc) {
    $xpath = new \DOMXPath($doc);
    $namespaces = [
        'w' => 'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
        'a' => 'http://schemas.openxmlformats.org/drawingml/2006/main',
        'wp' => 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing',
        'v' => 'urn:schemas-microsoft-com:vml',
        'r' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
    ];
    foreach ($namespaces as $prefix => $namespace) {
        $xpath->registerNamespace($prefix, $namespace);
    }
    $paths = docx_relationships($zip);
    $assets = [];
    $keys = [];
    $total = 0;
    $featured = '';
    $body = [];
    foreach ($xpath->query('/w:document/w:body//w:p[not(ancestor::w:txbxContent)]') as $paragraph) {
        $style = $xpath->evaluate('string(w:pPr/w:pStyle/@w:val)', $paragraph);
        $element = preg_match('/^Heading([1-6])$/iD', $style, $heading) ? 'h' . $heading[1] : 'p';
        $text = '';
        foreach ($xpath->query('w:r | w:hyperlink/w:r', $paragraph) as $run) {
            $part = '';
            foreach ($xpath->query('w:t | w:br | w:tab | w:drawing | w:pict', $run) as $node) {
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
                    $path = $paths[$relation->nodeValue] ?? '';
                    if (!$path) {
                        return new \WP_Error('grit_docx_image', 'An embedded Word image could not be found.');
                    }
                    if (!isset($keys[$path])) {
                        $bytes = docx_part($zip, $path, 5 * MB_IN_BYTES - $total);
                        $type = $bytes ? (@getimagesizefromstring($bytes)['mime'] ?? '') : '';
                        if (count($assets) >= 9 || !in_array($type, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
                            return new \WP_Error('grit_docx_image', 'Use up to nine embedded JPEG, PNG, GIF, or WebP images totaling at most 5 MB.');
                        }
                        $total += strlen($bytes);
                        $key = 'doc-' . (count($assets) + 1);
                        $keys[$path] = $key;
                        $assets[$key] = [
                            'name' => sanitize_file_name(basename($path)), 'mime' => $type,
                            'bytes' => base64_encode($bytes), 'alt' => $alt,
                        ];
                    }
                    $key = $keys[$path];
                    if (!$featured) {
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
            $text .= $part;
        }
        if ($text !== '') {
            $body[] = '<' . $element . '>' . $text . '</' . $element . '>';
        }
    }
    return ['body' => implode("\n", $body), 'featured' => $featured, 'assets' => $assets];
}

function document_media_for_delivery(int $record, string $content, bool $has_replacement) {
    $source = get_post_meta($record, '_grit_source', true);
    $encoded = $source['document']['bytes'] ?? '';
    $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;
    $temporary = $bytes ? tempnam(get_temp_dir(), 'grit-docx-') : false;
    if (!$temporary) {
        return new \WP_Error('grit_docx_image', 'Could not reopen the original Word document.');
    }
    try {
        $doc = file_put_contents($temporary, $bytes) === strlen($bytes) ?
            read_docx($temporary) : new \WP_Error('grit_docx_image', 'Could not read the original Word document.');
    } finally {
        unlink($temporary);
    }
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
    return ['featured' => $featured, 'assets' => array_intersect_key($doc['assets'], $required)];
}
