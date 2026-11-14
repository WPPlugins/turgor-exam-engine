<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\SignIn;
use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Write\CourseAccessSetting;

/**
 * The "Buy this course" / "Enroll for free" block on the course page -
 * the site owner's own report, after confirming "View course" now reaches a real
 * course page rather than the PeepSo-hijacked group page: a visitor who
 * cannot open a lesson still had no way to buy from the course page itself.
 * Extended for the free checkout flow: "build a checkout flow for free
 * products so students can self-enroll."
 *
 * TWO CASES HERE, A THIRD SUPPLIED BY TURGOR LMS PRO
 *
 *   1. A course itself set to Free (CourseAccessSetting - restricted/free) -
 *      a plain form posting straight to admin-post.php, no JavaScript, no
 *      price, nothing to configure elsewhere.
 *   2. Otherwise, apply_filters('turgee_lms_course_purchase_cta', ...) - Turgor
 *      LMS Pro answers this for a free Product/group (CourseProductLookup::
 *      freeProductIdFor()) or a genuinely paid course (a link straight to
 *      the WooCommerce product's OWN page - no price, no copy, no checkout
 *      logic here, WooCommerce already owns that page). A Free-only install
 *      has nothing registered on that filter, so this renders nothing for
 *      a paid course, same as a restricted course with no free setting
 *      always has.
 *
 * NEVER SHOWN TO SOMEBODY WHO ALREADY OWNS THE COURSE
 *
 * CourseAccess::userHasAccess() is the same single gate every other access
 * decision in this plugin asks - a second, looser check here would be exactly
 * the kind of drift CourseAccess's own docblock exists to prevent.
 *
 * THE ACTUAL GRANT NEVER HAPPENS HERE
 *
 * This class only ever renders. CoursePage::handleFreeCourseEnroll() is the
 * admin-post.php target for case 1 (Turgor Exam Engine Pro's Content\ProductPurchase
 * has its own equivalent for the filter-supplied case), and it calls
 * FreeEnrollment - which repeats every check this class used to decide
 * whether to draw the button, because anybody can POST to admin-post.php
 * regardless of what any page rendered.
 */
final class CoursePurchase
{
    /** admin-post.php action for self-enrolling in one Free course. */
    public const FREE_COURSE_ACTION = 'turgee_free_enroll_course';
    public const FREE_COURSE_NONCE  = 'turgee_free_enroll_course';

    public static function html(int $courseId, int $userId): string
    {
        if ($courseId <= 0 || CourseAccess::userHasAccess($userId, $courseId)) {
            return '';
        }

        $access = CourseAccessSetting::get($courseId);

        if ($access['access_mode'] === 'restricted' && $access['price_type'] === 'free') {
            return self::freeEnrollHtml($userId, $courseId);
        }

        /**
         * Filters the Buy/Free-enroll CTA for a course that is neither
         * open nor course-level Free - Turgor Exam Engine Pro's free-Product and
         * paid-course cases (see the class docblock).
         *
         * @param string $html     Empty by default - nothing registers this
         *                         filter without Pro active.
         * @param int    $courseId
         * @param int    $userId
         */
        $cta = (string) apply_filters('turgee_lms_course_purchase_cta', '', $courseId, $userId);

        // Only beside a real Buy button: with nothing to buy there is no box
        // to explain, and a locked lesson already offers Sign in.
        return $cta === '' ? '' : $cta . self::alreadyEnrolledHtml($courseId, $userId);
    }

    /**
     * FOR SOMEONE WHO ALREADY BOUGHT IT
     *
     * A restricted course shows a visitor the way to buy it - and the same
     * box is all a student who bought it, but is not signed in, sees too.
     * Without this line they are pushed towards buying again. Signed out:
     * a Sign in link that comes back to this course. Signed in without
     * access: say which account this is, since buying with a different email
     * is the usual reason a course "is not there".
     */
    private static function alreadyEnrolledHtml(int $courseId, int $userId): string
    {
        if ($userId <= 0) {
            return sprintf(
                '<p class="tg-course-purchase__signin">%s %s</p>',
                esc_html__('Already enrolled or bought this course?', 'turgor-exam-engine'),
                SignIn::link(__('Sign in to start learning', 'turgor-exam-engine'), (string) get_permalink($courseId), 'tg-course-purchase__signin-link')
            );
        }

        $user = get_userdata($userId);

        if (! $user instanceof \WP_User) {
            return '';
        }

        return sprintf(
            '<p class="tg-course-purchase__account">%s</p>',
            esc_html(sprintf(
                /* translators: %s: the signed-in account's email address */
                __('Bought this course already? You are signed in as %s. If you bought it with another email address, sign out and sign in with that one.', 'turgor-exam-engine'),
                (string) $user->user_email
            ))
        );
    }

    /**
     * A LOGGED-OUT VISITOR SEES SIGN IN, NOT A FORM THAT WILL FAIL
     *
     * The same choice LessonPage::locked() already makes for a locked lesson
     * - a button that admin-post.php would refuse anyway is a worse answer
     * than telling a visitor what actually has to happen first.
     */
    private static function freeEnrollHtml(int $userId, int $courseId): string
    {
        if ($userId <= 0) {
            return sprintf(
                '<div class="tg-course-purchase"><p class="tg-course-purchase__note">%s</p>'
                . '%s</div>',
                esc_html__('This course is free - sign in to enrol.', 'turgor-exam-engine'),
                SignIn::link(__('Sign in', 'turgor-exam-engine'), (string) get_permalink($courseId), 'tg-course-purchase__cta')
            );
        }

        return sprintf(
            '<div class="tg-course-purchase">'
            . '<p class="tg-course-purchase__note">%s</p>'
            . '<form method="post" action="%s">%s'
            . '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="turgee_course" value="%d">'
            . '<button type="submit" class="tg-course-purchase__cta">%s</button>'
            . '</form></div>',
            esc_html__('This course is free. Enrol to unlock every lesson.', 'turgor-exam-engine'),
            esc_url(admin_url('admin-post.php')),
            wp_nonce_field(self::FREE_COURSE_NONCE, '_wpnonce', true, false),
            esc_attr(self::FREE_COURSE_ACTION),
            $courseId,
            esc_html__('Enroll for free', 'turgor-exam-engine')
        );
    }
}
