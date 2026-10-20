<?php
declare(strict_types=1);

namespace Turgor\LMS\Score;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * What is a question worth, and what does getting it wrong cost?
 *
 * ONE PLACE, BECAUSE THE ALTERNATIVE ALREADY WENT WRONG
 *
 * turgee_attempts.max_score summed turgee_questions.points directly, and the audit
 * found what that misses: 3,431 of 27,035 questions carry 0 there, and 3,193 of
 * them have their marks on the ANSWERS instead - 12,772 marks, which is exactly
 * 3,193 x 4. WpProQuiz's per-question `answer_points_activated` flag moves the
 * marks onto the individual answers and leaves the question's own column at
 * zero, and the importer read both columns correctly. Nothing was lost; the
 * SUMMING was wrong.
 *
 * The consequence was not confined to a report. 46 quizzes contain at least one
 * of these, 15 attempts were already scored out of less than they should have
 * been, and 5 ended up with no denominator at all - and none of that was
 * visible, because an attempt marked out of too little looks entirely
 * self-consistent.
 *
 * So the question is answered here, once, and both the historical repair and
 * the live grader ask this rather than reaching for a column.
 *
 * NEGATIVE MARKING
 *
 * LearnDash never calculated it. `turgee_questions.negative_points` and
 * `turgee_quizzes.negative_marking` have existed since the schema was written and
 * both are empty on every row, because there was nothing in LearnDash to import
 * into them.
 *
 * The rule implemented here is the one Indian competitive papers actually use:
 *
 *   right      + the question's award
 *   wrong      - the penalty
 *   unanswered   nothing, ever
 *
 * That last line is not a detail. Penalising a blank turns the paper into a
 * test of nerve rather than of knowledge, and no board that uses negative
 * marking does it.
 *
 * The penalty is expressed as a RATE on the quiz - 0.25 of the award - rather
 * than as an absolute figure, so a +4/-1 paper is one number on one row instead
 * of a value copied onto tens of thousands of questions. A question may still
 * override it with its own negative_points where a single item is scored
 * differently.
 */
final class QuestionPoints
{
    /**
     * Every question in a quiz, with what it awards and what it costs.
     *
     * @return array<int, array{award:float, penalty:float, source:string}>
     */
    public static function forQuiz(int $quizId): array
    {
        global $wpdb;

        $quiz = $wpdb->get_row($wpdb->prepare(
            'SELECT negative_marking, negative_rate FROM %i WHERE id = %d',
            Tables::quizzes(),
            $quizId
        ));

        $questionIds = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT question_id FROM %i WHERE quiz_id = %d',
            Tables::quizQuestions(),
            $quizId
        )));

        return self::forQuestions(
            $questionIds,
            $quiz !== null && (int) $quiz->negative_marking === 1,
            $quiz === null ? 0.0 : (float) $quiz->negative_rate
        );
    }

    /**
     * What an attempt's OWN questions award and cost, under this quiz's
     * negative-marking settings. For an attempt with a stored paper, where the
     * questions are not the quiz's fixed list.
     *
     * @param int[] $questionIds
     * @return array<int, array{award:float, penalty:float, source:string}>
     */
    public static function forQuizQuestions(int $quizId, array $questionIds): array
    {
        global $wpdb;

        $quiz = $wpdb->get_row($wpdb->prepare(
            'SELECT negative_marking, negative_rate FROM %i WHERE id = %d',
            Tables::quizzes(),
            $quizId
        ));

        return self::forQuestions(
            $questionIds,
            $quiz !== null && (int) $quiz->negative_marking === 1,
            $quiz === null ? 0.0 : (float) $quiz->negative_rate
        );
    }

    /**
     * @param int[] $questionIds
     * @return array<int, array{award:float, penalty:float, source:string}>
     */
    public static function forQuestions(
        array $questionIds,
        bool $negativeMarking = false,
        float $negativeRate = 0.0
    ): array {
        global $wpdb;

        $questionIds = array_values(array_unique(array_map('intval', $questionIds)));

        if ($questionIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($questionIds), '%d'));

        // The answers are joined in the same query rather than fetched per
        // question: a 50-question paper would otherwise cost 51 round trips
        // every time an attempt is graded.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT q.id, q.points, q.negative_points,
                    COALESCE(MAX(a.points), 0) AS best_answer
               FROM %i q
               LEFT JOIN %i a ON a.question_id = q.id
              WHERE q.id IN ('
            . $placeholders
            . ')
              GROUP BY q.id',
            Tables::questions(),
            Tables::questionAnswers(),
            ...$questionIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $resolved = [];

        foreach ($rows as $row) {
            $declared = (float) $row->points;
            $best     = (float) $row->best_answer;

            // The question's own points win when it has any. The answers are
            // the fallback, not an override - a question worth 4 whose best
            // answer is worth 1 is a 4-mark question with partial credit, and
            // taking the maximum of the two would silently rescore it.
            if ($declared > 0.0) {
                $award  = $declared;
                $source = 'question';
            } elseif ($best > 0.0) {
                $award  = $best;
                $source = 'answers';
            } else {
                $award  = 0.0;
                $source = 'none';
            }

            $resolved[(int) $row->id] = [
                'award'   => $award,
                'penalty' => self::penalty(
                    $award,
                    $row->negative_points === null ? null : (float) $row->negative_points,
                    $negativeMarking,
                    $negativeRate
                ),
                'source'  => $source,
            ];
        }

        return $resolved;
    }

    /**
     * penaltyForChoice() for every question on a paper, in ONE query -
     * QuizAttempt::submit() used to call penaltyForChoice() once per
     * question in a loop, which on a 50-question paper is 50 round trips
     * at the exact moment load is highest: many students finishing the
     * same exam around the same time.
     *
     * @param array<int, int[]> $selections question ID => the positions
     *                                       that student chose
     * @return array<int, float|null> question ID => cost, same null-
     *                                 means-does-not-apply rule as
     *                                 penaltyForChoice() itself
     */
    public static function penaltiesForChoices(array $selections): array
    {
        global $wpdb;

        $questionIds = array_keys($selections);

        if ($questionIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($questionIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT question_id, position, points FROM %i
              WHERE question_id IN ('
            . $placeholders
            . ') AND points IS NOT NULL AND points < 0',
            Tables::questionAnswers(),
            ...$questionIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $priced = [];

        foreach ($rows as $row) {
            $priced[(int) $row->question_id][] = $row;
        }

        $result = [];

        foreach ($selections as $questionId => $positions) {
            if (! isset($priced[$questionId])) {
                $result[$questionId] = null;

                continue;
            }

            $chosen = array_map('intval', $positions);
            $cost   = 0.0;

            foreach ($priced[$questionId] as $row) {
                if (in_array((int) $row->position, $chosen, true)) {
                    $cost += abs((float) $row->points);
                }
            }

            $result[$questionId] = round($cost, 2);
        }

        return $result;
    }

    /**
     * What the answers this student actually chose cost them.
     *
     * THE SCHEME THIS SITE USES, WHICH THIS CLASS SAID DID NOT EXIST
     *
     * The docblock above says LearnDash never calculated negative marking and
     * that turgee_quizzes.negative_marking is empty on every row. Both sentences
     * are true; the conclusion drawn from them was wrong. The marking is
     * there, encoded a way nobody looked for.
     *
     * WpProQuiz's `answer_points_activated` puts the mark on each ANSWER
     * rather than on the question - the same flag behind the 3,193 questions
     * already found here. Those marks can be NEGATIVE, and on this site they
     * are: a 4-mark question whose wrong option carries -1. That is +4/-1,
     * written per answer instead of per quiz, and the import copied it
     * faithfully into turgee_question_answers.points where it has sat unread.
     *
     * The award calculation above takes MAX(a.points), which steps over every
     * negative value. Correct for working out what a question is worth, and
     * the exact reason the penalty side was never noticed.
     *
     * NOT GATED ON turgee_quizzes.negative_marking. That column is empty precisely
     * because there was nothing in LearnDash to import into it, so requiring
     * it would mean this never fires on the site that has the scheme. A
     * negative on a chosen answer IS the scheme.
     *
     * Returns NULL when the question carries no negative answer points at all,
     * leaving the quiz-level rate in charge everywhere else - so a site
     * without per-answer marking sees no change.
     *
     * @param int[] $positions Answer positions the student chose.
     * @return float|null Positive magnitude, or null when this does not apply.
     */
    public static function penaltyForChoice(int $questionId, array $positions): ?float
    {
        return self::penaltiesForChoices([$questionId => $positions])[$questionId] ?? null;
    }

    /**
     * worstPenalty() for every question on a paper, in ONE query - see
     * penaltiesForChoices()'s own docblock for why a per-question round
     * trip in a loop is the wrong shape for this.
     *
     * @param int[] $questionIds
     * @return array<int, float> question ID => worst penalty (0.0 when
     *                            the question has no per-answer pricing)
     */
    public static function worstPenalties(array $questionIds): array
    {
        global $wpdb;

        $questionIds = array_values(array_unique(array_map('intval', $questionIds)));

        if ($questionIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($questionIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT question_id, MIN(points) AS worst
               FROM %i
              WHERE question_id IN ('
            . $placeholders
            . ') AND points IS NOT NULL AND points < 0
              GROUP BY question_id',
            Tables::questionAnswers(),
            ...$questionIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $result = [];

        foreach ($rows as $row) {
            $result[(int) $row->question_id] = round(abs((float) $row->worst), 2);
        }

        return $result;
    }

    /**
     * The worst a single wrong answer could cost on this question.
     *
     * For DISPLAY. The paper tells a student what a wrong answer costs before
     * they commit to one, and under a per-answer scheme that figure varies by
     * option. The largest is the honest one to show - a scheme that
     * understates the risk is worse than one that hides it.
     */
    public static function worstPenalty(int $questionId): float
    {
        return self::worstPenalties([$questionId])[$questionId] ?? 0.0;
    }

    /**
     * What a wrong answer costs, under the quiz-level scheme.
     *
     * A per-question negative_points wins outright WHENEVER IT IS SET -
     * including 0, so a single oddly-scored item (or a no-penalty question
     * type sitting in a penalised quiz) can be set without touching the
     * quiz. NULL means not set. Otherwise the quiz's rate is
     * applied to that question's own award, which is what makes +4/-1 and
     * +1/-0.25 the same setting on papers with different mark schemes.
     *
     * penaltyForChoice() overrides all of this when the answers themselves
     * carry the marks, because then the paper has already said what each wrong
     * option costs and a rate would be second-guessing it.
     *
     * Always returned as a POSITIVE magnitude. The sign belongs to the grader,
     * where subtracting is visible in the code; a negative number carried
     * through several layers is how a penalty ends up added.
     */
    private static function penalty(
        float $award,
        ?float $declaredPenalty,
        bool $negativeMarking,
        float $rate
    ): float {
        if (! $negativeMarking) {
            return 0.0;
        }

        if ($declaredPenalty !== null) {
            return abs($declaredPenalty);
        }

        return $rate > 0.0 ? round($award * $rate, 2) : 0.0;
    }
}
