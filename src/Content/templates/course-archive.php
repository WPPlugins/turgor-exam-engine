<?php
/**
 * The course archive for a classic theme: its header and footer around the grid.
 *
 * @package TurgorExamEngine
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

get_header();
?>
<main id="primary" class="site-main tg-course-archive" style="max-width:1100px;margin:0 auto;padding:2rem 1.25rem 3rem">
	<h1 class="page-title"><?php echo esc_html__('Courses', 'turgor-exam-engine'); ?></h1>
	<?php echo do_shortcode('[turgee_courses]'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the shortcode returns escaped markup ?>
</main>
<?php
get_footer();
