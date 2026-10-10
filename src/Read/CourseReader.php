<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * The catalogue: every published course, with this student's standing in it.
 *
 * WHAT THIS REPLACES, AND THE BUG IT FIXES
 *
 * lb_get_courses() computes progress like this:
 *
 *     $total_lessons     = count( ...['steps']['h']['sfwd-lessons'] );  // LESSONS
 *     $completed_lessons = $progress['completed'];                      // STEPS
 *     $progress_percent  = round( $completed / $total * 100 );          // uncapped
 *
 * Two different units and no clamp. LearnDash's own correctly-capped
 * `$progress['percentage']` is fetched on the line above and then discarded.
 * On course 18609 a real student is shown **113%**.
 *
 * `turgee_course_progress_cache` holds a figure measured over one unit and capped,
 * and it now agrees with LearnDash on 41 of 42 rows - the 42nd being
 * LearnDash's own stale counter. Serving it changes four numbers on the whole
 * site, one of which is the impossible one.
 *
 * `completed_lessons` had the same defect: a step count wearing a lesson label.
 * The cache tracks lessons separately, so it stops being a lie.
 *
 * QUERY COST
 *
 * Constant, not per course. The legacy calls learndash_course_progress() and
 * sfwd_lms_has_access() per course, plus learndash_is_lesson_complete() per
 * lesson until it finds an incomplete one - so a catalogue of seven courses
 * costs hundreds of calls. Here it is one query for the cache, one for the
 * next-lesson resolution across every course at once, and two inside
 * CourseAccess.
 */
final class CourseReader
{
    /**
     * Progress cache rows for one user, keyed by course.
     *
     * @param int[] $courseIds
     * @return array<int, array{percent:int, total_lessons:int, completed_lessons:int}>
     */
    public static function progress(int $userId, array $courseIds): array
    {
        global $wpdb;

        if ($userId <= 0 || $courseIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($courseIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT course_id, percent, total_lessons, completed_lessons
               FROM %i
              WHERE user_id = %d AND course_id IN ('
            . $placeholders
            . ')',
            Tables::progressCache(),
            $userId,
            ...$courseIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $byCourse = [];

        foreach ($rows as $row) {
            $byCourse[(int) $row->course_id] = [
                'percent'           => (int) $row->percent,
                'total_lessons'     => (int) $row->total_lessons,
                'completed_lessons' => (int) $row->completed_lessons,
            ];
        }

        return $byCourse;
    }

    /**
     * How many lessons each course has, for students with no cache row.
     *
     * A course the student has never opened must still report its real
     * `total_lessons` - the app renders the catalogue for everyone, and a
     * course showing "0 lessons" reads as broken content rather than as
     * untouched. `progress` and `completed_lessons` are legitimately 0.
     *
     * @param int[] $courseIds
     * @return array<int, int>
     */
    public static function lessonCounts(array $courseIds): array
    {
        global $wpdb;

        if ($courseIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($courseIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT course_id, COUNT(*) AS lessons
               FROM %i
              WHERE item_type = %s AND course_id IN ('
            . $placeholders
            . ')
              GROUP BY course_id',
            Tables::courseStructure(),
            'lesson',
            ...$courseIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row->course_id] = (int) $row->lessons;
        }

        return $counts;
    }

    /**
     * The lesson each course should send the student to next.
     *
     * `last_lesson` is a misnomer inherited from the app: the legacy returns
     * the first INCOMPLETE lesson, not the last completed one. That semantic is
     * the useful one - "continue from here" - and is preserved exactly. An
     * earlier version of this plan mapped it to the most recently completed
     * step, which would have flipped every label on the course list from where
     * the student is going to where they have been.
     *
     * One query for the whole catalogue. Ordered by section then position, the
     * same rule as StructureReader - `ORDER BY position` alone is silently
     * wrong wherever sections exist.
     *
     * @param int[] $courseIds
     * @return array<int, array{id:int, title:string}>
     */
    public static function nextLesson(int $userId, array $courseIds): array
    {
        global $wpdb;

        if ($courseIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($courseIds), '%d'));

        // The progress join is LEFT and filtered in the ON clause, not the
        // WHERE: a WHERE on a LEFT JOIN's right-hand table silently turns it
        // into an INNER JOIN and would return only lessons the student has
        // already finished - the exact opposite of what is wanted.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT cs.course_id, cs.item_id, p.post_title, pr.id AS completed
               FROM %i cs
               INNER JOIN %i p
                       ON p.ID = cs.item_id
               LEFT JOIN %i sec
                      ON sec.course_id = cs.course_id
                     AND sec.item_type = %s
                     AND sec.item_id = cs.section_id
               LEFT JOIN %i pr
                      ON pr.user_id = %d
                     AND pr.course_id = cs.course_id
                     AND pr.step_id = cs.item_id
                     AND pr.status = %s
              WHERE cs.item_type = %s
                AND cs.course_id IN ('
            . $placeholders
            . ')
              ORDER BY cs.course_id ASC,
                       COALESCE(sec.position, cs.position) ASC,
                       cs.position ASC,
                       cs.id ASC',
            Tables::courseStructure(),
            $wpdb->posts,
            Tables::courseStructure(),
            'section',
            Tables::progress(),
            $userId,
            'completed',
            'lesson',
            ...$courseIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $next = [];

        foreach ($rows as $row) {
            $courseId = (int) $row->course_id;

            // First incomplete wins; later rows for the same course are the
            // ones after it.
            if (isset($next[$courseId]) || $row->completed !== null) {
                continue;
            }

            $next[$courseId] = [
                'id'    => (int) $row->item_id,
                'title' => (string) apply_filters('the_title', $row->post_title, (int) $row->item_id), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's filter, so titles match get_the_title()
            ];
        }

        return $next;
    }

    /**
     * The component courses of a bundle, from `ld_course_steps`.
     *
     * The legacy asks learndash_get_course_steps($id, ['sfwd-courses']), which
     * reads this same meta. Read directly because the caller has already primed
     * the post-meta cache, so it costs no query and needs no LearnDash - one
     * fewer thing to reimplement when LearnDash is switched off.
     *
     * @return int[]
     */
    public static function bundleComponents(int $courseId): array
    {
        $steps = get_post_meta($courseId, 'ld_course_steps', true);

        if (! is_array($steps) || ! isset($steps['steps']['h']['sfwd-courses'])) {
            return [];
        }

        $components = $steps['steps']['h']['sfwd-courses'];

        return is_array($components) ? array_map('intval', array_keys($components)) : [];
    }
}
