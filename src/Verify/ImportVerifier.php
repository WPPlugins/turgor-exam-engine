<?php
declare(strict_types=1);

namespace Turgor\LMS\Verify;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Import\SectionResolver;
use Turgor\LMS\Schema\Tables;

/**
 * Compares what the importer wrote against what LearnDash actually holds.
 *
 * WHY THIS EXISTS
 *
 * Every tg_* row produced so far came from a test fixture. Tests prove the
 * importer does what it was told; they cannot prove it was told the right
 * thing about real data, because the fixtures were written from the same
 * understanding of LearnDash's format as the importer itself. A shared
 * misreading of ld_course_steps would satisfy every test and still be wrong.
 *
 * This class re-derives the answer from LearnDash independently and reports
 * where the two disagree. It is the last check before anything is built on
 * top of these tables.
 *
 * STRICTLY READ-ONLY. It must never repair what it finds: a verifier that
 * silently fixes things cannot be trusted to report honestly, and the whole
 * point is to learn whether the importer is correct, not to paper over it.
 */
final class ImportVerifier
{
    /**
     * `problems` are disagreements between LearnDash and the import.
     * `notes` are findings about the SITE's data that no import could fix -
     * they are reported separately so a real bug is never lost among them.
     *
     * @return array{course_id:int, checks:array<string,array{expected:int|string, actual:int|string, ok:bool}>, problems:string[], notes:string[]}
     */
    public static function verifyCourse(int $courseId): array
    {
        $problems = [];
        $checks   = [];
        $notes    = [];

        foreach ([
            self::checkAccess($courseId),
            self::checkAccessCoverage($courseId),
            self::checkStructure($courseId),
            self::checkEnrollment($courseId),
            self::checkProgress($courseId),
            self::checkCache($courseId),
        ] as $result) {
            $checks   = array_merge($checks, $result['checks']);
            $problems = array_merge($problems, $result['problems']);
            $notes    = array_merge($notes, $result['notes'] ?? []);
        }

        return ['course_id' => $courseId, 'checks' => $checks, 'problems' => $problems, 'notes' => $notes];
    }

    /**
     * Lesson and quiz placements, and the ORDER of them.
     *
     * Counts alone are a weak check: a section-splicing bug reorders rows
     * without changing how many there are, and order is exactly what
     * SectionResolver exists to get right. So the lesson sequence is compared
     * element by element, not just counted.
     *
     * @return array{checks:array<string,array{expected:int|string, actual:int|string, ok:bool}>, problems:string[]}
     */
    private static function checkStructure(int $courseId): array
    {
        global $wpdb;

        $steps     = get_post_meta($courseId, 'ld_course_steps', true);
        $hierarchy = is_array($steps) && isset($steps['steps']['h']) && is_array($steps['steps']['h'])
            ? $steps['steps']['h']
            : [];

        $ldLessonIds = isset($hierarchy['sfwd-lessons']) && is_array($hierarchy['sfwd-lessons'])
            ? array_map('intval', array_keys($hierarchy['sfwd-lessons']))
            : [];

        $ldQuizIds = isset($hierarchy['sfwd-quiz']) && is_array($hierarchy['sfwd-quiz'])
            ? array_map('intval', array_keys($hierarchy['sfwd-quiz']))
            : [];

        $sectionsJson = (string) get_post_meta($courseId, 'course_sections', true);
        $resolved     = SectionResolver::resolve($ldLessonIds, $sectionsJson);

        $importedLessons = self::importedLessonOrder($courseId);

        $importedQuizzes = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i
             WHERE course_id = %d AND item_type = %s',
            Tables::courseStructure(),
            $courseId,
            'quiz'
        ));

        $importedSections = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE course_id = %d',
            Tables::sections(),
            $courseId
        ));

        $expectedOrder = array_map(
            static fn (array $p): int => (int) $p['item_id'],
            $resolved['placements']
        );

        $problems = [];
        $checks   = [
            'lessons'  => self::check(count($expectedOrder), count($importedLessons)),
            'quizzes'  => self::check(count($ldQuizIds), $importedQuizzes),
            'sections' => self::check(count($resolved['sections']), $importedSections),
        ];

        if (! $checks['lessons']['ok']) {
            $problems[] = sprintf(
                'lesson count mismatch: LearnDash has %d, turgee_course_structure has %d',
                count($expectedOrder),
                count($importedLessons)
            );
        }

        if ($checks['lessons']['ok'] && $expectedOrder !== $importedLessons) {
            $problems[] = sprintf(
                'lesson ORDER differs. LearnDash: [%s]  imported: [%s]',
                implode(', ', $expectedOrder),
                implode(', ', $importedLessons)
            );
        }

        if (! $checks['quizzes']['ok']) {
            $problems[] = sprintf(
                'course-level quiz count mismatch: LearnDash has %d, imported %d',
                count($ldQuizIds),
                $importedQuizzes
            );
        }

        if (! $checks['sections']['ok']) {
            $problems[] = sprintf(
                'section count mismatch: course_sections yields %d, turgee_sections has %d',
                count($resolved['sections']),
                $importedSections
            );
        }

        return ['checks' => $checks, 'problems' => $problems];
    }

    /**
     * @return array{checks:array<string,array{expected:int|string, actual:int|string, ok:bool}>, problems:string[]}
     */
    private static function checkEnrollment(int $courseId): array
    {
        global $wpdb;

        $activityTable = $wpdb->prefix . 'learndash_user_activity';

        $ldUsers = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT user_id FROM %i
             WHERE course_id = %d AND activity_type = 'access'",
            $activityTable,
            $courseId
        )));

        $metaUsers = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT user_id FROM %i WHERE meta_key = %s",
            $wpdb->usermeta,
            'course_' . $courseId . '_access_from'
        )));

        $expected = array_unique(array_merge($ldUsers, $metaUsers));

        // Only importer-owned rows are comparable. A Play or manual grant has
        // no LearnDash counterpart by design, so counting it here would
        // report a false mismatch on every run.
        $imported = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT user_id FROM %i
             WHERE course_id = %d AND source = %s',
            Tables::enrollment(),
            $courseId,
            'import'
        )));

        sort($expected);
        sort($imported);

        $problems = [];
        $checks   = ['enrolled_users' => self::check(count($expected), count($imported))];

        if ($expected !== $imported) {
            $missing = array_diff($expected, $imported);
            $extra   = array_diff($imported, $expected);

            if ($missing !== []) {
                $problems[] = 'enrolled in LearnDash but not imported: ' . implode(', ', $missing);
            }
            if ($extra !== []) {
                $problems[] = 'imported but not enrolled in LearnDash: ' . implode(', ', $extra);
            }
        }

        return ['checks' => $checks, 'problems' => $problems];
    }

    /**
     * @return array{checks:array<string,array{expected:int|string, actual:int|string, ok:bool}>, problems:string[]}
     */
    private static function checkProgress(int $courseId): array
    {
        global $wpdb;

        $activityTable = $wpdb->prefix . 'learndash_user_activity';

        // Count DISTINCT steps whose LATEST activity row is complete, which is
        // what the importer stores: it reads ORDER BY activity_id and upserts,
        // so the highest activity_id wins. Counting raw rows instead compared
        // unlike things - LearnDash keeps one row per retake, turgee_progress is
        // unique per user/step - and produced a mismatch on every course with
        // any retake history. That made the check useless precisely where it
        // matters, because a real loss was indistinguishable from a duplicate.
        //
        // Deliberately a correlated MAX() rather than GROUP_CONCAT: the
        // no-post-writes fingerprint was already once wrong because
        // GROUP_CONCAT silently truncates at group_concat_max_len.
        $expected = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i a
             WHERE a.course_id = %d
               AND a.activity_type IN ('lesson', 'topic', 'quiz')
               AND a.activity_status = 1
               AND a.activity_id = (
                   SELECT MAX(b.activity_id) FROM %i b
                   WHERE b.course_id     = a.course_id
                     AND b.user_id       = a.user_id
                     AND b.post_id       = a.post_id
                     AND b.activity_type = a.activity_type
               )",
            $activityTable,
            $courseId,
            $activityTable
        ));

        $imported = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i
             WHERE course_id = %d AND status = %s AND source = %s',
            Tables::progress(),
            $courseId,
            'completed',
            'import'
        ));

        $problems = [];
        $checks   = ['completed_steps' => self::check($expected, $imported)];

        if ($expected !== $imported) {
            // Now that both sides count distinct steps, a difference here is a
            // real fault rather than retake noise. No reassuring caveat.
            $problems[] = sprintf(
                'completed-step mismatch: LearnDash %d, imported %d',
                $expected,
                $imported
            );
        }

        // The invariant that actually matters: a student who has done anything
        // in a course must have a cache row, because the dashboard reads only
        // the cache. Without one their progress exists but is invisible.
        //
        // This deliberately does NOT ask whether they are enrolled. An OPEN
        // course takes no enrollment by design, and an earlier version of this
        // check flagged exactly that as a fault - reporting correct data as
        // broken. Stated this way it is provable from our own tables and needs
        // no guess about how LearnDash marks a course open.
        $uncached = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(DISTINCT p.user_id) FROM %i p
             WHERE p.course_id = %d
               AND NOT EXISTS (
                   SELECT 1 FROM %i c
                   WHERE c.course_id = p.course_id AND c.user_id = p.user_id
               )',
            Tables::progress(),
            $courseId,
            Tables::progressCache()
        ));

        $checks['progress_reaches_dashboard'] = self::check(0, $uncached);

        if ($uncached > 0) {
            $problems[] = sprintf(
                '%d user(s) have progress in this course but no cache row, so their '
                    . 'progress cannot reach a dashboard',
                $uncached
            );
        }

        return ['checks' => $checks, 'problems' => $problems];
    }

    /**
     * The cache is derived from our own tables, so it is checkable exactly
     * rather than approximately: every enrolled user must have exactly one
     * row, and no one else may have any.
     *
     * @return array{checks:array<string,array{expected:int|string, actual:int|string, ok:bool}>, problems:string[]}
     */
    private static function checkCache(int $courseId): array
    {
        global $wpdb;

        // Must mirror ProgressCacheRebuilder's own user set: everyone with an
        // enrollment OR any progress. Comparing against enrollment alone
        // reported open courses -- which take no enrollment but do accumulate
        // progress -- as having too many cache rows.
        $expectedUsers = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM (
                 SELECT user_id FROM %i WHERE course_id = %d
                 UNION
                 SELECT user_id FROM %i WHERE course_id = %d
             ) u',
            Tables::enrollment(),
            $courseId,
            Tables::progress(),
            $courseId
        ));

        $cached = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE course_id = %d',
            Tables::progressCache(),
            $courseId
        ));

        $overCounted = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i
             WHERE course_id = %d AND completed_steps > total_steps',
            Tables::progressCache(),
            $courseId
        ));

        $problems = [];
        $checks   = ['cache_rows' => self::check($expectedUsers, $cached)];

        if ($expectedUsers !== $cached) {
            $problems[] = sprintf(
                'cache row count mismatch: %d user(s) with enrollment or progress, %d cache rows',
                $expectedUsers,
                $cached
            );
        }

        if ($overCounted > 0) {
            $problems[] = sprintf(
                '%d cache row(s) report more completed steps than the course contains',
                $overCounted
            );
        }

        return ['checks' => $checks, 'problems' => $problems];
    }

    /**
     * Reconstructs the course's lesson sequence from the imported tables.
     *
     * `position` is NOT globally ordered within a course. Top-level rows
     * (section_id IS NULL) share one sequence, and each section restarts its
     * own lessons at 0 -- hence the (course_id, section_id, position) index.
     * A plain `ORDER BY position` across all lessons therefore sorts on
     * values from different scopes: every section's first lesson has
     * position 0, the sort collapses into ties, and the result is whatever
     * order the primary key happens to give.
     *
     * That mistake made this verifier report "lesson ORDER differs" on 6 of
     * 7 real courses when the import was correct in all of them. Anything
     * else reading these tables -- the lb/v1 API especially -- has to walk
     * the structure the same way.
     *
     * @return int[]
     */
    private static function importedLessonOrder(int $courseId): array
    {
        global $wpdb;

        $top = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT item_type, item_id FROM %i
             WHERE course_id = %d AND section_id IS NULL AND item_type IN (%s, %s)
             ORDER BY position',
            Tables::courseStructure(),
            $courseId,
            'section',
            'lesson'
        ));

        $order = [];

        foreach ($top as $row) {
            if ((string) $row->item_type === 'lesson') {
                $order[] = (int) $row->item_id;
                continue;
            }

            // On a 'section' row, item_id is the turgee_sections primary key --
            // which is exactly what that section's lessons carry as
            // section_id.
            $inner = (array) $wpdb->get_col($wpdb->prepare(
                'SELECT item_id FROM %i
                 WHERE course_id = %d AND section_id = %d AND item_type = %s
                 ORDER BY position',
                Tables::courseStructure(),
                $courseId,
                (int) $row->item_id,
                'lesson'
            ));

            foreach ($inner as $lessonId) {
                $order[] = (int) $lessonId;
            }
        }

        return $order;
    }

    /**
     * Whether turgee_course_access still agrees with LearnDash's course settings.
     *
     * HONEST LIMIT OF THIS CHECK. The other checks in this class re-derive
     * their answer from a different LearnDash structure than the importer
     * reads, so a shared misreading shows up instead of cancelling out. This
     * one cannot: the access rule has exactly one source, `_sfwd-courses`, so
     * re-deriving it here re-applies the same rule to the same bytes. What it
     * genuinely catches is DRIFT - a course whose price type changed after the
     * import, a row deleted by hand, a row that was never written.
     *
     * The one independent witness available is LearnDash's own denormalised
     * `_ld_price_type` copy. It is not trustworthy enough to verify against
     * (it is absent on older courses), but where it exists and disagrees, the
     * site's own data is inconsistent and someone should know.
     *
     * @return array{checks:array<string,array{expected:int|string, actual:int|string, ok:bool}>, problems:string[], notes:string[]}
     */
    private static function checkAccess(int $courseId): array
    {
        global $wpdb;

        $settings  = self::courseSettings($courseId);
        $priceType = isset($settings['course_price_type']) && is_string($settings['course_price_type'])
            ? $settings['course_price_type']
            : '';

        $expectedMode   = 'restricted';
        $expectedReason = '';

        if ($priceType === 'open') {
            $expectedMode   = 'open';
            $expectedReason = 'price_type';
        } elseif ($priceType === 'paynow' && empty($settings['course_price'])) {
            $expectedMode   = 'open';
            $expectedReason = 'paynow_no_price';
        } elseif (isset($settings['course_join']) && empty($settings['course_join'])) {
            $expectedReason = 'course_join_empty_not_honoured';
        }

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT access_mode, open_reason, price_type FROM %i WHERE course_id = %d',
            Tables::courseAccess(),
            $courseId
        ));

        // A missing row is reported as the string 'missing' rather than
        // defaulted to 'restricted'. Defaulting would make an absent row
        // indistinguishable from a correctly restricted one, which is the
        // difference between "the importer ran" and "the importer never
        // touched this course".
        $actualMode   = $row === null ? 'missing' : (string) $row->access_mode;
        $actualReason = $row === null ? 'missing' : (string) $row->open_reason;

        $checks = [
            'access_mode'   => ['expected' => $expectedMode, 'actual' => $actualMode, 'ok' => $expectedMode === $actualMode],
            'access_reason' => ['expected' => $expectedReason, 'actual' => $actualReason, 'ok' => $expectedReason === $actualReason],
        ];

        $problems = [];

        foreach ($checks as $name => $check) {
            if (! $check['ok']) {
                $problems[] = sprintf(
                    '%s differs: LearnDash says %s, imported says %s',
                    $name,
                    $check['expected'] === '' ? '(none)' : $check['expected'],
                    $check['actual'] === '' ? '(none)' : $check['actual']
                );
            }
        }

        $notes = [];

        if ($expectedReason === 'course_join_empty_not_honoured') {
            $notes[] = 'carries a legacy empty course_join key: LearnDash would let anyone in, '
                . 'this import keeps it restricted. Confirm which is right before cutover.';
        }

        $flat = get_post_meta($courseId, '_ld_price_type', true);

        if (is_string($flat) && $flat !== '' && $flat !== $priceType) {
            $notes[] = sprintf(
                '_ld_price_type says "%s" but _sfwd-courses says "%s". The site owns two copies '
                . 'and they disagree; _sfwd-courses is authoritative and is what was imported.',
                $flat,
                $priceType === '' ? '(none)' : $priceType
            );
        }

        return ['checks' => $checks, 'problems' => $problems, 'notes' => $notes];
    }

    /**
     * People with progress in a restricted course that no access record
     * explains.
     *
     * THIS IS THE CHECK THAT WAS MISSING. Course 28556 had 3 enrollment rows
     * and 16 people with progress, and every other check passed - because the
     * importer and the verifier both asked only "who has a direct enrollment
     * record", so no route to a course other than that one could ever show up
     * in either.
     *
     * The first guess at the cause was LearnDash groups, and it was wrong:
     * 28556 turned out to be price type `open`, and the thirteen simply walked
     * in. That is the argument FOR this check rather than against it. A check
     * built around the suspected cause would have been satisfied by group
     * import and gone quiet while still being wrong. This one starts from the
     * observation instead of from a theory, so it survived its own author's
     * mistaken diagnosis.
     *
     * Counting from PROGRESS instead closes that: it does not care how access
     * was granted, only that somebody plainly had it. Anything the access
     * model cannot explain shows up as a number.
     *
     * Administrators are subtracted because they legitimately reach any course
     * through a capability, which is deliberately never projected into a table
     * (roles change without the course changing). `manage_options` stands in
     * for LearnDash's own auto-enrol test when LearnDash is not loaded; it is
     * an approximation, and an over-broad one, which is the safe direction for
     * something that only suppresses a warning.
     *
     * Reported as a note, never a problem: it is a question about the site,
     * not a disagreement with LearnDash.
     *
     * @return array{checks:array<string,array{expected:int|string, actual:int|string, ok:bool}>, problems:string[], notes:string[]}
     */
    private static function checkAccessCoverage(int $courseId): array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT access_mode FROM %i WHERE course_id = %d',
            Tables::courseAccess(),
            $courseId
        ));

        // An open course is supposed to have progress without enrollment.
        if ($row === null || (string) $row->access_mode === 'open') {
            return ['checks' => [], 'problems' => [], 'notes' => []];
        }

        $userIds = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT p.user_id FROM %i p
             LEFT JOIN %i e
                    ON e.user_id = p.user_id AND e.course_id = p.course_id
             WHERE p.course_id = %d AND e.user_id IS NULL',
            Tables::progress(),
            Tables::enrollment(),
            $courseId
        )));

        $unexplained = [];

        foreach ($userIds as $userId) {
            if (! user_can($userId, 'manage_options')) {
                $unexplained[] = $userId;
            }
        }

        if ($unexplained === []) {
            return ['checks' => [], 'problems' => [], 'notes' => []];
        }

        return [
            'checks'   => [],
            'problems' => [],
            'notes'    => [
                sprintf(
                    'has %d non-admin user(s) with progress but no enrollment row, on a restricted '
                    . 'course. Some access route is not being imported - check group membership and '
                    . 'any other grant rail before trusting this course\'s enrolled flag.',
                    count($unexplained)
                ),
            ],
        ];
    }

    /**
     * `_sfwd-courses` with the post-type prefix stripped, matching what
     * learndash_get_setting() hands to LearnDash's own access check.
     *
     * @return array<string, mixed>
     */
    private static function courseSettings(int $courseId): array
    {
        $meta = get_post_meta($courseId, '_sfwd-courses', true);

        if (! is_array($meta)) {
            return [];
        }

        $settings = [];

        foreach ($meta as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            $settings[strpos($key, 'sfwd-courses_') === 0 ? substr($key, 13) : $key] = $value;
        }

        return $settings;
    }

    /**
     * @return array{expected:int|string, actual:int|string, ok:bool}
     */
    private static function check(int $expected, int $actual): array
    {
        return ['expected' => $expected, 'actual' => $actual, 'ok' => $expected === $actual];
    }
}
