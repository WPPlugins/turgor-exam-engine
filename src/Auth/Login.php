<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

use WP_Error;
use WP_User;

/**
 * Password sign-in on the front end.
 *
 * Credentials are checked by core's wp_authenticate(), so every other
 * plugin's `authenticate` filter still runs and an email address works as the
 * username. Only the session start is done here, because a front-end form must
 * set the cookie itself instead of going through wp-login.php.
 *
 * ONE MESSAGE FOR "no such user" AND "wrong password". Core says which one it
 * was, which tells a stranger which accounts exist. Other failures (an add-on
 * holding the account, say) keep their own message, because the person can
 * act on it.
 *
 * THE GATE. canLogin() applies turgee_auth_can_login, and boot() also runs it
 * inside core's `authenticate` chain, so wp-login.php, XML-RPC and this form
 * all honour a block (unverified email, lockout) the same way.
 */
final class Login
{
    public static function boot(): void
    {
        add_filter('authenticate', [self::class, 'gateAuthenticate'], 30, 1);
    }

    /**
     * @param mixed $user
     * @return mixed
     */
    public static function gateAuthenticate($user)
    {
        if (! $user instanceof WP_User) {
            return $user;
        }

        $allowed = self::canLogin($user);

        return $allowed instanceof WP_Error ? $allowed : $user;
    }

    /**
     * @return true|WP_Error
     */
    public static function canLogin(WP_User $user)
    {
        $allow = apply_filters('turgee_auth_can_login', true, $user);

        if ($allow instanceof WP_Error) {
            return $allow;
        }

        if ($allow === false) {
            return new WP_Error('turgee_login_blocked', __('This account cannot sign in right now.', 'turgor-exam-engine'));
        }

        return true;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function attempt(array $data): AuthResult
    {
        $account = strtolower(trim(sanitize_text_field((string) ($data['user_login'] ?? ''))));

        if (RateLimiter::tooMany('login') || ($account !== '' && RateLimiter::tooMany('login_user', $account))) {
            return AuthResult::fail(__('Too many attempts. Please wait a few minutes and try again.', 'turgor-exam-engine'));
        }

        $login    = trim(sanitize_text_field((string) ($data['user_login'] ?? '')));
        $password = (string) ($data['user_pass'] ?? ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared and hashed by core, never stored or output

        if ($login === '' || $password === '') {
            return AuthResult::fail(__('Enter your username or email and your password.', 'turgor-exam-engine'));
        }

        $user = wp_authenticate($login, $password);

        if (is_wp_error($user)) {
            RateLimiter::record('login');
            if ($account !== '') {
                RateLimiter::record('login_user', $account);
            }

            return AuthResult::fail(self::messageFor($user));
        }

        if ($account !== '') {
            RateLimiter::forget('login_user', $account);
        }

        $remember = ! empty($data['rememberme']);

        self::startSession($user, $remember);

        return AuthResult::ok('', Redirect::target((string) ($data['redirect_to'] ?? ''), $user, 'login'), $user->ID);
    }

    public static function startSession(WP_User $user, bool $remember): void
    {
        wp_set_current_user($user->ID);
        wp_set_auth_cookie($user->ID, $remember);
        // WordPress core's own hook, fired for the sign-in this performs so other plugins see it.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        do_action('wp_login', $user->user_login, $user);
    }

    private static function messageFor(WP_Error $error): string
    {
        $generic = ['incorrect_password', 'invalid_username', 'invalid_email', 'empty_username', 'empty_password'];

        if (in_array($error->get_error_code(), $generic, true)) {
            return __('The username, email or password is incorrect.', 'turgor-exam-engine');
        }

        return wp_strip_all_tags(implode(' ', $error->get_error_messages()));
    }
}
