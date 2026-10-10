<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Marks (or unmarks) one lesson as a free preview within one course.
 *
 * WHY (course_id, lesson_id) AND NOT lesson_id ALONE
 *
 * See turgee_lesson_samples' own schema docblock: a lesson shared between two
 * courses may be a sample in one and paid content in the other, the same
 * distinction CourseAccess::courseIdsForStep() already has to make for
 * ordinary access.
 */
final class LessonSamples
{
    public static function set(int $courseId, int $lessonId, bool $isSample, bool $requiresLogin): void
    {
        global $wpdb;

        if (! $isSample) {
            $wpdb->delete(
                Tables::lessonSamples(),
                ['course_id' => $courseId, 'lesson_id' => $lessonId],
                ['%d', '%d']
            );

            return;
        }

        $id = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE course_id = %d AND lesson_id = %d',
            Tables::lessonSamples(),
            $courseId,
            $lessonId
        ));

        if ($id > 0) {
            $wpdb->update(
                Tables::lessonSamples(),
                ['requires_login' => $requiresLogin ? 1 : 0],
                ['id' => $id],
                ['%d'],
                ['%d']
            );

            return;
        }

        $wpdb->insert(
            Tables::lessonSamples(),
            [
                'course_id'      => $courseId,
                'lesson_id'      => $lessonId,
                'requires_login' => $requiresLogin ? 1 : 0,
            ],
            ['%d', '%d', '%d']
        );
    }
}
