<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Does turgee_course_progress_cache agree with LearnDash about how far each
 * student has got?
 *
 * WHY THIS IS THE ONE WORTH CHECKING HARDEST
 *
 * `percentage` is the most student-visible number in the whole migration. It is
 * on the course list, the dashboard, and the continue-learning tile. A quiz that
 * moves between lessons is a support ticket; a progress bar that drops from 60%
 * to 40% overnight is every student at once.
 *
 * It is also the number two endpoints already disagree about. `/courses` divides
 * completed STEPS by total LESSONS and does not cap, so a student on a course
 * with topics can be shown 111%. `lb-dashboard/v1/summary` calls
 * learndash_course_progress(), which counts steps and caps correctly. The
 * dashboard is the honest one, and it is what this compares against - if the
 * cache matches it, serving my_courses from the cache changes nothing, and the
 * uncapped figure on /courses can be fixed separately as the product decision it
 * is.
 *
 * TOTALS, NOT SAMPLE SIZES
 *
 * Written with that rule from the start, because QuizSourceComparison shipped
 * summing its truncated samples and reported 29 where the answer was 179.
 *
 * READ-ONLY. It writes nothing.
 */
final class ProgressComparison
{
    /**
     * @return array{
     *   compared:int, agree:int,
     *   percent_differs:int, completed_differs:int, total_differs:int,
     *   disagreements:int, unavailable:bool,
     *   rows:array<int, array{user_id:int, course_id:int, course_title:string,
     *     ours_percent:int, theirs_percent:int,
     *     ours_completed:int, theirs_completed:int,
     *     ours_total:int, theirs_total:int}>
     * }
     */
    public static function compare(int $sampleLimit = 30): array
    {
        global $wpdb;

        if (! function_exists('learndash_course_progress')) {
            return [
                'compared'          => 0,
                'agree'             => 0,
                'percent_differs'   => 0,
                'completed_differs' => 0,
                'total_differs'     => 0,
                'disagreements'     => 0,
                'unavailable'       => true,
                'rows'              => [],
                'app_differs'       => 0,
                'app_over_hundred'  => 0,
                'app_rows'          => [],
            ];
        }

        // Lessons per course, for the figure /courses actually shows today.
        $lessonCounts = [];

        foreach ((array) $wpdb->get_results($wpdb->prepare(
            'SELECT course_id, COUNT(*) AS lessons FROM %i
              WHERE item_type = %s GROUP BY course_id',
            Tables::courseStructure(),
            'lesson'
        )) as $countRow) {
            $lessonCounts[(int) $countRow->course_id] = (int) $countRow->lessons;
        }

        $cached = (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT user_id, course_id, percent, completed_steps, total_steps
               FROM %i
              ORDER BY course_id ASC, user_id ASC',
                Tables::progressCache()
            )
        );

        $compared         = 0;
        $agree            = 0;
        $percentDiffers   = 0;
        $completedDiffers = 0;
        $totalDiffers     = 0;
        $appDiffers       = 0;
        $appOverHundred   = 0;
        $rows             = [];
        $appRows          = [];

        foreach ($cached as $row) {
            $userId   = (int) $row->user_id;
            $courseId = (int) $row->course_id;

            $theirs = learndash_course_progress([
                'user_id'   => $userId,
                'course_id' => $courseId,
                'array'     => true,
            ]);

            if (! is_array($theirs)) {
                continue;
            }

            $compared++;

            $oursPercent   = (int) $row->percent;
            $oursCompleted = (int) $row->completed_steps;
            $oursTotal     = (int) $row->total_steps;

            $theirsPercent   = (int) ($theirs['percentage'] ?? 0);
            $theirsCompleted = (int) ($theirs['completed'] ?? 0);
            $theirsTotal     = (int) ($theirs['total'] ?? 0);

            // What GET /courses shows this student TODAY: completed STEPS
            // divided by total LESSONS, uncapped. Two different units and no
            // clamp, which is why a student on a course with topics can be
            // shown 111%. Reproduced exactly rather than described, so the
            // before/after is a fact and not an argument.
            $lessons    = $lessonCounts[$courseId] ?? 0;
            $appPercent = $lessons > 0 ? (int) round(($theirsCompleted / $lessons) * 100) : 0;

            if ($appPercent !== $oursPercent) {
                $appDiffers++;
            }

            if ($appPercent > 100) {
                $appOverHundred++;
            }

            $percentOff   = $oursPercent !== $theirsPercent;
            $completedOff = $oursCompleted !== $theirsCompleted;
            $totalOff     = $oursTotal !== $theirsTotal;

            if (! $percentOff && ! $completedOff && ! $totalOff) {
                $agree++;

                // Agreeing with LearnDash is not the same as agreeing with
                // what the app renders. A row can match the dashboard exactly
                // and still change on the course list, because /courses uses a
                // different formula from both.
                if ($appPercent !== $oursPercent && count($appRows) < $sampleLimit) {
                    $appRows[] = [
                        'user_id'      => $userId,
                        'course_id'    => $courseId,
                        'course_title' => (string) get_the_title($courseId),
                        'app_percent'  => $appPercent,
                        'ours_percent' => $oursPercent,
                    ];
                }

                continue;
            }

            // Counted before any slicing.
            $percentDiffers   += $percentOff ? 1 : 0;
            $completedDiffers += $completedOff ? 1 : 0;
            $totalDiffers     += $totalOff ? 1 : 0;

            if (count($rows) < $sampleLimit) {
                $rows[] = [
                    'user_id'         => $userId,
                    'course_id'       => $courseId,
                    'course_title'    => (string) get_the_title($courseId),
                    'ours_percent'    => $oursPercent,
                    'theirs_percent'  => $theirsPercent,
                    'ours_completed'  => $oursCompleted,
                    'theirs_completed' => $theirsCompleted,
                    'ours_total'      => $oursTotal,
                    'theirs_total'    => $theirsTotal,
                    'app_percent'     => $appPercent,
                ];
            }
        }

        return [
            'compared'          => $compared,
            'agree'             => $agree,
            'percent_differs'   => $percentDiffers,
            'completed_differs' => $completedDiffers,
            'total_differs'     => $totalDiffers,
            'disagreements'     => $compared - $agree,
            'unavailable'       => false,
            'rows'              => $rows,
            'app_differs'       => $appDiffers,
            'app_over_hundred'  => $appOverHundred,
            'app_rows'          => $appRows,
        ];
    }
}
