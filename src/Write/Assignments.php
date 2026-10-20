<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use Turgor\LMS\Access\CourseAccess;
use Turgor\LMS\Schema\Tables;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages, not output; each place that displays one escapes it there (esc_html() in the grading screen)

/**
 * Assignments: a lesson or sub-lesson that asks for a written answer, marked by
 * a person.
 *
 * AN ASSIGNMENT IS A SETTING ON A STEP, NOT A NEW KIND OF CONTENT
 *
 * The instructions are the lesson's own text. Turning the setting on adds a
 * submission box under the lesson and a row in the grading screen. That keeps
 * courses, access, drip and progress working exactly as they do for any lesson.
 *
 * ONE SUBMISSION PER STUDENT PER STEP
 *
 * A student can rewrite their answer until it is marked. After that it is
 * final here; rounds of resubmission, rubrics, files and peer review are for
 * add-ons, which use the actions below.
 *
 * Text only. A file a student uploads would sit in the public media library, so
 * attachments need private storage and belong in an add-on.
 *
 * Actions: turgee_assignment_submitted( $userId, $stepId, $submissionId ) and
 * turgee_assignment_graded( $submissionId, $userId, $stepId, $score, $max ).
 */
final class Assignments
{
    public const META = '_turgee_assignment';

    public const DEFAULT_MAX = 10.0;

    public const MAX_BODY = 20000;

    /**
     * @return array{enabled:bool, max:float}
     */
    public static function settings(int $stepId): array
    {
        $meta = get_post_meta($stepId, self::META, true);
        $meta = is_array($meta) ? $meta : [];
        $max  = isset($meta['max']) && is_numeric($meta['max']) && (float) $meta['max'] > 0 ? (float) $meta['max'] : self::DEFAULT_MAX;

        return ['enabled' => ! empty($meta['enabled']), 'max' => $max];
    }

    public static function saveSettings(int $stepId, bool $enabled, float $max): void
    {
        if (! $enabled && ! get_post_meta($stepId, self::META, true)) {
            return;
        }

        update_post_meta($stepId, self::META, [
            'enabled' => $enabled ? 1 : 0,
            'max'     => $max > 0 ? $max : self::DEFAULT_MAX,
        ]);
    }

    public static function enabled(int $stepId): bool
    {
        return self::settings($stepId)['enabled'];
    }

    public static function submission(int $stepId, int $userId): ?object
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE step_id = %d AND user_id = %d',
            Tables::assignmentSubmissions(),
            $stepId,
            $userId
        ));

        return $row ?: null;
    }

    public static function find(int $submissionId): ?object
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id = %d',
            Tables::assignmentSubmissions(),
            $submissionId
        ));

        return $row ?: null;
    }

    /**
     * Saves a student's answer, replacing an earlier unmarked one.
     *
     * @throws RuntimeException With a message fit to show the student.
     */
    public static function submit(int $userId, int $stepId, string $body): int
    {
        global $wpdb;

        if ($userId <= 0 || ! self::enabled($stepId) || ! CourseAccess::userCanReadStep($userId, $stepId)) {
            throw new RuntimeException(__('You cannot submit to this assignment.', 'turgor-exam-engine'));
        }

        $body = wp_kses_post($body);

        if (! QuestionWriter::hasContent($body)) {
            throw new RuntimeException(__('Write your answer before submitting.', 'turgor-exam-engine'));
        }

        if (mb_strlen($body) > self::MAX_BODY) {
            throw new RuntimeException(__('Your answer is too long.', 'turgor-exam-engine'));
        }

        $existing = self::submission($stepId, $userId);
        $now      = gmdate('Y-m-d H:i:s');

        if ($existing !== null) {
            if ((string) $existing->status === 'graded') {
                throw new RuntimeException(__('This assignment has already been marked.', 'turgor-exam-engine'));
            }

            $wpdb->update(
                Tables::assignmentSubmissions(),
                ['body' => $body, 'submitted_at' => $now],
                ['id' => (int) $existing->id]
            );

            $id = (int) $existing->id;
        } else {
            $inserted = $wpdb->insert(Tables::assignmentSubmissions(), [
                'step_id'      => $stepId,
                'user_id'      => $userId,
                'body'         => $body,
                'status'       => 'submitted',
                'submitted_at' => $now,
            ]);

            if ($inserted === false) {
                throw new RuntimeException(__('Could not save your answer. Please try again.', 'turgor-exam-engine'));
            }

            $id = (int) $wpdb->insert_id;
        }

        /**
         * Fires after a student saves an assignment answer.
         *
         * @param int $userId       Student.
         * @param int $stepId       Lesson or sub-lesson.
         * @param int $submissionId Submission row.
         */
        do_action('turgee_assignment_submitted', $userId, $stepId, $id);

        return $id;
    }

    /**
     * Marks a submission. Can be called again to change the mark.
     *
     * @throws RuntimeException If the submission is missing or the score is out of range.
     */
    public static function grade(int $submissionId, int $graderId, float $score, string $feedback): void
    {
        global $wpdb;

        $submission = self::find($submissionId);

        if ($submission === null) {
            throw new RuntimeException(__('That submission no longer exists.', 'turgor-exam-engine'));
        }

        $stepId = (int) $submission->step_id;
        $max    = self::settings($stepId)['max'];

        if ($score < 0 || $score > $max) {
            throw new RuntimeException(sprintf(
                /* translators: %s: the highest mark for the assignment */
                __('The mark must be between 0 and %s.', 'turgor-exam-engine'),
                (string) $max
            ));
        }

        $wpdb->update(
            Tables::assignmentSubmissions(),
            [
                'status'    => 'graded',
                'score'     => $score,
                'feedback'  => sanitize_textarea_field($feedback),
                'graded_by' => $graderId,
                'graded_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $submissionId]
        );

        /**
         * Fires after a submission is marked.
         *
         * @param int   $submissionId Submission row.
         * @param int   $userId       Student.
         * @param int   $stepId       Lesson or sub-lesson.
         * @param float $score        The mark given.
         * @param float $max          The highest possible mark.
         */
        do_action('turgee_assignment_graded', $submissionId, (int) $submission->user_id, $stepId, $score, $max);
    }
}
