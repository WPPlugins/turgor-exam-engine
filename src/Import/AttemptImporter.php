<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Imports LearnDash quiz attempt history into turgee_attempts and
 * turgee_attempt_answers.
 *
 * Runs last, after QuestionImporter and QuizImporter: an answer needs its
 * question in the bank and its placement in a quiz before it has anywhere to
 * point.
 *
 * WHY THIS IS THE SMALL ONE
 *
 * 113 attempts and 5,715 answer rows, against a bank of 27,035 questions. If
 * this import went wrong the cost would be analytics history, not content -
 * which is exactly why it was left until the irreplaceable things were across.
 *
 * SUPERSEDED ATTEMPTS ARE KEPT
 *
 * LearnDash flags an earlier attempt `is_old` when a student retakes a quiz.
 * They are imported anyway. A migration that keeps only the newest attempt
 * quietly rewrites a student's history, and the flag is preserved in the data
 * either way through the ordering of started_at - nothing needs to be thrown
 * away to know which came last.
 */
final class AttemptImporter
{
    /**
     * @return array{attempts:int, answers:int, skipped:int, done:bool, errors:string[]}
     */
    public static function importAll(int $batchSize = 200, int $offset = 0): array
    {
        global $wpdb;

        if (! self::usable()) {
            return [
                'attempts' => 0,
                'answers'  => 0,
                'skipped'  => 0,
                'done'     => true,
                'errors'   => ['LearnDash attempt tables are absent or in the pre-3.x layout - nothing to import.'],
            ];
        }

        $refs = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i ORDER BY statistic_ref_id ASC LIMIT %d OFFSET %d',
            self::refTable(),
            $batchSize,
            $offset
        ));

        $attempts = 0;
        $answers  = 0;
        $skipped  = 0;
        $errors   = [];

        foreach ($refs as $ref) {
            $refId = (int) $ref->statistic_ref_id;

            try {
                $written = self::importOne($ref);
            } catch (\Throwable $e) {
                $skipped++;
                $errors[] = sprintf('attempt %d: %s', $refId, $e->getMessage());
                continue;
            }

            if ($written === null) {
                $skipped++;
                continue;
            }

            $attempts++;
            $answers += $written;
        }

        return [
            'attempts' => $attempts,
            'answers'  => $answers,
            'skipped'  => $skipped,
            'done'     => count($refs) < $batchSize,
            'errors'   => $errors,
        ];
    }

    public static function sourceCount(): int
    {
        global $wpdb;

        if (! self::usable()) {
            return 0;
        }

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', self::refTable()));
    }

    /**
     * @return int|null Answers written, or null when the attempt has no quiz
     *                  in the new tables to belong to.
     */
    private static function importOne(object $ref): ?int
    {
        global $wpdb;

        $refId = (int) $ref->statistic_ref_id;

        $quizId = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE ld_pro_quiz_id = %d',
            Tables::quizzes(),
            (int) $ref->quiz_id
        ));

        // An attempt at a quiz that no longer exists has nowhere to live.
        // Reported as skipped rather than invented a home for.
        if ($quizId === 0) {
            return null;
        }

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE statistic_ref_id = %d',
            self::statisticTable(),
            $refId
        ));

        $placement = self::placementFor($quizId);

        // create_time is the COMPLETION instant, not the start.
        //
        // It was read as a start time for the whole of this migration. The
        // drill-down disproved that on live data: every statistic_ref row
        // equals usermeta's `completed` to the second and never its `started`.
        // One attempt on this site ran from 17 to 22 June and was recorded as
        // instantaneous.
        //
        // The true start lives only in usermeta, so it is not available on this
        // rail. started_at is seeded equal to the completion and MetaAttemptImporter
        // corrects it afterwards - which is why nothing below ever writes
        // started_at on an UPDATE. Overwriting it here would undo that
        // correction every time the import was re-run.
        $submittedAt = gmdate('Y-m-d H:i:s', (int) $ref->create_time);
        $courseId    = (int) ($ref->course_post_id ?? 0);

        $score    = 0.0;
        $correct  = 0;
        $wrong    = 0;
        $prepared = [];

        foreach ($rows as $row) {
            $ldQuestionId = (int) $row->question_id;
            $target       = $placement[$ldQuestionId] ?? null;

            // The question is not in this quiz any more, so there is no
            // section to file the answer under and turgee_attempt_answers.section_id
            // is NOT NULL. Counted toward the attempt's score all the same -
            // the student did answer it.
            $isCorrect = ((int) $row->correct_count) > 0;
            $points    = (float) $row->points;

            $score += $points;

            if ($isCorrect) {
                $correct++;
            } elseif (((int) $row->incorrect_count) > 0) {
                $wrong++;
            }

            if ($target === null) {
                continue;
            }

            $prepared[] = [
                'question_id' => $target['question_id'],
                'section_id'  => $target['section_id'],
                'is_correct'  => $isCorrect,
                'points'      => $points,
                'seconds'     => (int) $row->question_time,
                'selected'    => self::readSelected($row->answer_data ?? null),
                'answered'    => $isCorrect || ((int) $row->incorrect_count) > 0,
            ];
        }

        $wpdb->query('START TRANSACTION');

        try {
            $attemptId = self::writeAttempt(
                $refId,
                $quizId,
                $courseId > 0 ? $courseId : null,
                (int) $ref->user_id,
                $submittedAt,
                $score,
                self::maxScoreFor($rows),
                $correct,
                $wrong,
                max(0, count($rows) - $correct - $wrong)
            );

            $deleted = $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE attempt_id = %d',
                Tables::attemptAnswers(),
                $attemptId
            ));

            if ($deleted === false) {
                throw new \RuntimeException('could not clear existing answers: ' . $wpdb->last_error);
            }

            $written = 0;

            foreach ($prepared as $answer) {
                $selectedSql = $answer['selected'] !== null ? '%s' : 'NULL';
                $args        = [
                    $attemptId,
                    $quizId,
                    $answer['section_id'],
                    $answer['question_id'],
                    $answer['answered'] ? 'answered' : 'not_answered',
                    $answer['is_correct'] ? 1 : 0,
                    $answer['points'],
                    $answer['seconds'],
                    $submittedAt,
                ];

                if ($answer['selected'] !== null) {
                    array_splice($args, 4, 0, [$answer['selected']]);
                }

                // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $selectedSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
                Writer::query(
                    $wpdb->prepare(
                        'INSERT INTO %i
                            (attempt_id, quiz_id, section_id, question_id, selected,
                             status, is_correct, points_awarded, time_spent_seconds, updated_at)
                         VALUES (%d, %d, %d, %d, '
                        . $selectedSql
                        . ', %s, %d, %f, %d, %s)',
                        Tables::attemptAnswers(),
                        ...$args
                    ),
                    sprintf('answer to question %d in attempt %d', $answer['question_id'], $refId)
                );
                // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

                $written++;
            }

            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        return $written;
    }

    private static function writeAttempt(
        int $refId,
        int $quizId,
        ?int $courseId,
        int $userId,
        string $submittedAt,
        float $score,
        ?float $maxScore,
        int $correct,
        int $wrong,
        int $unanswered
    ): int {
        global $wpdb;

        // ld_statistic_ref_id is not a column on turgee_attempts - the design has
        // no origin field there, because native attempts will vastly outnumber
        // imported ones. Identity is therefore (user, quiz, submitted_at),
        // which is unique in practice: LearnDash records one completion
        // timestamp per attempt and a student cannot finish the same quiz twice
        // in the same second.
        //
        // It used to key on started_at, and that had to move. MetaAttemptImporter
        // corrects started_at to the real start from usermeta; keying on a
        // column another importer rewrites means the second run of this one
        // matches nothing and inserts a duplicate of every attempt on the site.
        // submitted_at is the completion instant from create_time, and nothing
        // ever rewrites it.
        $existing = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i
              WHERE user_id = %d AND quiz_id = %d AND submitted_at = %s',
            Tables::attempts(),
            $userId,
            $quizId,
            $submittedAt
        ));

        $courseSql = $courseId !== null ? '%d' : 'NULL';
        $maxSql    = $maxScore !== null ? '%f' : 'NULL';

        // Updated in place rather than deleted and reinserted.
        //
        // The first version deleted the old row and inserted a fresh one,
        // which orphaned every turgee_attempt_answers row belonging to it: the
        // caller clears answers by attempt_id, and after a reinsert that id
        // was new, so the old answers survived unreferenced and a re-import
        // doubled them. Keeping the id also means anything that ever points
        // at an attempt keeps pointing at the same one.
        if ($existing > 0) {
            $args = [];

            if ($courseId !== null) {
                $args[] = $courseId;
            }

            $args[] = $score;

            if ($maxScore !== null) {
                $args[] = $maxScore;
            }

            array_push($args, $correct, $wrong, $unanswered, $existing);

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $courseSql, $maxSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
            Writer::query(
                $wpdb->prepare(
                    'UPDATE %i
                        SET course_id = '
                    . $courseSql
                    . ',
                            status = \'graded\',
                            score = %f,
                            max_score = '
                    . $maxSql
                    . ',
                            correct_count = %d,
                            wrong_count = %d,
                            unanswered_count = %d
                      WHERE id = %d',
                    Tables::attempts(),
                    ...$args
                ),
                sprintf('attempt %d', $refId)
            );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            return $existing;
        }

        $args = [$quizId];

        if ($courseId !== null) {
            $args[] = $courseId;
        }

        // started_at is seeded to the completion instant because this rail does
        // not know the real one. MetaAttemptImporter replaces it from usermeta.
        array_push($args, $userId, $submittedAt, $submittedAt, 'graded', $score);

        if ($maxScore !== null) {
            $args[] = $maxScore;
        }

        array_push($args, $correct, $wrong, $unanswered);

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $courseSql, $maxSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
        Writer::query(
            $wpdb->prepare(
                'INSERT INTO %i
                    (quiz_id, course_id, user_id, started_at, submitted_at, status,
                     score, max_score, correct_count, wrong_count, unanswered_count)
                 VALUES (%d, '
                . $courseSql
                . ', %d, %s, %s, %s, %f, '
                . $maxSql
                . ', %d, %d, %d)',
                Tables::attempts(),
                ...$args
            ),
            sprintf('attempt %d', $refId)
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return (int) $wpdb->insert_id;
    }

    /**
     * What this attempt was scored OUT OF.
     *
     * WHY THIS IS DERIVED RATHER THAN COPIED
     *
     * LearnDash keeps the denominator in usermeta (`total_points`), not in the
     * statistics tables this importer reads - so there is nothing to copy. It
     * was therefore left NULL, and that turned out to matter far more than it
     * looked: percentage is score/max_score, and percentage is what every
     * figure on the dashboard is built from. A NULL denominator is not a
     * missing nicety, it is the whole analytics history.
     *
     * The sum of the questions' own points is the same number LearnDash would
     * have arrived at, and it comes from turgee_questions, so it survives
     * LearnDash being switched off.
     *
     * NULL WHEN ANY QUESTION IS MISSING FROM THE BANK
     *
     * A question that never made it into turgee_questions would silently drop out
     * of the sum, shrinking the denominator and inflating the percentage - the
     * dangerous direction, and invisible. "I do not know what this was out of"
     * is the honest answer, and AttemptFidelity counts how often it is given.
     * On this site the bank verified 27,035 of 27,035, so it should be never.
     *
     * @param object[] $rows Statistic rows for one attempt.
     */
    private static function maxScoreFor(array $rows): ?float
    {
        global $wpdb;

        $ldQuestionIds = array_values(array_unique(array_map(
            static fn (object $row): int => (int) $row->question_id,
            $rows
        )));

        if ($ldQuestionIds === []) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, count($ldQuestionIds), '%d'));

        // The question's own points, falling back to its ANSWERS.
        //
        // Summing turgee_questions.points alone was wrong on this bank: 3,431 of
        // 27,035 questions carry 0 there, and 3,193 of them hold their marks on
        // the answers instead, because WpProQuiz's answer_points_activated flag
        // moves the marks there and leaves the question column empty. That put
        // 15 attempts out of less than they should have been and left 5 with no
        // denominator at all - invisibly, since an attempt marked out of too
        // little looks entirely self-consistent.
        //
        // The precedence is QuestionPoints', not a MAX() of the two: a 4-mark
        // question whose best answer is worth 1 is a 4-mark question with
        // partial credit.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $points = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT CASE WHEN q.points > 0 THEN q.points ELSE COALESCE(MAX(a.points), 0) END
               FROM %i q
               LEFT JOIN %i a ON a.question_id = q.id
              WHERE q.ld_question_id IN ('
            . $placeholders
            . ')
              GROUP BY q.id',
            Tables::questions(),
            Tables::questionAnswers(),
            ...$ldQuestionIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        if (count($points) !== count($ldQuestionIds)) {
            return null;
        }

        return array_sum(array_map('floatval', $points));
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

    /**
     * WpProQuiz stores what the student picked as a serialized blob.
     *
     * Re-encoded as JSON where it can be read, so the new tables carry
     * something queryable rather than a PHP-specific format that would tie the
     * data to the language that wrote it. Left as the raw string when it
     * cannot be parsed: an opaque record beats a discarded one.
     */
    private static function readSelected(mixed $answerData): ?string
    {
        if (! is_string($answerData) || trim($answerData) === '') {
            return null;
        }

        $parsed = SerializedData::parse($answerData);

        if ($parsed === false) {
            return $answerData;
        }

        $json = wp_json_encode($parsed);

        return is_string($json) ? $json : $answerData;
    }

    private static function refTable(): string
    {
        global $wpdb;

        return LearnDashTables::statisticRef();
    }

    private static function statisticTable(): string
    {
        global $wpdb;

        return LearnDashTables::statistic();
    }

    /**
     * Both tables present, and the statistic table in the 3.x layout.
     *
     * WpProQuiz shipped an older statistic table keyed on
     * (quiz_id, question_id, user_id) with no statistic_ref_id at all. Reading
     * that one as though it were the current layout would produce attempts
     * built from nothing, so the column is checked rather than assumed.
     */
    private static function usable(): bool
    {
        global $wpdb;

        foreach ([self::refTable(), self::statisticTable()] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === null) {
                return false;
            }
        }

        return $wpdb->get_row(
            $wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', self::statisticTable(), $wpdb->esc_like('statistic_ref_id'))
        ) !== null;
    }
}
