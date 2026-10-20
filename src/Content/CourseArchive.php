<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The all-courses page (the course archive, usually /courses/) shown as the
 * course grid.
 *
 * WHY: left to the theme, the archive is a plain list of post titles with a
 * "Read More" link under each, which is what a visitor met after pressing
 * "View all courses". The grid already exists as [turgee_courses]; this puts it
 * on the archive so the address every site already has looks like the product.
 *
 * Both kinds of theme are handled: a block theme gets a template made of its own
 * header and footer parts around the course-list block; a classic theme gets
 * get_header() and get_footer() around the shortcode.
 *
 * A site that wants its own archive can switch this off with the filter
 * `turgee_course_archive_grid`, or simply make a page with the course list on it.
 */
final class CourseArchive
{
    public static function boot(): void
    {
        add_filter('template_include', [self::class, 'template'], 99);
    }

    /**
     * @param string $template The template WordPress chose.
     */
    public static function template($template): string
    {
        $template = (string) $template;

        if (! is_post_type_archive(Types::course())) {
            return $template;
        }

        /**
         * Whether the course archive shows the course grid.
         *
         * @param bool $show Default true.
         */
        if (! apply_filters('turgee_course_archive_grid', true)) {
            return $template;
        }

        if (function_exists('wp_is_block_theme') && wp_is_block_theme()) {
            global $_wp_current_template_content;

            // The same route WordPress takes for a block template: content in
            // this global, the canvas file as the template.
            // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core's own global, how block templates are rendered
            $_wp_current_template_content = self::blockTemplate();

            return ABSPATH . WPINC . '/template-canvas.php';
        }

        return plugin_dir_path(TURGEE_FILE) . 'src/Content/templates/course-archive.php';
    }

    public static function blockTemplate(): string
    {
        return '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
            . '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"},"style":{"spacing":{"padding":{"top":"2rem","bottom":"3rem"}}}} -->'
            . '<main class="wp-block-group" style="padding-top:2rem;padding-bottom:3rem">'
            . '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">' . esc_html__('Courses', 'turgor-exam-engine') . '</h1><!-- /wp:heading -->'
            . '<!-- wp:turgor-exam-engine/courses /-->'
            . '</main><!-- /wp:group -->'
            . '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->';
    }
}
