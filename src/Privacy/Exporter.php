<?php
declare(strict_types=1);

namespace Turgor\LMS\Privacy;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Schema\Tables;

/**
 * Tools > Export Personal Data, for everything the plugin keeps about a
 * student: quiz attempts and the answers they typed, course progress and
 * enrollment, time on lessons, ratings and reports they wrote, and what they
 * have been granted access to.
 *
 * PAGING: WordPress calls an exporter again with page 2, 3 ... until it
 * returns done. A student can have thousands of attempts, so attempts (and
 * their answers) are read PER_PAGE at a time. Everything else is small and is
 * exported once, with page 1.
 *
 * Payment records (entitlements) are exported here even though the eraser
 * keeps them: they are the student's data and they have a right to see it.
 */
final class Exporter
{
    public const PER_PAGE = 20;

    /**
     * @return array{data: list<array{group_id:string, group_label:string, item_id:string, data:list<array{name:string, value:string}>}>, done: bool}
     */
    public static function export(string $email, int $page = 1): array
    {
        $user = get_user_by('email', $email);

        if (! $user instanceof \WP_User) {
            return ['data' => [], 'done' => true];
        }

        $page  = max(1, $page);
        $items = [];

        [$attemptItems, $answerItems, $count] = self::attempts((int) $user->ID, $page);

        if ($page === 1) {
            $items = array_merge(
                self::progress((int) $user->ID),
                self::time((int) $user->ID),
                self::feedback((int) $user->ID),
                self::assignments((int) $user->ID),
                self::access((int) $user->ID)
            );
        }

        return [
            'data' => array_merge($items, $attemptItems, $answerItems),
            'done' => $count < self::PER_PAGE,
        ];
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: int}
     */
    private static function attempts(int $userId, int $page): array
    {
        global $wpdb;

        $attempts = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT a.*, z.quiz_post_id FROM %i a LEFT JOIN %i z ON z.id = a.quiz_id WHERE a.user_id = %d ORDER BY a.id ASC LIMIT %d OFFSET %d',
            Tables::attempts(),
            Tables::quizzes(),
            $userId,
            self::PER_PAGE,
            ($page - 1) * self::PER_PAGE
        ));

        $attemptItems = [];
        $answerItems  = [];

        foreach ($attempts as $attempt) {
            $title = $attempt->quiz_post_id === null ? '' : get_the_title((int) $attempt->quiz_post_id);

            $attemptItems[] = self::item('turgee-attempts', __('Quiz attempts', 'turgor-exam-engine'), 'attempt-' . $attempt->id, [
                __('Quiz', 'turgor-exam-engine')      => $title !== '' ? $title : '#' . $attempt->quiz_id,
                __('Started', 'turgor-exam-engine')   => (string) $attempt->started_at,
                __('Submitted', 'turgor-exam-engine') => (string) ($attempt->submitted_at ?? ''),
                __('Status', 'turgor-exam-engine')    => (string) $attempt->status,
                __('Score', 'turgor-exam-engine')     => (string) ($attempt->score ?? ''),
                __('Out of', 'turgor-exam-engine')    => (string) ($attempt->max_score ?? ''),
            ]);
        }

        if ($attempts !== []) {
            $ids     = array_map(static fn (object $a): int => (int) $a->id, $attempts);
            $holders = implode(',', array_fill(0, count($ids), '%d'));

            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $holders is only a run of %d placeholders
            $answers = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT aa.*, q.title AS question_title, q.text AS question_text
                   FROM %i aa LEFT JOIN %i q ON q.id = aa.question_id
                  WHERE aa.attempt_id IN ({$holders}) ORDER BY aa.id ASC",
                Tables::attemptAnswers(),
                Tables::questions(),
                ...$ids
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

            foreach ($answers as $answer) {
                $question = (string) ($answer->question_title !== '' && $answer->question_title !== null ? $answer->question_title : $answer->question_text);

                $answerItems[] = self::item('turgee-answers', __('Quiz answers', 'turgor-exam-engine'), 'answer-' . $answer->id, [
                    __('Attempt', 'turgor-exam-engine')        => '#' . $answer->attempt_id,
                    __('Question', 'turgor-exam-engine')       => wp_strip_all_tags(mb_substr($question, 0, 200)),
                    __('Answer typed', 'turgor-exam-engine')   => (string) ($answer->filled ?? ''),
                    __('Options chosen', 'turgor-exam-engine') => (string) ($answer->selected ?? ''),
                    __('Points', 'turgor-exam-engine')         => (string) ($answer->points_awarded ?? ''),
                    __('Correct', 'turgor-exam-engine')        => $answer->is_correct === null ? '' : ((int) $answer->is_correct === 1 ? __('Yes', 'turgor-exam-engine') : __('No', 'turgor-exam-engine')),
                ]);
            }
        }

        return [$attemptItems, $answerItems, count($attempts)];
    }

    /** @return list<array<string, mixed>> */
    private static function progress(int $userId): array
    {
        global $wpdb;

        $items = [];

        foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC', Tables::enrollment(), $userId)) as $row) {
            $items[] = self::item('turgee-progress', __('Course progress', 'turgor-exam-engine'), 'enrollment-' . $row->id, [
                __('Enrolled in course', 'turgor-exam-engine') => get_the_title((int) $row->course_id) ?: '#' . $row->course_id,
                __('Since', 'turgor-exam-engine')              => (string) $row->started_at,
                __('Expires', 'turgor-exam-engine')            => (string) ($row->expires_at ?? ''),
                __('How', 'turgor-exam-engine')                => (string) $row->source,
            ]);
        }

        foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC', Tables::progress(), $userId)) as $row) {
            $items[] = self::item('turgee-progress', __('Course progress', 'turgor-exam-engine'), 'step-' . $row->id, [
                __('Course', 'turgor-exam-engine')    => get_the_title((int) $row->course_id) ?: '#' . $row->course_id,
                __('Step', 'turgor-exam-engine')      => (get_the_title((int) $row->step_id) ?: '#' . $row->step_id) . ' (' . $row->step_type . ')',
                __('Status', 'turgor-exam-engine')    => (string) $row->status,
                __('Completed', 'turgor-exam-engine') => (string) ($row->completed_at ?? ''),
            ]);
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private static function time(int $userId): array
    {
        global $wpdb;

        $items = [];

        foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC', Tables::timeLog(), $userId)) as $row) {
            $items[] = self::item('turgee-time', __('Time on lessons', 'turgor-exam-engine'), 'time-' . $row->id, [
                __('Lesson', 'turgor-exam-engine')  => get_the_title((int) $row->step_id) ?: '#' . $row->step_id,
                __('Seconds', 'turgor-exam-engine') => (string) $row->seconds,
                __('Updated', 'turgor-exam-engine') => (string) $row->updated_at,
            ]);
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private static function feedback(int $userId): array
    {
        global $wpdb;

        $items = [];

        foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC', Tables::ratings(), $userId)) as $row) {
            $items[] = self::item('turgee-feedback', __('Ratings and reports', 'turgor-exam-engine'), 'rating-' . $row->id, [
                __('Rated', 'turgor-exam-engine')   => get_the_title((int) $row->subject_id) ?: $row->subject_type . ' #' . $row->subject_id,
                __('Score', 'turgor-exam-engine')   => (string) $row->score,
                __('Comment', 'turgor-exam-engine') => (string) ($row->comment ?? ''),
                __('Date', 'turgor-exam-engine')    => (string) $row->created_at,
            ]);
        }

        foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC', Tables::contentReports(), $userId)) as $row) {
            $items[] = self::item('turgee-feedback', __('Ratings and reports', 'turgor-exam-engine'), 'report-' . $row->id, [
                __('Reported', 'turgor-exam-engine') => $row->context . ' #' . $row->subject_id,
                __('Reason', 'turgor-exam-engine')   => (string) $row->reason,
                __('Comment', 'turgor-exam-engine')  => (string) $row->comment,
                __('Date', 'turgor-exam-engine')     => (string) $row->created_at,
            ]);
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private static function assignments(int $userId): array
    {
        global $wpdb;

        $items = [];

        foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC', Tables::assignmentSubmissions(), $userId)) as $row) {
            $items[] = self::item('turgee-assignments', __('Assignments', 'turgor-exam-engine'), 'assignment-' . $row->id, [
                __('Assignment', 'turgor-exam-engine') => get_the_title((int) $row->step_id) ?: '#' . $row->step_id,
                __('Answer', 'turgor-exam-engine')     => wp_strip_all_tags((string) $row->body),
                __('Mark', 'turgor-exam-engine')       => $row->score === null ? '' : (string) $row->score,
                __('Feedback', 'turgor-exam-engine')   => (string) ($row->feedback ?? ''),
                __('Submitted', 'turgor-exam-engine')  => (string) $row->submitted_at,
            ]);
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private static function access(int $userId): array
    {
        global $wpdb;

        $items = [];

        foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC', Tables::entitlements(), $userId)) as $row) {
            $items[] = self::item('turgee-access', __('Course access and purchases', 'turgor-exam-engine'), 'entitlement-' . $row->id, [
                __('Course', 'turgor-exam-engine')  => get_the_title((int) $row->course_id) ?: '#' . $row->course_id,
                __('Source', 'turgor-exam-engine')  => (string) $row->source,
                __('Reference', 'turgor-exam-engine') => (string) ($row->source_ref ?? ''),
                __('Granted', 'turgor-exam-engine') => (string) $row->granted_at,
                __('Expires', 'turgor-exam-engine') => (string) ($row->expires_at ?? ''),
                __('Revoked', 'turgor-exam-engine') => (string) ($row->revoked_at ?? ''),
            ]);
        }

        foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC', Tables::playPurchaseLog(), $userId)) as $row) {
            $items[] = self::item('turgee-access', __('Course access and purchases', 'turgor-exam-engine'), 'play-' . $row->id, [
                __('Google Play product', 'turgor-exam-engine') => (string) $row->play_product_id,
                __('Status', 'turgor-exam-engine')              => (string) $row->status,
                __('Date', 'turgor-exam-engine')                => (string) $row->created_at,
            ]);
        }

        return $items;
    }

    /**
     * @param array<string, string> $fields
     * @return array{group_id:string, group_label:string, item_id:string, data:list<array{name:string, value:string}>}
     */
    private static function item(string $groupId, string $groupLabel, string $itemId, array $fields): array
    {
        $data = [];

        foreach ($fields as $name => $value) {
            $data[] = ['name' => (string) $name, 'value' => (string) $value];
        }

        return ['group_id' => $groupId, 'group_label' => $groupLabel, 'item_id' => $itemId, 'data' => $data];
    }
}
