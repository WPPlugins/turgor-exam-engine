<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

use Turgor\LMS\Api\Routes;
use Turgor\LMS\Assets;

/**
 * Loads the popup for visitors who are not signed in. Skipped for signed-in
 * users (nothing to open) and when the site uses its own login system - see
 * Auth::popupEnabled().
 */
final class AuthAssets
{
    public static function boot(): void
    {
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
    }

    /**
     * The show/hide password button, for the [turgee_login] page and the
     * popup alike. Safe to call more than once.
     */
    public static function enqueuePasswordToggle(): void
    {
        wp_enqueue_script(
            'turgee-password-toggle',
            Assets::url() . 'password-toggle.js',
            [],
            Assets::version('password-toggle.js'),
            ['in_footer' => true, 'strategy' => 'defer']
        );

        wp_localize_script('turgee-password-toggle', 'turgeePasswordToggle', [
            'show' => __('Show password', 'turgor-exam-engine'),
            'hide' => __('Hide password', 'turgor-exam-engine'),
        ]);
    }

    public static function enqueue(): void
    {
        if (is_user_logged_in() || ! Auth::popupEnabled()) {
            return;
        }

        wp_enqueue_style('turgee-login', Assets::url() . 'login.css', [], Assets::version('login.css'));
        wp_enqueue_style('turgee-auth', Assets::url() . 'auth.css', ['turgee-login'], Assets::version('auth.css'));
        self::enqueuePasswordToggle();
        wp_enqueue_script(
            'turgee-auth',
            Assets::url() . 'auth.js',
            [],
            Assets::version('auth.js'),
            ['in_footer' => true, 'strategy' => 'defer']
        );

        wp_localize_script('turgee-auth', 'turgeeAuth', [
            'screenUrl' => rest_url(Routes::NAMESPACE . '/auth/screen'),
            'submitUrl' => rest_url(Routes::NAMESPACE . '/auth/submit'),
            'label'     => __('Sign in', 'turgor-exam-engine'),
            'close'     => __('Close', 'turgor-exam-engine'),
            'working'   => __('Please wait...', 'turgor-exam-engine'),
            'error'     => __('Something went wrong. Please try again.', 'turgor-exam-engine'),
        ]);
    }
}
