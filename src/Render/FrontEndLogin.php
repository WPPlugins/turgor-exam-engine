<?php
declare(strict_types=1);

namespace Turgor\LMS\Render;

if (! defined('ABSPATH')) {
    exit;
}

use WP_User;
use Turgor\LMS\Auth\AuthFlow;
use Turgor\LMS\Auth\AuthPage;
use Turgor\LMS\Auth\AuthScreens;
use Turgor\LMS\Auth\Landing;
use Turgor\LMS\Auth\StudentPages;
use Turgor\LMS\Auth\ResetPassword;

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
 * SIGNUP AND THE POPUP live in Auth\ - this class keeps the page, the
 * lost-password and reset screens (with their nonces) and the reset-email
 * link rewrite, and hands the login and signup forms to Auth\AuthScreens.
 * reCAPTCHA is not built here: it needs a site's own keys. Turgor Exam
 * Engine Pro's Login add-on provides captcha and the other advanced options.
 */
final class FrontEndLogin
{
    public const LOST_PASSWORD_ACTION = 'turgee_lost_password';
    public const RESET_PASSWORD_ACTION = 'turgee_reset_password';

    // _v2: 0.9.1 started finding block-built Sign in pages, so a "none" cached by 0.9.0 must not outlive the update.
    private const PAGE_CACHE = 'turgee_login_page_id_v2';

    private const BLOCK = 'turgor-exam-engine/login';

    public static function boot(): void
    {
        add_filter('retrieve_password_message', [self::class, 'rewriteResetLink'], 10, 4);

        // The login page is cached; any change to a post may add or remove it.
        foreach (['save_post', 'deleted_post', 'trashed_post', 'untrash_post'] as $hook) {
            add_action($hook, [self::class, 'clearPageCache']);
        }
    }

    public static function html(): string
    {
        if (is_user_logged_in()) {
            return self::signedIn();
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only screen selector, changes nothing
        $action = isset($_GET['turgee_action']) ? sanitize_key(wp_unslash($_GET['turgee_action'])) : '';

        if ($action === 'reset') {
            return self::resetPasswordScreen();
        }

        if ($action === 'lost_password') {
            return self::lostPasswordScreen();
        }

        $last = AuthPage::last();
        $view = $action === 'signup' ? 'signup' : 'login';

        // A failed submit re-shows the form it came from. A successful one
        // that did not redirect (an account held for email verification) shows
        // its message above the login form.
        if ($last !== null) {
            $view = $last->ok ? 'login' : (AuthPage::lastView() === 'signup' ? 'signup' : 'login');
        }

        return AuthScreens::render($view, self::returnUrl(), $last, (string) get_permalink());
    }

    /**
     * The Sign in page seen by someone already signed in. It used to say
     * only "Signed in as ..." and offer Sign out - a dead end for a student
     * who came here looking for their courses. Now it offers the way on:
     * back to the page that sent them (if any) and their dashboard.
     */
    private static function signedIn(): string
    {
        $user  = wp_get_current_user();
        $here  = (string) get_permalink();
        $links = [];

        $back = self::returnUrl();

        if ($back !== '' && ! Landing::samePage($back, $here) && wp_validate_redirect($back, '') !== '') {
            $links[] = sprintf(
                '<a class="tg-login__continue" href="%s">%s</a>',
                esc_url($back),
                esc_html__('Continue where you were', 'turgor-exam-engine')
            );
        }

        $dashboard = StudentPages::dashboardUrl();

        if ($dashboard !== null && ! Landing::samePage($dashboard, $here)) {
            $links[] = sprintf(
                '<a class="tg-login__dashboard" href="%s">%s</a>',
                esc_url($dashboard),
                esc_html__('Go to my courses', 'turgor-exam-engine')
            );
        }

        $links[] = sprintf(
            '<a class="tg-login__signout" href="%s">%s</a>',
            esc_url(wp_logout_url($here)),
            esc_html__('Sign out', 'turgor-exam-engine')
        );

        $html = '<div class="tg-login tg-login--in"><p>' . esc_html(sprintf(
            /* translators: %s: display name */
            __('Signed in as %s', 'turgor-exam-engine'),
            (string) $user->display_name
        )) . '</p>';

        foreach ($links as $link) {
            $html .= '<p>' . $link . '</p>';
        }

        return $html . '</div>';
    }

    private static function returnUrl(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only address to come back to; validated again on submit
        $requested = isset($_GET['redirect_to']) ? esc_url_raw(wp_unslash((string) $_GET['redirect_to'])) : '';

        return $requested !== '' ? $requested : (string) get_permalink();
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
            . AuthScreens::capture('turgee_auth_form_fields', 'forgot', 'tg-auth__extra')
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

        // Through the same entry point as the popup, so a captcha or other
        // turgee_auth_precheck gate cannot be skipped by posting this form.
        $result = AuthFlow::submit('forgot', array_merge(wp_unslash($_POST), ['user_login' => $userLogin])); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was verified above

        return self::notice($result->ok ? 'success' : 'error', $result->message);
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
            $result = self::handleResetSubmit($key, $login);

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
    private static function handleResetSubmit(string $key, string $login): ?string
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

        $result = ResetPassword::apply($key, $login, $pass1, $pass2);

        if (! $result->ok) {
            return self::resetPasswordForm($key, $login, self::notice('error', $result->message));
        }

        return self::notice('success', $result->message)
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

    /**
     * The page that carries `[turgee_login]`, or null when there is none.
     *
     * ONLY A REAL PAGE OR POST. The first version matched any published
     * post whose content contained "[turgee_login", which also caught
     * `[turgee_login_button]` and block, template-part and Elementor
     * library posts: a header part holding the button, with a lower ID, then
     * counted as THE login page and every Sign in link, REST base link and
     * reset email pointed at a page with no reset screen. So the SQL only
     * narrows to published pages/posts whose content has the tag followed by
     * `]` or a space, and has_shortcode() makes the final call.
     *
     * CACHED in a transient (the post ID, 0 for "none") because this runs for
     * every Sign in link on a page; clearPageCache() drops it whenever a post
     * is saved, trashed, restored or deleted.
     */
    public static function loginPageUrl(): ?string
    {
        $cached = get_transient(self::PAGE_CACHE);

        if ($cached === false) {
            $cached = self::findLoginPageId();

            // has_shortcode() is false until the shortcode is registered
            // (init), so an early "none" would be wrong and stick for a day.
            if ($cached === 0 && ! shortcode_exists('turgee_login')) {
                return null;
            }

            set_transient(self::PAGE_CACHE, $cached, DAY_IN_SECONDS);
        }

        $postId = (int) $cached;

        if ($postId === 0) {
            return null;
        }

        $url = get_permalink($postId);

        return is_string($url) ? $url : null;
    }

    public static function clearPageCache(): void
    {
        delete_transient(self::PAGE_CACHE);
    }

    private static function findLoginPageId(): int
    {
        global $wpdb;

        // The second name is the one Turgor LMS used; see Shortcodes::registerLegacyNames().
        $tags     = ['turgee_login', 'tg_login'];
        $patterns = [];

        foreach ($tags as $tag) {
            $patterns[] = '%' . $wpdb->esc_like('[' . $tag . ']') . '%';
            $patterns[] = '%' . $wpdb->esc_like('[' . $tag . ' ') . '%';
        }

        // A page built with the Sign-in form block holds the comment, not the
        // shortcode; has_block() below makes the final call.
        $blockPattern = '%' . $wpdb->esc_like('<!-- wp:' . self::BLOCK) . '%';

        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM %i
              WHERE post_status = 'publish' AND post_type IN ('page', 'post')
                AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s)
              ORDER BY ID ASC LIMIT 50",
            $wpdb->posts,
            $patterns[0],
            $patterns[1],
            $patterns[2],
            $patterns[3],
            $blockPattern
        ));

        foreach ((array) $ids as $id) {
            $post = get_post((int) $id);

            if ($post instanceof \WP_Post && (
                has_shortcode($post->post_content, 'turgee_login')
                || has_shortcode($post->post_content, 'tg_login')
                || has_block(self::BLOCK, $post)
            )) {
                return (int) $post->ID;
            }
        }

        return 0;
    }
}
