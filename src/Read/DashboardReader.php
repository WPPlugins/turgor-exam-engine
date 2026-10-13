<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Content\Types;
use Turgor\LMS\Schema\Tables;

/**
 * The student dashboard, from tg_* instead of from LearnDash.
 *
 * THE LAST THING LEARNDASH DOES FOR THIS SITE
 *
 * Every read route has been ours for a while; this screen was the holdout.
 * LB_Dashboard_Data reads `_sfwd-quizzes` usermeta and joins LearnDash's own
 * `learndash_pro_quiz_statistic`, `_question` and `_category` tables, so
 * deactivating LearnDash takes the dashboard down with it. Nothing else breaks.
 *
 * THE SHAPE IS FROZEN, AND THAT IS NOT NEGOTIABLE HERE
 *
 * The legacy says so in its own docblock: the Android app's DashboardApi calls
 * this and Gson deserializes it against DTOs keyed to these exact field names.
 * Adding a key is harmless - Gson ignores what it does not know - but renaming,
 * removing or repurposing one breaks installed builds, and a user who declines
 * a flexible update runs the old APK forever. So every key below is the legacy's
 * key, including the ones that are badly named.
 *
 * WHAT GETS BETTER ANYWAY
 *
 *   The aggregate scan is gone. The legacy reads EVERY `_sfwd-quizzes` row on
 *   the site, unserializes each one, and caches the result in an option
 *   refreshed by WP-Cron - an apparatus that exists solely because usermeta
 *   cannot be queried. Over turgee_attempts it is one GROUP BY, always current.
 *
 *   Percentage comes from score/max_score, which the fidelity check verified
 *   against all 132 attempts LearnDash holds. Sixteen of those differ, and on
 *   every one LearnDash is the wrong one: its total_points reads `of 0` on a
 *   45-question paper, and it divides by that zero to show a student 0% for an
 *   attempt they scored 28 points on. This does not reproduce that.
 *
 *   Topic breakdown comes from turgee_quiz_sections, which was imported once, so
 *   it survives LearnDash being removed. The legacy joins three LearnDash
 *   tables live.
 *
 *   `timespent` is the whole-attempt figure, not a sum of per-question times.
 *   Those total 3,539,023,034 seconds across this site.
 *
 * WHAT IS DELIBERATELY UNCHANGED
 *
 *   Percentages are not clamped. A student with negative marking can finish
 *   below zero and the legacy says the same in its own comment.
 *
 *   `attempts` are ordered by date and `series` by most recent activity, so a
 *   student sees what they are working on now.
 *
 * READ-ONLY.
 */
final class DashboardReader
{
    /**
     * The app-facing payload. Keys are the legacy's, exactly.
     *
     * @return array<string, mixed>
     */
    public static function summary(int $userId): array
    {
        $attempts = self::attempts($userId);
        $shopUrl  = function_exists('wc_get_page_permalink')
            ? wc_get_page_permalink('shop')
            : home_url('/');

        if ($attempts === []) {
            return [
                'total_tests'     => 0,
                'average_score'   => 0,
                'best_score'      => 0,
                'total_time'      => 0,
                'quiz_streak'     => ['current' => 0, 'longest' => 0],
                'activity_streak' => ['current' => 0, 'longest' => 0],
                'activity_map'    => [],
                'my_courses'      => self::myCourses($userId),
                'shop_url'        => $shopUrl,
                'series'          => [],
            ];
        }

        $percentages = array_map(static fn (array $a): float => $a['percentage'], $attempts);

        $quizTimestamps     = array_map(static fn (array $a): int => $a['completed'], $attempts);
        $learningTimestamps = self::learningTimestamps($userId);
        $allTimestamps      = array_merge($quizTimestamps, $learningTimestamps);

        return [
            'total_tests'        => count($attempts),
            'average_score'      => round(array_sum($percentages) / count($percentages), 1),
            'best_score'         => round(max($percentages), 1),
            'total_time'         => (int) array_sum(array_map(static fn (array $a): int => $a['timespent'], $attempts)),
            'quiz_streak'        => self::streaks($quizTimestamps),
            'activity_streak'    => self::streaks($allTimestamps),
            'activity_map'       => self::activityMap($allTimestamps),
            'score_distribution' => self::distribution($percentages),
            'my_courses'         => self::myCourses($userId),
            'shop_url'           => $shopUrl,
            'series'             => self::series($userId, $attempts),
        ];
    }

    /**
     * One student's graded attempts, already carrying everything the payload
     * needs about the quiz they belong to.
     *
     * Public: this is the raw, per-attempt shape (percentage, timespent, a
     * completion timestamp) that Turgor Exam Engine Pro's Dashboard add-on merges
     * exam attempts against before recomputing the summary's headline
     * figures - see its Exam\DashboardBridge. Kept in one place rather than
     * asking Pro to re-derive it from summary()'s already-aggregated output.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function attempts(int $userId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT a.id, a.quiz_id, a.course_id, a.score, a.max_score,
                    a.correct_count, a.wrong_count, a.unanswered_count,
                    a.time_spent_seconds, a.submitted_at,
                    q.quiz_post_id,
                    (SELECT COUNT(*) FROM %i x WHERE x.attempt_id = a.id) AS answers
               FROM %i a
               LEFT JOIN %i q ON q.id = a.quiz_id
              WHERE a.user_id = %d AND a.submitted_at IS NOT NULL
              ORDER BY a.submitted_at ASC, a.id ASC',
            Tables::attemptAnswers(),
            Tables::attempts(),
            Tables::quizzes(),
            $userId
        ));

        $attempts = [];

        foreach ($rows as $row) {
            $max = $row->max_score === null ? 0.0 : (float) $row->max_score;

            $attempts[] = [
                'id'         => (int) $row->id,
                'turgee_quiz_id' => (int) $row->quiz_id,

                // The app's `quiz_id` has always been the POST id, because the
                // legacy fed it straight to get_the_title(). Kept, so the field
                // keeps meaning what installed builds expect.
                'quiz_id'    => (int) $row->quiz_post_id,
                'course_id'  => (int) $row->course_id,

                // Not clamped. With negative marking a student can finish below
                // zero, and hiding that would defeat the scheme.
                'percentage' => $max > 0.0 ? round(((float) $row->score / $max) * 100, 2) : 0.0,
                'has_max'    => $max > 0.0,
                'correct'    => (int) $row->correct_count,
                'incorrect'  => (int) $row->wrong_count,
                'skipped'    => (int) $row->unanswered_count,
                'timespent'  => (int) $row->time_spent_seconds,
                'completed'  => (int) strtotime((string) $row->submitted_at . ' UTC'),
                'answers'    => (int) $row->answers,
            ];
        }

        return $attempts;
    }

    /**
     * @param array<int, array<string, mixed>> $attempts
     * @return array<int, array<string, mixed>>
     */
    private static function series(int $userId, array $attempts): array
    {
        $byCourse = [];

        foreach ($attempts as $attempt) {
            $byCourse[(int) $attempt['course_id']][] = $attempt;
        }

        $quizAverages = self::quizAverages(array_column($attempts, 'turgee_quiz_id'));
        $lessons      = self::lessonsForQuizzes(array_column($attempts, 'quiz_id'));
        $series       = [];

        foreach ($byCourse as $courseId => $courseAttempts) {
            $percentages = array_map(static fn (array $a): float => $a['percentage'], $courseAttempts);
            $quizIds     = array_unique(array_column($courseAttempts, 'turgee_quiz_id'));
            $inCourse    = $courseId > 0 ? self::quizCount($courseId) : 0;

            $points = [];

            foreach ($courseAttempts as $attempt) {
                $stats   = $quizAverages[$attempt['turgee_quiz_id']] ?? null;
                $lessonId = $lessons[$attempt['quiz_id']] ?? null;

                $points[] = [
                    'quiz_id'      => $attempt['quiz_id'],
                    'quiz_title'   => self::quizTitle($attempt),
                    'lesson_id'    => $lessonId,
                    'lesson_title' => $lessonId !== null ? (string) get_the_title($lessonId) : null,
                    'score'        => $attempt['percentage'],
                    'date'         => gmdate('Y-m-d', $attempt['completed']),
                    'timespent'    => $attempt['timespent'],
                    'percentile'   => $stats === null ? null : self::percentile($attempt['percentage'], $stats['scores']),
                    'avg_score'    => $stats === null ? null : round($stats['average'], 1),
                    'correct'      => $attempt['correct'],
                    'incorrect'    => $attempt['incorrect'],
                    'skipped'      => $attempt['skipped'],
                    'topics'       => self::topics($attempt['id']),

                    // The legacy encodes "is this reviewable" into this field:
                    // a plain id means a stored per-question review exists, an
                    // "ld_" prefix means one could only be reconstructed from
                    // LearnDash's statistics table, and null means neither.
                    //
                    // turgee_attempt_answers holds every answer for every attempt
                    // uniformly, so there is no second-class case left - an
                    // attempt with answer rows is reviewable, full stop. The
                    // "ld_" branch is deliberately never produced: it named a
                    // LearnDash table that is about to stop existing.
                    'attempt_id'   => $attempt['answers'] > 0 ? (string) $attempt['id'] : null,
                ];
            }

            $series[] = [
                'series_id'     => $courseId,
                'series_name'   => $courseId > 0 ? (string) get_the_title($courseId) : 'Tests',
                'tests_taken'   => count($quizIds),
                'total_tests'   => $inCourse > 0 ? $inCourse : count($quizIds),
                'average_score' => round(array_sum($percentages) / count($percentages), 1),
                'total_time'    => (int) array_sum(array_column($courseAttempts, 'timespent')),
                'last_activity' => max(array_column($courseAttempts, 'completed')),
                'attempts'      => $points,
                'leaderboard'   => $courseId > 0 ? self::leaderboard($courseId, $userId) : null,
            ];
        }

        // Most recently active first, so a student sees what they are working
        // on rather than whatever they happened to start first.
        usort($series, static fn (array $a, array $b): int => $b['last_activity'] <=> $a['last_activity']);

        return $series;
    }

    /**
     * A quiz's name.
     *
     * There are 462 pro-quiz masters against 373 quiz posts on this site, so 89
     * quizzes have no post and get_the_title() returns an empty string for
     * them - which is what the legacy dashboard has been displaying. A visible
     * placeholder is worse than a name and better than a blank row that looks
     * like a rendering fault.
     *
     * @param array<string, mixed> $attempt
     */
    private static function quizTitle(array $attempt): string
    {
        $title = $attempt['quiz_id'] > 0 ? (string) get_the_title($attempt['quiz_id']) : '';

        return $title !== '' ? $title : 'Quiz #' . $attempt['turgee_quiz_id'];
    }

    /**
     * Every score ever recorded for these quizzes, for percentile and average.
     *
     * This one query replaces the legacy's entire aggregate apparatus: a full
     * scan of wp_usermeta, an unserialize per student, a stored option and a
     * WP-Cron job to refresh it. That machinery exists only because usermeta
     * cannot be queried, and it goes stale between runs.
     *
     * @param int[] $quizIds
     * @return array<int, array{scores:float[], average:float}>
     */
    private static function quizAverages(array $quizIds): array
    {
        global $wpdb;

        $quizIds = array_values(array_unique(array_map('intval', $quizIds)));

        if ($quizIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($quizIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT quiz_id, (score / max_score) * 100 AS percentage
               FROM %i
              WHERE quiz_id IN ('
            . $placeholders
            . ')
                AND max_score IS NOT NULL AND max_score > 0
                AND submitted_at IS NOT NULL',
            Tables::attempts(),
            ...$quizIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $byQuiz = [];

        foreach ($rows as $row) {
            $byQuiz[(int) $row->quiz_id][] = (float) $row->percentage;
        }

        $stats = [];

        foreach ($byQuiz as $quizId => $scores) {
            $stats[$quizId] = [
                'scores'  => $scores,
                'average' => array_sum($scores) / count($scores),
            ];
        }

        return $stats;
    }

    /**
     * @param float[] $scores
     */
    private static function percentile(float $score, array $scores): ?float
    {
        if ($scores === []) {
            return null;
        }

        $atOrBelow = count(array_filter($scores, static fn (float $s): bool => $s <= $score));

        return round(($atOrBelow / count($scores)) * 100, 1);
    }

    /**
     * Per-topic accuracy for one attempt.
     *
     * The legacy joins learndash_pro_quiz_statistic to _question to _category,
     * live, every time. All three go when LearnDash goes. Since schema 1.22.0
     * each turgee_questions row carries its own topic and subtopic, so this is
     * one join and it survives. Rows come back grouped by topic, not in
     * section order.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function topics(int $attemptId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT q.topic, q.subtopic,
                    SUM(CASE WHEN x.is_correct = 1 THEN 1 ELSE 0 END) AS correct,
                    SUM(CASE WHEN x.is_correct = 0 THEN 1 ELSE 0 END) AS incorrect
               FROM %i x
               JOIN %i q ON q.id = x.question_id
              WHERE x.attempt_id = %d
              GROUP BY q.topic, q.subtopic',
            Tables::attemptAnswers(),
            Tables::questions(),
            $attemptId
        ));

        // A single uncategorised bucket is not a breakdown, it is the whole
        // paper wearing a label. The legacy makes the same call.
        if (count($rows) === 1 && empty($rows[0]->topic)) {
            return [];
        }

        $topics = [];
        $idx = 1;

        foreach ($rows as $row) {
            $topicName = !empty($row->topic) ? $row->topic : 'Uncategorized';
            if (!empty($row->subtopic)) {
                $topicName .= ' - ' . $row->subtopic;
            }

            $correct   = (int) $row->correct;
            $incorrect = (int) $row->incorrect;
            $total     = $correct + $incorrect;

            $topics[] = [
                'category_id'   => $idx++,
                'category_name' => $topicName,
                'correct'       => $correct,
                'incorrect'     => $incorrect,
                'accuracy'      => $total > 0 ? round(($correct / $total) * 100, 1) : 0,
            ];
        }

        return $topics;
    }

    /**
     * Top scorers on a course, plus the student's own rank even when they are
     * outside the top N.
     *
     * @return array<string, mixed>
     */
    private static function leaderboard(int $courseId, int $userId, int $limit = 10): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT user_id, AVG((score / max_score) * 100) AS average
               FROM %i
              WHERE course_id = %d
                AND max_score IS NOT NULL AND max_score > 0
                AND submitted_at IS NOT NULL
              GROUP BY user_id
              ORDER BY average DESC',
            Tables::attempts(),
            $courseId
        ));

        if ($rows === []) {
            return ['top' => [], 'your_rank' => null, 'total_students' => 0];
        }

        $ranked   = [];
        $yourRank = null;

        foreach ($rows as $index => $row) {
            $rowUserId = (int) $row->user_id;

            if ($rowUserId === $userId) {
                $yourRank = $index + 1;
            }

            if ($index < $limit) {
                $user = get_userdata($rowUserId);

                $ranked[] = [
                    'user_id' => $rowUserId,
                    'name'    => $user ? $user->display_name : 'Student',
                    'average' => round((float) $row->average, 1),
                    'is_you'  => $rowUserId === $userId,
                ];
            }
        }

        return [
            'top'            => $ranked,
            'your_rank'      => $yourRank,
            'total_students' => count($rows),
        ];
    }

    /**
     * Courses the student can reach, with progress.
     *
     * The legacy calls learndash_user_get_enrolled_courses() and then
     * learndash_course_progress() once per course. Both are gone here:
     * enrollment is CourseAccess's question and progress is a cache row.
     *
     * Public: also the source for `[turgee_continue_learning]`, which needs the
     * same per-course next-lesson figures and has no reason to recompute
     * them - see ContinueLearning::html().
     *
     * @return array<int, array<string, mixed>>
     */
    public static function myCourses(int $userId): array
    {
        global $wpdb;

        if ($userId <= 0) {
            return [];
        }

        $courseIds = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM %i
              WHERE post_type = %s AND post_status = %s
              ORDER BY ID ASC",
            $wpdb->posts,
            Types::course(),
            'publish'
        )));

        if ($courseIds === []) {
            return [];
        }

        $access   = CourseAccess::forUser($userId, $courseIds);
        $progress = CourseReader::progress($userId, $courseIds);
        $lessons  = CourseReader::lessonCounts($courseIds);
        $touched  = self::lastAccessed($userId);
        $next     = CourseReader::nextLesson($userId, $courseIds);

        $courses = [];

        foreach ($courseIds as $courseId) {
            if (($access[$courseId] ?? false) === false) {
                continue;
            }

            $cached = $progress[$courseId] ?? null;

            $courses[] = [
                'course_id'     => $courseId,
                'title'         => (string) get_the_title($courseId),
                'permalink'     => (string) get_permalink($courseId),
                'thumbnail'     => get_the_post_thumbnail_url($courseId, 'medium') ?: null,
                'percentage'    => (int) ($cached['percent'] ?? 0),
                'completed'     => (int) ($cached['completed_lessons'] ?? 0),
                // The live count, not the cache row's - same reasoning as
                // the /courses handler: a course the student has not started
                // has no row (it read "0 of 0 lessons"), and a row written
                // before lessons were added stays at a stale 0.
                //
                // Falls back to the cache row when the live count finds no
                // lessons at all, rather than reporting 0: 0.3.11 did not,
                // and a row saying "4 completed" then read "4 of 0 lessons".
                'total'         => ($lessons[$courseId] ?? 0) ?: (int) ($cached['total_lessons'] ?? 0),
                'last_accessed' => $touched[$courseId] ?? 0,

                // Additive, and already shipping. CourseProgressDto has always
                // declared both and the legacy sent neither, so the dashboard
                // has only ever seen null there.
                'last_lesson'    => $next[$courseId]['title'] ?? null,
                'last_lesson_id' => $next[$courseId]['id'] ?? null,
            ];
        }

        // Least complete first, so unfinished courses lead and finished ones
        // sink. The legacy sorts the same way.
        usort($courses, static fn (array $a, array $b): int => $a['percentage'] <=> $b['percentage']);

        return $courses;
    }

    /**
     * @return array<int, int>
     */
    private static function lastAccessed(int $userId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT course_id, last_accessed_at
               FROM %i
              WHERE user_id = %d AND last_accessed_at IS NOT NULL',
            Tables::progressCache(),
            $userId
        ));

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->course_id] = (int) strtotime((string) $row->last_accessed_at . ' UTC');
        }

        return $map;
    }

    /**
     * Lesson and topic completions - NOT quizzes, which come from the attempts.
     *
     * Public for the same reason attempts() is: Pro's Exam\DashboardBridge
     * needs this to fold exam-completion days into activity_streak /
     * activity_map alongside quiz and lesson activity, and summary()'s own
     * output only ever exposes the already-merged result.
     *
     * @return int[]
     */
    public static function learningTimestamps(int $userId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT completed_at FROM %i
              WHERE user_id = %d AND status = 'completed' AND completed_at IS NOT NULL",
            Tables::progress(),
            $userId
        ));

        return array_map(static fn ($value): int => (int) strtotime((string) $value . ' UTC'), $rows);
    }

    /**
     * How many quizzes a course contains, counting both levels.
     *
     * turgee_course_structure holds course-level quizzes and turgee_lesson_structure
     * holds the ones under a lesson or topic. Counting one table would report
     * "3 of 1 tests taken".
     */
    private static function quizCount(int $courseId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM (
                 SELECT item_id FROM %i
                  WHERE course_id = %d AND item_type = 'quiz'
                 UNION
                 SELECT l.item_id FROM %i l
                   JOIN %i c
                     ON c.item_id = l.lesson_id AND c.course_id = %d
                  WHERE l.item_type = 'quiz'
             ) AS all_quizzes",
            Tables::courseStructure(),
            $courseId,
            Tables::lessonStructure(),
            Tables::courseStructure(),
            $courseId
        ));
    }

    /**
     * Which lesson each quiz belongs to.
     *
     * The legacy reads a `lesson_id` postmeta per quiz. That mapping is already
     * in turgee_lesson_structure, and reading it there means one query for the
     * whole payload instead of one per attempt.
     *
     * @param int[] $quizPostIds
     * @return array<int, int>
     */
    private static function lessonsForQuizzes(array $quizPostIds): array
    {
        global $wpdb;

        $quizPostIds = array_values(array_filter(array_unique(array_map('intval', $quizPostIds))));

        if ($quizPostIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($quizPostIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT item_id, lesson_id FROM %i
              WHERE item_type = 'quiz' AND item_id IN ("
            . $placeholders
            . ')',
            Tables::lessonStructure(),
            ...$quizPostIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->item_id] = (int) $row->lesson_id;
        }

        return $map;
    }

    /**
     * Current and longest daily streak.
     *
     * Days are bucketed in UTC, matching the legacy's gmdate() exactly. A
     * streak is "current" only if the last active day is today or yesterday -
     * otherwise it has been broken and showing it would be a lie the student
     * would act on.
     *
     * @param int[] $timestamps
     * @return array{current:int, longest:int}
     */
    public static function streaks(array $timestamps): array
    {
        $timestamps = array_filter(array_map('intval', $timestamps));

        if ($timestamps === []) {
            return ['current' => 0, 'longest' => 0];
        }

        $days = array_values(array_unique(array_map(
            static fn (int $ts): string => gmdate('Y-m-d', $ts),
            $timestamps
        )));

        sort($days);

        $longest = 1;
        $run     = 1;

        for ($i = 1, $count = count($days); $i < $count; $i++) {
            $run = self::consecutive($days[$i - 1], $days[$i]) ? $run + 1 : 1;
            $longest = max($longest, $run);
        }

        $last    = end($days);
        $current = 0;

        if ($last === gmdate('Y-m-d') || $last === gmdate('Y-m-d', strtotime('-1 day'))) {
            $current = 1;

            for ($i = count($days) - 1; $i > 0; $i--) {
                if (! self::consecutive($days[$i - 1], $days[$i])) {
                    break;
                }

                $current++;
            }
        }

        return ['current' => $current, 'longest' => $longest];
    }

    private static function consecutive(string $earlier, string $later): bool
    {
        return (int) round((strtotime($later) - strtotime($earlier)) / DAY_IN_SECONDS) === 1;
    }

    /**
     * Public alongside streaks()/distribution() for the same reason - a pure
     * function over a timestamp list, safe to reuse once a caller (Pro's
     * Exam\DashboardBridge) has its own combined list to bucket.
     *
     * @param int[] $timestamps
     * @return array<string, int>
     */
    public static function activityMap(array $timestamps): array
    {
        $map = [];

        foreach ($timestamps as $timestamp) {
            if ((int) $timestamp <= 0) {
                continue;
            }

            $day = gmdate('Y-m-d', (int) $timestamp);
            $map[$day] = ($map[$day] ?? 0) + 1;
        }

        return $map;
    }

    /**
     * Score bands for the distribution chart.
     *
     * The bottom band explicitly absorbs negative percentages, which are real
     * on a paper with negative marking. Empty bands are dropped so the chart is
     * not padded with zero slices.
     *
     * @param float[] $percentages
     * @return array<string, int>
     */
    public static function distribution(array $percentages): array
    {
        $buckets = [
            '90-100%'   => 0,
            '75-89%'    => 0,
            '60-74%'    => 0,
            '40-59%'    => 0,
            'Below 40%' => 0,
        ];

        foreach ($percentages as $percentage) {
            if ($percentage >= 90) {
                $buckets['90-100%']++;
            } elseif ($percentage >= 75) {
                $buckets['75-89%']++;
            } elseif ($percentage >= 60) {
                $buckets['60-74%']++;
            } elseif ($percentage >= 40) {
                $buckets['40-59%']++;
            } else {
                $buckets['Below 40%']++;
            }
        }

        return array_filter($buckets);
    }
}
