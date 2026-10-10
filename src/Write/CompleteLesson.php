<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Import\ProgressCacheRebuilder;
use Turgor\LMS\Import\Writer;
use Turgor\LMS\Schema\Tables;
use Throwable;

/**
 * Records a lesson completion.
 *
 * WHY THIS ONE IS DIFFERENT FROM EVERY OTHER TASK IN THE PROGRAMME
 *
 * Every read endpoint that goes wrong shows a wrong number. This one can lose a
 * student's work. A completion that fails to record looks, from the student's
 * side, exactly like a lesson they never did - and they will not do it twice.
 *
 * WHY OUR ROW IS COMMITTED BEFORE LEARNDASH IS TOLD
 *
 * The obvious design - both writes in one transaction, rolled back together -
 * is wrong here, and it took reading LearnDash's source to see why.
 *
 * learndash_process_mark_complete() fires do_action('learndash_lesson_completed')
 * and 'learndash_before_course_completed'. On this site those hooks reach
 * learndash-notifications and peepso-integrations-learndash. A database
 * transaction can roll back rows. It cannot unsend an email, and it cannot
 * un-post an activity item to a social feed.
 *
 * So a shared transaction does not buy atomicity. It buys the appearance of it,
 * while leaving the student a "lesson complete" notification for a completion
 * that was rolled back and no longer exists anywhere.
 *
 * The order is therefore:
 *
 *   1. turgee_progress and the cache row, in one transaction, COMMITTED. Those two
 *      must agree or the dashboard contradicts the screen the student is
 *      looking at - and both are ours, so a transaction is honest about them.
 *   2. LearnDash told afterwards, outside that transaction, best effort.
 *
 * If step 2 fails the completion is still recorded, the student is not asked to
 * do the lesson again, and the divergence is written down for reconciliation.
 * If step 1 fails nothing is written at all and the app is told so.
 *
 * The trade is deliberate and one-directional: LearnDash may fall behind us,
 * never the reverse.
 *
 * WHO DECIDES WHETHER A LESSON MAY BE COMPLETED
 *
 * We do. The legacy endpoint took LearnDash's `false` return and turned it into
 * 409 "Lesson cannot be marked complete yet" - a real rule (a lesson with
 * unfinished topics should not complete) enforced by the wrong authority.
 *
 * Delegating it would have meant the rule dies the day LearnDash is switched
 * off, and dies SILENTLY, because its failure mode is "everything is
 * permitted". It is also opaque: `false` cannot tell a student which topic is
 * outstanding.
 *
 * So CompletionRules answers it, from turgee_lesson_structure and turgee_progress -
 * data we own and will still own afterwards - and returns the actual blocking
 * steps. LearnDash is still told, and if it disagrees the disagreement is
 * RECORDED rather than obeyed. It is an observer here, not a gatekeeper.
 *
 * ON THE POST-MUTATION GUARD
 *
 * This file is NOT on NoPostMutationFunctionsTest's forbidden list, and it does
 * not need to be. learndash_process_mark_complete() writes USER meta and
 * activity rows - add_user_meta, delete_user_meta, update_user_meta - none of
 * which are posts or postmeta. The plan predicted an exception would be needed
 * here; reading the function showed it is not, and an allowlist entry nothing
 * requires is a hole opened for nothing.
 */
final class CompleteLesson
{
    /**
     * How many mirror failures to keep.
     *
     * Bounded because this is an option row read and rewritten on every
     * failure: an unbounded list of failures eventually becomes its own outage.
     */
    private const MAX_RECORDED_FAILURES = 50;

    public const FAILURE_OPTION = 'turgee_completion_mirror_failures';

    /**
     * @return array{lesson_id:int, course_id:int, is_completed:bool,
     *               already_completed:bool, mirrored:bool, refused:bool,
     *               blockers:array<int, array{id:int, type:string, title:string}>}
     *
     * @throws \RuntimeException When nothing could be recorded.
     */
    public static function complete(int $userId, int $lessonId, int $courseId): array
    {
        global $wpdb;

        $stepType = self::stepTypeInCourse($lessonId, $courseId);

        if ($stepType === null) {
            // Refusing beats recording progress against a course the step is
            // not part of. The meta import found 36 such rows in the live data,
            // and a completion the cache rebuild cannot count is a row that
            // inflates nothing and explains nothing.
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
            throw new \RuntimeException(sprintf(
                'Step %d is not part of course %d.',
                $lessonId,
                $courseId
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        // Idempotent by design. The app retries on flaky mobile connections,
        // and a retry must not move completed_at: that timestamp is what
        // last_accessed_at and "next lesson" are computed from, so rewriting it
        // would silently reorder the student's history.
        if (self::isAlreadyComplete($userId, $lessonId, $courseId, $stepType)) {
            return [
                'lesson_id'         => $lessonId,
                'course_id'         => $courseId,
                'is_completed'      => true,
                'already_completed' => true,
                'mirrored'          => false,
                'refused'           => false,
            ];
        }

        // OUR rule, checked before anything is written, so there is nothing to
        // take back. See CompletionRules for why this is not delegated to
        // LearnDash's own refusal: that rule dies the day LearnDash is removed,
        // and its failure mode is "everything is permitted".
        $blockers = CompletionRules::blockers($userId, $lessonId, $courseId);

        if ($blockers !== []) {
            return [
                'lesson_id'         => $lessonId,
                'course_id'         => $courseId,
                'is_completed'      => false,
                'already_completed' => false,
                'mirrored'          => false,
                'refused'           => true,
                'blockers'          => $blockers,
            ];
        }

        // Read BEFORE the transaction, not after: this is the only way to
        // tell "just reached 100%" from "already was", and the answer has
        // to come from the state that existed before this completion wrote
        // anything, or every subsequent lesson finished in an
        // already-complete course would look like a fresh completion too.
        $wasCourseComplete = self::courseIsComplete($userId, $courseId);

        $wpdb->query('START TRANSACTION');

        try {
            self::writeProgressRow($userId, $lessonId, $courseId, $stepType);

            // In the same transaction, so the dashboard can never show a
            // percentage computed from a completion the student cannot see, or
            // the reverse.
            ProgressCacheRebuilder::rebuildUserCourse($userId, $courseId);

            $wpdb->query('COMMIT');
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');

            throw $e;
        }

        self::maybeAnnounceCourseCompletion($userId, $courseId, $wasCourseComplete);

        return [
            'lesson_id'         => $lessonId,
            'course_id'         => $courseId,
            'is_completed'      => true,
            'already_completed' => false,
            'mirrored'          => self::mirrorToLearnDash($userId, $lessonId, $courseId),
            'refused'           => false,
            'blockers'          => [],
        ];
    }

    private static function courseIsComplete(int $userId, int $courseId): bool
    {
        global $wpdb;

        $percent = $wpdb->get_var($wpdb->prepare(
            'SELECT percent FROM %i WHERE user_id = %d AND course_id = %d',
            Tables::progressCache(),
            $userId,
            $courseId
        ));

        return $percent !== null && (int) $percent >= 100;
    }

    /**
     * Fires 'turgee_course_completed' the moment a course crosses from
     * unfinished into 100% - never on a later lesson finished in a course
     * already complete, and never on a revisit. CertificateMailer listens
     * for this to send the PDF certificate email.
     *
     * AFTER COMMIT, LIKE mirrorToLearnDash() BELOW, AND FOR THE SAME
     * REASON. This class's own docblock already explains why a shared
     * transaction cannot buy atomicity for a side effect a database
     * rollback cannot undo - "it cannot unsend an email" was written about
     * LearnDash's notification hooks, and applies to this one exactly as
     * much. Wrapped in try/catch so a broken mail server or a bad PDF
     * template can never turn an already-successful, already-committed
     * lesson completion into a 500.
     */
    private static function maybeAnnounceCourseCompletion(int $userId, int $courseId, bool $wasCourseComplete): void
    {
        if ($wasCourseComplete) {
            return;
        }

        try {
            if (self::courseIsComplete($userId, $courseId)) {
                /**
                 * Fires the first time a student's course reaches 100% complete.
                 *
                 * @param int $userId
                 * @param int $courseId
                 */
                do_action('turgee_course_completed', $userId, $courseId);
            }
        } catch (Throwable $e) {
            // Deliberately swallowed - see the docblock above.
        }
    }

    /**
     * Tells LearnDash, after our own record is safe.
     *
     * Deliberately catches Throwable. This runs after COMMIT, so the student's
     * completion is already recorded by the time it is reached; letting a
     * third-party hook's error escape would turn a successful completion into a
     * 500 and invite the student to do the lesson again.
     */
    private static function mirrorToLearnDash(int $userId, int $lessonId, int $courseId): bool
    {
        $result = self::tellLearnDash($userId, $lessonId, $courseId);

        if ($result['ok']) {
            return true;
        }

        // Absent is not a failure. Once LearnDash is switched off, logging
        // every completion as unmirrored would bury the real divergences under
        // one row per lesson anybody finishes.
        if ($result['absent']) {
            return false;
        }

        // LearnDash disagreeing is RECORDED, not obeyed. Our rule already
        // decided this completion was allowed, from data we own and will still
        // own after LearnDash is gone. A disagreement is worth seeing - it
        // usually means a course setting we have not imported, such as a
        // required quiz pass mark - but it does not overturn the decision.
        //
        // Since we no longer treat `false` as a veto, we no longer need to tell
        // a veto from a no-op: both are just "LearnDash did not record it".
        self::recordMirrorFailure($userId, $lessonId, $courseId, $result['reason']);

        return false;
    }

    /**
     * The call itself, with the reason it failed rather than just that it did.
     *
     * Separated from mirrorToLearnDash() so a retry can make the same call
     * WITHOUT recording a fresh failure: re-appending the entry being iterated
     * is how a retry loop grows its own backlog.
     *
     * `threw` separates an outage from a judgement. LearnDash returning false
     * is a decision - unfinished topics, an unpassed quiz, progression order -
     * and retrying a decision forever cannot change it. An exception is an
     * outage, and retrying that can.
     *
     * @return array{ok:bool, reason:string, threw:bool, absent:bool}
     */
    private static function tellLearnDash(int $userId, int $lessonId, int $courseId): array
    {
        if (! function_exists('learndash_process_mark_complete')) {
            return [
                'ok'     => false,
                'reason' => 'LearnDash is not installed',
                'threw'  => false,
                'absent' => true,
            ];
        }

        try {
            $done = (bool) learndash_process_mark_complete($userId, $lessonId, false, $courseId);
        } catch (Throwable $e) {
            return [
                'ok'     => false,
                'reason' => $e->getMessage(),
                'threw'  => true,
                'absent' => false,
            ];
        }

        return [
            'ok'     => $done,
            'reason' => $done ? '' : 'returned false',
            'threw'  => false,
            'absent' => false,
        ];
    }

    /**
     * Everything recorded but not yet mirrored into LearnDash.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function recordedFailures(): array
    {
        $failures = get_option(self::FAILURE_OPTION, []);

        return is_array($failures) ? array_values($failures) : [];
    }

    /**
     * Tries the failed mirrors again.
     *
     * The log existed before this did, which made it write-only: a divergence
     * could be recorded and then never acted on, which is barely better than
     * not recording it. Recoverable is only true if something can recover it.
     *
     * A completion whose turgee_progress row is no longer 'completed' is DROPPED
     * rather than retried - an admin reset or a corrected import means the
     * student is not owed a LearnDash row, and pushing one would resurrect a
     * completion the site has already decided against.
     *
     * @return array{retried:int, fixed:int, dropped:int, remaining:int}
     */
    public static function retryFailures(): array
    {
        $failures = self::recordedFailures();

        $retried = 0;
        $fixed   = 0;
        $dropped = 0;
        $keep    = [];

        foreach ($failures as $failure) {
            $userId   = (int) ($failure['user_id'] ?? 0);
            $lessonId = (int) ($failure['lesson_id'] ?? 0);
            $courseId = (int) ($failure['course_id'] ?? 0);

            if ($userId <= 0 || $lessonId <= 0 || $courseId <= 0) {
                $dropped++;
                continue;
            }

            $stepType = self::stepTypeInCourse($lessonId, $courseId);

            if ($stepType === null || ! self::isAlreadyComplete($userId, $lessonId, $courseId, $stepType)) {
                $dropped++;
                continue;
            }

            $retried++;

            // Deliberately NOT self::mirrorToLearnDash(): that records a fresh
            // failure on the way out, and re-appending the entry we are
            // currently iterating is how a retry loop grows its own backlog.
            if (self::mirrorToLearnDash($userId, $lessonId, $courseId)) {
                $fixed++;
                continue;
            }

            $keep[] = $failure;
        }

        update_option(self::FAILURE_OPTION, $keep, false);

        return [
            'retried'   => $retried,
            'fixed'     => $fixed,
            'dropped'   => $dropped,
            'remaining' => count($keep),
        ];
    }

    /**
     * Records a divergence so it can be reconciled rather than discovered.
     *
     * LearnDash falling behind is recoverable - retryFailures() fixes it.
     * LearnDash falling behind SILENTLY is not, because nobody goes looking for
     * a difference they have no reason to suspect.
     */
    private static function recordMirrorFailure(
        int $userId,
        int $lessonId,
        int $courseId,
        string $reason
    ): void {
        $failures = get_option(self::FAILURE_OPTION, []);

        if (! is_array($failures)) {
            $failures = [];
        }

        $failures[] = [
            'user_id'   => $userId,
            'lesson_id' => $lessonId,
            'course_id' => $courseId,
            'reason'    => $reason,
            'at'        => gmdate('Y-m-d H:i:s'),
        ];

        // Keep the most recent. An older failure is likelier to have been
        // reconciled already; the newest are the ones still bleeding.
        if (count($failures) > self::MAX_RECORDED_FAILURES) {
            $failures = array_slice($failures, -self::MAX_RECORDED_FAILURES);
        }

        update_option(self::FAILURE_OPTION, $failures, false);

        /**
         * Fires when a completion recorded in turgee_progress could not be mirrored
         * into LearnDash.
         *
         * @param int    $userId
         * @param int    $lessonId
         * @param int    $courseId
         * @param string $reason
         */
        do_action('turgee_completion_mirror_failed', $userId, $lessonId, $courseId, $reason);
    }

    private static function writeProgressRow(
        int $userId,
        int $lessonId,
        int $courseId,
        string $stepType
    ): void {
        global $wpdb;

        // source = 'native' is what stops the importer pruning this row. It is
        // that column's entire reason for existing, and this is the first
        // writer that could have got it wrong.
        //
        // ON DUPLICATE KEY UPDATE rather than a plain INSERT: the unique key
        // ignores status, so a row already sitting at 'in_progress' would
        // otherwise collide - the exact duplicate-key failure that broke the
        // meta import.
        $sql = $wpdb->prepare(
            'INSERT INTO %i
                (user_id, course_id, step_id, step_type, status, completed_at, source)
             VALUES (%d, %d, %d, %s, %s, %s, %s)
             ON DUPLICATE KEY UPDATE
                status = VALUES(status),
                completed_at = VALUES(completed_at),
                source = VALUES(source)',
            Tables::progress(),
            $userId,
            $courseId,
            $lessonId,
            $stepType,
            'completed',
            gmdate('Y-m-d H:i:s'),
            'native'
        );

        Writer::query($sql, sprintf(
            'completion (user %d, course %d, step %d)',
            $userId,
            $courseId,
            $lessonId
        ));
    }

    private static function isAlreadyComplete(
        int $userId,
        int $lessonId,
        int $courseId,
        string $stepType
    ): bool {
        global $wpdb;

        return (string) $wpdb->get_var($wpdb->prepare(
            'SELECT status FROM %i
              WHERE user_id = %d AND course_id = %d AND step_id = %d AND step_type = %s',
            Tables::progress(),
            $userId,
            $courseId,
            $lessonId,
            $stepType
        )) === 'completed';
    }

    /**
     * The step's type within this course, or null when it is not in it.
     *
     * Read from our own structure tables rather than from the post type,
     * because a lesson and a topic are both real steps with different types and
     * the course is what decides which. Guessing from post_type is what
     * produced the "four broken quizzes" that turned out to be topics all
     * along.
     *
     * TWO TABLES, NOT ONE. turgee_course_structure holds what hangs off the COURSE:
     * its lessons, and quizzes attached directly to it. Topics - and quizzes
     * under a lesson - live in turgee_course_structure's sibling, keyed by lesson.
     * Checking only the first table silently refuses every topic completion,
     * and the three protein topics under course 18609 are exactly that shape.
     */
    private static function stepTypeInCourse(int $stepId, int $courseId): ?string
    {
        global $wpdb;

        $type = $wpdb->get_var($wpdb->prepare(
            'SELECT item_type FROM %i
              WHERE course_id = %d AND item_id = %d
              LIMIT 1',
            Tables::courseStructure(),
            $courseId,
            $stepId
        ));

        if ($type !== null) {
            return (string) $type;
        }

        // A child step belongs to this course only if its parent lesson does.
        // Querying lesson_structure alone would accept a topic from any course
        // that happened to share the step ID.
        $type = $wpdb->get_var($wpdb->prepare(
            'SELECT ls.item_type
               FROM %i ls
               JOIN %i cs
                 ON cs.item_id = ls.lesson_id
                AND cs.course_id = %d
                AND cs.item_type = %s
              WHERE ls.item_id = %d
              LIMIT 1',
            Tables::lessonStructure(),
            Tables::courseStructure(),
            $courseId,
            'lesson',
            $stepId
        ));

        return $type === null ? null : (string) $type;
    }
}
