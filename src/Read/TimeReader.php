<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * How long a student has spent - by lesson/topic (turgee_time_log) and by quiz
 * (turgee_attempts.time_spent_seconds, captured since schema 1.8.0 and already
 * used by DashboardReader's own totals). Two sources because they were
 * built at different times for different reasons, not because the question
 * is different - a course total here is simply both added together.
 */
final class TimeReader
{
    public static function forStep(int $userId, int $stepId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT seconds FROM %i WHERE user_id = %d AND step_id = %d',
            Tables::timeLog(),
            $userId,
            $stepId
        ));
    }

    /**
     * Lesson + topic time only. Add courseQuizSeconds() for the whole
     * course, same split TimeSpent's own render keeps visible rather than
     * quietly summing the two into one figure a student cannot make sense
     * of against what a lesson page or a quiz result shows separately.
     */
    public static function courseStepSeconds(int $userId, int $courseId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COALESCE(SUM(seconds), 0) FROM %i WHERE user_id = %d AND course_id = %d',
            Tables::timeLog(),
            $userId,
            $courseId
        ));
    }

    /**
     * turgee_attempts.course_id is already denormalised onto every attempt row,
     * so this is one indexed SUM - no need to resolve which quizzes belong
     * to the course first.
     */
    public static function courseQuizSeconds(int $userId, int $courseId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COALESCE(SUM(time_spent_seconds), 0) FROM %i
              WHERE user_id = %d AND course_id = %d',
            Tables::attempts(),
            $userId,
            $courseId
        ));
    }
}
