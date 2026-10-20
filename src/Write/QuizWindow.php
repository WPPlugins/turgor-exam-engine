<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use InvalidArgumentException;
use Turgor\LMS\Schema\Tables;

/**
 * When a quiz is open: an opening time, a closing time, either or both.
 *
 * Outside the window nobody STARTS the quiz (QuizAttempt::availability()). An
 * attempt in progress is cut off at closing time (QuizAttempt::start() stamps
 * ends_at = the earlier of start + time limit and closing time), so a live test
 * ends for everyone at the same moment and a late starter simply gets less time.
 *
 * ALL TIMES ARE UTC in the database and in every method here except the two
 * form helpers at the bottom, which convert to and from the site's timezone
 * for the quiz builder. The clock is the server's, never the student's device.
 *
 * ONE QUESTION, ONE OWNER: state() decides open / not yet / closed. The player,
 * the REST start route and start() all ask it, so none can disagree.
 *
 * `turgee_quiz_window` lets an add-on give a student or group their own window
 * (Turgor Exam Engine Pro's live-test features use it). The free plugin sets
 * one window per quiz.
 */
final class QuizWindow
{
    public const OPEN     = 'open';
    public const NOT_OPEN = 'not_open';
    public const CLOSED   = 'closed';

    private const FORMAT = 'Y-m-d H:i:s';

    /**
     * The window that applies to this student on this quiz.
     *
     * @return array{opens_at:?string, closes_at:?string}
     */
    public static function forUser(int $userId, int $quizId): array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT opens_at, closes_at FROM %i WHERE id = %d',
            Tables::quizzes(),
            $quizId
        ));

        $window = [
            'opens_at'  => $row === null || $row->opens_at === null ? null : (string) $row->opens_at,
            'closes_at' => $row === null || $row->closes_at === null ? null : (string) $row->closes_at,
        ];

        $filtered = apply_filters('turgee_quiz_window', $window, $userId, $quizId);

        return is_array($filtered)
            ? [
                'opens_at'  => isset($filtered['opens_at']) && is_string($filtered['opens_at']) ? $filtered['opens_at'] : null,
                'closes_at' => isset($filtered['closes_at']) && is_string($filtered['closes_at']) ? $filtered['closes_at'] : null,
            ]
            : $window;
    }

    /**
     * @param array{opens_at:?string, closes_at:?string} $window
     * @return string open | not_open | closed
     */
    public static function state(array $window, ?int $now = null): string
    {
        $now = $now ?? time();

        if ($window['opens_at'] !== null && $now < strtotime($window['opens_at'] . ' UTC')) {
            return self::NOT_OPEN;
        }

        if ($window['closes_at'] !== null && $now >= strtotime($window['closes_at'] . ' UTC')) {
            return self::CLOSED;
        }

        return self::OPEN;
    }

    /**
     * Save a quiz's window. Null clears that end.
     *
     * @throws InvalidArgumentException for a date that is not Y-m-d H:i:s, or a window that closes before it opens.
     */
    public static function set(int $quizId, ?string $opensAt, ?string $closesAt): void
    {
        global $wpdb;

        foreach ([$opensAt, $closesAt] as $value) {
            if ($value !== null && ! self::valid($value)) {
                throw new InvalidArgumentException('A quiz time must look like 2026-10-20 04:30:00.');
            }
        }

        if ($opensAt !== null && $closesAt !== null && strtotime($closesAt . ' UTC') <= strtotime($opensAt . ' UTC')) {
            throw new InvalidArgumentException('A quiz must close after it opens.');
        }

        // $wpdb->update() writes NULL for a null value, which is how an end is cleared.
        $wpdb->update(
            Tables::quizzes(),
            ['opens_at' => $opensAt, 'closes_at' => $closesAt],
            ['id' => $quizId],
            ['%s', '%s'],
            ['%d']
        );
    }

    /** A datetime-local value (2026-10-20T10:00) in the site's timezone, as UTC. Null if blank or not a date. */
    public static function localToUtc(string $local): ?string
    {
        $local = trim($local);

        if ($local === '') {
            return null;
        }

        $date = date_create_immutable_from_format('Y-m-d\TH:i', $local, wp_timezone());

        if ($date === false) {
            return null;
        }

        return $date->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
    }

    /** A stored UTC time as a datetime-local value in the site's timezone. */
    public static function utcToLocalInput(?string $utc): string
    {
        if ($utc === null || $utc === '' || ! self::valid($utc)) {
            return '';
        }

        $date = date_create_immutable_from_format(self::FORMAT, $utc, new \DateTimeZone('UTC'));

        return $date === false ? '' : $date->setTimezone(wp_timezone())->format('Y-m-d\TH:i');
    }

    private static function valid(string $value): bool
    {
        $date = date_create_immutable_from_format(self::FORMAT, $value, new \DateTimeZone('UTC'));

        return $date !== false && $date->format(self::FORMAT) === $value;
    }
}
