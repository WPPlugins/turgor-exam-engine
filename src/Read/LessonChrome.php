<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The stylesheet for every lesson body the mobile app shows.
 *
 * It lives in assets/lesson-app.css and travels as its own `content_css`
 * field of GET lb/v1/lessons/{id}, beside the lesson HTML rather than inside
 * it: that endpoint returns JSON to the app's WebView, which has no
 * stylesheet of its own, so the app wraps the two together itself. Nothing
 * here is printed on a WordPress page.
 *
 * CARRIED ACROSS VERBATIM, ON PURPOSE
 *
 * This is not a stylesheet anyone designed in one sitting. It is a record of
 * specific failures found on real phones: a rule that was a no-op for months
 * because it targeted `.lb-hero`, a class that never appears in lesson markup;
 * a full-bleed trick abandoned because the app's own JavaScript sets an inline
 * `max-width: 100% !important` that no external rule can outrank; a `li p`
 * exclusion removed once it turned out to be protecting a card pattern rather
 * than a list; a 5px asymmetry that was invisible until text was justified.
 *
 * Tidying it would re-earn all of that. It moves as it is, with its reasoning
 * intact, and it is isolated in its own class so the pipeline next door stays
 * readable.
 *
 * The `!important` everywhere is also deliberate: this has to outrank both
 * LearnDash's theme output and whatever a chapter's own author wrote.
 */
final class LessonChrome
{
    /** The stylesheet's text, for the `content_css` field. */
    public static function css(): string
    {
        $file = plugin_dir_path(TURGEE_FILE) . 'assets/lesson-app.css';

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in this plugin, returned as JSON data, never printed.
        $css = is_readable($file) ? file_get_contents($file) : false;

        $css = is_string($css) ? $css : '';

        /**
         * The stylesheet the app gets beside every lesson body, for an add-on
         * that adds its own blocks' rules (Course Studio's learning blocks).
         * Add to it; this one is a record of phone fixes (see above).
         *
         * @param string $css
         */
        return (string) apply_filters('turgee_lesson_app_css', $css);
    }
}
