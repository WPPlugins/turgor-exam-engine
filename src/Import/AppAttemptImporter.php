<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Imports quiz attempts that exist ONLY in `_sfwd-quizzes` usermeta.
 *
 * WHY THERE IS A SECOND ATTEMPT IMPORTER
 *
 * AttemptImporter reads `learndash_pro_quiz_statistic_ref`, and reported
 * "113 of 113 - Finished". That denominator was wrong.
 *
 * tg-quiz-api.php grades quizzes taken in the Android app in PHP itself and
 * writes the result straight into the `_sfwd-quizzes` usermeta array with
 * `statistic_ref_id => 0`. LearnDash's quiz engine is never involved, so
 * nothing reaches its statistics tables. Every attempt a student made in the
 * app is therefore invisible to a reader of statistic_ref, and the import
 * measured itself against a source that does not contain them.
 *
 * The `review` array is the half that cannot be recovered any other way. A
 * website attempt can be reconstructed from the statistics table - the live
 * lb_build_review_from_statistics() does exactly that - because LearnDash
 * saved which option was picked per question. An app attempt has no row there
 * at all: its per-question detail exists in this usermeta blob and nowhere
 * else. Losing it means losing every "review your answers" screen a student
 * can currently open.
 *
 * WHAT IT REFUSES TO TOUCH
 *
 * Attempts carrying a real `statistic_ref_id` belong to AttemptImporter and are
 * skipped here. Importing them twice under two different identities would
 * double every student's history, and the two importers derive their rows from
 * different sources - so a duplicate would not even be a consistent one.
 *
 * Placeholder entries are skipped too. LearnDash writes a row to this array
 * when a quiz merely becomes ACCESSIBLE - no `completed` key, score 0 - which
 * is not an attempt. That is the same test tg-quiz-api.php's own
 * LB_Dashboard_Data::is_real_attempt() applies, deliberately, so the two agree
 * on what counts.
 */
final class AppAttemptImporter
{
    private const META_KEY = '_sfwd-quizzes';

    /**
     * @return array{attempts:int, answers:int, skipped:int, native:int, done:bool, errors:string[]}
     */
    public static function importAll(int $batchSize = 50, int $offset = 0): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT user_id, meta_value FROM %i
              WHERE meta_key = %s
              ORDER BY umeta_id ASC
              LIMIT %d OFFSET %d',
            $wpdb->usermeta,
            self::META_KEY,
            $batchSize,
            $offset
        ));

        $attempts = 0;
        $answers  = 0;
        $skipped  = 0;
        $native   = 0;
        $errors   = [];

        foreach ($rows as $row) {
            $userId   = (int) $row->user_id;
            $unpacked = SerializedData::parse((string) $row->meta_value);

            if (! is_array($unpacked)) {
                continue;
            }

            foreach ($unpacked as $raw) {
                if (! self::isRealAttempt($raw)) {
                    continue;
                }

                if ((int) ($raw['statistic_ref_id'] ?? 0) > 0) {
                    $native++;
                    continue;
                }

                try {
                    $written = self::importOne($userId, $raw);
                } catch (\Throwable $e) {
                    $skipped++;
                    $errors[] = sprintf(
                        'user %d, quiz %d: %s',
                        $userId,
                        (int) ($raw['quiz'] ?? 0),
                        $e->getMessage()
                    );
                    continue;
                }

                if ($written === null) {
                    $skipped++;
                    continue;
                }

                $attempts++;
                $answers += $written;
            }
        }

        return [
            'attempts' => $attempts,
            'answers'  => $answers,
            'skipped'  => $skipped,
            'native'   => $native,
            'done'     => count($rows) < $batchSize,
            'errors'   => $errors,
        ];
    }

    /**
     * How many app-submitted attempts this site holds.
     *
     * The number the import must be measured against - stated separately so a
     * count can never again be read as completeness on its own.
     */
    public static function sourceCount(): int
    {
        global $wpdb;

        $rows = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT meta_value FROM %i WHERE meta_key = %s',
            $wpdb->usermeta,
            ...(array) self::META_KEY
        ));

        $total = 0;

        foreach ($rows as $raw) {
            $unpacked = SerializedData::parse((string) $raw);

            if (! is_array($unpacked)) {
                continue;
            }

            foreach ($unpacked as $attempt) {
                if (self::isRealAttempt($attempt) && (int) ($attempt['statistic_ref_id'] ?? 0) === 0) {
                    $total++;
                }
            }
        }

        return $total;
    }

    /**
     * @param mixed $raw
     */
    private static function isRealAttempt($raw): bool
    {
        return is_array($raw) && (int) ($raw['completed'] ?? 0) > 0;
    }

    /**
     * @param array<string, mixed> $raw
     * @return int|null Answers written, or null when the quiz is not in turgee_quizzes.
     */
    private static function importOne(int $userId, array $raw): ?int
    {
        global $wpdb;

        $quizPostId = (int) ($raw['quiz'] ?? 0);
        $proQuizId  = (int) ($raw['pro_quizid'] ?? 0);

        $quizId = self::resolveQuiz($quizPostId, $proQuizId);

        // An attempt at a quiz that is not in the new tables has nowhere to
        // live. Reported as skipped rather than given an invented home.
        if ($quizId === null) {
            return null;
        }

        $courseId = (int) ($raw['course'] ?? 0);

        // 'started' is the app's own clock; both it and 'completed' are unix
        // timestamps written by time() on the server, so gmdate is right.
        $startedAt   = gmdate('Y-m-d H:i:s', (int) ($raw['started'] ?? $raw['completed']));
        $submittedAt = gmdate('Y-m-d H:i:s', (int) $raw['completed']);

        $total     = (int) ($raw['count'] ?? 0);
        $correct   = (int) ($raw['score'] ?? 0);
        $skippedNo = (int) ($raw['skipped'] ?? 0);

        // 'skipped' was added to tg-quiz-api.php later than the rest, so older
        // attempts do not carry it. max(0, ...) keeps wrong_count from going
        // negative on those rather than storing a nonsense figure - and the
        // three counts are allowed not to sum to `total` on an old attempt,
        // because inventing the difference would be worse than showing it.
        $wrong = max(0, $total - $correct - $skippedNo);

        $review = is_array($raw['review'] ?? null) ? $raw['review'] : [];

        $wpdb->query('START TRANSACTION');

        try {
            $attemptId = self::writeAttempt(
                $userId,
                $quizId,
                $courseId > 0 ? $courseId : null,
                $startedAt,
                $submittedAt,
                (float) ($raw['points'] ?? 0),
                (float) ($raw['total_points'] ?? 0),
                $correct,
                $wrong,
                $skippedNo
            );

            $deleted = $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE attempt_id = %d',
                Tables::attemptAnswers(),
                $attemptId
            ));

            if ($deleted === false) {
                throw new \RuntimeException('could not clear existing answers: ' . $wpdb->last_error);
            }

            $written = self::writeAnswers($attemptId, $quizId, $review, $submittedAt);

            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        return $written;
    }

    /**
     * The turgee_quizzes row for this attempt, by post ID then by pro-quiz ID.
     *
     * Two lookups because the usermeta carries both and neither is reliable
     * alone: `quiz` is the sfwd-quiz post, which is what QuizImporter records
     * as quiz_post_id, but a quiz whose post was deleted after the attempt
     * still has its pro-quiz row and its questions.
     */
    private static function resolveQuiz(int $quizPostId, int $proQuizId): ?int
    {
        global $wpdb;

        if ($quizPostId > 0) {
            $id = $wpdb->get_var($wpdb->prepare(
                'SELECT id FROM %i WHERE quiz_post_id = %d',
                Tables::quizzes(),
                $quizPostId
            ));

            if ($id !== null) {
                return (int) $id;
            }
        }

        if ($proQuizId > 0) {
            $id = $wpdb->get_var($wpdb->prepare(
                'SELECT id FROM %i WHERE ld_pro_quiz_id = %d',
                Tables::quizzes(),
                $proQuizId
            ));

            if ($id !== null) {
                return (int) $id;
            }
        }

        return null;
    }

    private static function writeAttempt(
        int $userId,
        int $quizId,
        ?int $courseId,
        string $startedAt,
        string $submittedAt,
        float $score,
        float $maxScore,
        int $correct,
        int $wrong,
        int $unanswered
    ): int {
        global $wpdb;

        // Identity is (user, quiz, started_at), matching AttemptImporter so the
        // two rails cannot write competing rows for the same attempt. An app
        // attempt also carries a UUID, but turgee_attempts has no column for it -
        // adding one would mean a column that is null for every native attempt
        // and for every attempt the new player will ever record.
        $existing = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i
              WHERE user_id = %d AND quiz_id = %d AND started_at = %s',
            Tables::attempts(),
            $userId,
            $quizId,
            $startedAt
        ));

        $courseSql = $courseId !== null ? '%d' : 'NULL';

        // Updated in place, never deleted and reinserted: the caller clears
        // answers by attempt_id, and a reinsert would give the row a new id
        // and orphan every answer belonging to the old one. That exact bug
        // doubled the answers on the first attempt import.
        if ($existing > 0) {
            $args = [];

            if ($courseId !== null) {
                $args[] = $courseId;
            }

            array_push($args, $submittedAt, $score, $maxScore, $correct, $wrong, $unanswered, $existing);

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $courseSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
            Writer::query(
                $wpdb->prepare(
                    'UPDATE %i
                        SET course_id = '
                    . $courseSql
                    . ',
                            submitted_at = %s,
                            status = \'graded\',
                            score = %f,
                            max_score = %f,
                            correct_count = %d,
                            wrong_count = %d,
                            unanswered_count = %d
                      WHERE id = %d',
                    Tables::attempts(),
                    ...$args
                ),
                sprintf('app attempt (user %d, quiz %d)', $userId, $quizId)
            );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            return $existing;
        }

        $args = [$quizId];

        if ($courseId !== null) {
            $args[] = $courseId;
        }

        array_push(
            $args,
            $userId,
            $startedAt,
            $submittedAt,
            'graded',
            $score,
            $maxScore,
            $correct,
            $wrong,
            $unanswered
        );

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $courseSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
        Writer::query(
            $wpdb->prepare(
                'INSERT INTO %i
                    (quiz_id, course_id, user_id, started_at, submitted_at, status,
                     score, max_score, correct_count, wrong_count, unanswered_count)
                 VALUES (%d, '
                . $courseSql
                . ', %d, %s, %s, %s, %f, %f, %d, %d, %d)',
                Tables::attempts(),
                ...$args
            ),
            sprintf('app attempt (user %d, quiz %d)', $userId, $quizId)
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return (int) $wpdb->insert_id;
    }

    /**
     * The saved per-question review, which exists nowhere else.
     *
     * @param array<int, mixed> $review
     */
    private static function writeAnswers(
        int $attemptId,
        int $quizId,
        array $review,
        string $updatedAt
    ): int {
        global $wpdb;

        if ($review === []) {
            return 0;
        }

        $placement = self::placementFor($quizId);
        $written   = 0;

        foreach ($review as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $ldQuestionId = (int) ($entry['question_id'] ?? 0);
            $target       = $placement[$ldQuestionId] ?? null;

            // The question is no longer placed in this quiz, so there is no
            // section to file the answer under and section_id is NOT NULL.
            // The attempt's own totals already counted it, exactly as with the
            // native rail - the student did answer it.
            if ($target === null) {
                continue;
            }

            $skipped   = ! empty($entry['was_skipped']);
            $isCorrect = ! empty($entry['is_correct']);

            $selected = $entry['submitted_indices'] ?? null;
            $selected = is_array($selected) && $selected !== []
                ? wp_json_encode(array_values(array_map('intval', $selected)))
                : null;

            $selectedSql = $selected !== null ? '%s' : 'NULL';

            $args = [
                $attemptId,
                $quizId,
                $target['section_id'],
                $target['question_id'],
            ];

            if ($selected !== null) {
                $args[] = $selected;
            }

            array_push($args, $skipped ? 'not_answered' : 'answered', $isCorrect ? 1 : 0, $updatedAt);

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $selectedSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
            Writer::query(
                $wpdb->prepare(
                    'INSERT INTO %i
                        (attempt_id, quiz_id, section_id, question_id, selected,
                         status, is_correct, updated_at)
                     VALUES (%d, %d, %d, %d, '
                    . $selectedSql
                    . ', %s, %d, %s)',
                    Tables::attemptAnswers(),
                    ...$args
                ),
                sprintf('app answer to question %d in attempt %d', $ldQuestionId, $attemptId)
            );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            $written++;
        }

        return $written;
    }

    /**
     * Where each of this quiz's questions sits, keyed by LearnDash question id.
     *
     * @return array<int, array{question_id:int, section_id:int}>
     */
    private static function placementFor(int $quizId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT q.ld_question_id, p.question_id, p.section_id
               FROM %i p
               JOIN %i q ON q.id = p.question_id
              WHERE p.quiz_id = %d',
            Tables::quizQuestions(),
            Tables::questions(),
            $quizId
        ));

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->ld_question_id] = [
                'question_id' => (int) $row->question_id,
                'section_id'  => (int) $row->section_id,
            ];
        }

        return $map;
    }
}
