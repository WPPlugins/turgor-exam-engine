<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Import\LearnDashTables;
use Turgor\LMS\Import\QuestionImporter;
use Turgor\LMS\Schema\Tables;

/**
 * What is each question actually worth?
 *
 * WHY THIS TURNED OUT TO MATTER FAR MORE THAN THE FOUR ATTEMPTS THAT FOUND IT
 *
 * AttemptFidelity finished with four percentage differences and five attempts
 * with no denominator. With the raw fractions printed, the numerators agreed
 * every single time - score 2 against points 2, 28 against 28, -3 against -3.
 * Only the denominators moved:
 *
 *     The Living World   ours 180.00   LearnDash 45     45 questions asked
 *     #8764              ours  20.00   LearnDash  4     45 questions asked
 *     #8352              ours   0.00   LearnDash  0     questions asked
 *
 * A 45-question paper cannot be out of 4, and it cannot be out of 0 - and
 * LearnDash's own dashboard has been dividing by that 0 and showing a student
 * 0% for an attempt where they scored 28 points. So LearnDash's total_points is
 * not a source to defer to here.
 *
 * But ours is not obviously right either. 180.00 is exactly 45 x 4 and looks
 * correct; 20.00 across 45 questions does not, and 0.00 certainly does not.
 * turgee_attempts.max_score is summed from turgee_questions.points, so a max of zero
 * means every question in that quiz carries zero points in the bank.
 *
 * THE PART THAT IS NOT ABOUT HISTORY
 *
 * Those points are not only used to reconstruct old percentages. They are what
 * the new quiz engine will SCORE WITH. A question worth 0 in the bank is worth
 * 0 to every future student who answers it, and no amount of care in the
 * dashboard would show that - the attempt would simply be marked out of less
 * than it should be, consistently, and look internally consistent doing it.
 *
 * That makes this a question-bank defect discovered through an analytics check,
 * which is a much bigger thing than four wrong percentages on one student.
 *
 * THE HYPOTHESIS THIS TESTS, WITHOUT ASSUMING IT
 *
 * WpProQuiz has a per-question flag, `answer_points_activated`. When it is set,
 * the marks live on the individual ANSWERS rather than on the question, and the
 * question's own `points` column is free to be zero. QuestionImporter already
 * reads both - question points into turgee_questions.points, answer points into
 * turgee_question_answers.points - so if that is what is happening, the marks are
 * already imported and only the SUMMING is wrong.
 *
 * That would be the good outcome, and it is stated as a hypothesis because two
 * confident readings in a row have already been wrong here. This counts both
 * populations separately so the data decides:
 *
 *   recoverable   question worth 0, but its answers carry marks. The value is
 *                 present and turgee_attempts.max_score is summing the wrong column.
 *   genuinely 0   worth 0, and no answer carries a mark either. Nothing to
 *                 recover; either the question really is unscored, or the mark
 *                 never left LearnDash.
 *
 * READ-ONLY. It writes nothing.
 */
final class QuestionPointsAudit
{
    /**
     * @return array{
     *   questions:int, zero:int, recoverable:int, genuinely_zero:int,
     *   recoverable_marks:float, quizzes_affected:int,
     *   attempts_with_no_max:int, attempts_understated:int,
     *   source_available:bool, source_answer_points_flagged:int,
     *   samples:array<int, array<string, mixed>>
     * }
     */
    public static function run(int $sampleLimit = 15): array
    {
        global $wpdb;

        $questions = Tables::questions();
        $answers   = Tables::questionAnswers();

        $result = [
            'questions'          => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $questions)),
            'zero'               => 0,
            'recoverable'        => 0,
            'genuinely_zero'     => 0,
            'recoverable_marks'  => 0.0,
            'quizzes_affected'   => 0,
            'attempts_with_no_max' => 0,
            'attempts_understated' => 0,
            'negative_answers'   => 0,
            'source_available'   => false,
            'source_answer_points_flagged' => 0,
            'source_flagged_but_empty' => 0,
            'source_flagged_but_empty_ids' => [],
            'source_looked_for'  => '',
            'source_tables_found' => [],
            'samples'            => [],
        ];

        $result['zero'] = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE points <= 0', $questions)
        );

        // Split by whether the marks survive on the answers. One number for
        // "worth nothing" would merge a recoverable import bug with genuinely
        // unscored questions, and those need opposite responses.
        $split = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT
                 SUM(CASE WHEN a.best > 0 THEN 1 ELSE 0 END) AS recoverable,
                 SUM(CASE WHEN a.best > 0 THEN a.best ELSE 0 END) AS marks,
                 SUM(CASE WHEN a.best IS NULL OR a.best <= 0 THEN 1 ELSE 0 END) AS genuinely_zero
               FROM %i q
               LEFT JOIN (
                   SELECT question_id, MAX(points) AS best
                     FROM %i
                    GROUP BY question_id
               ) a ON a.question_id = q.id
              WHERE q.points <= 0',
                $questions,
                $answers
            )
        );

        if ($split !== null) {
            $result['recoverable']       = (int) $split->recoverable;
            $result['genuinely_zero']    = (int) $split->genuinely_zero;
            $result['recoverable_marks'] = (float) $split->marks;
        }

        // Answers carrying a DEDUCTION rather than a mark.
        //
        // Found by the tool contradicting itself: question 1152 came back with
        // "LD says -1.00" under a heading that read "LearnDash says 0.00 too,
        // on every one of them". Both cannot be true, and the reason they
        // appeared together is that the check asked `best > 0` and filed
        // everything else as "no marks".
        //
        // A negative is not an absence. It is LearnDash storing a per-answer
        // penalty, which is the mechanism this site's own negative marking
        // request is about - so it gets counted rather than swallowed.
        $result['negative_answers'] = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*)
               FROM %i q
               JOIN (
                   SELECT question_id, MAX(points) AS best
                     FROM %i
                    GROUP BY question_id
               ) a ON a.question_id = q.id
              WHERE q.points <= 0 AND a.best < 0',
            $questions,
            $answers
        ));

        $result['quizzes_affected'] = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(DISTINCT p.quiz_id)
               FROM %i p
               JOIN %i q ON q.id = p.question_id
              WHERE q.points <= 0',
            Tables::quizQuestions(),
            $questions
        ));

        // What it has already cost the recorded history.
        $result['attempts_with_no_max'] = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE max_score IS NULL OR max_score <= 0', Tables::attempts())
        );

        // EFFECTIVE points, not q.points.
        //
        // This asked only whether the question column was zero, which was the
        // right question before the importer learned to fall back to the
        // answers. It is the wrong one now: a question worth 0 whose answers
        // carry 4 marks IS counted correctly, and flagging it would report 19
        // understated attempts on a site where the import had already fixed
        // them. Checking one column for a value that lives in two is the same
        // mistake this whole audit exists to have caught once.
        $result['attempts_understated'] = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(DISTINCT a.id)
               FROM %i a
               JOIN %i x ON x.attempt_id = a.id
               JOIN %i q ON q.id = x.question_id
               LEFT JOIN (
                   SELECT question_id, MAX(points) AS best
                     FROM %i
                    GROUP BY question_id
               ) b ON b.question_id = q.id
              WHERE a.max_score > 0
                AND q.points <= 0
                AND (b.best IS NULL OR b.best <= 0)',
            Tables::attempts(),
            Tables::attemptAnswers(),
            $questions,
            $answers
        ));

        // array_merge, NOT `+=`.
        //
        // The union operator keeps the LEFT value wherever a key already
        // exists, and every key here is pre-initialised above. So
        // `$result += self::source()` silently discarded the answer and left
        // `source_available => false` standing, which is how this tool came to
        // report that LearnDash's question table was gone on a site where it is
        // plainly present - twice, in writing, before anyone questioned it.
        //
        // The keys that were NOT pre-initialised did come through, which is
        // what made it look like the array was being merged at all.
        $result = array_merge($result, self::source());
        $result['samples'] = self::samples($sampleLimit);

        return $result;
    }

    /**
     * LearnDash's own view, while it is still here to be asked.
     *
     * `answer_points_activated` is the flag that would explain a zero-points
     * question honestly. If the zero rows do NOT carry it, the hypothesis is
     * wrong and the marks were lost somewhere else.
     *
     * @return array{source_available:bool, source_answer_points_flagged:int}
     */
    private static function source(): array
    {
        global $wpdb;

        $table = LearnDashTables::question();

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === null) {
            // Says WHAT it looked for and WHAT is actually there.
            //
            // This reported "LearnDash's question table is gone" on a site
            // where LearnDash is demonstrably active - every other check finds
            // its functions present, and QuestionImporter read 27,035 rows out
            // of this very table. One of those two readings is wrong and a bare
            // boolean cannot say which, so the answer stops being a boolean.
            return [
                'source_available'             => false,
                'source_answer_points_flagged' => 0,
                'source_flagged_but_empty'     => 0,
                'source_flagged_but_empty_ids' => [],
                'source_looked_for'            => $table,
                'source_tables_found'          => array_map(
                    'strval',
                    (array) $wpdb->get_col("SHOW TABLES LIKE '%pro_quiz%'")
                ),
            ];
        }

        $flagged = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*)
               FROM %i s
               JOIN %i q ON q.ld_question_id = s.id
              WHERE q.points <= 0 AND s.answer_points_activated = 1",
                $table,
                ...(array) Tables::questions()
            )
        );

        // The three-way reconciliation, done here rather than left to whoever
        // reads the report.
        //
        // LearnDash flags 3,196 of the zero-points questions as scoring on the
        // answers, and 3,193 of them do. The other three say "the marks are on
        // the answers" and have no answer carrying a mark, which is not a
        // property of the data - it is an import defect, and it is invisible
        // unless the two numbers are subtracted. Handing over 3,196 and 3,193
        // and letting someone spot the difference is how a three-question bug
        // survives a report that mentions it.
        // Named, not just counted.
        //
        // Three questions out of 27,035 is small enough to repair by hand and
        // far too small to find by hand. A report that says "3" and stops has
        // moved the problem rather than solved it, so it says which three, with
        // the title and the answer count needed to look them up in LearnDash.
        $broken = (array) $wpdb->get_results(
            $wpdb->prepare(
                "SELECT q.ld_question_id, LEFT(q.title, 50) AS title, q.type,
                    COUNT(a.id) AS answers, s.answer_data
               FROM %i s
               JOIN %i q ON q.ld_question_id = s.id
               LEFT JOIN %i a ON a.question_id = q.id
               LEFT JOIN (
                   SELECT question_id, MAX(points) AS best
                     FROM %i
                    GROUP BY question_id
               ) b ON b.question_id = q.id
              WHERE q.points <= 0
                AND s.answer_points_activated = 1
                AND (b.best IS NULL OR b.best <= 0)
              GROUP BY q.id
              ORDER BY q.ld_question_id ASC
              LIMIT 50",
                $table,
                Tables::questions(),
                Tables::questionAnswers(),
                Tables::questionAnswers()
            )
        );

        return [
            'source_available'             => true,
            'source_answer_points_flagged' => $flagged,
            'source_flagged_but_empty'     => count($broken),
            'source_flagged_but_empty_ids' => array_map(static function (object $row): array {
                // What LearnDash's OWN blob says these answers are worth.
                //
                // Without this the report asserts an import defect it cannot
                // know about. The reader defaults a missing `_points` to 1.0,
                // so a stored 0.00 can only come from a blob that said 0 - in
                // which case the question is unscored in LearnDash too and
                // belongs with the ones that need no decision.
                $points = QuestionImporter::answerPointsIn((string) ($row->answer_data ?? ''));

                return [
                    'ld_question_id' => (int) $row->ld_question_id,
                    'title'          => (string) $row->title,
                    'type'           => (string) $row->type,
                    'answers'        => (int) $row->answers,
                    'source_best'    => $points === [] ? null : max($points),
                ];
            }, $broken),
            'source_looked_for'            => $table,
            'source_tables_found'          => [],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function samples(int $limit): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT q.id, q.ld_question_id, q.type, q.points, q.negative_points,
                    LEFT(q.title, 60) AS title,
                    COALESCE(MAX(a.points), 0) AS best_answer,
                    COUNT(a.id) AS answer_count
               FROM %i q
               LEFT JOIN %i a ON a.question_id = q.id
              WHERE q.points <= 0
              GROUP BY q.id
              ORDER BY best_answer DESC, q.id ASC
              LIMIT %d',
            Tables::questions(),
            Tables::questionAnswers(),
            $limit
        ));

        return array_map(static fn (object $row): array => [
            'ld_question_id' => (int) $row->ld_question_id,
            'type'           => (string) $row->type,
            'title'          => (string) $row->title,
            'points'         => (float) $row->points,
            'best_answer'    => (float) $row->best_answer,
            'answers'        => (int) $row->answer_count,
        ], $rows);
    }
}
