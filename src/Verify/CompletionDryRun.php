<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Read\CourseReader;
use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Write\CompletionRules;

/**
 * What WOULD happen if this student tapped Mark Complete, without writing.
 *
 * WHY THIS EXISTS
 *
 * The completion endpoint reports it has never written a row of any kind. That
 * single fact is consistent with two completely different worlds:
 *
 *   1. nobody has finished a lesson since the route was claimed;
 *   2. the request never reaches the handler - wrong build on the phone, a
 *      permission callback refusing, a route that does not match.
 *
 * An empty table cannot tell them apart, and waiting for traffic to decide is
 * not a diagnosis. This walks every gate the real endpoint walks, in order,
 * against a chosen student and course, and says where the request would stop.
 *
 * If it ends in "would be recorded", the server side is not the problem and the
 * search moves to the app. That is worth knowing before anyone starts reading
 * PHP that turns out to be fine.
 *
 * READ-ONLY. Every step is a read the real handler also performs; nothing here
 * writes, and the lesson is deliberately NOT completed as a side effect of
 * asking what would happen if it were.
 */
final class CompletionDryRun
{
    /**
     * @return array{
     *   lesson_id:int, lesson_title:string, steps:array<int, array{name:string, ok:bool, detail:string}>,
     *   verdict:string
     * }
     */
    public static function run(int $userId, int $courseId): array
    {
        $steps = [];

        $lessonId = self::nextLessonFor($userId, $courseId);

        if ($lessonId === 0) {
            return [
                'lesson_id'    => 0,
                'lesson_title' => '',
                'steps'        => [[
                    'name'   => 'Find a lesson to try',
                    'ok'     => false,
                    'detail' => 'This course has no incomplete lesson for that student - '
                        . 'either it is finished, or its structure has not been imported.',
                ]],
                'verdict' => 'Nothing to test.',
            ];
        }

        $steps[] = [
            'name'   => 'Find a lesson to try',
            'ok'     => true,
            'detail' => sprintf('%s (%d) - the one the app would resume to', get_the_title($lessonId), $lessonId),
        ];

        // 1. The handler resolves the course from the lesson alone, because the
        //    app sends no course.
        $resolved = CourseAccess::courseIdForStep($lessonId);

        $steps[] = [
            'name'   => 'Resolve the course from the lesson',
            'ok'     => $resolved === $courseId,
            'detail' => $resolved === null
                ? 'No course found for that lesson - the handler would answer 404.'
                : sprintf('Resolved to course %d.', $resolved)
                    . ($resolved === $courseId ? '' : ' NOT the course asked about.'),
        ];

        if ($resolved === null) {
            return self::finish($lessonId, $steps, 'Would answer 404 - lesson is in no course.');
        }

        // 2. The permission callback. This is the gate most likely to refuse
        //    silently, because a refusal never reaches the handler at all and
        //    so leaves no trace anywhere in our tables.
        $allowed = CourseAccess::userCanReadStep($userId, $lessonId);

        $steps[] = [
            'name'   => 'Permission callback (per-course access)',
            'ok'     => $allowed,
            'detail' => $allowed
                ? 'Allowed.'
                : 'REFUSED. The request would be rejected before the handler runs, '
                    . 'so nothing would be written and nothing would be logged.',
        ];

        if (! $allowed) {
            return self::finish($lessonId, $steps, 'Would answer 401/403 - no access to this course.');
        }

        // 3. The writer's own check that the step belongs to the course.
        $stepType = self::stepTypeInCourse($lessonId, $resolved);

        $steps[] = [
            'name'   => 'Step is part of the course structure',
            'ok'     => $stepType !== null,
            'detail' => $stepType === null
                ? 'NOT FOUND in turgee_course_structure or turgee_lesson_structure - the writer would refuse.'
                : sprintf('Found, as a "%s".', $stepType),
        ];

        if ($stepType === null) {
            return self::finish($lessonId, $steps, 'Would answer 500 - step is not in the course.');
        }

        // 4. Already done?
        $already = self::isAlreadyComplete($userId, $lessonId, $resolved, $stepType);

        $steps[] = [
            'name'   => 'Not already completed',
            'ok'     => ! $already,
            'detail' => $already
                ? 'Already complete - the handler would return success and write nothing.'
                : 'Not yet complete.',
        ];

        if ($already) {
            return self::finish($lessonId, $steps, 'Would answer 200, writing nothing (idempotent).');
        }

        // 5. Our rule.
        $blockers = CompletionRules::blockers($userId, $lessonId, $resolved);

        $steps[] = [
            'name'   => 'Completion rule (topics finished)',
            'ok'     => $blockers === [],
            'detail' => $blockers === []
                ? 'Nothing outstanding.'
                : 'Outstanding: ' . implode(', ', array_map(
                    static fn (array $b): string => $b['title'] . ' (' . $b['type'] . ')',
                    $blockers
                )),
        ];

        if ($blockers !== []) {
            return self::finish($lessonId, $steps, 'Would answer 409 - the rule would refuse.');
        }

        return self::finish(
            $lessonId,
            $steps,
            'WOULD BE RECORDED. Every server-side gate passes, so a request that '
                . 'arrives would write a row. If none has, the request is not arriving.'
        );
    }

    /**
     * @param array<int, array{name:string, ok:bool, detail:string}> $steps
     * @return array<string, mixed>
     */
    private static function finish(int $lessonId, array $steps, string $verdict): array
    {
        return [
            'lesson_id'    => $lessonId,
            'lesson_title' => (string) get_the_title($lessonId),
            'steps'        => $steps,
            'verdict'      => $verdict,
        ];
    }

    /**
     * The lesson the app would resume to - the same one CourseReader gives the
     * dashboard, so this tests the step a real tap would most likely hit.
     */
    private static function nextLessonFor(int $userId, int $courseId): int
    {
        $next = CourseReader::nextLesson($userId, [$courseId]);

        return (int) ($next[$courseId]['id'] ?? 0);
    }

    private static function stepTypeInCourse(int $stepId, int $courseId): ?string
    {
        global $wpdb;

        $type = $wpdb->get_var($wpdb->prepare(
            'SELECT item_type FROM %i
              WHERE course_id = %d AND item_id = %d LIMIT 1',
            Tables::courseStructure(),
            $courseId,
            $stepId
        ));

        if ($type !== null) {
            return (string) $type;
        }

        $type = $wpdb->get_var($wpdb->prepare(
            'SELECT ls.item_type
               FROM %i ls
               JOIN %i cs
                 ON cs.item_id = ls.lesson_id AND cs.course_id = %d AND cs.item_type = %s
              WHERE ls.item_id = %d LIMIT 1',
            Tables::lessonStructure(),
            Tables::courseStructure(),
            $courseId,
            'lesson',
            $stepId
        ));

        return $type === null ? null : (string) $type;
    }

    private static function isAlreadyComplete(
        int $userId,
        int $stepId,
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
            $stepId,
            $stepType
        )) === 'completed';
    }
}
