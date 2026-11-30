<?php
declare(strict_types=1);

namespace Turgor\LMS\Content;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Access\Drip;
use Turgor\LMS\Access\FreeCourseAccess;
use Turgor\LMS\Assets;
use Turgor\LMS\Read\LessonVideoReader;
use Turgor\LMS\Render\AssignmentForm;
use Turgor\LMS\Render\Kses;
use Turgor\LMS\Render\LessonVideoPlayer;
use Turgor\LMS\Render\LessonVideoTag;
use Turgor\LMS\Render\StepChrome;
use Turgor\LMS\Render\StepContents;
use Turgor\LMS\Write\CompleteLesson;
use Throwable;

/**
 * Lesson and topic pages: locking them, and letting a student finish one.
 *
 * THE SERIOUS ONE. REMOVING LEARNDASH PUBLISHES EVERY PAID LESSON.
 *
 * LearnDash does not "add" anything to a lesson page. class-ld-cpt-instance.php
 * filters `the_content` and REPLACES it wholesale with template output, and
 * that template decides whether to print the body at all - `$show_content =
 * $model->is_content_visible( $user_id )`.
 *
 * Take the filter away and WordPress does what it always does: prints
 * post_content. For a lesson, post_content IS the lesson. So the moment
 * LearnDash is deactivated, every lesson and topic of every paid course
 * becomes readable by anybody with the URL - returning 200, looking entirely
 * normal, with nothing anywhere saying it should not have.
 *
 * Nothing measured so far would have caught it. The post types survive, the
 * URLs resolve, the widgets render, and that is exactly the problem: the page
 * works. It is the one deactivation consequence that is worse when everything
 * else goes right.
 *
 * That is why the gate is the first thing in this class and the navigation is
 * the second.
 *
 * FAIL CLOSED, AND FAIL CLOSED ON ERRORS TOO
 *
 * A step belonging to no course is refused for ordinary users - see
 * CourseAccess::userCanReadStep, which already draws that line and lets staff
 * through so content mid-edit can still be opened.
 *
 * MARK COMPLETE IS A FORM POST
 *
 * Not fetch. This is one button recording one fact: a plain POST to
 * admin-post.php works with JavaScript off, needs no nonce baked into a page
 * that would then have to be uncacheable, and survives a double-click because
 * it redirects.
 *
 * SAME STANDING-ASIDE RULE AS EVERYTHING ELSE HERE
 *
 * While LearnDash is active it is still doing all of this, so this class does
 * nothing at all. Both would mean two Mark Complete buttons and two lock
 * messages on one page.
 */
final class LessonPage
{
    /** The post types LearnDash gates and we must gate in its place. */


    /**
     * LearnDash's own shortcode, used only as a probe for whether LearnDash is
     * still rendering course content. Same approach as QuizPage.
     */
    public const LEARNDASH_PROBE = 'ld_course_content';

    public const HANDLE = 'turgee-step-chrome';

    public static function boot(): void
    {
        add_filter('the_content', [self::class, 'filterContent'], 20);
        add_action('wp_enqueue_scripts', [self::class, 'registerAssets']);
        add_action('template_redirect', [self::class, 'noPageCacheForSignedVideos']);

        // Both hooks. The logged-out one exists to REFUSE - without it a
        // signed-out POST falls through to admin-post.php's default, which is
        // a blank page rather than an answer.
        add_action('admin_post_' . StepChrome::ACTION, [self::class, 'handleComplete']);
        add_action('admin_post_nopriv_' . StepChrome::ACTION, [self::class, 'handleComplete']);

        add_filter('previous_post_link', [self::class, 'filterThemeNavigation'], 10, 1);
        add_filter('next_post_link', [self::class, 'filterThemeNavigation'], 10, 1);
    }

    /**
     * Removes the THEME's Previous/Next on lesson and topic pages.
     *
     * REPORTED AS "NEXT SAYS I AM NOT ENROLLED", AND IT WAS NOT OUR NEXT.
     *
     * The theme prints its own post navigation under every single post. It
     * walks WordPress post order - adjacent by date, across every lesson on
     * the site - and has no idea courses exist. So an enrolled student reading
     * course A gets a Next that hands them a lesson from course B, or a stray
     * lesson in no course at all, and our lock correctly refuses them. The
     * navigation created the dead end; the lock just reported it.
     *
     * Two links sitting inches apart, one course-aware and one not, is worse
     * than either alone: whichever a student clicks is a coin toss, and the
     * broken one looks exactly as official as the working one.
     *
     * StepChrome already supplies Previous and Next from the course outline,
     * so nothing is lost. Where the chrome renders nothing - a step in no
     * course - a student has no business navigating from there anyway.
     *
     * Filterable because it is somebody's theme and this is a visible change
     * to it: return false from `turgee_hide_theme_step_navigation` to put the
     * theme's links back.
     */
    public static function filterThemeNavigation(string $link): string
    {
        if (! is_singular(Types::steps()) || self::learnDashIsRendering()) {
            return $link;
        }

        /**
         * Filters whether the theme's own post navigation is hidden on lesson
         * and topic pages.
         *
         * @param bool $hide True to hide it, which is the default.
         */
        return (bool) apply_filters('turgee_hide_theme_step_navigation', true) ? '' : $link;
    }

    /**
     * A lesson page whose videos have signed, expiring addresses must not
     * be kept by a page cache.
     *
     * Video hosting (Turgor Exam Engine Pro, answering
     * turgee_lesson_video_url) gives each reader a link that stops working
     * after a while. A caching plugin that stores the page serves those
     * links to later readers - after they expired, or to someone the link
     * was never for. DONOTCACHEPAGE is the flag WP Super Cache, W3 Total
     * Cache, LiteSpeed Cache and others honour; the headers cover a proxy
     * or CDN in front of the site.
     *
     * Only when something signs the addresses and the page will show a
     * video: a plain media library file is the same for everyone, and a
     * page cache may keep it.
     */
    public static function noPageCacheForSignedVideos(): void
    {
        if (! is_singular(Types::steps()) || ! self::showsSignedVideos((int) get_queried_object_id(), get_current_user_id())) {
            return;
        }

        if (! defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the shared flag caching plugins read; it cannot carry our prefix.
            define('DONOTCACHEPAGE', true);
        }

        if (! headers_sent()) {
            nocache_headers();
        }
    }

    /** Whether this reader's page for this step will carry signed video addresses. */
    public static function showsSignedVideos(int $stepId, int $userId): bool
    {
        return has_filter('turgee_lesson_video_url')
            && LessonVideoDisplay::onWebsite()
            && LessonVideoReader::stepsWithVideo([$stepId]) !== []
            && CourseAccess::userCanReadStep($userId, $stepId);
    }

    public static function filterContent(string $content): string
    {
        $inScope = is_singular(Types::steps()) && in_the_loop() && is_main_query();

        if (! $inScope || self::learnDashIsRendering()) {
            return $content;
        }

        $stepId = (int) get_the_ID();
        $userId = get_current_user_id();

        if (! CourseAccess::userCanReadStep($userId, $stepId)) {
            return Kses::html(self::locked($stepId, $userId));
        }

        FreeCourseAccess::recordOpen($userId, $stepId);

        // The course THIS READER is in, not whichever one sorts first. A
        // lesson shared between two courses would otherwise be given the
        // syllabus, the "Step 4 of 30" and the Next link of a course the
        // student is not on - and Next would land them on the lock.
        $courseId = (int) CourseAccess::courseIdForUserStep($userId, $stepId);

        /**
         * Filters the lesson body a reader who may open it is shown.
         *
         * Past the lock and nowhere before it: whatever this returns is the
         * lesson, so it is only asked once the reader is allowed it. Runs
         * before the videos are placed below, so a [turgee_video] tag in a
         * replacement body (rendered with do_shortcode) places its video as
         * one in the original does. Nothing in this plugin answers it; an
         * add-on can, to show the same lesson another way - in a second
         * language, for one.
         *
         * @param string $content  The lesson body, through the rest of the_content.
         * @param int    $stepId   The lesson or topic being read.
         * @param int    $courseId The course it is being read in. 0 if unknown.
         * @param int    $userId   The reader. 0 when signed out.
         */
        $content = (string) apply_filters('turgee_lesson_body', $content, $stepId, $courseId, $userId);

        /**
         * Filters what is shown above the lesson body, inside the lesson's
         * wrapper - a language switch, say. '' by default. Escaped on the way
         * out, like turgee_lms_step_report_html.
         *
         * @param string $html     What to show. '' by default.
         * @param int    $stepId   The lesson or topic being read.
         * @param int    $courseId The course it is being read in. 0 if unknown.
         * @param int    $userId   The reader. 0 when signed out.
         */
        $above = (string) apply_filters('turgee_lesson_above_body_html', '', $stepId, $courseId, $userId);

        // Contents BEFORE the chrome, and the order is the point. "What is in
        // this lesson" belongs with the lesson; "where am I and what is next"
        // belongs at the end of it. Putting Next above the lesson's own quiz
        // is how a student skips the quiz.
        /**
         * Filters what is appended below the step chrome.
         *
         * LAST, below Previous/Next, and that ordering is the same argument
         * the two lines above make. "Where am I and what is next" is what a
         * student who finished the lesson wants; "something here is wrong" is
         * what a much smaller number of them want, and putting it above the
         * navigation would sit a complaint form between every student and the
         * next lesson.
         *
         * Turgor Exam Engine Pro answers this with its "Report a problem with this
         * lesson" disclosure. This plugin returns the empty string - not an
         * upsell, which would be wedged under the lock, the contents and the
         * navigation on the one page a student is least interested in being
         * sold to.
         *
         * @param string $html     What to append. '' by default.
         * @param int    $stepId   The lesson or topic being read.
         * @param int    $courseId The course it is being read in. 0 if unknown.
         * @param int    $userId   The reader. 0 when signed out.
         */
        $appended = (string) apply_filters(
            'turgee_lms_step_report_html',
            '',
            $stepId,
            $courseId,
            $userId
        );

        // The lesson body is the post's own content, already through the
        // rest of the_content; everything appended here is escaped on the
        // way out, the filtered $appended included.
        // Each video plays where its [turgee_video n="2"] tag is in the
        // text (LessonVideoTag, run by do_shortcode before this filter);
        // any video with no tag goes ABOVE the lesson text, or BELOW it when
        // Settings > Videos inside lessons says so - still above the
        // contents and Previous / Mark Complete / Next. Only past the lock
        // above - a URL may be signed for whoever is reading.
        $placed = LessonVideoTag::placed($stepId);
        $player = '';

        // Settings > Videos inside lessons, "On the website" off: none.
        $videos = LessonVideoDisplay::onWebsite() ? LessonVideoReader::forStudent($stepId) : [];

        foreach ($videos as $video) {
            if (! isset($placed[$video['n']])) {
                $player .= Kses::html(LessonVideoPlayer::html($stepId, $video));
            }
        }

        // One wrapper the plugin owns, so step-chrome.css can hold the lesson
        // to a readable width under full-width and page-builder templates,
        // which otherwise run the text and the video edge to edge.
        $below = $player !== '' && LessonVideoDisplay::belowText();

        return '<div class="tg-lesson">'
            . Kses::html($above)
            . ($below ? '' : $player)
            . self::protect($content, $userId)
            . ($below ? $player : '')
            . Kses::html(
                StepContents::html($stepId, $courseId, $userId)
                . AssignmentForm::html($stepId, $userId)
                . StepChrome::html($courseId, $stepId, $userId)
                . $appended
                . StepChrome::stickyBar($courseId, $stepId, $userId)
            )
            . '</div>';
    }

    /**
     * Wraps the lesson BODY ONLY - never StepContents or StepChrome, which
     * are navigation, not material worth protecting, and would otherwise
     * stop a student selecting the Mark Complete button's own text.
     *
     * Whether to protect at all, and who is exempt (editors and admins),
     * is decided by Turgor Exam Engine Pro through 'turgee_lms_protect_content'.
     */
    private static function protect(string $content, int $userId): string
    {
        /**
         * Whether this visitor's lesson body should discourage copying.
         * Nothing in this plugin answers it; Turgor Exam Engine Pro does when its
         * content protection setting is on.
         *
         * @param bool $protect Default false.
         * @param int  $userId  The visitor.
         */
        if (! (bool) apply_filters('turgee_lms_protect_content', false, $userId)) {
            return $content;
        }

        return '<div class="tg-protected">' . $content . '</div>';
    }

    /**
     * What a visitor sees instead of the lesson.
     *
     * The BODY IS NOT IN THE PAGE. Not hidden with CSS, not collapsed behind a
     * click - absent from the response, because anything else is the lesson
     * published with a decoration on top.
     *
     * THREE REASONS, NOT TWO. A lesson in NO course is refused as well, and
     * telling that student they are "not enrolled on the course" is a claim
     * about enrolment that is simply false - there is no course to enrol on.
     * Seen on the site: a stray empty lesson, reached from the theme's own
     * post navigation, told a signed-in student to enrol on a course that does
     * not exist. They would ask support for access to nothing, and support
     * would go looking for it.
     */
    public static function locked(int $stepId, int $userId): string
    {
        if ($userId > 0 && CourseAccess::courseIdsForStep($stepId) === []) {
            $message = __(
                'This lesson is not part of any course yet, so there is nothing to open.',
                'turgor-exam-engine'
            );

            return '<div class="tg-locked tg-locked--orphan"><p>' . esc_html($message) . '</p></div>';
        }

        // Enrolled, but the lesson is on a drip schedule: say when it opens
        // rather than telling someone with access that they have none.
        $opens = $userId > 0 ? Drip::nextRelease($userId, $stepId) : null;

        if ($opens !== null && $opens > time()) {
            return '<div class="tg-locked tg-locked--drip"><p>' . esc_html(sprintf(
                /* translators: %s: the date and time the lesson opens */
                __('This lesson opens on %s.', 'turgor-exam-engine'),
                wp_date(get_option('date_format') . ' ' . get_option('time_format'), $opens)
            )) . '</p></div>';
        }

        $message = $userId > 0
            ? __('This lesson is part of a course you are not enrolled on.', 'turgor-exam-engine')
            : __('Please sign in to read this lesson.', 'turgor-exam-engine');

        $html = '<div class="tg-locked"><p>' . esc_html($message) . '</p>';

        if ($userId <= 0) {
            $html .= '<p>' . SignIn::link(__('Sign in', 'turgor-exam-engine'), (string) get_permalink($stepId), 'tg-locked__signin') . '</p>';
        }

        // Somewhere to go next: the course page is where a visitor enrols or
        // buys, so a locked lesson is not a dead end.
        $courseId  = CourseAccess::courseIdForStep($stepId);
        $courseUrl = $courseId !== null && get_post_status($courseId) === 'publish' ? (string) get_permalink($courseId) : '';

        if ($courseUrl !== '') {
            $html .= '<p><a class="tg-locked__course" href="' . esc_url($courseUrl) . '">'
                . esc_html(sprintf(
                    /* translators: %s: the course title */
                    __('See how to join "%s"', 'turgor-exam-engine'),
                    get_the_title($courseId)
                ))
                . '</a></p>';
        }

        return $html . '</div>';
    }

    /**
     * Records a completion posted from a lesson page.
     *
     * EVERY CHECK IS REPEATED HERE. The button is only drawn when the student
     * may complete the step, and that is a fact about the page rather than
     * about the request - anybody can POST to admin-post.php. So the nonce,
     * the login and the course access are all verified again before anything
     * is written.
     */
    public static function handleComplete(): void
    {
        $nonce = isset($_POST['_wpnonce']) ? sanitize_key(wp_unslash($_POST['_wpnonce'])) : '';

        if (wp_verify_nonce($nonce, StepChrome::NONCE) === false) {
            // Back to the page the form was on, e.g. after an expired nonce.
            wp_safe_redirect(wp_get_referer() ?: home_url('/'));
            exit;
        }

        $stepId   = isset($_POST['turgee_step']) ? absint($_POST['turgee_step']) : 0;
        $courseId = isset($_POST['turgee_course']) ? absint($_POST['turgee_course']) : 0;
        $userId   = get_current_user_id();

        if ($stepId <= 0) {
            wp_safe_redirect(self::back($stepId));
            exit;
        }

        if (! StepChrome::mayComplete($userId, $stepId)) {
            wp_safe_redirect(self::back($stepId));
            exit;
        }

        // The course comes from the STEP, not from the form. A posted course ID
        // is a number the caller chose, and recording progress against a course
        // the step is not part of is exactly the 36 orphaned rows the meta
        // import found. The posted value is used only to notice a mismatch.
        $resolved = (int) CourseAccess::courseIdForUserStep($userId, $stepId);

        if ($resolved <= 0 || ($courseId > 0 && $courseId !== $resolved)) {
            wp_safe_redirect(self::back($stepId));
            exit;
        }

        try {
            CompleteLesson::complete($userId, $stepId, $resolved);
        } catch (Throwable $e) {
            // Nothing was recorded - the writer rolls back before it throws.
            // The student is returned to the lesson they were on, where the
            // button is still there to press again.
            wp_safe_redirect(self::back($stepId));
            exit;
        }

        wp_safe_redirect(StepChrome::afterCompleting($resolved, $stepId));
        exit;
    }

    private static function back(int $stepId): string
    {
        $url = $stepId > 0 ? (string) get_permalink($stepId) : '';

        return $url === '' ? home_url('/') : $url;
    }

    /**
     * A proxy, and named as one - see QuizPage for the same reasoning.
     *
     * `ld_course_content` is registered by LearnDash and by nothing here, so
     * unlike QuizPage's probe there is no risk of reading our own registration
     * as evidence. If we ever take that tag over, this needs the same
     * ownership check QuizPage grew.
     */
    public static function learnDashIsRendering(): bool
    {
        return shortcode_exists(self::LEARNDASH_PROBE);
    }

    public static function registerAssets(): void
    {
        wp_enqueue_style(
            self::HANDLE,
            Assets::url() . 'step-chrome.css',
            [],
            Assets::version('step-chrome.css')
        );
    }

    private static function pluginFile(): string
    {
        return defined('TURGEE_FILE')
            ? (string) TURGEE_FILE
            : dirname(__DIR__, 2) . '/turgor-exam-engine.php';
    }
}
