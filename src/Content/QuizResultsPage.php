<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Read\DashboardReader;
use Turgor\LMS\Read\QuizResultsReader;

/**
 * `[turgee_quiz_results]` - a student's own score history as a bar chart.
 *
 * CHART.JS LOADS ON THIS ONE PAGE, NOT SITE-WIDE. wp_enqueue_scripts runs
 * on every front-end request, so the guard in maybeEnqueueChart() - is
 * this actually a singular page, and does ITS OWN post_content actually
 * carry the shortcode - has to run before a single byte of Chart.js is
 * queued. Loading a charting library that ninety-nine percent of page
 * views never use would be the exact mistake Icon exists to avoid for
 * icon fonts, aimed at a JS library instead of a font file.
 *
 * CHART.JS IS BUNDLED AT assets/vendor/chart.umd.min.js - the real,
 * official 4.5.1 UMD build from the "chart.js" npm package
 * (dist/chart.umd.min.js), fetched directly rather than reconstructed,
 * with its MIT licence alongside it at chart.js.LICENSE.txt. Updating it
 * later is replacing that one file with a newer release's same build;
 * self::CHART_VERSION below is the version string enqueued, not
 * something Assets::version() derives, because a vendored library's
 * cache key is the release you pinned, not this plugin's own file mtime.
 *
 * THE DATA IS REAL, NOT SAMPLE DATA. wp_localize_script below passes
 * QuizResultsReader::percentages() run through the exact same
 * DashboardReader::distribution() bucketing the admin Reports page
 * already uses for a whole class - see QuizResultsReader's own docblock
 * for how the two differ.
 */
final class QuizResultsPage
{
    public const SHORTCODE = 'turgee_quiz_results';

    /** The block that renders the same shortcode; "Create the standard pages" uses it. */
    public const BLOCK = 'turgor-exam-engine/quiz-results';

    public const HANDLE = 'turgee-quiz-results';

    /** The exact chart.umd.min.js release vendored at assets/vendor/. */
    public const CHART_VERSION = '4.5.1';

    public static function boot(): void
    {
        add_shortcode(self::SHORTCODE, [self::class, 'shortcode']);
        add_action('wp_enqueue_scripts', [self::class, 'maybeEnqueueChart']);
    }

    public static function shortcode(): string
    {
        if (get_current_user_id() <= 0) {
            return '<p class="tg-quiz-results__signin">'
                . esc_html__('Sign in to see your quiz results.', 'turgor-exam-engine')
                . '</p>';
        }

        return Kses::html('<div class="tg-quiz-results"><canvas data-tg-quiz-results></canvas></div>');
    }

    /**
     * Reached only when THIS request is a single post/page whose OWN
     * content contains the shortcode - has_shortcode() on a page built
     * from Elementor or a page builder that stores the shortcode inside a
     * nested JSON blob rather than post_content directly will not match,
     * the same limitation QuizPage's own probe accepts for the same
     * reason: correct for the common case, and a missed match here costs
     * a chart, not a security check.
     */
    public static function maybeEnqueueChart(): void
    {
        if (! is_singular()) {
            return;
        }

        $post = get_post();

        if ($post === null || (
            ! has_shortcode($post->post_content, self::SHORTCODE)
            && ! has_shortcode($post->post_content, Shortcodes::legacyName(self::SHORTCODE))
            && ! has_block(self::BLOCK, $post)
        )) {
            return;
        }

        wp_enqueue_script(
            'turgee-chartjs',
            Assets::url() . 'vendor/chart.umd.min.js',
            [],
            self::CHART_VERSION,
            true
        );

        wp_enqueue_script(
            self::HANDLE,
            Assets::url() . 'quiz-results.js',
            ['turgee-chartjs'],
            Assets::version('quiz-results.js'),
            true
        );

        $distribution = DashboardReader::distribution(QuizResultsReader::percentages(get_current_user_id()));

        wp_localize_script(self::HANDLE, 'turgeeQuizResults', [
            'labels'  => array_keys($distribution),
            'counts'  => array_values($distribution),
            'strings' => [
                'title' => __('Your quiz results', 'turgor-exam-engine'),
                'empty' => __('Sit a quiz to see your results here.', 'turgor-exam-engine'),
            ],
        ]);
    }
}
