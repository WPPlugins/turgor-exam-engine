<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use WP_Error;
use WP_User;

/**
 * A login form with password reset that never sends a visitor to
 * wp-login.php - Uncanny's free "Front End Login" module, answered with
 * WordPress's own core functions rather than a reimplementation of them.
 *
 * THREE SCREENS, ONE SHORTCODE
 *
 * `[turgee_login]` on any page shows one of three things, chosen by a query
 * argument on THAT SAME page rather than a second page somebody has to
 * build separately: the login form (default), a "what's your username or
 * email" form (`?turgee_action=lost_password`), or a "choose a new password"
 * form (`?turgee_action=reset&key=..&login=..` - the link WordPress's own
 * reset email now points at, see rewriteResetLink()).
 *
 * EVERY SECURITY-SENSITIVE STEP IS A CORE WORDPRESS FUNCTION.
 * `retrieve_password()`, `check_password_reset_key()` and
 * `reset_password()` are exactly what wp-login.php itself calls for the
 * same three steps - generating a reset key, validating one, and consuming
 * one. This changes where the UI lives, not how a key is made, checked or
 * spent.
 *
 * NOT BUILT HERE: reCAPTCHA (needs a site's own Google keys, which nobody
 * has supplied - adding a captcha with no key configured would either do
 * nothing or break the form) and front-end REGISTRATION (open account
 * creation is a materially different, larger surface than login, and
 * nobody asked for it). Uncanny's own module bundles both; this answers
 * the piece that was actually the gap - a login page that could not
 * recover a forgotten password without leaving the site's own design for
 * wp-login.php.
 */
final class FrontEndLogin
{
    public const LOST_PASSWORD_ACTION = 'turgee_lost_password';
    public const RESET_PASSWORD_ACTION = 'turgee_reset_password';

    public static function boot(): void
    {
        add_filter('retrieve_password_message', [self::class, 'rewriteResetLink'], 10, 4);
    }

    public static function html(): string
    {
        if (is_user_logged_in()) {
            $user = wp_get_current_user();

            return sprintf(
                '<div class="tg-login tg-login--in"><p>%s</p><p><a href="%s">%s</a></p></div>',
                esc_html(sprintf(
                    /* translators: %s: display name */
                    __('Signed in as %s', 'turgor-exam-engine'),
                    (string) $user->display_name
                )),
                esc_url(wp_logout_url((string) get_permalink())),
                esc_html__('Sign out', 'turgor-exam-engine')
            );
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only screen selector, changes nothing
        $action = isset($_GET['turgee_action']) ? sanitize_key(wp_unslash($_GET['turgee_action'])) : '';

        if ($action === 'reset') {
            return self::resetPasswordScreen();
        }

        if ($action === 'lost_password') {
            return self::lostPasswordScreen();
        }

        return self::loginScreen();
    }

    private static function loginScreen(): string
    {
        $form = wp_login_form(['echo' => false, 'redirect' => (string) get_permalink()]);

        return '<div class="tg-login">' . $form
            . '<p class="tg-login__lost"><a href="' . esc_url(self::actionUrl('lost_password')) . '">'
            . esc_html__('Forgot your password?', 'turgor-exam-engine') . '</a></p>'
            . '</div>';
    }

    /**
     * @param array<string, string> $extra
     */
    private static function actionUrl(string $action, array $extra = []): string
    {
        return (string) add_query_arg(array_merge(['turgee_action' => $action], $extra), (string) get_permalink());
    }

    private static function lostPasswordScreen(): string
    {
        $notice = '';

        // The nonce field itself is what marks this form as submitted;
        // handleLostPasswordSubmit() verifies it before reading anything else.
        if (isset($_POST[self::LOST_PASSWORD_ACTION])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only checks the form was submitted; the handler verifies the nonce before reading any field
            $notice = self::handleLostPasswordSubmit();
        }

        return '<div class="tg-login tg-login__lost-password">'
            . $notice
            . '<form method="post">'
            . wp_nonce_field(self::LOST_PASSWORD_ACTION, self::LOST_PASSWORD_ACTION, true, false)
            . '<input type="hidden" name="turgee_login_action" value="lost_password">'
            . '<p><label>' . esc_html__('Username or email address', 'turgor-exam-engine') . '<br>'
            . '<input type="text" name="user_login" required></label></p>'
            . '<p><button type="submit" class="button">'
            . esc_html__('Send reset link', 'turgor-exam-engine') . '</button></p>'
            . '</form>'
            . '<p><a href="' . esc_url((string) get_permalink()) . '">'
            . esc_html__('Back to sign in', 'turgor-exam-engine') . '</a></p>'
            . '</div>';
    }

    private static function handleLostPasswordSubmit(): string
    {
        if (! isset($_POST[self::LOST_PASSWORD_ACTION])
            || wp_verify_nonce(sanitize_key(wp_unslash($_POST[self::LOST_PASSWORD_ACTION])), self::LOST_PASSWORD_ACTION) === false
        ) {
            return self::notice('error', __('Security check failed. Reload the page and try again.', 'turgor-exam-engine'));
        }

        $userLogin = isset($_POST['user_login']) ? sanitize_text_field(wp_unslash($_POST['user_login'])) : '';

        if ($userLogin === '') {
            return self::notice('error', __('Enter a username or email address.', 'turgor-exam-engine'));
        }

        $result = retrieve_password($userLogin);

        if (is_wp_error($result)) {
            return self::notice('error', implode(' ', $result->get_error_messages()));
        }

        return self::notice('success', __('Check your email for a link to reset your password.', 'turgor-exam-engine'));
    }

    private static function resetPasswordScreen(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a password-reset link's own key, not a form submission
        $key   = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a password-reset link's own key, not a form submission
        $login = isset($_GET['login']) ? sanitize_text_field(wp_unslash($_GET['login'])) : '';

        $user = check_password_reset_key($key, $login);

        if (! $user instanceof WP_User) {
            return self::notice(
                'error',
                __('This password reset link is invalid or has expired. Request a new one below.', 'turgor-exam-engine')
            ) . self::lostPasswordScreen();
        }

        // The nonce field marks this form as submitted; handleResetSubmit()
        // verifies it before reading the passwords.
        if (isset($_POST[self::RESET_PASSWORD_ACTION])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only checks the form was submitted; the handler verifies the nonce before reading any field
            $result = self::handleResetSubmit($user, $key, $login);

            if ($result !== null) {
                return $result;
            }
        }

        return self::resetPasswordForm($key, $login);
    }

    private static function resetPasswordForm(string $key, string $login, string $notice = ''): string
    {
        return '<div class="tg-login tg-login__reset-password">'
            . $notice
            . '<form method="post">'
            . wp_nonce_field(self::RESET_PASSWORD_ACTION, self::RESET_PASSWORD_ACTION, true, false)
            . '<input type="hidden" name="turgee_login_action" value="reset_password">'
            . '<input type="hidden" name="key" value="' . esc_attr($key) . '">'
            . '<input type="hidden" name="login" value="' . esc_attr($login) . '">'
            . '<p><label>' . esc_html__('New password', 'turgor-exam-engine') . '<br>'
            . '<input type="password" name="pass1" required minlength="8" autocomplete="new-password"></label></p>'
            . '<p><label>' . esc_html__('Confirm new password', 'turgor-exam-engine') . '<br>'
            . '<input type="password" name="pass2" required minlength="8" autocomplete="new-password"></label></p>'
            . '<p><button type="submit" class="button">'
            . esc_html__('Reset password', 'turgor-exam-engine') . '</button></p>'
            . '</form></div>';
    }

    /**
     * Returns the finished screen HTML on success or a validation failure
     * that stays on this screen, null only when the caller should fall
     * through to re-rendering the plain form (never reached today, kept
     * so a future early-return here cannot silently print nothing).
     */
    private static function handleResetSubmit(WP_User $user, string $key, string $login): ?string
    {
        if (! isset($_POST[self::RESET_PASSWORD_ACTION])
            || wp_verify_nonce(sanitize_key(wp_unslash($_POST[self::RESET_PASSWORD_ACTION])), self::RESET_PASSWORD_ACTION) === false
        ) {
            return self::resetPasswordForm(
                $key,
                $login,
                self::notice('error', __('Security check failed. Reload the page and try again.', 'turgor-exam-engine'))
            );
        }

        // Passwords are not run through a sanitize_*() function on purpose,
        // exactly as wp-login.php's own reset form does: they are only
        // compared and then hashed by reset_password(), never stored or
        // output, and sanitizing would silently change a valid password.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $pass1 = isset($_POST['pass1']) ? (string) wp_unslash($_POST['pass1']) : '';
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $pass2 = isset($_POST['pass2']) ? (string) wp_unslash($_POST['pass2']) : '';

        if ($pass1 === '' || $pass1 !== $pass2) {
            return self::resetPasswordForm(
                $key,
                $login,
                self::notice('error', __('Those passwords do not match. Try again.', 'turgor-exam-engine'))
            );
        }

        reset_password($user, $pass1);

        return self::notice('success', __('Your password has been reset.', 'turgor-exam-engine'))
            . '<p><a href="' . esc_url((string) get_permalink()) . '">'
            . esc_html__('Sign in now', 'turgor-exam-engine') . '</a></p>';
    }

    private static function notice(string $type, string $text): string
    {
        return '<div class="tg-login__notice tg-login__notice--' . esc_attr($type) . '"><p>'
            . esc_html($text) . '</p></div>';
    }

    /**
     * Rewrites the link inside WordPress's own reset email so it points at
     * whichever page carries `[turgee_login]` instead of wp-login.php.
     *
     * NOTHING IS RE-COMPOSED. `$message` is core's own text - site name,
     * "someone has requested a password reset", the "ignore this email"
     * line - and only the `action=rp` URL inside it is replaced, so every
     * other word stays exactly what core wrote and translated.
     *
     * LEAVES THE EMAIL ALONE IF NO PAGE HAS THE SHORTCODE. A site that
     * never places `[turgee_login]` anywhere gets today's behaviour, unchanged
     * - wp-login.php's own reset screen keeps working, which is the correct
     * fallback rather than a broken link to a page that does not exist.
     *
     * @param string   $message
     * @param string   $key
     * @param string   $login
     * @param \WP_User $userData
     */
    public static function rewriteResetLink(string $message, string $key, string $login, $userData): string
    {
        unset($userData);

        $pageUrl = self::loginPageUrl();

        if ($pageUrl === null) {
            return $message;
        }

        $resetUrl = add_query_arg(
            ['turgee_action' => 'reset', 'key' => $key, 'login' => rawurlencode($login)],
            $pageUrl
        );

        // Core wraps the URL in `<...>`, so the exclusion list keeps the
        // match from swallowing the closing angle bracket along with it.
        $rewritten = preg_replace('#https?://[^\s<>]+action=rp[^\s<>]*#i', esc_url_raw($resetUrl), $message);

        return $rewritten ?? $message;
    }

    private static function loginPageUrl(): ?string
    {
        global $wpdb;

        $postId = $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM %i
              WHERE post_status = 'publish' AND (post_content LIKE %s OR post_content LIKE %s)
              ORDER BY ID ASC LIMIT 1",
            $wpdb->posts,
            '%' . $wpdb->esc_like('[turgee_login') . '%',
            // The name Turgor LMS used; see Shortcodes::registerLegacyNames().
            '%' . $wpdb->esc_like('[tg_login') . '%'
        ));

        return $postId !== null ? (string) get_permalink((int) $postId) : null;
    }
}
