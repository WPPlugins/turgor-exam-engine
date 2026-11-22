<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Access\Roles;
use Turgor\LMS\Schema\Tables;

/**
 * What is left of the old Questions screen: its address, and a notice.
 *
 * The question bank is the Studio now (Admin\Studio): the list, the editor and
 * the delete form that lived here are gone. The address they had -
 * admin.php?page=turgee-questions, bookmarked or linked from a note - still
 * works, and sends the visitor to the Studio, on the same question when the
 * address named one.
 *
 * On a site moved from LearnDash, QuestionBank also says so on LearnDash's own
 * question posts: the exam engine never reads those, so an edit there changes
 * nothing a student sees. The notice points at the question it stands for.
 */
final class QuestionBank
{
    public const SLUG = 'turgee-questions';

    public const CAPABILITY = Roles::MANAGE_QUESTIONS;

    public static function boot(): void
    {
        // Not admin_init: the old page is no longer registered, and WordPress
        // refuses an unregistered admin page (wp-admin/includes/menu.php)
        // before admin_init runs. This fires just before that refusal.
        add_action('admin_page_access_denied', [self::class, 'redirectOldScreen']);
        add_action('admin_notices', [self::class, 'learnDashQuestionNotice']);
    }

    /**
     * On a LearnDash question post's edit screen: this is not the question
     * students are given, and here is the one that is.
     *
     * The post stays editable - LearnDash may still be active and serving it
     * - but an edit here never reaches turgee_questions, which is all the
     * exam engine reads.
     */
    public static function learnDashQuestionNotice(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if ($screen === null || $screen->base !== 'post' || $screen->post_type !== Menu::LEARNDASH_QUESTIONS) {
            return;
        }

        $post = get_post();

        if ($post === null) {
            return;
        }

        global $wpdb;

        $questionId = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE question_post_id = %d',
            Tables::questions(),
            (int) $post->ID
        ));

        $link = $questionId > 0
            ? sprintf(
                ' <a href="%s">%s</a>',
                esc_url(self::editUrl($questionId)),
                esc_html__('Edit it in Turgor Exam Engine -> Questions', 'turgor-exam-engine')
            )
            : '';

        printf(
            '<div class="notice notice-warning"><p>%s%s</p></div>',
            esc_html__('This is LearnDash\'s copy of the question. Turgor Exam Engine does not read it, so changes saved here do not reach students.', 'turgor-exam-engine'),
            wp_kses_post($link)
        );
    }

    /** The Questions screen's old address, bookmarked or linked: the Studio now. */
    public static function redirectOldScreen(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing where to send a GET, not acting on it
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';

        if ($page !== self::SLUG || ! current_user_can(self::CAPABILITY)) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above
        wp_safe_redirect(self::redirectTarget(map_deep(wp_unslash($_GET), 'sanitize_text_field')));
        exit;
    }

    /** @param array<string, mixed> $query */
    public static function redirectTarget(array $query): string
    {
        $action     = isset($query['action']) && is_string($query['action']) ? sanitize_key($query['action']) : '';
        $questionId = absint($query['question'] ?? 0);

        if ($action === 'edit' && $questionId > 0) {
            return Studio::url('#/q/' . $questionId);
        }

        return $action === 'new' ? Studio::url('#/new') : Studio::url();
    }

    public static function url(): string
    {
        return Studio::url();
    }

    /** Where "edit this question" goes: Question Studio, open on that question. */
    public static function editUrl(int $questionId): string
    {
        return Studio::url('#/q/' . $questionId);
    }
}
