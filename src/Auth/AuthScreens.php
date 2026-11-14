<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The login, signup and forgot-password forms, rendered once for both the
 * `[turgee_login]` page and the popup.
 *
 * NO NONCE ON THESE FORMS, ON PURPOSE. wp-login.php has none either, and a
 * nonce printed into a page that a cache plugin stores goes stale and makes
 * the form fail for the next visitor. Protection is the rate limiter, the
 * honeypot, and core's own credential checks. (The page's reset form keeps
 * its nonce - see Render\FrontEndLogin.)
 *
 * LINKS WORK WITHOUT JS. Every link to another view has a real href into the
 * page (`?turgee_action=...`) and a data-tg-auth-view attribute; the popup's
 * script intercepts the attribute, a page just follows the href.
 */
final class AuthScreens
{
    public static function render(string $view, string $returnTo, ?AuthResult $notice, string $baseUrl): string
    {
        if ($view === 'signup' && ! Signup::enabled()) {
            $view = 'login';
        }

        if (! in_array($view, AuthFlow::VIEWS, true)) {
            $view = 'login';
        }

        $body = match ($view) {
            'signup' => self::signupForm($returnTo, $baseUrl),
            'forgot' => self::forgotForm($returnTo, $baseUrl),
            default  => self::loginForm($returnTo, $baseUrl),
        };

        return '<div class="tg-login tg-auth tg-auth--' . esc_attr($view) . '">'
            . self::notice($notice)
            . $body
            . '</div>';
    }

    private static function loginForm(string $returnTo, string $baseUrl): string
    {
        $html  = '<form method="post" class="tg-auth-form">';
        $html .= self::hidden($returnTo, 'login');
        $html .= '<p><label>' . esc_html__('Username or email address', 'turgor-exam-engine') . '<br>'
            . '<input type="text" name="user_login" required autocomplete="username"></label></p>';
        $html .= '<p><label>' . esc_html__('Password', 'turgor-exam-engine') . '<br>'
            . '<input type="password" name="user_pass" required autocomplete="current-password"></label></p>';
        $html .= '<p><label class="tg-auth__remember"><input type="checkbox" name="rememberme" value="forever"> '
            . esc_html__('Remember me', 'turgor-exam-engine') . '</label></p>';
        $html .= self::capture('turgee_auth_form_fields', 'login', 'tg-auth__extra', $returnTo);
        $html .= '<p><button type="submit" class="button">' . esc_html__('Sign in', 'turgor-exam-engine') . '</button></p>';
        $html .= '</form>';
        $html .= self::capture('turgee_auth_social_buttons', 'login', 'tg-auth__social', $returnTo);
        $html .= '<p class="tg-login__lost">' . self::viewLink('forgot', __('Forgot your password, or never set one?', 'turgor-exam-engine'), $baseUrl, $returnTo) . '</p>';

        if (Signup::enabled()) {
            $html .= '<p class="tg-auth__switch">' . esc_html__('New here?', 'turgor-exam-engine') . ' '
                . self::viewLink('signup', __('Create an account', 'turgor-exam-engine'), $baseUrl, $returnTo) . '</p>';
        }

        return $html;
    }

    private static function signupForm(string $returnTo, string $baseUrl): string
    {
        $html  = '<form method="post" class="tg-auth-form">';
        $html .= self::hidden($returnTo, 'signup');
        $html .= '<p class="tg-auth__hp" aria-hidden="true"><label>' . esc_html__('Leave this empty', 'turgor-exam-engine')
            . '<input type="text" name="turgee_website" tabindex="-1" autocomplete="off"></label></p>';
        $html .= '<p><label>' . esc_html__('Email address', 'turgor-exam-engine') . '<br>'
            . '<input type="email" name="email" required autocomplete="email"></label></p>';
        $html .= '<p><label>' . esc_html__('Username (optional)', 'turgor-exam-engine') . '<br>'
            . '<input type="text" name="username" autocomplete="username"></label></p>';
        $html .= '<p><label>' . esc_html__('Password', 'turgor-exam-engine') . '<br>'
            . '<input type="password" name="pass1" required minlength="8" autocomplete="new-password"></label></p>';
        $html .= '<p><label>' . esc_html__('Confirm password', 'turgor-exam-engine') . '<br>'
            . '<input type="password" name="pass2" required minlength="8" autocomplete="new-password"></label></p>';
        $html .= self::capture('turgee_auth_form_fields', 'signup', 'tg-auth__extra', $returnTo);
        $html .= '<p><button type="submit" class="button">' . esc_html__('Create account', 'turgor-exam-engine') . '</button></p>';
        $html .= '</form>';
        $html .= self::capture('turgee_auth_social_buttons', 'signup', 'tg-auth__social', $returnTo);
        $html .= '<p class="tg-auth__switch">' . esc_html__('Already have an account?', 'turgor-exam-engine') . ' '
            . self::viewLink('login', __('Sign in', 'turgor-exam-engine'), $baseUrl, $returnTo) . '</p>';

        return $html;
    }

    private static function forgotForm(string $returnTo, string $baseUrl): string
    {
        $html  = '<form method="post" class="tg-auth-form">';
        $html .= self::hidden('', 'forgot');
        $html .= '<p><label>' . esc_html__('Username or email address', 'turgor-exam-engine') . '<br>'
            . '<input type="text" name="user_login" required autocomplete="username"></label></p>';
        $html .= self::capture('turgee_auth_form_fields', 'forgot', 'tg-auth__extra');
        $html .= '<p><button type="submit" class="button">' . esc_html__('Send reset link', 'turgor-exam-engine') . '</button></p>';
        $html .= '</form>';
        $html .= '<p>' . self::viewLink('login', __('Back to sign in', 'turgor-exam-engine'), $baseUrl, $returnTo) . '</p>';

        return $html;
    }

    private static function hidden(string $returnTo, string $view): string
    {
        return '<input type="hidden" name="turgee_auth_view" value="' . esc_attr($view) . '">'
            . '<input type="hidden" name="redirect_to" value="' . esc_attr($returnTo) . '">';
    }

    /**
     * The page's link to another view. $returnTo rides along as redirect_to so
     * `/login/?redirect_to=/course/x` -> "Create an account" still lands on
     * the course afterwards.
     */
    private static function viewLink(string $view, string $label, string $baseUrl, string $returnTo = ''): string
    {
        $action = match ($view) {
            'forgot' => 'lost_password',
            'login'  => '',
            default  => $view,
        };

        $href = $action === '' ? remove_query_arg('turgee_action', $baseUrl) : add_query_arg('turgee_action', $action, $baseUrl);

        if ($returnTo !== '') {
            $href = add_query_arg('redirect_to', rawurlencode($returnTo), $href);
        }

        return '<a href="' . esc_url($href) . '" data-tg-auth-view="' . esc_attr($view) . '">' . esc_html($label) . '</a>';
    }

    /**
     * Prints an extension point's output, wrapped only if something printed.
     * Public so the page's own forgot-password form (Render\FrontEndLogin)
     * offers add-ons exactly the same hook.
     */
    public static function capture(string $hook, string $view, string $class, string $returnTo = ''): string
    {
        ob_start();
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- every caller passes one of this plugin's own turgee_ hook names.
        do_action($hook, $view, $returnTo);
        $out = trim((string) ob_get_clean());

        return $out === '' ? '' : '<div class="' . esc_attr($class) . '">' . $out . '</div>';
    }

    private static function notice(?AuthResult $notice): string
    {
        if ($notice === null || $notice->message === '') {
            return '';
        }

        $type = $notice->ok ? 'success' : 'error';

        return '<div class="tg-login__notice tg-login__notice--' . esc_attr($type) . '" role="alert"><p>'
            . esc_html($notice->message) . '</p></div>';
    }
}
