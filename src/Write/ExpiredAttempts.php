<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Closes timed attempts whose student never pressed Submit.
 *
 * THE DEADLINE STOPPED THE ANSWERS, AND NOTHING STOPPED THE ATTEMPT
 *
 * QuizAttempt::saveAnswer() refuses once `ends_at` has passed, and the player
 * submits by itself when its own clock runs out. But the player is a browser
 * tab: closed, asleep or offline at the moment that matters, it submits
 * nothing, and the attempt stayed "in progress" for good - no score for the
 * student, a row on the Results screen that never finishes, and a live test
 * whose marks are incomplete until every last student comes back.
 *
 * So once an hour the attempts that ran out are submitted here, exactly as the
 * student's own Submit would have: QuizAttempt::submit() grades what was
 * recorded and fires the same 'turgee_quiz_graded'.
 *
 * A GRACE PERIOD first, so the player's own submit - the normal case - always
 * gets there before this does, and a request already on its way is not raced.
 *
 * Only attempts WITH a deadline. An untimed attempt has no moment at which it
 * is over, and closing one would take a paper away from somebody still
 * writing it.
 *
 * WP-Cron runs when the site is visited, so "once an hour" means "at the first
 * visit after the hour". That is enough: nothing here is urgent to the minute.
 */
final class ExpiredAttempts
{
    public const HOOK = 'turgee_close_expired_attempts';

    /** How long after the deadline an attempt is left for its own player to submit. */
    public const GRACE_SECONDS = 5 * MINUTE_IN_SECONDS;

    /** Attempts closed in one run, so a backlog cannot run a request out of time. */
    private const BATCH = 200;

    public static function boot(): void
    {
        add_action('init', [self::class, 'schedule']);
        add_action(self::HOOK, [self::class, 'close']);
    }

    public static function schedule(): void
    {
        if (wp_next_scheduled(self::HOOK) === false) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::HOOK);
        }
    }

    /** For deactivation: an event left behind would fire into nothing. */
    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    /**
     * Submits every attempt whose deadline passed more than the grace period
     * ago, oldest first.
     *
     * @return int How many attempts were closed.
     */
    public static function close(int $limit = self::BATCH): int
    {
        global $wpdb;

        $ids = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM %i
              WHERE status = 'in_progress'
                AND ends_at IS NOT NULL
                AND ends_at < %s
              ORDER BY id ASC
              LIMIT %d",
            Tables::attempts(),
            gmdate('Y-m-d H:i:s', time() - self::GRACE_SECONDS),
            max(1, $limit)
        ));

        $closed = 0;

        foreach ($ids as $id) {
            try {
                $result = QuizAttempt::submit((int) $id);
            } catch (\Throwable $e) {
                // submit() rolled back; the attempt is still open and the
                // next run tries it again. One bad paper must not stop the
                // rest from being closed.
                continue;
            }

            // already_graded: the student's own submit arrived first.
            if ($result !== null && empty($result['already_graded'])) {
                $closed++;
            }
        }

        return $closed;
    }
}
