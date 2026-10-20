<?php
declare(strict_types=1);

namespace Turgor\LMS\Write;

if (! defined('ABSPATH')) {
    exit;
}

use Throwable;

/**
 * Rule-based email on a quiz result or a new course grant - the exact gap
 * the LearnDash-parity audit named under LearnDash LMS - Notifications:
 * "only certificate emails exist; no rule-based 'email on quiz fail' type
 * engine." CertificateMailer already covers course completion (see its
 * own docblock); this covers what nothing else on the site announces:
 * a quiz being graded, and a student gaining access to a course.
 *
 * OFF BY DEFAULT, LIKE EVERY OTHER SWITCH THIS PLUGIN SHIPS. the site owner is
 * building this for thousands of installs, not one site - a fresh install
 * of a generic LMS must not start emailing students the moment it is
 * activated.
 *
 * EVERY FAILURE IS CAUGHT AND LOGGED, NEVER THROWN, the same rule
 * CertificateMailer follows and for the same reason: this runs from each
 * event's own post-commit, best-effort zone, where the fact being
 * announced is already safely recorded by the time this listener runs at
 * all - a broken mail server must never surface as anything the student
 * notices.
 *
 * MERGE TAGS ARE THE WHOLE CUSTOMISATION SURFACE, not a template engine.
 * They cover what an admin actually wants to say without this plugin
 * growing a second WordPress inside itself to say it.
 *
 * enrollment_granted LISTENS TO ONE WRITE PATH, DELIBERATELY NOT ALL OF
 * THEM. EntitlementGrant::grant() is the single place a live purchase -
 * WooCommerce (WooPurchaseGrant) or Google Play (UnlockCourse) today,
 * and any future manual-grant admin action for free - actually turns
 * into access, so it is the one place this can hook without missing a
 * source. What it does NOT cover: EntitlementGrant::reconcileProductAddition()
 * (an admin adding a course to a product existing owners already hold -
 * skipped because de-duplicating one notification per USER across
 * possibly several of their own separate purchases needs real thought,
 * not a rushed guess) and the bulk migration importers under src/Import
 * (EnrollmentImporter, GroupAccessImporter - one-time historical writes
 * for data that already existed in LearnDash; notifying on those would
 * email every student on the site about access they have had for
 * months). Both are real, bounded gaps, not an oversight.
 */
final class Notifications
{
    public const OPTION = 'turgee_notifications';

    public const EVENTS = ['quiz_passed', 'quiz_failed', 'enrollment_granted', 'course_completed', 'assignment_graded'];

    /**
     * @var array<string, array{subject:string, body:string}>
     */
    private const DEFAULTS = [
        'quiz_passed' => [
            'subject' => 'You passed {quiz_title}',
            'body'    => "Hi {student_name},\n\nGreat work - you scored {percent}% "
                . "({score}/{max_score}) on {quiz_title} and passed.\n\n{site_name}",
        ],
        'quiz_failed' => [
            'subject' => 'Your attempt at {quiz_title}',
            'body'    => "Hi {student_name},\n\nYou scored {percent}% ({score}/{max_score}) on "
                . "{quiz_title}, which did not reach the passing mark this time. You are "
                . "welcome to try again.\n\n{site_name}",
        ],
        'enrollment_granted' => [
            'subject' => "You're enrolled: {course_titles}",
            'body'    => "Hi {student_name},\n\nYou now have access to: {course_titles}.\n\n{site_name}",
        ],
        'course_completed' => [
            'subject' => 'You completed {course_title}',
            'body'    => "Hi {student_name},\n\nCongratulations - you have completed {course_title}.\n\n{site_name}",
        ],
        'assignment_graded' => [
            'subject' => 'Your assignment has been marked: {assignment_title}',
            'body'    => "Hi {student_name},\n\nYour assignment {assignment_title} has been marked. You scored {score} out of {max_score}.\n\n{feedback}\n\n{site_name}",
        ],
    ];

    public static function boot(): void
    {
        add_action('turgee_quiz_graded', [self::class, 'onQuizGraded'], 10, 6);
        add_action('turgee_entitlement_granted', [self::class, 'onEntitlementGranted'], 10, 2);
        add_action('turgee_course_completed', [self::class, 'onCourseCompleted'], 10, 2);
        add_action('turgee_assignment_graded', [self::class, 'onAssignmentGraded'], 10, 5);
    }

    public static function enabled(string $event): bool
    {
        return (self::stored()[$event]['enabled'] ?? false) === true;
    }

    public static function setEnabled(string $event, bool $enabled): void
    {
        $all = self::stored();
        $all[$event]['enabled'] = $enabled;
        update_option(self::OPTION, $all, false);
    }

    /**
     * The template actually in effect: whatever an admin saved, or the
     * built-in default when they never customised it or cleared the
     * field back to blank.
     *
     * @return array{subject:string, body:string}
     */
    public static function template(string $event): array
    {
        $default = self::DEFAULTS[$event] ?? ['subject' => '', 'body' => ''];
        $stored  = self::stored()[$event] ?? [];

        return [
            'subject' => trim((string) ($stored['subject'] ?? '')) !== ''
                ? (string) $stored['subject']
                : $default['subject'],
            'body' => trim((string) ($stored['body'] ?? '')) !== ''
                ? (string) $stored['body']
                : $default['body'],
        ];
    }

    /**
     * Blank fields are stored as blank, not skipped - the same rule
     * ToolsPage::savePlaySettings() already follows, for the same reason:
     * clearing the form and saving is how an admin reverts to the
     * built-in wording, and silently keeping the old value would make
     * that impossible from the UI.
     */
    public static function setTemplate(string $event, string $subject, string $body): void
    {
        $all = self::stored();
        $all[$event]['subject'] = trim($subject);
        $all[$event]['body']    = trim($body);
        update_option(self::OPTION, $all, false);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function stored(): array
    {
        $value = get_option(self::OPTION, []);

        return is_array($value) ? $value : [];
    }

    public static function onQuizGraded(
        int $userId,
        int $quizId,
        int $attemptId,
        bool $passed,
        float $score,
        float $maxScore
    ): void {
        unset($attemptId);

        try {
            self::sendQuizResultOrThrow($userId, $quizId, $passed, $score, $maxScore);
        } catch (Throwable $e) {
            self::reportFailure(sprintf(
                'quiz notification failed for user %d, quiz %d: %s',
                $userId,
                $quizId,
                $e->getMessage()
            ));
        }
    }

    private static function sendQuizResultOrThrow(
        int $userId,
        int $quizId,
        bool $passed,
        float $score,
        float $maxScore
    ): void {
        $event = $passed ? 'quiz_passed' : 'quiz_failed';

        if (! self::enabled($event)) {
            return;
        }

        $user = get_userdata($userId);

        if ($user === false || $user->user_email === '') {
            return;
        }

        $percent  = $maxScore > 0.0 ? round(($score / $maxScore) * 100, 2) : 0.0;
        $template = self::template($event);

        $tags = [
            '{student_name}' => $user->display_name,
            '{quiz_title}'   => (string) get_the_title($quizId),
            '{percent}'      => (string) $percent,
            '{score}'        => (string) $score,
            '{max_score}'    => (string) $maxScore,
            '{site_name}'    => (string) get_bloginfo('name'),
        ];

        wp_mail(
            $user->user_email,
            strtr($template['subject'], $tags),
            strtr($template['body'], $tags)
        );
    }

    /**
     * @param int[] $courseIds
     */
    public static function onEntitlementGranted(int $userId, array $courseIds): void
    {
        try {
            self::sendEnrollmentOrThrow($userId, $courseIds);
        } catch (Throwable $e) {
            self::reportFailure(sprintf(
                'enrollment notification failed for user %d: %s',
                $userId,
                $e->getMessage()
            ));
        }
    }

    /**
     * A notification email that could not be sent. Fires an action a site
     * can hook to record it, and writes to the PHP error log only while
     * WP_DEBUG_LOG is on - never on a production site's default settings.
     */
    private static function reportFailure(string $message): void
    {
        /**
         * Fires when a student notification email could not be sent.
         *
         * @param string $message What failed, and why.
         */
        do_action('turgee_notification_failed', $message);

        if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only with WP_DEBUG_LOG on, for a site debugging its own mail setup
            error_log('turgor-exam-engine: ' . $message);
        }
    }

    public static function onAssignmentGraded(int $submissionId, int $userId, int $stepId, float $score, float $max): void
    {
        $submission = Assignments::find($submissionId);

        self::sendEvent('assignment_graded', $userId, [
            '{assignment_title}' => (string) get_the_title($stepId),
            '{score}'            => (string) $score,
            '{max_score}'        => (string) $max,
            '{feedback}'         => $submission === null ? '' : (string) $submission->feedback,
        ]);
    }

    public static function onCourseCompleted(int $userId, int $courseId): void
    {
        self::sendEvent('course_completed', $userId, [
            '{course_title}' => (string) get_the_title($courseId),
        ]);
    }

    /**
     * Sends one of the simple per-student emails: the event's own template,
     * its merge tags and the student's name and the site name added. Nothing
     * is sent when the event is off or the student has no address. A failure
     * is reported through the same hook as every other email and never stops
     * the action that caused it.
     *
     * @param array<string, string> $tags Merge tags specific to the event, braces included.
     */
    public static function sendEvent(string $event, int $userId, array $tags): void
    {
        if (! self::enabled($event)) {
            return;
        }

        try {
            $user = get_userdata($userId);

            if ($user === false || $user->user_email === '') {
                return;
            }

            $template = self::template($event);
            $tags    += [
                '{student_name}' => $user->display_name,
                '{site_name}'    => (string) get_bloginfo('name'),
            ];

            wp_mail(
                $user->user_email,
                strtr($template['subject'], $tags),
                strtr($template['body'], $tags)
            );
        } catch (Throwable $e) {
            self::reportFailure(sprintf('%s notification failed for user %d: %s', $event, $userId, $e->getMessage()));
        }
    }

    /**
     * @param int[] $courseIds
     */
    private static function sendEnrollmentOrThrow(int $userId, array $courseIds): void
    {
        if (! self::enabled('enrollment_granted') || $courseIds === []) {
            return;
        }

        $user = get_userdata($userId);

        if ($user === false || $user->user_email === '') {
            return;
        }

        $titles = array_map(
            static fn (int $courseId): string => (string) get_the_title($courseId),
            $courseIds
        );

        $template = self::template('enrollment_granted');

        $tags = [
            '{student_name}'  => $user->display_name,
            '{course_titles}' => implode(', ', $titles),
            '{site_name}'     => (string) get_bloginfo('name'),
        ];

        wp_mail(
            $user->user_email,
            strtr($template['subject'], $tags),
            strtr($template['body'], $tags)
        );
    }
}
