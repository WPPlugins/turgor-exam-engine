<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Import\Writer;
use Turgor\LMS\Read\AttemptPaper;
use Turgor\LMS\Read\PaperReader;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Score\ClozeTemplate;
use Turgor\LMS\Score\FreeAnswer;
use Turgor\LMS\Score\Grader;
use Turgor\LMS\Score\QuestionPoints;
use Turgor\LMS\Score\QuestionTypes;

/**
 * Taking a quiz: start, answer, submit.
 *
 * WHY THIS IS THE PIECE THAT MATTERS
 *
 * Negative marking was built, tested and inert - nothing called the Grader,
 * because nothing on this site submits a quiz to us. The app posts its results
 * into LearnDash's usermeta and AppAttemptImporter reads them back out, which
 * means the SCORE is computed on the phone. Whatever is posted is what gets
 * recorded.
 *
 * That is the real reason to own submission, and it is not about tidiness:
 *
 *   Grading on the client cannot be trusted. A score arriving from a phone is
 *   a claim, not a measurement. Nobody has exploited it, and "nobody has yet"
 *   is not a property of the system.
 *
 *   The correct answers have to reach the phone for it to grade at all. Any
 *   student who can read the response can read the answer key.
 *
 *   Negative marking would have to be reimplemented on the client, in Kotlin,
 *   and kept in step with the PHP by hand. Two implementations of one rule
 *   drift, and the direction they drift in is a student's marks.
 *
 * So the answers stay on the server, the score is computed here, and the phone
 * sends only what the student chose.
 *
 * WHAT IS RECORDED WHILE AN ATTEMPT IS IN PROGRESS
 *
 * Every answer, as it is given. Not batched at the end, because a paper lost
 * to a flat battery or a dropped connection is a real event and the student
 * cannot re-sit what they have already answered from memory. `status` on the
 * attempt distinguishes an unfinished one from a graded one, so an abandoned
 * attempt is visible as abandoned rather than as a zero.
 */
final class QuizAttempt
{
    /**
     * Starts an attempt, or hands back the one already open.
     *
     * A student who backgrounds the app and returns must not find a second
     * blank paper - and must not lose the answers on the first. Returning the
     * open attempt is the only behaviour that survives a phone.
     *
     * Returns null when the quiz's attempt allowance is already used up. That
     * check lives HERE and not in the route, because a rule only one caller
     * applies is not a rule - it is a habit, and it holds exactly until
     * something else calls the same method.
     *
     * @return array{attempt_id:int, resumed:bool}|null
     */
    public static function start(int $userId, int $quizId, ?int $courseId = null): ?array
    {
        global $wpdb;

        // ONE START AT A TIME PER STUDENT AND QUIZ. The check below and the
        // INSERT after it are two statements, so two requests arriving
        // together (a double-tap, the app and the website at once) would
        // both see "nothing open, allowance left" and both insert - two
        // papers, and a one-attempt quiz sat twice. A named lock is enough:
        // it serialises exactly this pair and nothing else, and needs no
        // schema change. The name is hashed because MySQL caps it at 64.
        $lock = 'turgee_start_' . md5($wpdb->prefix . '|' . $userId . '|' . $quizId);

        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, 10)) !== 1) {
            throw new \RuntimeException('Could not start the quiz - another start for it is still running.');
        }

        try {
            return self::startLocked($userId, $quizId, $courseId);
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /**
     * start() itself, run while start() holds its lock.
     *
     * @return array{attempt_id:int, resumed:bool}|null
     */
    private static function startLocked(int $userId, int $quizId, ?int $courseId): ?array
    {
        global $wpdb;

        $availability = self::availability($userId, $quizId);

        // Resolved BEFORE the allowance is checked. An attempt already open has
        // already been counted, so refusing to hand it back would strand a
        // student on their final permitted attempt holding answers they can
        // neither continue nor submit.
        if ($availability['open_attempt'] !== null) {
            return ['attempt_id' => $availability['open_attempt'], 'resumed' => true];
        }

        if (! $availability['can_start']) {
            return null;
        }

        $startedAt = gmdate('Y-m-d H:i:s');
        $limit     = QuizSettings::effective($quizId, 'time_limit');

        // ends_at is stamped at START, not checked at submit time from a
        // duration. A clock the client cannot move is the only kind worth
        // having, and computing it later from "now minus the limit" would
        // credit a student for however long the request took to arrive.
        $endsAt = $limit !== null && (int) $limit > 0
            ? gmdate('Y-m-d H:i:s', strtotime($startedAt . ' UTC') + (int) $limit)
            : null;

        // A quiz with a closing time ends for everyone at that moment: the
        // deadline is the EARLIER of the time limit and closing time, and a
        // quiz with no time limit simply ends at closing time. A late starter
        // gets less time rather than the full limit - decided by the owner, so
        // a live test finishes together.
        $closesAt = QuizWindow::forUser($userId, $quizId)['closes_at'];

        if ($closesAt !== null && ($endsAt === null || strtotime($closesAt . ' UTC') < strtotime($endsAt . ' UTC'))) {
            $endsAt = $closesAt;
        }

        $columns = ['quiz_id', 'user_id', 'started_at', 'status'];
        $values  = ['%d', '%d', '%s', '%s'];
        $args    = [$quizId, $userId, $startedAt, 'in_progress'];

        if ($courseId !== null && $courseId > 0) {
            $columns[] = 'course_id';
            $values[]  = '%d';
            $args[]    = $courseId;
        }

        if ($endsAt !== null) {
            $columns[] = 'ends_at';
            $values[]  = '%s';
            $args[]    = $endsAt;
        }

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- column names and placeholders come from fixed lists in this method
        Writer::query(
            $wpdb->prepare(
                'INSERT INTO %i ('
                . implode(', ', $columns)
                . ')
                 VALUES ('
                . implode(', ', $values)
                . ')',
                Tables::attempts(),
                ...$args
            ),
            sprintf('attempt at quiz %d', $quizId)
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $attemptId = (int) $wpdb->insert_id;

        // A quiz with a question pool gives this attempt its own questions, drawn
        // now, once, and stored on the attempt. Inside start()'s lock, so two
        // starts cannot draw twice. A quiz without a pool is untouched.
        QuizPool::assign($attemptId, $quizId);

        return ['attempt_id' => $attemptId, 'resumed' => false];
    }

    /**
     * What sitting this quiz looks like for this student, right now.
     *
     * ONE OWNER FOR THE ATTEMPT ALLOWANCE
     *
     * start() held this rule inline, which was fine while start() was the only
     * thing that needed it. The quiz player needs the same answer BEFORE it
     * draws a button: a Start button that turns into a 409 the instant it is
     * tapped is a poor way to tell a student they are out of attempts, and the
     * page can say so up front for the cost of one query.
     *
     * Re-deriving the rule in the renderer would agree on the day it was
     * written and drift the first time either side was touched - which is
     * precisely how CourseInfobar came to print 41% beside a dashboard saying
     * 40%. So the rule lives here, start() consumes it, and the player asks
     * the same question start() is going to answer.
     *
     * WHY `can_start` AND `can_sit` ARE DIFFERENT ANSWERS
     *
     * An open attempt has already been counted, so it stays resumable even on
     * an allowance that is fully used up. `can_start` is about a NEW paper;
     * `can_sit` is what the player actually asks, and answering it with
     * `can_start` would lock a student out of the paper they are holding.
     *
     * @return array{open_attempt:int|null, used:int, max:int|null,
     *               can_start:bool, can_sit:bool,
     *               window:string, opens_at:?string, closes_at:?string}
     */
    public static function availability(int $userId, int $quizId): array
    {
        global $wpdb;

        $open = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM %i
              WHERE user_id = %d AND quiz_id = %d AND status = 'in_progress'
              ORDER BY id DESC
              LIMIT 1",
            Tables::attempts(),
            $userId,
            $quizId
        ));

        $stored = QuizSettings::effective($quizId, 'max_attempts');

        // NULL and 0 both mean unlimited. turgee_quizzes.max_attempts is imported
        // from WpProQuiz, which writes 0 for "no limit", and reading that as
        // "no attempts permitted" would lock every student out of every quiz.
        $max  = $stored === null || (int) $stored <= 0 ? null : (int) $stored;
        $used = self::attemptsUsed($userId, $quizId);

        // Outside its window nobody starts a NEW paper. An attempt already open
        // is still resumable here; its own ends_at (never later than closing
        // time) is what ends it.
        $window      = QuizWindow::forUser($userId, $quizId);
        $windowState = QuizWindow::state($window);

        $canStart = ($max === null || $used < $max) && $windowState === QuizWindow::OPEN;

        return [
            'open_attempt' => $open > 0 ? $open : null,
            'used'         => $used,
            'max'          => $max,
            'can_start'    => $canStart,
            'can_sit'      => $open > 0 || $canStart,
            'window'       => $windowState,
            'opens_at'     => $window['opens_at'],
            'closes_at'    => $window['closes_at'],
        ];
    }

    /**
     * Records what the student chose. Does NOT tell them whether it is right.
     *
     * `is_correct` is written here because grading a single answer is cheap and
     * having it recorded makes a review screen a read rather than a re-grade.
     * It is never returned - the caller gets nothing back but success, and the
     * route that exposes this must not leak it either.
     *
     * `points_awarded` is deliberately NOT written here. It depends on the
     * quiz's negative-marking settings, which a submit must apply consistently
     * across the whole paper; writing a per-answer figure now would leave two
     * sources for one number and the stale one would be the one on screen.
     *
     * Refuses once `ends_at` has passed. The deadline was stamped at start and
     * then never read by anything, which made every quiz time limit on this
     * site decorative: a student could sit with the paper open indefinitely and
     * keep answering. Submitting a late paper is still allowed - running out of
     * time must not also destroy the answers already given.
     *
     * @param int[] $selected Answer positions the student picked.
     */
    public static function saveAnswer(int $attemptId, int $questionId, array $selected, array $filled = []): bool
    {
        global $wpdb;

        // One transaction, holding a lock on the attempt row from the moment
        // it is read as open until the answer is written - see submit(),
        // which takes the same lock before it reads the answers to mark.
        $wpdb->query('START TRANSACTION');

        try {
            $saved = self::saveAnswerLocked($attemptId, $questionId, $selected, $filled);

            $wpdb->query('COMMIT');

            return $saved;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');

            throw $e;
        }
    }

    /** The most a typed answer may hold - an essay, the longest of them. */
    public const MAX_TYPED_LENGTH = 20000;

    /** The most entries one answer may carry: gaps typed, or options chosen. */
    private const MAX_ENTRIES = 200;

    /**
     * saveAnswer() itself, run inside saveAnswer()'s transaction.
     *
     * @param int[] $selected
     */
    private static function saveAnswerLocked(int $attemptId, int $questionId, array $selected, array $filled): bool
    {
        global $wpdb;

        // BOUNDED BEFORE ANYTHING ELSE. Both lists are stored as sent, in a
        // longtext column, by any signed-in student: without a limit one
        // request could write megabytes under a single answer. No real paper
        // comes near either figure, so nothing a student wrote is cut.
        $selected = array_slice($selected, 0, self::MAX_ENTRIES);
        $filled   = array_map(
            static fn ($text): string => mb_substr((string) $text, 0, self::MAX_TYPED_LENGTH),
            array_slice($filled, 0, self::MAX_ENTRIES)
        );

        $attempt = self::open($attemptId, true);

        if ($attempt === null || self::expired($attempt)) {
            return false;
        }

        // The question has to be ON this paper. Without this, any question ID
        // in the bank is writable against any attempt: the row lands with
        // section_id 0, submit() never looks at it because it grades from the
        // paper, and the only visible result is rubbish accumulating in
        // turgee_attempt_answers under a student's name.
        $sectionId = AttemptPaper::has($attempt)
            ? AttemptPaper::sectionOf($attempt, $questionId)
            : self::sectionOf((int) $attempt->quiz_id, $questionId);

        if ($sectionId === null) {
            return false;
        }

        $type = self::questionType($questionId);

        // Deduplicated for a choice, which is a set. NOT for a matching
        // question, whose answer is positional - item i was given partner
        // selected[i], and -1 means "not matched yet" - so two -1s are two
        // different items, not a repeat. A sorting answer is an order, which
        // array_unique keeps.
        $selected = $type === 'matrix_sort_answer'
            ? array_values(array_map('intval', $selected))
            : array_values(array_unique(array_map('intval', $selected)));

        // A sorting question's items and a matching question's partners
        // reach the student as SLOTS, because their positions are the answer
        // key (PaperReader::permutation()). Turned back into positions here,
        // and anything that is not a slot on this paper is dropped.
        if ($type === 'sort_answer' || $type === 'matrix_sort_answer') {
            $slots = PaperReader::permutation(
                $attemptId,
                $questionId,
                self::answerCount($questionId),
                $type === 'sort_answer' ? 'sort' : 'match'
            );

            $mapped = [];

            foreach ($selected as $slot) {
                if (isset($slots[$slot])) {
                    $mapped[] = $slots[$slot];
                } elseif ($type === 'matrix_sort_answer') {
                    $mapped[] = -1;
                }
            }

            $selected = $mapped;
        }

        // Positional, and NOT deduplicated. Two gaps in one sentence can
        // legitimately want the same word, and the index is which gap this
        // answers - so array_unique here would silently shift every later
        // answer onto the wrong gap.
        $filled = array_values(array_map('strval', $filled));

        // Which of the two a question uses is decided by its TYPE, not by
        // which array happens to be non-empty. A client sending both would
        // otherwise get whichever branch was written first.
        $typed = in_array($type, self::TYPED, true);

        if ($type === 'essay') {
            $answered = isset($filled[0]) && trim(wp_strip_all_tags($filled[0])) !== '';
        } elseif ($typed) {
            $answered = ClozeTemplate::attempted($filled);
        } elseif ($type === 'matrix_sort_answer') {
            $answered = array_filter($selected, static fn (int $p): bool => $p >= 0) !== [];
        } else {
            $answered = $selected !== [];
        }

        Writer::query(
            $wpdb->prepare(
                'INSERT INTO %i
                    (attempt_id, quiz_id, section_id, question_id, selected, filled, status,
                     is_correct, updated_at)
                 VALUES (%d, %d, %d, %d, %s, %s, %s, %d, %s)
                 ON DUPLICATE KEY UPDATE
                    selected = VALUES(selected),
                    filled = VALUES(filled),
                    status = VALUES(status),
                    is_correct = VALUES(is_correct),
                    updated_at = VALUES(updated_at)',
                Tables::attemptAnswers(),
                $attemptId,
                (int) $attempt->quiz_id,
                $sectionId,
                $questionId,
                (string) wp_json_encode($typed ? [] : $selected),
                (string) wp_json_encode($typed ? $filled : []),
                $answered ? 'answered' : 'not_answered',
                self::marksCorrect($questionId, $selected, $filled, $type) ? 1 : 0,
                gmdate('Y-m-d H:i:s')
            ),
            sprintf('answer to question %d', $questionId)
        );

        return true;
    }

    /**
     * Types answered by typing rather than choosing - stored and marked
     * through $filled rather than $selected. An essay is typed too; nothing
     * compares it, a teacher reads it.
     */
    private const TYPED = ['cloze_answer', 'free_answer', 'essay'];

    private static function questionType(int $questionId): string
    {
        global $wpdb;

        return (string) $wpdb->get_var($wpdb->prepare(
            'SELECT type FROM %i WHERE id = %d',
            Tables::questions(),
            $questionId
        ));
    }

    /**
     * @param int[]    $selected
     * @param string[] $filled
     */
    private static function marksCorrect(int $questionId, array $selected, array $filled, string $type): bool
    {
        if ($type === 'cloze_answer') {
            $template = ClozeTemplate::forQuestion($questionId);

            // A cloze question with no answer row has nothing to mark
            // against. It is wrong rather than right - the import reported
            // these and left them to be repaired, and marking an
            // unanswerable question CORRECT would hand out free marks for a
            // defect.
            return $template !== null && $template->isCorrect($filled);
        }

        if ($type === 'free_answer') {
            $freeAnswer = FreeAnswer::forQuestion($questionId);

            // Same reasoning as cloze: a free-answer question with nothing
            // accepted has nothing to mark against, and marking it correct
            // would hand out free marks for a defect rather than repairing it.
            return $freeAnswer !== null && $freeAnswer->isCorrect($filled[0] ?? '');
        }

        switch ($type) {
            case 'essay':
                // A teacher marks it - markManually(). Never right by itself.
                return false;

            case 'assessment_answer':
                // A scale has no wrong point: what it earns is the chosen
                // point's score (scaleAward()).
                return $selected !== [];

            case 'sort_answer':
                // The answer rows ARE the correct order, by position, so
                // right is the student's order being 0, 1, 2 ... n-1.
                $count = self::answerCount($questionId);

                return $count > 0 && $selected === range(0, $count - 1);

            case 'matrix_sort_answer':
                // Item i's partner is match i: right is every item given its
                // own partner.
                $count = self::answerCount($questionId);

                return $count > 0 && $selected === range(0, $count - 1);
        }

        return self::isCorrect($questionId, $selected);
    }

    /**
     * Grades the paper and closes the attempt.
     *
     * Idempotent by refusal, not by regrading: a submit against an attempt that
     * is already graded returns the existing result untouched. A double-tap on
     * a flaky connection must not produce two different marks for one paper,
     * and re-grading would do exactly that the moment a question's points were
     * ever corrected.
     *
     * @return array<string, mixed>|null Null when the attempt does not exist.
     */
    public static function submit(int $attemptId): ?array
    {
        global $wpdb;

        $attempt = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d',
            Tables::attempts(),
            $attemptId
        ));

        if ($attempt === null) {
            return null;
        }

        if ((string) $attempt->status !== 'in_progress') {
            return self::result($attempt, true);
        }

        $quizId      = (int) $attempt->quiz_id;
        [$questionIds, $points] = self::paperAndPoints($attempt);

        // Every question ON THE PAPER, not every question answered. Grading
        // only what came back would let a student score 100% by answering one
        // question and closing the app.
        //
        // BOTH LOOKUPS BELOW ARE BATCHED, NOT PER QUESTION. This used to call
        // given() and penaltyForChoice() once per question in this same
        // foreach - on a 50-question paper, 100 extra round trips at the
        // exact moment load is highest: many students finishing the same
        // exam within the same few seconds.
        //
        // READ INSIDE THE TRANSACTION, BEHIND A LOCK ON THE ATTEMPT ROW.
        // saveAnswer() takes the same lock. Read before it, an answer saved
        // between this read and the UPDATE below was recorded on a paper
        // already marked without it: there in the review, worth nothing.
        // Now a save either finishes first and is marked, or waits and is
        // refused because the attempt is no longer open.
        $wpdb->query('START TRANSACTION');

        try {
            $wpdb->get_var($wpdb->prepare(
                'SELECT id FROM %i WHERE id = %d FOR UPDATE',
                Tables::attempts(),
                $attemptId
            ));

            $answers = self::paperAnswers($questionIds, self::givenAll($attemptId));

            $graded = Grader::grade($answers, $points);

            Writer::query(
                $wpdb->prepare(
                    'UPDATE %i
                        SET submitted_at = %s,
                            status = %s,
                            score = %f,
                            max_score = %f,
                            correct_count = %d,
                            wrong_count = %d,
                            unanswered_count = %d,
                            not_evaluated_count = %d,
                            time_spent_seconds = %d
                      WHERE id = %d AND status = %s',
                    Tables::attempts(),
                    gmdate('Y-m-d H:i:s'),
                    'graded',
                    $graded['score'],
                    $graded['max_score'],
                    $graded['correct'],
                    $graded['wrong'],
                    $graded['unanswered'],
                    $graded['pending'],
                    self::elapsed($attempt),
                    $attemptId,
                    'in_progress'
                ),
                sprintf('grading attempt %d', $attemptId)
            );

            // THE CLAIM. The status check above was a read; another submit
            // for this same paper may have graded it since. Only the request
            // whose UPDATE actually moved the row out of in_progress goes on
            // to write awards and announce - the other returns the winner's
            // result, exactly as a resubmit after the fact would.
            $claimed = (int) $wpdb->rows_affected === 1;

            if ($claimed) {
                self::writeAwards($attemptId, $graded['awarded'], $answers);
            }

            if ($claimed) {
                $wpdb->query('COMMIT');
            } else {
                $wpdb->query('ROLLBACK');
            }
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');

            throw $e;
        }

        if (! $claimed) {
            $winner = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM %i WHERE id = %d',
                Tables::attempts(),
                $attemptId
            ));

            return self::result($winner, true);
        }

        $fresh = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d',
            Tables::attempts(),
            $attemptId
        ));

        self::announceGraded($fresh, $graded);

        return self::result($fresh, false);
    }

    /**
     * Fires 'turgee_quiz_graded' the moment an attempt is actually graded here -
     * never on the early return above for an attempt graded on a previous
     * call, which is what keeps this to exactly once per attempt.
     * Notifications listens for this to email a pass/fail result, the same
     * way CompleteLesson's own 'turgee_course_completed' is listened to for the
     * certificate email.
     *
     * AFTER COMMIT, AND WRAPPED HERE TOO, for the same reason
     * CompleteLesson::maybeAnnounceCourseCompletion() gives: a transaction
     * can roll back rows, it cannot unsend an email, and a broken mail
     * server must never turn an already-committed, already-scored attempt
     * into a 500 the student sees instead of their result.
     *
     * @param array<string, mixed> $graded
     */
    private static function announceGraded(object $attempt, array $graded): void
    {
        try {
            /**
             * Fires once, right after an attempt is graded.
             *
             * @param int   $userId
             * @param int   $quizId
             * @param int   $attemptId
             * @param bool  $passed
             * @param float $score
             * @param float $maxScore
             */
            do_action(
                'turgee_quiz_graded',
                (int) $attempt->user_id,
                (int) $attempt->quiz_id,
                (int) $attempt->id,
                self::passed($attempt),
                (float) $graded['score'],
                (float) $graded['max_score']
            );
        } catch (\Throwable $e) {
            // Deliberately swallowed - see the docblock above.
        }
    }

    /**
     * @param array<int, float>          $awarded
     * @param list<array<string, mixed>> $answers paperAnswers() - which essays are still unmarked.
     */
    private static function writeAwards(int $attemptId, array $awarded, array $answers = []): void
    {
        global $wpdb;

        $pending = [];

        foreach ($answers as $answer) {
            if (! empty($answer['pending'])) {
                $pending[(int) $answer['question_id']] = true;
            }
        }

        foreach ($awarded as $questionId => $points) {
            Writer::query(
                $wpdb->prepare(
                    'UPDATE %i
                        SET points_awarded = %f, evaluated = %d
                      WHERE attempt_id = %d AND question_id = %d',
                    Tables::attemptAnswers(),
                    $points,
                    isset($pending[(int) $questionId]) ? 0 : 1,
                    $attemptId,
                    (int) $questionId
                ),
                sprintf('award for question %d', (int) $questionId)
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function result(object $attempt, bool $alreadyGraded): array
    {
        $max = $attempt->max_score === null ? 0.0 : (float) $attempt->max_score;

        return [
            'attempt_id'     => (int) $attempt->id,
            'quiz_id'        => (int) $attempt->quiz_id,
            'score'          => (float) $attempt->score,
            'max_score'      => $max,

            // Not clamped. A paper with negative marking can finish below zero
            // and hiding that defeats the scheme.
            'percent'        => $max > 0.0 ? round(((float) $attempt->score / $max) * 100, 2) : null,
            'correct'        => (int) $attempt->correct_count,
            'wrong'          => (int) $attempt->wrong_count,
            'unanswered'     => (int) $attempt->unanswered_count,

            // Essays still waiting for a teacher: the score above leaves them
            // out until they are marked on the Results screen.
            'pending'        => (int) ($attempt->not_evaluated_count ?? 0),
            'passed'         => self::passed($attempt),
            'already_graded' => $alreadyGraded,

            // Score by section, for the result screen. Totals only - no
            // per-question marks - so it gives away nothing ReviewPolicy
            // withholds. Empty for a paper with fewer than two sections.
            'sections'       => self::sectionScores($attempt),
        ];
    }

    /**
     * What the student scored in each section of this attempt's paper.
     *
     * Built from the same question list and points the grader used
     * (paperAndPoints()), and from the marks it wrote (points_awarded), so the
     * sections always add up to the overall score.
     *
     * @return list<array{id:int, title:string, score:float, max_score:float}>
     */
    private static function sectionScores(object $attempt): array
    {
        global $wpdb;

        $quizId   = (int) $attempt->quiz_id;
        $sections = QuizStructure::sections($quizId);

        if (count($sections) < 2) {
            return [];
        }

        [$ids, $points] = self::paperAndPoints($attempt);

        if ($ids === []) {
            return [];
        }

        $placed = AttemptPaper::has($attempt) ? null : QuizStructure::questionSections($quizId);

        $awarded = [];

        foreach ((array) $wpdb->get_results($wpdb->prepare(
            'SELECT question_id, points_awarded FROM %i WHERE attempt_id = %d',
            Tables::attemptAnswers(),
            (int) $attempt->id
        )) as $row) {
            $awarded[(int) $row->question_id] = $row->points_awarded === null ? 0.0 : (float) $row->points_awarded;
        }

        $totals = [];

        foreach ($ids as $questionId) {
            $sectionId = $placed === null
                ? AttemptPaper::sectionOf($attempt, $questionId)
                : ($placed[$questionId] ?? null);

            if ($sectionId === null) {
                continue;
            }

            $totals[$sectionId] ??= ['score' => 0.0, 'max' => 0.0];
            $totals[$sectionId]['score'] += $awarded[$questionId] ?? 0.0;
            $totals[$sectionId]['max']   += (float) ($points[$questionId]['award'] ?? 0.0);
        }

        $rows = [];

        foreach ($sections as $section) {
            $total = $totals[$section['id']] ?? null;

            if ($total === null || $total['max'] <= 0.0) {
                continue;
            }

            $rows[] = [
                'id'        => $section['id'],
                'title'     => $section['title'],
                'score'     => round($total['score'], 2),
                'max_score' => round($total['max'], 2),
            ];
        }

        return count($rows) < 2 ? [] : $rows;
    }

    /**
     * Against the quiz's real pass mark, the same one the completion rule uses.
     *
     * A quiz with no pass mark recorded passes on any submitted attempt - the
     * safe direction, and consistent with CompletionRules so a student cannot
     * be told they passed and then refused the lesson.
     *
     * The one exception is a paper worth nothing (no maximum score): there is
     * no percentage to compare, and it is reported as not passed.
     */
    /**
     * Whether a finished attempt row passed - for a screen listing attempts,
     * which must agree with what the student was told.
     */
    public static function rowPassed(object $attempt): bool
    {
        return self::passed($attempt);
    }

    private static function passed(object $attempt): bool
    {
        $max = $attempt->max_score === null ? 0.0 : (float) $attempt->max_score;

        if ($max <= 0.0) {
            return false;
        }

        $mark = QuizSettings::effective((int) $attempt->quiz_id, 'passing_percent');

        $percent = ((float) $attempt->score / $max) * 100;

        return $percent >= ($mark === null ? 0.0 : (float) $mark);
    }

    private static function elapsed(object $attempt): int
    {
        $started = strtotime((string) $attempt->started_at . ' UTC');

        if ($started === false) {
            return 0;
        }

        // A timed paper submitted long after its deadline (the tab left open,
        // the app offline) took the time allowed, not the hours until submit.
        $end = time();

        if (isset($attempt->ends_at) && $attempt->ends_at !== null) {
            $deadline = strtotime((string) $attempt->ends_at . ' UTC');

            if ($deadline !== false) {
                $end = min($end, $deadline);
            }
        }

        return max(0, $end - $started);
    }

    /**
     * @param bool $lock Hold the row until the caller's transaction ends, so
     *                   the attempt cannot be submitted underneath it.
     */
    private static function open(int $attemptId, bool $lock = false): ?object
    {
        global $wpdb;

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the only interpolated part is the fixed FOR UPDATE suffix
        return $wpdb->get_row($wpdb->prepare(
            "SELECT id, quiz_id, ends_at, question_snapshot FROM %i
              WHERE id = %d AND status = 'in_progress'" . ($lock ? ' FOR UPDATE' : ''),
            Tables::attempts(),
            $attemptId
        )) ?: null;
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    private static function expired(object $attempt): bool
    {
        if ($attempt->ends_at === null) {
            return false;
        }

        $deadline = strtotime((string) $attempt->ends_at . ' UTC');

        // An unparseable deadline is treated as no deadline. Refusing on a
        // value we could not read would lock a student out of a paper because
        // of a bad row, which is the wrong direction to fail in.
        return $deadline !== false && time() > $deadline;
    }

    /**
     * Whether this attempt is open but past its deadline - the state where
     * answers are refused and only a submit will be accepted.
     *
     * Public so a route can say "your time is up" rather than the same flat
     * refusal it gives for an attempt that was already graded. Two different
     * situations that both mean "not accepted" need to read differently on a
     * phone, or the student retries the one that will never work.
     */
    public static function hasExpired(int $attemptId): bool
    {
        $attempt = self::open($attemptId);

        return $attempt !== null && self::expired($attempt);
    }

    /**
     * Who this attempt belongs to, or null when there is no such attempt.
     *
     * The three writing methods take an attempt ID and no user, because the
     * attempt row already knows whose it is. That makes ownership something a
     * caller must check, so it is exposed here rather than left for each route
     * to work out from a JOIN of its own.
     */
    public static function ownerOf(int $attemptId): ?int
    {
        global $wpdb;

        $userId = $wpdb->get_var($wpdb->prepare(
            'SELECT user_id FROM %i WHERE id = %d',
            Tables::attempts(),
            $attemptId
        ));

        return $userId === null ? null : (int) $userId;
    }

    /**
     * How many attempts at this quiz this student has already used.
     *
     * Counts everything that is not still in progress - a graded paper and an
     * abandoned one both consumed an attempt. Counting only graded ones would
     * make the allowance trivially renewable by starting a paper and walking
     * away from it.
     */
    public static function attemptsUsed(int $userId, int $quizId): int
    {
        global $wpdb;

        // An attempt an admin has reset (resetAllowance()) is still on
        // record, with its score, and no longer spends an attempt.
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i
              WHERE user_id = %d AND quiz_id = %d AND status <> 'in_progress'
                AND excluded_from_limit = 0",
            Tables::attempts(),
            $userId,
            $quizId
        ));
    }

    /**
     * Gives a student their retakes back on one quiz.
     *
     * Their finished attempts stop counting against the retake limit; the
     * attempts themselves, and their scores, stay. An attempt still in
     * progress is left alone - it has not been counted yet anyway.
     *
     * @return int How many attempts no longer count.
     */
    public static function resetAllowance(int $userId, int $quizId): int
    {
        global $wpdb;

        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET excluded_from_limit = 1
              WHERE user_id = %d AND quiz_id = %d AND status <> 'in_progress'
                AND excluded_from_limit = 0",
            Tables::attempts(),
            $userId,
            $quizId
        ));

        return is_int($updated) ? $updated : 0;
    }

    /**
     * Marks a submitted attempt again, against the questions and answer keys
     * as they are now.
     *
     * submit() never re-grades, on purpose: a double-tap must not produce two
     * marks for one paper. This is the deliberate opposite, for after an
     * admin has corrected a key or a question's marks - every recorded answer
     * is checked again and the score, counts and per-question awards are
     * rewritten. The paper is the quiz's current one, the same paper submit()
     * grades; the attempt keeps its submitted time and time spent, and no
     * "graded" email is sent a second time.
     *
     * @return array<string, mixed>|null The new result; null when there is no
     *         such attempt or it has not been submitted.
     */
    public static function regrade(int $attemptId): ?array
    {
        global $wpdb;

        $attempt = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d',
            Tables::attempts(),
            $attemptId
        ));

        if ($attempt === null || (string) $attempt->status === 'in_progress') {
            return null;
        }

        $quizId      = (int) $attempt->quiz_id;
        [$questionIds, $points] = self::paperAndPoints($attempt);

        $given   = self::givenAll($attemptId);
        $types   = self::typesOf($questionIds);
        $correct = [];

        foreach ($questionIds as $questionId) {
            if (! isset($given[$questionId])) {
                continue;
            }

            $row     = $given[$questionId];
            $decoded = $row->filled === null ? [] : json_decode((string) $row->filled, true);
            $filled  = is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];

            $correct[$questionId] = QuestionTypes::isManuallyMarked($types[$questionId] ?? '')
                // A teacher's verdict stands; nothing here can re-derive it.
                ? (int) $row->is_correct === 1
                : self::marksCorrect($questionId, self::selectionOf($row), $filled, $types[$questionId] ?? '');
        }

        $answers = self::paperAnswers($questionIds, $given, $correct);

        $graded = Grader::grade($answers, $points);

        $wpdb->query('START TRANSACTION');

        try {
            foreach ($correct as $questionId => $isCorrect) {
                Writer::query(
                    $wpdb->prepare(
                        'UPDATE %i SET is_correct = %d WHERE attempt_id = %d AND question_id = %d',
                        Tables::attemptAnswers(),
                        $isCorrect ? 1 : 0,
                        $attemptId,
                        $questionId
                    ),
                    sprintf('re-marking question %d', $questionId)
                );
            }

            Writer::query(
                $wpdb->prepare(
                    'UPDATE %i
                        SET score = %f,
                            max_score = %f,
                            correct_count = %d,
                            wrong_count = %d,
                            unanswered_count = %d,
                            not_evaluated_count = %d
                      WHERE id = %d',
                    Tables::attempts(),
                    $graded['score'],
                    $graded['max_score'],
                    $graded['correct'],
                    $graded['wrong'],
                    $graded['unanswered'],
                    $graded['pending'],
                    $attemptId
                ),
                sprintf('re-marking attempt %d', $attemptId)
            );

            self::writeAwards($attemptId, $graded['awarded'], $answers);

            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');

            throw $e;
        }

        $fresh = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d',
            Tables::attempts(),
            $attemptId
        ));

        return self::result($fresh, true);
    }

    /**
     * Every recorded answer for one attempt, in ONE query - submit() used
     * to call a single-question version of this once per question in its
     * own grading loop. See that loop's own comment for why that does not
     * scale to many students finishing the same exam together.
     *
     * @return array<int, object> question ID => its row
     */
    private static function givenAll(int $attemptId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT question_id, status, is_correct, selected, filled, evaluated, points_awarded FROM %i
              WHERE attempt_id = %d',
            Tables::attemptAnswers(),
            $attemptId
        ));

        $given = [];

        foreach ($rows as $row) {
            $given[(int) $row->question_id] = $row;
        }

        return $given;
    }

    /**
     * The answer positions on a recorded row.
     *
     * Needed at submit time because a per-answer penalty depends on WHICH
     * option was chosen, not merely on the answer being wrong.
     *
     * @return int[]
     */
    private static function selectionOf(object $given): array
    {
        $decoded = ($given->selected ?? null) === null
            ? []
            : json_decode((string) $given->selected, true);

        return is_array($decoded) ? array_map('intval', $decoded) : [];
    }

    /**
     * The questions an attempt is marked on, and what each is worth.
     *
     * An attempt with its own stored paper is marked on that, exactly; every
     * other attempt on the quiz's fixed list. Submit and regrade both come
     * here so they cannot disagree.
     *
     * @return array{0:int[], 1:array<int, array{award:float, penalty:float, source:string}>}
     */
    private static function paperAndPoints(object $attempt): array
    {
        $quizId = (int) $attempt->quiz_id;
        $ids    = AttemptPaper::ids($attempt);

        if ($ids === null) {
            return [self::paperQuestions($quizId), QuestionPoints::forQuiz($quizId)];
        }

        return [$ids, QuestionPoints::forQuizQuestions($quizId, $ids)];
    }

    /**
     * @return int[]
     */
    private static function paperQuestions(int $quizId): array
    {
        global $wpdb;

        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT question_id FROM %i
              WHERE quiz_id = %d
              ORDER BY position ASC, id ASC',
            Tables::quizQuestions(),
            $quizId
        )));

        // The SAME exclusion PaperReader applies when it builds the paper.
        // Grading a question the student was never shown is a guaranteed zero
        // for everybody, and max_score would count marks nobody could earn.
        //
        // Both sides ask QuestionTypes rather than repeating the rule, because
        // a paper and a grader that disagree about which questions are on it
        // is the worst possible place for a second implementation.
        $unanswerable = QuestionTypes::unanswerableOn($quizId);

        return $unanswerable === []
            ? $ids
            : array_values(array_diff($ids, $unanswerable));
    }

    /**
     * The section a question sits in on this paper, or null when the question
     * is not on this paper at all.
     *
     * Null rather than 0, because 0 is a legitimate-looking section_id and the
     * caller has to be able to tell "not on the paper" from "section zero".
     */
    private static function sectionOf(int $quizId, int $questionId): ?int
    {
        global $wpdb;

        $sectionId = $wpdb->get_var($wpdb->prepare(
            'SELECT section_id FROM %i
              WHERE quiz_id = %d AND question_id = %d',
            Tables::quizQuestions(),
            $quizId,
            $questionId
        ));

        return $sectionId === null ? null : (int) $sectionId;
    }

    /**
     * Whether the chosen positions are exactly the correct set.
     *
     * EXACTLY, not "includes a correct one". A multiple-answer question with
     * three right options is not answered correctly by picking one of them,
     * and it is not answered correctly by picking all six either.
     *
     * @param int[] $selected
     */
    private static function isCorrect(int $questionId, array $selected): bool
    {
        global $wpdb;

        if ($selected === []) {
            return false;
        }

        $correct = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT position FROM %i
              WHERE question_id = %d AND is_correct = 1',
            Tables::questionAnswers(),
            $questionId
        )));

        if ($correct === []) {
            return false;
        }

        sort($correct);
        sort($selected);

        return $correct === $selected;
    }

    private static function answerCount(int $questionId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE question_id = %d',
            Tables::questionAnswers(),
            $questionId
        ));
    }

    /**
     * What a chosen point on an assessment scale earns: that point's score.
     *
     * @param int[] $selected
     */
    private static function scaleAward(int $questionId, array $selected): float
    {
        global $wpdb;

        if ($selected === []) {
            return 0.0;
        }

        return (float) $wpdb->get_var($wpdb->prepare(
            'SELECT points FROM %i WHERE question_id = %d AND position = %d',
            Tables::questionAnswers(),
            $questionId,
            $selected[0]
        ));
    }

    /**
     * question ID => type, for a whole paper in one query.
     *
     * @param int[] $questionIds
     * @return array<int, string>
     */
    private static function typesOf(array $questionIds): array
    {
        global $wpdb;

        if ($questionIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($questionIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, type FROM %i WHERE id IN ({$placeholders})",
            Tables::questions(),
            ...array_values($questionIds)
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $types = [];

        foreach ($rows as $row) {
            $types[(int) $row->id] = (string) $row->type;
        }

        return $types;
    }

    /**
     * The Grader's input for one attempt: every question on the paper, with
     * what was given for it.
     *
     * One place for submit() and regrade() so they cannot mark the same
     * paper two ways. $correct, when given, replaces the is_correct stored at
     * answer time - regrade()'s fresh marking against a corrected key.
     *
     * An essay keeps a teacher's mark once it has one (evaluated = 1) and is
     * otherwise pending; an assessment earns its chosen point's score; only
     * choice questions are priced per option.
     *
     * @param int[]             $questionIds
     * @param array<int,object> $given
     * @param array<int,bool>|null $correct
     * @return list<array<string, mixed>>
     */
    private static function paperAnswers(array $questionIds, array $given, ?array $correct = null): array
    {
        $types      = self::typesOf($questionIds);
        $selections = [];

        foreach ($questionIds as $questionId) {
            if (isset($given[$questionId]) && in_array($types[$questionId] ?? '', QuestionTypes::CHOICE, true)) {
                $selections[$questionId] = self::selectionOf($given[$questionId]);
            }
        }

        $penalties = QuestionPoints::penaltiesForChoices($selections);

        $answers = [];

        foreach ($questionIds as $questionId) {
            $row      = $given[$questionId] ?? null;
            $type     = $types[$questionId] ?? '';
            $answered = $row !== null && $row->status === 'answered';

            $answer = [
                'question_id' => $questionId,
                'answered'    => $answered,
                'correct'     => $correct !== null
                    ? ($correct[$questionId] ?? false)
                    : $row !== null && (int) $row->is_correct === 1,
                'penalty'     => $row === null ? null : ($penalties[$questionId] ?? null),
            ];

            if ($answered && $type === 'assessment_answer') {
                $answer['award'] = self::scaleAward($questionId, self::selectionOf($row));
                $answer['never_wrong'] = true;
            }

            if ($answered && QuestionTypes::isManuallyMarked($type)) {
                if ((int) ($row->evaluated ?? 0) === 1 && $row->points_awarded !== null) {
                    $answer['award'] = (float) $row->points_awarded;
                } else {
                    $answer['pending'] = true;
                }
            }

            $answers[] = $answer;
        }

        return $answers;
    }

    /**
     * A teacher's mark for one essay, then the attempt's score again.
     *
     * @return array<string, mixed> The attempt's new result.
     * @throws \RuntimeException when this is not an answered essay on that attempt.
     */
    public static function markManually(int $attemptId, int $questionId, float $points): array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT aa.status, q.type, a.status AS attempt_status
               FROM %i aa
               JOIN %i q ON q.id = aa.question_id
               JOIN %i a ON a.id = aa.attempt_id
              WHERE aa.attempt_id = %d AND aa.question_id = %d',
            Tables::attemptAnswers(),
            Tables::questions(),
            Tables::attempts(),
            $attemptId,
            $questionId
        ));

        if ($row === null || ! QuestionTypes::isManuallyMarked((string) $row->type) || (string) $row->status !== 'answered') {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException(__('There is no written answer to mark there.', 'turgor-exam-engine'));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        if ((string) $row->attempt_status === 'in_progress') {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException(__('The attempt has not been submitted yet.', 'turgor-exam-engine'));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $max    = QuestionPoints::forQuestions([$questionId])[$questionId]['award'] ?? 0.0;
        $points = max(0.0, min($points, $max));

        Writer::query(
            $wpdb->prepare(
                'UPDATE %i SET points_awarded = %f, evaluated = 1, is_correct = %d
                  WHERE attempt_id = %d AND question_id = %d',
                Tables::attemptAnswers(),
                $points,
                $points > 0.0 ? 1 : 0,
                $attemptId,
                $questionId
            ),
            sprintf('marking question %d', $questionId)
        );

        return (array) self::regrade($attemptId);
    }
}
