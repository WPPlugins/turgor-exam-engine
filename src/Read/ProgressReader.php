<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * What a student has completed, from turgee_progress.
 *
 * WHAT THIS REPLACES
 *
 * learndash_is_lesson_complete() / learndash_is_topic_complete(), called once
 * per step. On a course with 27 lessons and 37 topics that is 64 calls per
 * request, each resolving through user activity rows. Here it is one query
 * per course, and membership is then an array lookup.
 *
 * WHY step_type IS NOT IN THE KEY
 *
 * turgee_progress is unique on (user_id, course_id, step_id, step_type), so the
 * same ID could in principle appear under two types. It cannot in practice - a
 * post is a lesson or a topic, not both - and callers ask "is this step done",
 * not "is this step done AS a topic". Keying on the ID alone keeps the
 * question the one the caller actually has.
 */
final class ProgressReader
{
    /**
     * Completed step IDs for one student on one course.
     *
     * A logged-out caller completes nothing, and is answered without touching
     * the database - GET /lessons is reachable by anyone today, so this is the
     * common path and not an edge case.
     *
     * @return array<int, true> keyed by step ID, for isset() lookups
     */
    public static function completedSteps(int $userId, int $courseId): array
    {
        global $wpdb;

        if ($userId <= 0 || $courseId <= 0) {
            return [];
        }

        // Covered by the course_progress (user_id, course_id, status) index,
        // which was added for exactly this shape of query.
        $ids = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT step_id FROM %i
              WHERE user_id = %d AND course_id = %d AND status = %s',
            Tables::progress(),
            $userId,
            $courseId,
            'completed'
        ));

        return array_fill_keys(array_map('intval', $ids), true);
    }
}
