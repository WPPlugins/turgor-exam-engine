<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Api\Legacy;
use Turgor\LMS\Read\DashboardReader;
use WP_Error;

/**
 * The new dashboard against the old one, for one real student.
 *
 * WHY THIS EXISTS EVEN THOUGH THE ROUTE IS ALREADY SWITCHED
 *
 * DashboardReader is verified against the test suite and its inputs are
 * verified against LearnDash - all 132 attempts, paired exactly, no difference
 * that is ours. What has never happened is anyone looking at the two PAYLOADS
 * side by side for a real account.
 *
 * That gap is exactly the one the attempt work kept falling into. The question
 * bank was verified by count and needed a content check. The attempt import was
 * verified by count and needed a fidelity check. Both times the counts were
 * right and something underneath them was not, and both times the only reason
 * it could be settled was that LearnDash was still there to be asked.
 *
 * It is still there. This is the last chance to ask it about the dashboard.
 *
 * WHAT A DIFFERENCE MEANS HERE - AND IT IS NOT ALWAYS A DEFECT
 *
 * Several differences are intended, and they are labelled rather than counted
 * as faults:
 *
 *   my_courses    now the set CourseAccess returns, not
 *                 learndash_user_get_enrolled_courses(). Course 33730 has five
 *                 students with progress and no enrolment rows, so the two
 *                 lists genuinely differ. This was the scheduled change.
 *   percentage    sixteen attempts differ because LearnDash divides by a
 *                 denominator smaller than its own paper - `of 0` on a
 *                 45-question test. Ours is the correct one.
 *   quiz_title    89 quizzes exist only as pro-quiz masters, and the legacy
 *                 shows an empty string for them.
 *   attempt_id    the "ld_" prefix is deliberately never produced.
 *
 * So the output separates EXPECTED from UNEXPLAINED. A tool that reported
 * thirty differences with no way to tell which mattered would be read once and
 * then ignored, which is worse than not writing it.
 *
 * READ-ONLY. It writes nothing, and it calls the app-facing
 * get_user_summary() rather than get_website_summary() - the same one the route
 * used to serve.
 */
final class DashboardComparison
{
    /**
     * Keys where a difference is expected, with the reason.
     */
    private const EXPECTED = [
        'my_courses'    => 'the course SET is now ours - this was the scheduled change',
        'series'        => 'percentages differ where LearnDash divides by an impossible denominator',
        'average_score' => 'follows the percentages above',
        'best_score'    => 'follows the percentages above',
    ];

    /**
     * @return array{
     *   available:bool, user_id:int, reason:string,
     *   scalars:array<int, array{key:string, ours:string, theirs:string, expected:bool, note:string}>,
     *   counts:array<int, array{key:string, ours:int, theirs:int}>,
     *   missing_keys:string[], extra_keys:string[],
     *   unexplained:int
     * }
     */
    public static function run(int $userId): array
    {
        $result = [
            'available'    => false,
            'user_id'      => $userId,
            'reason'       => '',
            'scalars'      => [],
            'counts'       => [],
            'missing_keys' => [],
            'extra_keys'   => [],
            'courses_lost'   => [],
            'courses_gained' => [],
            'attempt_diffs'  => [],
            'legacy_seconds' => 0.0,
            'unexplained'  => 0,
        ];

        // The legacy is the expensive half by a wide margin: it scans every
        // `_sfwd-quizzes` row on the site, unserializes each one, and then runs
        // a query per attempt for the topic breakdown. On a student with a lot
        // of history that is where an admin request runs out of time or memory,
        // and the symptom is a blank page rather than an error - so how long it
        // took is worth reporting even when it succeeds.
        $started = microtime(true);

        try {
            $theirs = Legacy::dashboardSummary($userId);
        } catch (\Throwable $e) {
            $result['reason'] = 'The legacy dashboard threw: ' . $e->getMessage();

            return $result;
        }

        $result['legacy_seconds'] = round(microtime(true) - $started, 2);

        if ($theirs instanceof WP_Error) {
            $result['reason'] = $theirs->get_error_message()
                . ' Once it is gone this comparison can never be run again.';

            return $result;
        }

        $result['available'] = true;

        $ours = DashboardReader::summary($userId);

        // A key the app reads and we no longer send is the one failure mode
        // that breaks installed builds outright, so it is checked first and
        // reported separately from any value difference.
        $result['missing_keys'] = array_values(array_diff(array_keys($theirs), array_keys($ours)));
        $result['extra_keys']   = array_values(array_diff(array_keys($ours), array_keys($theirs)));

        foreach (['total_tests', 'average_score', 'best_score', 'total_time', 'shop_url'] as $key) {
            self::compareScalar($result, $key, $ours[$key] ?? null, $theirs[$key] ?? null);
        }

        foreach (['quiz_streak', 'activity_streak'] as $key) {
            foreach (['current', 'longest'] as $part) {
                self::compareScalar(
                    $result,
                    $key . '.' . $part,
                    $ours[$key][$part] ?? null,
                    $theirs[$key][$part] ?? null
                );
            }
        }

        $result['courses_lost']   = self::courseDiff($theirs, $ours);
        $result['courses_gained'] = self::courseDiff($ours, $theirs);
        $result['attempt_diffs']  = self::attemptDiffs($ours, $theirs);

        $result['counts'] = [
            ['key' => 'my_courses',   'ours' => count((array) ($ours['my_courses'] ?? [])),   'theirs' => count((array) ($theirs['my_courses'] ?? []))],
            ['key' => 'series',       'ours' => count((array) ($ours['series'] ?? [])),       'theirs' => count((array) ($theirs['series'] ?? []))],
            ['key' => 'activity_map', 'ours' => count((array) ($ours['activity_map'] ?? [])), 'theirs' => count((array) ($theirs['activity_map'] ?? []))],
            ['key' => 'attempts',     'ours' => self::attemptCount($ours),                    'theirs' => self::attemptCount($theirs)],
        ];

        return $result;
    }

    /**
     * @param array<string, mixed> $result
     * @param mixed                $ours
     * @param mixed                $theirs
     */
    private static function compareScalar(array &$result, string $key, $ours, $theirs): void
    {
        if (! is_scalar($ours) || ! is_scalar($theirs)) {
            return;
        }

        // Rounding is not a difference. Both sides round to one decimal and a
        // float comparison would report arithmetic as a defect, burying the
        // real ones - the same trap the attempt check had to be taught.
        if (is_numeric($ours) && is_numeric($theirs)) {
            if (abs((float) $ours - (float) $theirs) < 0.05) {
                return;
            }
        } elseif ((string) $ours === (string) $theirs) {
            return;
        }

        $root     = strtok($key, '.');
        $expected = isset(self::EXPECTED[$root]);

        if (! $expected) {
            $result['unexplained']++;
        }

        $result['scalars'][] = [
            'key'      => $key,
            'ours'     => (string) $ours,
            'theirs'   => (string) $theirs,
            'expected' => $expected,
            'note'     => $expected ? self::EXPECTED[$root] : '',
        ];
    }

    /**
     * Courses in the first payload and not the second.
     *
     * The direction matters and a size difference hides it. `my_courses` being
     * SMALLER means a student opens the dashboard and finds courses gone,
     * which is a different event from gaining one - and it is the direction
     * course 33730 threatens, where five students have progress and no
     * enrolment row for CourseAccess to find.
     *
     * @param array<string, mixed> $from
     * @param array<string, mixed> $notIn
     * @return array<int, array{course_id:int, title:string}>
     */
    private static function courseDiff(array $from, array $notIn): array
    {
        $other = [];

        foreach ((array) ($notIn['my_courses'] ?? []) as $course) {
            if (is_array($course) && isset($course['course_id'])) {
                $other[(int) $course['course_id']] = true;
            }
        }

        $only = [];

        foreach ((array) ($from['my_courses'] ?? []) as $course) {
            if (! is_array($course) || ! isset($course['course_id'])) {
                continue;
            }

            $courseId = (int) $course['course_id'];

            if (isset($other[$courseId])) {
                continue;
            }

            $only[] = [
                'course_id' => $courseId,
                'title'     => (string) ($course['title'] ?? get_the_title($courseId)),
            ];
        }

        return $only;
    }

    /**
     * Per-attempt differences, paired on (quiz, date).
     *
     * An aggregate that is ten seconds out says something is wrong and gives
     * no way to find it. Both payloads carry the same attempts with the same
     * quiz ids and dates, so pairing them is cheap - and a per-attempt
     * comparison is a stronger check than the totals, because two errors in
     * opposite directions cancel in a sum and cannot cancel here.
     *
     * @param array<string, mixed> $ours
     * @param array<string, mixed> $theirs
     * @return array<int, array{quiz:string, date:string, field:string, ours:string, theirs:string}>
     */
    private static function attemptDiffs(array $ours, array $theirs): array
    {
        $mine   = self::flattenAttempts($ours);
        $legacy = self::flattenAttempts($theirs);

        $diffs = [];

        foreach ($legacy as $key => $their) {
            $our = $mine[$key] ?? null;

            if ($our === null) {
                $diffs[] = [
                    'quiz'   => (string) ($their['quiz_title'] ?? $their['quiz_id'] ?? '?'),
                    'date'   => (string) ($their['date'] ?? '?'),
                    'field'  => 'attempt',
                    'ours'   => '(absent)',
                    'theirs' => 'present',
                ];

                continue;
            }

            foreach (['timespent', 'correct', 'incorrect', 'skipped'] as $field) {
                if (! isset($our[$field], $their[$field])) {
                    continue;
                }

                if ((string) $our[$field] === (string) $their[$field]) {
                    continue;
                }

                $diffs[] = [
                    'quiz'   => (string) ($their['quiz_title'] ?? $their['quiz_id'] ?? '?'),
                    'date'   => (string) ($their['date'] ?? '?'),
                    'field'  => $field,
                    'ours'   => (string) $our[$field],
                    'theirs' => (string) $their[$field],
                ];
            }
        }

        return $diffs;
    }

    /**
     * @param array<string, mixed> $summary
     * @return array<string, array<string, mixed>>
     */
    private static function flattenAttempts(array $summary): array
    {
        $flat = [];

        foreach ((array) ($summary['series'] ?? []) as $series) {
            foreach ((array) ($series['attempts'] ?? []) as $attempt) {
                if (! is_array($attempt)) {
                    continue;
                }

                $key = ($attempt['quiz_id'] ?? '?') . '|' . ($attempt['date'] ?? '?');

                // A student can sit the same quiz twice in one day. Keyed
                // with an occurrence suffix so the second one is compared
                // against the second one rather than overwriting the first.
                $occurrence = 0;

                while (isset($flat[$key . '#' . $occurrence])) {
                    $occurrence++;
                }

                $flat[$key . '#' . $occurrence] = $attempt;
            }
        }

        return $flat;
    }

    /**
     * @param array<string, mixed> $summary
     */
    private static function attemptCount(array $summary): int
    {
        $total = 0;

        foreach ((array) ($summary['series'] ?? []) as $series) {
            $total += count((array) ($series['attempts'] ?? []));
        }

        return $total;
    }
}
