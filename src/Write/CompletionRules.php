<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Read\QuizReader;
use Turgor\LMS\Schema\Tables;

/**
 * May this student complete this lesson yet?
 *
 * WHY WE ANSWER THIS OURSELVES
 *
 * LearnDash answers it too: learndash_process_mark_complete() returns false
 * when a lesson still has unfinished topics. The legacy endpoint took that
 * false and returned 409 "Lesson cannot be marked complete yet".
 *
 * Deferring to it would have been the easy option and the wrong one:
 *
 *   - It dies with LearnDash. The entire point of this programme is that the
 *     site keeps working when LearnDash is switched off. A rule that lives
 *     only inside a plugin being removed is a rule that silently stops being
 *     enforced on removal day - and nobody would notice, because the failure
 *     mode is "everything is permitted".
 *   - It is opaque. `false` carries no reason, so the student is told "not
 *     yet" with nothing about WHAT is missing. Our own check knows exactly
 *     which topics are outstanding and can say so.
 *   - It is slow. LearnDash re-walks course meta per call; this is one indexed
 *     read of a table we already maintain.
 *
 * So the rule is ours. LearnDash still gets told, and if it disagrees that
 * disagreement is recorded - but it does not get a vote.
 *
 * WHAT IS ENFORCED, AND WHAT IS NOT
 *
 * Enforced: every child TOPIC of the lesson must be completed, and - when
 * switched on - every child QUIZ must have a passing attempt.
 *
 * The quiz rule uses the REAL pass mark. `turgee_quizzes.passing_percent` is
 * imported from `_sfwd-quiz`'s `sfwd-quiz_passingpercentage`, which is the same
 * value LearnDash compares against in ld-course-progress.php:
 *
 *     $pass = ( $quiz['score'] * 100 / $quiz['count'] >= $passingpercentage );
 *
 * A quiz whose pass mark is NULL passes on any submitted attempt. That is the
 * safe direction: an unknown threshold must not lock a student out of a lesson
 * they have already sat the quiz for.
 *
 * Quiz gating is OFF by default, because switching it on changes who can
 * complete what on a live site - that is a decision, not a default.
 *
 * NOT enforced, deliberately and visibly: linear course progression and lesson
 * timers. Both are LearnDash course settings, neither is imported, and neither
 * is in use on this site's courses.
 */
final class CompletionRules
{
    /**
     * The option that switches quiz gating on.
     *
     * A stored setting rather than only a filter, because "add a line to a PHP
     * file on the live server" is not a switch anyone should have to throw to
     * change who may complete a lesson - and it is a worse one to have to throw
     * BACK in a hurry. This is reversible from a checkbox.
     *
     * The filter still wins over the option, so a site that prefers the rule
     * decided in code keeps that.
     */
    public const QUIZ_GATE_OPTION = 'turgee_completion_require_quiz';

    /**
     * Child step types that must be complete before their parent lesson can be.
     *
     * @return string[]
     */
    public static function requiredChildTypes(): array
    {
        $default = ['topic'];

        if (self::quizGateEnabled()) {
            $default[] = 'quiz';
        }

        $types = (array) apply_filters('turgee_completion_required_child_types', $default);

        return array_values(array_intersect(['topic', 'quiz'], $types));
    }

    public static function quizGateEnabled(): bool
    {
        return get_option(self::QUIZ_GATE_OPTION) === 'yes';
    }

    /**
     * Turning it on is a decision about a live site, so it is stored as one.
     *
     * Switching this on can stop a student completing a lesson they could have
     * completed a minute earlier - specifically, one whose quiz they have never
     * passed. The audit on the Tools page reports how many students that is
     * BEFORE the switch is thrown, which is the only reason it is safe to
     * expose as a checkbox at all.
     */
    public static function setQuizGate(bool $enabled): void
    {
        update_option(self::QUIZ_GATE_OPTION, $enabled ? 'yes' : 'no', false);
    }

    /**
     * The steps standing in the way, in the order the student sees them.
     *
     * Empty means the lesson may be completed. The list is returned rather
     * than a bare boolean so the app can say WHICH topic is outstanding
     * instead of "not yet" - which is the whole reason for not delegating this
     * to a function that only ever returns false.
     *
     * @return array<int, array{id:int, type:string, title:string}>
     */
    public static function blockers(int $userId, int $lessonId, int $courseId): array
    {
        $types = self::requiredChildTypes();

        $blockers = [];

        if (in_array('topic', $types, true)) {
            $blockers = self::progressBlockers($userId, $lessonId, $courseId, ['topic']);
        }

        if (in_array('quiz', $types, true)) {
            // Quizzes are not answered by turgee_progress. A quiz is done when it
            // has been PASSED, which is a score against a threshold, so it gets
            // its own query rather than being bent into the progress join.
            $blockers = array_merge($blockers, self::quizBlockers($userId, $lessonId));
        }

        // Back into the order the student sees, after two queries that each
        // knew only their own slice of it.
        usort($blockers, static fn (array $a, array $b): int => $a['position'] <=> $b['position']);

        return array_map(
            static fn (array $b): array => [
                'id'    => $b['id'],
                'type'  => $b['type'],
                'title' => $b['title'],
            ],
            $blockers
        );
    }

    /**
     * Child steps whose completion is recorded in turgee_progress.
     *
     * @param string[] $types
     * @return array<int, array{id:int, type:string, title:string, position:int}>
     */
    private static function progressBlockers(
        int $userId,
        int $lessonId,
        int $courseId,
        array $types
    ): array {
        global $wpdb;

        $typeHolders = implode(',', array_fill(0, count($types), '%s'));

        // LEFT JOIN, not a NOT IN subquery: a child with no progress row at all
        // is exactly the common case (never started), and it must count as
        // outstanding rather than be silently absent from the comparison.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $typeHolders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ls.item_id, ls.item_type, ls.position
               FROM %i ls
               LEFT JOIN %i p
                 ON p.step_id = ls.item_id
                AND p.step_type = ls.item_type
                AND p.user_id = %d
                AND p.course_id = %d
                AND p.status = %s
              WHERE ls.lesson_id = %d
                AND ls.item_type IN ("
            . $typeHolders
            . ')
                AND p.id IS NULL
              ORDER BY ls.position ASC, ls.id ASC',
            Tables::lessonStructure(),
            Tables::progress(),
            ...array_merge([$userId, $courseId, 'completed', $lessonId], $types)
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return self::shape((array) $rows);
    }

    /**
     * Child quizzes with no passing attempt.
     *
     * The pass mark is the imported one, compared the way LearnDash compares
     * it. A quiz with no pass mark recorded passes on any submitted attempt -
     * an unknown threshold must not lock a student out of a lesson they have
     * already sat the quiz for.
     *
     * Attempts are matched on user and quiz, NOT on course: `attempts.course_id`
     * is nullable, and a pass is a pass regardless of which course the student
     * happened to be in when they earned it.
     *
     * @return array<int, array{id:int, type:string, title:string, position:int}>
     */
    private static function quizBlockers(int $userId, int $lessonId): array
    {
        global $wpdb;

        // The pass mark can no longer be read in the same query as the
        // candidate list: QuizSettings::effective() is the one place that
        // decides whether a quiz's OWN passing_percent applies or the site
        // default does (schema 1.15.0), and that decision needs the quiz's
        // id, not just its post id. A lesson's quiz children are few, so one
        // query per candidate is the same "small list, not a hot loop" cost
        // ProductExpansion already accepts for the same reason.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT ls.item_id, ls.item_type, ls.position, q.id AS quiz_id
               FROM %i ls
               JOIN %i q
                 ON q.quiz_post_id = ls.item_id
              WHERE ls.lesson_id = %d
                AND ls.item_type = %s
              ORDER BY ls.position ASC, ls.id ASC',
            Tables::lessonStructure(),
            Tables::quizzes(),
            $lessonId,
            'quiz'
        ));

        $blocking = array_values(array_filter(
            (array) $rows,
            static fn (object $row): bool => ! self::hasPassed($userId, (int) $row->quiz_id)
        ));

        return self::shape($blocking);
    }

    /**
     * Matches quizBlockers()'s original single-query pass condition exactly
     * (submitted, positive max_score, score/max_score*100 >= the pass mark)
     * - only the SOURCE of the pass mark changed, not the comparison itself.
     */
    /**
     * Whether a student has passed a quiz, by its post ID - what a syllabus
     * ticks a quiz as done by. Quizzes never write turgee_progress; a passing
     * attempt is their completion.
     */
    public static function hasPassedQuizPost(int $userId, int $quizPostId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $quizId = QuizReader::internalIdForPost($quizPostId);

        return $quizId !== null && self::hasPassed($userId, $quizId);
    }

    private static function hasPassed(int $userId, int $quizId): bool
    {
        global $wpdb;

        $mark = QuizSettings::effective($quizId, 'passing_percent');

        $passed = $wpdb->get_var($wpdb->prepare(
            'SELECT 1 FROM %i
              WHERE quiz_id = %d
                AND user_id = %d
                AND submitted_at IS NOT NULL
                AND max_score > 0
                AND (score / max_score) * 100 >= %f
              LIMIT 1',
            Tables::attempts(),
            $quizId,
            $userId,
            $mark === null ? 0.0 : (float) $mark
        ));

        return $passed !== null;
    }

    /**
     * @param array<int, object> $rows
     * @return array<int, array{id:int, type:string, title:string, position:int}>
     */
    private static function shape(array $rows): array
    {
        $shaped = [];

        foreach ($rows as $row) {
            $id = (int) $row->item_id;

            $shaped[] = [
                'id'       => $id,
                'type'     => (string) $row->item_type,
                'title'    => (string) get_the_title($id),
                'position' => (int) $row->position,
            ];
        }

        return $shaped;
    }
}
