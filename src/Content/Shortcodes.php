<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;
use Turgor\LMS\Auth\AuthAssets;
use Turgor\LMS\Render\Breadcrumbs;
use Turgor\LMS\Render\CourseContent;
use Turgor\LMS\Render\CourseList;
use Turgor\LMS\Render\CourseInfobar;
use Turgor\LMS\Render\FrontEndLogin;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Render\Profile;
use Turgor\LMS\Render\QuizList;
use Turgor\LMS\Schema\BrandMigration;

/**
 * The plugin's shortcodes.
 *
 * EVERY NAME HERE IS OUR OWN. LearnDash's shortcodes are not answered under
 * their names - a plugin declaring another plugin's shortcodes is what the
 * prefix rule exists to prevent. A page migrated from LearnDash swaps
 * `[ld_profile]` for `[turgee_profile]` and `[learndash_login]` for
 * `[turgee_login]`; the Migration pre-check (Preflight::learnDashShortcodes())
 * lists every LearnDash shortcode a site's pages use, and the name to use
 * instead, before anything is switched off - an unknown shortcode is not
 * hidden, WordPress prints it as text.
 *
 * `turgee_courses` IS NOT A LEARNDASH REPLAY
 *
 * the site owner, directly: "how to show courses in any page" - there was no way to
 * embed a course listing anywhere on the site before this, LearnDash never
 * had an equivalent this content used. The catalog itself (Turgor Exam Engine Pro's
 * Render\CourseCatalog) is a Products feature and moved there - see its own
 * docblock for exactly which products it does and does not cover.
 *
 * SAME RULE AS EVERYTHING ELSE HERE, for the two LearnDash names
 *
 * `shortcode_exists()` is the guard for `ld_profile`/`learndash_login`. While
 * LearnDash is active those two register nothing at all, and add_shortcode()
 * would otherwise overwrite LearnDash's handler silently - add_shortcode has
 * no notion of a collision, it simply replaces whatever was in the array.
 * `turgee_courses` has no LearnDash name to collide with, so it always
 * registers.
 *
 * THE REST (`turgee_course_progress`, `turgee_course_content`, `turgee_if_logged_in`,
 * `turgee_if_logged_out`) ARE NOT NEW RENDERING
 *
 * Every one of these calls a renderer that already existed for the
 * Elementor-widget version of the same feature (CourseInfobar,
 * CourseContent). A site not built in Elementor - or a page with no
 * theme-builder template at all - had no way to place a progress bar or a
 * syllabus anywhere. Same reasoning as `turgee_courses`: a gap this content had
 * no LearnDash-era equivalent for, not a shortcode standing in for one.
 *
 * The logged-in/logged-out pair answers directly to a module Uncanny's own
 * (free) LearnDash Toolkit ships - "Show or Hide Content" - reviewed on
 * request rather than guessed at, and implemented the same way everything
 * else in this plugin is: reading tg_* and existing renderers, not
 * LearnDash's data.
 *
 * `turgee_certificate(s)`, `turgee_continue_learning`, `turgee_my_courses` and
 * `turgee_time_spent` ARE NOT HERE
 *
 * Turgor Exam Engine Pro registers those four, one priority later on the same
 * `init` hook - see that plugin's own Content\Shortcodes. Free never
 * checks whether Pro is installed; it simply never claims those tags.
 */
final class Shortcodes
{
    /**
     * Tag => handler.
     *
     * @return array<string, callable>
     */
    public static function supplies(): array
    {
        return [
            'turgee_profile'         => [self::class, 'profile'],
            'turgee_courses'         => [self::class, 'courses'],
            'turgee_quizzes'         => [self::class, 'quizzes'],
            'turgee_course_progress' => [self::class, 'courseProgress'],
            'turgee_course_content'  => [self::class, 'courseContent'],
            'turgee_if_logged_in'    => [self::class, 'ifLoggedIn'],
            'turgee_if_logged_out'   => [self::class, 'ifLoggedOut'],
            'turgee_breadcrumbs'     => [self::class, 'breadcrumbs'],
            'turgee_login'           => [self::class, 'frontEndLogin'],
        ];
    }

    public static function boot(): void
    {
        // `init` at a late priority, after LearnDash has registered its own on
        // the default one. At equal priority the winner would be load order,
        // which is a coincidence rather than a rule.
        add_action('init', [self::class, 'register'], 20);

        // After every turgee_ shortcode exists, Pro's included.
        add_action('init', [self::class, 'registerLegacyNames'], 99);
    }

    /**
     * On a site that ran this plugin as Turgor LMS, its pages and Elementor
     * templates still contain [tg_quiz], [tg_courses] and the rest. Each
     * old name answers with the same handler as its turgee_ name, so those
     * pages keep working without anyone editing them. A fresh install never
     * registers the old names.
     */
    public static function legacyName(string $tag): string
    {
        return 'tg_' . substr($tag, strlen('turgee_'));
    }

    public static function registerLegacyNames(): void
    {
        global $shortcode_tags;

        if (get_option(BrandMigration::LEGACY_SITE_OPTION) !== 'yes') {
            return;
        }

        foreach ((array) $shortcode_tags as $tag => $handler) {
            if (! str_starts_with((string) $tag, 'turgee_')) {
                continue;
            }

            $legacy = self::legacyName((string) $tag);

            if (! shortcode_exists($legacy)) {
                add_shortcode($legacy, $handler);
            }
        }
    }

    public static function register(): void
    {
        foreach (self::supplies() as $tag => $handler) {
            if (shortcode_exists($tag)) {
                continue;
            }

            add_shortcode($tag, self::escaped($handler));
        }
    }

    /**
     * $handler with its output passed through Kses::html() - every value in
     * it is escaped where it is built, and this keeps the returned markup to
     * the allowlist as well.
     */
    public static function escaped(callable $handler): callable
    {
        return static fn ($atts = [], $content = null, string $tag = ''): string
            => Kses::html((string) $handler($atts, $content, $tag));
    }

    public static function profile(): string
    {
        return Profile::html(get_current_user_id());
    }

    /**
     * `[turgee_courses]` - drop this into any page, post, or Elementor
     * "Shortcode" widget to show the course catalog there. Same renderer
     * for a guest and a logged-in student.
     *
     * Without Pro this is Render\CourseList, a grid of published courses.
     * Turgor Exam Engine Pro swaps in its product storefront through
     * 'turgee_lms_course_catalog_html', which is handed the shortcode's
     * attributes as its third argument (ids, limit, columns, type in Pro).
     *
     * @param array<string, mixed>|string $atts
     */
    public static function courses($atts = []): string
    {
        $userId = get_current_user_id();

        // Turgor Exam Engine Pro answers this filter with its storefront
        // (products, prices, bundles). Without it, the plain course grid.
        if (has_filter('turgee_lms_course_catalog_html')) {
            return (string) apply_filters('turgee_lms_course_catalog_html', '', $userId, is_array($atts) ? $atts : []);
        }

        return CourseList::html($atts, $userId);
    }

    /**
     * `[turgee_quizzes]` - the standalone mock tests (quizzes open to every
     * signed-in student), as a card grid. See Render\QuizList.
     *
     * @param array<string, mixed>|string $atts
     */
    public static function quizzes($atts = []): string
    {
        return QuizList::html($atts, get_current_user_id());
    }

    /**
     * `[turgee_course_progress course_id="123"]` - the same bar CourseInfobar
     * puts on a templated course/lesson/topic/quiz page, embeddable
     * anywhere else: a plain page, a members' landing page, a page built
     * with no Elementor template at all.
     *
     * GUARDED BY renderedFor(), same as CoursePage - a course page that
     * already carries the Elementor widget (or this shortcode used twice)
     * must not get the bar a second time.
     *
     * @param array<string, mixed>|string $atts
     */
    public static function courseProgress($atts): string
    {
        $courseId = self::resolveCourseId((array) $atts);

        if ($courseId <= 0 || CourseInfobar::renderedFor($courseId)) {
            return '';
        }

        self::enqueue('course-page.css');

        return CourseInfobar::html($courseId, get_current_user_id());
    }

    /**
     * `[turgee_course_content course_id="123"]` - the syllabus, same rule as
     * `[turgee_course_progress]` above: same renderer as the widget, same
     * renderedFor() guard against showing it twice on one page.
     *
     * @param array<string, mixed>|string $atts
     */
    public static function courseContent($atts): string
    {
        $courseId = self::resolveCourseId((array) $atts);

        if ($courseId <= 0 || CourseContent::renderedFor($courseId)) {
            return '';
        }

        self::enqueue('course-page.css');

        return CourseContent::html($courseId, get_current_user_id());
    }

    private static function enqueue(string $file): void
    {
        wp_enqueue_style('turgee-' . basename($file, '.css'), Assets::url() . $file, [], Assets::version($file));
    }

    /**
     * `[turgee_if_logged_in]...[/turgee_if_logged_in]` and its opposite below -
     * answers to Uncanny's free "Show or Hide Content" module. A course
     * page commonly wants different copy for a visitor than for an
     * enrolled student (a "buy this course" block versus a welcome-back
     * one), and there was no way to do that without a page-builder
     * plugin's own conditional-visibility feature, if the theme's builder
     * even has one.
     *
     * do_shortcode() on the enclosed content, same as WordPress's own
     * `[caption]`: whatever is nested inside must still run through the
     * shortcode parser, or a shortcode placed inside this one would print
     * as literal text instead of rendering.
     *
     * @param array<string, mixed>|string $atts
     */
    public static function ifLoggedIn($atts, ?string $content = null): string
    {
        unset($atts);

        return is_user_logged_in() ? do_shortcode((string) $content) : '';
    }

    /**
     * @param array<string, mixed>|string $atts
     */
    public static function ifLoggedOut($atts, ?string $content = null): string
    {
        unset($atts);

        return is_user_logged_in() ? '' : do_shortcode((string) $content);
    }

    /**
     * `[turgee_login]` - a login form that can also recover a forgotten
     * password without ever leaving the site's own pages for wp-login.php.
     * Answers to Uncanny's free "Front End Login" module - see
     * FrontEndLogin's own docblock for exactly what that module includes
     * that this deliberately does not (reCAPTCHA, registration).
     *
     * A SEPARATE TAG FROM `learndash_login`, ON PURPOSE. That one is a
     * LearnDash name this site's own content already uses and stands aside
     * for while LearnDash answers to it - see the class docblock. This is
     * a new capability, not a replacement for existing content, so it gets
     * its own name rather than silently changing what an existing page
     * shows.
     */
    public static function frontEndLogin(): string
    {
        self::enqueue('login.css');
        AuthAssets::enqueuePasswordToggle();

        return FrontEndLogin::html();
    }

    /**
     * `[turgee_breadcrumbs]` - Course > Lesson > Topic > Quiz, on whichever of
     * those four the current page is. Answers to Uncanny's free "LearnDash
     * Breadcrumbs" module.
     */
    public static function breadcrumbs(): string
    {
        $postId = get_the_ID();

        if ($postId === false) {
            return '';
        }

        self::enqueue('breadcrumbs.css');

        return Breadcrumbs::html((int) $postId);
    }

    /**
     * The course a shortcode with no explicit `course_id` is about: the
     * attribute if given, otherwise whatever course the current page
     * resolves to - a course page itself, or the course a lesson, topic or
     * quiz page belongs to. Exactly ElementorWidgets::courseIdFor()'s own
     * rule, because a shortcode placed on the same page as the widget must
     * resolve to the same course or the renderedFor() guards above would be
     * comparing answers to two different questions.
     *
     * @param array<string, mixed> $atts
     */
    private static function resolveCourseId(array $atts): int
    {
        $atts     = shortcode_atts(['course_id' => 0], $atts);
        $courseId = (int) $atts['course_id'];

        if ($courseId > 0) {
            return $courseId;
        }

        $postId = get_the_ID();

        return $postId !== false
            ? ElementorWidgets::courseIdFor((int) $postId, get_current_user_id())
            : 0;
    }
}
