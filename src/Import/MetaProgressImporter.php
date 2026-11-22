<?php
declare(strict_types=1);

namespace Turgor\LMS\Import;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Imports lesson and topic completions that exist only in LearnDash's
 * `_sfwd-course_progress` usermeta.
 *
 * WHY THERE IS A SECOND PROGRESS IMPORTER
 *
 * ProgressImporter reads `wp_learndash_user_activity`. LearnDash keeps a second
 * record in usermeta, shaped
 *
 *     [ course_id ]['lessons'][ lesson_id ]        = 1
 *     [ course_id ]['topics' ][ lesson_id ][ tid ] = 1
 *
 * and its own completion checks read THAT one. The drill-down settled it on
 * real data: for user 16 on course 18609, `learndash_is_lesson_complete()`
 * returned true for exactly the ten lessons the usermeta marks done, while
 * turgee_progress - built from the activity table alone - held five. All five
 * missing rows were `ours=no meta=done theirs=done`.
 *
 * Third two-rail store found on this site, after quiz attempts and app
 * attempts. The pattern is not a coincidence: LearnDash added the activity
 * table years after the usermeta and never fully back-filled it.
 *
 * WHAT IT DOES NOT DO
 *
 * It never overwrites a row the activity import already wrote. That row has a
 * real `completed_at`; this one cannot, because the usermeta stores a flag and
 * no timestamp. Replacing a dated completion with an undated one would lose
 * information to gain nothing.
 *
 * It also refuses to invent steps. A lesson ID in the usermeta that is not in
 * the course's imported structure is counted and reported, not written -
 * usermeta accumulates entries for content that has since been removed, and a
 * progress row for a step no course contains would inflate `completed_steps`
 * past `total_steps`, which is the bug ProgressCacheRebuilder's step-set
 * restriction already exists to prevent.
 */
final class MetaProgressImporter
{
    private const META_KEY = '_sfwd-course_progress';

    /**
     * @return array{users:int, written:int, already:int, orphaned:int, courses:int[], done:bool, errors:string[], orphaned_by:array{imported:array<int,int>, not_imported:array<int,int>}}
     */
    public static function importAll(int $batchSize = 50, int $offset = 0): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT user_id, meta_value FROM %i
              WHERE meta_key = %s
              ORDER BY umeta_id ASC
              LIMIT %d OFFSET %d',
            $wpdb->usermeta,
            self::META_KEY,
            $batchSize,
            $offset
        ));

        $written  = 0;
        $already  = 0;
        $orphaned = 0;
        $courses  = [];
        $errors   = [];
        $orphanedBy = ['imported' => [], 'not_imported' => []];

        foreach ($rows as $row) {
            $userId   = (int) $row->user_id;
            $unpacked = SerializedData::parse((string) $row->meta_value);

            if (! is_array($unpacked)) {
                continue;
            }

            foreach ($unpacked as $courseId => $courseProgress) {
                $courseId = (int) $courseId;

                if ($courseId <= 0 || ! is_array($courseProgress)) {
                    continue;
                }

                // One unreadable course entry must not cost the other forty.
                // The first production run aborted the entire pass on a single
                // duplicate key, after writing an unknown number of rows -
                // which is the worst of both outcomes: partial work and no
                // report of what landed.
                try {
                    $result = self::importCourse($userId, $courseId, $courseProgress);
                } catch (\Throwable $e) {
                    $errors[] = sprintf(
                        'user %d, course %d: %s',
                        $userId,
                        $courseId,
                        $e->getMessage()
                    );
                    continue;
                }

                $written  += $result['written'];
                $already  += $result['already'];
                $orphaned += $result['orphaned'];

                if ($result['orphaned'] > 0) {
                    $key = $result['course_imported'] ? 'imported' : 'not_imported';

                    $orphanedBy[$key][$courseId] =
                        ($orphanedBy[$key][$courseId] ?? 0) + $result['orphaned'];
                }

                if ($result['written'] > 0) {
                    $courses[$courseId] = $courseId;
                }
            }
        }

        return [
            'users'    => count($rows),
            'written'  => $written,
            'already'  => $already,
            'orphaned' => $orphaned,
            'courses'  => array_values($courses),
            'done'     => count($rows) < $batchSize,
            'errors'   => $errors,
            'orphaned_by' => $orphanedBy,
        ];
    }

    /**
     * Completions this store holds that turgee_progress does not.
     *
     * The denominator, reported separately so the import can never be read as
     * complete against a source that does not contain the rows - the mistake
     * that let "113 of 113 - Finished" stand while 46 app attempts sat
     * unimported.
     */
    public static function missingCount(): int
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT user_id, meta_value FROM %i WHERE meta_key = %s',
            $wpdb->usermeta,
            ...(array) self::META_KEY
        ));

        $missing = 0;

        foreach ($rows as $row) {
            $unpacked = SerializedData::parse((string) $row->meta_value);

            if (! is_array($unpacked)) {
                continue;
            }

            foreach ($unpacked as $courseId => $courseProgress) {
                if ((int) $courseId <= 0 || ! is_array($courseProgress)) {
                    continue;
                }

                $steps    = self::completedSteps($courseProgress);
                $known    = self::knownSteps((int) $courseId, array_keys($steps));
                $existing = self::existingRows((int) $row->user_id, (int) $courseId);

                foreach ($known as $stepId => $type) {
                    if (($existing[$stepId] ?? null) !== 'completed') {
                        $missing++;
                    }
                }
            }
        }

        return $missing;
    }

    /**
     * @param array<string, mixed> $courseProgress
     * @return array{written:int, already:int, orphaned:int}
     */
    private static function importCourse(int $userId, int $courseId, array $courseProgress): array
    {
        global $wpdb;

        $steps = self::completedSteps($courseProgress);

        if ($steps === []) {
            return ['written' => 0, 'already' => 0, 'orphaned' => 0, 'course_imported' => false];
        }

        $known    = self::knownSteps($courseId, array_keys($steps));
        $orphaned = count($steps) - count($known);
        $existing = self::existingRows($userId, $courseId);

        $written = 0;
        $already = 0;

        foreach ($known as $stepId => $type) {
            $status = $existing[$stepId] ?? null;

            if ($status === 'completed') {
                $already++;
                continue;
            }

            if ($status !== null) {
                // A row exists but is not complete. The usermeta says the
                // student finished this step; the activity table only ever saw
                // them start it. Upgraded in place.
                //
                // `source` becomes 'import:meta' - an earlier version left it
                // alone, reasoning that the row's origin had not changed. That
                // threw away the only thing that distinguishes a cross-rail
                // completion from an ordinary activity row, and the activity
                // importer needs exactly that distinction: it is REQUIRED to
                // downgrade its own rows when a later activity row un-completes
                // a step, and must NOT downgrade one this rail justified.
                Writer::query(
                    $wpdb->prepare(
                        'UPDATE %i
                            SET status = %s, source = %s
                          WHERE user_id = %d AND course_id = %d AND step_id = %d',
                        Tables::progress(),
                        'completed',
                        'import:meta',
                        $userId,
                        $courseId,
                        $stepId
                    ),
                    sprintf('meta progress upgrade (user %d, course %d, step %d)', $userId, $courseId, $stepId)
                );

                $written++;
                continue;
            }

            // completed_at is NULL, deliberately. The usermeta stores a flag
            // and no timestamp, and there is nowhere else to get one. An
            // invented date would flow straight into last_accessed_at and
            // put a student's "continue from here" on the wrong lesson.
            Writer::query(
                $wpdb->prepare(
                    'INSERT INTO %i
                        (user_id, course_id, step_id, step_type, status, completed_at, source)
                     VALUES (%d, %d, %d, %s, %s, NULL, %s)',
                    Tables::progress(),
                    $userId,
                    $courseId,
                    $stepId,
                    $type,
                    'completed',
                    // Its own source, not 'import'. ProgressImporter prunes
                    // rows it owns when LearnDash's activity table no longer
                    // has them - and it never had these.
                    'import:meta'
                ),
                sprintf('meta progress row (user %d, course %d, step %d)', $userId, $courseId, $stepId)
            );

            $written++;
        }

        return [
            'written'  => $written,
            'already'  => $already,
            'orphaned' => $orphaned,

            // "36 ignored" on its own cannot be read. A completion for a step
            // in a DRAFT course explains itself - the importer skips those
            // courses on purpose. One in a course we DID import means our
            // structure is missing a step LearnDash still has, which is a
            // different problem entirely and the shape that hid inside four of
            // the six importer bugs.
            'course_imported' => $orphaned > 0 && self::courseWasImported($courseId),
        ];
    }

    private static function courseWasImported(int $courseId): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE course_id = %d',
            Tables::courseStructure(),
            $courseId
        )) > 0;
    }

    /**
     * Step ID => step type, for everything this course entry marks complete.
     *
     * @param array<string, mixed> $courseProgress
     * @return array<int, string>
     */
    private static function completedSteps(array $courseProgress): array
    {
        $steps = [];

        foreach ((array) ($courseProgress['lessons'] ?? []) as $lessonId => $status) {
            if (! empty($status)) {
                $steps[(int) $lessonId] = 'lesson';
            }
        }

        foreach ((array) ($courseProgress['topics'] ?? []) as $topics) {
            foreach ((array) $topics as $topicId => $status) {
                if (! empty($status)) {
                    $steps[(int) $topicId] = 'topic';
                }
            }
        }

        unset($steps[0]);

        return $steps;
    }

    /**
     * Which of those steps the course actually contains, by our structure.
     *
     * @param int[] $stepIds
     * @return array<int, string> step ID => 'lesson' | 'topic'
     */
    private static function knownSteps(int $courseId, array $stepIds): array
    {
        global $wpdb;

        if ($stepIds === []) {
            return [];
        }

        $in = implode(',', array_fill(0, count($stepIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- every value is passed through $wpdb->prepare(); only placeholders and table names are built in code
        $lessons = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT item_id FROM %i
              WHERE course_id = %d AND item_type = %s AND item_id IN ('
            . $in
            . ')',
            Tables::courseStructure(),
            $courseId,
            'lesson',
            ...$stepIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- every value is passed through $wpdb->prepare(); only placeholders and table names are built in code
        $topics = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT ls.item_id
               FROM %i ls
               JOIN %i cs
                 ON cs.item_id = ls.lesson_id AND cs.course_id = %d AND cs.item_type = %s
              WHERE ls.item_type = %s AND ls.item_id IN ('
            . $in
            . ')',
            Tables::lessonStructure(),
            Tables::courseStructure(),
            $courseId,
            'lesson',
            'topic',
            ...$stepIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $known = [];

        foreach ($lessons as $id) {
            $known[(int) $id] = 'lesson';
        }

        foreach ($topics as $id) {
            $known[(int) $id] = 'topic';
        }

        return $known;
    }

    /**
     * Every row this user already has for this course, keyed by step, with its
     * status - NOT only the completed ones.
     *
     * The first version selected `status = 'completed'` and then INSERTed
     * anything absent. But the unique key is
     * (user_id, course_id, step_id, step_type) and does not mention status, so
     * a step the activity table recorded as IN PROGRESS already had a row, and
     * the insert hit
     *
     *     Duplicate entry '1-18609-22411-lesson' for key 'user_course_step'
     *
     * on the very first student. Not an edge case - the central one. A step the
     * two rails disagree about is exactly a step the activity table saw started
     * and never saw finished.
     *
     * @return array<int, string> step ID => status
     */
    private static function existingRows(int $userId, int $courseId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT step_id, status FROM %i
              WHERE user_id = %d AND course_id = %d',
            Tables::progress(),
            $userId,
            $courseId
        ));

        $byStep = [];

        foreach ($rows as $row) {
            $byStep[(int) $row->step_id] = (string) $row->status;
        }

        return $byStep;
    }
}
