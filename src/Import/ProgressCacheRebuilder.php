<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Rebuilds turgee_course_progress_cache — the denormalised row that serves the
 * dashboard from a single primary-key lookup.
 *
 * Lesson counts are tracked separately from step counts because the app shows
 * totalLessons/completedLessons while percent is measured over all steps.
 */
final class ProgressCacheRebuilder
{
    /**
     * Which step types count toward a course's completion.
     *
     * Lessons and topics, matching learndash_course_progress(). Quizzes are
     * deliberately NOT counted.
     *
     * WHY, GIVEN QUIZZES ARE ARGUABLY STEPS
     *
     * They are - a student who has read every page and answered no questions is
     * not finished, and counting them is the more honest definition. It is also
     * a product change, not a migration one, and mixing the two was measurably
     * bad: with quizzes counted, the cache disagreed with LearnDash on 38 of 42
     * rows, and every one of those differences turned out to be this decision
     * rather than a defect. It took a full comparison harness and two drill-downs
     * to establish that, because a real bug and a definitional difference look
     * identical in an aggregate.
     *
     * Matching LearnDash makes the cutover invisible: no student's progress bar
     * moves, and the definition can be changed afterwards, on purpose, with the
     * numbers already in hand - rather than students experiencing both changes
     * at once and nobody able to say which caused what.
     *
     * Quiz completions are unaffected in turgee_progress. Only this aggregate
     * changes, so switching the filter back is a recount, not a re-import.
     *
     * @return string[]
     */
    public static function countedStepTypes(): array
    {
        /**
         * Filters which step types count toward course completion.
         *
         * @param string[] $types Any of 'lesson', 'topic', 'quiz'.
         */
        $types = (array) apply_filters('turgee_progress_step_types', ['lesson', 'topic']);

        return array_values(array_intersect(['lesson', 'topic', 'quiz'], $types));
    }

    /**
     * @return array{total_steps:int, total_lessons:int, lesson_ids:int[], step_ids:int[]}
     */
    public static function countSteps(int $courseId): array
    {
        global $wpdb;

        $counted = self::countedStepTypes();

        $lessonIds = $wpdb->get_col($wpdb->prepare(
            'SELECT item_id FROM %i
             WHERE course_id = %d AND item_type = %s',
            Tables::courseStructure(),
            $courseId,
            'lesson'
        ));

        $courseQuizIds = in_array('quiz', $counted, true)
            ? array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                'SELECT item_id FROM %i
                 WHERE course_id = %d AND item_type = %s',
                Tables::courseStructure(),
                $courseId,
                'quiz'
            )))
            : [];
        $courseQuizzes = count($courseQuizIds);

        $lessonIds    = array_map('intval', (array) $lessonIds);
        $totalLessons = in_array('lesson', $counted, true) ? count($lessonIds) : 0;
        $childIds     = [];

        // Child types are filtered in SQL rather than counted and discarded,
        // so a course with 34 quizzes under its lessons does not pull 34 rows
        // back only to drop them.
        $childTypes = array_values(array_intersect(['topic', 'quiz'], $counted));

        if ($lessonIds !== [] && $childTypes !== []) {
            $placeholders = implode(',', array_fill(0, count($lessonIds), '%d'));
            $typeHolders  = implode(',', array_fill(0, count($childTypes), '%s'));

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders, $typeHolders only holds %d/%s placeholders, one per value passed to prepare()
            $childIds = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                "SELECT item_id FROM %i
                 WHERE lesson_id IN ({$placeholders}) AND item_type IN ({$typeHolders})",
                Tables::lessonStructure(),
                ...array_merge($lessonIds, $childTypes)
            )));
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        }

        // The IDs are returned, not just counted, because completion has to be
        // measured against THIS set. Counting every completed progress row for
        // the course instead let completed_steps exceed total_steps: LearnDash
        // records activity against a course for steps that are not in its
        // ld_course_steps at all - a quiz delivered by a course-lesson
        // shortcode, or a step since removed from the syllabus. Three live
        // courses had a cache row claiming more completed steps than the
        // course contains.
        // total_lessons stays the count of lessons regardless of the filter -
        // the app shows completedLessons/totalLessons as its own figure, and it
        // was never about steps.
        return [
            'total_steps'   => $totalLessons + count($childIds) + $courseQuizzes,
            'total_lessons' => count($lessonIds),
            'lesson_ids'    => $lessonIds,
            'step_ids'      => array_values(array_unique(array_merge(
                in_array('lesson', $counted, true) ? $lessonIds : [],
                $childIds,
                $courseQuizIds
            ))),
        ];
    }

    /**
     * Counts a user's completed rows restricted to a given set of step IDs.
     *
     * @param int[] $stepIds
     */
    private static function countCompleted(int $userId, int $courseId, array $stepIds, ?string $stepType = null): int
    {
        global $wpdb;

        if ($stepIds === []) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($stepIds), '%d'));
        $args         = [$userId, $courseId, 'completed'];
        $typeSql      = '';

        if ($stepType !== null) {
            $typeSql = ' AND step_type = %s';
            $args[]  = $stepType;
        }

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare(); $typeSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
        $sql = $wpdb->prepare(
            "SELECT COUNT(*) FROM %i
             WHERE user_id = %d AND course_id = %d AND status = %s{$typeSql}
               AND step_id IN ({$placeholders})",
            Tables::progress(),
            ...array_merge($args, $stepIds)
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $sql is built with $wpdb->prepare() above
        return (int) $wpdb->get_var($sql);
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
    }

    /**
     * Rebuilds the cache row for ONE student on ONE course.
     *
     * Extracted from rebuildCourse() rather than reimplemented. The percent
     * formula existing in two places is precisely how /courses came to report
     * 113%: one copy was corrected and the other was not.
     *
     * NOTE WHAT THIS DELIBERATELY DOES NOT DO: it does not prune. rebuildCourse()
     * deletes every cache row for the course that is not in the set it just
     * rebuilt, which is correct for a full rebuild and catastrophic here - a
     * single student finishing a lesson would delete every other student's row
     * for that course.
     *
     * @param array<string, mixed>|null $counts Step counts, when the caller
     *                                          already has them. Computed here
     *                                          otherwise.
     */
    public static function rebuildUserCourse(int $userId, int $courseId, ?array $counts = null): void
    {
        global $wpdb;

        $counts ??= self::countSteps($courseId);

        // All three are measured against the course's own step set, so a
        // completed step that is no longer (or never was) part of the
        // syllabus cannot inflate the numerator past the denominator.
        $completedSteps   = self::countCompleted($userId, $courseId, $counts['step_ids']);
        $completedLessons = self::countCompleted($userId, $courseId, $counts['lesson_ids'], 'lesson');

        $last = null;

        if ($counts['step_ids'] !== []) {
            $placeholders = implode(',', array_fill(0, count($counts['step_ids']), '%d'));
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
            $last         = $wpdb->get_row($wpdb->prepare(
                "SELECT step_id, completed_at FROM %i
                 WHERE user_id = %d AND course_id = %d AND completed_at IS NOT NULL
                   AND step_id IN ({$placeholders})
                 ORDER BY completed_at DESC LIMIT 1",
                Tables::progress(),
                ...array_merge([$userId, $courseId], $counts['step_ids'])
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        }

        $percent = $counts['total_steps'] > 0
            ? (int) floor($completedSteps / $counts['total_steps'] * 100)
            : 0;
        $percent = min(100, $percent);

        $lastStepId     = $last->step_id ?? null;
        $lastAccessedAt = $last->completed_at ?? null;

        // last_step_id and last_accessed_at are nullable columns.
        // $wpdb->prepare()'s %d/%s placeholders do NOT special-case null the
        // way $wpdb->insert() does: binding null through %s stores the
        // invalid '0000-00-00 00:00:00' in a datetime column, and through
        // %d it would store 0, silently. Emit the literal SQL NULL keyword
        // instead of a placeholder whenever the value is absent, matching
        // the pattern in ProgressImporter::importCourse().
        $lastStepIdSql     = $lastStepId !== null ? '%d' : 'NULL';
        $lastAccessedAtSql = $lastAccessedAt !== null ? '%s' : 'NULL';

        $args = [$userId, $courseId, $counts['total_steps'], $completedSteps, $counts['total_lessons'], $completedLessons, $percent];
        if ($lastStepId !== null) {
            $args[] = $lastStepId;
        }
        if ($lastAccessedAt !== null) {
            $args[] = $lastAccessedAt;
        }

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $lastStepIdSql, $lastAccessedAtSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
        $sql = $wpdb->prepare(
            'INSERT INTO %i
                (user_id, course_id, total_steps, completed_steps,
                 total_lessons, completed_lessons, percent, last_step_id, last_accessed_at)
             VALUES (%d, %d, %d, %d, %d, %d, %d, '
            . $lastStepIdSql
            . ', '
            . $lastAccessedAtSql
            . ')
             ON DUPLICATE KEY UPDATE
                total_steps = VALUES(total_steps),
                completed_steps = VALUES(completed_steps),
                total_lessons = VALUES(total_lessons),
                completed_lessons = VALUES(completed_lessons),
                percent = VALUES(percent),
                last_step_id = VALUES(last_step_id),
                last_accessed_at = VALUES(last_accessed_at)',
            Tables::progressCache(),
            ...$args
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        Writer::query($sql, sprintf('progress cache row (user %d, course %d)', $userId, $courseId));
    }

    /**
     * Rebuilds every enrolled user's cache row and drops rows for users who
     * are no longer enrolled.
     *
     * Pruning needs no `source` guard here, unlike turgee_progress and
     * turgee_enrollment. This table holds nothing authoritative: every column is
     * derived from turgee_course_structure, turgee_lesson_structure, turgee_progress and
     * turgee_enrollment, so a deleted row costs one recomputation and a stale row
     * costs a dashboard showing a course the student no longer has.
     *
     * @return array{written:int, pruned:int}
     */
    public static function rebuildCourse(int $courseId): array
    {
        global $wpdb;

        $counts = self::countSteps($courseId);

        // Everyone with an enrollment OR any recorded progress.
        //
        // Walking enrollment alone was wrong for OPEN courses, which take no
        // enrollment at all: students work through them and generate progress
        // that produced no cache row, so it could never reach a dashboard.
        // A live test-series course had 16 such rows and zero enrollments.
        //
        // Progress is the better signal anyway - a student who has done
        // something in a course needs a cache row regardless of how they got
        // access, and access itself is moving to turgee_entitlements.
        $userIds = $wpdb->get_col($wpdb->prepare(
            'SELECT user_id FROM %i WHERE course_id = %d
             UNION
             SELECT user_id FROM %i WHERE course_id = %d',
            Tables::enrollment(),
            $courseId,
            Tables::progress(),
            $courseId
        ));

        $written = 0;

        foreach ($userIds as $userId) {
            self::rebuildUserCourse((int) $userId, $courseId, $counts);

            $written++;
        }

        $keptUserIds = array_map('intval', $userIds);

        if ($keptUserIds === []) {
            $sql = $wpdb->prepare(
                'DELETE FROM %i WHERE course_id = %d',
                Tables::progressCache(),
                $courseId
            );
        } else {
            $placeholders = implode(',', array_fill(0, count($keptUserIds), '%d'));
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
            $sql          = $wpdb->prepare(
                "DELETE FROM %i
                 WHERE course_id = %d AND user_id NOT IN ({$placeholders})",
                Tables::progressCache(),
                $courseId,
                ...$keptUserIds
            );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        }

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $sql is built with $wpdb->prepare() above
        $pruned = $wpdb->query($sql);
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        if ($pruned === false) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException(sprintf(
                'Failed to prune stale progress cache for course %d: %s',
                $courseId,
                (string) $wpdb->last_error
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return ['written' => $written, 'pruned' => (int) $pruned];
    }
}
