<?php
declare(strict_types=1);

namespace Turgor\LMS\Access;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Content\Types;
use Turgor\LMS\Schema\Tables;

/**
 * "Free" as "sign in and it is yours": a logged-in student may open any
 * course set to access_mode 'restricted' + price_type 'free' without first
 * clicking Enroll, and the enrolment is recorded the first time they open
 * something in it.
 *
 * WHY, WHEN FreeEnrollment ALREADY EXISTS
 *
 * FreeEnrollment::course() is the one-click "Enroll for free" button - which
 * only exists on the website. The mobile app has no such button: it decides
 * a lock from CourseAccess (the `enrolled` flag on GET /lb/v1/courses) and
 * unlocks only through a store purchase. So a course a site wanted to be
 * free-but-sign-in-required read as locked in the app, and the only way to
 * show it as free there was Open - which also dropped the sign-in on the
 * website and left nothing recording who was taking the course.
 *
 * With this on, Free means the same thing everywhere:
 *   - logged out: no access (the course page already asks them to sign in);
 *   - logged in, website or app: access, no click;
 *   - the first lesson/topic/quiz they open writes a real turgee_enrollment row
 *     (source 'free_auto'), so reports still see who is taking it.
 *
 * NOT RECORDED ON EVERY ACCESS CHECK. CourseAccess::forUser() answers for
 * whole catalogues and is also asked by navigation chrome and an admin
 * dry-run tool - writing there would enrol a student in every free course
 * they merely scrolled past. recordOpen() is called only where a student
 * actually opens a step (LessonPage, the lessons endpoint, QuizPlayer).
 *
 * A SETTING, OFF BY DEFAULT: the explicit Enroll button stays the normal
 * behaviour for a Restricted + Free course. A site turns this on from the
 * Settings page; the 'turgee_free_courses_auto_enroll' filter wins over the
 * option, for a site that decides this in code.
 */
final class FreeCourseAccess
{
    public const OPTION = 'turgee_free_courses_auto_enroll';

    public const SOURCE = 'free_auto';

    public static function enabled(): bool
    {
        // Absent means OFF: a site has to choose this. Most sites selling
        // restricted courses want the explicit Enroll click; this exists for
        // a site whose own app has no Enroll button to offer.
        $enabled = get_option(self::OPTION, 'no') === 'yes';

        return (bool) apply_filters('turgee_free_courses_auto_enroll', $enabled);
    }

    public static function setEnabled(bool $enabled): void
    {
        update_option(self::OPTION, $enabled ? 'yes' : 'no', false);
    }

    /**
     * Which of $courseIds a logged-in $userId may open because they are Free
     * - empty when logged out or the setting is off.
     *
     * @param int[] $courseIds
     * @return array<int, true>
     */
    public static function grantedCourseIds(int $userId, array $courseIds): array
    {
        if ($userId <= 0 || $courseIds === [] || ! self::enabled()) {
            return [];
        }

        return self::freeCourseIds($courseIds);
    }

    /**
     * Records the enrolment for every Free course $stepId belongs to that the
     * student has no enrolment row in yet. Idempotent: the UNIQUE
     * (user_id, course_id) key turns a repeat into a no-op, and an existing
     * row - a purchase, an admin grant, an earlier click - is never touched.
     */
    public static function recordOpen(int $userId, int $stepId): void
    {
        if ($userId <= 0 || ! self::enabled()) {
            return;
        }

        $courseIds = CourseAccess::courseIdsForStep($stepId);

        // A course opened directly (its own page) is its own step.
        if ($courseIds === [] && get_post_type($stepId) === Types::course()) {
            $courseIds = [$stepId];
        }

        foreach (array_keys(self::freeCourseIds($courseIds)) as $courseId) {
            self::record($userId, $courseId);
        }
    }

    /**
     * @param int[] $courseIds
     * @return array<int, true>
     */
    private static function freeCourseIds(array $courseIds): array
    {
        $courseIds = array_values(array_filter(array_map('intval', $courseIds), static fn (int $id): bool => $id > 0));

        if ($courseIds === []) {
            return [];
        }

        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($courseIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT course_id FROM %i
              WHERE access_mode = 'restricted' AND price_type = 'free'
                AND course_id IN ({$placeholders})",
            Tables::courseAccess(),
            ...$courseIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return array_fill_keys(array_map('intval', $rows), true);
    }

    private static function record(int $userId, int $courseId): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i
                (user_id, course_id, source, source_ref, started_at, expires_at)
             VALUES (%d, %d, %s, NULL, %s, NULL)
             ON DUPLICATE KEY UPDATE user_id = user_id',
            Tables::enrollment(),
            $userId,
            $courseId,
            self::SOURCE,
            gmdate('Y-m-d H:i:s')
        ));
    }
}
