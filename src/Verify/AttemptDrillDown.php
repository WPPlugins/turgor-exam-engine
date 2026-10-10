<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Import\LearnDashTables;
use Turgor\LMS\Schema\Tables;

/**
 * One student's quiz history, from all three sources at once, unaggregated.
 *
 * WHY A SECOND TOOL RATHER THAN A BIGGER FIRST ONE
 *
 * AttemptFidelity says WHAT disagrees. On live data it found four percentages
 * differing by factors of almost exactly four and five, and seventy-five start
 * times where ours is always LATER than LearnDash's - never earlier. Neither is
 * random, so both have a cause, and there are at least two plausible causes for
 * each:
 *
 *   the timestamps   `statistic_ref.create_time` might be when the attempt was
 *                    SUBMITTED while usermeta's `started` is when it began - or
 *                    the row might simply be written a few seconds after the
 *                    start. One implies turgee_attempts.started_at is systematically
 *                    holding a completion time; the other implies it is fine.
 *
 *   the denominator  LearnDash keeps its own `points` and `total_points` in
 *                    usermeta. Ours is derived by summing turgee_questions.points.
 *                    A factor of five could be per-question scoring, or a quiz
 *                    that presents a subset of its bank, or negative marking
 *                    counted differently.
 *
 * Guessing between them and writing an importer on the guess is how this
 * programme has produced its wrong turns. Every number needed to settle both
 * questions by arithmetic already exists in the database; this prints them next
 * to each other and lets the answer be read off rather than inferred.
 *
 * WHAT IT SHOWS
 *
 *   legacy   every real attempt in `_sfwd-quizzes`, with the raw fields
 *            LearnDash itself recorded - started, completed, timespent, points,
 *            total_points, percentage, score, count, skipped.
 *   ours     every turgee_attempts row, with what its answers sum to.
 *   ref      LearnDash's own statistic_ref rows, with create_time raw.
 *
 * Nothing is matched up. Matching is the thing in doubt.
 *
 * READ-ONLY. It writes nothing.
 */
final class AttemptDrillDown
{
    /**
     * A per-question time larger than this is not a duration.
     *
     * The live check summed per-question seconds to 3,539,023,034 - about 112
     * years across roughly six thousand answers, which is two rows carrying a
     * Unix timestamp rather than an elapsed count. Flagged rather than
     * silently clamped, because which rows they are decides whether the fix
     * belongs in the importer or in the reader.
     */
    public const IMPLAUSIBLE_SECONDS = 86400;

    /**
     * @return array{
     *   available:bool, user_id:int,
     *   legacy:array<int, array<string, mixed>>,
     *   ours:array<int, array<string, mixed>>,
     *   ref:array<int, array<string, mixed>>,
     *   implausible:array{rows:int, largest:int, total:int},
     *   notes:string[]
     * }
     */
    public static function run(int $userId, int $limit = 40): array
    {
        return [
            'available'   => self::sourcesPresent(),
            'user_id'     => $userId,
            'legacy'      => self::legacyAttempts($userId, $limit),
            'ours'        => self::ourAttempts($userId, $limit),
            'ref'         => self::refRows($userId, $limit),
            'implausible' => self::implausibleTimes(),
            'notes'       => self::notes(),
        ];
    }

    /**
     * LearnDash's own record, exactly as it stored it.
     *
     * `points` and `total_points` are the numerator and denominator LearnDash
     * used for the percentage it displayed. If they are present and sane, they
     * are a better source for turgee_attempts.score / max_score than anything
     * derived - derivation can only ever try to reproduce them.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function legacyAttempts(int $userId, int $limit): array
    {
        $raw = get_user_meta($userId, '_sfwd-quizzes', true);

        if (! is_array($raw)) {
            return [];
        }

        $rows = [];

        foreach ($raw as $attempt) {
            if (! AttemptFidelity::isRealAttempt($attempt)) {
                continue;
            }

            $started   = (int) ($attempt['started'] ?? 0);
            $completed = (int) ($attempt['completed'] ?? 0);

            $rows[] = [
                'quiz_post'    => (int) ($attempt['quiz'] ?? 0),
                'pro_quiz'     => (int) ($attempt['pro_quizid'] ?? 0),
                'course'       => (int) ($attempt['course'] ?? 0),
                'started'      => $started,
                'started_utc'  => $started > 0 ? gmdate('Y-m-d H:i:s', $started) : '-',
                'completed'    => $completed,
                'completed_utc' => $completed > 0 ? gmdate('Y-m-d H:i:s', $completed) : '-',
                'elapsed'      => $started > 0 && $completed > $started ? $completed - $started : 0,
                'timespent'    => (int) ($attempt['timespent'] ?? 0),
                'points'       => $attempt['points'] ?? null,
                'total_points' => $attempt['total_points'] ?? null,
                'percentage'   => $attempt['percentage'] ?? null,
                'score'        => $attempt['score'] ?? null,
                'count'        => $attempt['count'] ?? null,
                'skipped'      => $attempt['skipped'] ?? null,
                'ref_id'       => (int) ($attempt['statistic_ref_id'] ?? 0),
                'attempt_id'   => $attempt['attempt_id'] ?? null,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $a['started'] <=> $b['started']);

        return array_slice($rows, 0, $limit);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function ourAttempts(int $userId, int $limit): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT a.id, a.quiz_id, a.course_id, a.started_at, a.submitted_at, a.status,
                    a.score, a.max_score, a.correct_count, a.wrong_count, a.unanswered_count,
                    q.ld_pro_quiz_id, q.quiz_post_id,
                    (SELECT COUNT(*) FROM %i x WHERE x.attempt_id = a.id) AS answers,
                    (SELECT COALESCE(SUM(x.time_spent_seconds), 0) FROM %i x WHERE x.attempt_id = a.id) AS answer_seconds,
                    (SELECT COALESCE(MAX(x.time_spent_seconds), 0) FROM %i x WHERE x.attempt_id = a.id) AS longest_answer
               FROM %i a
               LEFT JOIN %i q ON q.id = a.quiz_id
              WHERE a.user_id = %d
              ORDER BY a.started_at ASC, a.id ASC
              LIMIT %d',
            Tables::attemptAnswers(),
            Tables::attemptAnswers(),
            Tables::attemptAnswers(),
            Tables::attempts(),
            Tables::quizzes(),
            $userId,
            $limit
        ));

        return array_map(static function (object $row): array {
            return [
                'id'           => (int) $row->id,
                'quiz_id'      => (int) $row->quiz_id,
                'pro_quiz'     => (int) $row->ld_pro_quiz_id,
                'quiz_post'    => (int) $row->quiz_post_id,
                'course'       => (int) $row->course_id,
                'started_at'   => (string) $row->started_at,
                'submitted_at' => (string) $row->submitted_at,
                'score'        => $row->score,
                'max_score'    => $row->max_score,
                'correct'      => (int) $row->correct_count,
                'wrong'        => (int) $row->wrong_count,
                'unanswered'   => (int) $row->unanswered_count,
                'answers'      => (int) $row->answers,
                'answer_seconds' => (int) $row->answer_seconds,
                'longest_answer' => (int) $row->longest_answer,
            ];
        }, $rows);
    }

    /**
     * `create_time` raw, because the whole timestamp question is what that
     * column means. The importer reads it as a start time; every sample on live
     * data has it LATER than usermeta's `started`, which it cannot be if that
     * reading is right.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function refRows(int $userId, int $limit): array
    {
        global $wpdb;

        if (! self::sourcesPresent()) {
            return [];
        }

        $table = LearnDashTables::statisticRef();

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT statistic_ref_id, quiz_id, course_post_id, quiz_post_id, create_time, is_old
               FROM %i
              WHERE user_id = %d
              ORDER BY create_time ASC
              LIMIT %d",
            $table,
            $userId,
            $limit
        ));

        return array_map(static fn (object $row): array => [
            'ref_id'      => (int) $row->statistic_ref_id,
            'pro_quiz'    => (int) $row->quiz_id,
            'quiz_post'   => (int) $row->quiz_post_id,
            'course'      => (int) $row->course_post_id,
            'create_time' => (int) $row->create_time,
            'create_utc'  => gmdate('Y-m-d H:i:s', (int) $row->create_time),
            'is_old'      => (int) $row->is_old,
        ], $rows);
    }

    /**
     * Site-wide, not per student: the answer rows whose recorded time cannot be
     * a duration. Two of these are enough to make the site's whole time total
     * meaningless, and they will not be in any one student's history.
     *
     * @return array{rows:int, largest:int, total:int}
     */
    private static function implausibleTimes(): array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT COUNT(*) AS rows_over, COALESCE(MAX(time_spent_seconds), 0) AS largest,
                    COALESCE(SUM(time_spent_seconds), 0) AS total
               FROM %i
              WHERE time_spent_seconds > %d',
            Tables::attemptAnswers(),
            self::IMPLAUSIBLE_SECONDS
        ));

        return [
            'rows'    => $row === null ? 0 : (int) $row->rows_over,
            'largest' => $row === null ? 0 : (int) $row->largest,
            'total'   => $row === null ? 0 : (int) $row->total,
        ];
    }

    /** @return string[] */
    private static function notes(): array
    {
        return [
            'Read the two questions off the columns, do not infer them:',
            '',
            '  TIMESTAMPS. Compare ref.create_time against legacy started and completed.',
            '  If create_time tracks completed, then turgee_attempts.started_at is holding a',
            '  COMPLETION time for every imported attempt, and streaks and the activity',
            '  map are bucketed on the wrong instant. If it tracks started with a few',
            '  seconds of lag, there is nothing to fix.',
            '',
            '  DENOMINATOR. Compare legacy points/total_points against our score/max_score.',
            '  total_points is the denominator LearnDash actually displayed. If it is',
            '  present and sane, importing it beats deriving it - derivation can only',
            '  try to reproduce a number that is already recorded.',
        ];
    }

    private static function sourcesPresent(): bool
    {
        global $wpdb;

        $table = LearnDashTables::statisticRef();

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== null;
    }
}
