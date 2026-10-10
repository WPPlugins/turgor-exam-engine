<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Reading and tidying course membership.
 *
 * WHAT USED TO BE HERE
 *
 * setLessons() - "replace this course's lessons with exactly these" - which
 * was the whole course builder when the builder could only do lessons. It is
 * gone, and deliberately so: CourseTree writes sections, lessons, topics and
 * quizzes in one transaction, and leaving a second writer for the same table
 * would mean two answers to "what happens to the sections" with nothing in
 * production exercising the older one.
 *
 * ROWS, NOT A BLOB
 *
 * The reason the table exists at all, worth keeping written down. LearnDash
 * keeps the whole course tree in one serialized post meta - `ld_course_steps`
 * on the course, read and rewritten by LDLMS_Model_Course_Steps. That has
 * consequences it then has to work around: the tree cannot be queried, so
 * "which course is this lesson in?" becomes learndash_get_course_id() walking
 * post meta; every reorder rewrites the whole blob; and because the blob
 * drifts from reality there is a `ld_course_steps_dirty` flag and a rebuild,
 * which is a cache-invalidation problem invented by the storage choice.
 *
 * turgee_course_structure is a table with a unique key and a position column, and
 * every reader on this site already uses it - the syllabus, the outline, the
 * access check, progress.
 */
final class CourseStructure
{
    /**
     * The lessons currently in the course, in stored order.
     *
     * Reads the table directly rather than going through StructureReader,
     * which joins posts and resolves section names for display. This is raw
     * membership, including a lesson whose post has been trashed - hiding that
     * would make it impossible to remove.
     *
     * @return int[]
     */
    public static function lessonIds(int $courseId): array
    {
        global $wpdb;

        if ($courseId <= 0) {
            return [];
        }

        $ids = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT item_id FROM %i
              WHERE course_id = %d AND item_type = %s
              ORDER BY position ASC, id ASC',
            Tables::courseStructure(),
            $courseId,
            'lesson'
        ));

        return array_map('intval', $ids);
    }

    /**
     * Integers, positive, unique, order preserved.
     *
     * DUPLICATES ARE DROPPED RATHER THAN REJECTED. These tables are UNIQUE on
     * (owner, item_type, item_id), so a repeated ID is not merely odd - the
     * second insert fails and takes the whole save with it, losing an editor's
     * reordering because they double-clicked Add. The first position wins,
     * which is the one they chose first.
     *
     * @param int[] $ids
     * @return int[]
     */
    public static function clean(array $ids): array
    {
        $ids = array_map('intval', $ids);
        $ids = array_filter($ids, static fn (int $id): bool => $id > 0);

        return array_values(array_unique($ids));
    }
}
