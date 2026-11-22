<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * The second attempt rail: LearnDash's `_sfwd-quizzes` usermeta.
 *
 * WHY A SECOND RAIL AT ALL
 *
 * AttemptImporter reads `learndash_pro_quiz_statistic_ref`. The legacy
 * dashboard reads usermeta. Those are not the same population and not the same
 * fields, and the drill-down settled both differences by arithmetic rather than
 * by argument:
 *
 *   THE MISSING ATTEMPTS. 132 completed attempts in usermeta against 113 rows
 *   in statistic_ref. On one quiz alone a student has twelve attempts in
 *   usermeta and one in the statistics table. Those are not duplicates to be
 *   deduplicated - they are history that exists in exactly one place, and that
 *   place is deleted when LearnDash is.
 *
 *   THE TIMESTAMPS. `statistic_ref.create_time` is the COMPLETION time, not the
 *   start. Every ref row on the drill-down equals usermeta's `completed` to the
 *   second - 22:41:03, 22:44:40, 11:33:20, 08:54:29, 19:46:11, 01:23:38,
 *   04:12:31 - and never `started`. So AttemptImporter has been writing a
 *   completion instant into started_at for every imported attempt, with
 *   submitted_at set equal to it, which makes every one of them read as
 *   zero-duration and buckets streaks and the activity map on the wrong moment.
 *   One attempt on this site ran from 17 June to 22 June; it was recorded as
 *   having taken no time at all.
 *
 *   THE DURATION. turgee_attempts.time_spent_seconds cannot be summed from
 *   per-question times - see the note on the schema. usermeta's whole-attempt
 *   `timespent` is the credible figure and it lives only here.
 *
 * HOW ROWS ARE MATCHED - AND WHY IT IS EXACT, NOT POSITIONAL
 *
 * AttemptFidelity pairs attempts positionally because it had no key to join on.
 * This does, and it matters far more here, because this WRITES.
 *
 * `submitted_at` is the key. AttemptImporter sets it from create_time, which is
 * the completion instant, and usermeta records the same instant in `completed`.
 * That equality is what the drill-down demonstrated, so (user, quiz,
 * submitted_at) identifies an attempt exactly.
 *
 * It also survives this importer's own corrections: started_at is rewritten
 * here, submitted_at never is. Running this twice therefore matches the same
 * rows the second time, which a key built on started_at would not have.
 *
 * WHAT IT DELIBERATELY DOES NOT OVERWRITE
 *
 * Not score, and not max_score where one already exists. The statistics rail
 * derives the denominator by summing the questions' own points and gets a clean
 * 180.00 where LearnDash's own total_points records 179.64, and 26.00 where
 * LearnDash says 26.01. Ours is the better number. LearnDash's is used only to
 * fill a gap, never to replace an answer we already have.
 */
final class MetaAttemptImporter
{
    private const META_KEY = '_sfwd-quizzes';

    /**
     * @return array{corrected:int, inserted:int, skipped:int, students:int,
     *               done:bool, next_offset:int, errors:string[]}
     */
    public static function importAll(int $batchSize = 50, int $offset = 0): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, meta_value FROM %i
              WHERE meta_key = %s
              ORDER BY umeta_id ASC
              LIMIT %d OFFSET %d",
            $wpdb->usermeta,
            self::META_KEY,
            $batchSize,
            $offset
        ));

        $result = [
            'corrected'   => 0,
            'inserted'    => 0,
            'skipped'     => 0,
            'students'    => 0,
            'done'        => count($rows) < $batchSize,
            'next_offset' => $offset + count($rows),
            'errors'      => [],
        ];

        if ($rows === []) {
            return $result;
        }

        $quizByProId = self::quizIdsBy('ld_pro_quiz_id');
        $quizByPost  = self::quizIdsBy('quiz_post_id');

        foreach ($rows as $row) {
            $attempts = SerializedData::parse((string) $row->meta_value);

            if (! is_array($attempts)) {
                $result['errors'][] = sprintf('user %d: usermeta is not an array', (int) $row->user_id);
                continue;
            }

            $result['students']++;

            foreach ($attempts as $raw) {
                if (! self::isRealAttempt($raw)) {
                    continue;
                }

                $quizId = self::resolveQuiz($raw, $quizByProId, $quizByPost);

                if ($quizId === null) {
                    // The quiz never made it into turgee_quizzes, so the attempt
                    // has nowhere to live. Reported, not invented a home for.
                    $result['skipped']++;
                    continue;
                }

                try {
                    $written = self::apply((int) $row->user_id, $quizId, $raw);
                } catch (\Throwable $e) {
                    $result['skipped']++;
                    $result['errors'][] = sprintf(
                        'user %d, quiz %d: %s',
                        (int) $row->user_id,
                        $quizId,
                        $e->getMessage()
                    );
                    continue;
                }

                $result[$written]++;
            }
        }

        return $result;
    }

    public static function sourceCount(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE meta_key = %s",
            $wpdb->usermeta,
            ...(array) self::META_KEY
        ));
    }

    /**
     * @param array<string, mixed> $raw
     * @return 'corrected'|'inserted'
     */
    private static function apply(int $userId, int $quizId, array $raw): string
    {
        global $wpdb;

        $completed   = (int) $raw['completed'];
        $started     = (int) ($raw['started'] ?? 0);
        $submittedAt = gmdate('Y-m-d H:i:s', $completed);

        // A start later than the completion is not a start. Falling back to the
        // completion instant is what the row already effectively said, and it
        // keeps the attempt out of the wrong day.
        $startedAt = $started > 0 && $started <= $completed
            ? gmdate('Y-m-d H:i:s', $started)
            : $submittedAt;

        $existing = $wpdb->get_row($wpdb->prepare(
            'SELECT id, course_id, max_score FROM %i
              WHERE user_id = %d AND quiz_id = %d AND submitted_at = %s
              ORDER BY id ASC
              LIMIT 1',
            Tables::attempts(),
            $userId,
            $quizId,
            $submittedAt
        ));

        $timeSpent = max(0, (int) ($raw['timespent'] ?? 0));
        $courseId  = (int) ($raw['course'] ?? 0);

        if ($existing !== null) {
            $sets = ['started_at = %s', 'time_spent_seconds = %d'];
            $args = [$startedAt, $timeSpent];

            if ((int) $existing->course_id === 0 && $courseId > 0) {
                $sets[] = 'course_id = %d';
                $args[] = $courseId;
            }

            // Only ever fills a gap. The derived denominator is the cleaner
            // number where both exist.
            // THE DENOMINATOR MUST COME FROM THE SAME SCALE AS THE NUMERATOR.
            //
            // This used to fill max_score only when we had none, on the
            // reasoning that our derived figure was cleaner - 180.00 against
            // LearnDash's 179.64. That reasoning was wrong, and one attempt on
            // this site showed why:
            //
            //     ours       2.00 / 180.00 = 1.1%
            //     LearnDash  2    /  45    = 4.4%
            //
            // Both are "right" and they disagree, because they are not the same
            // scale. turgee_attempts.score is LearnDash's AWARDED points, and on
            // that paper LearnDash awarded 1 per question; our denominator was
            // summed from the bank, where those questions are worth 4. Two
            // correct answers out of forty-five is 4.4% on either scale -
            // 2/45 or 8/180 - and mixing the two halves gives 1.1%, which is
            // neither.
            //
            // So where LearnDash recorded a usable total, it wins: it is
            // guaranteed consistent with the numerator sitting next to it.
            // Ours is used only where LearnDash's is impossible, which on this
            // site is `of 0` and `of 4` on 45-question papers.
            if (self::totalPoints($raw) !== null) {
                $sets[] = 'max_score = %f';
                $args[] = self::totalPoints($raw);
            }

            $args[] = (int) $existing->id;

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- column names and placeholders come from fixed lists in this method
            Writer::query(
                $wpdb->prepare(
                    'UPDATE %i SET ' . implode(', ', $sets) . ' WHERE id = %d',
                    Tables::attempts(),
                    ...$args
                ),
                sprintf('attempt %d', (int) $existing->id)
            );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            return 'corrected';
        }

        $correct    = max(0, (int) ($raw['score'] ?? 0));
        $total      = max(0, (int) ($raw['count'] ?? 0));
        $unanswered = max(0, (int) ($raw['skipped'] ?? 0));
        $wrong      = max(0, $total - $correct - $unanswered);

        $maxScore = self::totalPoints($raw);
        $maxSql   = $maxScore !== null ? '%f' : 'NULL';

        $args = [
            $quizId,
            $userId,
            $startedAt,
            $submittedAt,
            'graded',
            (float) ($raw['points'] ?? 0),
        ];

        if ($maxScore !== null) {
            $args[] = $maxScore;
        }

        array_push($args, $correct, $wrong, $unanswered, $timeSpent);

        $courseSql = $courseId > 0 ? '%d' : 'NULL';

        if ($courseId > 0) {
            array_splice($args, 1, 0, [$courseId]);
        }

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $courseSql, $maxSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
        Writer::query(
            $wpdb->prepare(
                'INSERT INTO %i
                    (quiz_id, course_id, user_id, started_at, submitted_at, status,
                     score, max_score, correct_count, wrong_count, unanswered_count,
                     time_spent_seconds)
                 VALUES (%d, '
                . $courseSql
                . ', %d, %s, %s, %s, %f, '
                . $maxSql
                . ', %d, %d, %d, %d)',
                Tables::attempts(),
                ...$args
            ),
            sprintf('usermeta-only attempt on quiz %d', $quizId)
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return 'inserted';
    }

    /**
     * LearnDash's own denominator, when it recorded a BELIEVABLE one.
     *
     * This used to accept any positive total_points, on the reasoning that a
     * number LearnDash actually recorded beats one we derive. The live data
     * retired that reasoning. On one student's history total_points reads:
     *
     *     0   for a 45-question paper the student scored 28 on
     *     4   for a 45-question paper
     *    45   for a 45-question paper whose questions are worth 4 each
     *
     * The zero is not merely unusable - LearnDash's own dashboard divides by it
     * and shows that student 0% for the attempt they scored 28 on.
     *
     * So it is accepted only when it is at least one mark per question asked,
     * which is the floor below which no paper can honestly sit. A rejected
     * total leaves max_score NULL, and NULL is the honest answer: the fidelity
     * check counts it, whereas a wrong denominator would quietly produce a
     * wrong percentage for as long as the row exists.
     *
     * @param array<string, mixed> $raw
     */
    private static function totalPoints(array $raw): ?float
    {
        $total = isset($raw['total_points']) ? (float) $raw['total_points'] : 0.0;
        $asked = isset($raw['count']) ? (int) $raw['count'] : 0;

        if ($total <= 0.0) {
            return null;
        }

        return $asked > 0 && $total < $asked ? null : $total;
    }

    /**
     * The same completed-only rule the legacy dashboard applies, kept verbatim
     * so both rails count the same population. LearnDash writes a placeholder
     * when a quiz merely becomes accessible.
     *
     * @param mixed $raw
     */
    private static function isRealAttempt($raw): bool
    {
        return is_array($raw) && ! empty($raw['completed']) && (int) $raw['completed'] > 0;
    }

    /**
     * @param array<int, int> $byProId
     * @param array<int, int> $byPost
     * @param array<string, mixed> $raw
     */
    private static function resolveQuiz(array $raw, array $byProId, array $byPost): ?int
    {
        $proId = isset($raw['pro_quizid']) ? (int) $raw['pro_quizid'] : 0;

        if ($proId > 0 && isset($byProId[$proId])) {
            return $byProId[$proId];
        }

        $postId = isset($raw['quiz']) ? (int) $raw['quiz'] : 0;

        return $postId > 0 ? ($byPost[$postId] ?? null) : null;
    }

    /** @return array<int, int> */
    private static function quizIdsBy(string $column): array
    {
        global $wpdb;

        $map = [];

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare('SELECT %i AS k, id FROM %i WHERE %i IS NOT NULL', $column, Tables::quizzes(), $column),
            ARRAY_N
        );

        foreach ($rows as $pair) {
            $map[(int) $pair[0]] = (int) $pair[1];
        }

        return $map;
    }
}
