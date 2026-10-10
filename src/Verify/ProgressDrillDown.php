<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Step by step, for one student on one course: what do we think, what does
 * LearnDash think, and where exactly do they part company?
 *
 * WHY A DRILL-DOWN AND NOT MORE ARITHMETIC
 *
 * ProgressComparison reported 37 of 42 rows with a different total_steps and 7
 * with a different completed_steps. The first has an obvious candidate
 * explanation - ProgressCacheRebuilder::countSteps() counts lessons, topics
 * AND quizzes, and LearnDash's total is consistently smaller. The second does
 * not: completed differs in BOTH directions. One student showed 47 where
 * LearnDash said 27, another showed 8 where LearnDash said 11.
 *
 * A denominator that is merely wider cannot produce a numerator that is
 * smaller. So there are at least two separate things going on, and guessing
 * which is which from six aggregate numbers is exactly how four of the six
 * importer bugs happened. This lists the steps.
 *
 * READ-ONLY. It writes nothing.
 */
final class ProgressDrillDown
{
    /**
     * @return array{
     *   available:bool,
     *   by_type:array<string, array{total:int, ours:int, theirs:int}>,
     *   ours_total:int, ours_completed:int,
     *   ld_total:int, ld_completed:int,
     *   differing:array<int, array{step_id:int, type:string, title:string, ours:bool, theirs:?bool}>
     * }
     */
    public static function forUser(int $userId, int $courseId): array
    {
        $steps = self::steps($courseId);
        $ours  = self::ourCompletions($userId, $courseId);
        $meta  = self::legacyMetaCompletions($userId, $courseId);

        $byType    = [];
        $differing = [];

        foreach ($steps as $step) {
            $type = $step['type'];

            if (! isset($byType[$type])) {
                $byType[$type] = ['total' => 0, 'ours' => 0, 'theirs' => 0, 'meta' => 0];
            }

            $byType[$type]['total']++;

            $weSay   = isset($ours[$step['id']]);
            $metaSay = isset($meta[$step['id']]);
            $theySay = self::learnDashSays($userId, $courseId, $step['id'], $type);

            if ($weSay) {
                $byType[$type]['ours']++;
            }

            if ($theySay === true) {
                $byType[$type]['theirs']++;
            }

            if ($metaSay) {
                $byType[$type]['meta']++;
            }

            // Only where they part company. A list of every step on a
            // 61-step course, mostly agreeing, buries the four rows worth
            // reading.
            if ($theySay !== null && $weSay !== $theySay) {
                $differing[] = [
                    'step_id' => $step['id'],
                    'type'    => $type,
                    'title'   => (string) get_the_title($step['id']),
                    'ours'    => $weSay,
                    'theirs'  => $theySay,
                    'meta'    => $metaSay,
                ];
            }
        }

        $ld = function_exists('learndash_course_progress')
            ? learndash_course_progress(['user_id' => $userId, 'course_id' => $courseId, 'array' => true])
            : null;

        return [
            'available'      => function_exists('learndash_course_progress'),
            'by_type'        => $byType,
            'ours_total'     => count($steps),
            'ours_completed' => array_sum(array_column($byType, 'ours')),
            'ld_total'       => is_array($ld) ? (int) ($ld['total'] ?? 0) : 0,
            'ld_completed'   => is_array($ld) ? (int) ($ld['completed'] ?? 0) : 0,
            'differing'      => $differing,
            'raw_meta'       => self::rawMetaCounters($userId, $courseId),
            'steps'          => self::describeSteps($steps),
        ];
    }

    /**
     * Every step the cache counts, with its type.
     *
     * Deliberately rebuilt here rather than reusing
     * ProgressCacheRebuilder::countSteps(), which returns IDs without types -
     * and the types are the whole question.
     *
     * @return array<int, array{id:int, type:string}>
     */
    private static function steps(int $courseId): array
    {
        global $wpdb;

        $steps     = [];
        $lessonIds = [];

        foreach ((array) $wpdb->get_results($wpdb->prepare(
            'SELECT item_id, item_type FROM %i
              WHERE course_id = %d AND item_type IN (%s, %s)',
            Tables::courseStructure(),
            $courseId,
            'lesson',
            'quiz'
        )) as $row) {
            $id   = (int) $row->item_id;
            $type = (string) $row->item_type;

            $steps[] = [
                'id'   => $id,
                'type' => $type === 'quiz' ? 'course quiz' : 'lesson',
            ];

            if ($type === 'lesson') {
                $lessonIds[] = $id;
            }
        }

        if ($lessonIds === []) {
            return $steps;
        }

        $placeholders = implode(',', array_fill(0, count($lessonIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        foreach ((array) $wpdb->get_results($wpdb->prepare(
            'SELECT item_id, item_type FROM %i
              WHERE lesson_id IN ('
            . $placeholders
            . ')',
            Tables::lessonStructure(),
            ...$lessonIds
        )) as $row) {
            $steps[] = [
                'id'   => (int) $row->item_id,
                'type' => (string) $row->item_type === 'quiz' ? 'lesson quiz' : 'topic',
            ];
        }

        return $steps;
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
    }

    /**
     * Each counted step with the post type WordPress actually gives it.
     *
     * Added because the totals disagreed in a way completions cannot explain:
     * on course 33730 the usermeta reports a denominator of 1, our tables 2,
     * and learndash_course_progress() 2 - while every per-step verdict agrees.
     * A disagreement about the DENOMINATOR is a disagreement about what the
     * course contains, not about who finished what.
     *
     * If a row we call a `lesson` is really an `sfwd-quiz` post, that is our
     * importer's bug. If both are genuinely `sfwd-lessons`, our structure is
     * right and LearnDash's aggregate is not. The two are indistinguishable
     * from any count, and this is the cheapest thing that separates them.
     *
     * @param array<int, array{id:int, type:string}> $steps
     * @return array<int, array{id:int, our_type:string, post_type:string, title:string}>
     */
    private static function describeSteps(array $steps): array
    {
        $out = [];

        foreach ($steps as $step) {
            $post = get_post($step['id']);

            $out[] = [
                'id'        => $step['id'],
                'our_type'  => $step['type'],
                'post_type' => $post instanceof \WP_Post ? $post->post_type : '(no post)',
                'title'     => $post instanceof \WP_Post ? $post->post_title : '',
            ];
        }

        return $out;
    }
    /**
     * The scalar counters `_sfwd-course_progress` stores ALONGSIDE its arrays.
     *
     * LearnDash writes both: `['lessons' => [...], 'topics' => [...]]` and a
     * pair of totals, `['completed' => n, 'total' => n]`. They are supposed to
     * agree. On course 33730 they do not:
     * learndash_course_progress() reported 2 of 2 while
     * learndash_is_lesson_complete() said only one of the two lessons was done,
     * and our tables agreed with the per-step answer.
     *
     * If the scalar says 2 while the `lessons` array marks 1, the aggregate is
     * a stale cached counter its own per-step API contradicts - and the number
     * we hold is the more correct one. That is a conclusion worth reading off
     * the data rather than inferring, which is why this is printed rather than
     * described.
     *
     * @return array{completed:?int, total:?int, lessons_marked:int, topics_marked:int}
     */
    private static function rawMetaCounters(int $userId, int $courseId): array
    {
        $meta = get_user_meta($userId, '_sfwd-course_progress', true);

        if (! is_array($meta) || ! is_array($meta[$courseId] ?? null)) {
            return ['completed' => null, 'total' => null, 'lessons_marked' => 0, 'topics_marked' => 0];
        }

        $course = $meta[$courseId];

        $lessons = 0;

        foreach ((array) ($course['lessons'] ?? []) as $status) {
            $lessons += empty($status) ? 0 : 1;
        }

        $topics = 0;

        foreach ((array) ($course['topics'] ?? []) as $group) {
            foreach ((array) $group as $status) {
                $topics += empty($status) ? 0 : 1;
            }
        }

        return [
            'completed'      => isset($course['completed']) ? (int) $course['completed'] : null,
            'total'          => isset($course['total']) ? (int) $course['total'] : null,
            'lessons_marked' => $lessons,
            'topics_marked'  => $topics,
        ];
    }
    /**
     * LearnDash's OTHER progress store: `_sfwd-course_progress` usermeta.
     *
     * The importer read `wp_learndash_user_activity`. LearnDash has kept a
     * second record since long before that table existed - a usermeta array
     * shaped
     *
     *     [ course_id ]['lessons'][ lesson_id ]        = 1
     *     [ course_id ]['topics' ][ lesson_id ][ tid ] = 1
     *
     * and its own completion checks consult it. The two can disagree: an
     * account whose completions predate the activity table, or a restore that
     * brought back usermeta without it, has lessons marked done in one store
     * and absent from the other.
     *
     * This column is here to test exactly that, because the drill-down showed
     * LearnDash deriving five lesson completions for user 16 that turgee_progress
     * has no row for - and turgee_progress was built from the activity table
     * alone. Same shape as the attempt rails: two stores, one read.
     *
     * @return array<int, true>
     */
    private static function legacyMetaCompletions(int $userId, int $courseId): array
    {
        $meta = get_user_meta($userId, '_sfwd-course_progress', true);

        if (! is_array($meta) || ! isset($meta[$courseId]) || ! is_array($meta[$courseId])) {
            return [];
        }

        $course = $meta[$courseId];
        $done   = [];

        foreach ((array) ($course['lessons'] ?? []) as $lessonId => $status) {
            if (! empty($status)) {
                $done[(int) $lessonId] = true;
            }
        }

        foreach ((array) ($course['topics'] ?? []) as $topics) {
            foreach ((array) $topics as $topicId => $status) {
                if (! empty($status)) {
                    $done[(int) $topicId] = true;
                }
            }
        }

        return $done;
    }

    /**
     * @return array<int, true>
     */
    private static function ourCompletions(int $userId, int $courseId): array
    {
        global $wpdb;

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

    /**
     * LearnDash's own verdict on one step, or null when it cannot be asked.
     *
     * These are LearnDash's DERIVED answers, not a lookup of the activity row
     * the importer read. That difference is the point: if
     * learndash_is_lesson_complete() returns true for a lesson with no
     * completion activity of its own - because every topic under it is done,
     * say - then turgee_progress is not missing a row, it is missing a RULE, and
     * those are different bugs with different fixes.
     */
    private static function learnDashSays(int $userId, int $courseId, int $stepId, string $type): ?bool
    {
        if ($type === 'lesson' && function_exists('learndash_is_lesson_complete')) {
            return (bool) learndash_is_lesson_complete($userId, $stepId, $courseId);
        }

        if ($type === 'topic' && function_exists('learndash_is_topic_complete')) {
            return (bool) learndash_is_topic_complete($userId, $stepId, $courseId);
        }

        // Quizzes are NOT compared, deliberately.
        //
        // The first version asked learndash_is_quiz_notcomplete() with
        // [$stepId => $stepId] and read an empty return as "complete". It
        // returned complete for all 34 quizzes, for BOTH students, including
        // one with two quiz completions to his name - a verdict that cannot
        // be true and was produced by calling the function with the wrong
        // shape rather than by any fact about the data.
        //
        // It also compares nothing real: learndash_course_progress() does not
        // count quizzes as course steps at all. On this course its total is
        // 27, which is exactly 24 lessons + 3 topics, with 34 quizzes
        // excluded. So there is no LearnDash verdict here to disagree with.
        //
        // null means "not comparable", and the caller skips it rather than
        // counting it as a difference.
        return null;

        return null;
    }
}
