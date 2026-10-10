<?php
declare(strict_types=1);

namespace Turgor\LMS\Read;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Which lessons in a course are free previews, and under what rule.
 *
 * TWO CONSUMERS, ONE ANSWER
 *
 * CourseAccess::userCanReadStep() asks requiresLoginFor() to decide whether a
 * click actually opens the lesson - the real gate. CourseContent asks
 * forCourse() to decide whether to draw a "Free preview" badge instead of a
 * lock. Both read the same rows so the badge and the gate cannot disagree,
 * the same discipline CourseAccess's own docblock insists on for course-level
 * access.
 *
 * A LESSON SHARED BETWEEN TWO COURSES CAN BE A SAMPLE IN ONE AND NOT THE
 * OTHER
 *
 * turgee_lesson_samples is keyed on (course_id, lesson_id), matching how
 * CourseAccess::courseIdsForStep() already treats a shared lesson as
 * belonging to every course that lists it. requiresLoginFor() takes every
 * course a step belongs to and grants the LEAST restrictive rule found -
 * consistent with userCanReadStep() itself, which already grants access on
 * ANY course that allows it rather than requiring all of them to agree.
 */
final class LessonSampleReader
{
    /**
     * @return array<int, array{requires_login:bool}> keyed by lesson_id
     */
    public static function forCourse(int $courseId): array
    {
        global $wpdb;

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT lesson_id, requires_login FROM %i
              WHERE course_id = %d',
            Tables::lessonSamples(),
            $courseId
        ));

        $out = [];

        foreach ($rows as $row) {
            $out[(int) $row->lesson_id] = ['requires_login' => (int) $row->requires_login === 1];
        }

        return $out;
    }

    /**
     * Null when $lessonId is not a sample in any of $courseIds. Otherwise the
     * requires_login rule to apply - false ("anyone") if any matching course
     * allows it, even if another marks the same lesson login-required.
     *
     * @param int[] $courseIds
     */
    public static function requiresLoginFor(int $lessonId, array $courseIds): ?bool
    {
        if ($lessonId <= 0 || $courseIds === []) {
            return null;
        }

        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($courseIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders only holds %d/%s placeholders, one per value passed to prepare()
        $rows = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT requires_login FROM %i
              WHERE lesson_id = %d AND course_id IN ({$placeholders})",
            Tables::lessonSamples(),
            $lessonId,
            ...$courseIds
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        if ($rows === []) {
            return null;
        }

        foreach ($rows as $requiresLogin) {
            if ((int) $requiresLogin === 0) {
                return false;
            }
        }

        return true;
    }
}
