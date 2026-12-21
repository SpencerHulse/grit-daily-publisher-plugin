<?php
namespace GritDailyDashboard;
if (!defined('ABSPATH') || PHP_SAPI !== 'cli') exit;

(static function () {
    $tmp = wp_tempnam('leading.docx');
    $image = '<w:r><w:drawing><a:blip r:embed="pic"/></w:drawing></w:r>';
    $credit = '<w:hyperlink r:id="link"><w:r><w:t>Studio North</w:t></w:r></w:hyperlink>';
    $title = '<w:r><w:t>Who Made This?</w:t></w:r>';
    $br = '<w:r><w:br/></w:r>';
    $p = static fn($s) => "<w:p>$s</w:p>";
    $cases = [
        'shared' => $p($image.$br.$credit).$p($title),
        'single paragraph' => $p($image.$br.$credit.$br.$title),
        'heading' => $p($image).$p($credit).$p('<w:pPr><w:pStyle w:val="Heading1"/></w:pPr>'.$title),
        'blank' => $p($image).$p('<w:r><w:t>&#160;&#8203;</w:t></w:r>').$p($credit).$p($title),
        'separate' => $p($image).$p($credit).$p($title),
        'soft title' => $p($image).$p($credit.$br.$title),
        'title first' => $p($title).$p($image).$p($credit),
    ];
    try {
        foreach ($cases as $name=>$body) {
            $zip = new \ZipArchive();
            $zip->open($tmp, \ZipArchive::OVERWRITE | \ZipArchive::CREATE);
            $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
            $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="'.$rel.'"><w:body>'.$body.$p('<w:r><w:t>Keep the story.</w:t></w:r>').'</w:body></w:document>');
            $zip->addFromString('word/_rels/document.xml.rels','<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="pic" Type="'.$rel.'/image" Target="media/photo.png"/><Relationship Id="link" Type="'.$rel.'/hyperlink" Target="https://example.org/photo" TargetMode="External"/></Relationships>');
            $zip->addFromString('word/media/photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/Xv8AAAAASUVORK5CYII='));
            $zip->close();
            $file = ['path'=>$tmp,'name'=>'sample.docx'];
            $article = batch_document($file,true);
            $asset = read_docx($tmp,capture_captions:true,caption_mode:2)['assets']['doc-1'];
            if (is_wp_error($article) || $article['title'] !== 'Who Made This?' ||
                trim(wp_strip_all_tags($article['body'])) !== 'Keep the story.' ||
                $article['image_labels']['doc-1']['caption'] !== 'Studio North' ||
                !str_contains($asset['caption_html'] ?? '', 'href="https://example.org/photo"')) {
                throw new \RuntimeException($name.' failed: '.wp_json_encode($article));
            }
            if ($name === 'separate' && batch_document($file,false)['title'] !== 'Studio North') throw new \RuntimeException('Toggle off');
            echo "PASS $name\n";
        }
    } finally { unlink($tmp); }
})();
