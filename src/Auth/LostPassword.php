<?php
declare(strict_types=1);

namespace Turgor\LMS\Auth;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Asking for a password-reset email.
 *
 * retrieve_password() is core's own - it makes the key and sends the mail,
 * and Render\FrontEndLogin::rewriteResetLink() points that mail at the
 * Turgor page. What changes here is the answer: core says "unknown username"
 * or "unknown email", which lets anyone test which addresses have accounts.
 * Those two cases now get the same message as a real one. A genuine failure
 * (the mail could not be sent) still surfaces, because the person can act.
 *
 * `no_password_reset` (core: this account may not reset, via the
 * allow_password_reset filter) is masked too, because it only ever happens
 * for an account that exists. The one deliberate exception is
 * `retrieve_password_email_failure`: it stays visible because the person can
 * act on it, and it only happens when the site's mail is broken.
 */
final class LostPassword
{
    private const UNKNOWN_ACCOUNT = ['invalidcombo', 'invalid_email', 'no_password_reset'];

    public static function request(string $userLogin): AuthResult
    {
        $userLogin = trim(sanitize_text_field($userLogin));

        if ($userLogin === '') {
            return AuthResult::fail(__('Enter a username or email address.', 'turgor-exam-engine'));
        }

        if (RateLimiter::tooMany('lost')) {
            return AuthResult::fail(__('Too many attempts. Please wait a few minutes and try again.', 'turgor-exam-engine'));
        }

        RateLimiter::record('lost');

        $result = retrieve_password($userLogin);

        if (is_wp_error($result) && ! in_array($result->get_error_code(), self::UNKNOWN_ACCOUNT, true)) {
            return AuthResult::fail(wp_strip_all_tags(implode(' ', $result->get_error_messages())));
        }

        return AuthResult::ok(__('If that account exists, a reset link is on its way. Check your email.', 'turgor-exam-engine'));
    }
}
