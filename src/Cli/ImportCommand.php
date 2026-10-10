<?php
declare(strict_types=1);

namespace Turgor\LMS\Cli;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Import\CourseAccessImporter;
use Turgor\LMS\Import\CourseStructureImporter;
use Turgor\LMS\Import\EnrollmentImporter;
use Turgor\LMS\Import\GroupAccessImporter;
use Turgor\LMS\Import\LessonStructureImporter;
use Turgor\LMS\Import\ProgressCacheRebuilder;
use Turgor\LMS\Import\ProgressImporter;
use WP_CLI;

/**
 * Imports LearnDash structure, enrollment and progress into the tg_* tables.
 */
final class ImportCommand
{
    /**
     * Order matters. Enrollment is rebuilt before the progress cache because
     * the cache derives its user list from turgee_enrollment: pruning enrollment
     * afterwards would leave a cache row for a user who is no longer enrolled
     * until the next run.
     *
     * @return array{structure:int, lesson_structure:int, enrollment:int, group_enrollment:int, entitlements:int, progress:int, cache:int, pruned:int, access:string, open_reason:string}
     */
    public static function runCourse(int $courseId): array
    {
        $access          = CourseAccessImporter::importCourse($courseId);
        $structure       = CourseStructureImporter::importCourse($courseId);
        $lessonStructure = LessonStructureImporter::importFromCourse($courseId);
        $enrollment      = EnrollmentImporter::importCourse($courseId);
        // After direct enrollment so its prune has already run, and before
        // the cache rebuild, which derives its user list from enrollment.
        $groupEnrollment = GroupAccessImporter::importCourse($courseId);
        // After both enrollment imports, so it bridges the FULLY pruned and
        // written set rather than a partial one. Sub-project #7.
        //
        // EntitlementMigrator moved to Turgor Exam Engine Pro along with
        // turgee_entitlements/Products - bridging turgee_enrollment rows into
        // turgee_entitlements only matters once something reads that table
        // (revocation, reconcileProductAddition()). Access itself is
        // unaffected either way: CourseAccess reads turgee_enrollment directly,
        // regardless of Pro.
        $entitlements = apply_filters(
            'turgee_lms_migrate_entitlements_for_course',
            ['written' => 0, 'skipped' => 0],
            $courseId
        );
        $progress        = ProgressImporter::rebuildCourse($courseId);
        $cache           = ProgressCacheRebuilder::rebuildCourse($courseId);

        return [
            'structure'        => $structure,
            'lesson_structure' => $lessonStructure,
            'enrollment'       => $enrollment['written'],
            'group_enrollment' => $groupEnrollment['written'],
            'entitlements'     => $entitlements['written'],
            'progress'         => $progress['rows'],
            'cache'            => $cache['written'],
            'pruned'           => $enrollment['pruned'] + $groupEnrollment['pruned'] + $progress['pruned'] + $cache['pruned'],
            'access'           => $access['access_mode'],
            'open_reason'      => $access['open_reason'],
        ];
    }

    /**
     * Resolves and validates which course IDs a run should touch.
     *
     * Deliberately has no WP_CLI:: calls, so it can be exercised by the
     * plain PHPUnit integration suite even though WP-CLI itself is not
     * installed in the test environment - it needs only WordPress's own
     * get_post()/get_posts(), which the WP test library does provide.
     *
     * Without this check, `--course=<id>` on a typo'd ID silently resolved
     * to a single-element array containing that bogus ID, ImportCommand::
     * runCourse() ran its full pipeline against a course_id with no
     * ld_course_steps meta, wrote nothing (0 rows everywhere, all legally
     * "successful" no-ops), and the CLI reported success. A production run
     * against the wrong course number looked identical to one that worked.
     *
     * @param array<string,string> $assoc
     * @return int[]
     * @throws \InvalidArgumentException if --course=<id> is not an existing sfwd-courses post.
     */
    public static function resolveCourseIds(array $assoc): array
    {
        if (isset($assoc['course'])) {
            $courseId = (int) $assoc['course'];
            $post     = get_post($courseId);

            if ($post === null || $post->post_type !== 'sfwd-courses') {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an exception message, not output; every place that displays it escapes it there (esc_html() in admin notices, JSON in REST responses)
                throw new \InvalidArgumentException(sprintf(
                    '--course=%d does not match an existing sfwd-courses post.',
                    $courseId
                ));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            return [$courseId];
        }

        return array_map('intval', get_posts([
            'post_type'      => 'sfwd-courses',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ]));
    }

    /**
     * Runs every given course, isolating failures so one bad course does not
     * abort the whole run.
     *
     * On a multi-course production run, runCourse() throwing from a single
     * course used to propagate straight out of __invoke(): courses after
     * the failing one were never even attempted, and the failing course was
     * left with its structure rolled back (CourseStructureImporter and
     * LessonStructureImporter each wrap their own writes in a transaction)
     * but its enrollment/progress rows partially upserted, since those
     * importers intentionally have no transaction of their own. This method
     * catches per-course so every other course still gets a chance, and
     * reports back exactly which course IDs need a retry.
     *
     * Also has no WP_CLI:: calls, for the same testability reason as
     * resolveCourseIds() above. $onCourseDone, when given, is invoked after
     * every course (success or failure) so a caller such as __invoke() can
     * drive live progress/log output without this method needing to know
     * WP_CLI exists.
     *
     * @param int[]                                                             $courseIds
     * @param null|callable(int $courseId, array{structure:int,lesson_structure:int,enrollment:int,progress:int,cache:int}|null $result, string|null $error): void $onCourseDone
     * @return array{results: array<int,array{structure:int,lesson_structure:int,enrollment:int,progress:int,cache:int}>, failures: array<int,string>}
     */
    public static function runCourses(array $courseIds, ?callable $onCourseDone = null): array
    {
        $results  = [];
        $failures = [];

        foreach ($courseIds as $courseId) {
            $courseId = (int) $courseId;

            try {
                $result              = self::runCourse($courseId);
                $results[$courseId] = $result;

                if ($onCourseDone !== null) {
                    $onCourseDone($courseId, $result, null);
                }
            } catch (\Throwable $e) {
                $failures[$courseId] = $e->getMessage();

                if ($onCourseDone !== null) {
                    $onCourseDone($courseId, null, $e->getMessage());
                }
            }
        }

        return ['results' => $results, 'failures' => $failures];
    }

    /**
     * Importing groups/bundles/WooCommerce products as sellable Products -
     * this method's old home - moved to Turgor Exam Engine Pro's own
     * Cli\ProductImportRunner::run(), reached only through ToolsPage's
     * 'products' action, which is itself gated on Capabilities::has(
     * 'products'). Nothing in Free calls this anymore, so there is nothing
     * to gate here.
     */

    /**
     * Import LearnDash data into the Turgor Exam Engine tables.
     *
     * ## OPTIONS
     *
     * [--course=<id>]
     * : Import a single course. Defaults to every published course.
     *
     * [--dry-run]
     * : Report which courses would be imported without writing anything.
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function __invoke(array $args, array $assoc): void
    {
        try {
            $courseIds = self::resolveCourseIds($assoc);
        } catch (\InvalidArgumentException $e) {
            WP_CLI::error($e->getMessage());
            return;
        }

        if ($courseIds === []) {
            WP_CLI::warning('No courses found.');
            return;
        }

        if (isset($assoc['dry-run'])) {
            WP_CLI::line(sprintf('Would import %d course(s): %s', count($courseIds), implode(', ', $courseIds)));
            return;
        }

        $progressBar = WP_CLI\Utils\make_progress_bar('Importing', count($courseIds));

        $summary = self::runCourses($courseIds, static function (
            int $courseId,
            ?array $result,
            ?string $error
        ) use ($progressBar): void {
            if ($error !== null) {
                WP_CLI::warning(sprintf('Course %d failed: %s', $courseId, $error));
            } else {
                // Promoted from WP_CLI::debug() to WP_CLI::log(): on a
                // one-shot production run these per-course counts are the
                // only evidence the import did anything, and a
                // structure=0 line is exactly what would reveal the
                // silent-wipe scenario guarded against elsewhere - both
                // are useless hidden behind --debug.
                WP_CLI::log(sprintf(
                    'Course %d: access=%s structure=%d lesson_structure=%d enrollment=%d group=%d progress=%d cache=%d pruned=%d',
                    $courseId,
                    $result['access'],
                    $result['structure'],
                    $result['lesson_structure'],
                    $result['enrollment'],
                    $result['group_enrollment'],
                    $result['progress'],
                    $result['cache'],
                    $result['pruned']
                ));

                // Pruning deletes rows. On a migration run that number should
                // normally be 0, so surface it rather than burying it in the
                // line above - a sudden non-zero count is either a genuine
                // LearnDash revocation or a sign the source data is wrong,
                // and both are worth a human looking.
                if ($result['pruned'] > 0) {
                    WP_CLI::warning(sprintf(
                        'Course %d: removed %d row(s) that LearnDash no longer has.',
                        $courseId,
                        $result['pruned']
                    ));
                }

                // An open course takes no enrollment, so nothing else in
                // this run will mention it - and it is the one state that
                // makes a course readable by everyone. Say so out loud on
                // every run rather than leaving it to be discovered from a
                // table nobody opens.
                if ($result['access'] === 'open') {
                    WP_CLI::log(sprintf(
                        'Course %d is OPEN (%s) - readable without enrollment.',
                        $courseId,
                        $result['open_reason']
                    ));
                }

                // LearnDash would treat this course as open; we deliberately
                // do not. See CourseAccessImporter::decide().
                if ($result['open_reason'] === 'course_join_empty_not_honoured') {
                    WP_CLI::warning(sprintf(
                        'Course %d carries a legacy empty course_join key. LearnDash '
                        . 'would let anyone in; this import keeps it restricted. Confirm '
                        . 'which is right before cutover.',
                        $courseId
                    ));
                }

                if ($result['structure'] === 0) {
                    WP_CLI::warning(sprintf(
                        'Course %d: structure count is 0 - verify ld_course_steps before trusting this import.',
                        $courseId
                    ));
                }
            }

            $progressBar->tick();
        });

        $progressBar->finish();

        if ($summary['failures'] !== []) {
            WP_CLI::error(sprintf(
                'Import finished with %d failure(s), %d succeeded. Retry course(s): %s',
                count($summary['failures']),
                count($summary['results']),
                implode(', ', array_keys($summary['failures']))
            ));
            return;
        }

        WP_CLI::success(sprintf('Imported %d course(s).', count($summary['results'])));
    }
}
