<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use Turgor\LMS\Write\Assignments;

/**
 * The assignment box under a lesson: the student's answer, its mark and the
 * feedback, and the form to write or rewrite it.
 *
 * Drawn only for a student who is already past the lesson's access check
 * (LessonPage appends it after that check). The submit handler checks access
 * again, because anybody can post to admin-post.php.
 */
final class AssignmentForm
{
    public const ACTION = 'turgee_assignment_submit';

    public const NONCE = 'turgee_assignment';

    public static function boot(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
    }

    public static function html(int $stepId, int $userId): string
    {
        if ($userId <= 0 || ! Assignments::enabled($stepId)) {
            return '';
        }

        $settings   = Assignments::settings($stepId);
        $submission = Assignments::submission($stepId, $userId);
        $graded     = $submission !== null && (string) $submission->status === 'graded';

        $out  = '<section class="tg-assignment">';
        $out .= '<h2 class="tg-assignment__title">' . esc_html__('Assignment', 'turgor-exam-engine') . '</h2>';
        $out .= self::notice();

        if ($graded) {
            $out .= '<p class="tg-assignment__mark">' . esc_html(sprintf(
                /* translators: 1: the mark, 2: the highest possible mark */
                __('Marked: %1$s out of %2$s', 'turgor-exam-engine'),
                (string) (float) $submission->score,
                (string) $settings['max']
            )) . '</p>';

            if (trim((string) $submission->feedback) !== '') {
                $out .= '<blockquote class="tg-assignment__feedback">' . nl2br(esc_html((string) $submission->feedback)) . '</blockquote>';
            }

            $out .= '<div class="tg-assignment__answer">' . wp_kses_post((string) $submission->body) . '</div>';

            return $out . '</section>';
        }

        if ($submission !== null) {
            $out .= '<p class="tg-assignment__status">' . esc_html__('Submitted. You can change your answer until it is marked.', 'turgor-exam-engine') . '</p>';
        }

        $out .= '<form method="post" class="tg-assignment__form" action="' . esc_url(admin_url('admin-post.php')) . '">';
        $out .= '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        $out .= '<input type="hidden" name="turgee_step" value="' . esc_attr((string) $stepId) . '">';
        $out .= wp_nonce_field(self::NONCE, '_wpnonce', true, false);
        $out .= '<p><label for="tg-assignment-body">' . esc_html__('Your answer', 'turgor-exam-engine') . '</label>'
            . '<textarea id="tg-assignment-body" name="turgee_answer" rows="10" required maxlength="' . esc_attr((string) Assignments::MAX_BODY) . '">'
            // The stored answer is escaped text with <br> for its line breaks.
            // Back to what the student typed, or every & and < they wrote
            // comes back as &amp; and &lt; and is escaped again on each save.
            . esc_textarea($submission === null ? '' : wp_specialchars_decode(wp_strip_all_tags((string) $submission->body), ENT_QUOTES))
            . '</textarea></p>';
        $out .= '<p><button type="submit" class="tg-assignment__submit">'
            . esc_html($submission === null ? __('Submit', 'turgor-exam-engine') : __('Update answer', 'turgor-exam-engine'))
            . '</button></p>';
        $out .= '</form></section>';

        return $out;
    }

    public static function handle(): void
    {
        $nonce  = isset($_POST['_wpnonce']) ? sanitize_key(wp_unslash($_POST['_wpnonce'])) : '';
        $stepId = isset($_POST['turgee_step']) ? absint($_POST['turgee_step']) : 0;
        $back   = $stepId > 0 ? (string) get_permalink($stepId) : home_url('/');

        if (wp_verify_nonce($nonce, self::NONCE) === false || get_current_user_id() <= 0) {
            wp_safe_redirect($back ?: home_url('/'));
            exit;
        }

        $answer = isset($_POST['turgee_answer']) ? wp_kses_post(wp_unslash($_POST['turgee_answer'])) : '';
        $result = 'saved';

        try {
            Assignments::submit(get_current_user_id(), $stepId, nl2br(esc_html(wp_strip_all_tags($answer))));
        } catch (RuntimeException) {
            $result = 'error';
        }

        wp_safe_redirect(add_query_arg('turgee_assignment', $result, $back ?: home_url('/')));
        exit;
    }

    private static function notice(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a display flag set by our own redirect, no action taken
        $flag = isset($_GET['turgee_assignment']) ? sanitize_key(wp_unslash($_GET['turgee_assignment'])) : '';

        if ($flag === 'saved') {
            return '<p class="tg-assignment__notice">' . esc_html__('Your answer was saved.', 'turgor-exam-engine') . '</p>';
        }

        if ($flag === 'error') {
            return '<p class="tg-assignment__notice tg-assignment__notice--error">'
                . esc_html__('Your answer could not be saved. It may be empty, too long, or already marked.', 'turgor-exam-engine') . '</p>';
        }

        return '';
    }
}
