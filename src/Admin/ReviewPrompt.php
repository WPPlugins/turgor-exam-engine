<?php
declare(strict_types=1);

namespace Turgor\LMS\Admin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A single, polite request for a WordPress.org review.
 *
 * It follows the Plugin Team's rules for review requests: it appears only to
 * administrators, only on this plugin's own overview page, only after the
 * plugin has been in use for two weeks, it can be dismissed ("Maybe later"
 * for two weeks, "I already did" for good), it offers nothing in return and
 * asks everyone the same way - no filtering of happy users to the review page
 * and unhappy ones elsewhere. The link is a plain link; the plugin makes no
 * request to WordPress.org itself.
 */
final class ReviewPrompt
{
    public const ACTION = 'turgee_review_prompt';

    public const SINCE_OPTION = 'turgee_review_since';

    public const USER_META = 'turgee_review_prompt';

    public const REVIEW_URL = 'https://wordpress.org/support/plugin/turgor-exam-engine/reviews/?rate=5#new-post';

    private const DELAY = 14 * DAY_IN_SECONDS;

    public static function boot(): void
    {
        add_action('admin_init', [self::class, 'rememberFirstSeen']);
        add_action('admin_notices', [self::class, 'notice']);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
    }

    /**
     * Written the first time an admin screen loads after installing, so a
     * site that has had the plugin for years is asked once, not never.
     */
    public static function rememberFirstSeen(): void
    {
        add_option(self::SINCE_OPTION, time(), '', false);
    }

    /**
     * The decision, with the clock and the user's stored answer passed in.
     *
     * @param mixed $answer What the user last chose: 'done', a Unix time to stay quiet until, or nothing.
     */
    public static function isDue(int $firstSeen, int $now, $answer): bool
    {
        if ($firstSeen <= 0 || $now - $firstSeen < self::DELAY) {
            return false;
        }

        if ($answer === 'done') {
            return false;
        }

        return ! (is_numeric($answer) && (int) $answer > $now);
    }

    public static function notice(): void
    {
        $screen = get_current_screen();

        if ($screen === null || $screen->id !== 'toplevel_page_' . Menu::SLUG || ! current_user_can('manage_options')) {
            return;
        }

        $answer = get_user_meta(get_current_user_id(), self::USER_META, true);

        if (! self::isDue((int) get_option(self::SINCE_OPTION, 0), time(), $answer)) {
            return;
        }

        $link = static fn (string $choice): string => wp_nonce_url(
            add_query_arg(['action' => self::ACTION, 'choice' => $choice], admin_url('admin-post.php')),
            self::ACTION
        );

        printf(
            '<div class="notice notice-info is-dismissible"><p>%1$s</p><p><a class="button button-primary" href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a> <a class="button" href="%4$s">%5$s</a> <a class="button-link" href="%6$s">%7$s</a></p></div>',
            esc_html__('Thank you for using Turgor Exam Engine. If it has been useful, a short review on WordPress.org helps other teachers and schools find it.', 'turgor-exam-engine'),
            esc_url($link('review')),
            esc_html__('Leave a review', 'turgor-exam-engine'),
            esc_url($link('later')),
            esc_html__('Maybe later', 'turgor-exam-engine'),
            esc_url($link('done')),
            esc_html__('I already did', 'turgor-exam-engine')
        );
    }

    public static function handle(): void
    {
        check_admin_referer(self::ACTION);

        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to do that.', 'turgor-exam-engine'), '', ['response' => 403]);
        }

        $choice = isset($_GET['choice']) ? sanitize_key(wp_unslash($_GET['choice'])) : '';

        update_user_meta(
            get_current_user_id(),
            self::USER_META,
            $choice === 'later' ? time() + self::DELAY : 'done'
        );

        if ($choice === 'review') {
            // The review page on WordPress.org, a fixed address of ours.
            wp_redirect(self::REVIEW_URL); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed wordpress.org URL
            exit;
        }

        wp_safe_redirect(admin_url('admin.php?page=' . Menu::SLUG));
        exit;
    }
}
