<?php
declare(strict_types=1);

namespace Turgor\LMS\Score;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Which question types this engine can mark by itself.
 *
 * WHY THIS IS A CLASS AND NOT A LITERAL IN THREE PLACES
 *
 * The list `['single', 'multiple']` was already written twice, in two files
 * that had no idea they agreed:
 *
 *   - QuestionImporter::requiresOptions(), deciding which imported questions
 *     are broken without options.
 *   - Verify\LearnDashInventory, counting the same thing for the audit.
 *
 * And it was about to be written a third time, in the quiz player. Three
 * copies of a rule is three chances to update two of them.
 *
 * THE RULE ITSELF
 *
 * QuizAttempt::isCorrect() marks an answer by comparing the POSITIONS the
 * student picked against the positions flagged correct. That works for a
 * question made of options and is meaningless for one that is not: a free-text
 * answer has no positions, so the comparison finds no correct positions and
 * returns false.
 *
 * WHICH IS A REAL DEFECT, AND ONE THIS FILE EXISTS TO CONTAIN
 *
 * submit() grades every question ON THE PAPER, not every question answered -
 * deliberately, so a student cannot score 100% by answering one question and
 * closing the app. Put a free-text question on that paper and the same rule
 * marks it wrong, every time, for everybody.
 *
 * That has been true since submit() was written and has never mattered,
 * because nothing on the site could reach it. Render\QuizPlayer is what makes
 * it reachable, so the player refuses a quiz containing a type named here as
 * unsupported rather than quietly awarding a zero the student cannot appeal.
 *
 * ALL EIGHT OF WPPROQUIZ'S TYPES ARE NOW MARKED. sort_answer (put items in
 * order), matrix_sort_answer (match each item to its partner) and
 * assessment_answer (a scale whose chosen point is the score) are marked
 * automatically; essay is marked by a teacher on the Results screen, and
 * until then the attempt says it is waiting for marking (MANUALLY_MARKED).
 * The type column on an imported question can still hold something that is
 * not a type at all - isRealType() - and that is still refused.
 */
final class QuestionTypes
{
    /**
     * WpProQuiz answer_type values this engine can mark by itself.
     *
     * `single` and `multiple` differ only in how many boxes a student may
     * tick - both are answered by choosing from options, which is exactly what
     * isCorrect() compares.
     *
     * `cloze_answer` is marked a different way and by a different class:
     * ClozeTemplate compares typed text against the words written into the
     * template, using LearnDash's own normalisation rules so a student who
     * would have been marked right there is marked right here. It is in this
     * list because "can this engine mark it" is the question the list answers,
     * not "is it positional".
     *
     * requiresOptions() in QuestionImporter reads this list to decide which
     * questions are broken without answer rows, and that stays correct: a
     * cloze question with no answer row has no template, which is exactly as
     * unanswerable as a choice question with no choices.
     */
    public const AUTO_GRADED = [
        'single',
        'multiple',
        'cloze_answer',
        'free_answer',
        'sort_answer',
        'matrix_sort_answer',
        'assessment_answer',
        'essay',
    ];

    /**
     * Types a person marks. They are on AUTO_GRADED's list because AUTO_GRADED
     * answers "can a quiz carrying this open and be scored" - and it can: the
     * rest of the paper is marked on submit, and this question waits on the
     * Results screen (QuizAttempt::markManually()).
     */
    public const MANUALLY_MARKED = ['essay'];

    /**
     * Types answered by choosing from options, the ones a per-option penalty
     * can apply to.
     */
    public const CHOICE = ['single', 'multiple'];

    /**
     * Types that need no answer rows to be answerable: a student writes the
     * essay, and there is nothing to choose from.
     */
    public const NEEDS_NO_OPTIONS = ['essay'];

    public static function isManuallyMarked(string $type): bool
    {
        return in_array($type, self::MANUALLY_MARKED, true);
    }

    /**
     * Every value WpProQuiz's `answer_type` column is ever supposed to hold.
     *
     * Read out of LearnDash's own source rather than remembered - the switch
     * in WpProQuiz_Controller_Question, the model defaults, and the front-end
     * JavaScript between them name exactly these eight and nothing else.
     *
     * WHY A SET OF VALID VALUES IS WORTH HAVING SEPARATELY
     *
     * "Not auto-graded" and "not a question type at all" look identical in a
     * report and are completely different problems. `cloze_answer` is a real
     * WpProQuiz type this engine has not been taught to mark - a feature gap,
     * and a decision about whether to build it.
     *
     * `iv. tongue` is not a type. It is an answer option that has ended up in
     * the type column, and no amount of building would make it markable
     * because there is nothing there to mark. Counting the two together would
     * turn a data-repair job into a feature request and quietly bury it.
     */
    public const WPPROQUIZ_TYPES = [
        'single',
        'multiple',
        'free_answer',
        'sort_answer',
        'matrix_sort_answer',
        'cloze_answer',
        'assessment_answer',
        'essay',
    ];

    public static function isAutoGraded(string $type): bool
    {
        return in_array($type, self::AUTO_GRADED, true);
    }

    /**
     * Is this even a question type?
     *
     * An empty string is NOT a type. It is the absence of one, and it belongs
     * with the corrupt values rather than being quietly tolerated - a question
     * with no declared type cannot be rendered by anything, ours or
     * LearnDash's.
     */
    public static function isRealType(string $type): bool
    {
        return in_array($type, self::WPPROQUIZ_TYPES, true);
    }

    /**
     * Questions on this quiz that NOBODY can answer.
     *
     * A markable type with nothing to answer: a choice question whose options
     * were never imported, or a cloze question whose template has no gaps in
     * it. Not a type we have not built - a question with no content.
     *
     * WHY THESE ARE DROPPED FROM THE PAPER RATHER THAN LEFT ON IT
     *
     * The live site has 15 cloze questions and 12 of them have no template.
     * Teaching the engine to mark cloze made those quizzes sittable, and in
     * doing so put twelve questions in front of students with no options, no
     * gaps, nothing to type into - each one marked wrong on submit, because
     * submit() grades every question on the paper and an unanswerable one can
     * never be right.
     *
     * That is precisely the thing the UNSUPPORTED gate was built to prevent:
     * "handing a student a zero on a question nobody marked, wrong in a way
     * they cannot see and cannot appeal". It came back through a different
     * door as soon as a new type was enabled.
     *
     * AND WHY THIS IS NOT THE SAME AS BLOCKING THE QUIZ
     *
     * A free_answer question is real content a student should read, and we
     * cannot mark it - so the whole paper is refused rather than quietly
     * dropping something they were meant to answer.
     *
     * A question with no options at all is not content. There is nothing to
     * drop and nothing to read; leaving it on the paper adds a guaranteed zero
     * and a confusing blank. So it comes off, the paper is shorter, and the
     * maximum score is the sum of what was actually asked. The Tools page
     * reports the count, so a defect that removes a question is never silent.
     *
     * @return int[] Question IDs.
     */
    public static function unanswerableOn(int $quizId): array
    {
        global $wpdb;

        $placeholders = implode(', ', array_fill(0, count(self::AUTO_GRADED), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT q.id, q.type, COUNT(a.id) AS answers
               FROM %i qq
               JOIN %i q ON q.id = qq.question_id
               LEFT JOIN %i a ON a.question_id = q.id
              WHERE qq.quiz_id = %d
                AND q.type IN ('
            . $placeholders
            . ')
              GROUP BY q.id, q.type',
            Tables::quizQuestions(),
            Tables::questions(),
            Tables::questionAnswers(),
            $quizId,
            ...self::AUTO_GRADED
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return self::unanswerableFrom($rows);
    }

    /**
     * The same exclusion for an arbitrary set of questions rather than one
     * quiz's placed ones - what a question pool needs, since a pool's
     * candidates are not on any quiz yet. Same rules, same code: unanswerableOn()
     * and this both end in unanswerableFrom().
     *
     * @param int[] $questionIds
     * @return int[] The ones nobody can answer.
     */
    public static function unanswerableAmong(array $questionIds): array
    {
        global $wpdb;

        $questionIds = array_values(array_unique(array_map('intval', $questionIds)));

        if ($questionIds === []) {
            return [];
        }

        $ids   = implode(', ', array_fill(0, count($questionIds), '%d'));
        $types = implode(', ', array_fill(0, count(self::AUTO_GRADED), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $ids and $types only hold %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT q.id, q.type, COUNT(a.id) AS answers
               FROM %i q
               LEFT JOIN %i a ON a.question_id = q.id
              WHERE q.id IN (' . $ids . ')
                AND q.type IN (' . $types . ')
              GROUP BY q.id, q.type',
            Tables::questions(),
            Tables::questionAnswers(),
            ...$questionIds,
            ...self::AUTO_GRADED
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return self::unanswerableFrom($rows);
    }

    /**
     * @param object[] $rows id, type and answer-row count, for the auto-marked types.
     * @return int[]
     */
    private static function unanswerableFrom(array $rows): array
    {
        $unanswerable = [];

        // Every cloze template and free-answer accepted set this quiz could
        // need, in ONE query each rather than one per question in the loop
        // below - the same batching ClozeTemplate::forQuestions()'s own
        // docblock explains.
        $clozeIds = array_map(
            static fn ($row): int => (int) $row->id,
            array_filter($rows, static fn ($row): bool => (string) $row->type === 'cloze_answer')
        );
        $templates = ClozeTemplate::forQuestions($clozeIds);

        $freeAnswerIds = array_map(
            static fn ($row): int => (int) $row->id,
            array_filter($rows, static fn ($row): bool => (string) $row->type === 'free_answer')
        );
        $freeAnswers = FreeAnswer::forQuestions($freeAnswerIds);

        // A matching question needs a partner for every item, and an
        // assessment needs a score on every point of its scale. Read once for
        // the whole paper.
        $incomplete = self::incompleteStructured(array_map(
            static fn ($row): int => (int) $row->id,
            array_filter($rows, static fn ($row): bool => in_array((string) $row->type, ['matrix_sort_answer', 'assessment_answer'], true))
        ));

        foreach ($rows as $row) {
            if (in_array((string) $row->type, self::NEEDS_NO_OPTIONS, true)) {
                continue;
            }

            if ((int) $row->answers === 0) {
                $unanswerable[] = (int) $row->id;
                continue;
            }

            // Nothing to put in order with a single item, and nothing to
            // match or rate with an item missing its other half.
            if ((string) $row->type === 'sort_answer' && (int) $row->answers < 2) {
                $unanswerable[] = (int) $row->id;
                continue;
            }

            if (in_array((int) $row->id, $incomplete, true)) {
                $unanswerable[] = (int) $row->id;
                continue;
            }

            // A cloze question CAN have an answer row and still have nothing to
            // answer - a template whose braces were stripped is a plain
            // sentence with no gaps in it, and that cannot be checked in SQL.
            if ((string) $row->type === 'cloze_answer') {
                $template = $templates[(int) $row->id] ?? null;

                if ($template === null || $template->gapCount() === 0) {
                    $unanswerable[] = (int) $row->id;
                }
            }

            // Same class of defect: a free-answer question CAN have answer
            // rows and still have nothing accepted, when none of them is
            // marked correct. QuestionWriter::problems() refuses to CREATE
            // one like that, but legacy or hand-edited data can still reach
            // here, and marking it correct for nobody, forever, is exactly
            // the silent zero this exclusion exists to prevent.
            if ((string) $row->type === 'free_answer') {
                $freeAnswer = $freeAnswers[(int) $row->id] ?? null;

                if ($freeAnswer === null || $freeAnswer->acceptedAnswers() === []) {
                    $unanswerable[] = (int) $row->id;
                }
            }
        }

        return $unanswerable;
    }

    /**
     * Matching questions with an item that has no partner, and assessments
     * with a point that has no score - both imported that way from LearnDash
     * before the importer kept those fields.
     *
     * @param int[] $questionIds
     * @return int[]
     */
    private static function incompleteStructured(array $questionIds): array
    {
        global $wpdb;

        $questionIds = array_values($questionIds);

        if ($questionIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($questionIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d placeholders, one per value passed to prepare()
        $ids = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT a.question_id FROM %i a
               JOIN %i q ON q.id = a.question_id
              WHERE a.question_id IN ({$placeholders})
                AND ((q.type = 'matrix_sort_answer' AND (a.match_text IS NULL OR a.match_text = ''))
                  OR (q.type = 'assessment_answer' AND a.points IS NULL))",
            Tables::questionAnswers(),
            Tables::questions(),
            ...$questionIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return array_map('intval', $ids);
    }

    /**
     * The distinct types on this quiz that this engine cannot mark.
     *
     * Returned as a list rather than a count so a report can name them. "3
     * questions of an unsupported type" sends somebody looking; "3 free_answer
     * questions" tells them what to do about it.
     *
     * @return string[]
     */
    public static function unsupportedOn(int $quizId): array
    {
        global $wpdb;

        $placeholders = implode(', ', array_fill(0, count(self::AUTO_GRADED), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $types = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT q.type
               FROM %i qq
               JOIN %i q ON q.id = qq.question_id
              WHERE qq.quiz_id = %d
                AND q.type NOT IN ('
            . $placeholders
            . ')
              ORDER BY q.type ASC',
            Tables::quizQuestions(),
            Tables::questions(),
            $quizId,
            ...self::AUTO_GRADED
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return array_map('strval', $types);
    }
}
