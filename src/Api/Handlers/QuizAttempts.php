<?php
declare(strict_types=1);

namespace Turgor\LMS\Api\Handlers;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Access\FreeCourseAccess;
use Turgor\LMS\Read\PaperReader;
use Turgor\LMS\Read\QuizReader;
use Turgor\LMS\Write\QuizAttempt;
use Turgor\LMS\Write\QuizWindow;
use Turgor\LMS\Write\ReviewPolicy;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Sitting a quiz over HTTP: start, read the paper, answer, submit, review.
 *
 * WHAT THESE ROUTES REPLACE
 *
 * Nothing. There is no legacy endpoint here to take over - the app has never
 * submitted a quiz to lb/v1 at all. It posts its results into LearnDash's
 * usermeta and AppAttemptImporter reads them back out, which means the score
 * is computed on the phone and whatever arrives is what gets recorded.
 *
 * So this is the one part of the programme that adds an endpoint rather than
 * replacing one, and the reason is a security property rather than a feature:
 * a score arriving from a client is a claim, not a measurement, and a client
 * that grades must be sent the answer key to grade against.
 *
 * THE SHAPE, AND WHY IT IS FIVE ROUTES AND NOT ONE
 *
 * A single "submit the whole paper" endpoint would be simpler and would throw
 * away every answer a student gave when their connection dropped. Answers go
 * up as they are given; `submit` only closes the attempt and grades what is
 * already recorded. That also means a submit carries no answers, so there is
 * no payload in which a mark could be smuggled.
 *
 * OWNERSHIP IS THE WHOLE PERMISSION MODEL
 *
 * Attempt IDs are sequential integers. Every attempt-scoped route therefore
 * checks that the attempt belongs to the caller, in the permission callback,
 * before the handler runs - otherwise reading another student's paper, or
 * answering on their behalf, is a matter of subtracting one from a number.
 */
final class QuizAttempts
{
    /**
     * POST turgee/v1/quizzes/{quiz_id}/attempts
     *
     * `quiz_id` is the POST id, because that is the only quiz identifier the
     * app has ever held. It is converted once, here.
     *
     * Returns the paper as well as the attempt, so starting a quiz is one
     * round trip rather than two - on a phone that difference is a visible
     * pause on a screen the student just tapped into.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function start(WP_REST_Request $request)
    {
        $quizPostId = (int) $request['quiz_id'];
        $quizId     = QuizReader::internalIdForPost($quizPostId);

        if ($quizId === null) {
            return new WP_Error(
                'tg_quiz_not_found',
                __('That quiz has not been imported.', 'turgor-exam-engine'),
                ['status' => 404]
            );
        }

        FreeCourseAccess::recordOpen(get_current_user_id(), $quizPostId);

        try {
            $started = QuizAttempt::start(
                get_current_user_id(),
                $quizId,
                CourseAccess::courseIdForUserStep(get_current_user_id(), $quizPostId)
            );
        } catch (Throwable $e) {
            return self::writeFailed();
        }

        // Null is the attempt allowance, not a failure. 409 rather than 403:
        // the request was permitted, the state of the world refuses it, which
        // is the same distinction /lessons/{id}/complete already draws.
        if ($started === null) {
            $availability = QuizAttempt::availability(get_current_user_id(), $quizId);

            // Outside the quiz's window is its own answer, so the app can say
            // when it opens instead of claiming the student is out of attempts.
            if ($availability['window'] !== QuizWindow::OPEN) {
                return new WP_Error(
                    $availability['window'] === QuizWindow::NOT_OPEN ? 'tg_quiz_not_open' : 'tg_quiz_closed',
                    $availability['window'] === QuizWindow::NOT_OPEN ? __('This quiz has not opened yet.', 'turgor-exam-engine') : __('This quiz has closed.', 'turgor-exam-engine'),
                    [
                        'status'    => 409,
                        'opens_at'  => $availability['opens_at'],
                        'closes_at' => $availability['closes_at'],
                    ]
                );
            }

            return new WP_Error(
                'tg_attempt_limit_reached',
                __('You have used all of your attempts at this quiz.', 'turgor-exam-engine'),
                ['status' => 409]
            );
        }

        $paper = PaperReader::paper($started['attempt_id']);

        if ($paper === null) {
            return self::writeFailed();
        }

        $paper['resumed'] = $started['resumed'];

        return new WP_REST_Response($paper, 201);
    }

    /**
     * GET turgee/v1/attempts/{attempt_id}
     *
     * The paper, with anything already answered filled in - what a resumed
     * attempt is read from. No answer key; see PaperReader.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function paper(WP_REST_Request $request)
    {
        $paper = PaperReader::paper((int) $request['attempt_id']);

        if ($paper === null) {
            return self::noSuchAttempt();
        }

        $paper['resumed'] = $paper['status'] === 'in_progress';

        return new WP_REST_Response($paper, 200);
    }

    /**
     * POST turgee/v1/attempts/{attempt_id}/answers
     *
     * Body: question_id, and selected as a list of answer POSITIONS.
     *
     * Positions rather than answer row IDs, because position is what the paper
     * sent and what it means is stable; an answer's row ID is an artefact of
     * the import and would change if the bank were ever re-imported mid-term.
     *
     * The response says only that it was recorded. It must never say whether
     * it was right - that is the answer key one question at a time.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function answer(WP_REST_Request $request)
    {
        $attemptId  = (int) $request['attempt_id'];
        $questionId = (int) $request->get_param('question_id');
        $selected   = self::asList($request->get_param('selected'));
        $filled     = self::asList($request->get_param('filled'));

        try {
            $saved = QuizAttempt::saveAnswer(
                $attemptId,
                $questionId,
                array_map('intval', $selected),

                // NOT deduplicated and NOT reindexed. The position in this list
                // is which gap it answers, so dropping a repeated word would
                // shift every later answer onto the wrong gap.
                array_map('strval', $filled)
            );
        } catch (Throwable $e) {
            return self::writeFailed();
        }

        if ($saved) {
            return new WP_REST_Response(
                [
                    'attempt_id'  => $attemptId,
                    'question_id' => $questionId,
                    'recorded'    => true,
                ],
                200
            );
        }

        // Three different refusals, told apart because a phone retries the
        // ones that might succeed. "Time is up" never will; "not on this
        // paper" never will either; and lumping them under one message would
        // have the app retrying both until the student closes it.
        if (QuizAttempt::hasExpired($attemptId)) {
            return new WP_Error(
                'tg_attempt_expired',
                __('Your time for this quiz has run out. You can still submit what you have answered.', 'turgor-exam-engine'),
                ['status' => 409]
            );
        }

        return new WP_Error(
            'tg_answer_not_recorded',
            __('That answer could not be recorded - the attempt is closed, or the question is not on this paper.', 'turgor-exam-engine'),
            ['status' => 409]
        );
    }

    /**
     * POST turgee/v1/attempts/{attempt_id}/submit
     *
     * Carries no answers. Everything being graded is already recorded, which
     * is what makes the score something the server measured rather than
     * something the client asserted.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function submit(WP_REST_Request $request)
    {
        try {
            $result = QuizAttempt::submit((int) $request['attempt_id']);
        } catch (Throwable $e) {
            // The writer rolls back before it throws, so nothing was recorded
            // and the attempt is still open. Saying so plainly is what lets the
            // app offer the student a retry instead of a lost paper.
            return self::writeFailed();
        }

        if ($result === null) {
            return self::noSuchAttempt();
        }

        // Lets the player leave out a Review button that would only be refused.
        $result['review_available'] = ReviewPolicy::allowed((int) $request['attempt_id']);

        return new WP_REST_Response($result, 200);
    }

    /**
     * GET turgee/v1/attempts/{attempt_id}/review
     *
     * The paper WITH the answers - the only response in this file that carries
     * the key, and only for an attempt that has already been graded.
     *
     * @return WP_REST_Response|WP_Error
     */
    public static function review(WP_REST_Request $request)
    {
        $attemptId = (int) $request['attempt_id'];

        // The site or the quiz may hold the answers back until later - see
        // ReviewPolicy. Checked before the paper is even read.
        if (! ReviewPolicy::allowed($attemptId)) {
            return new WP_Error(
                'tg_review_withheld',
                __('The answers for this quiz are not available yet.', 'turgor-exam-engine'),
                ['status' => 403]
            );
        }

        $review = PaperReader::review($attemptId);

        if ($review !== null) {
            return new WP_REST_Response($review, 200);
        }

        if (QuizAttempt::ownerOf($attemptId) === null) {
            return self::noSuchAttempt();
        }

        // The attempt exists and belongs to the caller, but is still open. A
        // review of an unfinished paper is the answer key with extra steps.
        return new WP_Error(
            'tg_attempt_not_graded',
            __('That attempt has not been submitted yet.', 'turgor-exam-engine'),
            ['status' => 409]
        );
    }

    /**
     * A list, from whatever the client actually sent.
     *
     * An absent parameter is an empty list, and an empty list is MEANINGFUL:
     * it is how a student clears an answer they no longer want, which under
     * negative marking is the difference between a blank and a penalty. A
     * bare scalar is wrapped rather than discarded, because a one-answer
     * question posted as `selected=3` is a client being reasonable.
     *
     * @param mixed $value
     * @return array<int, mixed>
     */
    private static function asList($value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }

        return $value === null || $value === '' ? [] : [$value];
    }

    private static function noSuchAttempt(): WP_Error
    {
        return new WP_Error('tg_attempt_not_found', __('No such attempt.', 'turgor-exam-engine'), ['status' => 404]);
    }

    private static function writeFailed(): WP_Error
    {
        return new WP_Error(
            'tg_attempt_write_failed',
            __('That could not be recorded. Please try again.', 'turgor-exam-engine'),
            ['status' => 500]
        );
    }
}
