<?php
namespace GritDailyDashboard;

defined('ABSPATH') || exit;

const SOURCE_IMAGE_LIMIT = 20 * MB_IN_BYTES;
const SOURCE_DOCUMENT_LIMIT = 40 * MB_IN_BYTES;
const OUTPUT_IMAGE_LIMIT = 5 * MB_IN_BYTES;
const OUTPUT_IMAGES_LIMIT = 15 * MB_IN_BYTES;

function prepare_article_image(string $bytes, string $mime) {
    $size = @getimagesizefromstring($bytes);
    if (!$size || ($size['mime'] ?? '') !== $mime || $size[0] * $size[1] > 50000000) {
        return new \WP_Error('grit_image', 'Use a valid image up to 50 megapixels.');
    }
    if (max($size[0], $size[1]) > 1500) {
        $path = tempnam(get_temp_dir(), 'grit-article-image');
        $output = '';
        try {
            if (!$path || file_put_contents($path, $bytes) !== strlen($bytes)) {
                return new \WP_Error('grit_image', 'Could not prepare a temporary image.');
            }
            $editor = wp_get_image_editor($path, ['mime_type' => $mime]);
            if (is_wp_error($editor) || is_wp_error($editor->maybe_exif_rotate()) ||
                is_wp_error($editor->resize(1500, 1500, false))) {
                return new \WP_Error('grit_image', 'WordPress could not resize this article image.');
            }
            $saved = $editor->save($path . '-resized.' . substr($mime, 6), $mime);
            if (is_wp_error($saved)) {
                return new \WP_Error('grit_image', 'WordPress could not save the resized image.');
            }
            $output = $saved['path'];
            $bytes = file_get_contents($output);
            if (!$bytes || wp_get_image_mime($output) !== $mime) {
                return new \WP_Error('grit_image', 'The resized image format could not be verified.');
            }
        } finally {
            if ($path) {
                wp_delete_file($path);
            }
            if ($output) {
                wp_delete_file($output);
            }
        }
    }
    if (strlen($bytes) > OUTPUT_IMAGE_LIMIT) {
        return new \WP_Error('grit_image', 'An image still exceeds 5 MB after resizing.');
    }
    return $bytes;
}
