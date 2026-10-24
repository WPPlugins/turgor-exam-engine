<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * When a student may see their marked paper with the answer key.
 *
 * The review is the only response that carries the key. Showing it the moment
 * an attempt is submitted is right for practice, and wrong for an exam that
 * can be retaken or that others are still sitting: the first attempt becomes
 * the answers to the second. So this decides, per quiz with a site-wide
 * default, when the review opens.
 *
 *   always        straight after submitting (the default, and how it has
 *                 always behaved)
 *   attempts_used once the student has no attempts left; with unlimited
 *                 attempts that is never
 *   after_close   once the quiz's closing time has passed; a quiz with no
 *                 closing time uses attempts_used instead
 *   never         not at all - the score and counts are still shown
 *
 * Marks, counts and the pass or fail result are not part of this; only the
 * per-question review is.
 */
final class ReviewPolicy
{
    public const OPTION = 'turgee_review_policy';

    public const ALWAYS        = 'always';
    public const ATTEMPTS_USED = 'attempts_used';
    public const AFTER_CLOSE   = 'after_close';
    public const NEVER         = 'never';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::ALWAYS, self::ATTEMPTS_USED, self::AFTER_CLOSE, self::NEVER];
    }

    /** @return array<string, string> policy => label */
    public static function labels(): array
    {
        return [
            self::ALWAYS        => __('Straight after submitting', 'turgor-exam-engine'),
            self::ATTEMPTS_USED => __('Only when the student has no attempts left', 'turgor-exam-engine'),
            self::AFTER_CLOSE   => __('Only after the quiz closes (or no attempts left, if it has no closing time)', 'turgor-exam-engine'),
            self::NEVER         => __('Never - show the score only', 'turgor-exam-engine'),
        ];
    }

    public static function siteDefault(): string
    {
        $value = get_option(self::OPTION, self::ALWAYS);

        return is_string($value) && in_array($value, self::all(), true) ? $value : self::ALWAYS;
    }

    public static function setSiteDefault(string $policy): void
    {
        update_option(self::OPTION, in_array($policy, self::all(), true) ? $policy : self::ALWAYS, false);
    }

    /** The quiz's own policy, or null when it follows the site default. */
    public static function own(int $quizId): ?string
    {
        global $wpdb;

        $value = $wpdb->get_var($wpdb->prepare(
            'SELECT review_policy FROM %i WHERE id = %d',
            Tables::quizzes(),
            $quizId
        ));

        return is_string($value) && in_array($value, self::all(), true) ? $value : null;
    }

    /** Pass null to follow the site default. */
    public static function setOwn(int $quizId, ?string $policy): void
    {
        global $wpdb;

        $wpdb->update(
            Tables::quizzes(),
            ['review_policy' => $policy !== null && in_array($policy, self::all(), true) ? $policy : null],
            ['id' => $quizId]
        );
    }

    public static function forQuiz(int $quizId): string
    {
        return self::own($quizId) ?? self::siteDefault();
    }

    /**
     * May the owner of this attempt see its review now?
     */
    public static function allowed(int $attemptId): bool
    {
        global $wpdb;

        $attempt = $wpdb->get_row($wpdb->prepare(
            'SELECT user_id, quiz_id FROM %i WHERE id = %d',
            Tables::attempts(),
            $attemptId
        ));

        if ($attempt === null) {
            return false;
        }

        $userId = (int) $attempt->user_id;
        $quizId = (int) $attempt->quiz_id;
        $policy = self::forQuiz($quizId);

        // Someone who runs the site checks their own quiz; the policy is for students.
        if (user_can($userId, 'manage_options')) {
            $policy = self::ALWAYS;
        }

        if ($policy === self::ALWAYS) {
            $allowed = true;
        } elseif ($policy === self::NEVER) {
            $allowed = false;
        } else {
            $availability = QuizAttempt::availability($userId, $quizId);
            $spent        = $availability['max'] !== null && $availability['used'] >= $availability['max'];

            if ($policy === self::AFTER_CLOSE && $availability['closes_at'] !== null) {
                $allowed = $availability['window'] === QuizWindow::CLOSED;
            } else {
                $allowed = $spent;
            }
        }

        /**
         * Filters whether a student may see the review of an attempt.
         *
         * @param bool   $allowed   The policy's answer.
         * @param int    $attemptId The attempt.
         * @param int    $quizId    The quiz.
         * @param string $policy    The policy in force.
         */
        return (bool) apply_filters('turgee_review_allowed', $allowed, $attemptId, $quizId, $policy);
    }
}
