<?php
declare(strict_types=1);

namespace Turgor\LMS\Cli;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Verify\ImportVerifier;
use WP_CLI;

/**
 * Reports where the imported tables disagree with LearnDash.
 *
 * Read-only. This command never repairs anything it finds: its whole value
 * is an honest answer to "did the import actually work on real data", and a
 * command that quietly fixes things cannot give one.
 */
final class VerifyCommand
{
    /**
     * Runs every course and collects the reports, isolating failures so one
     * unreadable course cannot hide the rest.
     *
     * Has no WP_CLI:: calls so the integration suite can exercise it without
     * WP-CLI installed, matching ImportCommand::runCourses().
     *
     * @param int[] $courseIds
     * @return array{reports: array<int, array{course_id:int, checks:array<string,array{expected:int|string, actual:int|string, ok:bool}>, problems:string[], notes:string[]}>, failures: array<int,string>}
     */
    public static function verifyCourses(array $courseIds): array
    {
        $reports  = [];
        $failures = [];

        foreach ($courseIds as $courseId) {
            $courseId = (int) $courseId;

            try {
                $reports[$courseId] = ImportVerifier::verifyCourse($courseId);
            } catch (\Throwable $e) {
                $failures[$courseId] = $e->getMessage();
            }
        }

        return ['reports' => $reports, 'failures' => $failures];
    }

    /**
     * Verify imported Turgor tables against LearnDash.
     *
     * ## OPTIONS
     *
     * [--course=<id>]
     * : Verify a single course. Defaults to every published course.
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function __invoke(array $args, array $assoc): void
    {
        try {
            $courseIds = ImportCommand::resolveCourseIds($assoc);
        } catch (\InvalidArgumentException $e) {
            WP_CLI::error($e->getMessage());
            return;
        }

        if ($courseIds === []) {
            WP_CLI::warning('No courses found.');
            return;
        }

        $summary      = self::verifyCourses($courseIds);
        $problemCount = 0;

        foreach ($summary['reports'] as $courseId => $report) {
            if ($report['problems'] === []) {
                WP_CLI::log(sprintf('Course %d: OK', $courseId));
            } else {
                $problemCount += count($report['problems']);
                WP_CLI::log(sprintf('Course %d: %d problem(s)', $courseId, count($report['problems'])));

                foreach ($report['problems'] as $problem) {
                    WP_CLI::log('    - ' . $problem);
                }
            }

            // Notes are findings about the SITE, not about the import, so
            // they print for a passing course too and never change the exit
            // code. Folding them into problems would make a clean run
            // impossible to recognise; dropping them would hide the only
            // signal that a human has a decision to make.
            foreach ($report['notes'] ?? [] as $note) {
                WP_CLI::log(sprintf('    note: course %d %s', $courseId, $note));
            }
        }

        foreach ($summary['failures'] as $courseId => $message) {
            WP_CLI::warning(sprintf('Course %d could not be verified: %s', $courseId, $message));
        }

        if ($problemCount > 0 || $summary['failures'] !== []) {
            WP_CLI::error(sprintf(
                '%d problem(s) across %d course(s), %d unverifiable. Nothing was changed.',
                $problemCount,
                count($summary['reports']),
                count($summary['failures'])
            ));
            return;
        }

        WP_CLI::success(sprintf('%d course(s) match LearnDash.', count($summary['reports'])));
    }
}
