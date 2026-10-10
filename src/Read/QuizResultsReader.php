<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * One student's own quiz percentages - the figures behind
 * QuizResultsPage's chart.
 *
 * NOT THE SAME QUESTION CourseReport::forCourse() ANSWERS. That reads
 * every student's percentages on ONE course, for a teacher deciding
 * whether a class understood the material. This reads ONE student's
 * percentages across every quiz they have sat, for that student deciding
 * whether they personally are ready - same DashboardReader::distribution()
 * bucketing underneath, a different question above it.
 *
 * GRADED ATTEMPTS ONLY. An attempt still 'in_progress' has no percentage
 * to bucket yet - QuizAttempt::submit() is what turns 'in_progress' into
 * 'graded', and max_score is only ever set at that point.
 */
final class QuizResultsReader
{
    /**
     * @return float[] One entry per graded attempt, most recent first.
     */
    public static function percentages(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        global $wpdb;

        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT CASE WHEN max_score > 0 THEN (score / max_score) * 100 ELSE NULL END
               FROM %i"
            . "
              WHERE user_id = %d AND status = 'graded' AND max_score > 0
              ORDER BY submitted_at DESC",
            Tables::attempts(),
            $userId
        ));

        return array_map('floatval', $rows);
    }
}
