<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Accumulates time spent on a lesson or topic, one heartbeat at a time.
 *
 * A HEARTBEAT, NOT A STOPWATCH. The client (assets/time-tracking.js) sends
 * how many seconds passed since its last ping, roughly every 20 seconds,
 * only while the tab is visible and focused. Nothing here ever measures
 * "time between page load and page close" - a tab left open overnight
 * would make that number meaningless, and a heartbeat that simply stops
 * arriving costs nothing rather than costing a lie.
 *
 * CAPPED PER PING, SERVER-SIDE. The client is not trusted for the number
 * itself - a paused debugger, a suspended background tab that fires one
 * huge catch-up tick on resume, or a deliberately edited request could all
 * claim an enormous elapsed time otherwise. MAX_PING_SECONDS is a generous
 * multiple of the client's own interval, not a tight guess at it: the
 * point is to bound a single bad number, not to police normal jitter.
 */
final class TimeLog
{
    /**
     * A few multiples of the client's own ~20s interval - enough slack for
     * a slow network or a delayed timer callback, not enough for one ping
     * to claim an implausible study session.
     */
    private const MAX_PING_SECONDS = 300;

    /**
     * Whether a ping for this step was counted in the last $seconds seconds.
     *
     * One read on the (user_id, step_id) unique key. Never true for a step
     * with no time logged yet, so a first ping is always counted.
     */
    public static function pingedWithin(int $userId, int $stepId, int $seconds): bool
    {
        global $wpdb;

        $last = $wpdb->get_var($wpdb->prepare(
            'SELECT updated_at FROM %i WHERE user_id = %d AND step_id = %d',
            Tables::timeLog(),
            $userId,
            $stepId
        ));

        if (! is_string($last) || $last === '') {
            return false;
        }

        // record() stamps updated_at in UTC.
        $stamp = strtotime($last . ' UTC');

        return $stamp !== false && (time() - $stamp) < $seconds;
    }

    public static function record(int $userId, int $courseId, int $stepId, string $stepType, int $seconds): void
    {
        if ($userId <= 0 || $stepId <= 0 || $seconds <= 0) {
            return;
        }

        $seconds = min($seconds, self::MAX_PING_SECONDS);

        global $wpdb;

        $wpdb->query($wpdb->prepare(
            'INSERT INTO %i
                (user_id, course_id, step_id, step_type, seconds, updated_at)
             VALUES (%d, %d, %d, %s, %d, %s)
             ON DUPLICATE KEY UPDATE
                seconds = seconds + VALUES(seconds),
                updated_at = VALUES(updated_at)',
            Tables::timeLog(),
            $userId,
            $courseId,
            $stepId,
            $stepType,
            $seconds,
            current_time('mysql', true)
        ));
    }
}
