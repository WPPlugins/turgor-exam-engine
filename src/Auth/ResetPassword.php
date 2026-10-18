<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

use WP_Error;
use WP_User;

/**
 * Spending a reset key. check_password_reset_key() and reset_password() are
 * the same two core calls wp-login.php makes; this only wraps them in an
 * AuthResult. Passwords are not sanitised - see Signup's docblock.
 */
final class ResetPassword
{
    public static function user(string $key, string $login): ?WP_User
    {
        $user = check_password_reset_key($key, $login);

        return $user instanceof WP_User ? $user : null;
    }

    public static function apply(string $key, string $login, string $pass1, string $pass2): AuthResult
    {
        $user = self::user($key, $login);

        if ($user === null) {
            return AuthResult::fail(__('This password reset link is invalid or has expired. Request a new one.', 'turgor-exam-engine'));
        }

        if ($pass1 === '' || $pass1 !== $pass2) {
            return AuthResult::fail(__('Those passwords do not match. Try again.', 'turgor-exam-engine'));
        }

        if (strlen($pass1) < 8) {
            return AuthResult::fail(__('Use a password of at least 8 characters.', 'turgor-exam-engine'));
        }

        // Core's own hook, so a password-policy plugin can refuse the new
        // password here just as it can on wp-login.php.
        $errors = new WP_Error();
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own hook, see above
        do_action('validate_password_reset', $errors, $user);

        if ($errors->has_errors()) {
            return AuthResult::fail(wp_strip_all_tags(implode(' ', $errors->get_error_messages())));
        }

        reset_password($user, $pass1);

        return AuthResult::ok(__('Your password has been reset.', 'turgor-exam-engine'));
    }
}
