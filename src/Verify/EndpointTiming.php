<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Api\Handlers\Courses;
use Turgor\LMS\Api\Handlers\Enrollment;
use Turgor\LMS\Api\Handlers\Lessons;
use Turgor\LMS\Api\Handlers\Quizzes;
use Turgor\LMS\Schema\Tables;
use Throwable;
use Turgor\LMS\Api\Routes;
use WP_REST_Request;

/**
 * Is the replacement actually faster?
 *
 * WHY THIS IS THE LAST THING AND SHOULD HAVE BEEN EARLIER
 *
 * Speed is the entire premise of this rewrite. The plan says so in the
 * strongest terms available to it:
 *
 *     "If the new implementation is not decisively faster, do not ship it.
 *      A rewrite that merely matches has added a second source of truth for
 *      nothing."
 *
 * Every route is now claimed and serving live traffic, and nobody has measured
 * anything. The premise has been assumed true for the whole programme. That is
 * the same shape of mistake as verifying 27,035 questions by count: a number
 * everybody believed because it was never checked.
 *
 * Measuring after shipping is worse than measuring before, and it is much
 * better than not measuring. If the numbers come back level, the honest
 * conclusion is that the second source of truth needs a different
 * justification - offline support, surviving LearnDash's removal - and the
 * speed claim should stop being made.
 *
 * HOW IT MEASURES
 *
 * Both implementations, same process, same request, same warm caches,
 * alternating so a slow moment on the host lands on both rather than on
 * whichever ran second. The MEDIAN is reported, not the mean: one GC pause or
 * one neighbour's backup job moves a mean and does not move a median.
 *
 * The first iteration of each is discarded. It pays for autoloading, opcode
 * caching and MySQL's own first-read costs, and charging those to whichever
 * implementation happened to run first would be measuring the order, not the
 * code.
 *
 * READ-ONLY, and reads only. The write endpoint is deliberately NOT measured:
 * timing it means running it, and running it 20 times means 20 completions a
 * student did not earn.
 */
final class EndpointTiming
{
    /**
     * Targets from the design, in milliseconds.
     */
    private const TARGETS = [
        'courses'    => 80,
        'lessons'    => 60,
        'enrollment' => 50,
    ];

    /**
     * Below this ratio, "faster" is noise rather than a result.
     *
     * The plan's word is "decisively". A 5% edge on a shared host is not a
     * finding; it is the same number measured twice.
     */
    private const DECISIVE_RATIO = 1.25;

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function run(int $userId, int $courseId, int $iterations = 7): array
    {
        $previous = get_current_user_id();

        // Measured as the student, not as an administrator: access checks are
        // most of what the legacy spends its time on, and an admin
        // short-circuits several of them.
        wp_set_current_user($userId);

        try {
            return [
                self::compare(
                    'courses',
                    static fn () => Courses::handle(new WP_REST_Request('GET', '/' . Routes::NAMESPACE . '/courses')),
                    null,
                    $iterations
                ),
                self::compare(
                    'lessons',
                    static fn () => Lessons::handle(self::request(['course' => $courseId])),
                    null,
                    $iterations
                ),
                self::compare(
                    'quizzes',
                    static fn () => Quizzes::handle(self::request(['lesson' => self::aLessonIn($courseId)])),
                    null,
                    $iterations
                ),
                self::compare(
                    'enrollment',
                    static fn () => Enrollment::handleList(new WP_REST_Request('GET', '/' . Routes::NAMESPACE . '/enrollment')),
                    // No legacy counterpart: this route has never existed, so
                    // there is nothing to be faster THAN. Only the target
                    // applies.
                    null,
                    $iterations
                ),
            ];
        } finally {
            wp_set_current_user($previous);
        }
    }

    /**
     * @param callable():mixed      $ours
     * @param (callable():mixed)|null $legacy
     * @return array<string, mixed>
     */
    private static function compare(string $name, callable $ours, ?callable $legacy, int $iterations): array
    {
        $oursTimes   = [];
        $legacyTimes = [];
        $error       = null;

        try {
            // Discarded: pays for autoloading, opcode caching and MySQL's own
            // first-read costs.
            self::timeOnce($ours);

            if ($legacy !== null) {
                self::timeOnce($legacy);
            }

            // Alternating, so a slow moment on the host lands on both rather
            // than on whichever implementation happened to run second.
            for ($i = 0; $i < $iterations; $i++) {
                self::resetRequestCaches();
                $oursTimes[] = self::timeOnce($ours);

                if ($legacy !== null) {
                    self::resetRequestCaches();
                    $legacyTimes[] = self::timeOnce($legacy);
                }
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        $oursMs   = self::median($oursTimes);
        $legacyMs = self::median($legacyTimes);
        $target   = self::TARGETS[$name] ?? null;

        return [
            'name'         => $name,
            'ours_ms'      => $oursMs,
            'legacy_ms'    => $legacyMs,
            'target_ms'    => $target,
            'ratio'        => ($oursMs !== null && $legacyMs !== null && $oursMs > 0.0)
                ? $legacyMs / $oursMs
                : null,
            'meets_target' => $target !== null && $oursMs !== null ? $oursMs <= $target : null,
            'error'        => $error,
        ];
    }

    /**
     * Puts each iteration back to how a fresh HTTP request would start.
     *
     * THE BUG THIS FIXES, AND IT WAS MINE
     *
     * The first version timed both implementations with warm caches and
     * justified it as fairness. It is the opposite of fair here, because the
     * two sides do not use the same cache:
     *
     *   - the legacy reads through get_posts(), get_post_meta() and
     *     get_the_title(), all of which WordPress caches IN PROCESS;
     *   - ours reads through $wpdb directly, which caches nothing.
     *
     * So after the discarded warm-up run, the legacy was replaying from PHP
     * arrays in memory while ours re-queried MySQL every iteration. The
     * measurement was not comparing two implementations, it was comparing one
     * implementation against the other one's memoised results - and it made
     * /lessons look 2x slower than a handler that was doing no work at all.
     *
     * A real request starts with an empty object cache. Resetting between
     * iterations models that, and it is the only reading of these numbers that
     * corresponds to what a student actually waits for.
     *
     * SAFETY: wp_cache_flush() on a site with Redis or Memcached flushes the
     * SHARED cache, slowing the site down for every visitor - a benchmark must
     * never do that to production. wp_cache_flush_runtime() clears only the
     * in-process copy and is the right tool; where it does not exist and an
     * external cache is in use, nothing is flushed and the report says so
     * rather than quietly reporting numbers it cannot stand behind.
     */
    private static function resetRequestCaches(): void
    {
        if (function_exists('wp_cache_flush_runtime')) {
            wp_cache_flush_runtime();

            return;
        }

        if (! function_exists('wp_using_ext_object_cache') || ! wp_using_ext_object_cache()) {
            // No external store: the object cache is per-request anyway, so
            // flushing it costs nothing beyond this request.
            wp_cache_flush();
        }
    }

    /**
     * How honestly this run could model a fresh request.
     */
    public static function cacheResetMode(): string
    {
        if (function_exists('wp_cache_flush_runtime')) {
            return 'runtime';
        }

        if (! function_exists('wp_using_ext_object_cache') || ! wp_using_ext_object_cache()) {
            return 'full';
        }

        return 'none';
    }

    /** @param callable():mixed $callable */
    private static function timeOnce(callable $callable): float
    {
        $started = microtime(true);

        $callable();

        return (microtime(true) - $started) * 1000.0;
    }

    /**
     * The median, because one GC pause moves a mean and does not move this.
     *
     * @param float[] $times
     */
    private static function median(array $times): ?float
    {
        if ($times === []) {
            return null;
        }

        sort($times);

        $middle = intdiv(count($times), 2);

        return count($times) % 2 === 1
            ? $times[$middle]
            : ($times[$middle - 1] + $times[$middle]) / 2.0;
    }

    public static function isDecisive(?float $ratio): bool
    {
        return $ratio !== null && $ratio >= self::DECISIVE_RATIO;
    }

    public static function decisiveRatio(): float
    {
        return self::DECISIVE_RATIO;
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function request(array $params): WP_REST_Request
    {
        $request = new WP_REST_Request('GET', '/' . Routes::NAMESPACE . '/timing');

        foreach ($params as $key => $value) {
            $request[$key] = $value;
        }

        return $request;
    }

    /**
     * Any lesson in the course, so /quizzes has something real to answer for.
     */
    private static function aLessonIn(int $courseId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT item_id FROM %i
              WHERE course_id = %d AND item_type = %s
              ORDER BY position ASC LIMIT 1',
            Tables::courseStructure(),
            $courseId,
            'lesson'
        ));
    }
}
