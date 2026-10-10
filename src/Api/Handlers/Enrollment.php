<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Read\CourseReader;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET turgee/v1/enrollment and lb/v1/enrollment/{courseId}.
 *
 * THE UNUSUAL PART: THIS IMPROVES APKS THAT ARE ALREADY INSTALLED
 *
 * Every other endpoint in this programme replaced something. This one has never
 * existed - and the app has always called it. EnrollmentApi, EnrollmentDto,
 * EnrollmentRepository and a Room cache have shipped in every build, calling a
 * route that 404s, so the cache has never held a single row.
 *
 * Nobody noticed because every consumer falls back:
 *
 *     val isActuallyUnlocked = course.isEnrolled || (enrollment?.enrolled == true)
 *     progressPercent        = enrollment?.progressPercent ?: course.progress
 *     resumeLessonId         = enrollment?.lastLessonId    ?: course.lastLessonId
 *
 * The left side was always null, the right side came from /courses, and /courses
 * is now correct - so the dead layer stayed invisible because the live one was
 * repaired underneath it.
 *
 * Since the fields are already declared and already read, serving them makes
 * installed builds better with NO Play release. That is rare leverage in a
 * project whose binding constraint is that a user who declines a flexible
 * update runs 4.2 forever.
 *
 * WHY THE LIST RETURNS EVERY COURSE, INCLUDING LOCKED ONES
 *
 * The obvious shape - list what the student owns - is quietly wrong, and the
 * app's own comment says why:
 *
 *     "Silently checks past purchases with WordPress. If a refund occurred,
 *      WordPress revokes access, and this function instantly refreshes the
 *      local database to lock the UI."
 *
 * The refresh is `dao.upsertAll(entities)`. Upsert does not delete. A revoked
 * course omitted from the list leaves its old `enrolled = true` row sitting in
 * the cache untouched, so the refund would lock the server and not the phone -
 * the exact failure the call was written to prevent.
 *
 * So every published course is returned, and a revoked one comes back with
 * `enrolled = false`, overwriting the stale row.
 */
final class Enrollment
{
    public static function handleList(WP_REST_Request $request): WP_REST_Response
    {
        $userId = get_current_user_id();

        $courseIds = self::publishedCourseIds();

        return new WP_REST_Response([
            'user_id'     => $userId,
            'enrollments' => array_values(array_map(
                static fn (array $row): array => $row,
                self::rowsFor($userId, $courseIds)
            )),
        ]);
    }

    public static function handleOne(WP_REST_Request $request): WP_REST_Response
    {
        $userId   = get_current_user_id();
        $courseId = (int) $request['course_id'];

        $rows = self::rowsFor($userId, [$courseId]);

        // A course that does not exist still gets a well-formed answer rather
        // than a 404. isCourseUnlockedLive() catches any exception and falls
        // back to the local cache, so a 404 here would be indistinguishable
        // from being offline - and would quietly return the STALE cached value
        // for a course that may since have been revoked.
        return new WP_REST_Response($rows[$courseId] ?? self::emptyRow($courseId));
    }

    /**
     * @param int[] $courseIds
     * @return array<int, array<string, mixed>>
     */
    private static function rowsFor(int $userId, array $courseIds): array
    {
        if ($courseIds === []) {
            return [];
        }

        // Three batched reads for the whole set, not three per course.
        $access   = CourseAccess::forUser($userId, $courseIds);
        $progress = CourseReader::progress($userId, $courseIds);
        $next     = CourseReader::nextLesson($userId, $courseIds);

        $rows = [];

        foreach ($courseIds as $courseId) {
            $percent = (int) ($progress[$courseId]['percent'] ?? 0);

            $rows[$courseId] = [
                'course_id'         => $courseId,
                'enrolled'          => (bool) ($access[$courseId] ?? false),
                'progress_percent'  => $percent,

                // Derived from the cache rather than stored separately. A
                // second column recording "completed" is a second thing that
                // can disagree with the first.
                'completed'         => $percent >= 100,

                // Both are nullable in Kotlin, so absent is safe here - unlike
                // the non-null fields above, where a missing key would leave a
                // null in a type that says it cannot be.
                'next_lesson_title' => $next[$courseId]['title'] ?? null,
                'last_lesson_id'    => $next[$courseId]['id'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private static function emptyRow(int $courseId): array
    {
        return [
            'course_id'         => $courseId,
            'enrolled'          => false,
            'progress_percent'  => 0,
            'completed'         => false,
            'next_lesson_title' => null,
            'last_lesson_id'    => null,
        ];
    }

    /**
     * @return int[]
     */
    private static function publishedCourseIds(): array
    {
        global $wpdb;

        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM %i
              WHERE post_type = %s AND post_status = %s
              ORDER BY ID ASC",
            $wpdb->posts,
            Types::course(),
            'publish'
        )));
    }
}
