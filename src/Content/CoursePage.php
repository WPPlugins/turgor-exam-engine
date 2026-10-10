<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Assets;
use Turgor\LMS\Render\CourseContent;
use Turgor\LMS\Render\CourseInfobar;
use Turgor\LMS\Render\CoursePurchase;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Write\FreeEnrollment;
use Throwable;

/**
 * The course page: progress, then the syllabus.
 *
 * THE OPPOSITE OF LessonPage, AND DELIBERATELY SO
 *
 * A lesson page is gated, because the lesson IS the product. A course page is
 * the shop window: it is where somebody who has bought nothing lands, reads
 * what the course covers, and decides. Locking it would shut the door on the
 * sale.
 *
 * So there is no access check here at all, and that is a decision rather than
 * an omission. The syllabus is titles and links; every one of those links goes
 * to a lesson that IS gated. LearnDash made the same call - its course page
 * shows the lesson list to visitors who cannot open a single one of them.
 *
 * WHAT WAS MISSING
 *
 * Nothing rendered a course. `Render\CourseContent` was built and proven - 61
 * links and 24 steps against the live course 18609 - but it could only be
 * reached as an Elementor widget answering to `ld-course-content`. A course
 * page whose template does not carry that widget got the post's own content
 * and nothing else: no lesson list, so no way into the course at all.
 *
 * TWO SYLLABI IS WORSE THAN ONE IN THE WRONG PLACE
 *
 * Four theme-builder templates on this site carry those widgets, and this
 * plugin now answers to their names. On a templated page the syllabus arrives
 * through the widget; on an untemplated one it does not arrive at all.
 *
 * Whether the widget renders before or after `the_content` depends on where
 * somebody dragged it in the template, which is not knowable from here. So
 * neither renderer assumes: each marks the course it has rendered, and this
 * one stands down for anything already on the page. Placement can be wrong and
 * be fixed by moving a widget. Duplication prints 61 links twice.
 */
final class CoursePage
{
    /**
     * LearnDash's own shortcode, used only as a probe. Same approach as
     * LessonPage, and the same caveat: if we ever register this tag
     * ourselves, this needs the ownership check QuizPage grew.
     */
    public const LEARNDASH_PROBE = 'ld_course_content';

    public const HANDLE = 'turgee-course-page';

    public static function boot(): void
    {
        add_filter('the_content', [self::class, 'filterContent'], 20);
        add_action('wp_enqueue_scripts', [self::class, 'registerAssets']);

        // Both hooks, same reasoning as LessonPage's Mark Complete: the
        // logged-out one exists to REFUSE, not to fall through to
        // admin-post.php's own blank-page default. The matching free-
        // PRODUCT pair (FREE_PRODUCT_ACTION) moved to Turgor Exam Engine Pro along
        // with Products - Pro registers its own admin_post_* handlers.
        add_action('admin_post_' . CoursePurchase::FREE_COURSE_ACTION, [self::class, 'handleFreeCourseEnroll']);
        add_action('admin_post_nopriv_' . CoursePurchase::FREE_COURSE_ACTION, [self::class, 'handleFreeCourseEnroll']);
    }

    public static function filterContent(string $content): string
    {
        $inScope = is_singular(Types::course()) && in_the_loop() && is_main_query();

        if (! $inScope || self::learnDashIsRendering()) {
            return $content;
        }

        /**
         * Filters whether this plugin appends the course page furniture.
         *
         * For a site whose template already places the widgets exactly where
         * it wants them and would rather this stayed out of the way.
         *
         * @param bool $render True to render, which is the default.
         */
        if (! (bool) apply_filters('turgee_render_course_page', true)) {
            return $content;
        }

        return $content . Kses::html(self::furniture((int) get_the_ID(), get_current_user_id()));
    }

    /**
     * The bar and the syllabus, minus anything already on the page.
     *
     * Public and taking its arguments so the composition can be tested without
     * a rendered page - the ordering rule above is the part with something to
     * get wrong, and it is invisible from a screenshot until it is wrong twice.
     */
    public static function furniture(int $courseId, int $userId): string
    {
        if ($courseId <= 0) {
            return '';
        }

        $html = '';

        // Above the progress bar and syllabus, on purpose: a visitor deciding
        // whether to buy should not have to scroll past a stranger's-eye-view
        // of a course they cannot open yet.
        $html .= CoursePurchase::html($courseId, $userId);

        if (! CourseInfobar::renderedFor($courseId)) {
            $html .= CourseInfobar::html($courseId, $userId);
        }

        if (! CourseContent::renderedFor($courseId)) {
            $html .= CourseContent::html($courseId, $userId);
        }

        /**
         * Filters the ratings block appended below the syllabus.
         *
         * BELOW the syllabus, unlike the purchase CTA above it: what a course
         * covers is what somebody came to read, and what other students
         * thought of it is what settles the decision afterwards.
         *
         * Turgor Exam Engine Pro answers this - star ratings are a Pro feature, and
         * this plugin returns the empty string rather than an upsell, because
         * the middle of a course page is not somewhere to advertise to a
         * visitor who came to read about the course. Same shape as
         * 'turgee_lms_course_purchase_cta' above.
         *
         * @param string $html     What to append. '' by default.
         * @param int    $courseId The course being rendered.
         * @param int    $userId   The reader. 0 when signed out.
         */
        $html .= (string) apply_filters('turgee_lms_course_rating_html', '', $courseId, $userId);

        return $html === '' ? '' : '<div class="tg-course-page">' . $html . '</div>';
    }

    public static function learnDashIsRendering(): bool
    {
        return shortcode_exists(self::LEARNDASH_PROBE);
    }

    /**
     * Where this stylesheet is needed: Types::all().
     *
     * NOT just the course page. The `ld-course-infobar` and
     * `ld-course-content` widgets are carried by the lesson, topic and quiz
     * templates too, so the markup they produce appears on all four - and
     * until now nothing styled it anywhere, which is why the syllabus renders
     * as a bare bullet list.
     */
    public static function registerAssets(): void
    {
        // Loading a stylesheet on every page of a site to serve four post
        // types is bytes nobody asked for on the checkout and the blog.
        if (! is_singular(Types::all())) {
            return;
        }

        wp_enqueue_style(
            self::HANDLE,
            Assets::url() . 'course-page.css',
            [],
            Assets::version('course-page.css')
        );

        // The ratings block and the report disclosure are Turgor Exam Engine Pro
        // features, so their stylesheet is Pro's and is enqueued by Pro's own
        // Render\CourseRating - against THIS list of post types, read from
        // Types::all() rather than copied, so the two plugins cannot
        // disagree about which pages the markup lands on.

        // The certificate widget's stylesheet is Pro's too (certificates
        // are a Pro feature); Pro's own Content\Shortcodes enqueues it.
    }

    /**
     * Self-enrolling in ONE course posted from CoursePurchase's free-course
     * form. EVERY CHECK IS REPEATED inside FreeEnrollment::course() - the
     * button is only drawn when it applies, which is a fact about the page,
     * not the request, and anybody can POST to admin-post.php.
     */
    public static function handleFreeCourseEnroll(): void
    {
        $nonce = isset($_POST['_wpnonce']) ? sanitize_key(wp_unslash($_POST['_wpnonce'])) : '';

        if (wp_verify_nonce($nonce, CoursePurchase::FREE_COURSE_NONCE) === false) {
            // Back to the page the form was on, e.g. after an expired nonce.
            wp_safe_redirect(wp_get_referer() ?: home_url('/'));
            exit;
        }

        $courseId = isset($_POST['turgee_course']) ? absint($_POST['turgee_course']) : 0;

        if ($courseId <= 0) {
            wp_safe_redirect(self::back($courseId));
            exit;
        }

        try {
            FreeEnrollment::course(get_current_user_id(), $courseId);
        } catch (Throwable $e) {
            // Nothing was written - the student is returned to the course
            // page they were on, unlocked if the grant actually happened
            // before whatever failed, still locked (with the button still
            // there to press again) if it did not.
        }

        wp_safe_redirect(self::back($courseId));
        exit;
    }

    /**
     * handleFreeProductEnroll() moved to Turgor Exam Engine Pro's own
     * Content\ProductPurchase, along with the FREE_PRODUCT_ACTION admin-post
     * registration and FreeEnrollment::product() - all Products-entity code.
     */

    private static function back(int $courseId): string
    {
        $url = $courseId > 0 ? (string) get_permalink($courseId) : '';

        return $url === '' ? home_url('/') : $url;
    }

    private static function pluginFile(): string
    {
        return defined('TURGEE_FILE')
            ? (string) TURGEE_FILE
            : dirname(__DIR__, 2) . '/turgor-exam-engine.php';
    }
}
