<?php
declare(strict_types=1);

namespace Turgor\LMS\Access;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Drip content: a lesson, topic or quiz that opens later than the course does.
 *
 * TWO RULES, BOTH OPTIONAL
 *
 *   - days: open this many days after the student's access to the course began
 *   - date: not before this moment (stored UTC)
 *
 * With both set the later of the two wins. With neither the step is never held.
 *
 * WHEN DID ACCESS BEGIN
 *
 * The earliest of the student's enrolment start and their live entitlements'
 * start (or grant) time for that course. A student with access but neither of
 * those (an open course, a staff account) has no start, so a days rule cannot
 * be worked out and does not hold them; a date rule still does.
 *
 * WHO IS NEVER HELD
 *
 * Anyone who can edit the step, so an author previews their own course.
 *
 * THE SEAM FOR PRO
 *
 * Filter `turgee_drip_release_at` receives the computed release time (a Unix
 * timestamp, or null for "no rule") and may return another: later to hold a
 * step behind a prerequisite or a group schedule, null to release it.
 */
final class Drip
{
    public const META_DAYS = '_turgee_drip_days';

    public const META_DATE = '_turgee_drip_date';

    /**
     * @return array{days:?int, date:?string} date is UTC, Y-m-d H:i:s.
     */
    public static function rules(int $stepId): array
    {
        $days = get_post_meta($stepId, self::META_DAYS, true);
        $date = get_post_meta($stepId, self::META_DATE, true);

        return [
            'days' => is_numeric($days) && (int) $days > 0 ? (int) $days : null,
            'date' => is_string($date) && $date !== '' ? $date : null,
        ];
    }

    public static function save(int $stepId, ?int $days, ?string $dateUtc): void
    {
        if ($days !== null && $days > 0) {
            update_post_meta($stepId, self::META_DAYS, $days);
        } else {
            delete_post_meta($stepId, self::META_DAYS);
        }

        if ($dateUtc !== null && $dateUtc !== '') {
            update_post_meta($stepId, self::META_DATE, $dateUtc);
        } else {
            delete_post_meta($stepId, self::META_DATE);
        }
    }

    /**
     * When this step opens for this student on this course, as a Unix
     * timestamp; null when nothing holds it.
     */
    public static function releaseAt(int $userId, int $stepId, int $courseId): ?int
    {
        $rules   = self::rules($stepId);
        $release = null;

        if ($rules['date'] !== null) {
            $time = strtotime($rules['date'] . ' UTC');

            if ($time !== false) {
                $release = $time;
            }
        }

        if ($rules['days'] !== null) {
            $start = self::accessStart($userId, $courseId);

            if ($start !== null) {
                $release = max($release ?? 0, $start + $rules['days'] * DAY_IN_SECONDS);
            }
        }

        /**
         * Filters when a step opens for a student.
         *
         * @param int|null $release  Unix timestamp, or null for no hold.
         * @param int      $userId   Student.
         * @param int      $stepId   Lesson, topic or quiz.
         * @param int      $courseId Course the student reaches it through.
         */
        $filtered = apply_filters('turgee_drip_release_at', $release, $userId, $stepId, $courseId);

        return is_numeric($filtered) ? (int) $filtered : null;
    }

    /**
     * Is this step still held back from this student on this course?
     */
    public static function isHeld(int $userId, int $stepId, int $courseId): bool
    {
        $release = self::releaseAt($userId, $stepId, $courseId);

        if ($release === null || $release <= time()) {
            return false;
        }

        // Asked last, and only for a step that is actually held, so a read of
        // an ordinary lesson costs no capability lookup.
        return ! ($userId > 0 && user_can($userId, 'edit_post', $stepId));
    }

    /**
     * The earliest release time among the student's courses that reach this
     * step, for the "opens on" message. Null when nothing holds it.
     */
    public static function nextRelease(int $userId, int $stepId): ?int
    {
        $earliest = null;

        foreach (CourseAccess::courseIdsForStep($stepId) as $courseId) {
            if (! CourseAccess::userHasAccess($userId, $courseId)) {
                continue;
            }

            $release = self::releaseAt($userId, $stepId, $courseId);

            if ($release !== null && ($earliest === null || $release < $earliest)) {
                $earliest = $release;
            }
        }

        return $earliest;
    }

    /**
     * Unix time the student's access to a course began, or null if unknown.
     */
    private static function accessStart(int $userId, int $courseId): ?int
    {
        global $wpdb;

        if ($userId <= 0) {
            return null;
        }

        $enrolled = $wpdb->get_var($wpdb->prepare(
            'SELECT MIN(started_at) FROM %i WHERE user_id = %d AND course_id = %d',
            Tables::enrollment(),
            $userId,
            $courseId
        ));

        $granted = $wpdb->get_var($wpdb->prepare(
            'SELECT MIN(COALESCE(starts_at, granted_at)) FROM %i
              WHERE user_id = %d AND course_id = %d AND revoked_at IS NULL',
            Tables::entitlements(),
            $userId,
            $courseId
        ));

        $times = [];

        foreach ([$enrolled, $granted] as $value) {
            if (is_string($value) && $value !== '') {
                $time = strtotime($value . ' UTC');

                if ($time !== false) {
                    $times[] = $time;
                }
            }
        }

        return $times === [] ? null : min($times);
    }
}
