<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;
use Turgor\LMS\Write\CompletionRules;

/**
 * Completions this plugin recorded that its own rule would now refuse.
 *
 * WHY THIS EXISTS
 *
 * The completion route was claimed before CompletionRules existed. In that
 * window, POST /lessons/{id}/complete wrote a row for any lesson the student
 * could reach, without checking whether its topics were finished - the legacy
 * endpoint had enforced that through LearnDash and the replacement did not
 * enforce it at all.
 *
 * The window was short and may well be empty. "Probably empty" is not a
 * finding, though, and a wrongly-completed lesson does not announce itself: the
 * student sees a tick, the dashboard counts a step, and the only trace is a row
 * that looks exactly like every other row.
 *
 * SCOPE: `source = 'native'` ONLY
 *
 * Imported rows are deliberately excluded. They record what LearnDash already
 * believed, which is history rather than a decision this plugin made - and
 * LearnDash's own rules were in force when they were created. Auditing them
 * would bury the handful of rows that are actually ours under thousands that
 * are not.
 *
 * READ-ONLY. It reports; it does not repair. What to do about an offending row
 * is a decision about a student's record, and taking a completion away from
 * somebody is not something a verification tool should do on its own.
 */
final class CompletionAudit
{
    /**
     * @return array{checked:int, offending:int, rows:array<int, array{
     *   user_id:int, course_id:int, step_id:int, title:string,
     *   completed_at:string, outstanding:array<int, array{id:int, type:string, title:string}>
     * }>, truncated:bool}
     */
    public static function run(int $sampleLimit = 50): array
    {
        global $wpdb;

        $types = CompletionRules::requiredChildTypes();

        $checked = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i
              WHERE source = %s AND status = %s AND step_type = %s',
            Tables::progress(),
            'native',
            'completed',
            'lesson'
        ));

        $byType = self::nativeRowsByType();

        if ($types === [] || $checked === 0) {
            return [
                'checked'   => $checked,
                'offending' => 0,
                'rows'      => [],
                'truncated' => false,
                'by_type'   => $byType,
            ];
        }

        $typeHolders = implode(',', array_fill(0, count($types), '%s'));

        // DISTINCT because a lesson with three outstanding topics is ONE
        // offending completion, not three. Counting the join rows instead would
        // report a number larger than the number of students affected, which is
        // the sort of inflated figure that makes a real finding look like a bug
        // in the checker.
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $typeHolders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT DISTINCT p.user_id, p.course_id, p.step_id, p.completed_at
               FROM %i p
               JOIN %i ls
                 ON ls.lesson_id = p.step_id
                AND ls.item_type IN (' . $typeHolders . ')
               LEFT JOIN %i child
                 ON child.user_id = p.user_id
                AND child.course_id = p.course_id
                AND child.step_id = ls.item_id
                AND child.step_type = ls.item_type
                AND child.status = %s
              WHERE p.source = %s
                AND p.status = %s
                AND p.step_type = %s
                AND child.id IS NULL
              ORDER BY p.completed_at DESC',
            ...array_merge(
                [Tables::progress(), Tables::lessonStructure()],
                $types,
                [Tables::progress(), 'completed', 'native', 'completed', 'lesson']
            )
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $rows = (array) $rows;

        $offending = count($rows);
        $reported  = [];

        foreach (array_slice($rows, 0, $sampleLimit) as $row) {
            $userId   = (int) $row->user_id;
            $courseId = (int) $row->course_id;
            $stepId   = (int) $row->step_id;

            $reported[] = [
                'user_id'      => $userId,
                'course_id'    => $courseId,
                'step_id'      => $stepId,
                'title'        => (string) get_the_title($stepId),
                'completed_at' => (string) $row->completed_at,
                'outstanding'  => CompletionRules::blockers($userId, $stepId, $courseId),
            ];
        }

        return [
            'checked'   => $checked,
            'offending' => $offending,
            'rows'      => $reported,
            'truncated' => $offending > count($reported),
            'by_type'   => $byType,
        ];
    }

    /**
     * Every native row, by step type.
     *
     * The audit's headline counts LESSONS, because the rule it enforces is
     * about a lesson's children. That made "Recorded by this plugin: 0"
     * ambiguous in the one situation where the number matters most: a student
     * completing a TOPIC writes a row this endpoint produced, and the headline
     * still read zero - so a working endpoint and an unreachable one looked
     * identical.
     *
     * This answers the separate question "has this endpoint written anything
     * at all", which is what somebody staring at a zero actually wants to know.
     *
     * @return array<string, int>
     */
    private static function nativeRowsByType(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT step_type, COUNT(*) AS total
               FROM %i
              WHERE source = %s
              GROUP BY step_type
              ORDER BY step_type ASC',
            Tables::progress(),
            'native'
        ));

        $counts = [];

        foreach ((array) $rows as $row) {
            $counts[(string) $row->step_type] = (int) $row->total;
        }

        return $counts;
    }
}
