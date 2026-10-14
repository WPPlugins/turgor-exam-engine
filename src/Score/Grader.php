<?php
declare(strict_types=1);

namespace Turgor\LMS\Score;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Scores an attempt, with negative marking.
 *
 * WHY THIS IS OURS AND NOT LEARNDASH'S
 *
 * LearnDash does not calculate negative marking at all. It has the machinery to
 * deduct - a question can carry a negative figure - but nothing applies it as a
 * scheme, which is why `turgee_questions.negative_points` and
 * `turgee_quizzes.negative_marking` were imported empty: there was nothing on the
 * other side to read.
 *
 * The exam plugin on this site already grades its own attempts in PHP, negative
 * marking included, precisely because LearnDash would not. This brings the same
 * capability to the LMS's quizzes instead of leaving it stranded in the exam
 * plugin, and it is the reason the scoring lives here rather than in a route
 * handler: the same rule has to produce the same number whether it is called by
 * a live submission, a regrade, or a repair of imported history.
 *
 * THE RULE
 *
 *   right        + the question's award
 *   wrong        - the penalty
 *   unanswered     nothing, in either direction
 *
 * A blank is never penalised. Every board that uses negative marking works this
 * way, and the reason is that penalising a blank makes the paper a test of
 * nerve: a student who knows they do not know is punished identically to one
 * who guesses wrong, so the rational move becomes guessing on everything.
 *
 * MAX SCORE IS THE POSITIVE TOTAL
 *
 * The denominator is the sum of the awards and ignores penalties entirely. A
 * paper of fifty 4-mark questions is out of 200 whether or not it deducts, and
 * the deduction is what can take a student BELOW zero rather than something
 * that changes what full marks means.
 *
 * NEGATIVE PERCENTAGES ARE NOT CLAMPED
 *
 * A student can finish below zero and the figure is reported as it is. The
 * legacy dashboard says the same in its own comment - "nothing here or in the
 * frontend clamps it" - and clamping at the scoring layer would hide from a
 * student that guessing cost them, which is the entire point of the scheme.
 */
final class Grader
{
    /**
     * Two optional keys on an answer, for the types not marked right/wrong:
     *
     *   `award`   - what this answer earned, decided elsewhere: the score of
     *               the point chosen on an assessment scale, or a teacher's
     *               mark for an essay. Counted as correct when above zero and
     *               wrong at zero (unless `never_wrong`), and never penalised.
     *   `pending` - an answered essay nobody has marked yet. It earns
     *               nothing for now and is counted in `pending`, not as
     *               right or wrong; its marks stay in max_score.
     *
     * @param array<int, array{question_id:int, answered:bool, correct:bool, penalty?:float|null, award?:float|null, pending?:bool}> $answers
     * @param array<int, array{award:float, penalty:float, source:string}>                        $points
     *
     * @return array{
     *   score:float, max_score:float, percent:float|null,
     *   correct:int, wrong:int, unanswered:int, pending:int, awarded:array<int, float>
     * }
     */
    public static function grade(array $answers, array $points): array
    {
        $score      = 0.0;
        $correct    = 0;
        $wrong      = 0;
        $unanswered = 0;
        $pending    = 0;
        $awarded    = [];

        foreach ($answers as $answer) {
            $questionId = (int) $answer['question_id'];
            $resolved   = $points[$questionId] ?? ['award' => 0.0, 'penalty' => 0.0, 'source' => 'none'];

            if (empty($answer['answered'])) {
                $unanswered++;
                $awarded[$questionId] = 0.0;
                continue;
            }

            if (! empty($answer['pending'])) {
                $pending++;
                $awarded[$questionId] = 0.0;
                continue;
            }

            if (isset($answer['award'])) {
                // Never more than the question is worth, never below zero.
                $earned = max(0.0, min((float) $answer['award'], $resolved['award']));

                // A rating scale has no wrong point: its lowest score is still
                // an answer, not a mistake.
                ($earned > 0.0 || ! empty($answer['never_wrong'])) ? $correct++ : $wrong++;
                $awarded[$questionId] = $earned;
                $score += $earned;
                continue;
            }

            if (! empty($answer['correct'])) {
                $correct++;
                $awarded[$questionId] = $resolved['award'];
                $score += $resolved['award'];
                continue;
            }

            $wrong++;

            // A penalty carried on the ANSWER wins over the quiz's rate.
            //
            // WpProQuiz's answer_points_activated puts the marks on individual
            // answers, and on this site the wrong ones carry -1 against a
            // 4-mark question. That is the paper itself stating what each
            // option costs, which is more specific than any rate could be -
            // and it is how a quiz whose negative_marking column is empty can
            // still deduct.
            //
            // An explicit null check rather than ??: a genuine 0.0 from a
            // priced question means "this option costs nothing" and must not
            // fall through to the rate.
            $penalty = ($answer['penalty'] ?? null) !== null
                ? (float) $answer['penalty']
                : $resolved['penalty'];

            // Subtraction, spelled out. The penalty travels as a positive
            // magnitude precisely so that this line is the only place a sign
            // is applied and a reader can see which way it goes.
            $awarded[$questionId] = -$penalty;
            $score -= $penalty;
        }

        // Every question on the paper counts toward the denominator, including
        // the ones left blank. Dividing by only what was attempted would let a
        // student who answered one question correctly and skipped the rest
        // score 100%.
        $maxScore = 0.0;

        foreach ($answers as $answer) {
            $questionId = (int) $answer['question_id'];
            $maxScore  += $points[$questionId]['award'] ?? 0.0;
        }

        return [
            'score'      => round($score, 2),
            'max_score'  => round($maxScore, 2),
            'percent'    => $maxScore > 0.0 ? round(($score / $maxScore) * 100, 2) : null,
            'correct'    => $correct,
            'wrong'      => $wrong,
            'unanswered' => $unanswered,
            'pending'    => $pending,
            'awarded'    => $awarded,
        ];
    }

    /**
     * The same rule, for a whole quiz, resolving the points itself.
     *
     * @param array<int, array{question_id:int, answered:bool, correct:bool}> $answers
     * @return array{
     *   score:float, max_score:float, percent:float|null,
     *   correct:int, wrong:int, unanswered:int, awarded:array<int, float>
     * }
     */
    public static function gradeQuiz(int $quizId, array $answers): array
    {
        return self::grade($answers, QuestionPoints::forQuiz($quizId));
    }
}
