<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Course thumbnails and student avatars, served as WebP.
 *
 * WHY NOT THE image_editor_output_format FILTER ALONE
 *
 * That filter is the usual answer to "make WordPress output WebP", and it
 * is the wrong tool for THIS ask specifically: it applies to every sub-size
 * WordPress generates for an attachment, of every mime type, site-wide -
 * there is no per-registered-size hook into it, because it fires before
 * WordPress has decided which sizes to build at all. Flipping it globally
 * would also convert a theme's own thumbnail sizes and anything another
 * plugin registers, which is a bigger, riskier change than "these two
 * sizes should be WebP" and not what was actually asked for.
 *
 * So this generates the WebP copies itself, after WordPress has already
 * built its normal JPEG/PNG sub-sizes, and points ONLY the two sizes this
 * plugin owns (self::COURSE_THUMBNAIL, self::AVATAR) at them - every other
 * registered size on the site is untouched.
 *
 * WHY AFTER, NOT INSTEAD OF, THE ORIGINAL SUB-SIZE
 *
 * The original JPEG/PNG sub-size is left in place rather than deleted.
 * wp_get_attachment_image() for these two size keys will still resolve to
 * the WebP file (the metadata is rewritten to point at it), but anything
 * outside WordPress's own API that expects a literal file on disk at the
 * path WordPress would normally have used - a CDN rewrite rule, a backup
 * script, another plugin reading attachment metadata by hand - still finds
 * one. Deleting it would be a smaller directory for a real, if narrow, risk
 * of breaking something this class has no way to see.
 */
final class ImageSizes
{
    public const COURSE_THUMBNAIL = 'turgee_course_thumbnail';

    public const AVATAR = 'turgee_avatar';

    /** Which of our sizes get converted, and their crop dimensions. */
    private const SIZES = [
        self::COURSE_THUMBNAIL => ['width' => 480, 'height' => 270, 'crop' => true],
        self::AVATAR           => ['width' => 96, 'height' => 96, 'crop' => true],
    ];

    public static function boot(): void
    {
        add_action('after_setup_theme', [self::class, 'register']);
        add_filter('wp_generate_attachment_metadata', [self::class, 'convertToWebp'], 10, 2);
        add_filter('wp_get_attachment_metadata', [self::class, 'aliasLegacySizes']);
    }

    /**
     * Images uploaded while this plugin was Turgor LMS have these crops
     * stored under the old size names (tg_course_thumbnail, tg_avatar).
     * Answers the new names with those files until the image is
     * regenerated, instead of falling back to the full-size original.
     *
     * @param mixed $metadata
     * @return mixed
     */
    public static function aliasLegacySizes($metadata)
    {
        if (! is_array($metadata) || ! isset($metadata['sizes']) || ! is_array($metadata['sizes'])) {
            return $metadata;
        }

        foreach (array_keys(self::SIZES) as $name) {
            $legacy = 'tg_' . substr($name, strlen('turgee_'));

            if (! isset($metadata['sizes'][$name]) && isset($metadata['sizes'][$legacy])) {
                $metadata['sizes'][$name] = $metadata['sizes'][$legacy];
            }
        }

        return $metadata;
    }

    public static function register(): void
    {
        foreach (self::SIZES as $name => $dimensions) {
            add_image_size($name, $dimensions['width'], $dimensions['height'], $dimensions['crop']);
        }
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public static function convertToWebp(array $metadata, int $attachmentId): array
    {
        // Only images WordPress actually built sub-sizes for - an upload
        // that failed earlier in the pipeline, or a non-image attachment
        // this filter still technically fires for (a PDF's preview, for
        // instance), has nothing here worth touching.
        if (! isset($metadata['sizes']) || ! is_array($metadata['sizes'])) {
            return $metadata;
        }

        $file = get_attached_file($attachmentId);

        if ($file === false || $file === '') {
            return $metadata;
        }

        $uploadDir = trailingslashit(dirname($file));

        foreach (self::SIZES as $name => $dimensions) {
            if (! isset($metadata['sizes'][$name]['file'])) {
                continue;
            }

            $sourcePath = $uploadDir . $metadata['sizes'][$name]['file'];
            $webpPath   = self::asWebpPath($sourcePath);

            if ($webpPath === null) {
                continue;
            }

            $result = self::writeWebp($sourcePath, $webpPath, $dimensions);

            if ($result === null) {
                // The JPEG/PNG WordPress already built stands as-is - a
                // WebP conversion that failed (an editor that cannot
                // encode WebP, a read-only uploads directory) must not
                // turn a successful upload into a broken one.
                continue;
            }

            $metadata['sizes'][$name] = array_merge($metadata['sizes'][$name], [
                'file'     => basename($webpPath),
                'mime-type' => 'image/webp',
                'filesize' => $result['filesize'],
            ]);
        }

        return $metadata;
    }

    /**
     * @param array{width:int, height:int, crop:bool} $dimensions
     * @return array{filesize:int}|null
     */
    private static function writeWebp(string $sourcePath, string $webpPath, array $dimensions): ?array
    {
        if (! is_file($sourcePath)) {
            return null;
        }

        $editor = wp_get_image_editor($sourcePath);

        if (is_wp_error($editor) || ! $editor->supports_mime_type('image/webp')) {
            return null;
        }

        $resized = $editor->resize($dimensions['width'], $dimensions['height'], $dimensions['crop']);

        if (is_wp_error($resized)) {
            return null;
        }

        $saved = $editor->save($webpPath, 'image/webp');

        if (is_wp_error($saved)) {
            return null;
        }

        // The JPEG/PNG WordPress built for this size stays on disk - see
        // the class docblock for why this is deliberate, not an oversight.
        return ['filesize' => (int) ($saved['filesize'] ?? 0)];
    }

    /**
     * $source.jpg -> $source.webp, or null when $source has no extension
     * to replace (nothing this plugin's own sizes would ever produce, but
     * a filename WordPress handed back either way, not one this class
     * chose).
     */
    private static function asWebpPath(string $source): ?string
    {
        $extension = pathinfo($source, PATHINFO_EXTENSION);

        if ($extension === '') {
            return null;
        }

        return substr($source, 0, -strlen($extension)) . 'webp';
    }
}
