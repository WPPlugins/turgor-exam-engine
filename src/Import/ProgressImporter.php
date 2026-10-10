<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Projects rows from learndash_user_activity into turgee_progress.
 *
 * Only step-level activity is imported. Course-level completion is derived from
 * step progress by ProgressCacheRebuilder, and exam activity belongs to lem/v1.
 *
 * Use rebuildCourse() for a real import. importCourse() is the batch
 * primitive underneath it and does NOT prune on its own, deliberately: it
 * sees one page of LearnDash activity at a time and cannot tell "this row is
 * gone from LearnDash" apart from "this row is in a page I have not read
 * yet". Pruning per batch would delete every row after the first 2000.
 */
final class ProgressImporter
{
    private const STEP_TYPES = ['lesson', 'topic', 'quiz'];

    /**
     * Full rebuild of one course's imported progress.
     *
     * Deletes the rows this importer owns, then re-projects them from
     * LearnDash, all inside one transaction so an interrupted run leaves the
     * table as it found it rather than empty. This is the same
     * delete-then-rebuild shape CourseStructureImporter uses.
     *
     * Only source = 'import' rows are deleted. Progress the app recorded
     * itself is never touched, which is what makes deleting safe at all: after
     * cutover, turgee_progress is authoritative and LearnDash is the stale copy,
     * so a blanket prune would destroy live student progress.
     *
     * @return array{written:int, rows:int, pruned:int}
     */
    public static function rebuildCourse(int $courseId, int $batchSize = 2000): array
    {
        global $wpdb;

        $wpdb->query('START TRANSACTION');

        try {
            $pruned = $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE course_id = %d AND source = %s',
                Tables::progress(),
                $courseId,
                'import'
            ));

            if ($pruned === false) {
                throw new \RuntimeException(sprintf(
                    'Failed to clear imported progress for course %d: %s',
                    $courseId,
                    (string) $wpdb->last_error
                ));
            }

            $written = 0;
            $offset  = 0;

            do {
                $batch    = self::importCourse($courseId, $batchSize, $offset);
                $written += $batch['written'];
                $offset  += $batchSize;
            } while (! $batch['done']);

            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        // `written` counts INSERT statements, not rows. LearnDash keeps a
        // separate activity row per retake while turgee_progress is unique per
        // user/step, so duplicates collapse on ON DUPLICATE KEY UPDATE and
        // the two numbers legitimately differ. Reporting only `written` made
        // the per-course output fail to add up to the table count, which
        // looks exactly like data loss and is not.
        $rows = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE course_id = %d AND source = %s',
            Tables::progress(),
            $courseId,
            'import'
        ));

        // Rows deleted and re-inserted from the same LearnDash data are not
        // really "pruned". Report only the shrinkage, so a non-zero count
        // means LearnDash genuinely lost rows we still had.
        return [
            'written' => $written,
            'rows'    => $rows,
            'pruned'  => max(0, (int) $pruned - $written),
        ];
    }

    /**
     * @return array{written:int, done:bool}
     */
    public static function importCourse(int $courseId, int $batchSize = 2000, int $offset = 0): array
    {
        global $wpdb;

        $activityTable = $wpdb->prefix . 'learndash_user_activity';
        $placeholders  = implode(',', array_fill(0, count(self::STEP_TYPES), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, post_id, activity_type, activity_status, activity_completed
             FROM %i
             WHERE course_id = %d AND activity_type IN ({$placeholders})
             ORDER BY activity_id
             LIMIT %d OFFSET %d",
            $activityTable,
            $courseId,
            ...self::STEP_TYPES,
            ...[$batchSize, $offset]
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $written = 0;
        foreach ($rows as $row) {
            $userId  = (int) $row->user_id;
            $stepId  = (int) $row->post_id;
            $stepType = (string) $row->activity_type;

            $completed   = (int) $row->activity_status === 1;
            $completedAt = $completed && (int) $row->activity_completed > 0
                ? gmdate('Y-m-d H:i:s', (int) $row->activity_completed)
                : null;

            // completed_at is an optional datetime column. wpdb::prepare()'s %s
            // casts null to '', which MySQL/MariaDB then coerces into the
            // invalid '0000-00-00 00:00:00' rather than NULL. Emit the literal
            // NULL keyword instead of binding it as a placeholder when absent.
            $completedAtSql = $completedAt !== null ? '%s' : 'NULL';
            $args = [$userId, $courseId, $stepId, $stepType, $completed ? 'completed' : 'in_progress'];
            if ($completedAt !== null) {
                $args[] = $completedAt;
            }

            // A completion recovered from the OTHER rail is never downgraded.
            //
            // Two stores record completion: this table's source, and the
            // _sfwd-course_progress usermeta MetaProgressImporter reads. They
            // disagree, and without a guard whichever importer ran last would
            // win - re-running this one would silently undo every completion
            // recovered from the usermeta.
            //
            // The guard tests SOURCE, not status, and the difference is
            // load-bearing. A first version tested `status = 'completed'` and
            // broke a rule this importer is required to honour: when a LATER
            // activity row says a step is no longer complete, the row must be
            // downgraded. Within one rail, last write wins. Across rails,
            // neither write is later - they are different stores - so only a
            // row this importer does not own is protected.
            //
            // The three assignments are ordered on purpose. In ON DUPLICATE KEY
            // UPDATE, a column referenced on the right-hand side reads its NEW
            // value once it has been assigned in the same statement, so `source`
            // is assigned LAST and the two guards above it still see the old
            // value.
            // source is written explicitly rather than left to the column
            // DEFAULT ('native'), and is re-asserted in the UPDATE branch so a
            // row that already exists is correctly re-classified as
            // importer-owned and stays prunable on the next run.
            $args[] = 'import';

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $completedAtSql is a fixed SQL fragment chosen above (a placeholder, NULL or nothing)
            $sql = $wpdb->prepare(
                'INSERT INTO %i
                    (user_id, course_id, step_id, step_type, status, completed_at, source)
                 VALUES (%d, %d, %d, %s, %s, '
                . $completedAtSql
                . ', %s)
                 ON DUPLICATE KEY UPDATE
                    completed_at = IF(source = \'import:meta\' AND VALUES(status) <> \'completed\',
                                      completed_at, VALUES(completed_at)),
                    status = IF(source = \'import:meta\' AND VALUES(status) <> \'completed\',
                                status, VALUES(status)),
                    source = IF(source = \'import:meta\' AND VALUES(status) <> \'completed\',
                                source, VALUES(source))',
                Tables::progress(),
                ...$args
            );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

            Writer::query($sql, sprintf(
                'progress row (user %d, course %d, step %d)',
                $userId,
                $courseId,
                $stepId
            ));

            $written++;
        }

        return ['written' => $written, 'done' => count($rows) < $batchSize];
    }
}
