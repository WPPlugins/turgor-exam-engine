<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

use WP_Error;

/**
 * Front-end account creation.
 *
 * OWN SWITCH, WHICH STARTS WHERE WORDPRESS'S IS. "Anyone can register"
 * (users_can_register) governs wp-login.php registration; an LMS site often
 * keeps that closed and still wants students to create their own accounts,
 * so this has its own option. Until the owner sets it, it follows the
 * WordPress setting: installing a plugin must not open account creation on a
 * site that had it closed. Turning it off removes the screen, the link and
 * the handler.
 *
 * Creation is core's wp_insert_user(), so user_register fires and every other
 * plugin sees the new user. This class does not sign the user in - AuthFlow
 * does, after asking Login::canLogin(), so an add-on that holds new accounts
 * (email verification) can hold the session too.
 *
 * Passwords are never run through a sanitize_* function: they are only
 * trimmed, length-checked, compared and hashed, and sanitising would silently
 * change a valid password (wp-login.php's own reset form does the same).
 */
final class Signup
{
    public const OPTION = 'turgee_allow_signup';

    private const MIN_PASSWORD = 8;
    private const MAX_LOGIN    = 60;

    public static function enabled(): bool
    {
        $stored = get_option(self::OPTION, null);

        // Set by the owner in Settings: that is the answer.
        if ($stored === '0' || $stored === '1') {
            return $stored === '1';
        }

        // Never set: whatever the site already decided about registration.
        return (bool) get_option('users_can_register');
    }

    public static function setEnabled(bool $on): void
    {
        update_option(self::OPTION, $on ? '1' : '0', false);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function register(array $data): AuthResult
    {
        if (! self::enabled()) {
            return AuthResult::fail(__('Sign-up is turned off on this site.', 'turgor-exam-engine'));
        }

        // The honeypot field is hidden from people; only a script fills it.
        if (trim((string) ($data['turgee_website'] ?? '')) !== '') {
            RateLimiter::record('signup');

            return AuthResult::fail(__('We could not create that account.', 'turgor-exam-engine'));
        }

        // Two counts. 'signup' is failed attempts from this address; 'signup_made'
        // is accounts actually created from it, with a much roomier allowance - a
        // school or coaching centre behind one address signs up students in
        // numbers, and counting those as abuse locked the later ones out.
        if (RateLimiter::tooMany('signup') || RateLimiter::tooMany('signup_made')) {
            return AuthResult::fail(__('Too many attempts. Please wait a few minutes and try again.', 'turgor-exam-engine'));
        }

        $email = sanitize_email((string) ($data['email'] ?? ''));
        $login = sanitize_user((string) ($data['username'] ?? ''), true);
        // Trimmed because core trims passwords on sign-in: an untrimmed one could never be used.
        $pass1 = trim((string) ($data['pass1'] ?? '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see class docblock
        $pass2 = trim((string) ($data['pass2'] ?? '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see class docblock

        $errors = new WP_Error();

        if (! is_email($email)) {
            $errors->add('email', __('Enter a valid email address.', 'turgor-exam-engine'));
        } elseif (email_exists($email) !== false) {
            $errors->add('email', __('That email address already has an account. Try signing in.', 'turgor-exam-engine'));
        }

        if ($login === '') {
            $login = self::deriveLogin($email);
        } elseif (is_email($login) && strtolower($login) !== strtolower($email)) {
            // Someone else's address as a username would show it publicly
            // (author pages, comments) and invites impersonation.
            $errors->add('username', __('Choose a different username.', 'turgor-exam-engine'));
        } elseif ((bool) username_exists($login)) {
            $errors->add('username', __('That username is taken. Choose another.', 'turgor-exam-engine'));
        }

        if (strlen($pass1) < self::MIN_PASSWORD) {
            $errors->add('password', __('Use a password of at least 8 characters.', 'turgor-exam-engine'));
        } elseif ($pass1 !== $pass2) {
            $errors->add('password', __('Those passwords do not match. Try again.', 'turgor-exam-engine'));
        }

        $filtered = apply_filters('turgee_auth_signup_errors', $errors, $data);
        $errors   = $filtered instanceof WP_Error ? $filtered : $errors;

        if ($errors->has_errors()) {
            RateLimiter::record('signup');

            return AuthResult::fail(implode(' ', $errors->get_error_messages()));
        }

        $userId = wp_insert_user([
            'user_login' => $login,
            'user_email' => $email,
            'user_pass'  => $pass1,
            'role'       => (string) apply_filters('turgee_lms_signup_role', 'subscriber'),
        ]);

        if (is_wp_error($userId)) {
            RateLimiter::record('signup');

            return AuthResult::fail(implode(' ', $userId->get_error_messages()));
        }

        RateLimiter::record('signup_made');

        do_action('turgee_auth_user_registered', $userId, 'signup');

        return AuthResult::ok('', '', $userId);
    }

    private static function deriveLogin(string $email): string
    {
        $local = strstr($email, '@', true);
        $base  = sanitize_user($local !== false ? $local : '', true);
        $base  = $base !== '' ? $base : 'student';
        $login = substr($base, 0, self::MAX_LOGIN);
        $n     = 1;

        // user_login is varchar(60): shorten the base so the number still fits.
        while ((bool) username_exists($login)) {
            $n++;
            $login = substr($base, 0, self::MAX_LOGIN - strlen((string) $n)) . $n;
        }

        return $login;
    }
}
